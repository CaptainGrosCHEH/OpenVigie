<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_role('admin');

$fields = [
    'general' => ['server_url', 'heartbeat_interval', 'policy_interval', 'inventory_hours', 'offline_minutes', 'disk_threshold', 'deploy_spread',
                  'agent_autoupdate', 'watch_services_windows', 'watch_services_linux', 'watch_services_macos'],
    'rustdesk' => ['rustdesk_host', 'rustdesk_relay', 'rustdesk_api', 'rustdesk_key', 'rustdesk_manage_pw'],
];
$checkboxes = ['agent_autoupdate', 'rustdesk_manage_pw'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sec = post('section');
    if ($sec === 'updates') {
        $mode = isset(UPDATE_MODES[post('update_mode')]) ? post('update_mode') : 'window';
        $hm = fn($v, $d) => preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $v) ? str_pad($v, 5, '0', STR_PAD_LEFT) : $d;
        $days = array_values(array_intersect(array_map('intval', (array)($_POST['update_window_days'] ?? [])), array_keys(WEEKDAYS)));
        if ($mode === 'window' && !$days) { flash('Choisissez au moins un jour pour la plage horaire.', 'err'); redirect(url('settings') . '#updates'); }
        setting_set('update_mode', $mode);
        setting_set('deploy_timing', post('deploy_timing') === 'shutdown' ? 'shutdown' : 'immediate');
        setting_set('update_window_start', $hm(post('update_window_start'), '12:00'));
        setting_set('update_window_end', $hm(post('update_window_end'), '14:00'));
        setting_set('update_window_days', implode(',', $days));
        setting_set('update_check_hours', (string)max(1, min(48, (int)post('update_check_hours', '6'))));
        setting_set('update_default_auto', post('update_default_auto') === '1' ? '1' : '0');
        setting_set('update_scope', post('update_scope') === 'all' ? 'all' : 'catalog');
        setting_set('update_ignore', trim(str_replace("\r", '', (string)($_POST['update_ignore'] ?? ''))));
        recount_updates();
        audit('settings.updates', $mode);
        flash('Réglages enregistrés : les postes les appliquent à leur prochain contact.');
    }
    if ($sec === 'notify') {
        foreach (['smtp_host', 'smtp_port', 'smtp_user', 'smtp_from', 'notify_to', 'teams_url', 'webhook_url'] as $k) setting_set($k, trim(post($k)));
        setting_set('smtp_secure', in_array(post('smtp_secure'), ['starttls', 'ssl', 'none'], true) ? post('smtp_secure') : 'starttls');
        setting_set('smtp_insecure', post('smtp_insecure') === '1' ? '1' : '0');
        if (post('smtp_pass') !== '') setting_set('smtp_pass', enc(post('smtp_pass')));
        if (post('smtp_pass_clear') === '1') setting_set('smtp_pass', '');
        foreach (NOTIFY_EVENTS as $ev => $_) {
            $v = post('notify_ev_' . $ev);
            setting_set('notify_ev_' . $ev, $ev === 'offline' ? (in_array($v, ['all', 'critical'], true) ? $v : '0') : ($v === '1' ? '1' : '0'));
        }
        setting_set('webhook_resolved', post('webhook_resolved') === '1' ? '1' : '0');
        audit('settings.notify');
        $bad = array_filter(array_map('trim', preg_split('/[,;\s]+/', post('notify_to'))), fn($m) => $m !== '' && !filter_var($m, FILTER_VALIDATE_EMAIL));
        flash($bad ? 'Enregistré, mais adresse(s) ignorée(s) car invalide(s) : ' . implode(', ', $bad) : 'Réglages des notifications enregistrés.', $bad ? 'err' : 'ok');
        if (post('act') === 'notify_test') {
            $res = [];
            foreach (notify_channels() as $ch) {
                try {
                    notify_send($ch, '🔔 Test de notification OpenVigie', 'Si vous lisez ce message, les notifications « ' . ['email' => 'e-mail', 'teams' => 'Teams', 'webhook' => 'webhook'][$ch] . ' » fonctionnent.', 'ok', notify_link(null));
                    $res[] = "✅ $ch";
                } catch (Throwable $e) { $res[] = "❌ $ch : " . $e->getMessage(); }
            }
            flash($res ? 'Test : ' . implode(' · ', $res) : 'Aucun canal configuré (serveur SMTP + destinataires, ou adresse Teams / webhook).', $res && !preg_grep('/^❌/', $res) ? 'ok' : 'err');
        }
    }
    if (isset($fields[$sec])) {
        foreach ($fields[$sec] as $k) {
            setting_set($k, in_array($k, $checkboxes, true) ? (post($k) === '1' ? '1' : '0') : post($k));
        }
        audit('settings.' . $sec);
        if ($sec === 'rustdesk' && signing_enabled() && setting('rustdesk_host', '') !== '' && !rustdesk_signed()) $GLOBALS['sign_needed'] = true;
        flash('Réglages enregistrés.');
    }
    switch (post('act')) {
        case 'signing_enable':
            $pub = trim(post('pub'));
            $der = base64_decode($pub, true);
            $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($pub, 64, "\n") . "-----END PUBLIC KEY-----\n";
            $k = $der ? openssl_pkey_get_public($pem) : false;
            $det = $k ? openssl_pkey_get_details($k) : [];
            if (signing_enabled()) { flash('La signature est déjà activée.', 'err'); }
            elseif (($det['ec']['curve_name'] ?? '') !== 'prime256v1') { flash('Clé publique invalide.', 'err'); }
            else {
                setting_set('signing_pubkey', $pub);
                audit('signing.enable', signing_fingerprint($pub));
                flash('Signature activée. Les postes retiennent votre clé à leur prochain contact : signez maintenant les logiciels du catalogue.');
                redirect(url('sign', ['next' => url('settings') . '#signing']));
            }
            $sec = 'signing';
            break;
        case 'signing_change':
            $blob = (string)($_POST['blob'] ?? '');
            $env = json_decode($blob, true);
            $new = (string)($env['data']['pub'] ?? '');
            if (!signing_enabled() || ($env['kind'] ?? '') !== 'key' || ($env['data']['prev'] ?? '') !== signing_pub() || !sig_verify($blob, (string)($_POST['sig'] ?? ''))) {
                flash('Changement refusé : il doit être signé avec la clé actuelle.', 'err');
            } else {
                $chain = signing_chain();
                $chain[] = ['blob' => $blob, 'sig' => (string)$_POST['sig']];
                setting_set('signing_chain', json_encode($chain));
                setting_set('signing_pubkey', $new);
                q('UPDATE packages SET manifest_sig = NULL, manifest_blob = NULL');
                foreach (['agent_release_blob', 'agent_release_sig', 'rustdesk_blob', 'rustdesk_sig'] as $k) setting_set($k, '');
                audit('signing.' . ($new === '' ? 'disable' : 'rotate'), signing_fingerprint($new));
                flash($new === '' ? 'Signature désactivée : les postes l\'abandonnent à leur prochain contact.'
                    : 'Nouvelle clé enregistrée. Les postes l\'adoptent à leur prochain contact ; signez de nouveau le catalogue avec cette clé.');
                if ($new !== '') redirect(url('sign', ['next' => url('settings') . '#signing']));
            }
            $sec = 'signing';
            break;
        case 'signing_lost':
            setting_set('signing_pubkey', '');
            audit('signing.lost', '');
            flash('Clé oubliée par le serveur. Les postes qui la connaissent continuent de l\'exiger : réinitialisez-les sur place (vigie-agent signing-reset).', 'info');
            $sec = 'signing';
            break;
        case 'fingerprint':
            setting_set('tls_fingerprint', strtoupper(trim(post('tls_fingerprint'))));
            audit('settings.fingerprint');
            flash('Empreinte enregistrée.');
            $sec = 'enroll';
            break;
        case 'regen_token':
            setting_set('enroll_token', bin2hex(random_bytes(16)));
            audit('settings.enroll_token');
            flash('Nouveau jeton généré. Les agents déjà enrôlés ne sont pas affectés.');
            $sec = 'enroll';
            break;
        case 'rustdesk_reset_all':
            q('UPDATE agents SET rustdesk_password = NULL, rustdesk_hash = NULL');
            audit('rustdesk.reset_all');
            flash('Tous les mots de passe RustDesk seront régénérés.');
            $sec = 'rustdesk';
            break;
    }
    redirect(url('settings') . '#' . $sec);
}

