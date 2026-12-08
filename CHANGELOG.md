# Historique des versions

## 0.7.2
- Windows : désinstallation des logiciels installés **dans le profil d'un utilisateur** (OneDrive, Teams classique,
  Zoom, Spotify…) exécutée dans la session de cet utilisateur (tâche planifiée ponctuelle) au lieu du compte SYSTEM,
  où elle restait bloquée. Message clair si l'utilisateur n'a pas de session ouverte.
- OneDrive : commande `/uninstall` sans option inconnue ; Squirrel (`Update.exe --uninstall`) : option silencieuse `-s`.
- Une désinstallation qui attend une réponse invisible est abandonnée après 15 minutes (au lieu de 45).

## 0.7.1
- Correctif MariaDB/MySQL : la mise à jour de la base vers 0.7.0 échouait (« Cannot execute queries while
  other unbuffered queries are active », version 13, étape 3). Relancer `install-server.sh` termine la mise à jour.
- Installation avec MariaDB revue : client `mariadb` (Debian 13 / MariaDB 11 n'ont plus toujours les commandes `mysql*`),
  vérification de l'extension `pdo_mysql`, compte d'application valable en `localhost` et `127.0.0.1` et testé avant
  d'écrire la configuration, réglages MariaDB adaptés (cache InnoDB selon la mémoire, UTF-8, accès local),
  service vérifié lors des mises à jour.
- Sauvegarde MariaDB par `mariadb-dump` (ou `mysqldump`), identifiants passés par un fichier privé.
- Extension PHP `zip` installée (détection des .exe des applications portables).
- Installeur : la vérification « data/ accessible depuis le web » donnait une fausse alerte avec nginx
  (toute adresse inconnue renvoie la page de connexion) ; elle compare désormais le contenu de la clé secrète.
- nginx : une adresse inconnue renvoie désormais « 404 » au lieu de la console (sans mise en forme).

## 0.7.0 — OpenVigie
- **Nouveau nom : ParcAdmin devient OpenVigie.** Reprise automatique d'une installation ParcAdmin par
  `install-server.sh` ; les agents se renomment seuls, sans réenrôlement.
- Notifications par **e-mail (SMTP)**, **Microsoft Teams** (workflow) et webhook, au choix par type d'alerte ;
  récapitulatif en cas d'avalanche. **Postes critiques** (★).
- Surveillance de la **sauvegarde** nocturne (échec ou absence depuis 36 h).
- Bouton **« Actualiser l'OU »** (gpupdate et remontée immédiate de l'emplacement AD).
- Installation des logiciels **immédiate ou à l'arrêt du poste**, par défaut et par affectation.
- **Installations protégées contre l'extinction** ; installation interrompue signalée puis relancée.
- **Application portable (ZIP)** : copie dans Program Files, raccourcis, entrée « Programmes et fonctionnalités », mises à jour par version.
- **Désinstallation de l'agent** depuis la console (poste ou sélection) ; agent visible et désinstallable
  dans « Applications installées » de Windows, la console en étant prévenue.
- Sécurité : noms de poste filtrés, liens neutralisés dans Teams/webhooks, exports CSV sans formules,
  copie temporaire de désinstallation dans un dossier privé.
- Publication sous licence **AGPL-3.0-or-later**.

## 0.6.0
- Audit de sécurité et de fonctionnement : limitation des essais de connexion, expiration des sessions,
  en-têtes de sécurité, alerte de réenrôlement, purge du journal d'audit ; sauvegarde nocturne (`bin/backup.php`).

## 0.5.x
- **Signature des paquets et des commandes** par une clé de l'administrateur conservée hors du serveur,
  déverrouillée par phrase de passe dans le navigateur.
- Mises à jour limitées aux logiciels du catalogue, liste d'exclusions.
- Séparation des logiciels : installés par la console / applications / composants système ; bouton Désinstaller.

## 0.4.x
- Groupes (explorateur, sous-groupes, règles), historique de supervision d'un an, inventaire matériel,
  bibliothèque de scripts, catalogue en cartes, assistant MariaDB, optimisations pour plus de 1000 postes.
- **Mises à jour des logiciels** : plage horaire, à l'arrêt du poste ou dès que disponibles.
