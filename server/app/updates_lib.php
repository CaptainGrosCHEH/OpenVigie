<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Mises à jour des logiciels : réglages, commandes de détection / mise à jour, interprétation des retours des agents

const UPDATE_MODES = [
    'window'    => 'Pendant une plage horaire',
    'shutdown'  => 'À l\'arrêt ou au redémarrage du poste',
    'immediate' => 'Dès qu\'une mise à jour est disponible',
];
const WEEKDAYS = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

/** Réglages transmis aux agents à chaque contact */
function update_config(): array
{
    $mode = setting('update_mode', 'window');
    return [
        'mode' => isset(UPDATE_MODES[$mode]) ? $mode : 'window',
        'start' => (string)setting('update_window_start', '12:00'),
        'end' => (string)setting('update_window_end', '14:00'),
        'days' => array_values(array_map('intval', array_filter(explode(',', (string)setting('update_window_days', '1,2,3,4,5'))))),
        'check_hours' => max(1, (int)setting('update_check_hours', 6)),
    ];
}

/** Résumé lisible du mode de mise à jour (console) */
function update_mode_label(): string
{
    $c = update_config();
    if ($c['mode'] === 'window') {
        $days = count($c['days']) === 7 || !$c['days'] ? 'tous les jours' : implode(', ', array_map(fn($d) => WEEKDAYS[$d] ?? $d, $c['days']));
        return 'entre ' . $c['start'] . ' et ' . $c['end'] . ' (' . $days . ')';
    }
    return mb_strtolower(UPDATE_MODES[$c['mode']]);
}

/** Le logiciel peut-il être maintenu à jour automatiquement ? (sinon : message expliquant pourquoi) */
function package_updatable(array $p): ?string
{
    $kind = $p['kind'] ?? 'custom';
    if ($kind === 'script') return 'Les logiciels installés par script ne peuvent pas être mis à jour automatiquement.';
    if (in_array($kind, ['winget', 'linux', 'brew'], true)) return null;
    if (trim((string)$p['version']) === '') return 'Indiquez le numéro de version du logiciel : l\'agent le compare à la version installée.';
    return null;
}

/** Commandes de détection et de mise à jour envoyées à l'agent */
function package_update_fields(array $p): array
{
    $kind = $p['kind'] ?? 'custom';
    $ref = trim((string)($p['ref'] ?? ''));
    $f = ['auto_update' => !empty($p['auto_update']) && package_updatable($p) === null, 'update_check' => '', 'update_marker' => '', 'update_cmd' => ''];
    switch ($kind) {
        case 'winget':
            $opts = '-e --accept-source-agreements --disable-interactivity';
            $f['update_check'] = '"{winget}" list --id ' . $ref . ' --upgrade-available ' . $opts;
            $f['update_marker'] = $ref;
            $up = '"{winget}" upgrade --id ' . $ref . ' ' . $opts . ' --silent --accept-package-agreements';
            $f['update_cmd'] = $up . ' --scope machine || ' . $up;
            break;
        case 'linux':
            $names = array_values(array_filter(preg_split('/\s+/', $ref)));
            $cond = implode('||', array_map(fn($n) => '$1=="' . $n . '"', $names));
            $dnfCond = implode('||', array_map(fn($n) => 'n=="' . $n . '"', $names));
            $list = implode(' ', $names);
            $f['update_check'] = 'if command -v apt >/dev/null; then apt list --upgradable 2>/dev/null | awk -F/ \'' . $cond . '\' | grep .; '
                . 'elif command -v dnf >/dev/null; then dnf -q check-update ' . $list . ' | awk \'{n=$1; sub(/\.[^.]*$/,"",n); if (' . $dnfCond . ') print}\' | grep .; else exit 1; fi';
            $f['update_cmd'] = 'if command -v apt-get >/dev/null; then DEBIAN_FRONTEND=noninteractive apt-get install -y --only-upgrade -o Dpkg::Options::=--force-confold ' . $list
                . '; elif command -v dnf >/dev/null; then dnf upgrade -y ' . $list . '; else zypper -n update ' . $list . '; fi';
            break;
        case 'brew':
            $q = escapeshellarg($ref);
            $brew = 'u=$(stat -f%Su /dev/console); b=$(ls /opt/homebrew/bin/brew /usr/local/bin/brew 2>/dev/null | head -1); '
                . '[ -n "$b" ] || exit 1; cd /tmp; sudo -u "$u" "$b"';
            $f['update_check'] = $brew . ' outdated --cask --greedy ' . $q . ' | grep .';
            $f['update_cmd'] = $brew . ' upgrade --cask --greedy ' . $q;
            break;
        // installeur envoyé / avancé : l'agent compare la version installée à celle du paquet et relance l'installeur
    }
    return $f;
}