$s = fn($k, $d = '') => h(setting($k, $d));
$chk = fn($k, $d = '0') => setting($k, $d) === '1' ? 'checked' : '';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$guess = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'serveur') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
$serverUrl = setting('server_url', '') ?: $guess;
$token = (string)setting('enroll_token');
$fp = (string)setting('tls_fingerprint', '');
$fpArg = ($fp !== '' && str_starts_with($serverUrl, 'https')) ? ' --fingerprint ' . $fp : '';
$skArg = signing_enabled() ? ' --signing-key ' . signing_pub() : '';
$agentFiles = array_filter(glob(cfg('agent_dir') . '/vigie-agent-*') ?: [], fn($f) => !str_ends_with($f, '.sha256') && !str_ends_with($f, '.tmp'));
$agentVersion = is_file(cfg('agent_dir') . '/VERSION') ? trim((string)file_get_contents(cfg('agent_dir') . '/VERSION')) : '';

layout_header('Réglages', 'settings');
page_title('Réglages');
?>
<div class="tabs">
  <a href="#" data-tab="general">Général</a>
  <a href="#" data-tab="enroll">Enrôlement &amp; agent</a>
  <a href="#" data-tab="updates">Installations &amp; mises à jour</a>
  <a href="#" data-tab="notify">Notifications</a>
  <a href="#" data-tab="rustdesk">RustDesk</a>
  <a href="#" data-tab="signing">Signature<?= signing_enabled() ? ' 🔒' : '' ?></a>
  <a href="<?= url('ad') ?>">Active Directory →</a>
</div>

