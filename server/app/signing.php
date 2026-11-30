<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Signature des paquets, des commandes, des versions de l'agent et de la configuration RustDesk.
//
// La clé privée (ECDSA P-256) ne quitte jamais le poste de l'administrateur : elle est conservée dans un fichier
// chiffré par phrase de passe, chargée dans le navigateur au moment de signer. Le serveur ne connaît que la clé publique.
// Les agents retiennent la clé publique (épinglée) et refusent dès lors tout ce qui n'est pas signé par elle :
// un attaquant qui prendrait le contrôle du serveur ne pourrait pas faire exécuter de code sur le parc.

/** Types de tâches qui exécutent quelque chose sur le poste : signature obligatoire */
const SIGNED_TASK_TYPES = ['script', 'reboot', 'shutdown', 'uninstall_software', 'uninstall_agent'];
const COMMAND_VALIDITY = 7 * 86400;

function signing_pub(): string { return (string)setting('signing_pubkey', ''); }
function signing_enabled(): bool { return signing_pub() !== ''; }

function signing_fingerprint(?string $pub = null): string
{
    $pub = $pub ?? signing_pub();
    if ($pub === '') return '';
    return implode(':', str_split(strtoupper(substr(hash('sha256', base64_decode($pub)), 0, 32)), 4));
}

/** Vérifie une signature ECDSA P-256 / SHA-256 au format brut r||s (WebCrypto), en base64 */
function sig_verify(string $blob, string $sigB64, ?string $pub = null): bool
{
    $pub = $pub ?? signing_pub();
    $raw = base64_decode($sigB64, true);
    if ($pub === '' || $raw === false || strlen($raw) !== 64) return false;
    $int = function (string $b): string {
        $b = ltrim($b, "\0");
        if ($b === '' || ord($b[0]) & 0x80) $b = "\0" . $b;
        return "\x02" . chr(strlen($b)) . $b;
    };
    $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    $der = "\x30" . chr(strlen($seq)) . $seq;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($pub, 64, "\n") . "-----END PUBLIC KEY-----\n";
    return openssl_verify($blob, $der, $pem, OPENSSL_ALGO_SHA256) === 1;
}

