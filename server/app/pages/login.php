<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if (current_user()) redirect('index.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // limitation des essais : 10 échecs par adresse IP ou 5 par identifiant en 15 minutes → blocage temporaire
    $since = time() - 900;
    $failIp = (int)val("SELECT COUNT(*) FROM audit_log WHERE action = 'login.failed' AND ip = ? AND ts >= ?", [client_ip(), $since]);
    $failUser = (int)val("SELECT COUNT(*) FROM audit_log WHERE action = 'login.failed' AND username = ? AND ts >= ?", [post('username'), $since]);
    if ($failIp >= 10 || $failUser >= 5) {
        db_insert('audit_log', ['ts' => time(), 'username' => post('username'), 'ip' => client_ip(), 'action' => 'login.blocked', 'details' => '']);
        sleep(1);
        $err = 'Trop de tentatives : réessayez dans 15 minutes.';
        goto show;
    }
    $u = row('SELECT * FROM users WHERE username = ?', [post('username')]);
    // durée identique que l'identifiant existe ou non (pas de devinette des comptes par le temps de réponse)
    $hash = $u['password_hash'] ?? '$2y$10$8BfmIdcAqLRHCbGHoqNcJOnlpGcng4JMXI5Lcp51ryuxNmAF8iib.';
    if (password_verify((string)($_POST['password'] ?? ''), $hash) && $u) {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['seen'] = $_SESSION['born'] = time();
        db_update('users', ['last_login' => time()], 'id = ?', [$u['id']]);
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            db_update('users', ['password_hash' => password_hash((string)$_POST['password'], PASSWORD_DEFAULT)], 'id = ?', [$u['id']]);
        }
        db_insert('audit_log', ['ts' => time(), 'username' => $u['username'], 'ip' => client_ip(), 'action' => 'login', 'details' => '']);
        redirect('index.php');
    }
    usleep(random_int(200000, 600000));
    db_insert('audit_log', ['ts' => time(), 'username' => post('username'), 'ip' => client_ip(), 'action' => 'login.failed', 'details' => '']);
    $err = 'Identifiant ou mot de passe incorrect.';
}
show:
layout_header('Connexion');
?>
<div class="card login">
  <h1>◆ <?= h(cfg('app_name')) ?></h1>
  <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" action="<?= url('login') ?>"><?= csrf_field() ?>
    <label>Identifiant</label><input name="username" class="w100" required autofocus value="<?= h(post('username')) ?>">
    <label>Mot de passe</label><input type="password" name="password" class="w100" required>
    <p><button class="primary w100">Se connecter</button></p>
  </form>
  <p class="small muted" style="text-align:center;margin:14px 0 0">OpenVigie — logiciel libre (AGPL-3.0) · <a href="<?= h(source_url()) ?>" target="_blank" rel="noopener">code source</a></p>
</div>
<?php layout_footer();
