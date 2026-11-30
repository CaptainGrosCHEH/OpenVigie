// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Entrée « Applications installées / Programmes et fonctionnalités » de l'agent : visible avec sa
// version, désinstallable par un administrateur du poste (la console en est prévenue).

import (
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const uninstallKey = `HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\OpenVigieAgent`

func registerUninstallEntry() {
	bin := installedBinaryPath()
	st, err := os.Stat(bin)
	if err != nil {
		return
	}
	if cur := regValues(uninstallKey); cur["DisplayVersion"] == Version && strings.EqualFold(cur["DisplayIcon"], bin) {
		return
	}
	set := func(name, typ, val string) {
		runCmd(plainCommand(regExe(), "add", uninstallKey, "/v", name, "/t", typ, "/d", val, "/f"), 20*time.Second)
	}
	set("DisplayName", "REG_SZ", "OpenVigie Agent")
	set("DisplayVersion", "REG_SZ", Version)
	set("Publisher", "REG_SZ", "OpenVigie")
	set("DisplayIcon", "REG_SZ", bin)
	set("InstallLocation", "REG_SZ", filepath.Dir(bin))
	set("UninstallString", "REG_SZ", `"`+bin+`" uninstall`)
	set("QuietUninstallString", "REG_SZ", `"`+bin+`" uninstall --quiet`)
	set("NoModify", "REG_DWORD", "1")
	set("NoRepair", "REG_DWORD", "1")
	set("EstimatedSize", "REG_DWORD", strconv.FormatInt(st.Size()/1024, 10))
}

func removeUninstallEntry() {
	runCmd(plainCommand(regExe(), "delete", uninstallKey, "/f"), 20*time.Second)
}

// elevateUninstall : désinstallation lancée depuis Windows par un compte non élevé → demande UAC
func elevateUninstall() bool {
	self, err := os.Executable()
	if err != nil {
		return false
	}
	q := func(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }
	r := runCmd(plainCommand(powershellExe(), "-NoProfile", "-NonInteractive", "-Command",
		"Start-Process -FilePath "+q(self)+" -ArgumentList 'uninstall' -Verb RunAs"), 2*time.Minute)
	return r.Code == 0
}