function signed_blob(array $env): string
{
    return json_encode($env, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ---- paquets --------------------------------------------------------------------

/** Tout ce que l'agent exécute pour ce paquet (le reste — groupes, « maintenir à jour » — n'exécute rien de nouveau) */
function package_manifest(array $p): array
{
    $f = package_update_fields($p);
    return [
        'id' => (int)$p['id'], 'name' => (string)$p['name'], 'version' => (string)$p['version'],
        'has_file' => !empty($p['file_name']), 'file_name' => (string)$p['file_name'], 'sha256' => (string)$p['file_sha256'], 'size' => (int)$p['file_size'],
        'install_cmd' => (string)$p['install_cmd'], 'uninstall_cmd' => (string)$p['uninstall_cmd'],
        'detect_type' => (string)$p['detect_type'], 'detect_value' => (string)$p['detect_value'],
        'kind' => (string)($p['kind'] ?? 'custom'), 'shell' => ($p['kind'] ?? '') === 'script' ? (string)$p['ref'] : '',
        'update_check' => $f['update_check'], 'update_marker' => $f['update_marker'], 'update_cmd' => $f['update_cmd'],
    ];
}

function package_blob(array $p): string
{
    return signed_blob(['v' => 1, 'kind' => 'package', 'data' => package_manifest($p)]);
}

/** La signature enregistrée correspond-elle encore à la définition actuelle du paquet ? */
function package_signed(array $p): bool
{
    return !empty($p['manifest_sig']) && (string)$p['manifest_blob'] === package_blob($p) && sig_verify((string)$p['manifest_blob'], (string)$p['manifest_sig']);
}

// ---- commandes (scripts, redémarrage…) -------------------------------------------------

/** Appelé par create_task : la tâche attend une signature, regroupée avec les tâches identiques de la même requête */
function task_sign_request(string $type, array $payload): int
{
    static $requests = [];
    $key = $type . "\0" . json_encode($payload);
    if (!isset($requests[$key])) {
        $u = current_user();
        $requests[$key] = db_insert('sign_requests', [
            'kind' => 'command', 'status' => 'waiting', 'created_at' => time(), 'created_by' => $u['username'] ?? 'système',
            'summary' => mb_substr((TASK_TYPES[$type] ?? $type) . (!empty($payload['name']) ? ' — ' . $payload['name'] : ''), 0, 250),
        ]);
    }
    $GLOBALS['sign_needed'] = true;
    return $requests[$key];
}

/** Construit (une fois) l'enveloppe à signer d'une demande : commande, postes visés, validité */
function command_blob(array $req): string
{
    if (!empty($req['envelope'])) return (string)$req['envelope'];
    $tasks = rows('SELECT t.type, t.payload, a.uuid, a.hostname FROM tasks t JOIN agents a ON a.id = t.agent_id WHERE t.sign_id = ? ORDER BY a.hostname', [$req['id']]);
    if (!$tasks) return '';
    $payload = json_decode((string)$tasks[0]['payload'], true) ?: new stdClass();
    $blob = signed_blob(['v' => 1, 'kind' => 'command', 'data' => ['type' => $tasks[0]['type'], 'payload' => $payload],
        'targets' => array_map(fn($t) => substr(strtolower($t['uuid']), 0, 12), $tasks),
        'hosts' => array_slice(array_column($tasks, 'hostname'), 0, 2000),
        'nonce' => bin2hex(random_bytes(12)), 'iat' => time(), 'exp' => time() + COMMAND_VALIDITY]);
    db_update('sign_requests', ['envelope' => $blob], 'id = ?', [$req['id']]);
    return $blob;
}

// ---- version de l'agent -----------------------------------------------------------

function agent_release_data(): ?array
{
    $dir = cfg('agent_dir');
    $ver = is_file($dir . '/VERSION') ? trim((string)file_get_contents($dir . '/VERSION')) : '';
    if ($ver === '') return null;
    $files = [];
    foreach (glob($dir . '/vigie-agent-*') ?: [] as $f) {
        if (preg_match('/^vigie-agent-([a-z]+)-([a-z0-9]+)(\.exe)?$/', basename($f), $m)) {
            $files[$m[1] . '-' . $m[2]] = file_sha256_cached($f);
        }
    }
    ksort($files);
    return ['version' => $ver, 'files' => $files];
}

function agent_release_blob(): string
{
    $d = agent_release_data();
    return $d ? signed_blob(['v' => 1, 'kind' => 'agent', 'data' => $d]) : '';
}

function agent_release_signed(): bool
{
    $b = agent_release_blob();
    return $b !== '' && setting('agent_release_blob', '') === $b && sig_verify($b, (string)setting('agent_release_sig', ''));
}

// ---- configuration RustDesk ---------------------------------------------------------

function rustdesk_blob(): string
{
    return signed_blob(['v' => 1, 'kind' => 'rustdesk', 'data' => [
        'host' => (string)setting('rustdesk_host', ''), 'relay' => (string)setting('rustdesk_relay', ''),
        'api' => (string)setting('rustdesk_api', ''), 'key' => (string)setting('rustdesk_key', '')]]);
}

function rustdesk_signed(): bool
{
    $b = rustdesk_blob();
    return setting('rustdesk_blob', '') === $b && sig_verify($b, (string)setting('rustdesk_sig', ''));
}

// ---- ce qui attend une signature ----------------------------------------------------

function signing_todo(): array
{
    if (!signing_enabled()) return ['commands' => 0, 'packages' => 0, 'agent' => false, 'rustdesk' => false, 'total' => 0];
    $cmds = (int)val("SELECT COUNT(*) FROM sign_requests WHERE status = 'waiting'");
    $pk = 0;
    foreach (rows('SELECT * FROM packages') as $p) if (!package_signed($p)) $pk++;
    $agent = agent_release_data() !== null && !agent_release_signed();
    $rd = setting('rustdesk_host', '') !== '' && !rustdesk_signed();
    return ['commands' => $cmds, 'packages' => $pk, 'agent' => $agent, 'rustdesk' => $rd, 'total' => $cmds + $pk + (int)$agent + (int)$rd];
}

/** Chaîne des changements de clé (chacun signé par la clé précédente), transmise aux agents */
function signing_chain(): array
{
    return json_decode((string)setting('signing_chain', '[]'), true) ?: [];
}
