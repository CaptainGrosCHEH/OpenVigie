// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"os"
	"testing"
	"time"
)

func TestProcessSnapshot(t *testing.T) {
	resetProcessSamples()
	t0 := time.Now()
	first := processSnapshot()
	if len(first) == 0 {
		t.Skip("liste des processus indisponible ici")
	}
	end := time.Now().Add(300 * time.Millisecond)
	for time.Now().Before(end) { // un peu de calcul pour notre propre %CPU
	}
	second := processSnapshot()
	t.Logf("%d processus, relevé en %v", len(second), time.Since(t0))
	found := false
	for _, p := range second {
		if p.PID == os.Getpid() {
			found = true
			if p.Mem == 0 || p.CPU < 0 {
				t.Errorf("processus courant mal mesuré : %+v", p)
			}
			t.Logf("moi : %+v", p)
		}
	}
	if !found {
		t.Error("processus courant absent de la liste")
	}
}