<div class="tab" id="tab-general"><div class="card">
<form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="general">
  <label>URL publique du serveur (vue par les agents)</label><input name="server_url" class="w100" value="<?= $s('server_url') ?>" placeholder="<?= h($guess) ?>">
  <div class="form-row">
    <div><label>Intervalle heartbeat (s)</label><input type="number" min="15" name="heartbeat_interval" value="<?= $s('heartbeat_interval', '60') ?>" class="w100"></div>
    <div><label>Vérification des déploiements (min)</label><input type="number" min="1" name="policy_interval" value="<?= $s('policy_interval', '15') ?>" class="w100"></div>
    <div><label>Inventaire complet (h)</label><input type="number" min="1" name="inventory_hours" value="<?= $s('inventory_hours', '24') ?>" class="w100"></div>
  </div>
  <div class="form-row">
    <div><label>Alerte « hors ligne » par défaut après (min)</label><input type="number" min="0" name="offline_minutes" value="<?= $s('offline_minutes', '15') ?>" class="w100">
      <div class="help">0 = aucune alerte. Modifiable poste par poste (fiche du poste, ou en lot depuis la liste des postes).</div></div>
    <div><label>Alerte disque au-delà de (%)</label><input type="number" min="50" max="100" name="disk_threshold" value="<?= $s('disk_threshold', '90') ?>" class="w100"></div>
  </div>
  <div class="form-row">
    <div><label>Étalement des déploiements (s)</label><input type="number" min="0" name="deploy_spread" value="<?= $s('deploy_spread') ?>" class="w100" placeholder="automatique (<?= deploy_spread() ?> s)">
      <div class="help">Quand un logiciel est affecté à beaucoup de postes, chacun attend un délai aléatoire jusqu'à cette valeur pour ne pas saturer le serveur. Vide = automatique.</div></div>
  </div>
  <p class="help">Notifications par e-mail, Teams ou webhook : onglet <a href="#" onclick="document.querySelector('[data-tab=notify]').click();return false">Notifications</a>.</p>
  <label>Services à surveiller (séparés par des virgules)</label>
  <div class="form-row">
    <div><input name="watch_services_windows" class="w100" value="<?= $s('watch_services_windows') ?>" placeholder="Windows : Spooler, WinDefend"></div>
    <div><input name="watch_services_linux" class="w100" value="<?= $s('watch_services_linux') ?>" placeholder="Linux : ssh, cron"></div>
    <div><input name="watch_services_macos" class="w100" value="<?= $s('watch_services_macos') ?>" placeholder="macOS : com.openssh.sshd"></div>
  </div>
  <label class="inline"><input type="checkbox" name="agent_autoupdate" value="1" <?= $chk('agent_autoupdate', '1') ?>> Mise à jour automatique des agents</label>
  <p><button class="primary">Enregistrer</button></p>
</form></div></div>

<div class="tab" id="tab-enroll">
<div class="card">
  <h2>Jeton d'enrôlement</h2>
  <p class="mono"><b><?= h($token) ?></b> <button class="sm" type="button" data-copy="<?= h($token) ?>">Copier</button></p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="regen_token"><button class="sm danger" data-confirm="Régénérer le jeton ? Les scripts d'installation devront être mis à jour.">Régénérer</button></form>
  <h2 style="margin-top:18px">Installation de l'agent</h2>
  <h2 style="margin-top:18px">Certificat du serveur</h2>
  <form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="act" value="fingerprint">
    <div><label>Empreinte SHA-256 (certificat auto-signé)</label><input name="tls_fingerprint" class="w100 mono" value="<?= h($fp) ?>" placeholder="AB:CD:EF:…"></div>
    <div style="flex:0 0 auto"><button>Enregistrer</button></div></form>
  <p class="help">Avec un certificat auto-signé, l'agent n'accepte que le certificat dont l'empreinte est épinglée. Pour l'obtenir sur le serveur :
    <code>openssl x509 -in /etc/ssl/openvigie/fullchain.pem -noout -fingerprint -sha256</code>. Laissez vide avec Let's Encrypt.</p>

  <h2 style="margin-top:18px">Installation par double-clic</h2>
  <p class="small">Placez ce fichier <code>vigie-agent.ini</code> à côté de l'exécutable : un double-clic installe l'agent sans question.</p>
  <pre>server=<?= h($serverUrl) ?>

token=<?= h($token) ?><?= $fpArg ? "\nfingerprint=" . h($fp) : '' ?><?= $skArg ? "\nsigning_key=" . h(signing_pub()) : '' ?></pre>
  <p class="small">Windows (PowerShell en administrateur) :</p>
  <pre>.\vigie-agent-windows-amd64.exe install --server <?= h($serverUrl) ?> --token <?= h($token) . h($fpArg) . h($skArg) ?></pre>
  <p class="small">Linux / macOS (root) :</p>
  <pre>sudo ./vigie-agent-linux-amd64 install --server <?= h($serverUrl) ?> --token <?= h($token) . h($fpArg) . h($skArg) ?>

sudo ./vigie-agent-darwin-arm64 install --server <?= h($serverUrl) ?> --token <?= h($token) . h($fpArg) . h($skArg) ?></pre>
  <p class="small">Déploiement par GPO (script de démarrage ordinateur) : voir <code>deploy/gpo-install.cmd</code>. Option <code>--fingerprint</code> si le certificat est auto-signé, <code>--ca chemin.pem</code> s'il est signé par une AC interne.</p>
