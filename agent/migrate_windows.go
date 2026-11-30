// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
)

func legacyConfigDir() string  { return filepath.Join(programData(), "ParcAgent") }
func legacyBinaryPath() string { return filepath.Join(programFiles(), "ParcAgent", "parcagent.exe") }

const legacyTask = "ParcAgent"

// switchLegacyService : crée la tâche « OpenVigie Agent » ; un processus détaché attend la fin de
// l'ancienne tâche, la supprime, démarre la nouvelle et efface l'ancien dossier du programme.
func switchLegacyService(bin string) error {
	xmlPath := filepath.Join(configDir(), "task.xml")
	if err := os.WriteFile(xmlPath, taskXML(bin), 0o600); err != nil {
		return err
	}
	defer os.Remove(xmlPath)
	if r := schtasks("/Create", "/TN", taskName, "/XML", xmlPath, "/F"); r.Code != 0 {
		return fmt.Errorf("schtasks /Create : %s", r.Output)
	}
	st := filepath.Join(system32(), "schtasks.exe")
	oldDir := filepath.Dir(legacyBinaryPath())
	cmd := `/C "ping -n 6 127.0.0.1 >nul & "` + st + `" /End /TN ` + legacyTask + ` & "` + st + `" /Delete /TN ` + legacyTask + ` /F & ` +
		`"` + filepath.Join(system32(), "taskkill.exe") + `" /F /IM parcagent.exe & ping -n 3 127.0.0.1 >nul & "` + st + `" /Run /TN "` + taskName + `" & ` +
		`ping -n 6 127.0.0.1 >nul & rmdir /s /q "` + oldDir + `""`
	c := exec.Command(cmdExe())
	c.SysProcAttr = &syscall.SysProcAttr{CmdLine: cmd, CreationFlags: 0x00000008 | createNoWindow} // DETACHED_PROCESS
	return c.Start()
}

func legacyCleanup() {
	if !fileExists(legacyBinaryPath()) {
		return
	}
	schtasks("/End", "/TN", legacyTask)
	schtasks("/Delete", "/TN", legacyTask, "/F")
	_ = plainCommand(filepath.Join(system32(), "taskkill.exe"), "/F", "/IM", "parcagent.exe").Run()
	_ = os.RemoveAll(filepath.Dir(legacyBinaryPath()))
}
