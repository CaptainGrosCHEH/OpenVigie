#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
# =============================================================================
#  OpenVigie — installation / mise à jour du serveur
#
#  À lancer depuis le dossier extrait de l'archive :
#     sudo bash deploy/install-server.sh                 (mode interactif)
#     sudo bash deploy/install-server.sh --domain vigie.exemple.fr --ssl letsencrypt \
#          --email admin@exemple.fr --db mysql --rustdesk --yes
#
#  Systèmes : Debian 12+, Ubuntu 22.04+ (complet) — Rocky/Alma/RHEL 9 (best effort)
#  Relancer le script sur un serveur existant = mise à jour (config et données conservées).
# =============================================================================
set -Eeuo pipefail

# ---------------------------------------------------------------- valeurs par défaut
DOMAIN=""
INSTALL_DIR="/var/www/openvigie"
WEB="nginx"              # nginx | apache
SSL="selfsigned"         # letsencrypt | selfsigned | none
EMAIL=""
DB="sqlite"              # sqlite | mysql
RUSTDESK="ask"           # yes | no | ask
ADMIN_USER="admin"
ADMIN_PASS=""
UPLOAD_MAX="2G"
ASSUME_YES=0
LOG=/var/log/openvigie-install.log

SRC_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_SERVER="$SRC_ROOT/server"

# ---------------------------------------------------------------- affichage
c_ok=$'\e[32m'; c_warn=$'\e[33m'; c_err=$'\e[31m'; c_b=$'\e[1m'; c_0=$'\e[0m'
step() { echo; echo "${c_b}==> $*${c_0}"; echo "==> $*" >>"$LOG"; }
info() { echo "    $*"; echo "    $*" >>"$LOG"; }
ok()   { echo "    ${c_ok}✔${c_0} $*"; echo "    OK $*" >>"$LOG"; }
warn() { echo "    ${c_warn}⚠ $*${c_0}"; echo "    WARN $*" >>"$LOG"; }
die()  { echo "${c_err}✘ $*${c_0}" >&2; echo "ERREUR $*" >>"$LOG"; exit 1; }
trap 'die "échec de « $BASH_COMMAND » (ligne $LINENO) — détails : $LOG"' ERR
run()  { "$@" >>"$LOG" 2>&1; }

usage() {
  cat <<EOF
Usage : sudo bash $0 [options]

  --domain NOM        nom DNS du serveur (ex. vigie.exemple.fr) — défaut : nom de la machine
  --dir CHEMIN        dossier d'installation (défaut : $INSTALL_DIR)
  --web nginx|apache  serveur web (défaut : $WEB)
  --ssl MODE          letsencrypt | selfsigned | none (défaut : $SSL)
  --email ADRESSE     e-mail Let's Encrypt
  --db sqlite|mysql   base de données (défaut : $DB ; mysql installe MariaDB en local)
  --rustdesk          installer aussi le serveur RustDesk (Docker)
  --no-rustdesk       ne pas installer RustDesk
  --admin-user NOM    compte administrateur de la console (défaut : $ADMIN_USER)
  --admin-pass MDP    son mot de passe (généré si absent)
  --upload-max TAILLE taille max. des paquets envoyés (défaut : $UPLOAD_MAX)
  -y, --yes           aucune question (valeurs par défaut)
  -h, --help          cette aide
EOF
  exit 0
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain) DOMAIN="$2"; shift 2 ;;
    --dir) INSTALL_DIR="${2%/}"; shift 2 ;;
    --web) WEB="$2"; shift 2 ;;
    --ssl) SSL="$2"; shift 2 ;;
    --email) EMAIL="$2"; shift 2 ;;
    --db) DB="$2"; shift 2 ;;
    --rustdesk) RUSTDESK="yes"; shift ;;
    --no-rustdesk) RUSTDESK="no"; shift ;;
    --admin-user) ADMIN_USER="$2"; shift 2 ;;
    --admin-pass) ADMIN_PASS="$2"; shift 2 ;;
    --upload-max) UPLOAD_MAX="$2"; shift 2 ;;
    -y|--yes) ASSUME_YES=1; shift ;;
    -h|--help) usage ;;
    *) die "option inconnue : $1 (voir --help)" ;;
  esac
done

ask() { # ask VAR "question" "défaut"
  local __var=$1 __q=$2 __def=$3 __ans
  if [[ $ASSUME_YES -eq 1 || ! -t 0 ]]; then printf -v "$__var" '%s' "$__def"; return; fi
  read -r -p "    $__q [${__def}] : " __ans || true
  printf -v "$__var" '%s' "${__ans:-$__def}"
}

randpw() { tr -dc 'A-Za-z0-9' </dev/urandom | head -c "${1:-20}" || true; }

# ---------------------------------------------------------------- vérifications
[[ $EUID -eq 0 ]] || die "à lancer en root (sudo bash $0)"
[[ -f "$SRC_SERVER/public/index.php" ]] || die "dossier server/ introuvable à côté de deploy/ ($SRC_SERVER)"
: >"$LOG"; chmod 600 "$LOG"

. /etc/os-release
case "${ID} ${ID_LIKE:-}" in
  *debian*|*ubuntu*) FAMILY=debian ;;
  *rhel*|*fedora*|*centos*|*rocky*|*almalinux*) FAMILY=rhel ;;
  *) die "distribution non prise en charge : $PRETTY_NAME" ;;
