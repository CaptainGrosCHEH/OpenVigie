<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Active Directory / Samba AD via LDAP
//  - chaque OU contenant des ordinateurs devient un groupe (source ad_ou)
//  - les groupes de sécurité (memberOf) peuvent être importés (source ad_group)
//  - les postes sont reliés aux agents par nom d'hôte

/** Configuration AD simplifiée (adresse, domaine, utilisateur) et valeurs LDAP dérivées */
function ad_config(?array $over = null): array
{
    $c = [
        'host' => (string)setting('ad_host', ''),
        'domain' => strtolower(trim((string)setting('ad_domain', ''))),
        'user' => (string)setting('ad_user', ''),
        'password' => dec(setting('ad_pw', '')),
        'security' => (string)setting('ad_security', 'ldaps'),
        'verify_cert' => setting('ad_verify_cert', '0') === '1',
        'base' => (string)setting('ad_base', ''),
        'filter' => (string)setting('ldap_filter', '(objectClass=computer)'),
    ];
    // reprise d'une ancienne configuration (ldap_uri…)
    if ($c['host'] === '' && ($uri = (string)setting('ldap_uri', '')) !== '') {
        $u = parse_url($uri);
        $c['host'] = $u['host'] ?? '';
        $c['security'] = ($u['scheme'] ?? '') === 'ldaps' ? 'ldaps' : (setting('ldap_starttls') === '1' ? 'starttls' : 'none');
        $c['user'] = (string)setting('ldap_bind_dn', '');
        $c['password'] = dec(setting('ldap_bind_pw', ''));
        $c['base'] = (string)setting('ldap_base_dn', '');
        $c['verify_cert'] = setting('ldap_ignore_cert', '0') !== '1';
    }
    if ($over) $c = array_merge($c, $over);

    $host = trim($c['host']);
    $port = $c['security'] === 'ldaps' ? 636 : 389;
    if (preg_match('/^(.+):(\d+)$/', $host, $m) && !str_contains($m[1], ':')) { $host = $m[1]; $port = (int)$m[2]; }
    $c['hostname'] = $host;
    $c['port'] = $port;
    $c['uri'] = ($c['security'] === 'ldaps' ? 'ldaps://' : 'ldap://') . $host . ':' . $port;
    $c['bind_dn'] = (str_contains($c['user'], '@') || str_contains($c['user'], '=') || str_contains($c['user'], '\\') || $c['domain'] === '')
        ? $c['user'] : $c['user'] . '@' . $c['domain'];
    $c['base_dn'] = $c['base'] !== '' ? $c['base'] : domain_to_dn($c['domain']);
    $c['configured'] = $host !== '' && $c['base_dn'] !== '';
    return $c;
}

function domain_to_dn(string $domain): string
{
    $parts = array_filter(explode('.', trim($domain)));
    return $parts ? 'DC=' . implode(',DC=', $parts) : '';
}

function ad_tls_options($c, array $cfg): void
{
    if (!$cfg['verify_cert']) {
        putenv('LDAPTLS_REQCERT=never');
        @ldap_set_option($c, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        if ($c !== null && defined('LDAP_OPT_X_TLS_NEWCTX')) @ldap_set_option($c, LDAP_OPT_X_TLS_NEWCTX, 0);
    }
}

/** Connexion (+ StartTLS) sans authentification */
function ad_connect(array $cfg)
{
    if (!function_exists('ldap_connect')) {
        throw new RuntimeException('Extension PHP « ldap » absente — sur le serveur : sudo apt install php-ldap && sudo systemctl restart php*-fpm');
    }
    ad_tls_options(null, $cfg);
    $c = ldap_connect($cfg['uri']);
    if (!$c) throw new RuntimeException('Adresse invalide : ' . $cfg['uri']);
    ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($c, LDAP_OPT_NETWORK_TIMEOUT, 8);
    ldap_set_option($c, LDAP_OPT_TIMELIMIT, 30);
    ad_tls_options($c, $cfg);
    if ($cfg['security'] === 'starttls' && !@ldap_start_tls($c)) {
        throw new RuntimeException('StartTLS refusé : ' . ldap_error($c));
    }
    return $c;
}

function ad_bind($c, array $cfg): void
{
    if (!@ldap_bind($c, $cfg['bind_dn'], $cfg['password'])) {
        $diag = '';
        @ldap_get_option($c, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diag);
        throw new RuntimeException(ldap_error($c) . ($diag ? " ($diag)" : ''), ldap_errno($c));
    }
}

/** Connexion authentifiée — utilisée par la synchronisation */
function ldap_connect_bind()
{
    $cfg = ad_config();
    if (!$cfg['configured']) throw new RuntimeException('Active Directory non configuré.');
    $c = ad_connect($cfg);
    ad_bind($c, $cfg);
    return $c;
}

/** Recherche paginée (indispensable au-delà de 1000 objets sur AD) */
function ldap_search_all($c, string $base, string $filter, array $attrs): array
{
    $out = [];
    $cookie = '';
    do {
        $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 500, 'cookie' => $cookie]]];
        $res = @ldap_search($c, $base, $filter, $attrs, 0, 0, 0, LDAP_DEREF_NEVER, $controls);
        if ($res === false) throw new RuntimeException('Recherche LDAP échouée : ' . ldap_error($c));
        $errcode = $matched = $errmsg = null;
        $referrals = $respControls = [];
        ldap_parse_result($c, $res, $errcode, $matched, $errmsg, $referrals, $respControls);
        $entries = ldap_get_entries($c, $res);
        for ($i = 0; $i < ($entries['count'] ?? 0); $i++) $out[] = $entries[$i];
        $cookie = $respControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
    } while ($cookie !== '' && $cookie !== null);
    return $out;
}

