<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Réception d'un installeur par morceaux (contourne les limites upload_max_filesize / post_max_size)
header('Content-Type: application/json; charset=utf-8');

function up_out(array $d, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!can('tech')) up_out(['ok' => false, 'error' => 'Droits insuffisants'], 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') up_out(['ok' => false, 'error' => 'POST requis'], 405);

$id = (string)($_POST['upload_id'] ?? '');
$offset = (int)($_POST['offset'] ?? -1);
$total = (int)($_POST['total'] ?? 0);
$name = basename((string)($_POST['name'] ?? ''));
if (!preg_match('/^[a-f0-9]{32}$/', $id) || $offset < 0 || $total <= 0 || $name === '') up_out(['ok' => false, 'error' => 'Paramètres invalides'], 400);

$chunk = $_FILES['chunk'] ?? null;
if (!$chunk || $chunk['error'] !== UPLOAD_ERR_OK) {
    up_out(['ok' => false, 'error' => 'Morceau non reçu (code ' . ($chunk['error'] ?? '?') . ')'], 400);
}

$dir = cfg('data_dir') . '/tmp';
if (!is_dir($dir)) mkdir($dir, 0770, true);
$part = "$dir/$id.part";
$have = is_file($part) ? filesize($part) : 0;
if ($offset === 0 && $have > 0) { unlink($part); $have = 0; }
if ($have !== $offset) up_out(['ok' => false, 'error' => "Décalage inattendu ($have au lieu de $offset)", 'have' => $have], 409);

$free = @disk_free_space($dir);
if ($free !== false && $free < $chunk['size'] + 50 * 1024 * 1024) up_out(['ok' => false, 'error' => 'Espace disque insuffisant sur le serveur'], 507);

$in = fopen($chunk['tmp_name'], 'rb');
$out = fopen($part, 'ab');
stream_copy_to_stream($in, $out);
fclose($in);
fclose($out);
clearstatcache(true, $part);
$have = filesize($part);

if ($have < $total) up_out(['ok' => true, 'done' => false, 'received' => $have]);
if ($have > $total) { unlink($part); up_out(['ok' => false, 'error' => 'Fichier plus gros que prévu'], 400); }

rename($part, "$dir/$id.bin");
$analysis = analyze_installer("$dir/$id.bin", $name);
file_put_contents("$dir/$id.json", json_encode(['name' => $name, 'at' => time()]));
up_out(['done' => true, 'upload_id' => $id] + $analysis);
