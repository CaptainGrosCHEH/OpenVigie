// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"bytes"
	"encoding/binary"
	"encoding/xml"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode/utf16"
	"unicode/utf8"
)

const createNoWindow = 0x08000000

func platformName() string { return "windows" }

func programData() string {
	if v := os.Getenv("ProgramData"); v != "" {
		return v
	}
	return `C:\ProgramData`
}

func programFiles() string {
	if v := os.Getenv("ProgramW6432"); v != "" {
		return v
	}
	if v := os.Getenv("ProgramFiles"); v != "" {
		return v
	}
	return `C:\Program Files`
}

func system32() string {
	root := os.Getenv("SystemRoot")
	if root == "" {
		root = `C:\Windows`
	}
	return filepath.Join(root, "System32")
}

func configDir() string { return filepath.Join(programData(), "OpenVigie") }
func installedBinaryPath() string {
	return filepath.Join(programFiles(), "OpenVigie", "vigie-agent.exe")
}

func isAdmin() bool {
	f, err := os.Open(`\\.\PHYSICALDRIVE0`)
	if err != nil {
		return false
	}
	f.Close()
	return true
}

// secureDir : accès réservé à SYSTEM et aux administrateurs (le secret de l'agent y est stocké)
func secureDir(dir string) {
	_ = plainCommand(filepath.Join(system32(), "icacls.exe"), dir, "/inheritance:r",
		"/grant:r", "*S-1-5-18:(OI)(CI)F", "/grant:r", "*S-1-5-32-544:(OI)(CI)F").Run()
}

// ---- exécution de commandes -------------------------------------------------------

func hide(c *exec.Cmd) *exec.Cmd {
	if c.SysProcAttr == nil {
		c.SysProcAttr = &syscall.SysProcAttr{}
	}
	c.SysProcAttr.HideWindow = true
	c.SysProcAttr.CreationFlags |= createNoWindow
	return c
}

func cmdExe() string {
	if v := os.Getenv("ComSpec"); v != "" {
		return v
	}
	return filepath.Join(system32(), "cmd.exe")
}

func powershellExe() string {
	return filepath.Join(system32(), `WindowsPowerShell\v1.0\powershell.exe`)
}

// shellCommand : la ligne est transmise telle quelle à cmd.exe (pas de ré-échappement Go)
func shellCommand(cmdline string) *exec.Cmd {
	c := exec.Command(cmdExe())
	c.SysProcAttr = &syscall.SysProcAttr{CmdLine: `/S /C "` + cmdline + `"`}
	return hide(c)
}

func plainCommand(name string, args ...string) *exec.Cmd {
	return hide(exec.Command(name, args...))
}

func scriptCommand(shell, dir, script string) (*exec.Cmd, string, []byte, error) {
	script = strings.ReplaceAll(strings.ReplaceAll(script, "\r\n", "\n"), "\n", "\r\n")
	switch shell {
	case "powershell", "":
		path := filepath.Join(dir, "script.ps1")
		content := "\uFEFF[Console]::OutputEncoding = [System.Text.Encoding]::UTF8\r\n$ProgressPreference = 'SilentlyContinue'\r\n" + script
		c := plainCommand(powershellExe(), "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", path)
		return c, path, []byte(content), nil
	case "cmd":
		path := filepath.Join(dir, "script.cmd")
		content := "@echo off\r\nchcp 65001 >nul\r\n" + script + "\r\n"
		c := exec.Command(cmdExe())
		c.SysProcAttr = &syscall.SysProcAttr{CmdLine: `/D /C "` + path + `"`}
		return hide(c), path, []byte(content), nil
	}
	return nil, "", nil, fmt.Errorf("interpréteur %q non pris en charge sous Windows", shell)
}

func killTree(c *exec.Cmd) {
	if c.Process != nil {
		_ = plainCommand(filepath.Join(system32(), "taskkill.exe"), "/F", "/T", "/PID", strconv.Itoa(c.Process.Pid)).Run()
		_ = c.Process.Kill()
	}
}

func powerCommand(reboot bool) *exec.Cmd {
	flag := "/s"
	if reboot {
		flag = "/r"
	}
	return plainCommand(filepath.Join(system32(), "shutdown.exe"), flag, "/t", "60", "/c", "Intervention planifiee par le service informatique (OpenVigie)")
}

