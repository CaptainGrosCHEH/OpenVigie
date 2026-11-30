// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

const uninstallTask = "OpenVigie Uninstall"

// tâche planifiée ponctuelle en SYSTEM : un processus de la tâche « OpenVigie Agent » serait arrêté avec elle
func launchDetachedUninstall(bin string) error {
	start := time.Now().Add(-time.Minute).Format("15:04")
	if r := schtasks("/Create", "/TN", uninstallTask, "/SC", "ONCE", "/ST", start, "/RU", "SYSTEM", "/RL", "HIGHEST",
		"/TR", `"`+bin+`" uninstall --self`, "/F"); r.Code != 0 {
		return fmt.Errorf("schtasks /Create : %s", r.Output)
	}
	if r := schtasks("/Run", "/TN", uninstallTask); r.Code != 0 {
		return fmt.Errorf("schtasks /Run : %s", r.Output)
	}
	return nil
}

func finishSelfUninstall() {
	schtasks("/Delete", "/TN", uninstallTask, "/F")
	// l'exécutable en cours ne peut pas s'effacer lui-même : suppression différée
	if self, err := os.Executable(); err == nil {
		p := plainCommand(filepath.Join(system32(), "cmd.exe"))
		p.SysProcAttr = &syscall.SysProcAttr{CmdLine: `/C "ping -n 4 127.0.0.1 >nul & del /f /q "` + self + `" & rmdir "` + filepath.Dir(self) + `""`, CreationFlags: 0x00000008 | createNoWindow}
		_ = p.Start()
	}
}