/** Versions installée / disponible d'après la ligne renvoyée par l'agent */
function parse_update_detail(array $p, string $detail): array
{
    $d = trim($detail);
    $kind = $p['kind'] ?? 'custom';
    if ($kind === 'winget') {
        $t = preg_split('/\s+/', $d);
        foreach ($t as $i => $tok) {
            if (strcasecmp($tok, (string)$p['ref']) === 0 && isset($t[$i + 2])) return [$t[$i + 1], $t[$i + 2]];
        }
    } elseif ($kind === 'brew' && preg_match('/\(([^)]*)\)\s*[!<]=?\s*(\S+)/', $d, $m)) {
        return [$m[1], $m[2]];
    } elseif ($kind === 'linux') {
        $t = preg_split('/\s+/', $d);
        $from = preg_match('/from:\s*([^\]\s]+)/', $d, $m) ? $m[1] : '';
        return [$from, $t[1] ?? ''];
    } elseif (str_contains($d, '→')) {
        [$a, $b] = array_map('trim', explode('→', $d, 2));
        return [preg_match('/(\S+)$/', $a, $m) ? $m[1] : '', $b];
    }
    return ['', ''];
}

/** Crée les tâches « Mettre à jour maintenant » ; $agentIds null = tous les postes concernés */
function queue_package_update(array $pkg, ?array $agentIds = null, string $by = ''): int
{
    $sql = 'SELECT agent_id FROM package_updates WHERE package_id = ?';
    $args = [(int)$pkg['id']];
    if ($agentIds !== null) {
        if (!$agentIds) return 0;
        $sql .= ' AND agent_id IN (' . in_ph($agentIds) . ')';
        $args = array_merge($args, array_values($agentIds));
    }
    $n = 0;
    foreach (array_column(rows($sql, $args), 'agent_id') as $aid) {
        if (val("SELECT 1 FROM tasks WHERE agent_id = ? AND package_id = ? AND type = 'update' AND status IN ('pending','sent','running')", [$aid, $pkg['id']])) continue;
        create_task((int)$aid, 'update', ['name' => $pkg['name']], (int)$pkg['id']);
        $n++;
    }
    return $n;
}

/** Commande « tout mettre à jour » d'un poste (hors catalogue) */
function update_all_script(string $platform): array
{
    return match ($platform) {
        'windows' => ['cmd', 'winget upgrade --all --silent --accept-package-agreements --accept-source-agreements --disable-interactivity'],
        'linux' => ['sh', 'if command -v apt-get >/dev/null; then export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get -y -o Dpkg::Options::=--force-confold full-upgrade; elif command -v dnf >/dev/null; then dnf -y upgrade; else zypper -n update; fi'],
        default => ['sh', 'u=$(stat -f%Su /dev/console); b=$(ls /opt/homebrew/bin/brew /usr/local/bin/brew 2>/dev/null | head -1); cd /tmp; sudo -u "$u" "$b" upgrade --greedy'],
    };
}

/** Commande de mise à jour d'un logiciel hors catalogue (liste renvoyée par l'agent) */
function update_one_script(string $platform, string $source, string $ref): ?array
{
    if (!preg_match('/^[A-Za-z0-9._+@\-]{1,200}$/', $ref)) return null;
    if ($platform === 'windows') {
        $up = 'winget upgrade --id ' . $ref . ' -e --silent --accept-package-agreements --accept-source-agreements --disable-interactivity';
        return ['cmd', $up . ' --scope machine || ' . $up];
    }
    if ($platform === 'linux') {
        return ['sh', $source === 'dnf' ? 'dnf upgrade -y ' . $ref : 'DEBIAN_FRONTEND=noninteractive apt-get install -y --only-upgrade -o Dpkg::Options::=--force-confold ' . $ref];
    }
    return ['sh', 'u=$(stat -f%Su /dev/console); b=$(ls /opt/homebrew/bin/brew /usr/local/bin/brew 2>/dev/null | head -1); cd /tmp; sudo -u "$u" "$b" upgrade --greedy ' . escapeshellarg($ref)];
}