esac

UPGRADE=0
[[ -f "$INSTALL_DIR/config.php" ]] && UPGRADE=1

# ancienne installation ParcAdmin (avant le renommage en OpenVigie) : reprise automatique
LEGACY_DIR=/var/www/parcadmin
MIGRATE_LEGACY=0
if [[ $UPGRADE -eq 0 && -f "$LEGACY_DIR/config.php" && ! -e "$INSTALL_DIR" ]]; then MIGRATE_LEGACY=1; UPGRADE=1; fi

echo "${c_b}OpenVigie — installation du serveur${c_0}  ($PRETTY_NAME)"
if [[ $MIGRATE_LEGACY -eq 1 ]]; then
  echo "Installation ParcAdmin détectée dans $LEGACY_DIR : ${c_b}passage à OpenVigie${c_0} (données, agents et réglages conservés)."
  step "ParcAdmin → OpenVigie"
  rm -f /etc/cron.d/parcadmin
  mv "$LEGACY_DIR" "$INSTALL_DIR"
  ok "application déplacée : $LEGACY_DIR → $INSTALL_DIR"
fi
# restes de ParcAdmin : certificat (les agents en connaissent l'empreinte : on le garde), sauvegardes, journaux, configuration web
if [[ -d /etc/ssl/parcadmin && ! -e /etc/ssl/openvigie ]]; then mv /etc/ssl/parcadmin /etc/ssl/openvigie; ok "certificat conservé : /etc/ssl/openvigie"; fi
if [[ -d /var/backups/parcadmin && ! -e /var/backups/openvigie ]]; then mv /var/backups/parcadmin /var/backups/openvigie; ok "sauvegardes : /var/backups/openvigie"; fi
[[ -f /var/log/parcadmin-backup.log && ! -e /var/log/openvigie-backup.log ]] && mv /var/log/parcadmin-backup.log /var/log/openvigie-backup.log
if [[ -f "$INSTALL_DIR/config.php" ]] && grep -q "parcadmin\|ParcAdmin" "$INSTALL_DIR/config.php" "$INSTALL_DIR/data/database.php" 2>/dev/null; then
  cp -a "$INSTALL_DIR/config.php" "$INSTALL_DIR/config.php.bak.parcadmin"
  for f in "$INSTALL_DIR/config.php" "$INSTALL_DIR/data/database.php"; do
    [[ -f $f ]] && sed -i "s#$LEGACY_DIR/#$INSTALL_DIR/#g; s#'app_name'\( *\)=> 'ParcAdmin'#'app_name'\1=> 'OpenVigie'#; s#/var/backups/parcadmin#/var/backups/openvigie#g; s#/etc/ssl/parcadmin#/etc/ssl/openvigie#g" "$f"
  done
  ok "config.php adapté (copie : config.php.bak.parcadmin)"
fi
# fuseau UTC choisi automatiquement par une ancienne version (serveur réglé en UTC) : heures décalées dans la console
if [[ -f "$INSTALL_DIR/config.php" ]] && grep -qE "'timezone'[[:space:]]*=>[[:space:]]*'(Etc/)?UTC'" "$INSTALL_DIR/config.php"; then
  sed -i -E "s#('timezone'[[:space:]]*=>[[:space:]]*)'(Etc/)?UTC'#\\1'Europe/Paris'#" "$INSTALL_DIR/config.php"
  ok "fuseau horaire de la console : Europe/Paris (au lieu d'UTC)"
