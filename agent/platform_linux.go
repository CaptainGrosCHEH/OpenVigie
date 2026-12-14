// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"bufio"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

func platformName() string        { return "linux" }
func configDir() string           { return "/etc/openvigie" }
func installedBinaryPath() string { return "/usr/local/bin/vigie-agent" }

// ---- service systemd ---------------------------------------------------------

const (
	serviceName = "openvigie-agent"
	unitPath    = "/etc/systemd/system/" + serviceName + ".service"
)

func serviceInstall(bin string) error {
	if _, err := exec.LookPath("systemctl"); err != nil {
		return fmt.Errorf("systemd introuvable : lancez « %s run » via votre système d'init", bin)
	}
	unit := fmt.Sprintf(`[Unit]
Description=OpenVigie agent
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=%s run
Restart=always
RestartSec=10
KillMode=process

[Install]
WantedBy=multi-user.target
`, bin)
	if err := os.WriteFile(unitPath, []byte(unit), 0o644); err != nil {
		return err
	}
	for _, args := range [][]string{{"daemon-reload"}, {"enable", serviceName}, {"restart", serviceName}} {
		if out, err := exec.Command("systemctl", args...).CombinedOutput(); err != nil {
			return fmt.Errorf("systemctl %s : %s", strings.Join(args, " "), out)
		}
	}
	return nil
}

func serviceStop() { _ = exec.Command("systemctl", "stop", serviceName).Run() }

func serviceUninstall() error {
	_ = exec.Command("systemctl", "disable", "--now", serviceName).Run()
	_ = os.Remove(unitPath)
	_ = exec.Command("systemctl", "daemon-reload").Run()
	return os.Remove(installedBinaryPath())
}

func serviceRunning(name string) bool {
	return exec.Command("systemctl", "is-active", "--quiet", name).Run() == nil
}

// ---- identité / système --------------------------------------------------------

func machineID() string {
	for _, p := range []string{"/etc/machine-id", "/var/lib/dbus/machine-id", "/sys/class/dmi/id/product_uuid"} {
		if v := readTrim(p); v != "" {
			return v
		}
	}
	return ""
}

func osRelease() map[string]string {
	m := map[string]string{}
	for k, v := range parseKV(readTrim("/etc/os-release"), "=") {
		m[k] = strings.Trim(v, `"'`)
	}
	return m
}

func osInfo() (string, string) {
	r := osRelease()
	name := r["PRETTY_NAME"]
	if name == "" {
		name = "Linux"
	}
	return name, readTrim("/proc/sys/kernel/osrelease")
}

func uptimeSeconds() int64 {
	f := strings.Fields(readTrim("/proc/uptime"))
	if len(f) == 0 {
		return 0
	}
	v, _ := strconv.ParseFloat(f[0], 64)
	return int64(v)
}

func loggedUser() string {
	out := cmdOut(5*time.Second, "who")
	seen := map[string]bool{}
	var users []string
	for _, l := range strings.Split(out, "\n") {
		f := strings.Fields(l)
		if len(f) > 0 && !seen[f[0]] {
			seen[f[0]] = true
			users = append(users, f[0])
		}
	}
	return strings.Join(users, ", ")
}

// ---- métriques -------------------------------------------------------------------

var cpuPrev struct {
	sync.Mutex
	idle, total uint64
}

