<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Chiffrement des secrets stockés en base (mot de passe LDAP, mots de passe RustDesk)

function app_key(): string
{
    static $k = null;
    if ($k !== null) return $k;
    $f = cfg('data_dir') . '/secret.key';
    if (!is_file($f)) {
        file_put_contents($f, base64_encode(random_bytes(32)));
        @chmod($f, 0600);
    }
    $k = base64_decode(trim((string)file_get_contents($f)));
    if (strlen($k) !== 32) throw new RuntimeException('Clé data/secret.key invalide');
    return $k;
}

function enc(string $plain): string
{
    if ($plain === '') return '';
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function dec(?string $c): string
{
    if (!$c) return '';
    $raw = base64_decode($c, true);
    if ($raw === false || strlen($raw) < 29) return '';
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;
}
