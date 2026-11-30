<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
/** @var array $pkg */
$pkg = $pkg ?? ['name' => '', 'version' => '', 'platform' => 'windows', 'description' => '', 'install_cmd' => '', 'uninstall_cmd' => '',
    'detect_type' => 'none', 'detect_value' => '', 'file_name' => ''];
?>
<form method="post" enctype="multipart/form-data"><?= csrf_field() ?>
  <input type="hidden" name="act" value="save">
  <div class="form-row">
    <div><label>Nom</label><input name="name" class="w100" required value="<?= h($pkg['name']) ?>" placeholder="ex. 7-Zip"></div>
    <div style="flex:0 0 140px"><label>Version</label><input name="version" class="w100" value="<?= h($pkg['version']) ?>" placeholder="24.08"></div>
    <div style="flex:0 0 160px"><label>Plateforme</label><select name="platform" id="pf" class="w100">
      <?php foreach (PLATFORMS as $k => $l): ?><option value="<?= $k ?>" <?= $pkg['platform'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="form-row">
    <div><label>Description</label><input name="description" class="w100" value="<?= h($pkg['description']) ?>"></div>
    <div style="flex:0 0 260px"><label>Catégorie</label><select name="category" class="w100">
      <?php $pc = ($pkg['category'] ?? '') ?: guess_category((string)$pkg['name']); foreach (PACKAGE_CATEGORIES as $k => [$l, $i]): ?><option value="<?= $k ?>" <?= $pc === $k ? 'selected' : '' ?>><?= $i ?> <?= h($l) ?></option><?php endforeach; ?></select></div>
  </div>

  <label class="inline" style="margin-top:10px"><input type="checkbox" name="auto_update" value="1" <?= !empty($pkg['auto_update']) ? 'checked' : '' ?>>
    <b>Maintenir à jour</b> — les postes installent les nouvelles versions <?= h(update_mode_label()) ?></label>
  <div class="help"><?= ($why = package_updatable($pkg + ['kind' => $pkg['kind'] ?? 'custom', 'ref' => $pkg['ref'] ?? ''])) ? h($why) : (in_array($pkg['kind'] ?? '', ['winget', 'linux', 'brew'], true)
    ? 'Les nouvelles versions sont détectées dans le dépôt (' . h($pkg['kind']) . ').'
    : 'Pour publier une nouvelle version : envoyez le nouvel installeur et augmentez le numéro de version ; les postes ayant une version plus ancienne le réinstallent.') ?>
    Mode et horaires : <a href="<?= url('settings') ?>#updates">Réglages › Mises à jour</a>.</div>

  <label>Fichier d'installation (facultatif)</label>
  <input type="file" name="file">
  <?php if (!empty($pkg['file_name'])): ?><span class="small muted">Actuel : <span class="mono"><?= h($pkg['file_name']) ?></span> (<?= fmt_bytes($pkg['file_size'] ?? 0) ?>) — envoyer un fichier le remplace.</span>
    <label class="inline"><input type="checkbox" name="remove_file" value="1"> Supprimer le fichier</label><?php endif; ?>
  <div class="help">Taille max. acceptée par PHP : <?= h(ini_get('upload_max_filesize')) ?> (upload_max_filesize / post_max_size). Le fichier est téléchargé par l'agent puis vérifié (SHA-256).</div>

  <?php if (($pkg['kind'] ?? '') === 'portable'): $po = portable_opts($pkg); ?>
  <h2 style="margin-top:16px">📦 Application portable</h2>
  <div class="form-row">
    <div><label>Programme à lancer (chemin dans l'archive)</label><input name="p_exe" class="w100 mono" required value="<?= h($po['exe']) ?>"></div>
    <div><label>Dossier dans Program Files</label><input name="p_dir" class="w100" value="<?= h($po['dir']) ?>"></div>
  </div>
  <label class="inline"><input type="checkbox" name="p_menu" value="1" <?= $po['menu'] ? 'checked' : '' ?>> Raccourci dans le menu Démarrer</label>
  <label class="inline"><input type="checkbox" name="p_desktop" value="1" <?= $po['desktop'] ? 'checked' : '' ?>> Raccourci sur le bureau</label>
  <div class="help">Les commandes et la détection sont générées. Nouvelle version : envoyez la nouvelle archive ZIP ci-dessus et augmentez le numéro de version.
    Changer le dossier n'efface pas l'ancien sur les postes déjà installés.</div>
  <details><summary class="small">Voir les commandes générées</summary><pre class="small" style="white-space:pre-wrap;word-break:break-all"><?= h($pkg['install_cmd']) ?></pre></details>
  <?php else: ?>
  <label>Commande d'installation</label>
  <textarea name="install_cmd" rows="3" required><?= h($pkg['install_cmd']) ?></textarea>
  <label>Commande de désinstallation</label>
  <textarea name="uninstall_cmd" rows="3"><?= h($pkg['uninstall_cmd']) ?></textarea>
  <div class="help">
    <code>{auto}</code> en désinstallation : l'agent retrouve lui-même le désinstalleur (registre Windows, apt/dnf, dossier Applications).
    Pour un logiciel de type « Script », les champs contiennent directement le script.<br>
    Variables : <code>{file}</code> chemin du fichier téléchargé, <code>{dir}</code> son dossier, <code>{winget}</code> chemin de winget.exe (Windows, utilisable en SYSTEM).
    Codes retour acceptés : 0, 3010 et 1641 (redémarrage requis).
    <details><summary>Exemples</summary><pre>Windows MSI   : msiexec /i "{file}" /qn /norestart
Windows EXE   : "{file}" /S                        (NSIS)  ·  "{file}" /VERYSILENT /NORESTART  (Inno Setup)
Windows winget: "{winget}" install --id 7zip.7zip -e --silent --scope machine --accept-package-agreements --accept-source-agreements
Désinst. MSI  : msiexec /x {GUID-DU-PRODUIT} /qn /norestart
Désinst. winget: "{winget}" uninstall --id 7zip.7zip -e --silent

Linux .deb    : DEBIAN_FRONTEND=noninteractive apt-get install -y "{file}"
Linux dépôt   : DEBIAN_FRONTEND=noninteractive apt-get install -y vlc   (ou dnf install -y vlc)
Linux désinst.: apt-get remove -y vlc

macOS .pkg    : installer -pkg "{file}" -target /
macOS .dmg    : m=$(hdiutil attach -nobrowse "{file}" | tail -1 | cut -f3); cp -R "$m"/*.app /Applications/; hdiutil detach "$m"
macOS brew    : su "$(stat -f%Su /dev/console)" -c "/opt/homebrew/bin/brew install --cask vlc"

RustDesk Win  : "{file}" --silent-install
RustDesk deb  : DEBIAN_FRONTEND=noninteractive apt-get install -y "{file}"</pre></details>
  </div>

  <div class="form-row">
    <div style="flex:0 0 300px"><label>Détection « déjà installé »</label><select name="detect_type" id="dt" class="w100">
      <?php foreach (DETECT_TYPES as $k => $l): ?><option value="<?= $k ?>" <?= $pkg['detect_type'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div><label>Valeur</label><input name="detect_value" class="w100 mono" value="<?= h($pkg['detect_value']) ?>"></div>
  </div>
  <div class="help">
    Fichier : <code>%ProgramFiles%\7-Zip\7z.exe</code> ou <code>/usr/bin/vlc</code> ·
    Registre : <code>HKLM\SOFTWARE\7-Zip</code> ·
    Logiciel : <code>7-Zip</code> (contenu dans le nom) ·
    Commande : <code>dpkg -s vlc</code>.
    La détection permet de réinstaller un logiciel supprimé par l'utilisateur et d'éviter les réinstallations inutiles.
  </div>
  <?php endif; ?>
  <p><button class="primary">Enregistrer</button></p>
</form>
