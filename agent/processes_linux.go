// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"os"
	"os/user"
	"strconv"
	"strings"
	"time"
)

var uidNames = map[string]string{}

func uidName(uid string) string {
	if n, ok := uidNames[uid]; ok {
		return n
	}
	n := uid
	if u, err := user.LookupId(uid); err == nil {
		n = u.Username
	}
	uidNames[uid] = n
	return n
}

// listProcesses : /proc (temps CPU en ticks de 1/100 s, valeur standard de USER_HZ)
func listProcesses() []procRaw {
	ents, err := os.ReadDir("/proc")
	if err != nil {
		return nil
	}
	page := uint64(os.Getpagesize())
	var out []procRaw
	for _, e := range ents {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		stat, err := os.ReadFile("/proc/" + e.Name() + "/stat")
		if err != nil {
			continue
		}
		s := string(stat)
		l, r := strings.IndexByte(s, '('), strings.LastIndexByte(s, ')')
		if l < 0 || r < l {
			continue
		}
		f := strings.Fields(s[r+1:])
		if len(f) < 22 {
			continue
		}
		ut, _ := strconv.ParseUint(f[11], 10, 64)
		st, _ := strconv.ParseUint(f[12], 10, 64)
		thr, _ := strconv.Atoi(f[17])
		start, _ := strconv.ParseInt(f[19], 10, 64)
		rss, _ := strconv.ParseUint(f[21], 10, 64)
		p := procRaw{procInfo: procInfo{PID: pid, Name: s[l+1 : r], Mem: rss * page, Thr: thr},
			cpuTime: time.Duration(ut+st) * 10 * time.Millisecond, start: start}
		if st, err := os.ReadFile("/proc/" + e.Name() + "/status"); err == nil {
			for _, line := range strings.Split(string(st), "\n") {
				if strings.HasPrefix(line, "Uid:") {
					if uf := strings.Fields(line); len(uf) > 1 {
						p.User = uidName(uf[1])
					}
					break
				}
			}
		}
		out = append(out, p)
	}
	return out
}
