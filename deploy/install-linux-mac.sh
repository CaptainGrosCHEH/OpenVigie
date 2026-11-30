#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
# Installation de l'agent sur Linux ou macOS :  curl -fsSL … | sudo sh   ou   sudo sh install-linux-mac.sh
# Le binaire est récupéré depuis un partage / serveur web interne de votre choix.
set -e
SERVER="https://vigie.exemple.fr/"
TOKEN="COLLER_LE_JETON_ICI"
BASE_URL="https://depot.exemple.fr/openvigie"     # où vous avez déposé les binaires

case "$(uname -s)" in Linux) os=linux ;; Darwin) os=darwin ;; *) echo "OS non pris en charge"; exit 1 ;; esac
case "$(uname -m)" in x86_64|amd64) arch=amd64 ;; arm64|aarch64) arch=arm64 ;; *) echo "Architecture non prise en charge"; exit 1 ;; esac
tmp=$(mktemp)
curl -fsSL "$BASE_URL/vigie-agent-$os-$arch" -o "$tmp"
chmod +x "$tmp"
"$tmp" install --server "$SERVER" --token "$TOKEN"
rm -f "$tmp"
