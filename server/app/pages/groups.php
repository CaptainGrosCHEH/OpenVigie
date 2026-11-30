<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Explorateur de groupes : arborescence, glisser-déposer, menus contextuels (l'essentiel est en JavaScript)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'ldap_sync') {
    require_role('admin');
    try {
        $s = ldap_sync();
        flash("Synchronisation AD : {$s['computers']} ordinateur(s), {$s['matched']} relié(s) à un agent, {$s['ou_groups']} OU.");
        audit('ldap.sync', json_encode($s));
    } catch (Throwable $e) {
        flash('Synchronisation AD impossible : ' . $e->getMessage(), 'err');
    }
    redirect(url('groups'));
}

$localGroups = rows("SELECT id, name, parent_id FROM pc_groups WHERE source = 'local' AND is_all = 0 ORDER BY name");

layout_header('Groupes', 'groups');
page_title('Groupes de postes',
    (can('tech') ? '<button type="button" class="primary" id="btn-new">＋ Nouveau groupe</button>' : '')
    . (ad_enabled() && can('admin') ? '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="ldap_sync"><button>⟳ Synchroniser l\'AD</button></form>' : ''));
?>
<div class="explorer" id="explorer"
     data-csrf="<?= h(csrf_token()) ?>" data-can-edit="<?= can('tech') ? 1 : 0 ?>">
  <aside class="ex-tree">
    <input type="search" id="tree-filter" placeholder="Rechercher un groupe…" class="w100">
    <div id="tree" class="tree" tabindex="0"></div>
    <p class="small muted ex-help">Glissez des postes sur un groupe pour les y <b>déplacer</b> (Ctrl : <b>copier</b>).
      Glissez un groupe sur un autre pour l'y ranger. Clic droit pour plus d'actions.</p>
  </aside>
  <section class="ex-pane">
    <div class="ex-head">
      <div>
        <h2 id="pane-title">…</h2>
        <div class="small muted" id="pane-sub"></div>
      </div>
      <div class="actions" id="pane-actions"></div>
    </div>
    <div class="ex-stats" id="pane-stats"></div>
    <div class="filters">
      <input type="search" id="member-filter" placeholder="Filtrer (nom, IP, utilisateur, modèle…)" style="min-width:280px">
      <span class="small muted" id="sel-info"></span>
    </div>
    <div class="ex-table-wrap">
      <table class="ex-table" id="members">
        <thead><tr><th style="width:28px"><input type="checkbox" id="check-all"></th><th data-k="host">Poste</th><th data-k="os">Système</th>
          <th data-k="ip">IP</th><th data-k="user">Utilisateur</th><th data-k="model">Modèle</th><th data-k="cpu">CPU</th><th data-k="mem">RAM</th><th>Appartenance</th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="muted small" id="members-empty" style="display:none;padding:24px;text-align:center"></p>
    </div>
  </section>
</div>

<div id="ctx" class="ctxmenu" role="menu"></div>
<div id="toast" class="toast"></div>
<div id="modal" class="modal" style="display:none"><div class="modal-box">
  <h2 id="modal-title"></h2>
  <form id="modal-form"><label id="modal-label"></label><input id="modal-input" class="w100" autocomplete="off">
    <div id="modal-extra"></div>
    <div class="actions" style="margin-top:14px;justify-content:flex-end"><button type="button" id="modal-cancel">Annuler</button><button class="primary" id="modal-ok">OK</button></div>
  </form>
</div></div>

<script>
window.PARC = { url: <?= json_encode(['group' => url('group'), 'agent' => url('agent'), 'rustdesk' => url('rustdesk'), 'api' => url('groups_api')]) ?> };
</script>
<script src="assets/explorer.js?v=<?= APP_VERSION ?>"></script>
<?php layout_footer();