func wingetPath() string {
	m, _ := filepath.Glob(filepath.Join(programFiles(), "WindowsApps", "Microsoft.DesktopAppInstaller_*_8wekyb3d8bbwe", "winget.exe"))
	if len(m) == 0 {
		return "winget"
	}
	sort.Strings(m)
	return m[len(m)-1]
}

var envVarRe = regexp.MustCompile(`%([^%]+)%`)

func expandPath(p string) string {
	return envVarRe.ReplaceAllStringFunc(p, func(s string) string {
		if v, ok := os.LookupEnv(strings.Trim(s, "%")); ok {
			return v
		}
		return s
	})
}

func regExe() string { return filepath.Join(system32(), "reg.exe") }

// registryKeyExists : « HKLM\SOFTWARE\Editeur » ou « HKLM\SOFTWARE\Editeur|NomValeur »
func registryKeyExists(spec string) bool {
	key, value, hasValue := strings.Cut(spec, "|")
	args := []string{"query", strings.TrimSpace(key)}
	if hasValue {
		args = append(args, "/v", strings.TrimSpace(value))
	}
	return runCmd(plainCommand(regExe(), args...), 30*time.Second).Code == 0
}

func regValues(key string) map[string]string {
	out := cmdOut(15*time.Second, regExe(), "query", key)
	m := map[string]string{}
	for _, l := range strings.Split(out, "\n") {
		f := strings.Fields(l)
		if len(f) >= 3 && strings.HasPrefix(f[1], "REG_") {
			m[f[0]] = strings.Join(f[2:], " ")
		}
	}
	return m
}

// ---- service (tâche planifiée SYSTEM) ---------------------------------------------------

const taskName = "OpenVigie Agent"

func taskXML(bin string) []byte {
	x := `<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <RegistrationInfo><Description>Agent OpenVigie (inventaire, supervision, deploiement)</Description></RegistrationInfo>
  <Triggers>
    <BootTrigger><Enabled>true</Enabled></BootTrigger>
    <TimeTrigger>
      <Repetition><Interval>PT5M</Interval><StopAtDurationEnd>false</StopAtDurationEnd></Repetition>
      <StartBoundary>2024-01-01T00:00:00</StartBoundary><Enabled>true</Enabled>
    </TimeTrigger>
  </Triggers>
  <Principals><Principal id="Author"><UserId>S-1-5-18</UserId><RunLevel>HighestAvailable</RunLevel></Principal></Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <AllowHardTerminate>true</AllowHardTerminate>
    <StartWhenAvailable>true</StartWhenAvailable>
    <RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>
    <IdleSettings><StopOnIdleEnd>false</StopOnIdleEnd><RestartOnIdle>false</RestartOnIdle></IdleSettings>
    <AllowStartOnDemand>true</AllowStartOnDemand>
    <Enabled>true</Enabled>
    <Hidden>false</Hidden>
    <RunOnlyIfIdle>false</RunOnlyIfIdle>
    <WakeToRun>false</WakeToRun>
    <ExecutionTimeLimit>PT0S</ExecutionTimeLimit>
    <Priority>7</Priority>
    <RestartOnFailure><Interval>PT1M</Interval><Count>999</Count></RestartOnFailure>
  </Settings>
  <Actions Context="Author"><Exec><Command>"` + xmlEscape(bin) + `"</Command><Arguments>run</Arguments></Exec></Actions>
</Task>
`
	u := utf16.Encode([]rune(x))
	var buf bytes.Buffer
	buf.Write([]byte{0xFF, 0xFE})
	_ = binary.Write(&buf, binary.LittleEndian, u)
	return buf.Bytes()
}

func schtasks(args ...string) cmdResult {
	return runCmd(plainCommand(filepath.Join(system32(), "schtasks.exe"), args...), 60*time.Second)
}

func serviceInstall(bin string) error {
	xmlPath := filepath.Join(configDir(), "task.xml")
	if err := os.WriteFile(xmlPath, taskXML(bin), 0o600); err != nil {
		return err
	}
	defer os.Remove(xmlPath)
	if r := schtasks("/Create", "/TN", taskName, "/XML", xmlPath, "/F"); r.Code != 0 {
		return fmt.Errorf("schtasks /Create : %s", r.Output)
	}
	if r := schtasks("/Run", "/TN", taskName); r.Code != 0 {
		return fmt.Errorf("schtasks /Run : %s", r.Output)
	}
	return nil
}