fi
rm -f /etc/cron.d/parcadmin /etc/nginx/sites-enabled/parcadmin /etc/nginx/sites-available/parcadmin /etc/nginx/conf.d/parcadmin.conf \
      /etc/httpd/conf.d/parcadmin.conf /etc/php/*/*/conf.d/99-parcadmin.ini /etc/php.d/99-parcadmin.ini \
      /etc/php/*/fpm/pool.d/zz-parcadmin.conf /etc/php-fpm.d/zz-parcadmin.conf
if [[ -e /etc/apache2/sites-available/parcadmin.conf ]]; then
  command -v a2dissite >/dev/null && a2dissite parcadmin >/dev/null 2>&1 || true
  rm -f /etc/apache2/sites-available/parcadmin.conf
fi
[[ $UPGRADE -eq 1 ]] && echo "Installation existante détectée dans $INSTALL_DIR : ${c_b}mise à jour${c_0} (config et données conservées)."

if [[ $UPGRADE -eq 0 ]]; then
  [[ -n "$DOMAIN" ]] || ask DOMAIN "Nom DNS du serveur" "$(hostname -f 2>/dev/null || hostname)"
  ask WEB "Serveur web (nginx/apache)" "$WEB"
  ask SSL "Certificat (letsencrypt/selfsigned/none)" "$SSL"
  if [[ $SSL == letsencrypt && -z $EMAIL ]]; then ask EMAIL "E-mail pour Let's Encrypt" "admin@${DOMAIN#*.}"; fi
  ask DB "Base de données (sqlite/mysql)" "$DB"
  if [[ $RUSTDESK == ask ]]; then ask RUSTDESK "Installer le serveur RustDesk (Docker) ? (yes/no)" "yes"; fi
else
  DOMAIN=${DOMAIN:-$(cat "$INSTALL_DIR/.domain" 2>/dev/null || hostname -f)}
  [[ -f "$INSTALL_DIR/.web" ]] && WEB=$(cat "$INSTALL_DIR/.web")
  [[ -f "$INSTALL_DIR/.ssl" ]] && SSL=$(cat "$INSTALL_DIR/.ssl")
  [[ $SSL == letsencrypt && -z $EMAIL ]] && EMAIL="admin@${DOMAIN#*.}"
  [[ $RUSTDESK == ask ]] && RUSTDESK=no
  # base utilisée par l'installation existante (config.php, ou data/database.php après l'assistant de la console)
  if grep -qs "mysql:" "$INSTALL_DIR/config.php" "$INSTALL_DIR/data/database.php"; then DB=mysql; else DB=sqlite; fi
  DB_LOCAL=0
  grep -qsE "mysql:[^']*host=(127\.0\.0\.1|localhost)" "$INSTALL_DIR/config.php" "$INSTALL_DIR/data/database.php" && DB_LOCAL=1
fi
[[ $WEB == nginx || $WEB == apache ]] || die "--web doit valoir nginx ou apache"
[[ $SSL == letsencrypt || $SSL == selfsigned || $SSL == none ]] || die "--ssl invalide"
[[ $DB == sqlite || $DB == mysql ]] || die "--db invalide"
[[ $RUSTDESK == y* ]] && RUSTDESK=yes || RUSTDESK=no
[[ $SSL == letsencrypt && -z $EMAIL ]] && die "--email est requis avec Let's Encrypt"
[[ -n $DOMAIN ]] || die "nom de domaine vide"

SCHEME=https; [[ $SSL == none ]] && SCHEME=http
SERVER_URL="$SCHEME://$DOMAIN/"

# ---------------------------------------------------------------- paquets
step "Installation des paquets système"
if [[ $FAMILY == debian ]]; then
  export DEBIAN_FRONTEND=noninteractive
  run apt-get update
  PKGS=(php-cli php-fpm php-sqlite3 php-mysql php-ldap php-mbstring php-curl php-xml php-zip rsync cron openssl ca-certificates curl)
  [[ $WEB == nginx ]] && PKGS+=(nginx) || PKGS+=(apache2)
  # MariaDB : serveur (nouvelle installation ou base locale) et toujours le client (mariadb-dump pour les sauvegardes)
  if [[ $DB == mysql ]]; then
    PKGS+=(mariadb-client)
    if [[ $UPGRADE -eq 0 || ${DB_LOCAL:-0} -eq 1 ]]; then PKGS+=(mariadb-server); fi
  fi
  if [[ $SSL == letsencrypt ]]; then
    PKGS+=(certbot); [[ $WEB == nginx ]] && PKGS+=(python3-certbot-nginx) || PKGS+=(python3-certbot-apache)
  fi
  run apt-get install -y "${PKGS[@]}"
  WEBUSER=www-data
else
  run dnf install -y epel-release || true
  run dnf module reset -y php || true
  run dnf module enable -y php:8.2 || true
  PKGS=(php-cli php-fpm php-pdo php-mysqlnd php-ldap php-mbstring php-xml php-process rsync cronie openssl curl policycoreutils-python-utils)
  [[ $WEB == nginx ]] && PKGS+=(nginx) || PKGS+=(httpd mod_ssl)
  if [[ $DB == mysql ]]; then
    PKGS+=(mariadb)
    if [[ $UPGRADE -eq 0 || ${DB_LOCAL:-0} -eq 1 ]]; then PKGS+=(mariadb-server); fi
  fi
  if [[ $SSL == letsencrypt ]]; then
    PKGS+=(certbot); [[ $WEB == nginx ]] && PKGS+=(python3-certbot-nginx) || PKGS+=(python3-certbot-apache)
  fi
  run dnf install -y "${PKGS[@]}"
  run dnf install -y php-pecl-zip || warn "php-pecl-zip indisponible : applications portables possibles, sans détection automatique des .exe"
  WEBUSER=apache
  run systemctl enable --now crond
fi
ok "paquets installés"

PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "PHP $PHPV détecté : PHP 8.1 minimum requis (Debian 11 : ajoutez le dépôt packages.sury.org/php)"
PHPMODS=$(php -m)
for ext in pdo_sqlite mbstring openssl ldap zip; do
  grep -qix "$ext" <<<"$PHPMODS" || warn "extension PHP $ext absente"
done
MYSQL_CLI=""
if [[ $DB == mysql ]]; then
  grep -qix pdo_mysql <<<"$PHPMODS" || die "extension PHP pdo_mysql absente : installez php$PHPV-mysql (Debian) ou php-mysqlnd (RHEL) puis relancez"
  MYSQL_CLI=$(command -v mariadb || command -v mysql || true)
  command -v mariadb-dump >/dev/null || command -v mysqldump >/dev/null || warn "mariadb-dump absent : la sauvegarde nocturne échouera"
fi
ok "PHP $PHPV"

if [[ $FAMILY == debian ]]; then
  FPM_SERVICE="php$PHPV-fpm"
  FPM_SOCK="/run/php/php$PHPV-fpm.sock"
  PHP_CONF_DIRS=("/etc/php/$PHPV/fpm/conf.d" "/etc/php/$PHPV/cli/conf.d")
else
  FPM_SERVICE="php-fpm"
  FPM_SOCK="/run/php-fpm/www.sock"
  PHP_CONF_DIRS=("/etc/php.d")
fi

# ---------------------------------------------------------------- réglages PHP
step "Réglages PHP (envoi de fichiers jusqu'à $UPLOAD_MAX)"
for d in "${PHP_CONF_DIRS[@]}"; do
  [[ -d $d ]] || continue
  cat >"$d/99-openvigie.ini" <<EOF
; OpenVigie
upload_max_filesize = $UPLOAD_MAX
post_max_size = $UPLOAD_MAX
memory_limit = 256M
max_execution_time = 600
max_input_time = 600
expose_php = Off
session.cookie_httponly = 1
EOF
done
# dimensionnement de PHP-FPM selon la mémoire (≈ 60 Mo par processus) : indispensable au-delà de quelques centaines de postes
MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
CHILDREN=$(( MEM_MB / 60 )); (( CHILDREN < 10 )) && CHILDREN=10; (( CHILDREN > 150 )) && CHILDREN=150
if [[ $FAMILY == debian ]]; then POOL_DIR="/etc/php/$PHPV/fpm/pool.d"; else POOL_DIR="/etc/php-fpm.d"; fi
if [[ -d $POOL_DIR ]]; then
  cat >"$POOL_DIR/zz-openvigie.conf" <<POOL
; OpenVigie — dimensionnement (RAM ${MEM_MB} Mo)
[www]
pm = dynamic
pm.max_children = $CHILDREN
pm.start_servers = $(( CHILDREN / 4 + 1 ))
pm.min_spare_servers = $(( CHILDREN / 8 + 1 ))
pm.max_spare_servers = $(( CHILDREN / 3 + 1 ))
pm.max_requests = 1000
POOL
fi
run systemctl enable "$FPM_SERVICE"
run systemctl restart "$FPM_SERVICE"
ok "php-fpm configuré ($FPM_SERVICE, $CHILDREN processus max.)"

# ---------------------------------------------------------------- fichiers
step "Copie de l'application dans $INSTALL_DIR"
mkdir -p "$INSTALL_DIR"
[[ $UPGRADE -eq 1 ]] && cp -a "$INSTALL_DIR/config.php" "$INSTALL_DIR/config.php.bak.$(date +%Y%m%d%H%M%S)"
if command -v rsync >/dev/null; then
  run rsync -a --delete \
    --exclude '/data/' --exclude '/config.php' --exclude '/config.php.bak.*' --exclude '/.domain' --exclude '/.web' --exclude '/.ssl' \
    "$SRC_SERVER/" "$INSTALL_DIR/"
else
  (cd "$SRC_SERVER" && tar --exclude=./data --exclude=./config.php -cf - .) | (cd "$INSTALL_DIR" && tar -xf -)
fi
mkdir -p "$INSTALL_DIR/data/packages" "$INSTALL_DIR/data/agent"
cp -f "$SRC_SERVER/data/.htaccess" "$INSTALL_DIR/data/.htaccess"
rm -f "$INSTALL_DIR"/data/agent/parcagent-* # anciens binaires (ParcAdmin)
# dépôt Git (sans binaires) : compilation de l'agent si Go est présent
if ! compgen -G "$SRC_SERVER/data/agent/vigie-agent-*" >/dev/null && command -v go >/dev/null && [[ -f "$SRC_ROOT/agent/build.sh" ]]; then
  APPVER=$(sed -n "s/^define('APP_VERSION', '\([^']*\)');/\1/p" "$SRC_SERVER/app/bootstrap.php")
  info "compilation de l'agent $APPVER (Go)…"
  run sh "$SRC_ROOT/agent/build.sh" "$APPVER" || warn "compilation de l'agent impossible"
fi
if compgen -G "$SRC_SERVER/data/agent/vigie-agent-*" >/dev/null; then
  cp -f "$SRC_SERVER"/data/agent/vigie-agent-* "$SRC_SERVER/data/agent/VERSION" "$INSTALL_DIR/data/agent/"
  ok "binaires de l'agent publiés (version $(cat "$INSTALL_DIR/data/agent/VERSION"))"
elif ! compgen -G "$INSTALL_DIR/data/agent/vigie-agent-*" >/dev/null; then
  warn "aucun binaire de l'agent : utilisez l'archive d'une release GitHub (binaires inclus), ou installez Go puis relancez"
fi
echo "$DOMAIN" >"$INSTALL_DIR/.domain"
echo "$WEB" >"$INSTALL_DIR/.web"
echo "$SSL" >"$INSTALL_DIR/.ssl"

# fuseau de la console : celui du serveur, sauf UTC (valeur par défaut des VM et conteneurs) → Europe/Paris
TZ_APP=$(timedatectl show -p Timezone --value 2>/dev/null || true)
case "$TZ_APP" in ""|UTC|Etc/UTC|Etc/Universal|GMT|Etc/GMT) TZ_APP=Europe/Paris ;; esac
# ---------------------------------------------------------------- base de données
if [[ $UPGRADE -eq 1 && $DB == mysql && ${DB_LOCAL:-0} -eq 1 ]]; then
  run systemctl enable --now mariadb || warn "service mariadb introuvable ou arrêté"
fi
if [[ $UPGRADE -eq 0 ]]; then
  step "Base de données : $DB"
  if [[ $DB == mysql ]]; then
    run systemctl enable --now mariadb || die "MariaDB ne démarre pas — détails : journalctl -u mariadb"
    [[ -n $MYSQL_CLI ]] || die "client MariaDB (commande mariadb) introuvable"
    # réglages adaptés à OpenVigie (mémoire selon le serveur, UTF-8 complet, accès local)
    MYCNF_DIR=/etc/mysql/mariadb.conf.d; [[ -d $MYCNF_DIR ]] || MYCNF_DIR=/etc/my.cnf.d
    if [[ -d $MYCNF_DIR && ! -f $MYCNF_DIR/90-openvigie.cnf ]]; then
      MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
      POOL_MB=$(( MEM_MB / 4 ))
      if (( POOL_MB < 128 )); then POOL_MB=128; fi
      if (( POOL_MB > 4096 )); then POOL_MB=4096; fi
      printf '%s\n' "# OpenVigie — généré par install-server.sh" "[mysqld]" \
        "bind-address            = 127.0.0.1" \
        "character-set-server    = utf8mb4" \
        "collation-server        = utf8mb4_unicode_ci" \
        "innodb_buffer_pool_size = ${POOL_MB}M" \
        "innodb_flush_log_at_trx_commit = 2" \
        "max_connections         = 200" >"$MYCNF_DIR/90-openvigie.cnf"
      run systemctl restart mariadb || die "MariaDB ne redémarre pas avec $MYCNF_DIR/90-openvigie.cnf — détails : journalctl -u mariadb"
      ok "MariaDB réglé : cache InnoDB ${POOL_MB} Mo, accès local uniquement"
    fi
    DB_PASS=$(randpw 24)
    # compte déclaré pour « localhost » et « 127.0.0.1 » : la connexion marche avec ou sans résolution des noms
    "$MYSQL_CLI" >>"$LOG" 2>&1 <<SQL || die "création de la base MariaDB impossible — détails : $LOG"
CREATE DATABASE IF NOT EXISTS openvigie CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'openvigie'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER 'openvigie'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS 'openvigie'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER 'openvigie'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON openvigie.* TO 'openvigie'@'localhost';
GRANT ALL PRIVILEGES ON openvigie.* TO 'openvigie'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    # vérification avec le compte de l'application, comme le fera PHP
    php -r 'new PDO("mysql:host=127.0.0.1;dbname=openvigie;charset=utf8mb4", "openvigie", $argv[1]);' -- "$DB_PASS" >>"$LOG" 2>&1 \
      || die "connexion à MariaDB avec le compte openvigie impossible — détails : $LOG"
    DB_BLOCK="    'db' => [
        'dsn'  => 'mysql:host=127.0.0.1;dbname=openvigie;charset=utf8mb4',
        'user' => 'openvigie',
        'pass' => '$DB_PASS',
    ],"
    ok "MariaDB : base « openvigie », utilisateur « openvigie »"
  else
    DB_BLOCK="    'db' => [
        'dsn'  => 'sqlite:' . __DIR__ . '/data/openvigie.sqlite',
        'user' => null,
        'pass' => null,
    ],"
    ok "SQLite : $INSTALL_DIR/data/openvigie.sqlite"
  fi
  cat >"$INSTALL_DIR/config.php" <<EOF
<?php
// Configuration OpenVigie — générée le $(date '+%d/%m/%Y %H:%M') par install-server.sh
return [
$DB_BLOCK
    'app_name'     => 'OpenVigie',
    'timezone'     => '$TZ_APP',
    'data_dir'     => __DIR__ . '/data',
    'packages_dir' => __DIR__ . '/data/packages',
    'agent_dir'    => __DIR__ . '/data/agent',
    'clock_skew'   => 300,
    'trust_proxy'  => false,
];
EOF
fi

step "Droits sur les fichiers"
chown -R root:"$WEBUSER" "$INSTALL_DIR"
find "$INSTALL_DIR" -type d -exec chmod 755 {} +
find "$INSTALL_DIR" -type f -exec chmod 644 {} +
chmod 640 "$INSTALL_DIR/config.php"
chown -R "$WEBUSER":"$WEBUSER" "$INSTALL_DIR/data"
chmod -R u=rwX,g=rwX,o= "$INSTALL_DIR/data"
if command -v getenforce >/dev/null && [[ $(getenforce) == Enforcing ]]; then
  run semanage fcontext -a -t httpd_sys_rw_content_t "$INSTALL_DIR/data(/.*)?" || true
  run restorecon -R "$INSTALL_DIR"
  run setsebool -P httpd_can_network_connect 1   # LDAP + webhooks
  ok "contexte SELinux appliqué"
fi
ok "code en lecture seule, data/ accessible au serveur web uniquement"

# initialisation de la base (schéma, jeton, clé de chiffrement) en tant qu'utilisateur web
PHPRUN=(runuser -u "$WEBUSER" -- php)
cat >/tmp/openvigie-init.php <<'EOF'
<?php
require $argv[1] . '/app/bootstrap.php';
[$_, $root, $url, $user, $pass] = $argv;
setting_set('server_url', $url);
$created = 0;
if ((int)val('SELECT COUNT(*) FROM users') === 0 && $pass !== '') {
    db_insert('users', ['username' => $user, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'role' => 'admin', 'created_at' => time()]);
    $created = 1;
}
echo $created, "\n", setting('enroll_token'), "\n";
EOF
chmod 644 /tmp/openvigie-init.php
step "Mise à jour de la base de données"
SCHEMA=$("${PHPRUN[@]}" -r "require '$INSTALL_DIR/app/bootstrap.php'; echo setting('schema_version');") || die "mise à jour de la base impossible — détails : $LOG"
ok "base à jour (schéma $SCHEMA)"
NEED_ADMIN=$("${PHPRUN[@]}" -r "require '$INSTALL_DIR/app/bootstrap.php'; echo (int)val('SELECT COUNT(*) FROM users') === 0 ? 1 : 0;")
if [[ $NEED_ADMIN == 1 && -z $ADMIN_PASS ]]; then ADMIN_PASS=$(randpw 16); GENERATED_PASS=1; fi
[[ $NEED_ADMIN == 1 ]] || ADMIN_PASS=""
mapfile -t INIT < <("${PHPRUN[@]}" /tmp/openvigie-init.php "$INSTALL_DIR" "$SERVER_URL" "$ADMIN_USER" "$ADMIN_PASS")
rm -f /tmp/openvigie-init.php
ADMIN_CREATED=${INIT[0]:-0}
TOKEN=${INIT[1]:-?}
ok "base initialisée"

# ---------------------------------------------------------------- certificat
CERT_DIR=/etc/ssl/openvigie
if [[ $SSL == selfsigned && ! -f $CERT_DIR/fullchain.pem ]]; then
  step "Certificat auto-signé"
  mkdir -p "$CERT_DIR"; chmod 700 "$CERT_DIR"
  run openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 3650 \
    -keyout "$CERT_DIR/privkey.pem" -out "$CERT_DIR/fullchain.pem" \
    -subj "/CN=$DOMAIN/O=OpenVigie" -addext "subjectAltName=DNS:$DOMAIN,DNS:$(hostname -s)"
  chmod 600 "$CERT_DIR/privkey.pem"
  ok "certificat valable 10 ans : $CERT_DIR/fullchain.pem"
fi

FINGERPRINT=""
if [[ $SSL == selfsigned && -f $CERT_DIR/fullchain.pem ]]; then
  FINGERPRINT=$(openssl x509 -in "$CERT_DIR/fullchain.pem" -noout -fingerprint -sha256 | cut -d= -f2)
  "${PHPRUN[@]}" -r "require '$INSTALL_DIR/app/bootstrap.php'; setting_set('tls_fingerprint', \$argv[1]);" -- "$FINGERPRINT"
  ok "empreinte du certificat : $FINGERPRINT"
fi

# ---------------------------------------------------------------- serveur web
step "Configuration de $WEB"
if [[ $WEB == nginx ]]; then
  if [[ $FAMILY == debian ]]; then VHOST=/etc/nginx/sites-available/openvigie; else VHOST=/etc/nginx/conf.d/openvigie.conf; fi
  PHP_LOC="
    location / { try_files \$uri \$uri/ =404; }   # toutes les pages passent par index.php?p=… : pas de renvoi des adresses inconnues
    location ~ \\.php\$ {
        try_files \$uri =404;
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param HTTPS \$https if_not_empty;
        fastcgi_read_timeout 600;
    }
    location ~ /\\. { deny all; }
    # téléchargements des paquets servis directement par nginx (X-Accel-Redirect), sans occuper PHP
    # gros paquets vers des postes lents (Wi-Fi, VPN) : pas de coupure au bout de 60 s sans progression
    location /_openvigie_files/ { internal; alias $INSTALL_DIR/data/; send_timeout 600s; }"
  COMMON="    server_name $DOMAIN;
    root $INSTALL_DIR/public;
    index index.php;
    client_max_body_size $UPLOAD_MAX;
    server_tokens off;"
  if [[ $SSL == selfsigned ]]; then
    cat >"$VHOST" <<EOF
# OpenVigie — généré par install-server.sh
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
$COMMON
    ssl_certificate     $CERT_DIR/fullchain.pem;
    ssl_certificate_key $CERT_DIR/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    add_header Strict-Transport-Security "max-age=31536000" always;
$PHP_LOC
}
EOF
  elif [[ $UPGRADE -eq 0 || ! -f $VHOST ]]; then
    # http seul (none) ou en attendant certbot (letsencrypt)
    cat >"$VHOST" <<EOF
# OpenVigie — généré par install-server.sh
server {
    listen 80;
    listen [::]:80;
$COMMON
$PHP_LOC
}
EOF
  fi
  if [[ $FAMILY == debian ]]; then
    ln -sf "$VHOST" /etc/nginx/sites-enabled/openvigie
    [[ -L /etc/nginx/sites-enabled/default ]] && rm -f /etc/nginx/sites-enabled/default
  fi
  if [[ $FAMILY == rhel ]]; then
    sed -i "s/^user = .*/user = $WEBUSER/; s/^group = .*/group = $WEBUSER/; s/^;\?listen.acl_users = .*/listen.acl_users = apache,nginx/" /etc/php-fpm.d/www.conf
    run systemctl restart "$FPM_SERVICE"
  fi
  run nginx -t || die "configuration nginx invalide (nginx -t)"
  run systemctl enable nginx
  run systemctl reload-or-restart nginx
  WEB_SERVICE=nginx