// ---- périmètre : logiciels du catalogue seulement, ou tous les logiciels des postes ----------

/** 'catalog' : seuls les logiciels déployés par OpenVigie sont suivis ; 'all' : tous les logiciels des postes */
function update_scope(): string { return setting('update_scope', 'catalog') === 'all' ? 'all' : 'catalog'; }

/** Logiciels jamais proposés à la mise à jour hors catalogue (composants mis à jour par leur éditeur, etc.) */
const UPDATE_IGNORE_DEFAULT = "Microsoft.EdgeWebView2Runtime\nMicrosoft.Edge\nMicrosoft.Edge.Beta\nMicrosoft.Teams.Classic\nMicrosoft.AppInstaller\nMicrosoft.UI.Xaml.2.8";

function update_ignored(): array
{
    $list = preg_split('/[\r\n,;]+/', (string)setting('update_ignore', UPDATE_IGNORE_DEFAULT));
    return array_flip(array_filter(array_map(fn($x) => strtolower(trim($x)), $list)));
}

/** Filtre une liste de lignes software_updates (clé 'ref') selon le périmètre et la liste des logiciels ignorés */
function visible_sw_updates(array $rows, bool $dropCatalog = true): array
{
    if (update_scope() !== 'all') return [];
    $ign = update_ignored();
    $cat = $dropCatalog ? array_flip(array_map('strtolower', array_filter(array_column(rows('SELECT ref FROM packages'), 'ref')))) : [];
    return array_values(array_filter($rows, fn($r) => !isset($ign[strtolower((string)$r['ref'])]) && !isset($cat[strtolower((string)$r['ref'])])));
}

/** Recalcule le nombre de mises à jour affiché pour un poste (ou tous) */
function recount_updates(?int $agentId = null): void
{
    $ids = $agentId ? [$agentId] : array_map('intval', array_column(rows('SELECT id FROM agents WHERE updates_at IS NOT NULL'), 'id'));
    foreach ($ids as $id) {
        $n = (int)val('SELECT COUNT(*) FROM package_updates WHERE agent_id = ?', [$id])
            + count(visible_sw_updates(rows('SELECT ref FROM software_updates WHERE agent_id = ?', [$id])));
        db_update('agents', ['updates_count' => $n], 'id = ?', [$id]);
    }
}

/** « Tout mettre à jour » sur un poste : logiciels du catalogue, et hors catalogue si le périmètre le prévoit (sauf ignorés) */
function update_everything(array $agent): int
{
    $n = 0;
    foreach (rows('SELECT p.* FROM package_updates u JOIN packages p ON p.id = u.package_id WHERE u.agent_id = ?', [$agent['id']]) as $p) {
        $n += queue_package_update($p, [(int)$agent['id']]);
    }
    $lines = [];
    foreach (visible_sw_updates(rows('SELECT * FROM software_updates WHERE agent_id = ?', [$agent['id']])) as $u) {
        if ($cmd = update_one_script($agent['platform'], (string)$u['source'], (string)$u['ref'])) $lines[] = $cmd[1];
    }
    if ($lines) {
        $shell = $agent['platform'] === 'windows' ? 'cmd' : 'sh';
        create_task((int)$agent['id'], 'script', ['shell' => $shell, 'script' => implode("\n", $lines), 'timeout' => 3600, 'name' => 'Mise à jour de ' . count($lines) . ' logiciel(s)']);
        $n += count($lines);
    }
    return $n;
}

function update_ignore_add(string $ref): void
{
    $cur = trim((string)setting('update_ignore', UPDATE_IGNORE_DEFAULT));
    if (isset(update_ignored()[strtolower($ref)])) return;
    setting_set('update_ignore', ($cur === '' ? '' : $cur . "\n") . $ref);
    recount_updates();
}