func serviceStop() {
	schtasks("/End", "/TN", taskName)
	_ = plainCommand(filepath.Join(system32(), "taskkill.exe"), "/F", "/IM", "vigie-agent.exe",
		"/FI", fmt.Sprintf("PID ne %d", os.Getpid())).Run()
	time.Sleep(time.Second)
}

func serviceUninstall() error {
	serviceStop()
	schtasks("/Delete", "/TN", taskName, "/F")
	dir := filepath.Dir(installedBinaryPath())
	if err := os.RemoveAll(dir); err != nil {
		// binaire en cours d'utilisation (désinstallation lancée depuis lui-même) : suppression différée
		c := exec.Command(cmdExe())
		c.SysProcAttr = &syscall.SysProcAttr{CmdLine: `/C "ping -n 4 127.0.0.1 >nul & rmdir /s /q "` + dir + `""`}
		_ = hide(c).Start()
	}
	return nil
}

func serviceRunning(name string) bool {
	out := cmdOut(10*time.Second, filepath.Join(system32(), "sc.exe"), "query", name)
	return strings.Contains(out, "RUNNING")
}

// supervise : le processus lancé par la tâche planifiée relance l'agent s'il s'arrête
// (mise à jour, plantage). Renvoie false dans le processus enfant.
func supervise() bool {
	if ppid := os.Getenv("VIGIE_AGENT_PARENT"); ppid != "" {
		if pid, err := strconv.Atoi(ppid); err == nil {
			go watchParent(uint32(pid))
		}
		return false
	}
	if !singleInstance() {
		return true
	}
	cleanupOldBinary()
	for {
		// toujours le binaire installé (jamais l'ancienne version renommée en .old-…)
		self := installedBinaryPath()
		if _, err := os.Stat(self); err != nil {
			self, _ = os.Executable()
		}
		c := exec.Command(self, "run")
		c.Env = append(os.Environ(), "VIGIE_AGENT_PARENT="+strconv.Itoa(os.Getpid()))
		hide(c)
		start := time.Now()
		err := c.Run()
		code := 0
		if c.ProcessState != nil {
			code = c.ProcessState.ExitCode()
		}
		if code == exitUpdated {
			// le superviseur est lui aussi l'ancienne version : on relance toute la tâche planifiée
			restartTask()
			os.Exit(0)
		}
		_ = err
		if time.Since(start) < time.Minute {
			time.Sleep(30 * time.Second)
		} else {
			time.Sleep(5 * time.Second)
		}
	}
}

var (
	kernel32         = syscall.NewLazyDLL("kernel32.dll")
	procCreateMutexW = kernel32.NewProc("CreateMutexW")
)

func singleInstance() bool {
	name, _ := syscall.UTF16PtrFromString(`Global\OpenVigieSupervisor`)
	h, _, err := procCreateMutexW.Call(0, 0, uintptr(unsafePointer(name)))
	if h == 0 {
		return true
	}
	if errno, ok := err.(syscall.Errno); ok && errno == 183 { // ERROR_ALREADY_EXISTS
		return false
	}
	return true
}

func watchParent(pid uint32) {
	const synchronize = 0x00100000
	h, err := syscall.OpenProcess(synchronize, false, pid)
	if err != nil {
		os.Exit(0)
	}
	_, _ = syscall.WaitForSingleObject(h, syscall.INFINITE)
	os.Exit(0)
}

// ---- RustDesk -----------------------------------------------------------------------------------

func rustdeskPath() string {
	for _, p := range []string{filepath.Join(programFiles(), "RustDesk", "rustdesk.exe"),
		filepath.Join(os.Getenv("ProgramFiles(x86)"), "RustDesk", "rustdesk.exe")} {
		if _, err := os.Stat(p); err == nil {
			return p
		}
	}
	return ""
}

func rustdeskCommand(path string, args ...string) *exec.Cmd { return plainCommand(path, args...) }

