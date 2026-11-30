// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build !windows

package main

import (
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
)

// processus détaché (nouvelle session) : survit à l'arrêt du service
func launchDetachedUninstall(bin string) error {
	c := exec.Command(bin, "uninstall", "--self")
	c.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	return c.Start()
}

func finishSelfUninstall() {
	if self, err := os.Executable(); err == nil {
		_ = os.Remove(self)
		_ = os.Remove(filepath.Dir(self))
	}
}