func readCPU() (idle, total uint64) {
	f, err := os.Open("/proc/stat")
	if err != nil {
		return
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	if sc.Scan() {
		fields := strings.Fields(sc.Text())
		for i, v := range fields[1:] {
			n, _ := strconv.ParseUint(v, 10, 64)
			total += n
			if i == 3 || i == 4 { // idle + iowait
				idle += n
			}
		}
	}
	return
}

func cpuPercent() float64 {
	cpuPrev.Lock()
	defer cpuPrev.Unlock()
	if cpuPrev.total == 0 {
		cpuPrev.idle, cpuPrev.total = readCPU()
		time.Sleep(500 * time.Millisecond)
	}
	idle, total := readCPU()
	di, dt := idle-cpuPrev.idle, total-cpuPrev.total
	cpuPrev.idle, cpuPrev.total = idle, total
	if dt == 0 {
		return -1
	}
	return 100 * float64(dt-di) / float64(dt)
}

func meminfo() map[string]uint64 {
	m := map[string]uint64{}
	for k, v := range parseKV(readTrim("/proc/meminfo"), ":") {
		n, _ := strconv.ParseUint(strings.Fields(v + " 0")[0], 10, 64)
		m[k] = n * 1024
	}
	return m
}

func memPercent() float64 {
	m := meminfo()
	if m["MemTotal"] == 0 {
		return -1
	}
	return 100 * float64(m["MemTotal"]-m["MemAvailable"]) / float64(m["MemTotal"])
}

var realFS = map[string]bool{"ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true, "vfat": true,
	"ntfs": true, "ntfs3": true, "fuseblk": true, "zfs": true, "f2fs": true, "exfat": true, "jfs": true, "reiserfs": true}

type mount struct{ dev, path, fs string }

func mounts() []mount {
	var out []mount
	seen := map[string]bool{}
	for _, l := range strings.Split(readTrim("/proc/mounts"), "\n") {
		f := strings.Fields(l)
		if len(f) < 3 || !realFS[f[2]] || seen[f[0]] {
			continue
		}
		if f[2] != "zfs" && !strings.HasPrefix(f[0], "/dev/") {
			continue
		}
		if strings.HasPrefix(f[1], "/snap/") || strings.HasPrefix(f[1], "/var/lib/docker") {
			continue
		}
		seen[f[0]] = true
		out = append(out, mount{f[0], strings.ReplaceAll(f[1], `\040`, " "), f[2]})
	}
	return out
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
	for _, m := range mounts() {
		size, free, ok := statfs(m.path)
		if !ok || size == 0 {
			continue
		}
		if p := 100 * float64(size-free) / float64(size); p > max {
			max = p
		}
	}
	return max
}

// ---- inventaire --------------------------------------------------------------------

var chassisTypes = map[string]string{"3": "Bureau", "4": "Bureau", "6": "Mini-tour", "7": "Tour", "8": "Portable",
	"9": "Portable", "10": "Portable", "13": "Tout-en-un", "14": "Portable", "17": "Serveur", "23": "Serveur",
	"30": "Tablette", "31": "Convertible", "35": "Mini PC", "1": "Autre (VM ?)"}

func collectPlatformInventory(inv map[string]any) {
	dmi := func(n string) string { return readTrim("/sys/class/dmi/id/" + n) }
	inv["system"] = map[string]any{
		"manufacturer": dmi("sys_vendor"), "model": strings.TrimSpace(dmi("product_name") + " " + dmi("product_version")),
		"serial": dmi("product_serial"), "chassis": chassisTypes[dmi("chassis_type")], "uuid": dmi("product_uuid"),
		"board": strings.TrimSpace(dmi("board_vendor") + " " + dmi("board_name")),
	}
	inv["bios"] = map[string]any{"vendor": dmi("bios_vendor"), "version": dmi("bios_version"), "date": dmi("bios_date")}

	// processeur
	cpuinfo := readTrim("/proc/cpuinfo")
	name, threads, cores := "", 0, map[string]bool{}
	phys, core := "", ""
	for _, l := range strings.Split(cpuinfo, "\n") {
		k, v, _ := strings.Cut(l, ":")
		k, v = strings.TrimSpace(k), strings.TrimSpace(v)
		switch k {
		case "model name", "Model", "Hardware":
			if name == "" {
				name = v
			}
		case "processor":
			threads++
		case "physical id":
			phys = v
		case "core id":
			core = v
			cores[phys+"/"+core] = true
		}
	}
	nc := len(cores)
	if nc == 0 {
		nc = threads
	}
	inv["cpu"] = map[string]any{"name": name, "cores": nc, "threads": threads}

	// mémoire
	mem := map[string]any{"total": meminfo()["MemTotal"]}
	if out := cmdOut(20*time.Second, "dmidecode", "-t", "17"); out != "" {
		var mods []map[string]any
		for _, block := range strings.Split(out, "\n\n") {
			if !strings.Contains(block, "Memory Device") {
				continue
			}
			kv := parseKV(block, ":")
			size := parseSize(kv["Size"])
			if size == 0 {
				continue
			}
			mods = append(mods, map[string]any{"slot": kv["Locator"], "size": size,
				"speed":        strings.TrimSuffix(strings.TrimSuffix(kv["Speed"], " MT/s"), " MHz"),
				"manufacturer": kv["Manufacturer"], "part": kv["Part Number"], "type": kv["Type"]})
		}
		mem["modules"] = mods
	}
	inv["memory"] = mem

	// disques physiques
	var disks []map[string]any
	entries, _ := os.ReadDir("/sys/block")
	for _, e := range entries {
		n := e.Name()
		if strings.HasPrefix(n, "loop") || strings.HasPrefix(n, "ram") || strings.HasPrefix(n, "dm-") ||
			strings.HasPrefix(n, "sr") || strings.HasPrefix(n, "zram") || strings.HasPrefix(n, "md") {
			continue
		}
		b := "/sys/block/" + n
		sectors, _ := strconv.ParseUint(readTrim(b+"/size"), 10, 64)
		typ := "HDD"
		if readTrim(b+"/queue/rotational") == "0" {
			typ = "SSD"
		}
		if strings.HasPrefix(n, "nvme") {
			typ = "SSD NVMe"
		}
		if readTrim(b+"/removable") == "1" {
			typ += " amovible"
		}
		serial := readTrim(b + "/device/serial")
		if serial == "" {
			serial = readTrim(b + "/serial")
		}
		disks = append(disks, map[string]any{"name": n, "model": readTrim(b + "/device/model"), "size": sectors * 512,
			"type": typ, "serial": serial})
	}
	inv["disks"] = disks

	var vols []map[string]any
	for _, m := range mounts() {
		size, free, _ := statfs(m.path)
		vols = append(vols, map[string]any{"mount": m.path, "device": m.dev, "fs": m.fs, "size": size, "free": free})
	}
	inv["volumes"] = vols

	// carte graphique
	var gpus []string
	for _, l := range strings.Split(cmdOut(10*time.Second, "lspci"), "\n") {
		if strings.Contains(l, "VGA") || strings.Contains(l, "3D controller") || strings.Contains(l, "Display controller") {
			if _, v, ok := strings.Cut(l, ": "); ok {
				gpus = append(gpus, v)
			}
		}
	}
	inv["gpu"] = gpus

	r := osRelease()
	inv["os"] = map[string]any{"name": r["NAME"], "version": r["VERSION_ID"], "build": readTrim("/proc/sys/kernel/osrelease"),
		"id": r["ID"], "pretty": r["PRETTY_NAME"], "install_date": linuxInstallDate()}

	if out := cmdOut(10*time.Second, "realm", "list"); out != "" {
		inv["domain"] = parseKV(out, ":")["domain-name"]
	}
	var printers []string
	for _, l := range strings.Split(cmdOut(5*time.Second, "lpstat", "-e"), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			printers = append(printers, l)
		}
	}
	inv["printers"] = printers
	sec := map[string]any{}
	if out := cmdOut(5*time.Second, "ufw", "status"); out != "" {
		sec["Pare-feu (ufw)"] = strings.TrimPrefix(strings.Split(out, "\n")[0], "Status: ")
	} else if serviceRunning("firewalld") {
		sec["Pare-feu"] = "firewalld actif"
	}
	if out := cmdOut(5*time.Second, "mokutil", "--sb-state"); out != "" {
		sec["Secure Boot"] = out
	}
	if out := cmdOut(5*time.Second, "lsblk", "-no", "TYPE"); strings.Contains(out, "crypt") {
		sec["Chiffrement disque"] = "LUKS détecté"
	}
	inv["security"] = sec
}

