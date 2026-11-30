<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
$u = current_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = (string)($_POST['old'] ?? '');
    $n1 = (string)($_POST['new'] ?? '');
    if (!password_verify($old, $u['password_hash'])) flash('Mot de passe actuel incorrect.', 'err');
    elseif (strlen($n1) < 10) flash('10 caractères minimum.', 'err');
    elseif ($n1 !== ($_POST['new2'] ?? '')) flash('Les mots de passe ne correspondent pas.', 'err');
    else {
        db_update('users', ['password_hash' => password_hash($n1, PASSWORD_DEFAULT)], 'id = ?', [$u['id']]);
        audit('user.password', $u['username']);
        flash('Mot de passe modifié.');
    }
    redirect(url('account'));
}
layout_header('Mon compte');
page_title('Mon compte');
?>
<div class="card" style="max-width:480px">
  <dl class="kv"><dt>Identifiant</dt><dd><?= h($u['username']) ?></dd><dt>Rôle</dt><dd><?= h(ROLE_LABELS[$u['role']]) ?></dd></dl>
  <h2 style="margin-top:18px">Changer de mot de passe</h2>
  <form method="post"><?= csrf_field() ?>
    <label>Mot de passe actuel</label><input type="password" name="old" class="w100" required>
    <label>Nouveau mot de passe</label><input type="password" name="new" class="w100" required minlength="10">
    <label>Confirmation</label><input type="password" name="new2" class="w100" required minlength="10">
    <p><button class="primary">Enregistrer</button></p>
  </form>
</div>
<?php layout_footer();