else
  if [[ $FAMILY == debian ]]; then
    VHOST=/etc/apache2/sites-available/openvigie.conf
    run a2enmod proxy_fcgi setenvif rewrite headers ssl
    run a2enconf "php$PHPV-fpm"
    WEB_SERVICE=apache2
  else
    VHOST=/etc/httpd/conf.d/openvigie.conf
    WEB_SERVICE=httpd
  fi
  BLOCK="    ServerName $DOMAIN
    DocumentRoot $INSTALL_DIR/public
    <Directory $INSTALL_DIR/public>
        AllowOverride None
        Require all granted
        DirectoryIndex index.php
    </Directory>
    <Directory $INSTALL_DIR>
        Options -Indexes
    </Directory>
    <FilesMatch \\.php\$>
        SetHandler \"proxy:unix:$FPM_SOCK|fcgi://localhost\"
    </FilesMatch>
    LimitRequestBody 0
    ProxyTimeout 600
    ServerSignature Off"
  if [[ $SSL == selfsigned ]]; then
    cat >"$VHOST" <<EOF
# OpenVigie — généré par install-server.sh
<VirtualHost *:80>
    ServerName $DOMAIN
    Redirect permanent / https://$DOMAIN/
</VirtualHost>
<VirtualHost *:443>
$BLOCK
    SSLEngine on
    SSLCertificateFile    $CERT_DIR/fullchain.pem
    SSLCertificateKeyFile $CERT_DIR/privkey.pem
    Header always set Strict-Transport-Security "max-age=31536000"
