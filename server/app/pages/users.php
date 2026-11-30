<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_role('admin');
$me = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('act');
    if ($act === 'create') {
        $u = post('username');
        $pw = (string)($_POST['password'] ?? '');
        $role = isset(ROLES[post('role')]) ? post('role') : 'viewer';
        if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $u)) flash('Identifiant invalide.', 'err');
        elseif (strlen($pw) < 10) flash('Mot de passe : 10 caractères minimum.', 'err');
        elseif (val('SELECT 1 FROM users WHERE username = ?', [$u])) flash('Cet identifiant existe déjà.', 'err');
        else {
            db_insert('users', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => $role, 'created_at' => time()]);
            audit('user.create', "$u ($role)");
            flash("Utilisateur $u créé.");
        }
    } elseif ($act === 'update') {
        $uid = (int)post('id');
        $target = row('SELECT * FROM users WHERE id = ?', [$uid]);
        if ($target) {
            $data = [];
            if (isset(ROLES[post('role')]) && $uid !== (int)$me['id']) $data['role'] = post('role');
            if (($pw = (string)($_POST['password'] ?? '')) !== '') {
                if (strlen($pw) < 10) { flash('Mot de passe : 10 caractères minimum.', 'err'); redirect(url('users')); }
                $data['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            }
            if ($data) { db_update('users', $data, 'id = ?', [$uid]); audit('user.update', $target['username']); flash('Utilisateur mis à jour.'); }
        }
    } elseif ($act === 'delete') {
        $uid = (int)post('id');
        if ($uid !== (int)$me['id']) {
            $name = val('SELECT username FROM users WHERE id = ?', [$uid]);
            q('DELETE FROM users WHERE id = ?', [$uid]);
            audit('user.delete', (string)$name);
            flash('Utilisateur supprimé.');
        }
    }
    redirect(url('users'));
}

$users = rows('SELECT * FROM users ORDER BY username');
layout_header('Utilisateurs', 'users');
page_title('Utilisateurs de la console');
?>
<div class="grid g2">
<div class="card" style="grid-column:1/-1"><table><thead><tr><th>Identifiant</th><th>Rôle</th><th>Dernière connexion</th><th>Modifier</th><th></th></tr></thead><tbody>
<?php foreach ($users as $u): ?>
  <tr><td><b><?= h($u['username']) ?></b></td><td><?= h(ROLE_LABELS[$u['role']] ?? $u['role']) ?></td><td class="small muted"><?= fmt_time($u['last_login'] ? (int)$u['last_login'] : null) ?></td>
    <td><form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="act" value="update"><input type="hidden" name="id" value="<?= $u['id'] ?>">
      <select name="role" <?= $u['id'] == $me['id'] ? 'disabled' : '' ?>><?php foreach (ROLE_LABELS as $k => $l): ?><option value="<?= $k ?>" <?= $u['role'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
      <input type="password" name="password" placeholder="Nouveau mot de passe" autocomplete="new-password"><button class="sm">OK</button></form></td>
    <td><?php if ($u['id'] != $me['id']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= $u['id'] ?>">
      <button class="sm danger" data-confirm="Supprimer <?= h($u['username']) ?> ?">Supprimer</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<div class="card"><h2>Nouvel utilisateur</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="create">
    <label>Identifiant</label><input name="username" class="w100" required>
    <label>Mot de passe</label><input type="password" name="password" class="w100" required minlength="10" autocomplete="new-password">
    <label>Rôle</label><select name="role" class="w100"><?php foreach (ROLE_LABELS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select>
    <p><button class="primary">Créer</button></p></form></div>
<div class="card"><h2>Rôles</h2><ul class="small">
  <li><b>Lecture seule</b> : consultation du parc, de l'inventaire et des alertes.</li>
  <li><b>Technicien</b> : actions sur les postes (scripts, déploiements, redémarrage), gestion des groupes et du catalogue, accès aux mots de passe RustDesk.</li>
  <li><b>Administrateur</b> : tout, plus réglages, synchronisation AD, utilisateurs, suppression de postes et journal d'audit.</li>
</ul></div>
</div>
<?php layout_footer();
