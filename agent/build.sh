#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
# Compile l'agent pour toutes les plateformes et publie les binaires dans server/data/agent
# (nécessaire à l'auto-mise à jour). Usage : ./build.sh 0.1.0
set -e
VERSION="${1:-0.1.0}"
cd "$(dirname "$0")"
OUT=../server/data/agent
mkdir -p "$OUT"
for target in windows/amd64 windows/arm64 linux/amd64 linux/arm64 darwin/amd64 darwin/arm64; do
  os=${target%/*}; arch=${target#*/}
  name=vigie-agent-$os-$arch
  [ "$os" = windows ] && name=$name.exe
  echo "→ $name"
  CGO_ENABLED=0 GOOS=$os GOARCH=$arch go build -trimpath -ldflags "-s -w -X main.Version=$VERSION" -o "$OUT/$name" .
done
echo "$VERSION" > "$OUT/VERSION"
echo "Binaires publiés dans $OUT (version $VERSION)"
echo
echo "Empreintes SHA-256 (à comparer avec la page Signature de la console avant d'approuver la version) :"
(cd "$OUT" && sha256sum vigie-agent-* | sed 's/^/  /') 2>/dev/null || (cd "$OUT" && shasum -a 256 vigie-agent-* | sed 's/^/  /')
