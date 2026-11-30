// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"log"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"time"
)

// arrêt : l'unité systemd laisse 15 minutes
const shutdownBudget = 13 * time.Minute

func shutdownHookSupported() bool { return true }
func restartService()             { _ = exec.Command("systemctl", "restart", serviceName).Start() }

func prepareUpdateCheck() {
	if _, err := exec.LookPath("apt-get"); err == nil {
		c := exec.Command("apt-get", "update", "-qq")
		c.Env = append(os.Environ(), "DEBIAN_FRONTEND=noninteractive")
		runCmd(c, 5*time.Minute)
	}
}

var (
	aptLine = regexp.MustCompile(`^([^/\s]+)/\S+\s+(\S+)\s+\S+\s+\[[^:\]]*:\s*([^\]]+)\]`)
	dnfLine = regexp.MustCompile(`^(\S+)\.(\w+)\s+(\S+)\s+(\S+)$`)
)

func listAllUpdates() []UpdItem {
	var items []UpdItem
	if _, err := exec.LookPath("apt"); err == nil {
		out := runCmdData(exec.Command("apt", "list", "--upgradable"), 2*time.Minute).Output
		for _, l := range strings.Split(out, "\n") {
			if m := aptLine.FindStringSubmatch(strings.TrimSpace(l)); m != nil {
				items = append(items, UpdItem{Name: m[1], ID: m[1], Version: strings.TrimSpace(m[3]), Available: m[2], Source: "apt"})
			}
		}
		return items
	}
	if _, err := exec.LookPath("dnf"); err == nil {
		out := runCmdData(exec.Command("dnf", "-q", "check-update"), 5*time.Minute).Output
		for _, l := range strings.Split(out, "\n") {
			if m := dnfLine.FindStringSubmatch(strings.TrimSpace(l)); m != nil {
				items = append(items, UpdItem{Name: m[1], ID: m[1], Available: m[3], Source: "dnf"})
			}
		}
	}
	return items
}

const (
	hookName = "openvigie-shutdown"
	hookUnit = "/etc/systemd/system/" + hookName + ".service"
)

// unité arrêtée (donc ExecStop exécuté) avant le réseau et avant l'agent, à l'arrêt comme au redémarrage
func ensureShutdownHook() {
	if _, err := exec.LookPath("systemctl"); err != nil {
		return
	}
	if _, err := os.Stat(installedBinaryPath()); err != nil {
		return // exécution hors installation (test)
	}
	unit := `[Unit]
Description=OpenVigie - installations et mises à jour à l'arrêt du poste
After=network-online.target " + serviceName + ".service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/bin/true
ExecStop=` + installedBinaryPath() + ` shutdown-hook
TimeoutStopSec=900

[Install]
WantedBy=multi-user.target
`
	if b, _ := os.ReadFile(hookUnit); string(b) == unit && serviceRunning(hookName) {
		return
	}
	if err := os.WriteFile(hookUnit, []byte(unit), 0o644); err != nil {
		log.Printf("unité d'arrêt : %v", err)
		return
	}
	_ = exec.Command("systemctl", "daemon-reload").Run()
	if out, err := exec.Command("systemctl", "enable", "--now", hookName).CombinedOutput(); err != nil {
		log.Printf("unité d'arrêt : %s", out)
	}
}

func removeShutdownHook() {
	// neutralisée avant l'arrêt : sinon son ExecStop lancerait le script d'arrêt (installations différées)
	if _, err := os.Stat(hookUnit); err == nil {
		_ = os.WriteFile(hookUnit, []byte("[Service]\nType=oneshot\nRemainAfterExit=yes\nExecStart=/bin/true\n"), 0o644)
		_ = exec.Command("systemctl", "daemon-reload").Run()
	}
	_ = exec.Command("systemctl", "disable", "--now", hookName).Run()
	_ = os.Remove(hookUnit)
	_ = exec.Command("systemctl", "daemon-reload").Run()
}
