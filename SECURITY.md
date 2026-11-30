# Politique de sécurité

OpenVigie exécute des commandes avec les droits **SYSTEM / root** sur les postes : une faille peut avoir des
conséquences graves. Merci de signaler toute vulnérabilité **de façon privée**.

## Signaler une vulnérabilité

- Utilisez le bouton **« Report a vulnerability »** de l'onglet *Security* du dépôt
  (signalement privé GitHub : <https://github.com/CaptainGrosCHEH/openvigie/security/advisories/new>).
- **N'ouvrez pas d'issue publique** pour une faille non corrigée.
- Indiquez la version (pied de page de la console, `vigie-agent version`), le scénario et, si possible, une preuve de concept.

Un accusé de réception est envoyé sous 7 jours. Le correctif est publié dans une nouvelle version, puis la faille
est rendue publique (avis de sécurité GitHub), en remerciant la personne qui l'a signalée si elle le souhaite.

## Versions suivies

Seule la dernière version publiée reçoit des correctifs de sécurité. Les agents se mettent à jour seuls
dès qu'une nouvelle version est déposée sur le serveur.

## Modèle de sécurité (résumé)

| Élément | Protection |
|---|---|
| Agent ↔ serveur | HTTPS (épinglage du certificat possible), requêtes signées HMAC-SHA256 + horodatage, secret propre à chaque poste |
| Enrôlement | Jeton révocable ; un réenrôlement déclenche une alerte |
| Commandes et logiciels | Option **signature par l'administrateur** (ECDSA P-256, clé conservée hors du serveur) : les agents refusent tout script, logiciel, désinstallation ou nouvelle version non signés, même venant d'un serveur compromis |
| Console | Rôles (lecture / technicien / administrateur), CSRF, limitation des essais de connexion, sessions limitées, en-têtes CSP, journal d'audit |
| Secrets en base | Chiffrés (AES-256-GCM, clé `data/secret.key`) |
| Fichiers | Vérifiés par SHA-256 avant exécution |

Recommandations d'exploitation : activer la signature, servir la console en HTTPS uniquement, ne pas l'exposer
sur Internet sans filtrage (VPN, liste d'adresses), sauvegarder `data/secret.key` hors du serveur.
