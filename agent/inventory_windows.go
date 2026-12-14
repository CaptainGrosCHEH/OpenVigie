// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"log"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
	"unicode/utf16"
)

// Script d'inventaire : chaque section est isolée (une erreur n'empêche pas les autres),
// le résultat est écrit en UTF-8 dans un fichier (pas de problème d'encodage de console).
// ASCII uniquement, compatible Windows PowerShell 5.1.
const invScript = `
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$inv = [ordered]@{}
$errs = New-Object System.Collections.ArrayList
function S($v) { if ($null -eq $v) { '' } else { ("$v").Trim() } }
function Sec([string]$name, [scriptblock]$code) { try { & $code } catch { [void]$errs.Add($name + ': ' + $_.Exception.Message) } }

Sec 'system' {
  $cs = Get-CimInstance Win32_ComputerSystem
  $bios = Get-CimInstance Win32_BIOS
  $csp = Get-CimInstance Win32_ComputerSystemProduct
  $chassisMap = @{3='Bureau';4='Bureau';5='Bureau';6='Mini-tour';7='Tour';8='Portable';9='Portable';10='Portable';11='Portable';12='Station';13='Tout-en-un';14='Portable';15='Compact';16='Compact';17='Serveur';23='Serveur';30='Tablette';31='Convertible';32='Detachable';35='Mini PC';36='Stick PC'}
  $ch = 0; try { $ch = [int]((Get-CimInstance Win32_SystemEnclosure).ChassisTypes | Select-Object -First 1) } catch { }
  $inv.system = [ordered]@{ manufacturer = S $cs.Manufacturer; model = S $cs.Model; serial = S $bios.SerialNumber; uuid = S $csp.UUID; chassis = $chassisMap[$ch]; family = S $cs.SystemFamily; sku = S $cs.SystemSKUNumber }
  $inv.bios = [ordered]@{ vendor = S $bios.Manufacturer; version = S $bios.SMBIOSBIOSVersion; date = $(if ($bios.ReleaseDate) { $bios.ReleaseDate.ToString('yyyy-MM-dd') } else { '' }) }
  $inv.domain = $(if ($cs.PartOfDomain) { S $cs.Domain } else { 'Groupe de travail : ' + (S $cs.Workgroup) })
  $inv.logged_user = S $cs.UserName
  $inv.memory = [ordered]@{ total = [int64]$cs.TotalPhysicalMemory; modules = @() }
}
Sec 'cpu' {
  $cpu = @(Get-CimInstance Win32_Processor)
  $inv.cpu = [ordered]@{ name = S $cpu[0].Name; cores = [int](($cpu | Measure-Object NumberOfCores -Sum).Sum); threads = [int](($cpu | Measure-Object NumberOfLogicalProcessors -Sum).Sum); sockets = $cpu.Count; speed = $cpu[0].MaxClockSpeed }
}
Sec 'memory' {
  $mods = @(Get-CimInstance Win32_PhysicalMemory | ForEach-Object { [ordered]@{ slot = S $_.DeviceLocator; size = [int64]$_.Capacity; speed = $_.ConfiguredClockSpeed; manufacturer = S $_.Manufacturer; part = S $_.PartNumber; serial = S $_.SerialNumber } })
  if (-not $inv.memory) { $inv.memory = [ordered]@{ total = [int64](($mods | Measure-Object -Property size -Sum).Sum) } }
  $inv.memory.modules = $mods
}
Sec 'os' {
  $os = Get-CimInstance Win32_OperatingSystem
  $cv = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion'
  $inv.os = [ordered]@{ name = S $os.Caption; version = S $cv.DisplayVersion; build = (S $os.Version) + '.' + (S $cv.UBR); arch = S $os.OSArchitecture; install_date = $(if ($os.InstallDate) { $os.InstallDate.ToString('yyyy-MM-dd') } else { '' }); edition = S $cv.EditionID; last_boot = $(if ($os.LastBootUpTime) { $os.LastBootUpTime.ToString('s') } else { '' }) }
}
Sec 'disks' {
  $pd = @()
  try { $pd = @(Get-PhysicalDisk) } catch { }
  if ($pd.Count -gt 0) {
    $inv.disks = @($pd | ForEach-Object { [ordered]@{ name = S $_.FriendlyName; model = S $_.Model; serial = S $_.SerialNumber; size = [int64]$_.Size; type = ((S $_.MediaType) + ' ' + (S $_.BusType)).Trim(); health = S $_.HealthStatus } })
  } else {
    $inv.disks = @(Get-CimInstance Win32_DiskDrive | ForEach-Object { [ordered]@{ name = S $_.DeviceID; model = S $_.Model; serial = S $_.SerialNumber; size = [int64]$_.Size; type = S $_.InterfaceType; health = S $_.Status } })
  }
}
Sec 'volumes' {
  $inv.volumes = @(Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object { [ordered]@{ mount = S $_.DeviceID; fs = S $_.FileSystem; size = [int64]$_.Size; free = [int64]$_.FreeSpace; label = S $_.VolumeName } })
}
Sec 'network' {
  $inv.network_config = @(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter 'IPEnabled=True' | ForEach-Object { [ordered]@{ name = S $_.Description; mac = S $_.MACAddress; ips = @($_.IPAddress); gateway = @($_.DefaultIPGateway); dns = @($_.DNSServerSearchOrder); dhcp = [bool]$_.DHCPEnabled } })
}
Sec 'gpu' { $inv.gpu = @(Get-CimInstance Win32_VideoController | ForEach-Object { [ordered]@{ name = S $_.Name; driver = S $_.DriverVersion } }) }
Sec 'monitors' {
  function Dec($a) { if ($a) { -join ($a | Where-Object { $_ -ne 0 } | ForEach-Object { [char]$_ }) } else { '' } }
  $inv.monitors = @(Get-CimInstance -Namespace root\wmi WmiMonitorID | ForEach-Object { [ordered]@{ manufacturer = Dec $_.ManufacturerName; model = Dec $_.UserFriendlyName; serial = Dec $_.SerialNumberID; year = $_.YearOfManufacture } })
}
Sec 'printers' { $inv.printers = @(Get-CimInstance Win32_Printer | ForEach-Object { [ordered]@{ name = S $_.Name; driver = S $_.DriverName; port = S $_.PortName; network = [bool]$_.Network } }) }
Sec 'hotfixes' { $inv.hotfixes = @(Get-CimInstance Win32_QuickFixEngineering | ForEach-Object { S $_.HotFixID } | Where-Object { $_ -ne '' } | Sort-Object -Unique) }
Sec 'ad' { $inv.ad_dn = S (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Group Policy\State\Machine' -ErrorAction SilentlyContinue).'Distinguished-Name' }

$sec = [ordered]@{}
Sec 'antivirus' { $av = @(Get-CimInstance -Namespace root\SecurityCenter2 AntiVirusProduct | ForEach-Object { S $_.displayName }); if ($av.Count) { $sec['Antivirus'] = $av -join ', ' } }
Sec 'defender' { $mp = Get-MpComputerStatus; if ($mp) { $sec['Defender temps reel'] = [bool]$mp.RealTimeProtectionEnabled; $sec['Defender signatures'] = S $mp.AntivirusSignatureLastUpdated } }
Sec 'firewall' { $fw = @(Get-NetFirewallProfile | ForEach-Object { $_.Name + '=' + $(if ($_.Enabled) { 'actif' } else { 'INACTIF' }) }); if ($fw.Count) { $sec['Pare-feu'] = $fw -join ', ' } }
Sec 'bitlocker' { $bl = @(Get-CimInstance -Namespace root\cimv2\Security\MicrosoftVolumeEncryption Win32_EncryptableVolume | ForEach-Object { $_.DriveLetter + ' ' + $(switch ($_.ProtectionStatus) { 1 { 'chiffre' } 0 { 'non protege' } default { '?' } }) }); if ($bl.Count) { $sec['BitLocker'] = $bl -join ', ' } }
Sec 'tpm' { $tpm = Get-CimInstance -Namespace root\cimv2\Security\MicrosoftTpm Win32_Tpm; if ($tpm) { $sec['TPM'] = (S $tpm.SpecVersion).Split(',')[0] + $(if ($tpm.IsEnabled_InitialValue) { ' (actif)' } else { ' (inactif)' }) } }
Sec 'secureboot' { $sec['Secure Boot'] = [bool](Confirm-SecureBootUEFI) }
Sec 'licence' { $lic = Get-CimInstance SoftwareLicensingProduct -Filter "PartialProductKey IS NOT NULL AND Name LIKE 'Windows%'" | Select-Object -First 1; if ($lic) { $sec['Licence Windows'] = $(if ($lic.LicenseStatus -eq 1) { 'activee' } else { 'NON activee (' + $lic.LicenseStatus + ')' }); $sec['Canal de licence'] = S $lic.ProductKeyChannel } }
Sec 'windowsupdate' { $wu = (New-Object -ComObject Microsoft.Update.AutoUpdate).Results; if ($wu) { $sec['Derniere recherche WU'] = S $wu.LastSearchSuccessDate; $sec['Derniere installation WU'] = S $wu.LastInstallationSuccessDate } }
$inv.security = $sec
$inv.errors = @($errs)
[IO.File]::WriteAllText('__OUT__', ($inv | ConvertTo-Json -Depth 6 -Compress), (New-Object System.Text.UTF8Encoding $false))
`

