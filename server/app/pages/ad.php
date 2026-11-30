<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('act');
    if (in_array($act, ['save', 'test', 'sync'], true) && isset($_POST['ad_host'])) {
        setting_set('ad_host', post('ad_host'));
        setting_set('ad_domain', strtolower(post('ad_domain')));
        setting_set('ad_user', post('ad_user'));
        if (($_POST['ad_pw'] ?? '') !== '') setting_set('ad_pw', enc((string)$_POST['ad_pw']));
        setting_set('ad_security', in_array(post('ad_security'), ['ldaps', 'starttls', 'none'], true) ? post('ad_security') : 'ldaps');
        setting_set('ad_verify_cert', post('ad_verify_cert') === '1' ? '1' : '0');
        setting_set('ad_base', post('ad_base'));
        setting_set('ldap_filter', post('ldap_filter') ?: '(objectClass=computer)');
        setting_set('ad_inherit', post('ad_inherit') === '1' ? '1' : '0');
        setting_set('ldap_sync_groups', post('ldap_sync_groups') === '1' ? '1' : '0');
        setting_set('ldap_group_prefix', post('ldap_group_prefix'));
        setting_set('ldap_sync_minutes', (string)max(0, (int)post('ldap_sync_minutes', '60')));
        setting_set('ad_enabled', '1');
        // anciens réglages remplacés par la configuration simplifiée
        setting_set('ldap_uri', '');
        audit('ad.settings', post('ad_host') . ' / ' . post('ad_domain'));
    }
    if ($act === 'save') flash('Réglages enregistrés.');
    if ($act === 'test') {
        $_SESSION['ad_diag'] = ad_diagnose(ad_config());
    }
    if ($act === 'sync') {
        try {
            $s = ad_sync_now();
            flash("Synchronisation terminée : {$s['computers']} ordinateur(s), {$s['matched']} relié(s) à un agent, {$s['ou_groups']} OU et {$s['sec_groups']} groupe(s) de sécurité importés.");
        } catch (Throwable $e) {
            flash('Synchronisation impossible : ' . $e->getMessage() . ' — lancez « Tester » pour un diagnostic détaillé.', 'err');
        }
    }
    if ($act === 'disable') {
        setting_set('ad_enabled', '0');
        flash('Synchronisation AD désactivée (les groupes existants sont conservés).');
    }
    if ($act === 'use_suggest') {
        if (post('domain') !== '') setting_set('ad_domain', post('domain'));
        setting_set('ad_base', '');
        flash('Domaine corrigé d\'après le contrôleur.');
        $_SESSION['ad_diag'] = ad_diagnose(ad_config());
    }
    redirect(url('ad'));
}

function ad_sync_now(): array
{
    $s = ldap_sync();
    audit('ldap.sync', json_encode($s));
    return $s;
}

$cfg = ad_config();
$diag = $_SESSION['ad_diag'] ?? null;
unset($_SESSION['ad_diag']);
$last = json_decode((string)setting('ldap_last_result', ''), true);
$adGroups = (int)val("SELECT COUNT(*) FROM pc_groups WHERE source IN ('ad_ou','ad_group')");
$agentsDn = (int)val("SELECT COUNT(*) FROM agents WHERE ad_dn IS NOT NULL AND ad_dn <> ''");
$v = fn($k, $d = '') => h($cfg[$k] ?? $d);
$chk = fn($k, $d = '0') => setting($k, $d) === '1' ? 'checked' : '';

layout_header('Active Directory', 'ad');
page_title('Active Directory / Samba AD');
?>
<?php if (!function_exists('ldap_connect')): ?>
  <div class="flash err">L'extension PHP LDAP est absente du serveur. Installez-la : <code>sudo apt install php-ldap && sudo systemctl restart php*-fpm</code></div>
<?php endif; ?>