function ldap_attr(array $e, string $name): ?string
{
    $name = strtolower($name);
    return isset($e[$name][0]) ? (string)$e[$name][0] : null;
}

function ldap_attr_all(array $e, string $name): array
{
    $name = strtolower($name);
    if (empty($e[$name])) return [];
    $v = $e[$name];
    unset($v['count']);
    return array_values(array_map('strval', $v));
}

/** Explication en français des erreurs d'authentification AD (sous-code « data XXX ») */
function ad_bind_hint(string $msg, int $code): string
{
    $sub = [
        '525' => 'utilisateur introuvable : vérifiez le nom du compte et le domaine',
        '52e' => 'mot de passe incorrect (ou utilisateur inexistant)',
        '530' => 'connexion interdite à cette heure',
        '531' => 'connexion interdite depuis ce poste',
        '532' => 'mot de passe expiré',
        '533' => 'compte désactivé',
        '701' => 'compte expiré',
        '773' => 'l\'utilisateur doit changer son mot de passe',
        '775' => 'compte verrouillé',
    ];
    if (preg_match('/data ([0-9a-f]{3})/i', $msg, $m) && isset($sub[strtolower($m[1])])) return ucfirst($sub[strtolower($m[1])]) . '.';
    if ($code === 49) return 'Identifiant ou mot de passe refusé. Format accepté : « utilisateur » (le domaine est ajouté), « utilisateur@domaine » ou DN complet.';
    if ($code === 8 || stripos($msg, 'strong') !== false) return 'Le contrôleur exige une connexion chiffrée : choisissez LDAPS (ou StartTLS).';
    if ($code === -1) return 'Serveur injoignable pendant l\'authentification.';
    return '';
}

/**
 * Diagnostic pas à pas : renvoie ['steps' => [[état, titre, détail, conseil]], 'preview' => [...], 'suggest' => …]
 * état : ok | ko | skip
 */
