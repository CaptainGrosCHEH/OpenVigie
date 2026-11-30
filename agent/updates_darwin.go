// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"os/exec"
	"regexp"
	"strings"
	"time"
)

// macOS n'offre pas de point d'accroche fiable à l'arrêt : les mises à jour « à l'arrêt » se font au démarrage suivant
const shutdownBudget = 10 * time.Minute

func shutdownHookSupported() bool { return false }
func restartService() {
	_ = exec.Command("launchctl", "kickstart", "-k", "system/"+launchdLabel).Run()
}
func prepareUpdateCheck() {}
func ensureShutdownHook() {}
func removeShutdownHook() {}

var brewLine = regexp.MustCompile(`^(\S+) \(([^)]*)\) [!<]=? (\S+)`)

func listAllUpdates() []UpdItem {
	brew := firstExisting("/opt/homebrew/bin/brew", "/usr/local/bin/brew")
	if brew == "" {
		return nil
	}
	owner := cmdOut(5*time.Second, "stat", "-f", "%Su", brew)
	if owner == "" || owner == "root" {
		return nil
	}
	var items []UpdItem
	out := cmdOut(3*time.Minute, "sudo", "-u", owner, brew, "outdated", "--greedy", "--verbose")
	for _, l := range strings.Split(out, "\n") {
		if m := brewLine.FindStringSubmatch(strings.TrimSpace(l)); m != nil {
			items = append(items, UpdItem{Name: m[1], ID: m[1], Version: m[2], Available: m[3], Source: "brew"})
		}
	}
	return items
}