</VirtualHost>
EOF
  elif [[ $UPGRADE -eq 0 || ! -f $VHOST ]]; then
    cat >"$VHOST" <<EOF
# OpenVigie — généré par install-server.sh
<VirtualHost *:80>
$BLOCK
</VirtualHost>
EOF
  fi
  if [[ $FAMILY == debian ]]; then
    run a2ensite openvigie
    run a2dissite 000-default || true
  fi
  run apachectl configtest || die "configuration Apache invalide (apachectl configtest)"
  run systemctl enable "$WEB_SERVICE"
  run systemctl reload-or-restart "$WEB_SERVICE"
fi
XACCEL=0; [[ $WEB == nginx ]] && XACCEL=1
"${PHPRUN[@]}" -r "require '$INSTALL_DIR/app/bootstrap.php'; setting_set('x_accel', \$argv[1]);" -- "$XACCEL"
ok "site $DOMAIN → $INSTALL_DIR/public"

# ---------------------------------------------------------------- pare-feu
step "Pare-feu"
RD_PORTS_TCP="21115:21119"
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  run ufw allow 80/tcp; run ufw allow 443/tcp
  if [[ $RUSTDESK == yes ]]; then run ufw allow "$RD_PORTS_TCP/tcp"; run ufw allow 21116/udp; fi
  ok "ufw : ports ouverts"