func rustdeskRestartService() {
	if strings.Contains(cmdOut(10*time.Second, filepath.Join(system32(), "sc.exe"), "query", "RustDesk"), "SERVICE_NAME") {
		_ = plainCommand(filepath.Join(system32(), "net.exe"), "stop", "RustDesk").Run()
		_ = plainCommand(filepath.Join(system32(), "net.exe"), "start", "RustDesk").Run()
	}
}

// elevate relance l'exécutable avec les droits administrateur (invite UAC)
func elevate() bool {
	self, err := os.Executable()
	if err != nil {
		return false
	}
	q := func(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }
	r := runCmd(plainCommand(powershellExe(), "-NoProfile", "-NonInteractive", "-Command",
		"Start-Process -FilePath "+q(self)+" -WorkingDirectory "+q(filepath.Dir(self))+" -Verb RunAs"), 2*time.Minute)
	if r.Code != 0 {
		fmt.Println("Élévation refusée ou impossible.")
		return false
	}
	return true
}

func xmlEscape(s string) string {
	var b strings.Builder
	_ = xml.EscapeText(&b, []byte(s))
	return b.String()
}

// cp850 : page de code OEM des consoles Windows françaises (octets 0x80 à 0xFF)
var cp850 = []rune("\u00c7\u00fc\u00e9\u00e2\u00e4\u00e0\u00e5\u00e7\u00ea\u00eb\u00e8\u00ef\u00ee\u00ec\u00c4\u00c5\u00c9\u00e6\u00c6\u00f4\u00f6\u00f2\u00fb\u00f9\u00ff\u00d6\u00dc\u00f8\u00a3\u00d8\u00d7\u0192\u00e1\u00ed\u00f3\u00fa\u00f1\u00d1\u00aa\u00ba\u00bf\u00ae\u00ac\u00bd\u00bc\u00a1\u00ab\u00bb\u2591\u2592\u2593\u2502\u2524\u00c1\u00c2\u00c0\u00a9\u2563\u2551\u2557\u255d\u00a2\u00a5\u2510\u2514\u2534\u252c\u251c\u2500\u253c\u00e3\u00c3\u255a\u2554\u2569\u2566\u2560\u2550\u256c\u00a4\u00f0\u00d0\u00ca\u00cb\u00c8\u0131\u00cd\u00ce\u00cf\u2518\u250c\u2588\u2584\u00a6\u00cc\u2580\u00d3\u00df\u00d4\u00d2\u00f5\u00d5\u00b5\u00fe\u00de\u00da\u00db\u00d9\u00fd\u00dd\u00af\u00b4\u00ad\u00b1\u2017\u00be\u00b6\u00a7\u00f7\u00b8\u00b0\u00a8\u00b7\u00b9\u00b3\u00b2\u25a0\u00a0")

// decodeOEM convertit la sortie d'une commande Windows en UTF-8 si nécessaire
func decodeOEM(s string) string {
	if utf8.ValidString(s) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if c := s[i]; c < 0x80 {
			b.WriteByte(c)
		} else {
			b.WriteRune(cp850[c-0x80])
		}
	}
	return b.String()
}

// adDN : « Distinguished-Name » écrit par le client de stratégie de groupe (mis à jour à chaque application des GPO)
func adDN() string {
	return regValues(`HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Group Policy\State\Machine`)["Distinguished-Name"]
}

// restartTask relance la tâche planifiée quelques secondes après la sortie du superviseur
func restartTask() {
	c := exec.Command(cmdExe())
	c.SysProcAttr = &syscall.SysProcAttr{CmdLine: `/C "ping -n 6 127.0.0.1 >nul & "` + filepath.Join(system32(), "schtasks.exe") + `" /Run /TN ` + taskName + `"`,
		CreationFlags: 0x00000008 | createNoWindow} // DETACHED_PROCESS
	_ = c.Start()
}

func rustdeskConfigFiles() []string {
	win := os.Getenv("SystemRoot")
	if win == "" {
		win = `C:\Windows`
	}
	return []string{
		filepath.Join(win, `ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config\RustDesk.toml`),
		filepath.Join(win, `System32\config\systemprofile\AppData\Roaming\RustDesk\config\RustDesk.toml`),
		`C:\Users\*\AppData\Roaming\RustDesk\config\RustDesk.toml`,
	}
}
