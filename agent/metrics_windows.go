// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"fmt"
	"strings"
	"sync"
	"syscall"
	"time"
	"unsafe"
)

var (
	procGetSystemTimes       = kernel32.NewProc("GetSystemTimes")
	procGlobalMemoryStatusEx = kernel32.NewProc("GlobalMemoryStatusEx")
	procGetLogicalDrives     = kernel32.NewProc("GetLogicalDrives")
	procGetDriveTypeW        = kernel32.NewProc("GetDriveTypeW")
	procGetDiskFreeSpaceExW  = kernel32.NewProc("GetDiskFreeSpaceExW")
	procGetTickCount64       = kernel32.NewProc("GetTickCount64")
)

func unsafePointer[T any](p *T) unsafe.Pointer { return unsafe.Pointer(p) }

func ft(f syscall.Filetime) uint64 { return uint64(f.HighDateTime)<<32 | uint64(f.LowDateTime) }

func systemTimes() (idle, total uint64, ok bool) {
	var i, k, u syscall.Filetime
	r, _, _ := procGetSystemTimes.Call(uintptr(unsafe.Pointer(&i)), uintptr(unsafe.Pointer(&k)), uintptr(unsafe.Pointer(&u)))
	if r == 0 {
		return 0, 0, false
	}
	return ft(i), ft(k) + ft(u), true // le temps noyau inclut le temps inactif
}

var cpuPrev struct {
	sync.Mutex
	idle, total uint64
}

func cpuPercent() float64 {
	cpuPrev.Lock()
	defer cpuPrev.Unlock()
	if cpuPrev.total == 0 {
		cpuPrev.idle, cpuPrev.total, _ = systemTimes()
		time.Sleep(500 * time.Millisecond)
	}
	idle, total, ok := systemTimes()
	if !ok {
		return -1
	}
	di, dt := idle-cpuPrev.idle, total-cpuPrev.total
	cpuPrev.idle, cpuPrev.total = idle, total
	if dt == 0 {
		return -1
	}
	return 100 * float64(dt-di) / float64(dt)
}

type memoryStatusEx struct {
	Length               uint32
	MemoryLoad           uint32
	TotalPhys            uint64
	AvailPhys            uint64
	TotalPageFile        uint64
	AvailPageFile        uint64
	TotalVirtual         uint64
	AvailVirtual         uint64
	AvailExtendedVirtual uint64
}

func memStatus() (memoryStatusEx, bool) {
	var m memoryStatusEx
	m.Length = uint32(unsafe.Sizeof(m))
	r, _, _ := procGlobalMemoryStatusEx.Call(uintptr(unsafe.Pointer(&m)))
	return m, r != 0
}

func memBytes() (uint64, uint64, bool) {
	m, ok := memStatus()
	if !ok || m.TotalPhys == 0 {
		return 0, 0, false
	}
	return m.TotalPhys - m.AvailPhys, m.TotalPhys, true
}

