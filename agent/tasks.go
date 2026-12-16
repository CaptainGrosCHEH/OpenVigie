// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"log"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const maxOutput = 64 << 10

// AutoUninstall : commande spéciale — l'agent retrouve lui-même le désinstalleur
const AutoUninstall = "{auto}"

// codes de retour considérés comme un succès (3010/1641 : redémarrage requis)
func exitOK(code int) bool { return code == 0 || code == 3010 || code == 1641 }

type cmdResult struct {
	Code   int
	Output string
	Err    error
}

func runCmd(cmd *exec.Cmd, timeout time.Duration) cmdResult {
	return runCmdOpts(cmd, timeout, runOpts{})
}

// runCmdData : commande interne dont la sortie est exploitée (listes de logiciels, JSON…) — sans troncature à 64 Ko
func runCmdData(cmd *exec.Cmd, timeout time.Duration) cmdResult {
	return runCmdOpts(cmd, timeout, runOpts{maxOut: 32 << 20})
}

// runOpts : surveillance d'une commande longue
type runOpts struct {
	// watch : renvoie vrai quand le résultat attendu est atteint (logiciel détecté) ; utile pour
	// les installeurs qui restent ouverts après avoir terminé (ex. RustDesk --silent-install)
	watch func() bool
	// maxOut : taille maximale de sortie conservée (0 = 64 Ko, pour l'affichage dans la console)
	maxOut int
	// cancel : fermé quand l'administrateur demande l'arrêt de la tâche
	cancel <-chan struct{}
}

func runCmdOpts(cmd *exec.Cmd, timeout time.Duration, o runOpts) cmdResult {
	var buf bytes.Buffer
	limit := maxOutput
	if o.maxOut > 0 {
		limit = o.maxOut
	}
	cmd.Stdout = &limitedBuffer{buf: &buf, max: limit}
	cmd.Stderr = cmd.Stdout
	cmd.Stdin = nil
	if err := cmd.Start(); err != nil {
		return cmdResult{Code: -1, Output: err.Error(), Err: err}
	}
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	finish := func(err error) cmdResult {
		code := 0
		if cmd.ProcessState != nil {
			code = cmd.ProcessState.ExitCode()
		}
		if err != nil && code == 0 {
			code = -1
		}
		return cmdResult{Code: code, Output: decodeOEM(buf.String()), Err: err}
	}
	var tick <-chan time.Time
	if o.watch != nil {
		t := time.NewTicker(15 * time.Second)
		defer t.Stop()
		tick = t.C
	}
	deadline := time.After(timeout)
	for {
		select {
		case err := <-done:
			return finish(err)
		case <-tick:
			if !o.watch() {
				continue
			}
			// résultat atteint : on laisse 30 s au programme pour se terminer proprement
			select {
			case err := <-done:
				return finish(err)
			case <-time.After(30 * time.Second):
			}
			killTree(cmd)
			<-done
			return cmdResult{Code: 0, Output: decodeOEM(buf.String()) +
				"\n[résultat vérifié par la détection — le programme d'installation restait ouvert et a été fermé]"}
		case <-o.cancel:
			killTree(cmd)
			<-done
			return cmdResult{Code: -3, Output: decodeOEM(buf.String()) + "\n[tâche arrêtée à la demande de l'administrateur]",
				Err: fmt.Errorf("arrêtée")}
		case <-deadline:
			killTree(cmd)
			<-done
			return cmdResult{Code: -2, Output: decodeOEM(buf.String()) + fmt.Sprintf("\n[délai de %s dépassé — processus arrêté]", timeout),
				Err: fmt.Errorf("délai dépassé")}
		}
	}
}

type limitedBuffer struct {
	buf *bytes.Buffer
	max int
}

func (l *limitedBuffer) Write(p []byte) (int, error) {
	if room := l.max - l.buf.Len(); room > 0 {
		if len(p) > room {
			l.buf.Write(p[:room])
			l.buf.WriteString("\n…[sortie tronquée]")
		} else {
			l.buf.Write(p)
		}
	}
	return len(p), nil
}

// ---- tâches ponctuelles --------------------------------------------------

