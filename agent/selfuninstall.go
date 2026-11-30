// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Désinstallation de l'agent demandée depuis la console : l'agent répond, cesse tout contact avec le
// serveur (pas de réenrôlement), puis lance une copie de lui-même hors du service, qui arrête et
// supprime le service, le script d'arrêt, le binaire et la configuration.

import (
	"log"
	"os"
	"path/filepath"
	"runtime"
	"sync/atomic"
	"time"
)

// retired : vrai dès que la désinstallation est lancée (la boucle principale ne contacte plus le serveur)
var retired atomic.Bool

func (a *Agent) uninstallSelf(t Task) {
	retired.Store(true)
	_ = a.reportTask(t.ID, "success", 0, "Désinstallation de l'agent lancée sur le poste (service, script d'arrêt, fichiers et configuration).")
	tmp, err := selfCopy()
	if err == nil {
		err = launchDetachedUninstall(tmp)
	}
	if err != nil {
		log.Printf("désinstallation : %v", err)
		retired.Store(false)
		return
	}
	log.Printf("désinstallation de l'agent en cours")
}

// selfCopy : copie de l'exécutable hors du dossier d'installation (qui va être supprimé)
func selfCopy() (string, error) {
	self, err := os.Executable()
	if err != nil {
		return "", err
	}
	name := "vigie-agent-uninstall"
	if runtime.GOOS == "windows" {
		name += ".exe"
	}
	// dossier temporaire propre, inaccessible aux utilisateurs (/tmp et C:\Windows\Temp sont partagés)
	dir, err := os.MkdirTemp("", "openvigie-uninstall-")
	if err != nil {
		return "", err
	}
	secureDir(dir)
	dst := filepath.Join(dir, name)
	if err := copyFile(self, dst, 0o700); err != nil {
		return "", err
	}
	return dst, nil
}

// cmdSelfUninstall : « uninstall --self », lancé par l'agent lui-même
func cmdSelfUninstall() {
	// pas de journal dans le dossier de configuration : il va être supprimé (Windows refuse d'effacer un fichier ouvert)
	time.Sleep(3 * time.Second) // laisse l'agent finir son compte rendu
	_ = uninstallAgent(false)
	finishSelfUninstall()
}
