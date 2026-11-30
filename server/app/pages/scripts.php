<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Bibliothèque de scripts : prêts à l'emploi + scripts personnels, exécution sur un groupe ou des postes
$shellsFor = ['windows' => ['powershell' => 'PowerShell', 'cmd' => 'cmd'], 'linux' => ['bash' => 'bash', 'sh' => 'sh'], 'macos' => ['bash' => 'bash', 'sh' => 'sh']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $act = post('act');
    $u = current_user();
    if ($act === 'save' || $act === 'copy') {
        $src = $act === 'copy' ? (all_scripts()[post('key')] ?? null) : null;
        $data = $src ? ['name' => $src['name'] . ' (copie)', 'description' => $src['description'], 'category' => $src['category'],
            'platform' => $src['platform'], 'shell' => $src['shell'], 'content' => $src['content']]
            : ['name' => trim(post('name')), 'description' => trim(post('description')), 'category' => post('category'),
            'platform' => post('platform'), 'shell' => post('shell'), 'content' => str_replace("\r\n", "\n", (string)($_POST['content'] ?? ''))];
        if (!isset(SCRIPT_CATEGORIES[$data['category']])) $data['category'] = 'divers';
        if (!isset($shellsFor[$data['platform']]) || !isset($shellsFor[$data['platform']][$data['shell']])) { flash('Plateforme ou interpréteur invalide.', 'err'); back(url('scripts')); }
        if ($data['name'] === '' || trim($data['content']) === '') { flash('Le nom et le contenu sont obligatoires.', 'err'); back(url('scripts', ['k' => 'new'])); }
        $id = (int)post('id');
        if ($id && $act === 'save') {
            db_update('scripts', $data + ['updated_at' => now()], 'id = ?', [$id]);
            audit('script.update', $data['name']);
            flash('Script enregistré.');
        } else {
            $id = db_insert('scripts', $data + ['created_by' => $u['username'], 'created_at' => now(), 'updated_at' => now()]);
            audit('script.create', $data['name']);
            flash($src ? 'Copie créée : vous pouvez maintenant la modifier.' : 'Script créé.');
        }
        redirect(url('scripts', ['k' => 'c' . $id] + ($src ? ['edit' => 1] : [])));
    }
    if ($act === 'delete') {
        $s = row('SELECT * FROM scripts WHERE id = ?', [(int)post('id')]);
        if ($s) { q('DELETE FROM scripts WHERE id = ?', [$s['id']]); audit('script.delete', $s['name']); flash('Script supprimé.'); }
        redirect(url('scripts'));
    }
    if ($act === 'run') {
        $s = all_scripts()[post('key')] ?? null;
        if (!$s) { flash('Script introuvable.', 'err'); back(url('scripts')); }
        $ids = [];
        if (post('target') === 'group') {
            $g = row('SELECT * FROM pc_groups WHERE id = ?', [(int)post('group_id')]);
            if ($g) $ids = group_member_ids($g);
        } else {
            $names = array_filter(array_map('trim', preg_split('/[\s,;]+/', strtolower(post('hosts')))));
            if ($names) $ids = array_column(rows('SELECT id FROM agents WHERE lower(hostname) IN (' . in_ph($names) . ')', array_values($names)), 'id');
        }
        $n = $skip = 0;
        if ($ids) {
            $timeout = max(10, (int)post('timeout', '600'));
            foreach (rows('SELECT id, platform FROM agents WHERE id IN (' . in_ph($ids) . ')', array_values($ids)) as $a) {
                if ($a['platform'] !== $s['platform']) { $skip++; continue; }
                create_task((int)$a['id'], 'script', ['shell' => $s['shell'], 'script' => $s['content'], 'timeout' => $timeout, 'name' => $s['name']]);
                $n++;
            }
        }
        audit('script.run', $s['name'] . " → $n poste(s)");
        flash($n ? "« {$s['name']} » lancé sur $n poste(s)" . ($skip ? " — $skip ignoré(s) (autre système)" : '') . '.' : 'Aucun poste compatible trouvé.', $n ? 'ok' : 'err');
        redirect(url('tasks'));
    }
}

$all = all_scripts();
$fq = trim((string)($_GET['q'] ?? ''));
$fp = (string)($_GET['pf'] ?? '');
$fc = (string)($_GET['cat'] ?? '');
$list = array_filter($all, function ($s) use ($fq, $fp, $fc) {
    if ($fp && $s['platform'] !== $fp) return false;
    if ($fc === 'mine') { if ($s['builtin']) return false; }
    elseif ($fc && $s['category'] !== $fc) return false;
    if ($fq !== '' && mb_stripos($s['name'] . ' ' . $s['description'] . ' ' . $s['content'], $fq) === false) return false;
    return true;
});
$k = (string)($_GET['k'] ?? '');
$isNew = $k === 'new';
$cur = $isNew ? ['key' => '', 'id' => 0, 'name' => '', 'description' => '', 'category' => 'divers', 'platform' => (string)($_GET['pf'] ?? '') ?: 'windows',
    'shell' => '', 'content' => '', 'builtin' => false] : ($all[$k] ?? reset($list) ?: null);
