# Historique des versions

## 0.7.12
- **Mise à jour d'un logiciel en « Échec » alors qu'elle avait réussi** (ex. LibreOffice, « la mise à jour est
  toujours signalée comme disponible ») : quand plusieurs logiciels du poste correspondent au paquet (pack d'aide,
  ancienne version restée installée à côté…), l'agent retient désormais la version la plus récente au lieu de la
  première trouvée. Le message d'échec indique la version vue sur le poste.

## 0.7.11
- **Désinstallation de Copilot, Edge, Chrome affichée « Échec » (code 19)** alors qu'elle avait réussi : pour ces
  désinstalleurs, 19 signifie « désinstallation réussie ». Plus généralement, une désinstallation dont le code
  de retour est non nul est désormais comptée comme réussie si le logiciel a bien disparu du poste.

## 0.7.10
- **Installations interrompues « par un arrêt brutal de l'agent » (code -5)** : la mise à jour automatique de
  l'agent le redémarrait en pleine installation (RustDesk, LibreOffice…), typiquement au démarrage des postes.
  L'agent attend désormais la fin des installations en cours avant de se mettre à jour, et ne lance plus
  d'installation pendant sa propre mise à jour.
- **Heures décalées d'une heure dans la console** sur un serveur réglé en UTC : la console utilise
  Europe/Paris (corrigé automatiquement à la mise à jour du serveur).

## 0.7.9
- Désinstallation des logiciels à installeur **Chromium** (Microsoft Copilot, Edge, Chrome, WebView2…) :
  ajout de `--force-uninstall` (sans cette option, l'installeur attend une confirmation invisible et renvoie
  le code 20) ; l'option `/S`, inconnue de ces installeurs, n'est plus ajoutée.

## 0.7.8
- **Mises à jour de logiciels interrompues** (« le programme d'installation restait ouvert et a été fermé »,
  puis « la mise à jour est toujours signalée comme disponible ») : l'agent arrêtait l'installeur au bout de 30 s
  parce que le logiciel, déjà installé, était « détecté ». Une mise à jour va désormais jusqu'au bout.
- Installeurs Windows Installer (MSI) : jamais arrêtés avant la fin.
- Code **1618** (une autre installation en cours, souvent Windows Update) : l'agent patiente et réessaie
  (jusqu'à 6 fois, toutes les 2 min) au lieu d'échouer.
- Code **3010** (redémarrage nécessaire) : compté comme un succès même si le logiciel n'apparaît qu'après le
  redémarrage ; vérifié au passage suivant.

## 0.7.7
- **Téléchargement des paquets avec reprise** : une connexion coupée en cours de route (pare-feu, Wi-Fi, VPN,
  serveur chargé) ne fait plus échouer l'installation ; l'agent reprend le fichier là où il s'est arrêté
  (jusqu'à 6 essais espacés), puis vérifie l'empreinte du fichier complet.
- Serveur : reprise (Range) aussi sans nginx ; nginx n'interrompt plus un envoi vers un poste lent après 60 s.

## 0.7.6
- Tableau de bord : les « points d'attention » (agents pas à jour, postes sans inventaire, sans RustDesk)
  ouvrent la liste des postes **filtrée** sur les postes concernés. Ces filtres sont aussi proposés dans la liste.

## 0.7.5
- Processus : **regroupés par programme par défaut** (mémoire et CPU additionnés, nombre de processus) ;
  un clic sur un programme affiche ses processus. Le choix « regrouper » est mémorisé dans le navigateur.

## 0.7.4
- **Liste des processus** dans la Supervision d'un poste : programme, PID, utilisateur, mémoire vive (et part de
  la RAM), %CPU ; tri, filtre, regroupement par programme. Relevée **uniquement pendant la consultation**
  (toutes les 5 s, par l'API du système, sans PowerShell ni WMI), arrêtée automatiquement ensuite.

## 0.7.3
- **Postes issus d'une même image disque sans sysprep** : ils partageaient le même MachineGuid (Windows) ou
  /etc/machine-id (Linux), se disputaient une seule fiche et se réenrôlaient à tour de rôle (alertes
  « Poste réenrôlé »). L'agent s'identifie désormais par l'**UUID matériel de la carte mère** (SMBIOS) ;
  le serveur ne rattache plus un poste à une fiche existante sur l'ancien identifiant que si le nom correspond.
  Les fiches mélangées se séparent d'elles-mêmes dès la mise à jour du serveur.
- **Image disque contenant déjà l'agent** : un poste qui démarre avec la configuration d'une autre machine
  le détecte et s'enrôle sous sa propre identité.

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