func (a *Agent) runTask(t Task) {
	log.Printf("tâche #%d (%s)", t.ID, t.Type)
	status, code, out := "failed", -1, ""
	if _, ab := a.aborted.Load(t.ID); ab {
		_ = a.reportTask(t.ID, "failed", -3, "Tâche annulée avant son exécution")
		return
	}
	// mode signé : commande signée pour ce poste, logiciel au manifeste signé
	if strictMode(a.cfg) {
		var err error
		switch t.Type {
		case "script", "reboot", "shutdown", "uninstall_software", "uninstall_agent":
			var p map[string]any
			if p, err = a.trustedCommand(&t); err == nil {
				t.Payload = p
			}
		case "package", "update":
			if t.Package != nil {
				t.Package, err = trustedPackage(a.cfg, t.Package)
			}
		}
		if err != nil {
			log.Printf("tâche #%d refusée : %v", t.ID, err)
			_ = a.reportTask(t.ID, "failed", -4, "Refusée par le poste : "+err.Error()+"\n(la signature est activée : la commande doit être signée dans la console)")
			return
		}
	}
	cancel := make(chan struct{})
	a.running.Store(t.ID, cancel)
	defer a.running.Delete(t.ID)
	// installation en cours : l'arrêt du poste l'attend ; interrompue, elle est signalée au redémarrage
	if name, act := busyLabel(&t); name != "" {
		tc := Task{ID: t.ID, Type: t.Type}
		defer beginBusy(name, act, 0, &tc)()
	}
	if t.Type == "package" || t.Type == "script" || t.Type == "uninstall_software" || t.Type == "update" {
		// la console affiche « En cours » pendant l'exécution
		_, _ = a.client.post("task_result", map[string]any{"task_id": t.ID, "status": "running"})
	}
	switch t.Type {
	case "inventory":
		if err := a.postInventory(); err != nil {
			out = err.Error()
		} else {
			status, code, out = "success", 0, "Inventaire envoyé"
		}
	case "script":
		shell, _ := t.Payload["shell"].(string)
		script, _ := t.Payload["script"].(string)
		timeout := 600
		if v, ok := t.Payload["timeout"].(float64); ok && v >= 10 {
			timeout = int(v)
		}
		r := runScript(shell, script, time.Duration(timeout)*time.Second, cancel)
		code, out = r.Code, r.Output
		if r.Code == 0 {
			status = "success"
			resetRustdeskCache()
		}
	case "package":
		if t.Package == nil {
			out = "paquet manquant"
			break
		}
		action, _ := t.Payload["action"].(string)
		r := a.execPackage(t.Package, action, cancel)
		code, out = r.Code, r.Output
		if r.Err == nil && exitOK(r.Code) {
			status = "success"
			a.softwareChanged()
		}
	case "update":
		if t.Package == nil {
			out = "paquet manquant"
			break
		}
		res, r := a.runUpdateTask(t.Package, cancel)
		status, code, out = res, r.Code, r.Output
	case "uninstall_software":
		name, _ := t.Payload["name"].(string)
		r := a.uninstallByName(name, cancel)
		code, out = r.Code, r.Output
		if r.Err == nil && exitOK(r.Code) {
			status = "success"
			a.softwareChanged()
		}
	case "logs":
		status, code, out = "success", 0, logTail(400)
	case "refresh_ou":
		dn, o := refreshOU()
		out = o
		if dn != "" {
			status, code = "success", 0
			if err := a.reportTaskData(t.ID, status, code, out, map[string]any{"ad_dn": dn}); err != nil {
				log.Printf("compte rendu tâche #%d : %v", t.ID, err)
			}
			return
		}
	case "uninstall_agent":
		a.uninstallSelf(t)
		return
	case "reboot", "shutdown":
		_ = a.reportTask(t.ID, "success", 0, "Commande acceptée — exécution dans 1 minute")
		time.Sleep(2 * time.Second)
		runCmd(powerCommand(t.Type == "reboot"), 30*time.Second)
		return
	default:
		out = "type de tâche inconnu : " + t.Type
	}
	if err := a.reportTask(t.ID, status, code, out); err != nil {
		log.Printf("compte rendu tâche #%d : %v", t.ID, err)
	}
}

