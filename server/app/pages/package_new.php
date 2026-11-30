<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_role('tech');

$groupId = (int)post('group_id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('act');
    $created = [];
    try {
        switch ($act) {
            case 'catalog':
                foreach ((array)($_POST['items'] ?? []) as $item) {
                    [$idx, $pf] = explode(':', (string)$item) + [null, null];
                    $c = QUICK_CATALOG[(int)$idx] ?? null;
                    if (!$c) continue;
                    [$name, $winget, $apt, $cask, , $cat, $desc] = $c;
                    $map = ['windows' => ['winget', $winget], 'linux' => ['linux', $apt], 'macos' => ['brew', $cask]];
                    if (!isset($map[$pf]) || $map[$pf][1] === '') continue;
                    [$kind, $ref] = $map[$pf];
                    if (val('SELECT id FROM packages WHERE kind = ? AND ref = ? AND platform = ?', [$kind, $ref, $pf])) continue;
                    $def = manager_package($kind, $ref, $name);
                    $created[] = create_package($def + ['name' => $name, 'kind' => $kind, 'ref' => $ref, 'category' => $cat,
                        'description' => $desc], $groupId ?: null);
                }
                break;

            case 'file':
                $uploadId = post('upload_id');
                if (!preg_match('/^[a-f0-9]{32}$/', $uploadId) || !is_file(cfg('data_dir') . "/tmp/$uploadId.bin")) {
                    throw new RuntimeException('Le fichier n\'a pas été reçu. Sélectionnez-le à nouveau.');
                }
                $portable = post('portable') === '1' && preg_match('/\.zip$/i', post('file_name'));
                if ($portable) {
                    // application portable : commandes et détection générées
                    if (post('name') === '') throw new RuntimeException('Indiquez le nom de l\'application.');
                    $o = portable_clean(post('name'), post('version'), post('p_exe'), post('p_dir'), post('p_menu') === '1', post('p_desktop') === '1');
                    $b = portable_build(post('name'), post('version'), $o);
                    $id = create_package([
                        'name' => post('name'), 'version' => post('version'), 'platform' => 'windows',
                        'install_cmd' => $b['install_cmd'], 'uninstall_cmd' => $b['uninstall_cmd'],
                        'detect_type' => $b['detect_type'], 'detect_value' => $b['detect_value'], 'kind' => 'portable', 'ref' => $b['ref'],
                        'description' => 'Application portable : ' . $o['exe'],
                    ], $groupId ?: null);
                    if (!attach_upload($id, $uploadId, post('file_name'))) {
                        q('DELETE FROM packages WHERE id = ?', [$id]);
                        q('DELETE FROM group_packages WHERE package_id = ?', [$id]);
                        throw new RuntimeException('Impossible d\'enregistrer le fichier (droits sur data/packages ?).');
                    }
                    $created[] = $id;
                    break;
                }
                if (post('name') === '' || trim((string)$_POST['install_cmd']) === '') throw new RuntimeException('Nom et commande d\'installation obligatoires.');
                $id = create_package([
                    'name' => post('name'), 'version' => post('version'),
                    'platform' => isset(PLATFORMS[post('platform')]) ? post('platform') : 'windows',
                    'install_cmd' => (string)$_POST['install_cmd'], 'uninstall_cmd' => (string)($_POST['uninstall_cmd'] ?? ''),
                    'detect_type' => isset(DETECT_TYPES[post('detect_type')]) ? post('detect_type') : 'none',
                    'detect_value' => post('detect_value'), 'kind' => 'file', 'description' => post('type_label'),
                ], $groupId ?: null);
                if (!attach_upload($id, $uploadId, post('file_name'))) {
                    q('DELETE FROM packages WHERE id = ?', [$id]);
                    q('DELETE FROM group_packages WHERE package_id = ?', [$id]);
                    throw new RuntimeException('Impossible d\'enregistrer le fichier (droits sur data/packages ?).');
                }
                $created[] = $id;
                break;

            case 'manager':
                $kind = post('kind');
                $ref = post('ref');
                $re = $kind === 'linux' ? '/^[A-Za-z0-9._+@\- ]{1,200}$/' : '/^[A-Za-z0-9._+@\-]{1,200}$/';
                if (!in_array($kind, ['winget', 'linux', 'brew'], true) || !preg_match($re, $ref)) {
                    throw new RuntimeException('Identifiant invalide (lettres, chiffres, . _ + - @ uniquement).');
                }
                $def = manager_package($kind, $ref, post('name') ?: $ref);
                $created[] = create_package($def + ['name' => post('name') ?: $ref, 'version' => post('version'), 'kind' => $kind,
                    'ref' => $ref, 'description' => PACKAGE_KINDS[$kind] . ' : ' . $ref], $groupId ?: null);
                break;

            case 'script':
                $pf = isset(PLATFORMS[post('platform')]) ? post('platform') : 'windows';
                $shell = $pf === 'windows' ? (post('shell') === 'cmd' ? 'cmd' : 'powershell') : (post('shell') === 'bash' ? 'bash' : 'sh');
                if (post('name') === '' || trim((string)$_POST['install_cmd']) === '') throw new RuntimeException('Nom et script d\'installation obligatoires.');
                $created[] = create_package([
                    'name' => post('name'), 'version' => post('version'), 'platform' => $pf,
                    'install_cmd' => (string)$_POST['install_cmd'], 'uninstall_cmd' => (string)($_POST['uninstall_cmd'] ?? ''),
                    'detect_type' => isset(DETECT_TYPES[post('detect_type')]) ? post('detect_type') : 'none',
                    'detect_value' => post('detect_value'), 'kind' => 'script', 'ref' => $shell,
                    'description' => 'Script ' . $shell,
                ], $groupId ?: null);
                break;
        }
    } catch (Throwable $e) {
        flash($e->getMessage(), 'err');
        redirect(url('package_new') . '#' . ($act === 'catalog' ? 'catalog' : $act));
    }
    if (!$created) {
        flash('Aucun logiciel ajouté (déjà présents dans le catalogue ?).', 'info');
        redirect(url('package_new'));
    }
    flash(count($created) . ' logiciel(s) ajouté(s)' . ($groupId ? ' et affecté(s) au groupe : le déploiement démarre au prochain contact des postes.' : '. Affectez-les à un groupe pour les déployer.'));
    redirect(count($created) === 1 ? url('package', ['id' => $created[0]]) : url('packages'));
}

