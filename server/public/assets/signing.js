/* SPDX-License-Identifier: AGPL-3.0-or-later
   SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie */
// OpenVigie — clé de signature de l'administrateur (ECDSA P-256), utilisée uniquement dans le navigateur.
// Le fichier de clé est chiffré (AES-GCM, clé dérivée de la phrase de passe par PBKDF2-SHA256, 600 000 itérations).
// La clé privée n'est jamais envoyée au serveur.
(function () {
  'use strict';
  var subtle = window.crypto && window.crypto.subtle;
  var ITER = 600000, DBNAME = 'parcadmin-signing' /* nom interne conservé : clés déjà mémorisées */, TTL = 30 * 60 * 1000;
  var enc = new TextEncoder();

  function b64(buf) { var s = '', b = new Uint8Array(buf); for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]); return btoa(s); }
  function unb64(s) { var r = atob(s), b = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) b[i] = r.charCodeAt(i); return b; }
  function hex(buf) { return Array.from(new Uint8Array(buf)).map(function (x) { return ('0' + x.toString(16)).slice(-2); }).join(''); }

  function fingerprint(pubB64) {
    return subtle.digest('SHA-256', unb64(pubB64)).then(function (h) {
      return hex(h).slice(0, 32).toUpperCase().match(/.{4}/g).join(':');
    });
  }
  function wrapKey(pass, salt) {
    return subtle.importKey('raw', enc.encode(pass), 'PBKDF2', false, ['deriveKey']).then(function (k) {
      return subtle.deriveKey({ name: 'PBKDF2', hash: 'SHA-256', salt: salt, iterations: ITER }, k, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    });
  }

  // Nouvelle paire de clés → { file: contenu du fichier à conserver, pub: clé publique (SPKI base64), fp }
  function generate(pass) {
    var pair, pub;
    return subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, true, ['sign', 'verify']).then(function (p) {
      pair = p;
      return subtle.exportKey('spki', p.publicKey);
    }).then(function (spki) {
      pub = b64(spki);
      return subtle.exportKey('pkcs8', pair.privateKey);
    }).then(function (pkcs8) {
      var salt = crypto.getRandomValues(new Uint8Array(16)), iv = crypto.getRandomValues(new Uint8Array(12));
      return wrapKey(pass, salt).then(function (wk) { return subtle.encrypt({ name: 'AES-GCM', iv: iv }, wk, pkcs8); }).then(function (ct) {
        return fingerprint(pub).then(function (fp) {
          var file = { format: 'openvigie-signing-key', v: 1, created: new Date().toISOString(), fingerprint: fp, pub: pub,
            kdf: { name: 'PBKDF2', hash: 'SHA-256', iterations: ITER, salt: b64(salt) }, enc: { name: 'AES-GCM', iv: b64(iv) }, data: b64(ct) };
          return { file: JSON.stringify(file, null, 1), pub: pub, fp: fp };
        });
      });
    });
  }

  // Ouvre un fichier de clé → { key: CryptoKey non exportable, pub, fp }
  function open(text, pass) {
    var f;
    try { f = JSON.parse(text); } catch (e) { return Promise.reject(new Error('Ce fichier n\'est pas une clé OpenVigie.')); }
    if (f.format !== 'openvigie-signing-key' && f.format !== 'parcadmin-signing-key') return Promise.reject(new Error('Ce fichier n\'est pas une clé OpenVigie.'));
    return wrapKey(pass, unb64(f.kdf.salt)).then(function (wk) {
      return subtle.decrypt({ name: 'AES-GCM', iv: unb64(f.enc.iv) }, wk, unb64(f.data));
    }).catch(function () { throw new Error('Phrase de passe incorrecte.'); }).then(function (pkcs8) {
      return subtle.importKey('pkcs8', pkcs8, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign']);
    }).then(function (key) {
      return fingerprint(f.pub).then(function (fp) { return { key: key, pub: f.pub, fp: fp }; });
    });
  }

  function sign(key, text) {
    return subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, enc.encode(text)).then(b64);
  }

  // Mémorisation facultative (30 min) dans ce navigateur : la clé reste non exportable
  function db() {
    return new Promise(function (ok, ko) {
      var r = indexedDB.open(DBNAME, 1);
      r.onupgradeneeded = function () { r.result.createObjectStore('k'); };
      r.onsuccess = function () { ok(r.result); }; r.onerror = function () { ko(r.error); };
    });
  }
  function remember(k, ttl) {
    return db().then(function (d) { return new Promise(function (ok) {
      var t = d.transaction('k', 'readwrite'); t.objectStore('k').put({ key: k.key, pub: k.pub, fp: k.fp, until: Date.now() + (ttl || TTL) }, 'current'); t.oncomplete = ok;
    }); }).catch(function () {});
  }
  // Fichier de clé (chiffré) mémorisé sur ce navigateur : ensuite, la phrase de passe suffit
  function put(name, value) {
    return db().then(function (d) { return new Promise(function (ok) { var t = d.transaction('k', 'readwrite'); t.objectStore('k').put(value, name); t.oncomplete = ok; }); }).catch(function () {});
  }
  function get(name) {
    return db().then(function (d) { return new Promise(function (ok) {
      var r = d.transaction('k').objectStore('k').get(name); r.onsuccess = function () { ok(r.result || null); }; r.onerror = function () { ok(null); };
    }); }).catch(function () { return null; });
  }
  function storeFile(text) {
    var f = JSON.parse(text);
    return put('file', { text: text, fp: f.fingerprint || '' });
  }
  function storedFile() { return get('file'); }
  function forgetFile() { return put('file', null); }
  function recall() {
    return db().then(function (d) { return new Promise(function (ok) {
      var r = d.transaction('k').objectStore('k').get('current');
      r.onsuccess = function () { var v = r.result; ok(v && v.until > Date.now() ? v : null); }; r.onerror = function () { ok(null); };
    }); }).catch(function () { return null; });
  }
  function forget() {
    return db().then(function (d) { return new Promise(function (ok) { var t = d.transaction('k', 'readwrite'); t.objectStore('k').delete('current'); t.oncomplete = ok; }); }).catch(function () {});
  }
  function download(name, text) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
    a.download = name; document.body.appendChild(a); a.click(); a.remove();
  }

  window.ParcSign = { supported: !!(subtle && window.isSecureContext), generate: generate, open: open, sign: sign,
    remember: remember, recall: recall, forget: forget, download: download, fingerprint: fingerprint,
    storeFile: storeFile, storedFile: storedFile, forgetFile: forgetFile };
})();
