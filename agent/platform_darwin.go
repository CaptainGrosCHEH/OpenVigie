// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"
)

func platformName() string        { return "macos" }
func configDir() string           { return "/Library/Application Support/OpenVigie" }
func installedBinaryPath() string { return "/usr/local/bin/vigie-agent" }

// ---- service launchd -----------------------------------------------------------

const (
	launchdLabel = "fr.openvigie.agent"
	plistPath    = "/Library/LaunchDaemons/" + launchdLabel + ".plist"
)

func serviceInstall(bin string) error {
	plist := fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>`+launchdLabel+`</string>
  <key>ProgramArguments</key><array><string>%s</string><string>run</string></array>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>ThrottleInterval</key><integer>10</integer>
  <key>StandardOutPath</key><string>/dev/null</string>
  <key>StandardErrorPath</key><string>/dev/null</string>
</dict>
</plist>
`, bin)
	_ = exec.Command("launchctl", "unload", plistPath).Run()
	if err := os.WriteFile(plistPath, []byte(plist), 0o644); err != nil {
		return err
	}
	if out, err := exec.Command("launchctl", "load", "-w", plistPath).CombinedOutput(); err != nil {
		return fmt.Errorf("launchctl load : %s", out)
	}
	return nil
}

func serviceStop() { _ = exec.Command("launchctl", "unload", plistPath).Run() }

func serviceUninstall() error {
	_ = exec.Command("launchctl", "unload", "-w", plistPath).Run()
	_ = os.Remove(plistPath)
	return os.Remove(installedBinaryPath())
}

func serviceRunning(name string) bool {
	out, err := exec.Command("launchctl", "print", "system/"+name).CombinedOutput()
	return err == nil && strings.Contains(string(out), "state = running")
}

// ---- identité / système ----------------------------------------------------------

func machineID() string {
	out := cmdOut(10*time.Second, "ioreg", "-rd1", "-c", "IOPlatformExpertDevice")
	if m := regexp.MustCompile(`"IOPlatformUUID" = "([^"]+)"`).FindStringSubmatch(out); m != nil {
		return m[1]
	}
	return ""
}

var osCache struct{ name, ver string }

func osInfo() (string, string) {
	if osCache.name == "" {
		osCache.name = strings.TrimSpace(cmdOut(5*time.Second, "sw_vers", "-productName") + " " + cmdOut(5*time.Second, "sw_vers", "-productVersion"))
		osCache.ver = cmdOut(5*time.Second, "sw_vers", "-buildVersion")
	}
	return osCache.name, osCache.ver
}

func sysctl(name string) string { return cmdOut(5*time.Second, "sysctl", "-n", name) }

func uptimeSeconds() int64 {
	m := regexp.MustCompile(`sec = (\d+)`).FindStringSubmatch(sysctl("kern.boottime"))
	if m == nil {
		return 0
	}
	t, _ := strconv.ParseInt(m[1], 10, 64)
	return time.Now().Unix() - t
}

func loggedUser() string {
	u := cmdOut(5*time.Second, "stat", "-f", "%Su", "/dev/console")
	if u == "root" {
		return ""
	}
	return u
}

// ---- métriques ------------------------------------------------------------------------

func cpuPercent() float64 {
	out := cmdOut(10*time.Second, "top", "-l", "2", "-n", "0", "-s", "1")
	ms := regexp.MustCompile(`([\d.]+)% idle`).FindAllStringSubmatch(out, -1)
	if len(ms) == 0 {
		return -1
	}
	idle, _ := strconv.ParseFloat(ms[len(ms)-1][1], 64)
	return 100 - idle
}

func memPercent() float64 {
	used, total, ok := memBytes()
	if !ok {
		return -1
	}
	return 100 * float64(used) / float64(total)
}

