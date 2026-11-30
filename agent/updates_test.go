// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestCompareVersions(t *testing.T) {
	cases := []struct {
		a, b string
		w    int
	}{{"9.10", "9.9", 1}, {"120.0", "121.0.1", -1}, {"24.08", "24.08", 0}, {"1.2", "1.2.0", 0}, {"23.01 (x64)", "24.08", -1}}
	for _, c := range cases {
		if g := compareVersions(c.a, c.b); g != c.w {
			t.Errorf("%s vs %s = %d, attendu %d", c.a, c.b, g, c.w)
		}
	}
}

func TestWindow(t *testing.T) {
	c := UpdCfg{Start: "12:00", End: "14:00", Days: []int{1, 2, 3, 4, 5}}
	mon := time.Date(2026, 11, 23, 12, 30, 0, 0, time.Local) // lundi
	if r := windowRemaining(c, mon); r != 90*time.Minute {
		t.Errorf("lundi 12h30 : %v", r)
	}
	if r := windowRemaining(c, mon.Add(2*time.Hour)); r != 0 {
		t.Errorf("lundi 14h30 : %v", r)
	}
	if r := windowRemaining(c, mon.AddDate(0, 0, 5)); r != 0 { // samedi
		t.Errorf("samedi : %v", r)
	}
	n := UpdCfg{Start: "22:00", End: "06:00", Days: []int{5}} // nuit du vendredi
	sat3 := time.Date(2026, 11, 28, 3, 0, 0, 0, time.Local)
	if r := windowRemaining(n, sat3); r != 3*time.Hour {
		t.Errorf("samedi 3h (nuit de vendredi) : %v", r)
	}
	fri23 := time.Date(2026, 11, 27, 23, 0, 0, 0, time.Local)
	if r := windowRemaining(n, fri23); r != 7*time.Hour {
		t.Errorf("vendredi 23h : %v", r)
	}
}

func TestWinget(t *testing.T) {
	out := cleanConsole("   - \r   \\ \r" + `Nom                          ID                       Version      Disponible   Source
------------------------------------------------------------------------------------------
Mozilla Firefox (x64 fr)     Mozilla.Firefox          120.0.1      121.0        winget
7-Zip 23.01 (x64)            7zip.7zip                23.01        24.08        winget
Microsoft Edge               Microsoft.Edge           Unknown      131.0.2903.5 winget
3 mises à niveau disponibles.

Le ou les packages suivants ont une mise à niveau disponible, mais nécessitent un ciblage explicite pour la mise à niveau :
Nom      ID              Version Disponible Source
----------------------------------------------------
Discord  Discord.Discord 1.0.9   1.0.9170   winget
`)
	items := parseWingetTable(out)
	if len(items) != 4 || items[3].ID != "Discord.Discord" || items[3].Available != "1.0.9170" || items[0].ID != "Mozilla.Firefox" || items[0].Available != "121.0" || items[1].Version != "23.01" || items[2].Version != "Unknown" {
		t.Fatalf("%+v", items)
	}
}

func TestScriptsIni(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "scripts.ini")
	secs := []iniSection{{name: "Startup", lines: []string{"0CmdLine=a.cmd", "0Parameters="}}, {name: "Shutdown", lines: []string{"0CmdLine=other.cmd", "0Parameters=x"}}}
	if err := writeGPIni(p, secs, true); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(p)
	if b[0] != 0xFF || b[1] != 0xFE {
		t.Fatal("BOM UTF-16 absent")
	}
	got, wide := readGPIni(p)
	s := gpSection(&got, "Shutdown")
	e := shutdownEntries(s)
	setShutdownEntries(s, append(e, [2]string{`C:\Program Files\ParcAgent\parcagent.exe`, "shutdown-hook"}))
	_ = writeGPIni(p, got, wide)
	again, _ := readGPIni(p)
	e2 := shutdownEntries(gpSection(&again, "Shutdown"))
	if !wide || len(e2) != 2 || e2[1][1] != "shutdown-hook" || e2[0][0] != "other.cmd" {
		t.Fatalf("%v %v", wide, e2)
	}
	if st := shutdownEntries(gpSection(&again, "Startup")); len(st) != 1 {
		t.Fatalf("section Startup perdue : %v", st)
	}
}
