<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Notifications : e-mail (SMTP), Microsoft Teams (Workflows) et webhook générique.
// Les alertes retenues sont mises en file d'attente puis envoyées par la tâche cron (chaque minute) :
// une page web ou un contact d'agent n'attend jamais un serveur de messagerie. Au-delà de quelques
// messages en attente, un récapitulatif unique est envoyé au lieu d'une avalanche.

const NOTIFY_EVENTS = [
    'disk'     => ['Disque plein', '1'],
    'offline'  => ['Poste hors ligne', 'critical'], // all | critical | 0
    'backup'   => ['Sauvegarde du serveur en échec ou absente', '1'],
    'deploy'   => ['Échec répété d\'un déploiement', '0'],
    'critical' => ['Toute autre alerte critique', '1'],
    'other'    => ['Autres alertes (services arrêtés, synchronisation AD, réenrôlement…)', '0'],
];
const NOTIFY_DIGEST_OVER = 6; // au-delà : un seul message récapitulatif

/** Catégorie d'une alerte */
function notify_event_of(string $type, string $level): string
{
    if ($type === 'disk' || $type === 'offline' || $type === 'backup') return $type;
    if (str_starts_with($type, 'deploy_')) return 'deploy';
    return $level === 'critical' ? 'critical' : 'other';
}

function notify_channels(): array
{
    $c = [];
    if (setting('smtp_host', '') !== '' && notify_recipients()) $c[] = 'email';
    if (setting('teams_url', '') !== '') $c[] = 'teams';
    if (setting('webhook_url', '') !== '') $c[] = 'webhook';
    return $c;
}

function notify_recipients(): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)setting('notify_to', ''))),
        fn($m) => filter_var($m, FILTER_VALIDATE_EMAIL)));
}

/** L'alerte doit-elle être notifiée ? */
function notify_wanted(string $event, ?int $agentId): bool
{
    $v = (string)setting('notify_ev_' . $event, NOTIFY_EVENTS[$event][1] ?? '0');
    if ($event === 'offline') {
        if ($v === 'all') return true;
        if ($v === 'critical') return $agentId !== null && (int)val('SELECT critical FROM agents WHERE id = ?', [$agentId]) === 1;
        return false;
    }
    return $v === '1';
}

/** Met une notification en file d'attente (appelé par alert_raise / alert_resolve) */
function notify_queue(string $event, string $level, ?int $agentId, string $alertType, string $title, string $body): void
{
    if (!notify_channels()) return;
    if ($event !== 'resolved' && $event !== 'test' && !notify_wanted($event, $agentId)) return;
    db_insert('notify_queue', [
        'created_at' => time(), 'event' => $event, 'level' => $level, 'agent_id' => $agentId,
        'alert_key' => ($agentId ?? 0) . ':' . $alertType,
        'title' => mb_substr($title, 0, 255), 'body' => mb_substr($body, 0, 2000), 'attempts' => 0,
    ]);
}

/** Lien vers la console */
function notify_link(?int $agentId): string
{
    $base = rtrim((string)setting('server_url', ''), '/');
    if ($base === '') return '';
    return $base . '/index.php?p=' . ($agentId ? 'agent&id=' . $agentId : 'alerts');
}

