<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if ((int)val('SELECT COUNT(*) FROM users') > 0) redirect('index.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = post('username');
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $u)) $err = 'Identifiant invalide (3 à 64 caractères).';
    elseif (strlen($p1) < 10) $err = 'Le mot de passe doit faire au moins 10 caractères.';
    elseif ($p1 !== $p2) $err = 'Les mots de passe ne correspondent pas.';
    else {
        $id = db_insert('users', ['username' => $u, 'password_hash' => password_hash($p1, PASSWORD_DEFAULT),
            'role' => 'admin', 'created_at' => time()]);
        session_regenerate_id(true);
        $_SESSION['seen'] = $_SESSION['born'] = time();
        $_SESSION['uid'] = $id;
        audit('setup', "Compte administrateur $u créé");
        flash('Bienvenue ! Commencez par renseigner les réglages (RustDesk, Active Directory).');
        redirect(url('settings'));
    }
}
layout_header('Installation');
?>
<div class="card login">
  <h1>◆ <?= h(cfg('app_name')) ?></h1>
  <p class="muted">Première installation : créez le compte administrateur.</p>
  <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
  <form method="post"><?= csrf_field() ?>
    <label>Identifiant</label><input name="username" class="w100" required value="<?= h(post('username', 'admin')) ?>">
    <label>Mot de passe</label><input type="password" name="password" class="w100" required minlength="10">
    <label>Confirmation</label><input type="password" name="password2" class="w100" required minlength="10">
    <p><button class="primary w100">Créer le compte</button></p>
  </form>
  <p class="small muted">Base : <?= h(db_driver()) ?> · PHP <?= PHP_VERSION ?> · LDAP <?= function_exists('ldap_connect') ? 'disponible' : 'absent (php-ldap)' ?></p>
</div>
<?php layout_footer();
