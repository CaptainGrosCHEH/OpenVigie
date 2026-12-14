# OpenVigie — gestion de parc, déploiement et supervision

[![Vérifications](https://github.com/CaptainGrosCHEH/openvigie/actions/workflows/ci.yml/badge.svg)](https://github.com/CaptainGrosCHEH/openvigie/actions/workflows/ci.yml)
[![Licence : AGPL v3](https://img.shields.io/badge/licence-AGPL--3.0-blue.svg)](LICENSE)
[![Dernière version](https://img.shields.io/github/v/release/CaptainGrosCHEH/openvigie?label=version)](https://github.com/CaptainGrosCHEH/openvigie/releases/latest)

**OpenVigie** est un logiciel libre de gestion de parc informatique pour les PME, collectivités et établissements :
inventaire, supervision, déploiement et mises à jour des logiciels, scripts, groupes et Active Directory, prise en
main à distance — avec une console web en français et un agent unique pour **Windows, Linux et macOS**.

> Anciennement **ParcAdmin** : voir « Passer de ParcAdmin à OpenVigie » plus bas (reprise automatique, sans réenrôlement).

Il se compose d'un **serveur PHP** (SQLite par défaut, MySQL/MariaDB possible) et d'un **agent** compilé en un seul binaire
(Go, aucune dépendance). La prise en main à distance passe par **RustDesk** auto-hébergé.

```
server/   Serveur PHP 8.1+ (console web + API des agents)
agent/    Code source de l'agent (Go 1.22+, bibliothèque standard uniquement)
deploy/   Installation du serveur, exemples nginx, Apache, RustDesk (docker-compose), GPO, script Linux/Mac
```

## Fonctionnalités

| Domaine | Ce qui est fait |
|---|---|
| **Inventaire** | Fabricant, modèle, n° de série, BIOS, CPU, barrettes RAM, disques physiques (SSD/HDD, santé), volumes, réseau, GPU, écrans (Windows), imprimantes, OS et build, correctifs KB, domaine. Sécurité : antivirus, Defender, pare-feu, BitLocker/FileVault/LUKS, TPM, Secure Boot, activation Windows. Logiciels installés (registre Windows, dpkg/rpm/pacman/flatpak/snap, applications macOS + Homebrew). Export CSV. Page **Inventaire matériel** : répartitions cliquables (fabricant, modèle, type, RAM, système), filtres, colonnes au choix, export CSV. |
| **Supervision** | Mesures à chaque contact (60 s par défaut) : CPU, RAM (en % et en octets), débit réseau reçu/émis, occupation de chaque volume, uptime, utilisateur connecté. **Historique d'un an** : mesures détaillées conservées 8 jours, puis moyennes et pics horaires conservés 13 mois. Périodes de 1 h à 1 an ou dates libres, zoom à la souris, disponibilité du poste, moyennes et pics, périodes d'alerte sur les graphiques, export CSV, et **mode temps réel** (une mesure toutes les 5 s pendant 5 min). Services surveillés par OS. Alertes : hors ligne, disque plein, service arrêté, échec de déploiement, échec de synchro AD, sauvegarde du serveur en échec. **Postes critiques** (★) : leur passage hors ligne est une alerte critique. **Notifications par e-mail (SMTP), Microsoft Teams (Workflows, cartes avec lien vers le poste) et webhook** (Slack, Mattermost, Discord…), au choix par type d'alerte, avec récapitulatif unique en cas d'avalanche et message de fin d'alerte. **Liste des processus en direct** (mémoire, %CPU, utilisateur), relevée seulement pendant la consultation. |
| **Déploiement** | Catalogue en cartes, classé par catégorie, avec le nombre de postes où chaque logiciel est réellement installé, la conformité et un bouton « Déployer… » vers un groupe. Ajout en 4 modes : **catalogue rapide** (plus de 70 logiciels courants classés par catégorie via winget/apt/Homebrew, en un clic), **envoi d'un installeur** (MSI, EXE, MSIX, DEB, RPM, PKG, DMG… : technologie reconnue et commandes silencieuses proposées automatiquement, envoi par morceaux sans limite de taille PHP), **identifiant winget/apt/Homebrew**, ou **script**. **Application portable** (ZIP d'un .exe et de ses fichiers, sans installeur) : copiée dans `Program Files`, raccourcis menu Démarrer / bureau, inscrite dans « Programmes et fonctionnalités » avec sa version, mise à jour en envoyant une nouvelle archive. Désinstallation automatique `{auto}` : l'agent retrouve lui-même le désinstalleur. Catalogue de logiciels par plateforme (fichier MSI/EXE/DEB/PKG/DMG envoyé au serveur, ou simple commande : winget, apt, dnf, brew…). **État souhaité par groupe** (installé / désinstallé) avec détection (fichier, clé de registre, nom de logiciel, commande). L'agent converge seul et réinstalle un logiciel supprimé. 3 tentatives puis blocage et alerte. Actions ponctuelles par poste ou en masse. **Moment de l'installation** au choix, par défaut et affectation par affectation : **immédiatement** ou **à l'arrêt / au redémarrage du poste** (sans gêner l'utilisateur). **Installations protégées contre l'extinction** : l'arrêt du poste attend la fin d'une installation en cours (script d'arrêt Windows, unité systemd + verrou `systemd-inhibit` affiché par le bureau sous Linux) ; une installation coupée net (coupure de courant) est signalée puis relancée automatiquement. |
| **Mises à jour des logiciels** | Option **« Maintenir à jour »** par logiciel du catalogue : l'agent détecte les nouvelles versions (winget, apt/dnf, Homebrew, ou numéro de version d'un installeur envoyé) et les installe **pendant une plage horaire** (heures et jours au choix), **à l'arrêt ou au redémarrage du poste** (script d'arrêt de la stratégie locale sous Windows, unité systemd sous Linux, rattrapage au démarrage suivant), ou dès qu'elles sont disponibles — réglage dans **Réglages › Installations & mises à jour**. Page **Mises à jour** : logiciels en retard, toutes les mises à jour disponibles sur le parc (y compris hors catalogue), postes les plus en retard, historique, bouton « Mettre à jour maintenant » par logiciel, par poste ou pour tout un poste. |
| **Groupes** | Groupe automatique « Tous les postes », groupes **manuels**, groupes **dynamiques** à règles (système, nom avec jokers, sous-réseau IP, OU, version d'OS, fabricant/modèle, logiciel installé, utilisateur — avec « sauf »), **OU Active Directory** remontées par l'agent Windows sans connexion AD (arborescence, héritage des OU parentes) bouton **« Actualiser l'OU »** sur la fiche du poste (gpupdate + remontée immédiate) et, en option, synchronisation LDAP (Windows AD / Samba AD) avec les groupes de sécurité. Conformité des déploiements par groupe et actions groupées. **Explorateur de groupes** : arborescence, sous-groupes avec héritage des logiciels, glisser-déposer des postes (Ctrl pour copier) et des groupes, menu contextuel (clic droit), raccourcis Suppr / F2 / Ctrl+A. |
| **Administration** | Scripts PowerShell / cmd / sh / bash exécutés en SYSTEM/root avec retour de sortie. **Bibliothèque de 44 scripts prêts à l'emploi** (nettoyage, GPO, DNS, Windows Update, DISM/SFC, spouleur, BitLocker, Defender, apt/dnf, macOS…) et vos propres scripts, utilisables sur un poste, un groupe ou une sélection. Redémarrage, arrêt, inventaire à la demande, actions en masse. Tableau de bord avec points d'attention et tendances, **recherche globale Ctrl+K** (postes, IP, utilisateurs, n° de série, logiciels, scripts). |
| **RustDesk** | L'agent détecte RustDesk, remonte son ID, applique la configuration de votre serveur (ID, relais, clé) et un **mot de passe permanent unique par poste**. Bouton « Prendre la main » (lien `rustdesk://`) journalisé. |
| **Sécurité** | **Signature par l'administrateur** (ECDSA P-256, clé créée dans le navigateur, conservée chiffrée hors du serveur) : une fois activée, les agents retiennent la clé et refusent tout script, redémarrage, désinstallation, logiciel, nouvelle version de l'agent ou configuration RustDesk non signés — même un serveur piraté ne peut rien faire exécuter. Commandes signées pour des postes précis, valables 7 jours, non rejouables ; changement de clé signé par l'ancienne. Requêtes agent signées HMAC-SHA256 + horodatage, secret par poste, jeton d'enrôlement révocable, fichiers vérifiés par SHA-256, secrets chiffrés en base (AES-256-GCM), CSRF, rôles (lecture seule / technicien / admin), journal d'audit. |
| **Mise à jour** | Les agents se mettent à jour seuls quand une nouvelle version est déposée sur le serveur. |

## 1. Installer le serveur

### Installation automatique (recommandée)

Téléchargez l'archive `openvigie-X.Y.Z.zip` de la [dernière version](https://github.com/CaptainGrosCHEH/openvigie/releases/latest)
(elle contient les binaires de l'agent), puis :

```bash
unzip openvigie-*.zip && cd openvigie
sudo bash deploy/install-server.sh                       # questions interactives
# ou sans question :
sudo bash deploy/install-server.sh --domain vigie.exemple.fr --ssl letsencrypt --email admin@exemple.fr \
     --db mysql --rustdesk --yes
```

Le script installe PHP, nginx (ou Apache) et éventuellement MariaDB, ainsi que le serveur RustDesk (sous Docker).
Il configure aussi le certificat (Let's Encrypt ou auto-signé), le pare-feu et la tâche cron, puis crée le compte
administrateur. À la fin, il affiche l'URL, le mot de passe, le jeton d'enrôlement et les commandes d'installation
des agents. **Le relancer met le serveur à jour** : `config.php`, la base et `data/` sont conservés.
Options : `sudo bash deploy/install-server.sh --help`.
Depuis un clone Git (sans binaires), le script compile l'agent si Go 1.22+ est installé.

### Installation manuelle

Prérequis : PHP 8.1+ avec `pdo_sqlite` (ou `pdo_mysql`), `openssl`, `mbstring`, et `ldap` pour la synchro AD.

```bash
apt install nginx php-fpm php-sqlite3 php-ldap php-mbstring   # Debian / Ubuntu
cp -r server /var/www/openvigie
cp /var/www/openvigie/config.sample.php /var/www/openvigie/config.php   # à adapter
chown -R www-data:www-data /var/www/openvigie/data
cp deploy/nginx-openvigie.conf /etc/nginx/sites-available/openvigie   # adapter le nom et les certificats
ln -s ../sites-available/openvigie /etc/nginx/sites-enabled/ && systemctl reload nginx
```

- **Seul `server/public/` doit être exposé** par le serveur web. `data/` contient la base, la clé de chiffrement (`secret.key`, à sauvegarder !) et les paquets.
- Ouvrez `https://vigie.exemple.fr/` : la première visite propose de créer le compte administrateur.
- Pour envoyer de gros installeurs, augmentez `upload_max_filesize` et `post_max_size` dans `php.ini`.
- Tâche planifiée (alertes hors ligne, purge, synchro AD) :
  ```
  * * * * * www-data php /var/www/openvigie/bin/cron.php >/dev/null 2>&1
  ```
- Mot de passe oublié : `php bin/reset_password.php admin NouveauMotDePasse`

### Sauvegardes
`bin/backup.php` tourne chaque nuit à 2 h 17 (installé par `install-server.sh`) : base (copie cohérente), `config.php`,
`data/secret.key`, `data/database.php` et installeurs, dans `/var/backups/openvigie`, 14 jours conservés. Copiez ce dossier
hors du serveur. Sauvegarde immédiate : `sudo -u www-data php /var/www/openvigie/bin/backup.php`.
Une sauvegarde en échec, ou absente depuis plus de 36 h, déclenche une alerte critique (notifiable par e-mail / Teams).

### Passer à MySQL / MariaDB
Menu **Administration › Base de données** : l'assistant donne les commandes d'installation de MariaDB (avec un mot de passe généré),
teste la connexion, copie les données avec une barre de progression (OpenVigie passe quelques minutes en maintenance : les agents
patientent), vérifie le nombre de lignes de chaque table puis bascule. La connexion est enregistrée dans `data/database.php`, prioritaire
sur `config.php`. La base SQLite n'est pas modifiée : le bouton « Revenir à SQLite » permet un retour arrière.

En ligne de commande : `sudo -u www-data php bin/migrate_to_mysql.php 127.0.0.1 openvigie openvigie MOTDEPASSE`.

Toutes les requêtes sont écrites pour fonctionner sur les deux moteurs (horodatages en entier, pas de syntaxe spécifique).

### Grands parcs (300 à plus de 1000 postes)
- **MariaDB est recommandé au-delà d'environ 300 postes** : SQLite n'accepte qu'une écriture à la fois.
- **nginx** est préférable à Apache : le script d'installation dimensionne PHP-FPM selon la mémoire et fait servir
  les installeurs directement par nginx (`X-Accel-Redirect`) au lieu de PHP.
- Les déploiements sont automatiquement étalés (jusqu'à 15 min) pour ne pas saturer le réseau ni le serveur ;
  les contacts des agents sont décalés aléatoirement de ±10 %.
- Mesuré sur un parc simulé de 1000 postes : un contact d'agent prend environ 3 ms côté serveur (soit environ 17 contacts par seconde
  à absorber pour 1000 postes), et toutes les pages de la console répondent en moins de 100 ms, même avec 1,1 million de mesures.

### Notifications (e-mail, Teams)
**Réglages › Notifications** : serveur SMTP (STARTTLS, SSL/TLS ou relais interne ; Microsoft 365 : `smtp.office365.com`, port 587),
destinataires, adresse d'un **workflow Teams** (dans le canal : « … » › Workflows › modèle « Publier dans un canal lorsqu'une requête
webhook est reçue ») et/ou webhook générique. Choix des alertes : disque plein, poste hors ligne (tous, ou seulement les postes
marqués **critiques** ★), sauvegarde en échec, échec répété de déploiement, toute alerte critique. Bouton « envoyer un test » et
historique des derniers envois. L'envoi est fait par la tâche cron (chaque minute) : renseignez **l'adresse publique du serveur**
(Réglages › Général) pour que les messages contiennent un lien vers le poste.

### Passer de ParcAdmin à OpenVigie
Décompressez la nouvelle archive et relancez `sudo bash deploy/install-server.sh` : une installation trouvée dans `/var/www/parcadmin`
est **déplacée dans `/var/www/openvigie`** avec sa base, ses réglages, son certificat (les agents en connaissent l'empreinte),
ses sauvegardes et ses clés ; la configuration nginx/Apache, PHP-FPM et cron est réécrite sous le nouveau nom.
Les agents se mettent à jour d'eux-mêmes puis **se renomment seuls** au premier démarrage de la nouvelle version
(dossier de configuration, binaire `vigie-agent`, service, script d'arrêt) en gardant leur identité : aucun réenrôlement.
Les fichiers de clé de signature `parcadmin-signature-….key` restent utilisables, ainsi que les fichiers `parcagent.ini`.

## 2. Serveur RustDesk

```bash
mkdir /opt/rustdesk && cp deploy/rustdesk-docker-compose.yml /opt/rustdesk/docker-compose.yml
cd /opt/rustdesk && docker compose up -d && cat data/id_ed25519.pub
```
Dans **Réglages › RustDesk**, indiquez le serveur et collez la clé. Déployez ensuite RustDesk lui-même via un logiciel du catalogue
affecté au groupe « Tous les postes » (Windows : `"{file}" --silent-install` ; Linux : `apt-get install -y "{file}"`).
Configurez aussi le client RustDesk des techniciens sur ce serveur.

## 3. Installer l'agent

Les binaires prêts à l'emploi sont dans `server/data/agent/` (et téléchargeables depuis **Réglages › Enrôlement**).
Les commandes avec votre jeton sont affichées dans la console.

**Le plus simple : double-clic.** Lancé sans paramètre, l'agent demande les droits administrateur (UAC), puis l'adresse
du serveur et le jeton. Pour une installation sans question, placez à côté de l'exécutable un fichier `vigie-agent.ini`
(modèle dans `deploy/`). Avec un certificat auto-signé, ajoutez la ligne `fingerprint=…` : l'empreinte est affichée par le script d'installation et dans la console. Sans elle, l'agent montre l'empreinte du serveur et demande s'il doit lui faire confiance.

**Windows** en ligne de commande (PowerShell administrateur) :
```powershell
.\vigie-agent-windows-amd64.exe install --server https://vigie.exemple.fr/ --token JETON
```
Installe `C:\Program Files\OpenVigie\vigie-agent.exe` et une tâche planifiée « OpenVigie Agent » exécutée en SYSTEM
(au démarrage et toutes les 5 min si arrêtée, avec superviseur interne). Configuration et journal : `C:\ProgramData\OpenVigie\` (ACL SYSTEM + Administrateurs).
Déploiement à grande échelle : script de démarrage GPO `deploy/gpo-install.cmd`.

**Linux** (systemd) / **macOS** (launchd) :
```bash
sudo ./vigie-agent-linux-amd64 install --server https://vigie.exemple.fr/ --token JETON
sudo ./vigie-agent-darwin-arm64 install --server https://vigie.exemple.fr/ --token JETON
```
Linux : `/usr/local/bin/vigie-agent`, `/etc/openvigie/`, services `openvigie-agent` et `openvigie-shutdown` (installations et mises à jour à l'arrêt).
macOS : `/usr/local/bin/vigie-agent`, `/Library/Application Support/OpenVigie/`, LaunchDaemon `fr.openvigie.agent`.

Le bouton **Journal** de la fiche d'un poste rapatrie les dernières lignes du journal de l'agent (onglet Tâches), et les éventuelles erreurs d'inventaire sont affichées dans l'onglet Matériel.

**Désinstaller l'agent à distance** : fiche du poste › ⋯ › « Désinstaller l'agent… » (ou en masse depuis la liste des postes, réservé aux administrateurs, à signer si la signature est activée). Au prochain contact, le poste retire le service, le script d'arrêt, le programme et sa configuration ; la fiche peut être retirée de la console dans la foulée. Les logiciels déployés restent installés.
Sous Windows, l'agent figure aussi dans **Paramètres › Applications installées** (« OpenVigie Agent », avec sa version) : un administrateur du poste peut l'y désinstaller (élévation UAC demandée) ; la console en est prévenue (alerte « agent désinstallé », plus d'alerte hors ligne pour ce poste).

Autres commandes : `vigie-agent status` (teste la connexion), `vigie-agent inventory` (affiche l'inventaire), `vigie-agent uninstall`.
Option `--fingerprint AB:CD:…` si le certificat du serveur est auto-signé (épinglage), `--ca ac.pem` s'il est émis par une AC interne.
Une réinstallation sur la même machine réutilise sa fiche (identifiant machine), avec son historique et ses groupes.

### Compiler / publier une nouvelle version
```bash
cd agent && ./build.sh 0.7.0     # compile les 6 binaires dans server/data/agent et écrit VERSION
```
Les agents plus anciens se mettent à jour automatiquement (désactivable dans les réglages). Si la signature est activée,
la nouvelle version doit d'abord être approuvée (signée) dans la console : comparez les empreintes affichées par `build.sh`.
Pensez à **signer l'exécutable Windows** (signtool + certificat de signature de code) pour éviter SmartScreen et les faux positifs antivirus.

## 4. Groupes et Active Directory

- **Aucune connexion AD n'est nécessaire.** Les **agents Windows membres du domaine** remontent leur emplacement AD à chaque contact, et le poste rejoint automatiquement le groupe de son OU
  (`corp.local/Paris/Compta`) ainsi que celui des OU parentes si l'héritage est activé. Aucun réglage n'est nécessaire.
- **Synchronisation LDAP** (menu **Active Directory**) : il suffit de l'adresse du contrôleur, du nom de domaine et d'un compte utilisateur ;
  la base de recherche et le format du compte sont déduits. Le bouton « Enregistrer et tester » vérifie chaque étape (DNS, port,
  TLS, authentification avec explication des codes d'erreur AD, base, ordinateurs) et affiche un aperçu des OU qui seront créées.
  Elle importe toutes les OU contenant des ordinateurs (les groupes existent avant même l'installation des agents) et, en option,
  les groupes de sécurité (filtrables par préfixe, ex. `GRP-PC-`). Elle couvre aussi les postes Linux et Mac joints au domaine.
  Recherche paginée, sans limite de 1000 objets.
- **Samba AD** : utilisez `ldaps://` ou StartTLS (Samba refuse par défaut les liaisons simples en clair).
- Les postes sont reliés aux objets AD par leur nom d'hôte.

- **Groupes dynamiques** : pour Linux/macOS ou des critères transverses (ex. « tous les portables Dell du sous-réseau 192.168.20.0/24 »),
  créez un groupe dynamique et ses règles ; l'appartenance est recalculée chaque minute (tâche cron).

Les logiciels s'affectent ensuite au groupe (page du groupe › « Logiciels affectés »). En cas de conflit entre deux groupes, « installé » l'emporte.

## Fonctionnement de l'API agent

`POST api.php?a=<action>` en JSON. En-têtes `X-Agent-Id`, `X-Timestamp`, `X-Signature = hex(HMAC-SHA256(secret, timestamp + "." + corps))`.

| Action | Rôle |
|---|---|
| `enroll` | Jeton → identifiant + secret de l'agent |
| `heartbeat` | Métriques. En retour : tâches en attente, empreinte de la politique, config RustDesk, mise à jour éventuelle |
| `inventory` | Inventaire complet (toutes les 24 h par défaut, ou à la demande) |
| `policy` / `report` | Logiciels attendus pour le poste / compte rendu de conformité |
| `task_result` | Résultat d'une tâche ponctuelle |
| `download` / `agent_download` | Fichier d'un paquet / binaire de mise à jour |

## Pistes d'évolution

- Authentification de la console via l'AD (LDAP bind) et double authentification
- Gestion des mises à jour Windows (WUA) et rapports de conformité
- Libre-service utilisateur (logiciels proposés) et messages affichés sur les postes

## Contribuer, sécurité

- Contributions bienvenues : voir [CONTRIBUTING.md](CONTRIBUTING.md) et l'[historique des versions](CHANGELOG.md).
- Faille de sécurité : **signalement privé** uniquement, voir [SECURITY.md](SECURITY.md).

## Licence

Copyright © 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie.

OpenVigie est un logiciel libre : vous pouvez le redistribuer et le modifier selon les termes de la
**GNU Affero General Public License** version 3 ou ultérieure ([LICENSE](LICENSE)), publiée par la Free Software Foundation.
Il est distribué sans aucune garantie.

L'AGPL s'applique aussi à l'usage en réseau : si vous proposez à d'autres personnes une console OpenVigie **modifiée**,
vous devez leur donner accès au code source de vos modifications. La console affiche un lien « code source » ;
indiquez l'adresse de votre version dans `config.php` (`source_url`).