/** Envoi de la file (cron) */
function notify_flush(): void
{
    $rows = rows('SELECT * FROM notify_queue WHERE sent_at IS NULL ORDER BY id LIMIT 200');
    if (!$rows) return;
    $channels = notify_channels();
    if (!$channels) {
        q('UPDATE notify_queue SET sent_at = ?, error = ? WHERE sent_at IS NULL', [time(), 'aucun canal configuré']);
        return;
    }
    $ids = array_column($rows, 'id');
    if (count($rows) > NOTIFY_DIGEST_OVER) {
        $crit = count(array_filter($rows, fn($r) => $r['level'] === 'critical'));
        $lines = [];
        foreach (array_slice($rows, 0, 60) as $r) $lines[] = notify_icon($r) . ' ' . $r['title'] . ' — ' . $r['body'];
        if (count($rows) > 60) $lines[] = '… et ' . (count($rows) - 60) . ' autre(s)';
        $msgs = [[
            'ids' => $ids, 'level' => $crit ? 'critical' : 'warning', 'agent_id' => null,
            'title' => count($rows) . ' alertes OpenVigie' . ($crit ? " (dont $crit critique" . ($crit > 1 ? 's' : '') . ')' : ''),
            'body' => implode("\n", $lines),
        ]];
    } else {
        $msgs = array_map(fn($r) => ['ids' => [$r['id']], 'level' => $r['event'] === 'resolved' ? 'ok' : $r['level'],
            'agent_id' => $r['agent_id'] ? (int)$r['agent_id'] : null, 'title' => notify_icon($r) . ' ' . $r['title'], 'body' => $r['body']], $rows);
    }
    foreach ($msgs as $m) {
        $errors = [];
        foreach ($channels as $ch) {
            try { notify_send($ch, $m['title'], $m['body'], $m['level'], notify_link($m['agent_id'])); }
            catch (Throwable $e) { $errors[] = "$ch : " . $e->getMessage(); }
        }
        $err = $errors ? mb_substr(implode(' · ', $errors), 0, 500) : null;
        $ph = in_ph($m['ids']);
        // un canal en échec n'empêche pas les autres ; nouvel essai (tous canaux) si tous ont échoué, 5 fois au plus
        if ($errors && count($errors) === count($channels)) {
            q("UPDATE notify_queue SET attempts = attempts + 1, error = ? WHERE id IN ($ph)", array_merge([$err], $m['ids']));
            q("UPDATE notify_queue SET sent_at = ? WHERE id IN ($ph) AND attempts >= 5", array_merge([time()], $m['ids']));
        } else {
            q("UPDATE notify_queue SET sent_at = ?, error = ? WHERE id IN ($ph)", array_merge([time(), $err], $m['ids']));
        }
    }
    q('DELETE FROM notify_queue WHERE created_at < ?', [time() - 30 * 86400]);
}

function notify_icon(array $r): string
{
    if ($r['event'] === 'resolved') return '🟢';
    if ($r['event'] === 'test') return '🔔';
    return $r['level'] === 'critical' ? '🔴' : '🟠';
}

/** Neutralise les liens Markdown / Slack dans un texte venu en partie des postes (Teams, webhooks) */
function notify_plain(string $s): string
{
    return str_replace(['](', '<', '>'], ['] (', '‹', '›'], $s);
}

/** Envoi sur un canal ; lève une exception en cas d'échec */
function notify_send(string $channel, string $title, string $body, string $level, string $link = ''): void
{
    switch ($channel) {
        case 'email':
            $text = $body . ($link ? "\n\n$link" : '') . "\n\n-- \nOpenVigie · " . setting('server_url', '');
            $color = ['critical' => '#c62828', 'ok' => '#2e7d32'][$level] ?? '#ef6c00';
            $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#222">'
                . '<div style="border-left:4px solid ' . $color . ';padding:4px 12px;margin-bottom:12px"><b style="font-size:16px">' . h($title) . '</b></div>'
                . '<div style="white-space:pre-wrap">' . h($body) . '</div>'
                . ($link ? '<p><a href="' . h($link) . '" style="display:inline-block;background:#1565c0;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">Ouvrir dans OpenVigie</a></p>' : '')
                . '<p style="color:#888;font-size:12px">OpenVigie — notification automatique</p></div>';
            smtp_send(notify_recipients(), $title, $text, $html);
            return;
        case 'teams':
            $card = [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => [
                    ['type' => 'TextBlock', 'text' => notify_plain($title), 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true,
                     'color' => ['critical' => 'Attention', 'ok' => 'Good'][$level] ?? 'Warning'],
                    ['type' => 'TextBlock', 'text' => str_replace("\n", "\n\n", notify_plain($body)), 'wrap' => true],
                ],
            ];
            if ($link) $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => 'Ouvrir dans OpenVigie', 'url' => $link]];
            http_post_json((string)setting('teams_url'), ['type' => 'message', 'attachments' => [
                ['contentType' => 'application/vnd.microsoft.card.adaptive', 'contentUrl' => null, 'content' => $card]]]);
            return;
        case 'webhook':
            $text = notify_plain($title . "\n" . $body) . ($link ? "\n$link" : '');
            http_post_json((string)setting('webhook_url'), ['text' => $text, 'content' => mb_substr($text, 0, 1900)]);
            return;
    }
}