</div>
<div class="card">
  <h2>Binaires de l'agent</h2>
  <p class="small">Déposez les binaires compilés dans <code>data/agent/</code> avec un fichier <code>VERSION</code> : les agents plus anciens se mettront à jour automatiquement.</p>
  <p>Version publiée : <b><?= h($agentVersion ?: '—') ?></b></p>
  <table><tbody><?php foreach ($agentFiles as $f): ?><tr><td class="mono"><a href="<?= url('agent_file', ['f' => basename($f)]) ?>"><?= h(basename($f)) ?></a></td><td class="num"><?= fmt_bytes(filesize($f)) ?></td></tr><?php endforeach; ?>
  <?php if (!$agentFiles): ?><tr><td class="muted">Aucun binaire.</td></tr><?php endif; ?></tbody></table>
</div>
</div>

<div class="tab" id="tab-updates"><div class="card">
<form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="updates">
  <h2>Installation des logiciels déployés</h2>
  <p class="small">Quand un logiciel est affecté à un groupe (ou retiré), quand l'installer sur les postes ? Ce choix par défaut peut être
    changé affectation par affectation (« Déployer… »). Les actions ponctuelles (bouton « Installer maintenant » d'un poste) restent immédiates.</p>
  <?php $dt = deploy_timing_default(); ?>
  <div class="mode-pick">
    <label class="mode-opt"><input type="radio" name="deploy_timing" value="immediate" <?= $dt === 'immediate' ? 'checked' : '' ?>>
      <span><b>⚡ Immédiatement</b><small>Au prochain contact du poste (quelques minutes). L'utilisateur peut voir l'installation se faire.
        S'il éteint son poste pendant l'installation, l'arrêt attend la fin de l'installation (dans la limite de quelques minutes).</small></span></label>
    <label class="mode-opt"><input type="radio" name="deploy_timing" value="shutdown" <?= $dt === 'shutdown' ? 'checked' : '' ?>>
      <span><b>⏻ À l'arrêt ou au redémarrage du poste</b><small>Aucune gêne : l'installation se fait quand l'utilisateur éteint son poste
        (9 min au maximum sous Windows, 13 min sous Linux). Ce qui n'a pas pu être fait est rattrapé au démarrage suivant. macOS : au démarrage suivant.</small></span></label>
  </div>
  <h2 style="margin-top:18px">Mises à jour des logiciels</h2>
  <p class="small">Les logiciels du catalogue marqués <b>« Maintenir à jour »</b> sont mis à jour automatiquement par les agents. Le bouton
    « Mettre à jour maintenant » de la console agit toujours immédiatement, quel que soit le mode choisi ici.</p>
  <?php $um = update_config(); ?>
  <h2>Quand appliquer les mises à jour ?</h2>
  <div class="mode-pick">
    <label class="mode-opt"><input type="radio" name="update_mode" value="window" <?= $um['mode'] === 'window' ? 'checked' : '' ?>>
      <span><b>🕒 Pendant une plage horaire</b><small>Par exemple entre midi et deux, ou la nuit si les postes restent allumés. Un logiciel ouvert
        (navigateur…) peut être fermé ou demander à être relancé.</small></span></label>
    <label class="mode-opt"><input type="radio" name="update_mode" value="shutdown" <?= $um['mode'] === 'shutdown' ? 'checked' : '' ?>>
      <span><b>⏻ À l'arrêt ou au redémarrage du poste</b><small>Aucune gêne pour l'utilisateur : les mises à jour s'installent quand il éteint
        ou redémarre son poste (quelques minutes de plus, 9 min au maximum sous Windows). Ce qui n'a pas pu être fait est rattrapé au démarrage suivant.
        macOS : au démarrage suivant.</small></span></label>
    <label class="mode-opt"><input type="radio" name="update_mode" value="immediate" <?= $um['mode'] === 'immediate' ? 'checked' : '' ?>>
      <span><b>⚡ Dès qu'une mise à jour est disponible</b><small>Le plus réactif (failles de sécurité), mais l'utilisateur peut être dérangé
        en pleine journée.</small></span></label>
  </div>
  <div id="upd-window" class="form-row" style="align-items:flex-end">
    <div style="flex:0 0 130px"><label>De</label><input type="time" name="update_window_start" value="<?= h($um['start']) ?>" class="w100"></div>
    <div style="flex:0 0 130px"><label>À</label><input type="time" name="update_window_end" value="<?= h($um['end']) ?>" class="w100"></div>
    <div><label>Jours</label><div class="days">
      <?php foreach (WEEKDAYS as $d => $l): ?><label class="day"><input type="checkbox" name="update_window_days[]" value="<?= $d ?>" <?= in_array($d, $um['days'], true) ? 'checked' : '' ?>><span><?= $l ?></span></label><?php endforeach; ?>
    </div></div>
  </div>
  <p class="help" id="upd-window-help">Heure locale de chaque poste. Une plage qui passe minuit (ex. 22:00 → 06:00) est acceptée ; les postes démarrent
    à un moment aléatoire dans le premier quart d'heure pour ne pas tous télécharger en même temps.</p>
  <h2 style="margin-top:18px">Périmètre</h2>
  <label class="inline"><input type="radio" name="update_scope" value="catalog" <?= update_scope() === 'catalog' ? 'checked' : '' ?>>
    <span><b>Uniquement les logiciels déployés par OpenVigie</b> (catalogue) — recommandé</span></label>
  <label class="inline"><input type="radio" name="update_scope" value="all" <?= update_scope() === 'all' ? 'checked' : '' ?>>
    <span><b>Tous les logiciels des postes</b> — affiche aussi les logiciels installés hors OpenVigie, à mettre à jour d'un clic (jamais automatiquement)</span></label>
  <label style="margin-top:10px">Logiciels à ne jamais proposer (identifiants winget / apt / Homebrew, un par ligne)</label>
  <textarea name="update_ignore" rows="5" class="mono w100"><?= h((string)setting('update_ignore', UPDATE_IGNORE_DEFAULT)) ?></textarea>
  <div class="help">Par défaut : Edge et WebView2 (mis à jour par Microsoft Edge Update), le Programme d'installation d'applications… Le bouton « Ignorer »
    de la page Mises à jour complète cette liste.</div>
  <h2 style="margin-top:18px">Détection</h2>
  <div class="form-row">
    <div style="flex:0 0 260px"><label>Rechercher les mises à jour toutes les</label>
      <select name="update_check_hours" class="w100"><?php foreach ([1 => '1 heure', 3 => '3 heures', 6 => '6 heures', 12 => '12 heures', 24 => '24 heures'] as $v => $l): ?>
        <option value="<?= $v ?>" <?= $um['check_hours'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  </div>
  <label class="inline"><input type="checkbox" name="update_default_auto" value="1" <?= $chk('update_default_auto', '1') ?>> Cocher « Maintenir à jour » pour les logiciels ajoutés au catalogue</label>
  <p><button class="primary">Enregistrer</button></p>
</form>
<script>
(function () {
  function sync() { var w = document.querySelector('input[name=update_mode]:checked').value === 'window';
    document.getElementById('upd-window').style.display = w ? '' : 'none'; document.getElementById('upd-window-help').style.display = w ? '' : 'none'; }
  document.querySelectorAll('input[name=update_mode]').forEach(function (r) { r.addEventListener('change', sync); }); sync();
})();
</script>
</div></div>

<div class="tab" id="tab-notify"><div class="card">
<form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="notify">
  <p class="small">Les alertes choisies ci-dessous sont envoyées sur chaque canal configuré. Envoi par la tâche planifiée (chaque minute) ;
    au-delà de <?= NOTIFY_DIGEST_OVER ?> alertes en attente, un seul message récapitulatif est envoyé.</p>
  <div class="grid g2">
  <div>
    <h2>✉️ E-mail</h2>
    <div class="form-row">
      <div><label>Serveur SMTP</label><input name="smtp_host" class="w100" value="<?= $s('smtp_host') ?>" placeholder="smtp.office365.com, ssl0.ovh.net…"></div>
      <div style="flex:0 0 90px"><label>Port</label><input name="smtp_port" type="number" class="w100" value="<?= $s('smtp_port', '587') ?>"></div>
      <div style="flex:0 0 210px"><label>Chiffrement</label><select name="smtp_secure" class="w100">
        <?php foreach (['starttls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'Aucun (25, relais interne)'] as $v => $l): ?>
        <option value="<?= $v ?>" <?= setting('smtp_secure', 'starttls') === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="form-row">
      <div><label>Utilisateur <span class="muted">(vide = sans authentification)</span></label><input name="smtp_user" class="w100" value="<?= $s('smtp_user') ?>" autocomplete="off"></div>
      <div><label>Mot de passe</label><input name="smtp_pass" type="password" class="w100" autocomplete="new-password" placeholder="<?= setting('smtp_pass', '') !== '' ? '•••••• (inchangé)' : '' ?>"></div>
    </div>
    <?php if (setting('smtp_pass', '') !== ''): ?><label class="inline small"><input type="checkbox" name="smtp_pass_clear" value="1"> Effacer le mot de passe enregistré</label><?php endif; ?>
    <label>Expéditeur</label><input name="smtp_from" class="w100" value="<?= $s('smtp_from') ?>" placeholder="openvigie@mondomaine.fr">
    <label>Destinataires <span class="muted">(séparés par des virgules)</span></label><input name="notify_to" class="w100" value="<?= $s('notify_to') ?>" placeholder="support@mondomaine.fr, admin@mondomaine.fr">
    <label class="inline small"><input type="checkbox" name="smtp_insecure" value="1" <?= $chk('smtp_insecure') ?>> Serveur interne à certificat auto-signé (ne pas vérifier le certificat)</label>
    <div class="help">Microsoft 365 : smtp.office365.com, port 587, STARTTLS, avec une boîte autorisée à l'« authentification SMTP ». Mot de passe chiffré dans la base.</div>
  </div>
  <div>
    <h2>💬 Microsoft Teams</h2>
    <label>Adresse du workflow Teams</label><input name="teams_url" class="w100" value="<?= $s('teams_url') ?>" placeholder="https://….logic.azure.com/workflows/… ou https://….powerplatform.com/…">
    <div class="help">Dans le canal Teams : <b>…</b> › <b>Workflows</b> › modèle <b>« Publier dans un canal lorsqu'une requête webhook est reçue »</b>,
      puis copiez l'adresse fournie. Les messages sont des cartes avec un bouton vers le poste concerné.</div>
    <h2 style="margin-top:18px">🔗 Webhook générique</h2>
    <label>Slack, Mattermost, Discord, Rocket.Chat…</label><input name="webhook_url" class="w100" value="<?= $s('webhook_url') ?>" placeholder="https://…">
    <div class="help">Reçoit <span class="mono">{"text": …, "content": …}</span>. Ancien connecteur Teams « Incoming Webhook » : remplacez-le par un workflow (ci-contre), Microsoft l'a retiré.</div>
  </div>
  </div>
  <h2 style="margin-top:18px">Alertes à notifier</h2>
  <?php foreach (NOTIFY_EVENTS as $ev => [$label, $def]): $v = (string)setting('notify_ev_' . $ev, $def); ?>
    <?php if ($ev === 'offline'): ?>
    <div class="form-row" style="align-items:center;margin:4px 0"><div style="flex:0 0 auto"><?= h($label) ?> :</div>
      <div style="flex:0 0 340px"><select name="notify_ev_offline" class="w100">
        <option value="critical" <?= $v === 'critical' ? 'selected' : '' ?>>seulement les postes marqués « critiques »</option>
        <option value="all" <?= $v === 'all' ? 'selected' : '' ?>>tous les postes</option>
        <option value="0" <?= $v === '0' ? 'selected' : '' ?>>jamais</option></select></div>
      <div class="help" style="flex:1">Marquer un poste critique : fiche du poste, bouton ★ (serveurs, postes d'accueil…). <?= (int)val('SELECT COUNT(*) FROM agents WHERE critical = 1') ?> poste(s) critique(s).</div></div>
    <?php else: ?>
    <div><label class="inline"><input type="checkbox" name="notify_ev_<?= $ev ?>" value="1" <?= $v === '1' ? 'checked' : '' ?>> <?= h($label) ?></label></div>
    <?php endif; ?>
  <?php endforeach; ?>
  <div><label class="inline"><input type="checkbox" name="webhook_resolved" value="1" <?= $chk('webhook_resolved', '1') ?>> Prévenir aussi quand une alerte notifiée est résolue</label></div>
  <p style="display:flex;gap:8px"><button class="primary">Enregistrer</button><button name="act" value="notify_test">Enregistrer et envoyer un test</button></p>
</form>
<?php $hist = rows('SELECT * FROM notify_queue ORDER BY id DESC LIMIT 15'); if ($hist): ?>
  <h2 style="margin-top:18px">Derniers envois</h2>
  <table><thead><tr><th>Date</th><th>Message</th><th>État</th></tr></thead><tbody>
  <?php foreach ($hist as $n): ?><tr><td class="small nowrap"><?= fmt_time((int)$n['created_at']) ?></td><td class="small"><?= h(notify_icon($n) . ' ' . $n['title']) ?> <span class="muted">— <?= h(mb_strimwidth((string)$n['body'], 0, 90, '…')) ?></span></td>
    <td class="small"><?= $n['sent_at'] === null ? '<span class="badge info">En attente</span>' : ($n['error'] ? '<span class="badge warn" title="' . h($n['error']) . '">' . ((int)$n['attempts'] >= 5 ? 'Échec' : 'Partiel') . '</span> <span class="muted">' . h(mb_strimwidth((string)$n['error'], 0, 60, '…')) . '</span>' : '<span class="badge ok">Envoyé</span>') ?></td></tr><?php endforeach; ?>
  </tbody></table>
<?php endif; ?>
</div></div>

<div class="tab" id="tab-signing">
<?php if (!signing_enabled()): ?>
  <div class="card">
    <h2>Signature des commandes et des logiciels</h2>
    <p>Une fois la signature activée, les postes <b>refusent tout ce qui n'a pas été signé avec votre clé</b> : scripts, redémarrages, désinstallations,
      logiciels du catalogue, nouvelles versions de l'agent et configuration RustDesk. Même un attaquant qui prendrait le contrôle de ce serveur
      ne pourrait rien faire exécuter sur le parc.</p>
    <ul class="small">
      <li>La clé est créée <b>dans votre navigateur</b> et enregistrée dans un fichier chiffré par une phrase de passe. Le serveur ne reçoit que la clé publique.</li>
      <li>Gardez ce fichier hors du serveur (clé USB, gestionnaire de mots de passe, coffre). <b>Sans lui, impossible de signer</b>, ni de changer de clé
        sans intervenir sur chaque poste.</li>
      <li>À chaque action (script, redémarrage…), la console vous montre ce qui va être exécuté et vous le signez en un clic.</li>
    </ul>
    <div class="form-row" style="align-items:flex-end">
      <div><label>Phrase de passe (12 caractères minimum)</label><input type="password" id="sk-p1" class="w100" autocomplete="new-password"></div>
      <div><label>Confirmation</label><input type="password" id="sk-p2" class="w100" autocomplete="new-password"></div>
      <div style="flex:0 0 auto"><button type="button" class="primary" id="sk-gen">Créer ma clé de signature</button></div>
    </div>
    <p id="sk-msg" class="small"></p>
    <form method="post" id="sk-form" hidden><?= csrf_field() ?><input type="hidden" name="act" value="signing_enable"><input type="hidden" name="pub" id="sk-pub">
      <div class="flash info">💾 Le fichier <b id="sk-name"></b> vient d'être téléchargé. Rangez-le en lieu sûr <b>avant</b> d'activer la signature
        (et faites-en une copie de secours).</div>
      <label class="inline"><input type="checkbox" required> J'ai rangé le fichier de clé en lieu sûr et je connais sa phrase de passe</label>
      <p><button class="primary">Activer la signature</button> <button type="button" class="sm" id="sk-again">Télécharger de nouveau le fichier</button></p>
    </form>
    <details class="small"><summary>J'ai déjà une clé (réactivation, nouveau serveur)</summary>
      <p>Ouvrez votre fichier de clé : sa clé publique sera enregistrée.</p>
      <div class="form-row" style="align-items:flex-end"><div><input type="file" id="sk-file"></div><div><input type="password" id="sk-fpass" placeholder="Phrase de passe" class="w100"></div>
        <div style="flex:0 0 auto"><button type="button" id="sk-import">Utiliser cette clé</button></div></div>
    </details>
  </div>
  <script src="assets/signing.js?v=<?= APP_VERSION ?>"></script>
  <script>
  (function () {
    var S = window.ParcSign, file = null;
    function $(i) { return document.getElementById(i); }
    if (!S.supported) { $('sk-msg').innerHTML = '<span style="color:var(--crit)">Connectez-vous en HTTPS pour créer une clé (fonctions cryptographiques du navigateur).</span>'; $('sk-gen').disabled = true; return; }
    $('sk-gen').addEventListener('click', function () {
      var p = $('sk-p1').value;
      if (p.length < 12) { $('sk-msg').textContent = 'La phrase de passe doit faire au moins 12 caractères.'; return; }
      if (p !== $('sk-p2').value) { $('sk-msg').textContent = 'Les deux saisies ne correspondent pas.'; return; }
      $('sk-msg').textContent = 'Création de la clé…';
      S.generate(p).then(function (k) {
        file = k; $('sk-pub').value = k.pub;
        var name = 'openvigie-signature-' + k.fp.replace(/:/g, '').slice(0, 8).toLowerCase() + '.key';
        $('sk-name').textContent = name; file.name = name;
        S.download(name, k.file);
        S.storeFile(k.file);
        $('sk-msg').innerHTML = 'Clé créée — empreinte <b class="mono">' + k.fp + '</b>';
        $('sk-form').hidden = false; $('sk-gen').disabled = true; $('sk-p1').value = $('sk-p2').value = '';
      });
    });
    $('sk-again').addEventListener('click', function () { if (file) S.download(file.name, file.file); });
    $('sk-import').addEventListener('click', function () {
      var f = $('sk-file').files[0]; if (!f) return;
      f.text().then(function (t) { return S.open(t, $('sk-fpass').value); }).then(function (k) {
        $('sk-pub').value = k.pub; $('sk-form').querySelector('[required]').checked = true; $('sk-form').submit();
      }).catch(function (e) { alert(e.message); });
    });
  })();
  </script>
<?php else:
  $fp = signing_fingerprint();
  $fpRaw = strtolower(str_replace(':', '', $fp));
  $nOk = (int)val('SELECT COUNT(*) FROM agents WHERE signing_fp = ?', [$fpRaw]);
  $nNone = (int)val("SELECT COUNT(*) FROM agents WHERE signing_fp IS NULL OR signing_fp = ''");
  $nTotal = (int)val('SELECT COUNT(*) FROM agents');
  $todo = signing_todo(); ?>
  <div class="grid g2">
    <div class="card">
      <h2>🔒 Signature activée</h2>
      <dl class="kv">
        <dt>Empreinte de la clé</dt><dd class="mono"><b><?= h($fp) ?></b></dd>
        <dt>Postes protégés</dt><dd><b><?= $nOk ?></b> / <?= $nTotal ?> <span class="small muted">(clé retenue par l'agent)</span></dd>
        <?php if ($nNone): ?><dt>En attente</dt><dd><?= $nNone ?> poste(s) : agent antérieur à 0.5.0 ou pas encore contacté</dd><?php endif; ?>
        <?php if ($nTotal - $nOk - $nNone > 0): ?><dt>Autre clé</dt><dd style="color:var(--crit)"><?= $nTotal - $nOk - $nNone ?> poste(s) retiennent une autre clé
          (<a href="<?= url('agents') ?>">à réinitialiser sur place</a>)</dd><?php endif; ?>
        <dt>À signer</dt><dd><?= $todo['total'] ? '<a class="btn sm primary" href="' . url('sign') . '">' . $todo['total'] . ' élément(s) à signer</a>' : '✓ rien' ?></dd>
      </dl>
      <p class="small" style="margin-bottom:4px">Pour qu'un nouveau poste ne puisse jamais recevoir une autre clé, ajoutez à sa commande d'installation
        (ou <span class="mono">signing_key=…</span> dans <span class="mono">vigie-agent.ini</span>) — sinon l'agent retient la clé annoncée par le serveur à son premier contact :</p>
      <pre class="lib-code" style="white-space:pre-wrap;word-break:break-all" id="sk-arg">--signing-key <?= h(signing_pub()) ?></pre>
      <button type="button" class="sm" onclick="navigator.clipboard.writeText(document.getElementById('sk-arg').textContent);this.textContent='Copié ✓'">Copier</button>
    </div>
    <div class="card">
      <h2>Changer de clé ou désactiver</h2>
      <p class="small">Le changement est lui-même signé avec la clé actuelle : les postes ne l'acceptent que s'il vient de vous.</p>
      <?php include __DIR__ . '/_keypanel.php'; ?>
      <div id="sk-actions" hidden>
        <div class="form-row" style="align-items:flex-end">
          <div><label>Nouvelle phrase de passe</label><input type="password" id="sk-np" class="w100" autocomplete="new-password"></div>
          <div style="flex:0 0 auto"><button type="button" id="sk-rotate">Créer une nouvelle clé</button></div>
        </div>
        <p><button type="button" class="danger sm" id="sk-disable">Désactiver la signature</button></p>
      </div>
      <form method="post" id="sk-change" hidden><?= csrf_field() ?><input type="hidden" name="act" value="signing_change"><input type="hidden" name="blob"><input type="hidden" name="sig"></form>
      <details class="small"><summary>Fichier de clé perdu ?</summary>
        <p>Sans la clé, les postes ne peuvent plus être déverrouillés à distance (c'est le but). Sur chaque poste, en administrateur :
          <span class="mono">vigie-agent signing-reset</span>, puis activez une nouvelle clé ici.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="signing_lost"><button class="sm danger" data-confirm="Oublier la clé sur le serveur ? Les postes continueront de l'exiger jusqu'à leur réinitialisation.">Oublier la clé sur le serveur</button></form>
      </details>
    </div>
  </div>
  <script>
  (function () {
    var S = window.ParcSign, CUR = <?= json_encode(signing_pub()) ?>;
    function $(i) { return document.getElementById(i); }
    document.addEventListener('parc-key', function () { $('sk-actions').hidden = false; });
    function change(newPub) {
      var blob = JSON.stringify({ v: 1, kind: 'key', data: { pub: newPub, prev: CUR }, iat: Math.floor(Date.now() / 1000) });
      return S.sign(window.PARC_KEY.key, blob).then(function (sig) {
        var f = $('sk-change'); f.blob.value = blob; f.sig.value = sig; f.submit();
      });
    }
    $('sk-disable').addEventListener('click', function () {
      if (confirm('Désactiver la signature ? Les postes accepteront de nouveau des commandes non signées.')) change('');
    });
    $('sk-rotate').addEventListener('click', function () {
      var p = $('sk-np').value;
      if (p.length < 12) { alert('La phrase de passe doit faire au moins 12 caractères.'); return; }
      S.generate(p).then(function (k) {
        S.download('openvigie-signature-' + k.fp.replace(/:/g, '').slice(0, 8).toLowerCase() + '.key', k.file);
        if (!confirm('Nouveau fichier de clé téléchargé (empreinte ' + k.fp + '). Rangez-le en lieu sûr, puis confirmez pour l\'activer.')) return;
        S.forget(); S.storeFile(k.file); change(k.pub);
      });
    });
  })();
  </script>
<?php endif; ?>
</div>

<div class="tab" id="tab-rustdesk"><div class="card">
<form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="rustdesk">
  <p class="small">Serveur RustDesk auto-hébergé (hbbs/hbbr). Les agents appliquent cette configuration dès que RustDesk est détecté sur le poste.</p>
  <div class="form-row">
    <div><label>Serveur ID (hbbs)</label><input name="rustdesk_host" class="w100" value="<?= $s('rustdesk_host') ?>" placeholder="rustdesk.mondomaine.fr"></div>
    <div><label>Serveur relais (hbbr)</label><input name="rustdesk_relay" class="w100" value="<?= $s('rustdesk_relay') ?>" placeholder="(vide = même que l'ID)"></div>
    <div><label>Serveur API (Pro, facultatif)</label><input name="rustdesk_api" class="w100" value="<?= $s('rustdesk_api') ?>"></div>
  </div>
  <label>Clé publique (contenu de id_ed25519.pub)</label><input name="rustdesk_key" class="w100 mono" value="<?= $s('rustdesk_key') ?>">
  <label class="inline"><input type="checkbox" name="rustdesk_manage_pw" value="1" <?= $chk('rustdesk_manage_pw', '1') ?>> Générer et appliquer un mot de passe permanent unique par poste</label>
  <p><button class="primary">Enregistrer</button></p>
</form>
<form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="rustdesk_reset_all"><button class="sm" data-confirm="Régénérer le mot de passe RustDesk de tous les postes ?">Renouveler tous les mots de passe</button></form>
</div></div>

<?php layout_footer();