func memBytes() (uint64, uint64, bool) {
	total, _ := strconv.ParseFloat(sysctl("hw.memsize"), 64)
	out := cmdOut(5*time.Second, "vm_stat")
	if total == 0 || out == "" {
		return 0, 0, false
	}
	page := 4096.0
	if m := regexp.MustCompile(`page size of (\d+) bytes`).FindStringSubmatch(out); m != nil {
		page, _ = strconv.ParseFloat(m[1], 64)
	}
	kv := parseKV(out, ":")
	get := func(k string) float64 {
		v, _ := strconv.ParseFloat(strings.TrimSuffix(kv[k], "."), 64)
		return v
	}
	used := (get("Pages active") + get("Pages wired down") + get("Pages occupied by compressor")) * page
	return uint64(used), uint64(total), true
}

func volumesUsage() []Volume {
	var out []Volume
	for _, p := range []string{"/", "/System/Volumes/Data"} {
		if size, free, ok := statfs(p); ok && size > 0 {
			out = append(out, Volume{Mount: p, FS: "apfs", Size: size, Free: free})
		}
	}
	return out
}

// netCounters : interfaces en* via « netstat -ibn » (lignes <Link#n>)
func netCounters() (map[string][2]uint64, bool) {
	out := cmdOut(5*time.Second, "netstat", "-ibn")
	m := map[string][2]uint64{}
	for _, l := range strings.Split(out, "\n") {
		f := strings.Fields(l)
		if len(f) < 10 || !strings.HasPrefix(f[0], "en") || !strings.HasPrefix(f[2], "<Link#") {
			continue
		}
		rx, _ := strconv.ParseUint(f[len(f)-5], 10, 64)
		tx, _ := strconv.ParseUint(f[len(f)-2], 10, 64)
		m[strings.TrimSuffix(f[0], "*")] = [2]uint64{rx, tx}
	}
	if len(m) == 0 {
		return nil, false
	}
	return m, false
}

func statfs(path string) (size, free uint64, ok bool) {
	var s syscall.Statfs_t
	if syscall.Statfs(path, &s) != nil {
		return 0, 0, false
	}
	return s.Blocks * uint64(s.Bsize), s.Bavail * uint64(s.Bsize), true
}

func diskMaxPercent() float64 {
	max := -1.0
	for _, p := range []string{"/", "/System/Volumes/Data"} {
		size, free, ok := statfs(p)
		if ok && size > 0 {
			if v := 100 * float64(size-free) / float64(size); v > max {
				max = v
			}
		}
	}
	return max
}

// ---- inventaire --------------------------------------------------------------------------

func spItems(data map[string]json.RawMessage, key string) []map[string]any {
	var items []map[string]any
	_ = json.Unmarshal(data[key], &items)
	return items
}

func str(m map[string]any, k string) string {
	if v, ok := m[k]; ok {
		switch t := v.(type) {
		case string:
			return t
		case float64:
			return strconv.FormatFloat(t, 'f', -1, 64)
		}
	}
	return ""
}