func linuxInstallDate() string {
	for _, p := range []string{"/var/log/installer", "/root/anaconda-ks.cfg", "/etc/machine-id"} {
		if st, err := os.Stat(p); err == nil {
			return st.ModTime().Format("2006-01-02")
		}
	}
	return ""
}

func parseSize(s string) uint64 {
	f := strings.Fields(s)
	if len(f) < 2 {
		return 0
	}
	n, err := strconv.ParseUint(f[0], 10, 64)
	if err != nil {
		return 0
	}
	switch strings.ToUpper(f[1]) {
	case "KB":
		return n << 10
	case "MB":
		return n << 20
	case "GB":
		return n << 30
	case "TB":
		return n << 40
	}
	return n
}

func installedSoftware() []Software {
	var out []Software
	if _, err := exec.LookPath("dpkg-query"); err == nil {
		for _, l := range strings.Split(cmdOut(60*time.Second, "dpkg-query", "-W", "-f=${db:Status-Abbrev}\t${Package}\t${Version}\t${Maintainer}\n"), "\n") {
			f := strings.Split(l, "\t")
			if len(f) >= 4 && strings.HasPrefix(f[0], "ii") {
				out = append(out, Software{Name: f[1], Version: f[2], Publisher: f[3]})
			}
		}
	} else if _, err := exec.LookPath("rpm"); err == nil {
		for _, l := range strings.Split(cmdOut(60*time.Second, "rpm", "-qa", "--qf", "%{NAME}\t%{VERSION}-%{RELEASE}\t%{VENDOR}\n"), "\n") {
			if f := strings.Split(l, "\t"); len(f) >= 3 {
				out = append(out, Software{Name: f[0], Version: f[1], Publisher: f[2]})
			}
		}
	} else if _, err := exec.LookPath("pacman"); err == nil {
		for _, l := range strings.Split(cmdOut(60*time.Second, "pacman", "-Q"), "\n") {
			if f := strings.Fields(l); len(f) >= 2 {
				out = append(out, Software{Name: f[0], Version: f[1]})
			}
		}
	}
	// applications = paquets qui fournissent un lanceur (/usr/share/applications/*.desktop) ; le reste = composants du système
	// … ainsi que les paquets de la même famille (libreoffice-calc → libreoffice, libreoffice-core, libreoffice-l10n-fr…)
	apps := desktopPackages()
	installed := map[string]bool{}
	for _, s := range out {
		installed[s.Name] = true
	}
	families, shared := map[string]bool{}, map[string]int{}
	for a := range apps {
		families[a] = true
		if k := strings.IndexByte(a, '-'); k > 2 {
			shared[a[:k]]++
		}
	}
	for r, n := range shared { // racine installée, ou commune à plusieurs applications
		if installed[r] || n >= 2 {
			families[r] = true
		}
	}
	for i := range out {
		n := out[i].Name
		app := families[n]
		for f := range families {
			if app {
				break
			}
			app = strings.HasPrefix(n, f+"-")
		}
		sys := !app
		out[i].System = &sys
	}
	appFlag := false
	if _, err := exec.LookPath("flatpak"); err == nil {
		for _, l := range strings.Split(cmdOut(30*time.Second, "flatpak", "list", "--app", "--columns=name,version,origin"), "\n") {
			if f := strings.Split(l, "\t"); len(f) >= 2 && f[0] != "" {
				out = append(out, Software{Name: f[0] + " (flatpak)", Version: f[1], System: &appFlag})
			}
		}
	}
	if _, err := exec.LookPath("snap"); err == nil {
		lines := strings.Split(cmdOut(30*time.Second, "snap", "list"), "\n")
		for i, l := range lines {
			if f := strings.Fields(l); i > 0 && len(f) >= 2 {
				// socles et thèmes de snap (core22, snapd, gnome-46-2404, gtk-common-themes…) = composants
				sys := len(f) >= 6 && (strings.Contains(f[5], "base") || strings.Contains(f[5], "snapd")) ||
					strings.HasPrefix(f[0], "core") || f[0] == "snapd" || f[0] == "bare" || strings.HasPrefix(f[0], "gnome-") ||
					strings.HasPrefix(f[0], "kde-") || strings.HasSuffix(f[0], "-themes") || strings.HasPrefix(f[0], "mesa-")
				out = append(out, Software{Name: f[0] + " (snap)", Version: f[1], System: &sys})
			}
		}
	}
	return out
}

