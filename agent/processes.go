// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Liste des processus (Supervision › Processus de la console). Relevée uniquement pendant qu'un
// technicien la regarde, au rythme des contacts (5 s en temps réel) : rien n'est relevé le reste du temps.
// Le %CPU est calculé entre deux relevés successifs : il apparaît à partir du deuxième.

import (
	"runtime"
	"sort"
	"sync"
	"time"
)

type procInfo struct {
	PID  int     `json:"pid"`
	Name string  `json:"name"`
	User string  `json:"user,omitempty"`
	Mem  uint64  `json:"mem"`           // mémoire vive utilisée (octets : jeu de travail / RSS)
	CPU  float64 `json:"cpu"`           // % de la machine entière, -1 = pas encore mesurable
	Thr  int     `json:"thr,omitempty"` // threads
}

// procRaw : relevé brut d'une plateforme (cpu = temps processeur cumulé)
type procRaw struct {
	procInfo
	cpuTime time.Duration
	start   int64 // identifie le processus (un PID peut être réutilisé)
}

var procPrev struct {
	sync.Mutex
	at   time.Time
	cpu  map[int]time.Duration
	strt map[int]int64
}

func resetProcessSamples() {
	procPrev.Lock()
	procPrev.cpu = nil
	procPrev.Unlock()
}

const maxProcesses = 1500

func processSnapshot() []procInfo {
	raw := listProcesses()
	now := time.Now()
	procPrev.Lock()
	defer procPrev.Unlock()
	elapsed := now.Sub(procPrev.at).Seconds() * float64(runtime.NumCPU())
	out := make([]procInfo, 0, len(raw))
	cpu := make(map[int]time.Duration, len(raw))
	strt := make(map[int]int64, len(raw))
	for _, p := range raw {
		pi := p.procInfo
		pi.CPU = -1
		if prev, ok := procPrev.cpu[p.PID]; ok && procPrev.strt[p.PID] == p.start && elapsed > 0 && p.cpuTime >= prev {
			pi.CPU = float64(int((p.cpuTime-prev).Seconds()/elapsed*1000+0.5)) / 10
			if pi.CPU > 100 {
				pi.CPU = 100
			}
		}
		cpu[p.PID], strt[p.PID] = p.cpuTime, p.start
		out = append(out, pi)
	}
	procPrev.at, procPrev.cpu, procPrev.strt = now, cpu, strt
	sort.Slice(out, func(i, j int) bool { return out[i].Mem > out[j].Mem })
	if len(out) > maxProcesses {
		out = out[:maxProcesses]
	}
	return out
}