$editing = $cur && !$cur['builtin'] && ($isNew || !empty($_GET['edit'])) && can('tech');
$groups = rows('SELECT id, name, is_all FROM pc_groups ORDER BY is_all DESC, name');
$counts = ['all' => count($all), 'mine' => count(array_filter($all, fn($s) => !$s['builtin']))];
foreach ($all as $s) $counts[$s['category']] = ($counts[$s['category']] ?? 0) + 1;
$keep = array_filter(['q' => $fq, 'pf' => $fp, 'cat' => $fc]);

layout_header('Scripts', 'scripts');
?>
<?php page_title('Bibliothèque de scripts <span class="badge">' . count($all) . '</span>', can('tech') ? '<a class="btn primary" href="' . h(url('scripts', ['k' => 'new'] + $keep)) . '">+ Nouveau script</a>' : ''); ?>

<div class="lib">
  <div class="card lib-list">
    <form method="get" class="lib-filter"><input type="hidden" name="p" value="scripts">
      <input type="search" name="q" value="<?= h($fq) ?>" placeholder="Rechercher un script…" class="w100">
      <div class="seg">
        <?php foreach (['' => 'Tous'] + PLATFORMS as $pk => $pl): ?>
          <a class="<?= $fp === $pk ? 'on' : '' ?>" href="<?= url('scripts', array_filter(['q' => $fq, 'cat' => $fc, 'pf' => $pk])) ?>"><?= h($pl) ?></a>
        <?php endforeach; ?>
      </div>
    </form>
    <div class="chips">
      <a class="chip <?= $fc === '' ? 'on' : '' ?>" href="<?= url('scripts', array_filter(['q' => $fq, 'pf' => $fp])) ?>">Tout <b><?= $counts['all'] ?></b></a>
      <a class="chip <?= $fc === 'mine' ? 'on' : '' ?>" href="<?= url('scripts', array_filter(['q' => $fq, 'pf' => $fp, 'cat' => 'mine'])) ?>">★ Mes scripts <b><?= $counts['mine'] ?></b></a>
      <?php foreach (SCRIPT_CATEGORIES as $ck => $cl): if (empty($counts[$ck])) continue; ?>
        <a class="chip <?= $fc === $ck ? 'on' : '' ?>" href="<?= url('scripts', array_filter(['q' => $fq, 'pf' => $fp, 'cat' => $ck])) ?>"><?= h($cl) ?> <b><?= $counts[$ck] ?></b></a>
      <?php endforeach; ?>
    </div>
    <?php if (!$list): ?><p class="muted">Aucun script ne correspond.</p><?php endif; ?>
    <ul class="lib-items">
      <?php foreach ($list as $s): ?>
        <li class="<?= $cur && $cur['key'] === $s['key'] ? 'on' : '' ?>"><a href="<?= url('scripts', ['k' => $s['key']] + $keep) ?>">
          <span class="lib-name"><?= $s['builtin'] ? '' : '★ ' ?><?= h($s['name']) ?></span>
          <span class="lib-meta"><?= platform_badge($s['platform']) ?> <small class="muted"><?= h(SCRIPT_CATEGORIES[$s['category']] ?? $s['category']) ?> · <?= h($s['shell']) ?></small></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </div>

  <div class="lib-detail">
  <?php if (!$cur): ?>
    <div class="card"><p class="muted">Choisissez un script dans la liste.</p></div>
  <?php elseif ($editing): ?>
    <div class="card">
      <h2><?= $isNew ? 'Nouveau script' : 'Modifier « ' . h($cur['name']) . ' »' ?></h2>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= (int)$cur['id'] ?>">
        <label>Nom</label><input name="name" value="<?= h($cur['name']) ?>" class="w100" required maxlength="120">
        <label>Description</label><input name="description" value="<?= h($cur['description']) ?>" class="w100" maxlength="300">
        <div class="form-row">
          <div><label>Système</label><select name="platform" id="sc-pf" class="w100">
            <?php foreach (PLATFORMS as $pk => $pl): ?><option value="<?= $pk ?>" <?= $cur['platform'] === $pk ? 'selected' : '' ?>><?= h($pl) ?></option><?php endforeach; ?></select></div>
          <div><label>Interpréteur</label><select name="shell" id="sc-shell" class="w100">
            <?php foreach ($shellsFor as $pk => $shs): foreach ($shs as $sk => $sl): ?><option value="<?= $sk ?>" data-pf="<?= $pk ?>" <?= $cur['platform'] === $pk && $cur['shell'] === $sk ? 'selected' : '' ?>><?= h($sl) ?></option><?php endforeach; endforeach; ?></select></div>
          <div><label>Catégorie</label><select name="category" class="w100">
            <?php foreach (SCRIPT_CATEGORIES as $ck => $cl): ?><option value="<?= $ck ?>" <?= $cur['category'] === $ck ? 'selected' : '' ?>><?= h($cl) ?></option><?php endforeach; ?></select></div>
        </div>
        <label>Contenu</label><textarea name="content" rows="18" class="mono w100" spellcheck="false" required><?= h($cur['content']) ?></textarea>
        <p><button class="primary">Enregistrer</button> <a class="btn" href="<?= url('scripts', $cur['key'] ? ['k' => $cur['key']] : []) ?>">Annuler</a></p>
      </form>
    </div>
    <script>
    (function () {
      var pf = document.getElementById('sc-pf'), sh = document.getElementById('sc-shell');
      function sync() {
        var first = null;
        Array.prototype.forEach.call(sh.options, function (o) { var ok = o.dataset.pf === pf.value; o.hidden = !ok; o.disabled = !ok; if (ok && !first) first = o; });
        if (sh.selectedOptions[0].disabled) first.selected = true;
      }
      pf.addEventListener('change', sync); sync();
    })();
    </script>
  <?php else: ?>
    <div class="card">
      <div class="lib-head">
        <div>
          <h2 style="margin:0"><?= h($cur['name']) ?></h2>
          <p class="muted" style="margin:4px 0 0"><?= h($cur['description']) ?></p>
          <p style="margin:8px 0 0"><?= platform_badge($cur['platform']) ?> <span class="chip"><?= h($cur['shell']) ?></span>
            <span class="chip"><?= h(SCRIPT_CATEGORIES[$cur['category']] ?? $cur['category']) ?></span>
            <?= $cur['builtin'] ? '<span class="chip">Prêt à l\'emploi</span>' : '<span class="chip">★ Personnel · ' . h($cur['created_by'] ?? '') . '</span>' ?></p>
        </div>
        <div class="lib-actions">
          <button type="button" class="btn" id="copy-src">Copier le code</button>
          <?php if (can('tech')): ?>
            <?php if ($cur['builtin']): ?>
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="copy"><input type="hidden" name="key" value="<?= h($cur['key']) ?>"><button class="btn" title="Créer une copie modifiable dans « Mes scripts »">Dupliquer pour modifier</button></form>
            <?php else: ?>
              <a class="btn" href="<?= url('scripts', ['k' => $cur['key'], 'edit' => 1] + $keep) ?>">Modifier</a>
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$cur['id'] ?>"><button class="btn danger" data-confirm="Supprimer ce script ?">Supprimer</button></form>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <pre class="lib-code" id="src"><?= h($cur['content']) ?></pre>
    </div>
    <?php if (can('tech')): ?>
    <div class="card">
      <h2>Exécuter</h2>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="run"><input type="hidden" name="key" value="<?= h($cur['key']) ?>">
        <div class="form-row">
          <div style="flex:0 0 auto"><label>Cible</label>
            <label class="inline"><input type="radio" name="target" value="group" checked> Un groupe</label>
            <label class="inline"><input type="radio" name="target" value="hosts"> Des postes</label></div>
          <div data-tgt="group"><label>Groupe</label><select name="group_id" class="w100">
            <?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"><?= h($g['name']) ?></option><?php endforeach; ?></select></div>
          <div data-tgt="hosts" style="display:none"><label>Noms des postes (séparés par des virgules ou des espaces)</label><input name="hosts" class="w100" placeholder="PC-COMPTA-01, PC-RH-07"></div>
          <div style="flex:0 0 130px"><label>Délai max (s)</label><input type="number" name="timeout" value="<?= preg_match('/DISM|Windows Update|mises à jour|upgrade/i', $cur['name'] . $cur['description']) ? 3600 : 600 ?>" min="10" class="w100"></div>
          <div style="flex:0 0 auto;align-self:flex-end"><button class="primary" data-confirm="Lancer ce script sur la cible choisie ?">Exécuter</button></div>
        </div>
        <p class="muted small">Seuls les postes <?= h(PLATFORMS[$cur['platform']]) ?> de la cible exécutent le script (en <?= $cur['platform'] === 'windows' ? 'SYSTEM' : 'root' ?>). Le résultat s'affiche dans Tâches et dans la fiche de chaque poste.</p>
      </form>
    </div>
    <?php endif; ?>
    <script>
    (function () {
      document.querySelectorAll('input[name=target]').forEach(function (r) {
        r.addEventListener('change', function () { document.querySelectorAll('[data-tgt]').forEach(function (d) { d.style.display = d.dataset.tgt === r.value ? '' : 'none'; }); });
      });
      var b = document.getElementById('copy-src');
      if (b) b.addEventListener('click', function () {
        navigator.clipboard.writeText(document.getElementById('src').textContent).then(function () { b.textContent = 'Copié ✓'; setTimeout(function () { b.textContent = 'Copier le code'; }, 1500); });
      });
    })();
    </script>
  <?php endif; ?>
  </div>
</div>
<?php layout_footer();