// ---- RustDesk ---------------------------------------------------------------------

func rustdeskPath() string {
	for _, p := range []string{"/usr/bin/rustdesk", "/usr/local/bin/rustdesk", "/usr/lib/rustdesk/rustdesk", "/opt/rustdesk/rustdesk"} {
		if _, err := os.Stat(p); err == nil {
			return p
		}
	}
	if p, err := exec.LookPath("rustdesk"); err == nil {
		return p
	}
	return ""
}

func rustdeskRestartService() {
	if serviceRunning("rustdesk") {
		_ = exec.Command("systemctl", "restart", "rustdesk").Run()
	}
}

func memBytes() (uint64, uint64, bool) {
	m := meminfo()
	if m["MemTotal"] == 0 {
		return 0, 0, false
	}
	return m["MemTotal"] - m["MemAvailable"], m["MemTotal"], true
}

func volumesUsage() []Volume {
	var out []Volume
	for _, m := range mounts() {
		if size, free, ok := statfs(m.path); ok && size > 0 {
			out = append(out, Volume{Mount: m.path, FS: m.fs, Size: size, Free: free})
		}
	}
	return out
}

// netCounters : octets reçus/émis par interface physique (/proc/net/dev)
func netCounters() (map[string][2]uint64, bool) {
	all := map[string][2]uint64{}
	phys := map[string][2]uint64{}
	for _, l := range strings.Split(readTrim("/proc/net/dev"), "\n") {
		name, rest, ok := strings.Cut(l, ":")
		if !ok {
			continue
		}
		name = strings.TrimSpace(name)
		f := strings.Fields(rest)
		if name == "lo" || len(f) < 9 {
			continue
		}
		rx, _ := strconv.ParseUint(f[0], 10, 64)
		tx, _ := strconv.ParseUint(f[8], 10, 64)
		all[name] = [2]uint64{rx, tx}
		if _, err := os.Stat("/sys/class/net/" + name + "/device"); err == nil {
			phys[name] = [2]uint64{rx, tx}
		}
	}
	if len(phys) > 0 {
		return phys, false
	}
	if len(all) == 0 {
		return nil, false
	}
	return all, false
}