<?php if ($diag): ?>
<div class="card">
  <h2><?= $diag['ok'] ? '✅ Connexion réussie' : '❌ Le test a échoué' ?></h2>
  <ul class="steps">
  <?php foreach ($diag['steps'] as $s): ?>
    <li><span class="st <?= $s['st'] === 'ok' ? 'ok' : ($s['st'] === 'ko' ? 'ko' : 'sk') ?>"><?= $s['st'] === 'ok' ? '✔' : ($s['st'] === 'ko' ? '✘' : '–') ?></span>
      <div><b><?= h($s['title']) ?></b> <span class="muted"><?= h($s['detail']) ?></span>
      <?php if ($s['hint']): ?><div class="small" style="color:var(--warn)">→ <?= h($s['hint']) ?></div><?php endif; ?></div></li>
  <?php endforeach; ?>
  </ul>
  <?php if (!empty($diag['suggest']['domain']) && $diag['suggest']['domain'] !== $cfg['domain']): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="use_suggest"><input type="hidden" name="domain" value="<?= h($diag['suggest']['domain']) ?>">
      <p class="small">Le contrôleur annonce le domaine <b><?= h($diag['suggest']['domain']) ?></b> (vous avez saisi « <?= h($cfg['domain']) ?> »).
      <button class="sm primary">Utiliser <?= h($diag['suggest']['domain']) ?></button></p></form>
  <?php endif; ?>
  <?php if ($diag['preview']): ?>
    <h2 style="margin-top:14px">Aperçu : groupes qui seront créés</h2>
    <table><thead><tr><th>OU / conteneur</th><th>Ordinateurs</th><th>Avec agent</th><th>Exemples</th></tr></thead><tbody>
    <?php foreach ($diag['preview'] as $o): ?><tr><td><?= h($o['label']) ?></td><td class="num"><?= $o['count'] ?></td><td class="num"><?= $o['matched'] ?></td>
      <td class="small muted"><?= h(implode(', ', $o['names'])) ?><?= $o['count'] > count($o['names']) ? '…' : '' ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="sync"><button class="primary">Synchroniser maintenant</button></form>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid g2">
<div class="card">
<form method="post" id="adform"><?= csrf_field() ?>
  <h2>1. Connexion au contrôleur de domaine</h2>
  <div class="form-row">
    <div><label>Adresse du contrôleur</label><input name="ad_host" class="w100" value="<?= $v('host') ?>" placeholder="192.168.0.10 ou dc1.mondomaine.lan" required></div>
    <div><label>Nom de domaine</label><input name="ad_domain" class="w100" value="<?= $v('domain') ?>" placeholder="mondomaine.lan" required></div>
  </div>
  <div class="form-row">
    <div><label>Utilisateur</label><input name="ad_user" class="w100" value="<?= $v('user') ?>" placeholder="svc-openvigie" autocomplete="off" required>
      <div class="help">Un simple compte du domaine suffit (lecture seule). Le domaine est ajouté automatiquement.</div></div>
    <div><label>Mot de passe</label><input type="password" name="ad_pw" class="w100" autocomplete="new-password"
      placeholder="<?= $cfg['password'] !== '' ? '•••••••• (inchangé)' : '' ?>"></div>
  </div>
  <label>Sécurité de la connexion</label>
  <select name="ad_security" class="w100">
    <option value="ldaps" <?= $cfg['security'] === 'ldaps' ? 'selected' : '' ?>>LDAPS — chiffré, port 636 (recommandé, fonctionne avec Samba AD)</option>
    <option value="starttls" <?= $cfg['security'] === 'starttls' ? 'selected' : '' ?>>StartTLS — chiffré, port 389</option>
    <option value="none" <?= $cfg['security'] === 'none' ? 'selected' : '' ?>>Non chiffré — port 389 (déconseillé, refusé par Samba par défaut)</option>
  </select>
  <label class="inline"><input type="checkbox" name="ad_verify_cert" value="1" <?= $cfg['verify_cert'] ? 'checked' : '' ?>>
    Vérifier le certificat du contrôleur</label>
  <div class="help">Laissez décoché si le contrôleur utilise un certificat auto-signé (cas par défaut de Samba AD et des AD sans autorité de certification).</div>

  <h2 style="margin-top:20px">2. Ce qu'il faut importer</h2>
  <label class="inline"><input type="checkbox" name="ad_inherit" value="1" <?= $chk('ad_inherit', '1') ?>>
    Un poste d'une sous-OU appartient aussi aux OU parentes</label>
  <label class="inline"><input type="checkbox" name="ldap_sync_groups" value="1" <?= $chk('ldap_sync_groups') ?>>
    Importer aussi les groupes de sécurité des ordinateurs</label>
  <div class="form-row">
    <div><label>Seulement les groupes commençant par</label><input name="ldap_group_prefix" class="w100" value="<?= h(setting('ldap_group_prefix', '')) ?>" placeholder="ex. GRP-PC- (vide = tous)"></div>
    <div style="flex:0 0 200px"><label>Synchronisation automatique</label>
      <select name="ldap_sync_minutes" class="w100"><?php $m = (int)setting('ldap_sync_minutes', 60); foreach ([0 => 'Manuelle uniquement', 15 => 'Toutes les 15 minutes', 60 => 'Toutes les heures', 360 => 'Toutes les 6 heures', 1440 => 'Une fois par jour'] as $k => $l): ?>
        <option value="<?= $k ?>" <?= $m === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  </div>

  <details style="margin-top:14px"><summary>Options avancées</summary>
    <label>Base de recherche</label><input name="ad_base" class="w100 mono" value="<?= $v('base') ?>" placeholder="<?= h(domain_to_dn($cfg['domain']) ?: 'DC=mondomaine,DC=lan') ?> (automatique)">
    <div class="help">Vide = tout le domaine. Pour limiter : <code>OU=Postes,<?= h(domain_to_dn($cfg['domain']) ?: 'DC=mondomaine,DC=lan') ?></code></div>
    <label>Filtre LDAP des ordinateurs</label><input name="ldap_filter" class="w100 mono" value="<?= $v('filter') ?>">
    <p class="small muted">Connexion utilisée : <span class="mono"><?= h($cfg['uri']) ?></span> · compte <span class="mono"><?= h($cfg['bind_dn']) ?></span> · base <span class="mono"><?= h($cfg['base_dn']) ?></span></p>
  </details>

  <div class="actions" style="margin-top:16px">
    <button class="primary" name="act" value="test">Enregistrer et tester</button>
    <button name="act" value="sync">Enregistrer et synchroniser</button>
    <button name="act" value="save">Enregistrer</button>
  </div>
