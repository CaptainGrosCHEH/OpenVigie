<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
function cfg(string $k, $d = null)
{
    return $GLOBALS['CONFIG'][$k] ?? $d;
}

function h($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function now(): int
{
    return time();
}

function rand_str(int $n = 16, string $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789'): string
{
    $s = '';
    $max = strlen($abc) - 1;
    for ($i = 0; $i < $n; $i++) $s .= $abc[random_int(0, $max)];
    return $s;
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function client_ip(): string
{
    if (cfg('trust_proxy') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function fmt_time(?int $ts): string
{
    return $ts ? date('d/m/Y H:i', $ts) : '—';
}

function fmt_ago(?int $ts): string
{
    if (!$ts) return 'jamais';
    $d = time() - $ts;
    if ($d < 60) return 'à l\'instant';
    if ($d < 3600) return 'il y a ' . intdiv($d, 60) . ' min';
    if ($d < 86400) return 'il y a ' . intdiv($d, 3600) . ' h';
    return 'il y a ' . intdiv($d, 86400) . ' j';
}

function fmt_duration(?int $s): string
{
    if (!$s) return '—';
    $j = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    $m = intdiv($s % 3600, 60);
    return ($j ? "{$j} j " : '') . ($h || $j ? "{$h} h " : '') . "{$m} min";
}

function fmt_bytes($b): string
{
    $b = (float)$b;
    if ($b <= 0) return '—';
    $u = ['o', 'Ko', 'Mo', 'Go', 'To', 'Po'];
    $i = (int)floor(log($b, 1024));
    $i = min($i, count($u) - 1);
    return number_format($b / (1024 ** $i), $i ? 1 : 0, ',', ' ') . ' ' . $u[$i];
}

function pct_bar($v, ?float $warn = 80, ?float $crit = 90): string
{
    if ($v === null || $v === '') return '<span class="muted">—</span>';
    $v = (float)$v;
    $cls = $v >= $crit ? 'crit' : ($v >= $warn ? 'warn' : 'ok');
    return '<div class="bar ' . $cls . '" title="' . round($v, 1) . ' %"><span style="width:' .
        min(100, max(0, $v)) . '%"></span><em>' . round($v) . '%</em></div>';
}

function url(string $page, array $params = []): string
{
    return 'index.php?' . http_build_query(['p' => $page] + $params);
}

function redirect(string $u): never
{
    // des commandes viennent d'être créées et attendent une signature : on passe par la page de signature
    if (!empty($GLOBALS['sign_needed']) && !str_contains($u, 'p=sign')) {
        $u = url('sign', ['next' => $u]);
    }
    header('Location: ' . $u);
    exit;
}

function back(string $fallback = 'index.php'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    redirect($ref !== '' && parse_url($ref, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') ? $ref : $fallback);
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
        http_response_code(400);
        exit('Jeton CSRF invalide — rechargez la page.');
    }
}

function post(string $k, string $d = ''): string
{
    $v = $_POST[$k] ?? $d;
    return is_string($v) ? trim($v) : $d;
}

function current_user(): ?array
{
    static $u = false;
    if ($u === false) {
        $idle = (int)cfg('session_idle', 8 * 3600);
        if (!empty($_SESSION['uid']) && (time() - (int)($_SESSION['seen'] ?? 0) > $idle || time() - (int)($_SESSION['born'] ?? 0) > max($idle, 24 * 3600))) {
            $_SESSION = []; // session expirée : reconnexion
        }
        if (!empty($_SESSION['uid'])) $_SESSION['seen'] = time();
        $u = !empty($_SESSION['uid']) ? row('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]) : null;
    }
    return $u;
}

const ROLES = ['viewer' => 1, 'tech' => 2, 'admin' => 3];
const ROLE_LABELS = ['viewer' => 'Lecture seule', 'tech' => 'Technicien', 'admin' => 'Administrateur'];

function can(string $role): bool
{
    $u = current_user();
    return $u && (ROLES[$u['role']] ?? 0) >= (ROLES[$role] ?? 99);
}

function require_role(string $role): void
{
    if (!can($role)) {
        http_response_code(403);
        flash('Action non autorisée pour votre rôle.', 'err');
        back();
    }
}

function audit(string $action, string $details = ''): void
{
    db_insert('audit_log', [
        'ts' => time(),
        'username' => current_user()['username'] ?? 'système',
        'ip' => client_ip(),
        'action' => $action,
        'details' => mb_substr($details, 0, 2000),
    ]);
}

function online_seconds(): int
{
    return max(180, (int)setting('heartbeat_interval', 60) * 3);
}

function is_online(array $a): bool
{
    return !empty($a['last_seen']) && $a['last_seen'] >= time() - online_seconds();
}

const PLATFORMS = ['windows' => 'Windows', 'linux' => 'Linux', 'macos' => 'macOS'];

function platform_badge(?string $p): string
{
    $label = PLATFORMS[$p] ?? ($p ?: '?');
    return '<span class="os os-' . h($p) . '">' . h($label) . '</span>';
}

function status_badge(string $s): string
{
    $labels = [
        'pending' => 'En attente', 'sent' => 'Envoyée', 'success' => 'Succès', 'failed' => 'Échec',
        'timeout' => 'Expirée', 'cancelled' => 'Annulée', 'installed' => 'Installé', 'absent' => 'Absent',
        'compliant' => 'Conforme', 'running' => 'En cours', 'cancelling' => 'Arrêt demandé', 'unsigned' => 'À signer',
        'scheduled' => 'À l\'arrêt du poste',
    ];
    $cls = in_array($s, ['success', 'installed', 'absent', 'compliant'], true) ? 'ok'
        : (in_array($s, ['failed', 'timeout'], true) ? 'crit' : ($s === 'running' || $s === 'cancelling' || $s === 'unsigned' ? 'warn' : 'info'));
    return '<span class="badge ' . $cls . '">' . h($labels[$s] ?? $s) . '</span>';
}

const TASK_TYPES = [
    'package' => 'Paquet', 'policy' => 'Politique', 'script' => 'Script', 'inventory' => 'Inventaire',
    'reboot' => 'Redémarrage', 'shutdown' => 'Arrêt', 'rustdesk' => 'RustDesk', 'logs' => 'Journal de l\'agent', 'uninstall_software' => 'Désinstallation',
    'update' => 'Mise à jour', 'refresh_ou' => 'Actualisation de l\'OU', 'uninstall_agent' => 'Désinstallation de l\'agent',
];

function create_task(int $agentId, string $type, array $payload = [], ?int $packageId = null): int
{
    // signature activée : les commandes qui exécutent quelque chose attendent la signature de l'administrateur
    $signId = signing_enabled() && in_array($type, SIGNED_TASK_TYPES, true) ? task_sign_request($type, $payload) : null;
    return db_insert('tasks', [
        'agent_id' => $agentId,
        'type' => $type,
        'package_id' => $packageId,
        'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'sign_id' => $signId,
        'status' => $signId ? 'unsigned' : 'pending',
        'created_at' => time(),
        'created_by' => current_user()['username'] ?? 'système',
    ]);
}

function delete_agent(int $id): void
{
    db_tx(function () use ($id) {
        foreach (['group_members', 'package_state', 'tasks', 'software', 'metrics', 'metrics_hourly', 'alerts', 'package_updates', 'software_updates', 'package_exclusions', 'notify_queue', 'agent_processes'] as $t) {
            q("DELETE FROM $t WHERE agent_id = ?", [$id]);
        }
        q('DELETE FROM agents WHERE id = ?', [$id]);
    });
}

function truncate_text(?string $s, int $max = 65536): string
{
    $s = (string)$s;
    return strlen($s) > $max ? substr($s, 0, $max) . "\n…[tronqué]" : $s;
}

/** Remplace les caractères non UTF-8 (sortie de commandes Windows en CP850…) */
function utf8_clean(?string $s): string
{
    $s = (string)$s;
    if (mb_check_encoding($s, 'UTF-8')) return $s;
    return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}

function fmt_rate($bps): string
{
    if ($bps === null || $bps === '') return '—';
    $bits = (float)$bps * 8;
    foreach ([[1e9, 'Gbit/s'], [1e6, 'Mbit/s'], [1e3, 'kbit/s']] as [$d, $u]) {
        if ($bits >= $d) return number_format($bits / $d, $bits / $d < 10 ? 1 : 0, ',', ' ') . ' ' . $u;
    }
    return number_format($bits, 0, ',', ' ') . ' bit/s';
}

/** Barre de conformité : verte à 100 %, orange au-dessus de 80 %, rouge en dessous */
function compliance_bar(float $pct, string $title = ''): string
{
    $cls = $pct >= 99.5 ? 'ok' : ($pct >= 80 ? 'warn' : 'crit');
    return '<div class="bar ' . $cls . '" title="' . h($title) . '"><span style="width:' . min(100, max(0, $pct)) . '%"></span><em>' . floor($pct) . '%</em></div>';
}

/** Code de retour lisible (codes Windows Installer, NTSTATUS, winget, codes internes de l'agent) */
function exit_code_label(int $code): string
{
    $known = [
        0 => 'succès', 1 => 'erreur', 2 => 'fichier introuvable', 5 => 'accès refusé', 87 => 'paramètre incorrect',
        740 => 'élévation requise', 1602 => 'annulé par l\'utilisateur', 1603 => 'erreur fatale d\'installation (MSI)',
        1618 => 'une autre installation est en cours', 1619 => 'paquet MSI introuvable', 1620 => 'paquet MSI invalide',
        1625 => 'interdit par une stratégie', 1633 => 'plateforme non prise en charge', 1638 => 'une autre version est déjà installée',
        1641 => 'succès, redémarrage lancé', 3010 => 'succès, redémarrage nécessaire', 100 => 'erreur apt (paquet introuvable ou dépôt inaccessible ?)',
        -1 => 'impossible de lancer la commande', -2 => 'délai dépassé, processus arrêté', -3 => 'arrêtée par l\'administrateur',
    ];
    $u = $code & 0xFFFFFFFF;
    $ntstatus = [
        0xC0000135 => 'DLL introuvable : le programme n\'a pas pu démarrer', 0xC0000005 => 'violation d\'accès (plantage)',
        0xC0000142 => 'échec d\'initialisation du programme', 0xC000013A => 'interrompu (Ctrl+C)', 0xC0000409 => 'plantage (dépassement de pile)',
        0x8A15002B => 'winget : déjà installé, aucune mise à jour', 0x8A150014 => 'winget : paquet introuvable',
        0x8A150011 => 'winget : erreur d\'installation', 0x8A15000F => 'winget : source indisponible (réseau ?)',
        0x8A150061 => 'winget : non disponible pour ce contexte (portée machine ?)', 0x80070005 => 'accès refusé',
        0x80070002 => 'fichier introuvable',
    ];
    $label = $known[$code] ?? ($ntstatus[$u] ?? '');
    $num = ($code < 0 && $code >= -10) || $u <= 0x7FFFFFFF ? (string)$code : sprintf('0x%08X', $u);
    return '<span class="mono">' . h($num) . '</span>' . ($label !== '' ? ' <span class="muted">' . h($label) . '</span>' : '');
}

/** Dernière version de l'agent publiée sur le serveur (data/agent/VERSION) */
function agent_latest_version(): string
{
    static $v = null;
    if ($v === null) {
        $f = cfg('agent_dir') . '/VERSION';
        $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
    }
    return $v;
}

function agent_version_cell(?string $ver): string
{
    $latest = agent_latest_version();
    if ($latest === '' || $ver === null || $ver === '' || $ver === $latest) return h($ver);
    return h($ver) . ' <span class="badge warn" title="La version ' . h($latest) . ' est publiée : mise à jour automatique en attente">→ ' . h($latest) . '</span>';
}

/** Programme la désinstallation d'un logiciel (nom exact de l'inventaire) ; renvoie les avertissements */
function queue_software_uninstall(int $agentId, string $name): array
{
    create_task($agentId, 'uninstall_software', ['name' => $name]);
    // un logiciel attendu par un groupe serait réinstallé par la politique de déploiement
    $warn = [];
    $agent = row('SELECT * FROM agents WHERE id = ?', [$agentId]);
    foreach (desired_packages($agent) as $p) {
        if ($p['action'] !== 'install') continue;
        $key = $p['detect_type'] === 'software' && $p['detect_value'] !== '' ? $p['detect_value'] : $p['name'];
        if (stripos($name, $key) !== false || stripos($key, $name) !== false) {
            $warn[] = '« ' . $p['name'] . ' » est attendu par un groupe de ce poste : il sera réinstallé. Retirez son affectation au groupe ou passez-la en « Désinstallé ».';
        }
    }
    return array_unique($warn);
}

/** Choix proposés pour l'alerte « hors ligne » (minutes ; 0 = jamais) */
const OFFLINE_CHOICES = [5 => '5 min', 15 => '15 min', 30 => '30 min', 60 => '1 h', 240 => '4 h', 720 => '12 h',
    1440 => '24 h', 2880 => '2 jours', 10080 => '7 jours', 0 => 'Jamais'];

function offline_label(int $min): string
{
    if ($min <= 0) return 'jamais';
    return OFFLINE_CHOICES[$min] ?? ($min % 1440 === 0 ? ($min / 1440) . ' j' : ($min % 60 === 0 ? ($min / 60) . ' h' : $min . ' min'));
}

/** Délai d'alerte effectif d'un poste (réglage du poste, sinon valeur par défaut) */
function agent_offline_minutes(array $a): int
{
    return ($a['offline_minutes'] ?? null) === null ? (int)setting('offline_minutes', 15) : (int)$a['offline_minutes'];
}

/** Liste déroulante du délai d'alerte ($current : null = défaut) */
function offline_select(string $name, $current): string
{
    $def = (int)setting('offline_minutes', 15);
    $h = '<select name="' . h($name) . '"><option value="default"' . ($current === null ? ' selected' : '') . '>Par défaut (' . h(offline_label($def)) . ')</option>';
    $choices = OFFLINE_CHOICES;
    if ($current !== null && !isset($choices[(int)$current])) $choices[(int)$current] = offline_label((int)$current);
    foreach ($choices as $m => $l) {
        $h .= '<option value="' . $m . '"' . ($current !== null && (int)$current === $m ? ' selected' : '') . '>' . h($l === 'Jamais' ? 'Jamais d\'alerte' : 'Après ' . $l) . '</option>';
    }
    return $h . '</select>';
}

/** Applique un choix « default » / minutes à des postes */
function set_offline_minutes(array $ids, string $choice): void
{
    if (!$ids) return;
    $v = $choice === 'default' ? null : max(0, (int)$choice);
    q('UPDATE agents SET offline_minutes = ? WHERE id IN (' . in_ph($ids) . ')', array_merge([$v], $ids));
    // alerte devenue sans objet : fermée sans notification
    foreach ($ids as $id) {
        $a = row('SELECT id, last_seen, offline_minutes FROM agents WHERE id = ?', [$id]);
        $m = agent_offline_minutes($a);
        if ($m <= 0 || (int)$a['last_seen'] >= time() - $m * 60) {
            q("UPDATE alerts SET resolved_at = ? WHERE agent_id = ? AND type = 'offline' AND resolved_at IS NULL", [time(), $id]);
        }
    }
}

/**
 * Étalement (secondes) des déploiements déclenchés pour tout le parc :
 * réglage explicite, sinon ≈ 1 s pour 5 postes (1000 postes → 200 s), plafonné à 15 min.
 */
function deploy_spread(): int
{
    $v = setting('deploy_spread', '');
    if ($v !== '' && $v !== null) return max(0, (int)$v);
    static $n = null;
    $n ??= (int)val('SELECT COUNT(*) FROM agents');
    return $n < 50 ? 0 : min(900, intdiv($n, 5));
}

/** Icône du type de poste d'après le châssis / le modèle */
function device_icon(?string $chassis, ?string $model = ''): string
{
    $ch = strtolower((string)$chassis);
    if (str_contains($ch, 'portable') || str_contains($ch, 'convertible') || str_contains($ch, 'tablette') || str_contains($ch, 'laptop') || str_contains($ch, 'notebook')) return '💻';
    if (str_contains($ch, 'serveur') || str_contains($ch, 'server') || str_contains($ch, 'rack')) return '🗄';
    if (str_contains($ch, 'vm') || stripos((string)$model, 'virtual') !== false || stripos((string)$model, 'vmware') !== false) return '☁';
    return '🖥';
}

/** Jauge circulaire (SVG) : pourcentage + libellé, colorée selon les seuils */
function gauge_ring($pct, string $label, string $sub = ''): string
{
    $v = $pct === null ? null : max(0, min(100, (float)$pct));
    $r = 26; $c = 2 * M_PI * $r;
    $col = $v === null ? '#cfd5e1' : ($v >= 90 ? '#d03b3b' : ($v >= 80 ? '#e09a1a' : '#2a78d6'));
    $dash = $v === null ? 0 : $c * $v / 100;
    return '<div class="gauge" title="' . h($label . ($v === null ? ' : —' : ' : ' . round($v) . ' %')) . '"><svg viewBox="0 0 64 64" width="64" height="64">'
        . '<circle cx="32" cy="32" r="' . $r . '" fill="none" stroke="#eef1f6" stroke-width="6"/>'
        . '<circle cx="32" cy="32" r="' . $r . '" fill="none" stroke="' . $col . '" stroke-width="6" stroke-linecap="round" stroke-dasharray="' . round($dash, 1) . ' ' . round($c, 1) . '" transform="rotate(-90 32 32)"/>'
        . '<text x="32" y="36.5" text-anchor="middle" font-size="14" font-weight="600" fill="currentColor">' . ($v === null ? '—' : round($v)) . '</text></svg>'
        . '<span>' . h($label) . '</span>' . ($sub !== '' ? '<small>' . h($sub) . '</small>' : '') . '</div>';
}

/** SHA-256 d'un fichier, mis en cache à côté de lui (évite de relire 7 Mo à chaque contact d'agent) */
function file_sha256_cached(string $path): string
{
    clearstatcache(true, $path);
    $key = filemtime($path) . ':' . filesize($path);
    $cache = $path . '.sha256';
    $c = is_file($cache) ? explode(' ', trim((string)@file_get_contents($cache))) : [];
    if (count($c) === 2 && $c[0] === $key && strlen($c[1]) === 64) return $c[1];
    $h = hash_file('sha256', $path);
    @file_put_contents($cache . '.tmp', $key . ' ' . $h) && @rename($cache . '.tmp', $cache);
    return $h;
}

/** Nom de poste envoyé par un agent : caractères d'un nom d'hôte uniquement (il apparaît dans les e-mails, Teams, webhooks) */
function clean_hostname(string $h): string
{
    $h = preg_replace('/[^\p{L}\p{N}._-]/u', '', utf8_clean($h)) ?? '';
    return mb_substr($h, 0, 255) ?: 'inconnu';
}

/** Ligne CSV sans formule : une cellule venue d'un poste commençant par = + - @ serait exécutée par Excel */
function csv_safe(array $row): array
{
    return array_map(fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v) ? "'" . $v : $v, $row);
}

/**
 * Adresse du code source proposé aux utilisateurs de la console (AGPL-3.0, article 13).
 * Si vous modifiez OpenVigie, publiez vos modifications et indiquez leur adresse dans config.php ('source_url').
 */
const SOURCE_URL = 'https://github.com/CaptainGrosCHEH/openvigie';

function source_url(): string
{
    return (string)cfg('source_url', SOURCE_URL);
}

/**
 * Fiche existante pour un poste qui s'enrôle.
 * - identifiant matériel (« hw:<UUID SMBIOS> », agents 0.7.3+) : propre à chaque machine ;
 * - sinon ancien identifiant (MachineGuid, /etc/machine-id) : partagé par les postes issus d'une même image
 *   disque sans sysprep. Il ne suffit que si le nom du poste est le même : un clone renommé obtient sa propre
 *   fiche au lieu de reprendre celle d'un autre (ce qui les faisait se réenrôler à tour de rôle).
 */
function enroll_match(string $machineId, string $legacyId, string $hostname): ?array
{
    if ($machineId !== '' && str_starts_with($machineId, 'hw:')) {
        $r = row('SELECT id, hostname, last_seen, public_ip FROM agents WHERE machine_id = ?', [$machineId]);
        // UUID en double (cartes mères à UUID d'usine identique) : une fiche active à l'instant sous un autre nom,
        // depuis une autre adresse, est celle d'une autre machine
        if ($r && !(strcasecmp((string)$r['hostname'], $hostname) !== 0 && (int)$r['last_seen'] > time() - 900
            && (string)$r['public_ip'] !== client_ip())) return $r;
        if ($r) return null;
    }
    $old = str_starts_with($machineId, 'hw:') ? $legacyId : $machineId;
    if ($old === '') return null;
    foreach (rows('SELECT id, hostname, machine_id FROM agents WHERE machine_id = ?', [$old]) as $r) {
        if (strcasecmp((string)$r['hostname'], $hostname) === 0) return $r;
    }
    return null;
}