function http_post_json(string $url, array $payload): void
{
    if (!preg_match('#^https?://#i', $url)) throw new RuntimeException('adresse invalide');
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'timeout' => 10, 'ignore_errors' => true,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    if ($res === false && !$status) throw new RuntimeException('serveur injoignable');
    if ($status >= 300) throw new RuntimeException("HTTP $status " . mb_substr(trim(strip_tags((string)$res)), 0, 150));
}

// ---- client SMTP minimal (STARTTLS / TLS implicite, AUTH LOGIN) -------------------------------

function smtp_send(array $to, string $subject, string $text, string $html = ''): void
{
    if (!$to) throw new RuntimeException('aucun destinataire');
    $host = (string)setting('smtp_host', '');
    $secure = (string)setting('smtp_secure', 'starttls'); // starttls | ssl | none
    $port = (int)setting('smtp_port', $secure === 'ssl' ? '465' : '587');
    $from = filter_var((string)setting('smtp_from', ''), FILTER_VALIDATE_EMAIL) ?: 'openvigie@' . (parse_url((string)setting('server_url', ''), PHP_URL_HOST) ?: 'localhost');
    // certificat vérifié, sauf case « serveur interne à certificat auto-signé » cochée
    $strict = setting('smtp_insecure', '0') !== '1';
    $ctx = stream_context_create(['ssl' => ['verify_peer' => $strict, 'verify_peer_name' => $strict,
        'allow_self_signed' => !$strict, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("connexion à $host:$port impossible ($errstr)");
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): array {
        $lines = '';
        while (($l = fgets($fp, 1024)) !== false) {
            $lines .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') break;
        }
        return [(int)substr($lines, 0, 3), trim($lines)];
    };
    $cmd = function (?string $line, array $ok) use ($fp, $read): string {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        [$code, $msg] = $read();
        if (!in_array($code, $ok, true)) {
            $shown = $line !== null && preg_match('/^(AUTH|[A-Za-z0-9+\/=]{8,}$)/', $line) ? '(authentification)' : ($line ?? 'connexion');
            throw new RuntimeException("$shown → " . mb_substr($msg, 0, 200));
        }
        return $msg;
    };
    try {
        $cmd(null, [220]);
        $ehloName = gethostname() ?: 'openvigie';
        $caps = $cmd("EHLO $ehloName", [250]);
        if ($secure === 'starttls') {
            if (stripos($caps, 'STARTTLS') === false) throw new RuntimeException('le serveur ne propose pas STARTTLS');
            $cmd('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('négociation TLS impossible (certificat ?)');
            }
            $caps = $cmd("EHLO $ehloName", [250]);
        }
        $user = (string)setting('smtp_user', '');
        if ($user !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode($user), [334]);
            $cmd(base64_encode(dec((string)setting('smtp_pass', ''))), [235]);
        }
        $cmd('MAIL FROM:<' . $from . '>', [250]);
        foreach ($to as $rcpt) $cmd('RCPT TO:<' . $rcpt . '>', [250, 251]);
        $cmd('DATA', [354]);
        $b = 'b' . bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . date('r'),
            'From: ' . mb_encode_mimeheader('OpenVigie', 'UTF-8') . ' <' . $from . '>',
            'To: ' . implode(', ', $to),
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (explode('@', $from)[1] ?? 'openvigie') . '>',
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
            'X-Mailer: OpenVigie',
        ];
        if ($html !== '') {
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
            $bodyMsg = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($text)) . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($html)) . "--$b--\r\n";
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $bodyMsg = chunk_split(base64_encode($text));
        }
        // base64 : aucune ligne ne commence par un point, pas de « dot-stuffing » nécessaire
        fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $bodyMsg . "\r\n.\r\n");
        $cmd(null, [250]);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

/** État de la dernière sauvegarde nocturne (bin/backup.php) */
function backup_status(): ?array
{
    $b = json_decode((string)@file_get_contents(cfg('data_dir') . '/backup.status'), true);
    return is_array($b) ? $b : null;
}
