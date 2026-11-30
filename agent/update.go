// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"log"
	"os"
	"path/filepath"
	"time"
)

// exitUpdated : code de sortie signalant au superviseur / init qu'il faut relancer
const exitUpdated = 3

func (a *Agent) selfUpdate(u UpdateInfo) {
	self, err := os.Executable()
	if err != nil {
		return
	}
	self, _ = filepath.EvalSymlinks(self)
	if !sameFile(self, installedBinaryPath()) {
		return // exécution hors emplacement d'installation (test) : pas de mise à jour
	}
	log.Printf("mise à jour %s → %s", Version, u.Version)
	tmp := self + ".new"
	if err := a.client.download("agent_download", map[string]any{}, tmp, u.SHA256, u.Size); err != nil {
		log.Printf("téléchargement de la mise à jour : %v", err)
		return
	}
	_ = os.Chmod(tmp, 0o755)
	// Windows autorise le renommage d'un exécutable en cours d'utilisation, pas sa suppression :
	// nom unique, pour ne pas buter sur l'ancienne version encore chargée par le superviseur
	cleanupOldBinary()
	old := fmt.Sprintf("%s.old-%d", self, time.Now().Unix())
	if err := os.Rename(self, old); err != nil {
		log.Printf("mise à jour : %v", err)
		return
	}
	if err := os.Rename(tmp, self); err != nil {
		_ = os.Rename(old, self)
		log.Printf("mise à jour : %v", err)
		return
	}
	log.Printf("mise à jour installée, redémarrage de l'agent")
	os.Exit(exitUpdated)
}

// cleanupOldBinary supprime les anciennes versions (celles encore chargées résistent : sans gravité)
func cleanupOldBinary() {
	for _, base := range []string{installedBinaryPath(), selfPath()} {
		if base == "" {
			continue
		}
		olds, _ := filepath.Glob(base + ".old*")
		for _, f := range olds {
			_ = os.Remove(f)
		}
	}
}

func selfPath() string {
	p, err := os.Executable()
	if err != nil {
		return ""
	}
	return p
}