// busyLabel : nom et action affichés pendant une opération ponctuelle d'installation
func busyLabel(t *Task) (string, string) {
	switch t.Type {
	case "package":
		if t.Package != nil {
			act, _ := t.Payload["action"].(string)
			return t.Package.Name, act
		}
	case "update":
		if t.Package != nil {
			return t.Package.Name, "update"
		}
	case "uninstall_software":
		name, _ := t.Payload["name"].(string)
		return name, "uninstall"
	}
	return "", ""
}

func (a *Agent) reportTask(id int64, status string, code int, out string) error {
	return a.reportTaskData(id, status, code, out, nil)
}

func (a *Agent) reportTaskData(id int64, status string, code int, out string, extra map[string]any) error {
	var err error
	for i := 0; i < 5; i++ {
		data := map[string]any{"task_id": id, "status": status, "exit_code": code, "output": out}
		for k, v := range extra {
			data[k] = v
		}
		_, err = a.client.post("task_result", data)
		if err == nil {
			return nil
		}
		time.Sleep(time.Duration(10*(i+1)) * time.Second)
	}
	return err
}

func runScript(shell, script string, timeout time.Duration, cancel <-chan struct{}) cmdResult {
	dir, err := os.MkdirTemp(cacheDir(), "script-")
	if err != nil {
		return cmdResult{Code: -1, Output: err.Error(), Err: err}
	}
	defer os.RemoveAll(dir)
	cmd, path, content, err := scriptCommand(shell, dir, script)
	if err != nil {
		return cmdResult{Code: -1, Output: err.Error(), Err: err}
	}
	if err := os.WriteFile(path, content, 0o700); err != nil {
		return cmdResult{Code: -1, Output: err.Error(), Err: err}
	}
	cmd.Dir = dir
	return runCmdOpts(cmd, timeout, runOpts{cancel: cancel})
}

// ---- paquets ----------------------------------------------------------------

// délai maximal d'une installation (la détection permet souvent de conclure bien avant)
const packageTimeout = 45 * time.Minute

func (a *Agent) execPackage(p *Package, action string, cancel <-chan struct{}) cmdResult {
	cmdline := p.InstallCmd
	if action == "uninstall" {
		cmdline = p.UninstallCmd
	}
	if strings.TrimSpace(cmdline) == AutoUninstall {
		target := p.DetectValue
		if p.DetectType != "software" || target == "" {
			target = p.Name
		}
		c, err := autoUninstallCommand(target)
		if err != nil {
			if _, ok := err.(notFoundError); ok {
				return cmdResult{Code: 0, Output: err.Error()}
			}
			return cmdResult{Code: -1, Output: err.Error(), Err: err}
		}
		cmdline = c
	}
	if strings.TrimSpace(cmdline) == "" {
		return cmdResult{Code: -1, Output: "aucune commande de " + action + " définie", Err: fmt.Errorf("commande vide")}
	}
	var file, dir string
	if p.HasFile {
		dir = filepath.Join(cacheDir(), "pkg-"+strconv.FormatInt(p.ID, 10))
		file = filepath.Join(dir, filepath.Base(p.FileName))
		if !fileHasSHA(file, p.SHA256) {
			log.Printf("téléchargement de %s (%d o)", p.FileName, p.Size)
			if err := a.client.download("download", map[string]any{"package_id": p.ID}, file, p.SHA256, p.Size); err != nil {
				return cmdResult{Code: -1, Output: "téléchargement : " + err.Error(), Err: err}
			}
		}
		defer os.RemoveAll(dir)
	}
	cmdline = strings.NewReplacer("{file}", file, "{dir}", dir, "{winget}", wingetPath()).Replace(cmdline)
	if p.Kind == "script" {
		log.Printf("%s %s : script %s", action, p.Name, p.Shell)
		return runScript(p.Shell, cmdline, packageTimeout, cancel)
	}
	log.Printf("%s %s : %s", action, p.Name, cmdline)
	cmd := shellCommand(cmdline)
	if dir != "" {
		cmd.Dir = dir
	}
	opts := runOpts{cancel: cancel}
	isMSI := strings.Contains(strings.ToLower(cmdline), "msiexec") || strings.HasSuffix(strings.ToLower(p.FileName), ".msi")
	// Windows Installer rend toujours la main proprement : pas d'arrêt anticipé (il couperait la fin de l'installation)
	if !isMSI && p.DetectType != "" && p.DetectType != "none" && p.DetectType != "command" {
		want := action != "uninstall"
		opts.watch = func() bool {
			invalidateSoftwareCache()
			known, present := detect(p)
			return known && present == want
		}
	}
	r := runCmdOpts(cmd, packageTimeout, opts)
	// 1618 : une autre installation Windows Installer est en cours (Windows Update…) : on patiente
	for i := 0; r.Code == 1618 && i < 6; i++ {
		log.Printf("%s %s : une autre installation est en cours (1618), nouvel essai dans 2 min", action, p.Name)
		select {
		case <-time.After(2 * time.Minute):
		case <-cancel:
			return r
		}
		cmd = shellCommand(cmdline)
		if dir != "" {
			cmd.Dir = dir
		}
		r = runCmdOpts(cmd, packageTimeout, opts)
	}
	return r
}

