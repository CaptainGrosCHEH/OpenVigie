// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build windows

package main

import "testing"

func TestSilentUninstall(t *testing.T) {
	for in, want := range map[string]string{
		`"C:\Program Files (x86)\Microsoft\Copilot\Application\158.0.4370.61\Installer\copilot_setup.exe" --uninstall --mscopilot --channel=stable --system-level --verbose-logging`: `"C:\Program Files (x86)\Microsoft\Copilot\Application\158.0.4370.61\Installer\copilot_setup.exe" --uninstall --mscopilot --channel=stable --system-level --verbose-logging --force-uninstall`,
		`C:\Users\x\AppData\Local\Microsoft\OneDrive\25.1\OneDriveSetup.exe /uninstall`:                                                                                              `C:\Users\x\AppData\Local\Microsoft\OneDrive\25.1\OneDriveSetup.exe /uninstall`,
		`"C:\Program Files\App\unins000.exe"`: `"C:\Program Files\App\unins000.exe" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART`,
	} {
		if got := silentUninstall(winSoftware{Uninstall: in}); got != want {
			t.Errorf("\n%s\n→ %s\nattendu %s", in, got, want)
		}
	}
}
