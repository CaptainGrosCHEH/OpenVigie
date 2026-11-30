# Contribuer à OpenVigie

Merci de votre intérêt ! Les contributions (corrections, traductions, documentation, nouvelles fonctions) sont les bienvenues.

## Avant de commencer

- Pour une évolution importante, ouvrez d'abord une **issue** pour en discuter.
- Les failles de sécurité se signalent en privé : voir [SECURITY.md](SECURITY.md).

## Environnement de développement

- **Serveur** : PHP 8.1+ (extensions `pdo_sqlite`, `openssl`, `mbstring`, `zip`, `ldap` en option).
  ```bash
  cd server && php -S 127.0.0.1:8080 -t public     # utilise config.sample.php et data/openvigie.sqlite
  ```
  La première visite crée le compte administrateur.
- **Agent** : Go 1.22+, bibliothèque standard uniquement (aucune dépendance externe).
  ```bash
  cd agent && go vet ./... && go test ./...
  ./build.sh 0.7.0-dev        # compile les 6 binaires dans server/data/agent
  ```

## Règles

- Code, commentaires, messages et interface **en français**.
- Le serveur doit fonctionner **sur SQLite et MariaDB/MySQL** : SQL portable, horodatages en entier.
  Toute évolution du schéma passe par une **migration** numérotée (`server/app/db.php`, `migrations()`).
- L'agent reste **sans dépendance** et compile pour Windows, Linux et macOS (`GOOS=windows go vet ./...`, etc.).
- Toute donnée venant d'un poste est considérée comme non fiable : échappement (`h()`), requêtes préparées.
- Chaque fichier source porte l'en-tête `SPDX-License-Identifier: AGPL-3.0-or-later`.
- `gofmt` pour le Go ; `php -l` doit passer sur tous les fichiers PHP (vérifié par l'intégration continue).

## Licence des contributions

En proposant une contribution, vous acceptez qu'elle soit publiée sous la licence du projet,
**GNU AGPL v3.0 ou ultérieure**.