const swScript = `
$ErrorActionPreference = 'SilentlyContinue'
$paths = @('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*')
Get-ChildItem Registry::HKEY_USERS | Where-Object { $_.PSChildName -match '^S-1-5-21-[\d-]+$' } | ForEach-Object { $paths += "Registry::HKEY_USERS\$($_.PSChildName)\Software\Microsoft\Windows\CurrentVersion\Uninstall\*" }
$list = foreach ($p in $paths) {
  $sid = if ($p -match 'HKEY_USERS\\([^\\]+)\\') { $matches[1] } else { '' }
  Get-ItemProperty $p | Where-Object { $_.DisplayName -and $_.SystemComponent -ne 1 -and -not $_.ParentKeyName -and $_.ReleaseType -notmatch 'Update|Hotfix' } |
    ForEach-Object { [ordered]@{ name = ("$($_.DisplayName)").Trim(); version = ("$($_.DisplayVersion)").Trim(); publisher = ("$($_.Publisher)").Trim(); key = $_.PSChildName; msi = [bool]$_.WindowsInstaller; uninstall = ("$($_.UninstallString)").Trim(); quiet = ("$($_.QuietUninstallString)").Trim(); sid = $sid } }
}
[IO.File]::WriteAllText('__OUT__', (ConvertTo-Json -InputObject @($list) -Depth 3 -Compress), (New-Object System.Text.UTF8Encoding $false))
`