function ad_diagnose(array $cfg): array
{
    $steps = [];
    $add = function (string $st, string $title, string $detail = '', string $hint = '') use (&$steps) {
        $steps[] = compact('st', 'title', 'detail', 'hint');
        return $st === 'ok';
    };
    $result = ['steps' => &$steps, 'preview' => [], 'suggest' => [], 'ok' => false];

    if (!function_exists('ldap_connect')) {
        $add('ko', 'Extension PHP LDAP', 'absente', 'Sur le serveur OpenVigie : sudo apt install php-ldap && sudo systemctl restart php*-fpm');
        return $result;
    }
    $add('ok', 'Extension PHP LDAP', 'présente');

    if ($cfg['hostname'] === '') {
        $add('ko', 'Adresse du contrôleur', 'non renseignée');
        return $result;
    }
    // 1. DNS
    $ip = $cfg['hostname'];
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = gethostbyname($cfg['hostname']);
        if ($ip === $cfg['hostname']) {
            $add('ko', 'Résolution DNS', $cfg['hostname'] . ' introuvable',
                'Le serveur OpenVigie doit utiliser le DNS du domaine, ou indiquez directement l\'adresse IP du contrôleur.');
            return $result;
        }
        $add('ok', 'Résolution DNS', $cfg['hostname'] . ' → ' . $ip);
    }
    // 2. port TCP
    $t = microtime(true);
    $fp = @fsockopen($ip, $cfg['port'], $errno, $errstr, 4);
    if (!$fp) {
        $alt = $cfg['port'] === 636 ? 'Essayez StartTLS (port 389) ou ' : '';
        $add('ko', 'Port ' . $cfg['port'] . ' joignable', $errstr ?: 'pas de réponse',
            $alt . 'vérifiez le pare-feu entre OpenVigie et le contrôleur. Samba : « tls enabled = yes » dans smb.conf pour LDAPS.');
        return $result;
    }
    fclose($fp);
    $add('ok', 'Port ' . $cfg['port'] . ' joignable', round((microtime(true) - $t) * 1000) . ' ms');

    // 3. connexion LDAP / TLS + lecture du RootDSE (anonyme)
    try {
        $c = ad_connect($cfg);
        $root = @ldap_read($c, '', '(objectClass=*)', ['defaultNamingContext', 'dnsHostName', 'serverName', 'domainFunctionality']);
        $info = $root ? ldap_get_entries($c, $root) : null;
        if (!$info) {
            $err = ldap_error($c);
            if (stripos($err, "can't contact") !== false && $cfg['security'] !== 'none') {
                throw new RuntimeException($err . ' — échec probable de la négociation TLS');
            }
        }
        $defNC = $info[0]['defaultnamingcontext'][0] ?? '';
        $dc = $info[0]['dnshostname'][0] ?? '';
        $add('ok', 'Connexion LDAP' . ($cfg['security'] === 'none' ? ' (non chiffrée)' : ' chiffrée'),
            trim(($dc ? "contrôleur $dc" : '') . ($defNC ? " · domaine $defNC" : '')));
        if ($defNC !== '') {
            $result['suggest']['domain'] = strtolower(str_replace(',dc=', '.', preg_replace('/^dc=/i', '', strtolower($defNC))));
            $result['suggest']['base'] = $defNC;
        }
    } catch (Throwable $e) {
        $hint = $cfg['verify_cert']
            ? 'Le certificat du contrôleur n\'est sans doute pas reconnu : décochez « Vérifier le certificat ».'
            : 'Vérifiez le mode de sécurité (LDAPS/StartTLS) et que le service LDAP du contrôleur est actif.';
        $add('ko', 'Connexion LDAP', $e->getMessage(), $hint);
        return $result;
    }

    // 4. authentification
    if ($cfg['user'] === '') {
        $add('ko', 'Authentification', 'aucun compte renseigné', 'Un simple compte utilisateur du domaine suffit (lecture seule).');
        return $result;
    }
    try {
        ad_bind($c, $cfg);
        $add('ok', 'Authentification', 'en tant que ' . $cfg['bind_dn']);
    } catch (RuntimeException $e) {
        $add('ko', 'Authentification', $cfg['bind_dn'] . ' : ' . $e->getMessage(), ad_bind_hint($e->getMessage(), (int)$e->getCode()));
        return $result;
    }

    // 5. base de recherche
    if ($cfg['base_dn'] === '' || !@ldap_read($c, $cfg['base_dn'], '(objectClass=*)', ['dn'])) {
        $hint = isset($result['suggest']['base']) ? 'Le contrôleur indique : ' . $result['suggest']['base'] . ' — vérifiez le nom de domaine.' : 'Vérifiez le nom de domaine.';
        $add('ko', 'Base de recherche', ($cfg['base_dn'] ?: '(vide)') . ' introuvable', $hint);
        return $result;
    }
    $add('ok', 'Base de recherche', $cfg['base_dn']);

    // 6. ordinateurs
    try {
        $computers = ldap_search_all($c, $cfg['base_dn'], $cfg['filter'], ['cn', 'distinguishedname', 'operatingsystem']);
    } catch (Throwable $e) {
        $add('ko', 'Recherche des ordinateurs', $e->getMessage(), 'Vérifiez le filtre dans les options avancées.');
        return $result;
    }
    $hosts = [];
    foreach (rows('SELECT hostname FROM agents') as $a) $hosts[strtolower(explode('.', $a['hostname'])[0])] = true;
    $ous = [];
    $matched = 0;
    foreach ($computers as $e) {
        $dn = ldap_attr($e, 'distinguishedname') ?? '';
        $cn = strtolower((string)ldap_attr($e, 'cn'));
        $parts = dn_split($dn);
        array_shift($parts);
        $ou = implode(',', $parts);
        $ous[$ou] ??= ['label' => dn_to_label($ou), 'count' => 0, 'matched' => 0, 'names' => []];
        $ous[$ou]['count']++;
        if (count($ous[$ou]['names']) < 6) $ous[$ou]['names'][] = ldap_attr($e, 'cn');
        if (isset($hosts[$cn])) { $ous[$ou]['matched']++; $matched++; }
    }
    ksort($ous);
    $result['preview'] = array_values($ous);
    $add(count($computers) ? 'ok' : 'ko', 'Ordinateurs trouvés',
        count($computers) . ' ordinateur(s) dans ' . count($ous) . ' OU/conteneur(s), ' . $matched . ' relié(s) à un agent OpenVigie',
        count($computers) ? '' : 'Aucun ordinateur sous cette base : élargissez-la (racine du domaine).');
    ldap_unbind($c);
    $result['ok'] = count($computers) > 0;
    return $result;
}

