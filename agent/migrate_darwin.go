// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"os"
	"os/exec"
	"syscall"
)

func legacyConfigDir() string  { return "/Library/Application Support/ParcAgent" }
func legacyBinaryPath() string { return "/usr/local/bin/parcagent" }

const legacyPlist = "/Library/LaunchDaemons/fr.parcadmin.agent.plist"

func switchLegacyService(bin string) error {
	if err := serviceInstall(bin); err != nil {
		return fmt.Errorf("installation du service %s : %w", launchdLabel, err)
	}
	// décharger l'ancien service arrête ce processus : fait par un processus détaché (nouvelle session)
	c := exec.Command("/bin/sh", "-c", "sleep 2; launchctl unload -w "+legacyPlist+"; rm -f "+legacyPlist+" "+legacyBinaryPath()+" "+legacyBinaryPath()+".old*")
	c.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	return c.Start()
}

func legacyCleanup() {
	if !fileExists(legacyPlist) {
		return
	}
	_ = exec.Command("launchctl", "unload", "-w", legacyPlist).Run()
	_ = os.Remove(legacyPlist)
	_ = os.Remove(legacyBinaryPath())
}
