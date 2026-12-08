// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Logiciels installés dans le profil d'un utilisateur (OneDrive, Teams, Zoom, Spotify…) : leur
// désinstalleur doit tourner sous le compte de cet utilisateur. Lancé en SYSTEM, il agit sur le
// mauvais profil ou attend indéfiniment. L'agent passe donc par une tâche planifiée ponctuelle
// « interactive » au nom de l'utilisateur, qui doit avoir une session ouverte.

import (
	"encoding/json"
	"fmt"
	"log"
	"strings"
	"time"
)

const userUninstallTimeout = 10 * time.Minute

// uninstallPerUser : vrai si le logiciel est installé dans un profil utilisateur (et a été traité ici)
func uninstallPerUser(name string, cancel <-chan struct{}) (cmdResult, bool) {
	ln := strings.ToLower(strings.TrimSpace(name))
	var targets []winSoftware
	machineWide := false
	for _, s := range installedSoftwareFull() {
		if strings.ToLower(strings.TrimSpace(s.Name)) != ln {
			continue
		}
		if s.Sid != "" {
			targets = append(targets, s)
		} else {
			machineWide = true
		}
	}
	if len(targets) == 0 {
		return cmdResult{}, false
	}
	var out []string
	failed := false
	for _, s := range targets {
		cmdline := silentUninstall(s)
		if cmdline == "" {
			out = append(out, "Profil "+s.Sid+" : aucune commande de désinstallation dans le registre.")
			failed = true
			continue
		}
		res := runAsUser(s.Sid, cmdline, cancel)
		out = append(out, res)
		if strings.HasPrefix(res, "ÉCHEC") {
			failed = true
		}
	}
	r := cmdResult{Output: strings.Join(out, "\n")}
	if machineWide {
		// aussi installé pour toute la machine : la suite habituelle s'en charge
		return r, false
	}
	if failed {
		r.Code, r.Err = -1, fmt.Errorf("désinstallation incomplète")
	}
	return r, true
}

// runAsUser : exécute la commande dans la session de l'utilisateur (tâche planifiée interactive)
func runAsUser(sid, cmdline string, cancel <-chan struct{}) string {
	q := func(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }
	task := "OpenVigie-desinstallation-" + strings.ReplaceAll(sid[max(0, len(sid)-8):], "-", "")
	script := `
$ErrorActionPreference = 'Stop'
$res = [ordered]@{ user = ''; logged = $false; state = ''; code = $null; error = '' }
try {
  $sid = ` + q(sid) + `
  $res.user = (New-Object Security.Principal.SecurityIdentifier($sid)).Translate([Security.Principal.NTAccount]).Value
  # session ouverte ? (un explorer.exe appartenant à ce compte)
  foreach ($p in Get-CimInstance Win32_Process -Filter "Name='explorer.exe'") {
    $o = Invoke-CimMethod -InputObject $p -MethodName GetOwnerSid
    if ($o.Sid -eq $sid) { $res.logged = $true }
  }
  if ($res.logged) {
    $name = ` + q(task) + `
    $act = New-ScheduledTaskAction -Execute "$env:SystemRoot\System32\cmd.exe" -Argument ('/s /c "' + ` + q(cmdline) + ` + '"')
    $pr = New-ScheduledTaskPrincipal -UserId $res.user -LogonType Interactive -RunLevel Limited
    $set = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 9)
    Register-ScheduledTask -TaskName $name -Action $act -Principal $pr -Settings $set -Force | Out-Null
    Start-ScheduledTask -TaskName $name
    $limit = (Get-Date).AddMinutes(9)
    Start-Sleep -Seconds 3
    while ((Get-ScheduledTask -TaskName $name).State -eq 'Running' -and (Get-Date) -lt $limit) { Start-Sleep -Seconds 2 }
    $res.state = [string](Get-ScheduledTask -TaskName $name).State
    $res.code = (Get-ScheduledTaskInfo -TaskName $name).LastTaskResult
    if ($res.state -eq 'Running') { Stop-ScheduledTask -TaskName $name }
    Unregister-ScheduledTask -TaskName $name -Confirm:$false
  }
} catch { $res.error = $_.Exception.Message }
[IO.File]::WriteAllText('__OUT__', ($res | ConvertTo-Json -Compress), (New-Object System.Text.UTF8Encoding $false))
`
	type result struct {
		User   string `json:"user"`
		Logged bool   `json:"logged"`
		State  string `json:"state"`
		Code   *int64 `json:"code"`
		Error  string `json:"error"`
	}
	log.Printf("désinstallation dans le profil %s : %s", sid, cmdline)
	done := make(chan struct{})
	var raw, perr string
	go func() { raw, perr = runPS(script, userUninstallTimeout); close(done) }()
	select {
	case <-done:
	case <-cancel:
		return "ÉCHEC : arrêté depuis la console"
	}
	if perr != "" {
		return "ÉCHEC : " + perr
	}
	var r result
	if err := json.Unmarshal([]byte(raw), &r); err != nil {
		return "ÉCHEC : réponse illisible (" + truncateStr(raw, 200) + ")"
	}
	who := r.User
	if who == "" {
		who = sid
	}
	switch {
	case r.Error != "":
		return "ÉCHEC (" + who + ") : " + r.Error
	case !r.Logged:
		return "ÉCHEC (" + who + ") : logiciel installé dans le profil de cet utilisateur, qui n'a pas de session ouverte. " +
			"Relancez la désinstallation quand il est connecté (elle se fait en arrière-plan dans sa session)."
	case r.State == "Running":
		return "ÉCHEC (" + who + ") : le désinstalleur ne s'est pas terminé en 9 minutes (il attend peut-être une réponse de l'utilisateur)."
	}
	code := int64(0)
	if r.Code != nil {
		code = *r.Code
	}
	return fmt.Sprintf("Profil de %s : %s → code %d", who, cmdline, code)
}
