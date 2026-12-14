// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Processus Windows par l'API système (Toolhelp32, GetProcessTimes, K32GetProcessMemoryInfo) :
// pas de PowerShell ni de WMI, quelques millisecondes par relevé.

import (
	"syscall"
	"time"
	"unsafe"
)

const (
	th32csSnapProcess              = 0x2
	processQueryLimitedInformation = 0x1000
	processVMRead                  = 0x0010
)

var procGetProcessMemoryInfo = syscall.NewLazyDLL("kernel32.dll").NewProc("K32GetProcessMemoryInfo")

type processMemoryCounters struct {
	cb                         uint32
	PageFaultCount             uint32
	PeakWorkingSetSize         uintptr
	WorkingSetSize             uintptr
	QuotaPeakPagedPoolUsage    uintptr
	QuotaPagedPoolUsage        uintptr
	QuotaPeakNonPagedPoolUsage uintptr
	QuotaNonPagedPoolUsage     uintptr
	PagefileUsage              uintptr
	PeakPagefileUsage          uintptr
}

var sidNames = map[string]string{}

func listProcesses() []procRaw {
	snap, err := syscall.CreateToolhelp32Snapshot(th32csSnapProcess, 0)
	if err != nil {
		return nil
	}
	defer syscall.CloseHandle(snap)
	var e syscall.ProcessEntry32
	e.Size = uint32(unsafe.Sizeof(e))
	var out []procRaw
	for err = syscall.Process32First(snap, &e); err == nil; err = syscall.Process32Next(snap, &e) {
		p := procRaw{procInfo: procInfo{PID: int(e.ProcessID), Name: syscall.UTF16ToString(e.ExeFile[:]), Thr: int(e.Threads)}}
		if e.ProcessID == 0 { // processus inactif du système
			continue
		}
		h, herr := syscall.OpenProcess(processQueryLimitedInformation, false, e.ProcessID)
		if herr != nil {
			h, herr = syscall.OpenProcess(processQueryLimitedInformation|processVMRead, false, e.ProcessID)
		}
		if herr == nil {
			var c, x, k, u syscall.Filetime
			if syscall.GetProcessTimes(h, &c, &x, &k, &u) == nil {
				p.cpuTime = time.Duration((filetime64(k)+filetime64(u))*100) * time.Nanosecond
				p.start = int64(filetime64(c))
			}
			var m processMemoryCounters
			m.cb = uint32(unsafe.Sizeof(m))
			if r, _, _ := procGetProcessMemoryInfo.Call(uintptr(h), uintptr(unsafe.Pointer(&m)), uintptr(m.cb)); r != 0 {
				p.Mem = uint64(m.WorkingSetSize)
			}
			p.User = processUser(h)
			syscall.CloseHandle(h)
		}
		out = append(out, p)
	}
	return out
}

func filetime64(f syscall.Filetime) uint64 { return uint64(f.HighDateTime)<<32 | uint64(f.LowDateTime) }

// processUser : compte propriétaire (DOMAINE\nom), mis en cache par SID
func processUser(h syscall.Handle) string {
	var tok syscall.Token
	if syscall.OpenProcessToken(h, syscall.TOKEN_QUERY, &tok) != nil {
		return ""
	}
	defer tok.Close()
	tu, err := tok.GetTokenUser()
	if err != nil {
		return ""
	}
	sid, err := tu.User.Sid.String()
	if err != nil {
		return ""
	}
	if n, ok := sidNames[sid]; ok {
		return n
	}
	n := sid
	if acc, dom, _, err := tu.User.Sid.LookupAccount(""); err == nil {
		n = acc
		if dom != "" && dom != "NT AUTHORITY" && dom != "AUTORITE NT" {
			n = dom + `\` + acc
		}
	}
	sidNames[sid] = n
	return n
}