elif command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
  run firewall-cmd --permanent --add-service=http --add-service=https
  if [[ $RUSTDESK == yes ]]; then run firewall-cmd --permanent --add-port=21115-21119/tcp --add-port=21116/udp; fi
  run firewall-cmd --reload
  ok "firewalld : ports ouverts"
else
  EXTRA=""; [[ $RUSTDESK == yes ]] && EXTRA=", 21115-21119/tcp et 21116/udp"
  info "aucun pare-feu local actif — ouvrez 80/443$EXTRA sur votre pare-feu réseau si besoin"
fi

# ---------------------------------------------------------------- Let's Encrypt
if [[ $SSL == letsencrypt ]]; then
  step "Certificat Let's Encrypt"
  PLUGIN=--nginx; [[ $WEB == apache ]] && PLUGIN=--apache
  if run certbot "$PLUGIN" -d "$DOMAIN" --non-interactive --agree-tos -m "$EMAIL" --redirect --keep-until-expiring; then
    ok "certificat obtenu (renouvellement automatique par certbot)"
  else
    warn "échec de Let's Encrypt (le DNS pointe-t-il ici ? port 80 joignable depuis Internet ?)"
    warn "le site reste en HTTP — relancez : certbot $PLUGIN -d $DOMAIN"
    SERVER_URL="http://$DOMAIN/"
  fi