// runPS exécute un script via -EncodedCommand (insensible à la stratégie d'exécution)
// et renvoie le contenu du fichier __OUT__ produit.
func runPS(script string, timeout time.Duration) (string, string) {
	dir, err := os.MkdirTemp(cacheDir(), "ps-")
	if err != nil {
		return "", err.Error()
	}
	defer os.RemoveAll(dir)
	out := filepath.Join(dir, "out.json")
	script = strings.ReplaceAll(script, "__OUT__", strings.ReplaceAll(out, "'", "''"))
	u := utf16.Encode([]rune(script))
	b := make([]byte, len(u)*2)
	for i, v := range u {
		binary.LittleEndian.PutUint16(b[i*2:], v)
	}
	r := runCmd(plainCommand(powershellExe(), "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
		"-EncodedCommand", base64.StdEncoding.EncodeToString(b)), timeout)
	data, err := os.ReadFile(out)
	if err != nil {
		return "", strings.TrimSpace("PowerShell (code " + strconv.Itoa(r.Code) + ") : " + truncateStr(r.Output, 1500))
	}
	return strings.TrimPrefix(string(data), "\ufeff"), ""
}

// inventaire natif (registre + API) : toujours disponible, même si PowerShell échoue
func nativeInventory(inv map[string]any) {
	bios := regValues(`HKLM\HARDWARE\DESCRIPTION\System\BIOS`)
	inv["system"] = map[string]any{"manufacturer": bios["SystemManufacturer"], "model": bios["SystemProductName"],
		"family": bios["SystemFamily"], "sku": bios["SystemSKU"],
		"board": strings.TrimSpace(bios["BaseBoardManufacturer"] + " " + bios["BaseBoardProduct"])}
	inv["bios"] = map[string]any{"vendor": bios["BIOSVendor"], "version": bios["BIOSVersion"], "date": bios["BIOSReleaseDate"]}
	cpu := regValues(`HKLM\HARDWARE\DESCRIPTION\System\CentralProcessor\0`)
	threads := 0
	for _, l := range strings.Split(cmdOut(10*time.Second, regExe(), "query", `HKLM\HARDWARE\DESCRIPTION\System\CentralProcessor`), "\n") {
		if strings.Contains(strings.ToUpper(l), `CENTRALPROCESSOR\`) {
			threads++
		}
	}
	inv["cpu"] = map[string]any{"name": strings.TrimSpace(cpu["ProcessorNameString"]), "threads": threads}
	if _, total, ok := memBytes(); ok {
		inv["memory"] = map[string]any{"total": total}
	}
	name, ver := osInfo()
	inv["os"] = map[string]any{"name": name, "build": ver}
	var vols []map[string]any
	for _, v := range volumesUsage() {
		vols = append(vols, map[string]any{"mount": v.Mount, "size": v.Size, "free": v.Free})
	}
	inv["volumes"] = vols
	if dn := regValues(`HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Group Policy\State\Machine`)["Distinguished-Name"]; dn != "" {
		inv["ad_dn"] = dn
	}
	if d := regValues(`HKLM\SYSTEM\CurrentControlSet\Services\Tcpip\Parameters`)["Domain"]; d != "" {
		inv["domain"] = d
	}
}

func collectPlatformInventory(inv map[string]any) {
	nativeInventory(inv)
	out, perr := runPS(invScript, 5*time.Minute)
	var errs []string
	if perr != "" {
		errs = append(errs, perr)
	} else {
		var m map[string]any
		if err := json.Unmarshal([]byte(out), &m); err != nil {
			errs = append(errs, "JSON PowerShell illisible : "+err.Error())
		} else {
			if e, ok := m["errors"].([]any); ok {
				for _, x := range e {
					errs = append(errs, toString(x))
				}
			}
			delete(m, "errors")
			for k, v := range m {
				// les valeurs PowerShell complètent / remplacent la base native si non vides
				if sub, ok := v.(map[string]any); ok {
					if base, ok := inv[k].(map[string]any); ok {
						for sk, sv := range sub {
							if s, isStr := sv.(string); !isStr || s != "" {
								base[sk] = sv
							}
						}
						continue
					}
				}
				if s, isStr := v.(string); isStr && s == "" {
					continue
				}
				inv[k] = v
			}
		}
	}
	if len(errs) > 0 {
		inv["inventory_errors"] = errs
		log.Printf("inventaire : %d erreur(s) : %s", len(errs), strings.Join(errs, " | "))
	}
}

type winSoftware struct {
	Software
	Key       string `json:"key"`
	MSI       bool   `json:"msi"`
	Uninstall string `json:"uninstall"`
	Quiet     string `json:"quiet"`
	Sid       string `json:"sid"` // installé dans le profil d'un utilisateur (HKEY_USERS\<sid>)
}

func installedSoftwareFull() []winSoftware {
	out, perr := runPS(swScript, 3*time.Minute)
	if perr != "" {
		log.Printf("liste des logiciels : %s", perr)
		return nil
	}
	var list []winSoftware
	if err := json.Unmarshal([]byte(out), &list); err != nil {
		log.Printf("liste des logiciels illisible : %v", err)
	}
	return list
}

func installedSoftware() []Software {
	var out []Software
	for _, s := range installedSoftwareFull() {
		out = append(out, s.Software)
	}
	return out
}

// uninstallCommandFor : commande de désinstallation silencieuse d'un logiciel
// (exact : nom identique ; sinon : nom contenant la valeur)
func uninstallCommandFor(name string, exact bool) (string, error) {
	ln := strings.ToLower(strings.TrimSpace(name))
	var cmds []string
	for _, s := range installedSoftwareFull() {
		n := strings.ToLower(strings.TrimSpace(s.Name))
		if ln == "" || (exact && n != ln) || (!exact && !strings.Contains(n, ln)) {
			continue
		}
		if c := silentUninstall(s); c != "" {
			cmds = append(cmds, c)
		}
	}
	if len(cmds) == 0 {
		return "", errNotFound(name)
	}
	return strings.Join(cmds, " & "), nil
}

// silentUninstall : commande de désinstallation sans question d'un logiciel du registre
func silentUninstall(s winSoftware) string {
	switch {
	case s.MSI || (strings.HasPrefix(s.Key, "{") && strings.Contains(strings.ToLower(s.Uninstall), "msiexec")):
		return "msiexec /x " + s.Key + " /qn /norestart"
	case s.Quiet != "":
		return s.Quiet
	case s.Uninstall != "":
		u := quoteExePath(s.Uninstall)
		lu := strings.ToLower(u)
		switch {
		case strings.Contains(lu, "onedrivesetup.exe"): // OneDrive : « /uninstall » suffit, il est silencieux
			if !strings.Contains(lu, "/uninstall") {
				u += " /uninstall"
			}
		case strings.Contains(lu, "unins0"): // Inno Setup
			u += " /VERYSILENT /SUPPRESSMSGBOXES /NORESTART"
		case strings.Contains(lu, "update.exe") && strings.Contains(lu, "--uninstall"): // Squirrel (Teams classique, Slack…)
			u += " -s"
		case strings.Contains(lu, "--uninstall"): // installeurs Chromium (Copilot, Edge, Chrome, WebView2…)
			if !strings.Contains(lu, "--force-uninstall") {
				u += " --force-uninstall" // sans cette option : demande de confirmation invisible, échec
			}
		default: // NSIS et la plupart des autres
			u += " /S"
		}
		return u
	}
	return ""
}

// quoteExePath met entre guillemets un chemin d'exécutable contenant des espaces
func quoteExePath(u string) string {
	u = strings.TrimSpace(u)
	if strings.HasPrefix(u, `"`) {
		return u
	}
	if i := strings.Index(strings.ToLower(u), ".exe"); i > 0 && strings.Contains(u[:i], " ") {
		return `"` + u[:i+4] + `"` + u[i+4:]
	}
	return u
}

func toString(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	b, _ := json.Marshal(v)
	return string(b)
}

func truncateStr(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}

func atoi(s string) int   { n, _ := strconv.Atoi(strings.TrimSpace(s)); return n }
func itoa(n int64) string { return strconv.FormatInt(n, 10) }
func hexToInt(s string) int64 {
	n, _ := strconv.ParseInt(strings.TrimPrefix(s, "0x"), 16, 64)
	return n
}