$groups = rows('SELECT id, name, is_all FROM pc_groups ORDER BY is_all DESC, name');
$existing = [];
foreach (rows('SELECT kind, ref, platform FROM packages WHERE ref IS NOT NULL') as $r) $existing[$r['kind'] . '|' . $r['ref'] . '|' . $r['platform']] = true;
$names = known_software_names();
$chunk = (int)min(8 << 20, max(1 << 20, 0.8 * min(ini_bytes(ini_get('upload_max_filesize')), ini_bytes(ini_get('post_max_size')))));

function ini_bytes(string $v): int
{
    $v = trim($v);
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n ?: PHP_INT_MAX };
}

function group_select(array $groups): string
{
    $h = '<label>Déployer automatiquement sur le groupe</label><select name="group_id" class="w100"><option value="0">— Ne pas déployer pour l\'instant —</option>';
    foreach ($groups as $g) $h .= '<option value="' . $g['id'] . '">' . h($g['name']) . '</option>';
    return $h . '</select><div class="help">Les postes du groupe installeront le logiciel automatiquement, et le réinstalleront s\'il est supprimé.</div>';
}

function detect_fields(string $prefix = ''): string
{
    $h = '<div class="form-row"><div style="flex:0 0 300px"><label>Comment savoir s\'il est déjà installé ?</label><select name="detect_type" id="' . $prefix . 'dt" class="w100">';
    foreach (DETECT_TYPES as $k => $l) $h .= '<option value="' . $k . '"' . ($k === 'software' ? ' selected' : '') . '>' . h($l) . '</option>';
    return $h . '</select></div><div><label>Valeur</label><input name="detect_value" id="' . $prefix . 'dv" class="w100 mono" list="swnames"></div></div>';
}