</form>
</div>

<div class="card">
  <h2>État</h2>
  <dl class="kv">
    <dt>Synchronisation</dt><dd><?= ad_enabled() ? '<span class="badge ok">configurée</span>' : '<span class="badge">non configurée</span>' ?></dd>
    <dt>Dernière synchro</dt><dd><?= fmt_time(setting('ldap_last_sync') ? (int)setting('ldap_last_sync') : null) ?>
      <?= $last ? '<div class="small muted">' . (int)$last['computers'] . ' ordinateurs, ' . (int)$last['matched'] . ' reliés, ' . (int)$last['ou_groups'] . ' OU</div>' : '' ?></dd>
    <dt>Groupes AD</dt><dd><a href="<?= url('groups', ['src' => 'ad_ou']) ?>"><?= $adGroups ?> groupe(s)</a></dd>
    <dt>Postes Windows</dt><dd><?= $agentsDn ?> poste(s) ont remonté leur emplacement AD</dd>
  </dl>
  <?php if (ad_enabled()): ?><form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="disable">
    <button class="sm danger" data-confirm="Désactiver la synchronisation ?">Désactiver la synchronisation</button></form><?php endif; ?>

  <h2 style="margin-top:20px">Aide — Samba AD</h2>
  <ol class="small">
    <li>Créez un compte de lecture sur le contrôleur :<br>
      <code>samba-tool user create svc-openvigie 'MotDePasse!'</code><br><code>samba-tool user setexpiry svc-openvigie --noexpiry</code></li>
    <li>Nom de domaine : <code>samba-tool domain info 127.0.0.1</code> (ligne « Domain »).</li>
    <li>Sécurité : LDAPS, sans vérification du certificat (Samba génère un certificat auto-signé).</li>
  </ol>
  <h2 style="margin-top:14px">Aide — Windows AD</h2>
  <p class="small">Même principe. LDAPS (636) nécessite un certificat sur les contrôleurs (AD CS) ; à défaut, choisissez StartTLS, ou « non chiffré » si la stratégie « signature LDAP » n'est pas imposée.</p>
  <p class="small muted">Sans synchronisation, les postes Windows membres du domaine rejoignent quand même le groupe de leur OU grâce à l'agent.</p>
</div>
</div>
<?php layout_footer();
