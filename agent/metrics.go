// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"sync"
	"time"
)

// Volume : occupation d'un volume local
type Volume struct {
	Mount string `json:"mount"`
	FS    string `json:"fs,omitempty"`
	Size  uint64 `json:"size"`
	Free  uint64 `json:"free"`
}

var netPrev struct {
	sync.Mutex
	at       time.Time
	counters map[string][2]uint64
}

// netRates : débit réseau moyen (octets/s) depuis le dernier appel, toutes interfaces physiques
func netRates() (rx, tx float64, ok bool) {
	netPrev.Lock()
	defer netPrev.Unlock()
	cur, wrap32 := netCounters()
	if cur == nil {
		return 0, 0, false
	}
	now := time.Now()
	if netPrev.counters == nil {
		netPrev.counters, netPrev.at = cur, now
		time.Sleep(time.Second)
		cur, _ = netCounters()
		now = time.Now()
	}
	secs := now.Sub(netPrev.at).Seconds()
	if secs <= 0 {
		return 0, 0, false
	}
	var drx, dtx uint64
	for k, c := range cur {
		p, seen := netPrev.counters[k]
		if !seen {
			continue
		}
		drx += delta(c[0], p[0], wrap32)
		dtx += delta(c[1], p[1], wrap32)
	}
	netPrev.counters, netPrev.at = cur, now
	return float64(drx) / secs, float64(dtx) / secs, true
}

func delta(cur, prev uint64, wrap32 bool) uint64 {
	if wrap32 {
		return uint64(uint32(cur) - uint32(prev))
	}
	if cur < prev { // compteur remis à zéro
		return 0
	}
	return cur - prev
}

// heartbeatMetrics : mesures envoyées à chaque contact
func heartbeatMetrics() map[string]any {
	m := map[string]any{
		"cpu":  metric(cpuPercent()),
		"mem":  metric(memPercent()),
		"disk": metric(diskMaxPercent()),
	}
	if used, total, ok := memBytes(); ok {
		m["mem_used"], m["mem_total"] = used, total
	}
	if rx, tx, ok := netRates(); ok {
		m["net_rx"], m["net_tx"] = int64(rx), int64(tx)
	}
	m["volumes"] = volumesUsage()
	return m
}