layout_header('Ajouter un logiciel', 'packages');
page_title('Ajouter un logiciel', '<a class="btn" href="' . url('packages') . '">← Catalogue</a>');
?>
<datalist id="swnames"><?php foreach ($names as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>

<div class="tabs">
  <a href="#" data-tab="catalog">① Catalogue rapide</a>
  <a href="#" data-tab="file">② Envoyer un installeur</a>
  <a href="#" data-tab="manager">③ winget / apt / Homebrew</a>
  <a href="#" data-tab="script">④ Script</a>
</div>

<!-- Catalogue rapide -->
<div class="tab" id="tab-catalog"><div class="card">
  <p class="muted">Cochez les logiciels et plateformes voulus : ils seront installés depuis les dépôts officiels (winget sous Windows, apt/dnf sous Linux, Homebrew sous macOS), toujours dans leur dernière version.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="catalog">
  <div class="filters"><input id="catfilter" type="search" placeholder="Rechercher : navigateur, pdf, 7-zip…" style="min-width:320px">
    <label class="inline"><input type="checkbox" id="cat-allwin"> Cocher tout ce qui est visible pour Windows</label></div>
  <table id="cattable" class="quickcat"><thead><tr><th>Logiciel</th><th>Windows <small class="muted">winget</small></th><th>Linux <small class="muted">apt/dnf</small></th><th>macOS <small class="muted">Homebrew</small></th></tr></thead>
  <?php $byCat = []; foreach (QUICK_CATALOG as $i => $c) $byCat[$c[5]][$i] = $c; ?>
  <?php foreach (PACKAGE_CATEGORIES as $ck => [$cl, $ci]): if (empty($byCat[$ck])) continue; ?>
  <tbody>
    <tr class="cat-h"><th colspan="4"><?= $ci ?> <?= h($cl) ?></th></tr>
    <?php foreach ($byCat[$ck] as $i => [$name, $winget, $apt, $cask, , , $desc]): ?>
    <tr class="cat-row" data-k="<?= h(strtolower($name . ' ' . $desc . ' ' . $cl . ' ' . $winget)) ?>"><td><b><?= h($name) ?></b><div class="small muted"><?= h($desc) ?></div></td>
    <?php foreach (['windows' => ['winget', $winget], 'linux' => ['linux', $apt], 'macos' => ['brew', $cask]] as $pf => [$kind, $ref]): ?>
      <td><?php if ($ref === ''): ?><span class="muted small">—</span>
        <?php elseif (isset($existing["$kind|$ref|$pf"])): ?><span class="badge ok">✓ au catalogue</span>
        <?php else: ?><label class="inline"><input type="checkbox" name="items[]" value="<?= $i ?>:<?= $pf ?>" data-pf="<?= $pf ?>"> <span class="small mono muted"><?= h($ref) ?></span></label><?php endif; ?></td>
    <?php endforeach; ?></tr>
    <?php endforeach; ?>
  </tbody>
  <?php endforeach; ?>
  </table>
  <script>
  document.addEventListener('DOMContentLoaded', function () {
    var f = document.getElementById('catfilter'), t = document.getElementById('cattable');
    f.addEventListener('input', function () {
      var v = f.value.toLowerCase().trim();
      t.querySelectorAll('tbody').forEach(function (tb) {
        var any = false;
        tb.querySelectorAll('.cat-row').forEach(function (r) { var ok = !v || r.dataset.k.indexOf(v) >= 0; r.style.display = ok ? '' : 'none'; any = any || ok; });
        tb.style.display = any ? '' : 'none';
      });
    });
    document.getElementById('cat-allwin').addEventListener('change', function (e) {
      t.querySelectorAll('.cat-row').forEach(function (r) { if (r.style.display !== 'none') { var c = r.querySelector('input[data-pf=windows]'); if (c) c.checked = e.target.checked; } });
      upd();
    });
    var btn = document.getElementById('cat-submit');
    function upd() { var n = t.querySelectorAll('input[name="items[]"]:checked').length; btn.textContent = n ? 'Ajouter ' + n + ' logiciel(s) au catalogue' : 'Ajouter la sélection'; btn.disabled = !n; }
    t.addEventListener('change', upd); upd();
  });
  </script>
  <div style="max-width:460px"><?= group_select($groups) ?></div>
  <p><button class="primary" id="cat-submit">Ajouter la sélection</button></p>
  </form>
</div></div>

<!-- Installeur -->
<div class="tab" id="tab-file"><div class="card">
  <p class="muted">Envoyez un installeur : MSI, EXE, MSIX, ou un <b>ZIP d'application portable</b> (Windows) · DEB, RPM, AppImage, SH (Linux) · PKG, DMG (macOS). Sa technologie est reconnue automatiquement et les commandes d'installation silencieuse sont proposées.</p>
  <div id="drop" class="drop">
    <input type="file" id="fileinput">
    <p><b>Glissez le fichier ici</b> ou cliquez pour le choisir</p>
    <div id="prog" class="bar" style="display:none;max-width:420px;margin:10px auto 0"><span style="width:0"></span><em>0%</em></div>
    <p id="upmsg" class="small muted"></p>
  </div>
  <form method="post" id="fileform" style="display:none"><?= csrf_field() ?>
    <input type="hidden" name="act" value="file"><input type="hidden" name="upload_id" id="f_upload"><input type="hidden" name="file_name" id="f_fname">
    <input type="hidden" name="type_label" id="f_type">
    <div id="f_warn" class="flash info" style="display:none"></div>
    <p><span class="badge info" id="f_badge"></span></p>
    <div id="f_zip" style="display:none">
      <div class="mode-pick">
        <label class="mode-opt"><input type="radio" name="portable" value="1" checked>
          <span><b>📦 Application portable (sans installeur)</b><small>L'archive contient le programme prêt à l'emploi : un .exe et ses fichiers.
            Il est copié dans <span class="mono">C:\Program Files\…</span>, avec un raccourci, et apparaît dans « Programmes et fonctionnalités ».</small></span></label>
        <label class="mode-opt"><input type="radio" name="portable" value="0">
          <span><b>🗜 Archive d'installation</b><small>L'archive contient un <span class="mono">install.cmd</span> ou un <span class="mono">setup.exe</span> à lancer.</small></span></label>
      </div>
      <div id="f_portable">
        <div class="form-row">
          <div><label>Programme à lancer</label><input name="p_exe" id="p_exe" class="w100 mono" list="p_exes" placeholder="MonAppli.exe">
            <datalist id="p_exes"></datalist><div class="help">Chemin dans l'archive. Les .exe trouvés sont proposés.</div></div>
          <div><label>Dossier dans Program Files</label><input name="p_dir" id="p_dir" class="w100" placeholder="(nom du logiciel)"></div>
        </div>
        <label class="inline"><input type="checkbox" name="p_menu" value="1" checked> Raccourci dans le menu Démarrer (tous les utilisateurs)</label>
        <label class="inline"><input type="checkbox" name="p_desktop" value="1"> Raccourci sur le bureau (tous les utilisateurs)</label>
        <div class="help">Nouvelle version : ouvrez la fiche du logiciel, envoyez la nouvelle archive et augmentez le numéro de version. Avec « Maintenir à jour »,
          les postes remplacent les fichiers (l'application est fermée si elle est ouverte ; les fichiers qu'elle a créés sont conservés).</div>
      </div>
    </div>
    <div class="form-row">
      <div><label>Nom du logiciel</label><input name="name" id="f_name" class="w100" required list="swnames">
        <div class="help">Tel qu'il apparaît dans « Programmes et fonctionnalités » : il sert à détecter et désinstaller le logiciel.</div></div>
      <div style="flex:0 0 140px"><label>Version</label><input name="version" id="f_version" class="w100"></div>
      <div style="flex:0 0 160px"><label>Plateforme</label><select name="platform" id="f_platform" class="w100">
        <?php foreach (PLATFORMS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
    </div>
    <div style="max-width:460px"><?= group_select($groups) ?></div>
    <details style="margin-top:14px" id="f_adv"><summary>Options avancées (commandes, détection)</summary>
      <label>Commande d'installation</label><textarea name="install_cmd" id="f_install" rows="2"></textarea>
      <label>Commande de désinstallation</label><textarea name="uninstall_cmd" id="f_uninstall" rows="2"></textarea>
      <div class="help"><code>{auto}</code> : l'agent retrouve lui-même le désinstalleur du logiciel (registre Windows, apt/dnf, dossier Applications). <code>{file}</code> : chemin de l'installeur téléchargé.</div>
      <?= detect_fields('f_') ?>
    </details>
    <p><button class="primary">Ajouter au catalogue</button></p>
  </form>
</div></div>

<!-- Gestionnaire de paquets -->
<div class="tab" id="tab-manager"><div class="card" style="max-width:820px">
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="manager">
    <div class="form-row">
      <div style="flex:0 0 260px"><label>Source</label><select name="kind" id="m_kind" class="w100">
        <option value="winget">Windows — winget</option><option value="linux">Linux — apt / dnf</option><option value="brew">macOS — Homebrew (cask)</option></select></div>
      <div><label>Identifiant du paquet</label><input name="ref" class="w100 mono" required placeholder="ex. Mozilla.Firefox"></div>
    </div>
    <div class="help" data-dep="m_kind" data-show="winget">Identifiant exact winget : cherchez-le sur <a href="https://winstall.app" target="_blank" rel="noopener">winstall.app</a> ou avec <code>winget search nom</code>.</div>
    <div class="help" data-dep="m_kind" data-show="linux">Nom du paquet (identique sous apt et dnf le plus souvent) : <code>vlc</code>, <code>gimp</code>… Plusieurs noms séparés par des espaces.</div>
    <div class="help" data-dep="m_kind" data-show="brew">Nom du cask Homebrew : <code>firefox</code>, <code>google-chrome</code>… (Homebrew doit être installé sur les Mac).</div>
    <div class="form-row">
      <div><label>Nom affiché</label><input name="name" class="w100" placeholder="ex. Firefox"></div>
      <div style="flex:0 0 160px"><label>Version (info)</label><input name="version" class="w100" placeholder="dernière"></div>
    </div>
    <div style="max-width:460px"><?= group_select($groups) ?></div>
    <p><button class="primary">Ajouter</button></p>
  </form>
</div></div>

<!-- Script -->
<div class="tab" id="tab-script"><div class="card">
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="script">
    <div class="form-row">
      <div><label>Nom</label><input name="name" class="w100" required placeholder="ex. Configuration imprimante accueil"></div>
      <div style="flex:0 0 160px"><label>Plateforme</label><select name="platform" id="s_pf" class="w100"><?php foreach (PLATFORMS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
      <div style="flex:0 0 160px"><label>Langage</label><select name="shell" class="w100">
        <option value="powershell">PowerShell</option><option value="cmd">cmd</option><option value="sh">sh</option><option value="bash">bash</option></select></div>
      <div style="flex:0 0 120px"><label>Version</label><input name="version" class="w100" value="1"></div>
    </div>
    <label>Script d'installation</label><textarea name="install_cmd" rows="8" required></textarea>
    <label>Script de désinstallation (facultatif)</label><textarea name="uninstall_cmd" rows="4"></textarea>
    <?= detect_fields('s_') ?>
    <div class="help">Sans détection, le script s'exécute une seule fois par poste (relancé seulement en cas d'échec ou si vous changez la version).</div>
    <div style="max-width:460px"><?= group_select($groups) ?></div>
    <p><button class="primary">Ajouter</button></p>
  </form>
</div></div>

<script>
(function () {
  var CHUNK = <?= $chunk ?>, csrf = <?= json_encode(csrf_token()) ?>;
  var input = document.getElementById('fileinput'), drop = document.getElementById('drop');
  var prog = document.getElementById('prog'), msg = document.getElementById('upmsg');
  function $(id) { return document.getElementById(id); }
  function rid() { var a = new Uint8Array(16); crypto.getRandomValues(a); return Array.from(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }
  ['dragover', 'dragenter'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.add('over'); }); });
  ['dragleave', 'drop'].forEach(function (e) { drop.addEventListener(e, function () { drop.classList.remove('over'); }); });
  drop.addEventListener('drop', function (ev) { ev.preventDefault(); if (ev.dataTransfer.files[0]) send(ev.dataTransfer.files[0]); });
  input.addEventListener('change', function () { if (input.files[0]) send(input.files[0]); });

  function send(file) {
    var id = rid(), offset = 0, t0 = Date.now();
    $('fileform').style.display = 'none';
    prog.style.display = ''; prog.className = 'bar ok'; msg.textContent = file.name + ' — envoi…';
    function next(retry) {
      var fd = new FormData();
      fd.append('_csrf', csrf); fd.append('upload_id', id); fd.append('offset', offset);
      fd.append('total', file.size); fd.append('name', file.name);
      fd.append('chunk', file.slice(offset, offset + CHUNK), 'chunk');
      fetch('index.php?p=upload', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (r) {
          if (r.ok === false && !r.done) {
            if (r.have !== undefined && retry < 3) { offset = r.have; return next(retry + 1); }
            throw new Error(r.error || 'erreur');
          }
          if (!r.done) {
            offset = r.received;
            var pct = Math.floor(offset * 100 / file.size), sec = (Date.now() - t0) / 1000;
            prog.querySelector('span').style.width = pct + '%'; prog.querySelector('em').textContent = pct + '%';
            msg.textContent = file.name + ' — ' + (offset / 1048576).toFixed(1) + ' / ' + (file.size / 1048576).toFixed(1) + ' Mo · ' + (offset / 1048576 / Math.max(sec, 0.1)).toFixed(1) + ' Mo/s';
            return next(0);
          }
          prog.querySelector('span').style.width = '100%'; prog.querySelector('em').textContent = '100%';
          msg.textContent = file.name + ' reçu (' + (file.size / 1048576).toFixed(1) + ' Mo).';
          fill(r);
        })
        .catch(function (e) {
          if (retry < 3) return setTimeout(function () { next(retry + 1); }, 1500);
          prog.className = 'bar crit'; msg.textContent = 'Échec de l\'envoi : ' + e.message;
        });
    }
    next(0);
  }

  function syncZip() {
    var p = $('f_zip').style.display !== 'none' && document.querySelector('input[name=portable]:checked').value === '1';
    $('f_portable').style.display = p ? '' : 'none';
    $('f_adv').style.display = p ? 'none' : '';
    $('f_install').required = !p;
    if ($('f_zip').style.display !== 'none') $('f_type').value = p ? 'Application portable' : 'Archive ZIP (install.cmd ou setup.exe)';
    if (p) $('f_platform').value = 'windows';
    $('f_platform').disabled = p;
  }
  document.querySelectorAll('input[name=portable]').forEach(function (x) { x.addEventListener('change', syncZip); });

  function fill(r) {
    $('f_upload').value = r.upload_id; $('f_fname').value = r.file_name; $('f_type').value = r.type_label || '';
    $('f_name').value = r.name || ''; $('f_version').value = r.version || '';
    if (r.platform) $('f_platform').value = r.platform;
    $('f_install').value = r.install_cmd || ''; $('f_uninstall').value = r.uninstall_cmd || '';
    $('f_dt').value = r.detect_type || 'software'; $('f_dv').value = r.detect_value || '';
    $('f_badge').textContent = r.type_label || 'Type inconnu';
    // archive ZIP : application portable proposée
    var isZip = /\.zip$/i.test(r.file_name || '');
    $('f_zip').style.display = isZip ? '' : 'none';
    if (!isZip) document.querySelector('input[name=portable][value="0"]').checked = true;
    else document.querySelector('input[name=portable][value="1"]').checked = true;
    var dl = $('p_exes'); dl.innerHTML = '';
    (r.zip_exes || []).forEach(function (e) { var o = document.createElement('option'); o.value = e; dl.appendChild(o); });
    $('p_exe').value = (r.zip_exes || [])[0] || '';
    if (isZip && r.zip_root && !$('f_name').value) $('f_name').value = r.zip_root;
    syncZip();
    $('f_warn').style.display = r.warning ? '' : 'none'; $('f_warn').textContent = r.warning || '';
    $('fileform').style.display = r.ok === false ? 'none' : '';
    if (r.ok === false) { msg.textContent = r.warning; prog.className = 'bar crit'; }
    // la valeur de détection suit le nom tant qu'elle n'a pas été modifiée à la main
    var dv = $('f_dv'), touched = false;
    dv.addEventListener('input', function () { touched = true; });
    $('f_name').addEventListener('input', function () { if (!touched && $('f_dt').value === 'software') dv.value = $('f_name').value; });
    $('f_name').focus();
  }
})();
</script>
<?php layout_footer();