func volumesUsage() []Volume {
	var out []Volume
	for _, d := range fixedDrives() {
		if size, free, ok := diskSpace(d); ok && size > 0 {
			out = append(out, Volume{Mount: strings.TrimSuffix(d, `\`), Size: size, Free: free})
		}
	}
	return out
}

var (
	iphlpapi       = syscall.NewLazyDLL("iphlpapi.dll")
	procGetIfTable = iphlpapi.NewProc("GetIfTable")
)

// netCounters : compteurs 32 bits de GetIfTable (MIB_IFROW = 860 octets).
// Windows expose plusieurs pseudo-interfaces (filtres) par carte : on garde, par adresse MAC,
// celle qui a le plus de trafic.
func netCounters() (map[string][2]uint64, bool) {
	var size uint32
	procGetIfTable.Call(0, uintptr(unsafe.Pointer(&size)), 0)
	if size == 0 || size > 16<<20 {
		return nil, true
	}
	buf := make([]byte, size)
	if r, _, _ := procGetIfTable.Call(uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&size)), 0); r != 0 {
		return nil, true
	}
	le := func(b []byte) uint32 { return uint32(b[0]) | uint32(b[1])<<8 | uint32(b[2])<<16 | uint32(b[3])<<24 }
	n := int(le(buf[0:4]))
	out := map[string][2]uint64{}
	for i := 0; i < n; i++ {
		off := 4 + i*860
		if off+860 > len(buf) {
			break
		}
		row := buf[off : off+860]
		typ, plen, oper := le(row[516:]), le(row[528:]), le(row[544:])
		if typ == 24 || plen == 0 || plen > 8 || oper < 4 { // boucle locale, sans MAC, déconnectée
			continue
		}
		mac := fmt.Sprintf("%x", row[532:532+plen])
		if mac == "000000000000" {
			continue
		}
		in, outb := uint64(le(row[552:])), uint64(le(row[576:]))
		if prev, ok := out[mac]; !ok || in+outb > prev[0]+prev[1] {
			out[mac] = [2]uint64{in, outb}
		}
	}
	if len(out) == 0 {
		return nil, true
	}
	return out, true
}

func memPercent() float64 {
	m, ok := memStatus()
	if !ok || m.TotalPhys == 0 {
		return -1
	}
	return 100 * float64(m.TotalPhys-m.AvailPhys) / float64(m.TotalPhys)
}

// fixedDrives : lecteurs locaux fixes (C:\, D:\…)
func fixedDrives() []string {
	mask, _, _ := procGetLogicalDrives.Call()
	var out []string
	for i := 0; i < 26; i++ {
		if mask&(1<<uint(i)) == 0 {
			continue
		}
		root := string(rune('A'+i)) + `:\`
		p, _ := syscall.UTF16PtrFromString(root)
		if t, _, _ := procGetDriveTypeW.Call(uintptr(unsafe.Pointer(p))); t == 3 { // DRIVE_FIXED
			out = append(out, root)
		}
	}
	return out
}

func diskSpace(root string) (size, free uint64, ok bool) {
	p, _ := syscall.UTF16PtrFromString(root)
	var avail, total, totalFree uint64
	r, _, _ := procGetDiskFreeSpaceExW.Call(uintptr(unsafe.Pointer(p)), uintptr(unsafe.Pointer(&avail)),
		uintptr(unsafe.Pointer(&total)), uintptr(unsafe.Pointer(&totalFree)))
	return total, totalFree, r != 0
}

func diskMaxPercent() float64 {
	max := -1.0
	for _, d := range fixedDrives() {
		size, free, ok := diskSpace(d)
		if ok && size > 0 {
			if v := 100 * float64(size-free) / float64(size); v > max {
				max = v
			}
		}
	}
	return max
}

func uptimeSeconds() int64 {
	r, _, _ := procGetTickCount64.Call()
	return int64(r / 1000)
}

func loggedUser() string {
	out := cmdOut(30*time.Second, powershellExe(), "-NoProfile", "-NonInteractive", "-Command",
		"(Get-CimInstance Win32_ComputerSystem).UserName; Get-Process explorer -IncludeUserName -EA 0 | Select -Expand UserName")
	seen := map[string]bool{}
	var users []string
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimSpace(l)
		if l != "" && !seen[strings.ToLower(l)] {
			seen[strings.ToLower(l)] = true
			users = append(users, l)
		}
	}
	return strings.Join(users, ", ")
}

func machineID() string {
	return regValues(`HKLM\SOFTWARE\Microsoft\Cryptography`)["MachineGuid"]
}

var osCache struct {
	sync.Mutex
	name, ver string
}

func osInfo() (string, string) {
	osCache.Lock()
	defer osCache.Unlock()
	if osCache.name == "" {
		v := regValues(`HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion`)
		name := v["ProductName"]
		build := v["CurrentBuildNumber"]
		if n := atoi(build); n >= 22000 {
			name = strings.Replace(name, "Windows 10", "Windows 11", 1)
		}
		ubr := ""
		if u := v["UBR"]; strings.HasPrefix(u, "0x") {
			ubr = "." + itoa(hexToInt(u))
		}
		osCache.name = strings.TrimSpace(name + " " + v["DisplayVersion"])
		osCache.ver = "10.0." + build + ubr
		if osCache.name == "" {
			osCache.name = "Windows"
		}
	}
	return osCache.name, osCache.ver
}

// platformHardwareUUID : UUID SMBIOS de la carte mère (propre à chaque machine, même clonée)
func platformHardwareUUID() string {
	r := runCmd(plainCommand(powershellExe(), "-NoProfile", "-NonInteractive", "-Command",
		"(Get-CimInstance Win32_ComputerSystemProduct).UUID"), 60*time.Second)
	if u := strings.TrimSpace(r.Output); validHardwareUUID(u) {
		return u
	}
	// repli : wmic (anciens Windows)
	r = runCmd(plainCommand("wmic", "csproduct", "get", "uuid"), 60*time.Second)
	for _, l := range strings.Split(r.Output, "\n") {
		if l = strings.TrimSpace(l); validHardwareUUID(l) {
			return l
		}
	}
	return ""
}
