# Historique des versions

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