// uninstallCommandFor : paquets dont le nom est (ou contient) la valeur cherchée
func uninstallCommandFor(name string, exact bool) (string, error) {
	ln := strings.ToLower(strings.TrimSpace(name))
	if strings.HasSuffix(ln, " (flatpak)") || strings.HasSuffix(ln, " (snap)") {
		id := strings.TrimSpace(name[:strings.LastIndex(name, " (")])
		if strings.HasSuffix(ln, "(snap)") {
			return "snap remove " + shellQuote(id), nil
		}
		return "flatpak uninstall -y --noninteractive " + shellQuote(id), nil
	}
	var pkgs []string
	for _, s := range installedSoftware() {
		n := strings.ToLower(s.Name)
		if ln != "" && (n == ln || (!exact && strings.Contains(n, ln))) && !strings.Contains(n, " (") {
			pkgs = append(pkgs, shellQuote(s.Name))
		}
	}
	if len(pkgs) == 0 {
		return "", errNotFound(name)
	}
	list := strings.Join(pkgs, " ")
	return "if command -v apt-get >/dev/null; then DEBIAN_FRONTEND=noninteractive apt-get remove -y " + list +
		"; elif command -v dnf >/dev/null; then dnf remove -y " + list + "; else zypper -n remove " + list + "; fi", nil
}

func rustdeskConfigFiles() []string {
	return []string{"/root/.config/rustdesk/RustDesk.toml", "/home/*/.config/rustdesk/RustDesk.toml"}
}

func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }

// desktopPackages : paquets (dpkg / rpm / pacman) qui installent un lanceur d'application visible
func desktopPackages() map[string]bool {
	files, _ := filepath.Glob("/usr/share/applications/*.desktop")
	var visible []string
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		t := string(b)
		if strings.Contains(t, "\nNoDisplay=true") || strings.Contains(t, "\nHidden=true") || strings.Contains(t, "\nType=Link") {
			continue
		}
		visible = append(visible, f)
	}
	out := map[string]bool{}
	if len(visible) == 0 {
		return out
	}
	var res string
	switch {
	case hasCmd("dpkg-query"):
		res = runCmdData(exec.Command("dpkg-query", append([]string{"-S"}, visible...)...), time.Minute).Output
		for _, l := range strings.Split(res, "\n") {
			if k := strings.Index(l, ": /"); k > 0 && !strings.HasPrefix(l, "diversion") {
				for _, p := range strings.Split(l[:k], ",") {
					p = strings.TrimSpace(p)
					if j := strings.IndexByte(p, ':'); j > 0 { // paquet:arch
						p = p[:j]
					}
					out[p] = true
				}
			}
		}
	case hasCmd("rpm"):
		res = runCmdData(exec.Command("rpm", append([]string{"-qf", "--qf", "%{NAME}\n"}, visible...)...), time.Minute).Output
		for _, l := range strings.Split(res, "\n") {
			if l = strings.TrimSpace(l); l != "" && !strings.Contains(l, " ") {
				out[l] = true
			}
		}
	case hasCmd("pacman"):
		res = runCmdData(exec.Command("pacman", append([]string{"-Qqo"}, visible...)...), time.Minute).Output
		for _, l := range strings.Split(res, "\n") {
			if l = strings.TrimSpace(l); l != "" {
				out[l] = true
			}
		}
	}
	return out
}

func hasCmd(name string) bool { _, err := exec.LookPath(name); return err == nil }

// platformHardwareUUID : UUID SMBIOS (lisible par root)
func platformHardwareUUID() string { return readTrim("/sys/class/dmi/id/product_uuid") }