function ldap_test(): string
{
    $d = ad_diagnose(ad_config());
    $last = end($d['steps']);
    return ($d['ok'] ? 'Connexion réussie — ' : 'Échec : ') . $last['title'] . ' : ' . $last['detail'];
}

function ldap_sync(): array
{
    $cfg = ad_config();
    $c = ldap_connect_bind();
    $base = $cfg['base_dn'];
    $filter = $cfg['filter'];
    $syncGroups = setting('ldap_sync_groups', '0') === '1';
    $prefix = (string)setting('ldap_group_prefix', '');

    $computers = ldap_search_all($c, $base, $filter, ['cn', 'dnshostname', 'distinguishedname', 'memberof']);
    ldap_unbind($c);

    // index des agents par nom court en minuscules
    $byHost = [];
    foreach (rows('SELECT id, hostname FROM agents') as $a) {
        $short = strtolower(explode('.', $a['hostname'])[0]);
        $byHost[$short][] = (int)$a['id'];
    }

    $stats = ['computers' => count($computers), 'matched' => 0, 'ou_groups' => 0, 'sec_groups' => 0];
    $ouSeen = [];
    $secSeen = [];

    db_tx(function () use ($computers, $byHost, $syncGroups, $prefix, &$stats, &$ouSeen, &$secSeen) {
        q("DELETE FROM group_members WHERE source = 'ldap'");
        foreach ($computers as $e) {
            $dn = ldap_attr($e, 'distinguishedname') ?? ($e['dn'] ?? null);
            $cn = ldap_attr($e, 'cn');
            if (!$dn || !$cn) continue;
            $ids = $byHost[strtolower($cn)] ?? [];
            if (!$ids && ($fqdn = ldap_attr($e, 'dnshostname'))) {
                $ids = $byHost[strtolower(explode('.', $fqdn)[0])] ?? [];
            }
            // les groupes d'OU sont créés même sans agent, pour préparer les affectations
            $ouIds = [];
            foreach (ou_chain($dn, setting('ad_inherit', '1') === '1') as $ouDn) {
                $gid = ensure_ad_group('ad_ou', $ouDn);
                $ouIds[] = $gid;
                $ouSeen[$gid] = true;
            }
            $secIds = [];
            if ($syncGroups) {
                foreach (ldap_attr_all($e, 'memberof') as $gdn) {
                    $gcn = rdn_value(dn_split($gdn)[0] ?? '');
                    if ($prefix !== '' && stripos($gcn, $prefix) !== 0) continue;
                    $gid = ensure_ad_group('ad_group', $gdn);
                    $secIds[] = $gid;
                    $secSeen[$gid] = true;
                }
            }
            if (!$ids) continue;
            $stats['matched'] += count($ids);
            foreach ($ids as $aid) {
                db_update('agents', ['ad_dn' => $dn], 'id = ?', [$aid]);
                foreach (array_merge($ouIds, $secIds) as $gid) group_add_member($gid, $aid, 'ldap');
            }
        }
    });

    $stats['ou_groups'] = count($ouSeen);
    $stats['sec_groups'] = count($secSeen);
    setting_set('ldap_last_sync', (string)time());
    setting_set('ldap_last_result', json_encode($stats));
    return $stats;
}

/** La synchro LDAP est-elle configurée ? (utilisé par cron et l'interface) */
function ad_enabled(): bool
{
    return ad_config()['configured'] && setting('ad_enabled', '1') === '1';
}