// detect renvoie (connu, présent)
func detect(p *Package) (bool, bool) {
	v := strings.NewReplacer("{winget}", wingetPath()).Replace(strings.TrimSpace(p.DetectValue))
	switch p.DetectType {
	case "file":
		_, err := os.Stat(expandPath(v))
		return true, err == nil
	case "registry":
		return true, registryKeyExists(v)
	case "software":
		lv := strings.ToLower(v)
		for _, s := range installedSoftwareCached() {
			if strings.Contains(strings.ToLower(s.Name), lv) {
				return true, true
			}
		}
		return true, false
	case "command":
		r := runCmd(shellCommand(v), 2*time.Minute)
		return true, r.Code == 0
	}
	return false, false
}

type reportItem struct {
	PackageID int64  `json:"package_id"`
	Action    string `json:"action"`
	Result    string `json:"result"`
	ExitCode  int    `json:"exit_code"`
	Output    string `json:"output"`
	Trigger   string `json:"trigger,omitempty"`
}

func (a *Agent) runPolicy() {
	body, err := a.client.post("policy", map[string]any{})
	if err != nil {
		log.Printf("politique : %v", err)
		return
	}
	var pol struct {
		Hash     string    `json:"hash"`
		Packages []Package `json:"packages"`
	}
	if err := json.Unmarshal(body, &pol); err != nil {
		log.Printf("politique invalide : %v", err)
		return
	}
	invalidateSoftwareCache()
	retryAfter := int64(15 * 60)
	var items []reportItem
	deferred := map[string]Package{}
	for i := range pol.Packages {
		p, err := trustedPackage(a.cfg, &pol.Packages[i])
		if err != nil {
			logOnce("pol"+pol.Packages[i].Manifest+pol.Packages[i].Name, err.Error())
			continue
		}
		key := strconv.FormatInt(p.ID, 10) + ":" + p.Action
		known, present := detect(p)
		wantPresent := p.Action != "uninstall"
		okState := map[bool]string{true: "installed", false: "absent"}[wantPresent]
		if known && present == wantPresent {
			if p.State != okState {
				items = append(items, reportItem{PackageID: p.ID, Action: p.Action, Result: "compliant"})
			}
			continue
		}
		if !known && p.State == okState {
			continue
		}
		// « à l'arrêt du poste » : mis de côté pour le script d'arrêt
		if p.Timing == "shutdown" {
			deferred[key] = *p
			if p.State != "scheduled" && p.State != "failed" {
				items = append(items, reportItem{PackageID: p.ID, Action: p.Action, Result: "scheduled"})
			}
			continue
		}
		if t, ok := a.state.FailedAt[key]; ok && nowUnix()-t < retryAfter {
			continue
		}
		if shuttingDown() || agentUpdating.Load() {
			continue
		}
		done := beginBusy(p.Name, p.Action, p.ID, nil)
		r := a.execPackage(p, p.Action, nil)
		done()
		res := "success"
		if r.Err != nil || !exitOK(r.Code) {
			res = "failed"
		} else if known {
			invalidateSoftwareCache()
			if _, now := detect(p); now != wantPresent {
				if r.Code == 3010 || r.Code == 1641 {
					// redémarrage requis : le résultat ne sera visible qu'après ; revérifié au prochain passage
					r.Output += "\n[redémarrage nécessaire pour terminer — vérifié après le redémarrage du poste]"
				} else {
					res = "failed"
					r.Output += "\n[commande terminée mais la détection ne confirme pas le résultat]"
				}
			}
		}
		if res == "failed" {
			a.state.FailedAt[key] = nowUnix()
		} else {
			delete(a.state.FailedAt, key)
			a.softwareChanged()
		}
		log.Printf("politique %s %s → %s (code %d)", p.Action, p.Name, res, r.Code)
		items = append(items, reportItem{PackageID: p.ID, Action: p.Action, Result: res, ExitCode: r.Code, Output: r.Output})
	}
	if len(items) > 0 {
		if _, err := a.client.post("report", map[string]any{"items": items}); err != nil {
			log.Printf("compte rendu politique : %v", err)
			return
		}
	}
	setDeferred(deferred)
	a.state.PolicyHash = pol.Hash
	a.state.LastPolicy = nowUnix()
	a.state.save()
	a.deferredAtBoot()
}