func collectPlatformInventory(inv map[string]any) {
	raw := runCmdData(plainCommand("system_profiler", "-json", "-detailLevel", "mini", "SPHardwareDataType",
		"SPSoftwareDataType", "SPStorageDataType", "SPDisplaysDataType", "SPMemoryDataType", "SPPrintersDataType"), 2*time.Minute).Output
	data := map[string]json.RawMessage{}
	_ = json.Unmarshal([]byte(raw[strings.Index(raw+"{", "{"):]), &data)

	hw := map[string]any{}
	if l := spItems(data, "SPHardwareDataType"); len(l) > 0 {
		hw = l[0]
	}
	inv["system"] = map[string]any{"manufacturer": "Apple", "model": strings.TrimSpace(str(hw, "machine_name") + " (" + str(hw, "machine_model") + ")"),
		"serial": str(hw, "serial_number"), "uuid": str(hw, "platform_UUID"), "chassis": macChassis(str(hw, "machine_name"))}
	inv["bios"] = map[string]any{"vendor": "Apple", "version": str(hw, "boot_rom_version")}

	cpuName := sysctl("machdep.cpu.brand_string")
	if cpuName == "" {
		cpuName = str(hw, "chip_type")
	}
	cores, _ := strconv.Atoi(sysctl("hw.physicalcpu"))
	threads, _ := strconv.Atoi(sysctl("hw.logicalcpu"))
	inv["cpu"] = map[string]any{"name": cpuName, "cores": cores, "threads": threads}

	total, _ := strconv.ParseUint(sysctl("hw.memsize"), 10, 64)
	var mods []map[string]any
	for _, m := range spItems(data, "SPMemoryDataType") {
		if sub, ok := m["_items"].([]any); ok {
			for _, x := range sub {
				if d, ok := x.(map[string]any); ok {
					mods = append(mods, map[string]any{"slot": str(d, "_name"), "size": parseMacSize(str(d, "dimm_size")),
						"speed": str(d, "dimm_speed"), "manufacturer": str(d, "dimm_manufacturer"), "part": str(d, "dimm_part_number")})
				}
			}
		} else if s := str(m, "SPMemoryDataType"); s != "" {
			mods = append(mods, map[string]any{"slot": "Mémoire unifiée", "size": parseMacSize(s), "manufacturer": str(m, "dimm_manufacturer"), "type": str(m, "dimm_type")})
		}
	}
	inv["memory"] = map[string]any{"total": total, "modules": mods}

	var vols, disks []map[string]any
	seenDisk := map[string]bool{}
	for _, v := range spItems(data, "SPStorageDataType") {
		size, _ := v["size_in_bytes"].(float64)
		free, _ := v["free_space_in_bytes"].(float64)
		vols = append(vols, map[string]any{"mount": str(v, "mount_point"), "fs": str(v, "file_system"), "size": uint64(size),
			"free": uint64(free), "label": str(v, "_name")})
		if pd, ok := v["physical_drive"].(map[string]any); ok && !seenDisk[str(pd, "device_name")] {
			seenDisk[str(pd, "device_name")] = true
			disks = append(disks, map[string]any{"name": str(pd, "device_name"), "model": str(pd, "media_name"),
				"type": strings.ToUpper(str(pd, "medium_type")) + " " + str(pd, "protocol"), "health": str(pd, "smart_status"), "size": uint64(size)})
		}
	}
	inv["volumes"], inv["disks"] = vols, disks

	var gpus []string
	var monitors []map[string]any
	for _, g := range spItems(data, "SPDisplaysDataType") {
		gpus = append(gpus, str(g, "sppci_model"))
		if ds, ok := g["spdisplays_ndrvs"].([]any); ok {
			for _, x := range ds {
				if d, ok := x.(map[string]any); ok {
					monitors = append(monitors, map[string]any{"model": str(d, "_name"), "serial": str(d, "_spdisplays_display-serial-number")})
				}
			}
		}
	}
	inv["gpu"], inv["monitors"] = gpus, monitors

	var printers []string
	for _, p := range spItems(data, "SPPrintersDataType") {
		printers = append(printers, str(p, "_name"))
	}
	inv["printers"] = printers

	name, build := osInfo()
	sw := map[string]any{}
	if l := spItems(data, "SPSoftwareDataType"); len(l) > 0 {
		sw = l[0]
	}
	inv["os"] = map[string]any{"name": name, "version": cmdOut(5*time.Second, "sw_vers", "-productVersion"), "build": build, "kernel": str(sw, "kernel_version")}

	if ad := parseKV(cmdOut(10*time.Second, "dsconfigad", "-show"), "="); ad["Active Directory Domain"] != "" {
		inv["domain"] = ad["Active Directory Domain"]
	}
	inv["security"] = map[string]any{
		"FileVault":  cmdOut(10*time.Second, "fdesetup", "status"),
		"Pare-feu":   cmdOut(5*time.Second, "/usr/libexec/ApplicationFirewall/socketfilterfw", "--getglobalstate"),
		"SIP":        cmdOut(5*time.Second, "csrutil", "status"),
		"Gatekeeper": cmdOut(5*time.Second, "spctl", "--status"),
	}
}

