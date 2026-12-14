// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// listProcesses : ps (temps CPU cumulé au format [[jj-]hh:]mm:ss.cc)
func listProcesses() []procRaw {
	out := cmdOut(10*time.Second, "ps", "-axo", "pid=,rss=,time=,lstart=,user=,comm=")
	var list []procRaw
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) < 10 {
			continue
		}
		pid, err := strconv.Atoi(f[0])
		if err != nil {
			continue
		}
		rss, _ := strconv.ParseUint(f[1], 10, 64)
		start := int64(0)
		if t, err := time.Parse("Mon Jan 2 15:04:05 2006", strings.Join(f[3:8], " ")); err == nil {
			start = t.Unix()
		}
		list = append(list, procRaw{procInfo: procInfo{PID: pid, Name: filepath.Base(strings.Join(f[9:], " ")), User: f[8], Mem: rss * 1024},
			cpuTime: psTime(f[2]), start: start})
	}
	return list
}

func psTime(s string) time.Duration {
	days := 0
	if i := strings.IndexByte(s, '-'); i > 0 {
		days, _ = strconv.Atoi(s[:i])
		s = s[i+1:]
	}
	parts := strings.Split(s, ":")
	var sec float64
	for _, p := range parts {
		v, _ := strconv.ParseFloat(p, 64)
		sec = sec*60 + v
	}
	return time.Duration((float64(days)*86400 + sec) * float64(time.Second))
}