func fileHasSHA(path, want string) bool {
	if want == "" {
		return false
	}
	got, err := sha256File(path)
	return err == nil && got == want
}

func cacheDir() string {
	d := filepath.Join(configDir(), "cache")
	_ = os.MkdirAll(d, 0o700)
	return d
}

// uninstallByName : désinstalle le logiciel portant exactement ce nom (bouton « Désinstaller » de la console)
func (a *Agent) uninstallByName(name string, cancel <-chan struct{}) cmdResult {
	if strings.TrimSpace(name) == "" {
		return cmdResult{Code: -1, Output: "nom de logiciel manquant", Err: fmt.Errorf("nom manquant")}
	}
	invalidateSoftwareCache()
	// Windows : installé dans le profil d'un utilisateur (OneDrive, Teams…) → exécuté dans sa session
	var userOut string
	if r, handled := uninstallPerUser(name, cancel); handled {
		invalidateSoftwareCache()
		if r.Err == nil && softwarePresent(name) {
			r.Code, r.Err = -1, fmt.Errorf("toujours présent")
			r.Output += "\n[la commande s'est terminée mais le logiciel est toujours présent]"
		}
		return r
	} else {
		userOut = r.Output
	}
	cmdline, err := uninstallCommandFor(name, true)
	if err != nil {
		if _, ok := err.(notFoundError); ok {
			return cmdResult{Code: 0, Output: err.Error()}
		}
		return cmdResult{Code: -1, Output: err.Error(), Err: err}
	}
	log.Printf("désinstallation de « %s » : %s", name, cmdline)
	// 15 min : un désinstalleur qui attend une réponse invisible ne bloque pas la tâche 45 min
	r := runCmdOpts(shellCommand(cmdline), 15*time.Minute, runOpts{cancel: cancel, watch: func() bool {
		invalidateSoftwareCache()
		return !softwarePresent(name)
	}})
	r.Output = strings.TrimSpace(userOut+"\n") + "\nCommande : " + cmdline + "\n" + r.Output
	// code de retour non nul mais logiciel bien parti : c'est un succès. Ex. installeurs Chromium
	// (Copilot, Edge, Chrome) : 19 = « désinstallation réussie » ; d'autres renvoient 1, 2…
	if r.Code > 0 && !exitOK(r.Code) {
		invalidateSoftwareCache()
		if !softwarePresent(name) {
			r.Output += fmt.Sprintf("\n[code %d du désinstalleur, mais le logiciel n'est plus présent : désinstallation réussie]", r.Code)
			r.Code, r.Err = 0, nil
		}
	}
	if r.Err == nil && exitOK(r.Code) {
		invalidateSoftwareCache()
		if softwarePresent(name) {
			r.Code = -1
			r.Err = fmt.Errorf("toujours présent")
			r.Output += "\n[la commande s'est terminée mais le logiciel est toujours présent — le désinstalleur attend peut-être une action de l'utilisateur]"
		}
	}
	return r
}
