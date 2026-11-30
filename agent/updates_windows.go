// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"log"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// les scripts d'arrêt Windows disposent de 10 minutes par défaut
const shutdownBudget = 9 * time.Minute

func shutdownHookSupported() bool { return true }
func restartService()             { restartTask() }
func prepareUpdateCheck()         {}

// listAllUpdates : tableau de « winget upgrade »
func listAllUpdates() []UpdItem {
	r := runCmdData(plainCommand(wingetPath(), "upgrade", "--include-unknown", "--accept-source-agreements", "--disable-interactivity"), 3*time.Minute)
	return parseWingetTable(cleanConsole(r.Output))
}

// ---- script d'arrêt (stratégie de groupe locale) ------------------------------------------
// Inscrit « vigie-agent.exe shutdown-hook » dans les scripts d'arrêt de la stratégie locale
// (gpedit › Configuration ordinateur › Scripts › Arrêt). Il s'exécute en SYSTEM à l'arrêt
// comme au redémarrage, réseau encore actif, et s'ajoute aux GPO du domaine sans les modifier.

const scriptsCSE = "[{42B5FAAE-6536-11D2-AE5A-0000F87571E3}{40B6664F-4972-11D1-A7CA-0000F87571E3}]"

func gpDir() string { return filepath.Join(system32(), "GroupPolicy") }

// bumpGpt : version de la stratégie locale + extension « Scripts » déclarée
func bumpGpt(addCSE bool) error {
	path := filepath.Join(gpDir(), "gpt.ini")
	secs, _ := readGPIni(path)
	g := gpSection(&secs, "General")
	ver, ext := 0, ""
	var rest []string
	for _, l := range g.lines {
		k := strings.IndexByte(l, '=')
		if k < 0 {
			rest = append(rest, l)
			continue
		}
		switch strings.ToLower(l[:k]) {
		case "version":
			ver, _ = strconv.Atoi(l[k+1:])
		case "gpcmachineextensionnames":
			ext = l[k+1:]
		default:
			rest = append(rest, l)
		}
	}
	if addCSE && !strings.Contains(strings.ToUpper(ext), strings.ToUpper(scriptsCSE)) {
		groups := regexp.MustCompile(`\[[^\]]*\]`).FindAllString(ext, -1)
		groups = append(groups, scriptsCSE)
		sort.Slice(groups, func(i, j int) bool { return strings.ToUpper(groups[i]) < strings.ToUpper(groups[j]) })
		ext = strings.Join(groups, "")
	}
	// mot de poids faible : version de la partie ordinateur
	ver = (ver &^ 0xFFFF) | ((ver&0xFFFF + 1) & 0xFFFF)
	g.lines = append(rest, "gPCMachineExtensionNames="+ext, "Version="+strconv.Itoa(ver))
	return writeGPIni(path, secs, false)
}

func scriptsIniPath() string { return filepath.Join(gpDir(), "Machine", "Scripts", "scripts.ini") }

// verboseStatus : l'écran d'arrêt affiche « Exécution des scripts d'arrêt… » au lieu d'un écran figé
// pendant qu'une installation se termine (réglage « Afficher des messages d'état très détaillés »)
func verboseStatus() {
	const key = `HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System`
	if regValues(key)["VerboseStatus"] != "" {
		return // déjà défini (par nous ou par une GPO) : on ne touche pas
	}
	runCmd(plainCommand(regExe(), "add", key, "/v", "VerboseStatus", "/t", "REG_DWORD", "/d", "1", "/f"), 20*time.Second)
}

func ensureShutdownHook() {
	bin := installedBinaryPath()
	if _, err := os.Stat(bin); err != nil {
		return
	}
	verboseStatus()
	path := scriptsIniPath()
	secs, wide := readGPIni(path)
	if secs == nil {
		wide = true
	}
	s := gpSection(&secs, "Shutdown")
	entries := shutdownEntries(s)
	for _, e := range entries {
		if strings.EqualFold(e[0], bin) && e[1] == "shutdown-hook" {
			// déjà inscrit : vérifie que le client de stratégie de groupe l'a bien pris en compte
			// (au plus une fois par jour : une GPO de domaine peut désactiver la stratégie locale)
			mark := filepath.Join(configDir(), "gpupdate.mark")
			if st, err := os.Stat(mark); err == nil && time.Since(st.ModTime()) < 24*time.Hour {
				return
			}
			if !strings.Contains(strings.ToLower(regDump(`HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Group Policy\Scripts\Shutdown`)), "vigie-agent") {
				_ = os.WriteFile(mark, nil, 0o600)
				gpupdate()
			}
			return
		}
	}
	var kept [][2]string
	for _, e := range entries {
		if !ourHookEntry(e[0]) {
			kept = append(kept, e)
		}
	}
	setShutdownEntries(s, append(kept, [2]string{bin, "shutdown-hook"}))
	_ = os.MkdirAll(filepath.Join(gpDir(), "Machine", "Scripts", "Shutdown"), 0o755)
	_ = os.MkdirAll(filepath.Join(gpDir(), "Machine", "Scripts", "Startup"), 0o755)
	if err := writeGPIni(path, secs, wide); err != nil {
		log.Printf("script d'arrêt : %v", err)
		return
	}
	if err := bumpGpt(true); err != nil {
		log.Printf("script d'arrêt (gpt.ini) : %v", err)
		return
	}
	log.Printf("script d'arrêt inscrit dans la stratégie locale (mises à jour à l'arrêt du poste)")
	gpupdate()
}

// ourHookEntry : entrée du script d'arrêt posée par l'agent (nom actuel ou ancien nom ParcAdmin)
func ourHookEntry(path string) bool {
	l := strings.ToLower(path)
	return strings.Contains(l, "vigie-agent") || strings.Contains(l, "parcagent")
}

func removeShutdownHook() {
	path := scriptsIniPath()
	secs, wide := readGPIni(path)
	if secs == nil {
		return
	}
	s := gpSection(&secs, "Shutdown")
	var kept [][2]string
	for _, e := range shutdownEntries(s) {
		if !ourHookEntry(e[0]) {
			kept = append(kept, e)
		}
	}
	setShutdownEntries(s, kept)
	if writeGPIni(path, secs, wide) == nil && bumpGpt(false) == nil {
		gpupdate()
	}
}

func gpupdate() {
	r := runCmd(plainCommand(filepath.Join(system32(), "gpupdate.exe"), "/target:computer", "/force"), 3*time.Minute)
	if r.Code != 0 {
		log.Printf("gpupdate : code %d %s", r.Code, firstLine(r.Output))
	}
}

// gpupdateOutput : bouton « Actualiser l'OU »
func gpupdateOutput() string {
	r := runCmd(plainCommand(filepath.Join(system32(), "gpupdate.exe"), "/target:computer", "/force"), 4*time.Minute)
	return strings.TrimSpace(cleanConsole(r.Output))
}

func regDump(key string) string {
	return runCmd(plainCommand(regExe(), "query", key, "/s"), 20*time.Second).Output
}