fi

# ---------------------------------------------------------------- cron
step "Tâche planifiée"
mkdir -p /var/backups/openvigie
chown "$WEBUSER":"$WEBUSER" /var/backups/openvigie; chmod 700 /var/backups/openvigie
touch /var/log/openvigie-backup.log; chown "$WEBUSER":"$WEBUSER" /var/log/openvigie-backup.log; chmod 640 /var/log/openvigie-backup.log
cat >/etc/cron.d/openvigie <<EOF
# OpenVigie : alertes hors ligne, purge, synchronisation AD
* * * * * $WEBUSER php $INSTALL_DIR/bin/cron.php >/dev/null 2>&1
# Sauvegarde quotidienne (base, configuration, clés, installeurs) — 14 jours conservés dans /var/backups/openvigie
17 2 * * * $WEBUSER php $INSTALL_DIR/bin/backup.php >>/var/log/openvigie-backup.log 2>&1
EOF
chmod 644 /etc/cron.d/openvigie
ok "/etc/cron.d/openvigie (toutes les minutes + sauvegarde chaque nuit à 2 h 17)"

# ---------------------------------------------------------------- RustDesk
RD_KEY=""
if [[ $RUSTDESK == yes ]]; then
  step "Serveur RustDesk (Docker)"
  if ! command -v docker >/dev/null; then
    if [[ $FAMILY == debian ]]; then
      run apt-get install -y docker.io
      run apt-get install -y docker-compose-v2 || run apt-get install -y docker-compose-plugin || run apt-get install -y docker-compose || true
    else
      run dnf config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo
      run dnf install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
    fi
  fi
  run systemctl enable --now docker
  mkdir -p /opt/rustdesk/data
  cp -f "$SRC_ROOT/deploy/rustdesk-docker-compose.yml" /opt/rustdesk/docker-compose.yml
  if docker compose version >/dev/null 2>&1; then COMPOSE=(docker compose); else COMPOSE=(docker-compose); fi
  (cd /opt/rustdesk && run "${COMPOSE[@]}" pull && run "${COMPOSE[@]}" up -d)
  for _ in $(seq 1 30); do [[ -s /opt/rustdesk/data/id_ed25519.pub ]] && break; sleep 2; done
  if [[ -s /opt/rustdesk/data/id_ed25519.pub ]]; then
    RD_KEY=$(cat /opt/rustdesk/data/id_ed25519.pub)
    "${PHPRUN[@]}" -r "require '$INSTALL_DIR/app/bootstrap.php'; setting_set('rustdesk_host', \$argv[1]); setting_set('rustdesk_key', \$argv[2]);" -- "$DOMAIN" "$RD_KEY"
    ok "hbbs/hbbr démarrés — serveur et clé enregistrés dans OpenVigie"
  else
    warn "clé RustDesk non générée (docker logs) — à saisir plus tard dans Réglages › RustDesk"
  fi