func macChassis(name string) string {
	if strings.Contains(name, "Book") {
		return "Portable"
	}
	return "Bureau"
}

func parseMacSize(s string) uint64 {
	f := strings.Fields(s)
	if len(f) < 2 {
		return 0
	}
	n, _ := strconv.ParseFloat(strings.ReplaceAll(f[0], ",", "."), 64)
	switch strings.ToUpper(f[1]) {
	case "MB":
		return uint64(n * (1 << 20))
	case "GB":
		return uint64(n * (1 << 30))
	case "TB":
		return uint64(n * (1 << 40))
	}
	return uint64(n)
}

func installedSoftware() []Software {
	raw := runCmdData(plainCommand("system_profiler", "-json", "-detailLevel", "mini", "SPApplicationsDataType"), 3*time.Minute).Output
	data := map[string]json.RawMessage{}
	_ = json.Unmarshal([]byte(raw[strings.Index(raw+"{", "{"):]), &data)
	var out []Software
	for _, a := range spItems(data, "SPApplicationsDataType") {
		path := str(a, "path")
		if strings.HasPrefix(path, "/System/") || strings.Contains(path, "/Library/Apple/") {
			continue
		}
		pub := str(a, "obtained_from")
		if signed, ok := a["signed_by"].([]any); ok && len(signed) > 0 {
			if s, ok := signed[0].(string); ok {
				pub = strings.TrimPrefix(s, "Developer ID Application: ")
			}
		}
		out = append(out, Software{Name: str(a, "_name"), Version: str(a, "version"), Publisher: pub})
	}
	if brew := firstExisting("/opt/homebrew/bin/brew", "/usr/local/bin/brew"); brew != "" {
		owner := cmdOut(5*time.Second, "stat", "-f", "%Su", brew)
		if owner != "" && owner != "root" {
			for _, l := range strings.Split(cmdOut(60*time.Second, "sudo", "-u", owner, brew, "list", "--versions"), "\n") {
				if f := strings.Fields(l); len(f) >= 2 {
					out = append(out, Software{Name: f[0] + " (brew)", Version: f[len(f)-1]})
				}
			}
		}
	}
	return out
}

func firstExisting(paths ...string) string {
	for _, p := range paths {
		if _, err := os.Stat(p); err == nil {
			return p
		}
	}
	return ""
}

// ---- RustDesk -----------------------------------------------------------------------------

func rustdeskPath() string {
	return firstExisting("/Applications/RustDesk.app/Contents/MacOS/RustDesk", "/Applications/RustDesk.app/Contents/MacOS/rustdesk")
}

func rustdeskRestartService() {
	_ = exec.Command("launchctl", "kickstart", "-k", "system/com.carriez.RustDesk_service").Run()
}

// uninstallCommandFor : supprime les applications /Applications/*.app correspondantes
func uninstallCommandFor(name string, exact bool) (string, error) {
	ln := strings.ToLower(strings.TrimSpace(strings.TrimSuffix(name, " (brew)")))
	entries, _ := os.ReadDir("/Applications")
	var cmds []string
	for _, e := range entries {
		n := strings.ToLower(strings.TrimSuffix(e.Name(), ".app"))
		if ln != "" && strings.HasSuffix(e.Name(), ".app") && (n == ln || (!exact && strings.Contains(n, ln))) {
			cmds = append(cmds, `rm -rf "/Applications/`+e.Name()+`"`)
		}
	}
	if len(cmds) == 0 {
		return "", errNotFound(name)
	}
	return strings.Join(cmds, " && "), nil
}

func rustdeskConfigFiles() []string {
	return []string{"/var/root/Library/Preferences/com.carriez.RustDesk/RustDesk.toml", "/Users/*/Library/Preferences/com.carriez.RustDesk/RustDesk.toml"}
}

// platformHardwareUUID : IOPlatformUUID, propre à chaque Mac
func platformHardwareUUID() string { return machineID() }
