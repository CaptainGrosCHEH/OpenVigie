// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"os"
	"os/exec"
	"syscall"
)

func legacyConfigDir() string  { return "/etc/parcagent" }
func legacyBinaryPath() string { return "/usr/local/bin/parcagent" }

const (
	legacyUnit     = "/etc/systemd/system/parcagent.service"
	legacyHookUnit = "/etc/systemd/system/parcagent-shutdown.service"
)

// switchLegacyService : démarre openvigie-agent puis, dans un processus détaché, retire parcagent
func switchLegacyService(bin string) error {
	// l'ancienne unité d'arrêt lancerait le script d'arrêt en s'arrêtant : neutralisée avant d'être retirée
	if fileExists(legacyHookUnit) {
		_ = os.WriteFile(legacyHookUnit, []byte("[Unit]\nDescription=ancien script d'arret ParcAdmin (retire)\n[Service]\nType=oneshot\nRemainAfterExit=yes\nExecStart=/bin/true\nExecStop=/bin/true\n"), 0o644)
		_ = exec.Command("systemctl", "daemon-reload").Run()
	}
	if err := serviceInstall(bin); err != nil {
		return fmt.Errorf("installation du service %s : %w", serviceName, err)
	}
	script := "sleep 2; systemctl disable --now parcagent-shutdown parcagent; rm -f " + legacyUnit + " " + legacyHookUnit + " " +
		legacyBinaryPath() + " " + legacyBinaryPath() + ".old*; systemctl daemon-reload; systemctl reset-failed parcagent parcagent-shutdown"
	c := exec.Command("/bin/sh", "-c", script)
	c.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	return c.Start()
}

// legacyCleanup : installation par-dessus un ancien agent ParcAdmin
func legacyCleanup() {
	if !fileExists(legacyUnit) && !fileExists(legacyBinaryPath()) {
		return
	}
	if fileExists(legacyHookUnit) {
		_ = os.WriteFile(legacyHookUnit, []byte("[Service]\nType=oneshot\nExecStart=/bin/true\n"), 0o644)
		_ = exec.Command("systemctl", "daemon-reload").Run()
	}
	_ = exec.Command("systemctl", "disable", "--now", "parcagent", "parcagent-shutdown").Run()
	_ = os.Remove(legacyUnit)
	_ = os.Remove(legacyHookUnit)
	_ = os.Remove(legacyBinaryPath())
	_ = exec.Command("systemctl", "daemon-reload").Run()
}