fi

# ---------------------------------------------------------------- vérification
step "Vérification"
CODE=$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$DOMAIN:443:127.0.0.1" --resolve "$DOMAIN:80:127.0.0.1" -L "${SERVER_URL}index.php?p=login" || true)
if [[ $CODE == 200 ]]; then ok "console joignable (${SERVER_URL})"; else warn "la console répond HTTP $CODE — voir les journaux de $WEB"; fi
API=$(curl -sk --resolve "$DOMAIN:443:127.0.0.1" --resolve "$DOMAIN:80:127.0.0.1" -X POST "${SERVER_URL}api.php?a=enroll" -d '{}' || true)
[[ $API == *"invalide"* ]] && ok "API des agents opérationnelle" || warn "réponse inattendue de l'API : $API"
# data/ est hors de la racine web : on vérifie que le CONTENU de secret.key ne sort jamais
# (un code 200 seul ne prouve rien : la console répond à toute adresse inconnue par sa page de connexion)
if [[ $CODE == 200 && -f "$INSTALL_DIR/data/secret.key" ]]; then
  EXPOSED=""
  PROBE=$(mktemp)
  for path in "data/secret.key" "../data/secret.key" "_openvigie_files/secret.key" "%2e%2e/data/secret.key"; do
    curl -sk --path-as-is -o "$PROBE" --resolve "$DOMAIN:443:127.0.0.1" --resolve "$DOMAIN:80:127.0.0.1" "${SERVER_URL}${path}" || true
    if [[ -s $PROBE ]] && cmp -s "$PROBE" "$INSTALL_DIR/data/secret.key"; then EXPOSED="$EXPOSED /$path"; fi
  done
  rm -f "$PROBE"
  if [[ -z $EXPOSED ]]; then ok "dossier data/ non exposé (clé secrète introuvable depuis le web)"
  else warn "data/ accessible depuis le web :$EXPOSED — vérifiez la racine du site ($INSTALL_DIR/public) dans la configuration de $WEB"; fi
fi

# ---------------------------------------------------------------- résumé
trap - ERR
cat <<EOF

${c_b}${c_ok}OpenVigie est installé.${c_0}

  Console           : ${c_b}${SERVER_URL}${c_0}
EOF
if [[ $ADMIN_CREATED == 1 ]]; then
  echo "  Administrateur    : ${c_b}$ADMIN_USER${c_0} / ${c_b}$ADMIN_PASS${c_0}${GENERATED_PASS:+   (généré — notez-le maintenant)}"
fi
cat <<EOF
  Jeton d'enrôlement: $TOKEN
  Dossier           : $INSTALL_DIR   (sauvegardez data/ et config.php — data/secret.key surtout)
  Base de données   : $DB
  Journal           : $LOG

EOF
FPARG=""
if [[ -n $FINGERPRINT && $SERVER_URL == https* ]]; then
  FPARG=" --fingerprint $FINGERPRINT"
  echo "  Empreinte TLS     : ${c_b}$FINGERPRINT${c_0}"
fi
cat <<EOF

  Installer un agent :
    Windows : .\\vigie-agent-windows-amd64.exe install --server $SERVER_URL --token $TOKEN$FPARG
    Linux   : sudo ./vigie-agent-linux-amd64 install --server $SERVER_URL --token $TOKEN$FPARG
    macOS   : sudo ./vigie-agent-darwin-arm64 install --server $SERVER_URL --token $TOKEN$FPARG

  Ou par double-clic sur l'exe, avec à côté un fichier vigie-agent.ini contenant :
    server=$SERVER_URL
    token=$TOKEN
EOF
if [[ -n $FPARG ]]; then echo "    fingerprint=$FINGERPRINT"; fi
if [[ $RUSTDESK == yes && -n $RD_KEY ]]; then
  cat <<EOF

  RustDesk          : serveur ID/relais $DOMAIN
                      clé $RD_KEY
                      (à saisir aussi dans le client RustDesk des techniciens)
EOF
fi
echo
