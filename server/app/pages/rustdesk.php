<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Lancement d'une session RustDesk (journalisée)
$a = row('SELECT * FROM agents WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$a || !$a['rustdesk_id']) { flash('ID RustDesk inconnu pour ce poste.', 'err'); back(url('agents')); }
$pw = can('tech') ? dec($a['rustdesk_password']) : '';
$rid = preg_replace('/[^0-9a-zA-Z_-]/', '', (string)$a['rustdesk_id']);
$uri = 'rustdesk://connection/new/' . $rid . ($pw !== '' ? '?password=' . rawurlencode($pw) : '');
audit('rustdesk.connect', $a['hostname'] . ' (' . $rid . ')');

layout_header('RustDesk · ' . $a['hostname'], 'agents');
page_title('Prise en main de ' . h($a['hostname']));
?>
<div class="card" style="max-width:620px">
  <p>Le client RustDesk de votre poste doit s'ouvrir automatiquement. Sinon, cliquez sur le bouton ci-dessous.</p>
  <p><a class="btn rd" id="go" href="<?= h($uri) ?>">▶ Ouvrir RustDesk</a>
     <a class="btn" href="<?= url('agent', ['id' => $a['id']]) ?>">Retour à la fiche</a></p>
  <dl class="kv">
    <dt>ID</dt><dd class="mono"><b><?= h($rid) ?></b> <button class="sm" type="button" data-copy="<?= h($rid) ?>">Copier</button></dd>
    <?php if ($pw !== ''): ?><dt>Mot de passe</dt><dd class="mono"><button class="sm" type="button" data-copy="<?= h($pw) ?>">Copier le mot de passe</button></dd><?php endif; ?>
    <dt>Serveur</dt><dd class="mono"><?= h(setting('rustdesk_host', '—')) ?></dd>
  </dl>
  <p class="help">Le client RustDesk du technicien doit être configuré sur le même serveur (ID/relais et clé) que les postes.</p>
</div>
<script>setTimeout(function(){ location.href = document.getElementById('go').href; }, 300);</script>
<?php layout_footer();
