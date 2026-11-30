<?php /* SPDX-License-Identifier: AGPL-3.0-or-later — Panneau « clé de signature » : déverrouillage de la clé dans le navigateur (window.PARC_KEY) */ ?>
<div class="card keypanel" id="keypanel">
  <div class="kp-off">
    <h2>🔑 Votre clé de signature</h2>
    <div id="kp-stored" hidden>
      <p class="small muted" style="margin-top:0">Clé mémorisée sur ce navigateur — empreinte <b class="mono" id="kp-sfp"></b>. Saisissez sa phrase de passe.</p>
    </div>
    <div id="kp-pick">
      <p class="small muted" style="margin-top:0">Ouvrez votre fichier de clé (<span class="mono">openvigie-signature-….key</span>) et saisissez sa phrase de passe.
        La clé reste dans ce navigateur : elle n'est jamais envoyée au serveur.</p>
    </div>
    <div class="form-row" style="align-items:flex-end">
      <div id="kp-filebox"><label>Fichier de clé</label><input type="file" id="kp-file" accept=".key,.json"></div>
      <div><label>Phrase de passe</label><input type="password" id="kp-pass" class="w100" autocomplete="off"></div>
      <div style="flex:0 0 170px"><label>Rester déverrouillée</label><select id="kp-ttl" class="w100">
        <option value="0">jusqu'à la fermeture de la page</option><option value="1800000" selected>30 minutes</option>
        <option value="7200000">2 heures</option><option value="28800000">la journée (8 h)</option></select></div>
      <div style="flex:0 0 auto"><button type="button" class="primary" id="kp-load">Déverrouiller</button></div>
    </div>
    <label class="inline" id="kp-keeprow"><input type="checkbox" id="kp-keep" checked> Mémoriser le fichier de clé sur ce navigateur
      <span class="small muted">(chiffré : la phrase de passe reste nécessaire)</span></label>
    <p class="small" id="kp-other" hidden><a href="#" id="kp-otherlink">Utiliser un autre fichier de clé</a> · <a href="#" id="kp-forgetfile">Oublier la clé mémorisée sur ce navigateur</a></p>
    <p id="kp-msg" class="small"></p>
  </div>
  <div class="kp-on" hidden>
    <p style="margin:0">🔓 Clé déverrouillée — empreinte <b class="mono" id="kp-fp"></b>
      <button type="button" class="sm" id="kp-forget" style="margin-left:8px">Verrouiller</button></p>
  </div>
</div>
<script src="assets/signing.js?v=<?= APP_VERSION ?>"></script>
<script>
(function () {
  var S = window.ParcSign, panel = document.getElementById('keypanel'), expected = <?= json_encode(signing_fingerprint()) ?>, stored = null;
  function $(i) { return document.getElementById(i); }
  function ready(k) {
    window.PARC_KEY = k;
    panel.querySelector('.kp-off').hidden = true; panel.querySelector('.kp-on').hidden = false; $('kp-fp').textContent = k.fp;
    document.dispatchEvent(new CustomEvent('parc-key', { detail: k }));
  }
  function showStored(s) {
    stored = s;
    $('kp-stored').hidden = !s; $('kp-pick').hidden = !!s; $('kp-filebox').hidden = !!s; $('kp-keeprow').hidden = !!s; $('kp-other').hidden = !s;
    if (s) { $('kp-sfp').textContent = s.fp; setTimeout(function () { $('kp-pass').focus(); }, 50); }
  }
  if (!S.supported) { $('kp-msg').innerHTML = '<span style="color:var(--crit)">La signature nécessite une connexion HTTPS (fonctions cryptographiques du navigateur).</span>'; $('kp-load').disabled = true; return; }
  S.recall().then(function (k) {
    if (k && (!expected || k.fp === expected)) return ready(k);
    S.storedFile().then(function (s) { showStored(s && (!expected || s.fp === expected) ? s : null); });
  });
  function unlock() {
    var f = $('kp-file').files[0];
    if (!stored && !f) { $('kp-msg').textContent = 'Choisissez votre fichier de clé.'; return; }
    $('kp-msg').textContent = 'Déverrouillage…';
    var text;
    (stored ? Promise.resolve(stored.text) : f.text()).then(function (t) { text = t; return S.open(t, $('kp-pass').value); }).then(function (k) {
      if (expected && k.fp !== expected) throw new Error('Cette clé (' + k.fp + ') ne correspond pas à celle du serveur (' + expected + ').');
      $('kp-pass').value = '';
      if (!stored && $('kp-keep').checked) S.storeFile(text);
      var ttl = +$('kp-ttl').value;
      if (ttl) S.remember(k, ttl);
      ready(k);
    }).catch(function (e) { $('kp-msg').innerHTML = '<span style="color:var(--crit)">✗ ' + e.message + '</span>'; });
  }
  $('kp-load').addEventListener('click', unlock);
  $('kp-pass').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); unlock(); } });
  $('kp-otherlink').addEventListener('click', function (e) { e.preventDefault(); showStored(null); });
  $('kp-forgetfile').addEventListener('click', function (e) {
    e.preventDefault();
    if (confirm('Oublier la clé mémorisée sur ce navigateur ? Il faudra de nouveau ouvrir le fichier de clé.')) S.forgetFile().then(function () { showStored(null); });
  });
  $('kp-forget').addEventListener('click', function () { S.forget().then(function () { location.reload(); }); });
})();
</script>
