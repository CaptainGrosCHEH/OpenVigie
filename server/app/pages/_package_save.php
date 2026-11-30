<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
/** Crée ou met à jour un paquet depuis $_POST / $_FILES. Retourne l'id ou null en cas d'erreur. */
function package_save(?array $existing): ?int
{
    $data = [
        'name' => post('name'),
        'version' => post('version'),
        'platform' => isset(PLATFORMS[post('platform')]) ? post('platform') : 'windows',
        'description' => post('description'),
        'category' => isset(PACKAGE_CATEGORIES[post('category')]) ? post('category') : guess_category(post('name')),
        'install_cmd' => (string)($_POST['install_cmd'] ?? ''),
        'uninstall_cmd' => (string)($_POST['uninstall_cmd'] ?? ''),
        'detect_type' => isset(DETECT_TYPES[post('detect_type')]) ? post('detect_type') : 'none',
        'detect_value' => post('detect_value'),
        'updated_at' => time(),
        'auto_update' => post('auto_update') === '1' ? 1 : 0,
    ];
    if ($existing && ($existing['kind'] ?? '') === 'portable') {
        // application portable : commandes et détection régénérées (nom, version, exécutable…)
        try {
            $o = portable_clean($data['name'], $data['version'], post('p_exe'), post('p_dir'), post('p_menu') === '1', post('p_desktop') === '1');
            $b = portable_build($data['name'], $data['version'], $o);
        } catch (Throwable $e) {
            flash($e->getMessage(), 'err');
            return (int)$existing['id'];
        }
        $data = ['platform' => 'windows', 'install_cmd' => $b['install_cmd'], 'uninstall_cmd' => $b['uninstall_cmd'],
                 'detect_type' => $b['detect_type'], 'detect_value' => $b['detect_value'], 'ref' => $b['ref']] + $data;
        $f = $_FILES['file'] ?? null;
        if ($f && $f['error'] === UPLOAD_ERR_OK && !preg_match('/\.zip$/i', (string)$f['name'])) {
            flash('Une application portable se met à jour avec une archive .zip.', 'err');
            return (int)$existing['id'];
        }
    }
    if ($data['name'] === '' || trim($data['install_cmd']) === '') {
        flash('Nom et commande d\'installation obligatoires.', 'err');
        return $existing ? (int)$existing['id'] : null;
    }
    if ($data['detect_type'] !== 'none' && $data['detect_value'] === '') {
        flash('Indiquez la valeur de détection.', 'err');
        return $existing ? (int)$existing['id'] : null;
    }
    if (signing_enabled()) $GLOBALS['sign_needed'] = true;
    if ($existing) {
        $id = (int)$existing['id'];
        db_update('packages', $data, 'id = ?', [$id]);
    } else {
        $id = db_insert('packages', $data + ['created_at' => time()]);
    }

    $dir = cfg('packages_dir') . '/' . $id;
    if (post('remove_file') === '1' && $existing && $existing['file_name']) {
        @unlink($dir . '/' . basename($existing['file_name']));
        db_update('packages', ['file_name' => null, 'file_sha256' => null, 'file_size' => null], 'id = ?', [$id]);
    }
    $f = $_FILES['file'] ?? null;
    if ($f && $f['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK) {
            flash('Échec de l\'envoi du fichier (code ' . $f['error'] . ', vérifiez upload_max_filesize).', 'err');
            return $id;
        }
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($f['name']));
        if (!is_dir($dir)) mkdir($dir, 0770, true);
        foreach (glob($dir . '/*') ?: [] as $old) @unlink($old);
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
            flash('Impossible d\'enregistrer le fichier (droits sur data/packages ?).', 'err');
            return $id;
        }
        db_update('packages', ['file_name' => $name, 'file_sha256' => hash_file('sha256', $dir . '/' . $name),
            'file_size' => filesize($dir . '/' . $name)], 'id = ?', [$id]);
    }
    audit($existing ? 'package.update' : 'package.create', $data['name'] . ' ' . $data['version']);
    flash('Logiciel enregistré.');
    return $id;
}
