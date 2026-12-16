// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Mises à jour des logiciels : détection des versions disponibles, application selon le mode choisi
// dans la console (plage horaire, arrêt / redémarrage du poste, ou dès que disponible).

import (
	"encoding/json"
	"fmt"
	"log"
	"math/rand"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// UpdCfg : réglages envoyés par le serveur à chaque contact
type UpdCfg struct {
	Mode       string `json:"mode"`  // window | shutdown | immediate
	Start      string `json:"start"` // "12:00"
	End        string `json:"end"`   // "14:00"
	Days       []int  `json:"days"`  // 1 = lundi … 7 = dimanche
	CheckHours int    `json:"check_hours"`
}

// UpdItem : une mise à jour disponible sur le poste (tous logiciels confondus)
type UpdItem struct {
	Name      string `json:"name"`
	ID        string `json:"id"`
	Version   string `json:"version"`
	Available string `json:"available"`
	Source    string `json:"source"`
}

type PendingUpdate struct {
	Package Package `json:"package"`
	Detail  string  `json:"detail"`
	Since   int64   `json:"since"`
}

// fichier updates.json : partagé entre l'agent et la commande « shutdown-hook » lancée à l'arrêt du poste
type pendingFile struct {
	Cfg       UpdCfg                   `json:"cfg"`
	Items     map[string]PendingUpdate `json:"items"`
	LastCheck int64                    `json:"last_check"`
	FailedAt  map[string]int64         `json:"failed_at"`
}

var pendingMu sync.Mutex

func pendingPath() string { return filepath.Join(configDir(), "updates.json") }

func loadPending() *pendingFile {
	p := &pendingFile{}
	if b, err := os.ReadFile(pendingPath()); err == nil {
		_ = json.Unmarshal(b, p)
	}
	if p.Items == nil {
		p.Items = map[string]PendingUpdate{}
	}
	if p.FailedAt == nil {
		p.FailedAt = map[string]int64{}
	}
	return p
}

func (p *pendingFile) save() {
	b, _ := json.Marshal(p)
	tmp := pendingPath() + ".tmp"
	if os.WriteFile(tmp, b, 0o600) == nil {
		_ = os.Rename(tmp, pendingPath())
	}
}

// updatePending applique une modification au fichier sous verrou
func updatePending(fn func(p *pendingFile)) *pendingFile {
	pendingMu.Lock()
	defer pendingMu.Unlock()
	p := loadPending()
	fn(p)
	p.save()
	return p
}

// ---- détection ----------------------------------------------------------------------

// checkAvailable : (connu, disponible, détail)
func checkAvailable(p *Package) (bool, bool, string) {
	if strings.TrimSpace(p.UpdateCheck) != "" {
		cmdline := strings.NewReplacer("{winget}", wingetPath()).Replace(p.UpdateCheck)
		r := runCmd(shellCommand(cmdline), 3*time.Minute)
		out := cleanConsole(r.Output)
		if r.Code != 0 {
			return true, false, ""
		}
		if p.UpdateMarker == "" {
			return true, true, firstLine(out)
		}
		m := strings.ToLower(p.UpdateMarker)
		for _, l := range strings.Split(out, "\n") {
			if strings.Contains(strings.ToLower(l), m) {
				return true, true, strings.Join(strings.Fields(l), " ")
			}
		}
		return true, false, ""
	}
	// installeur envoyé au serveur : comparaison avec la version installée
	if p.Version == "" {
		return false, false, ""
	}
	name := p.Name
	if p.DetectType == "software" && p.DetectValue != "" {
		name = p.DetectValue
	}
	// plusieurs entrées peuvent correspondre (LibreOffice + son pack d'aide, ancienne version restée
	// à côté…) : c'est la plus récente qui compte, pas la première trouvée
	ln := strings.ToLower(name)
	best, bestName := "", ""
	for _, s := range installedSoftwareCached() {
		if !strings.Contains(strings.ToLower(s.Name), ln) || s.Version == "" {
			continue
		}
		if best == "" || compareVersions(s.Version, best) > 0 {
			best, bestName = s.Version, s.Name
		}
	}
	if best == "" {
		return false, false, ""
	}
	if compareVersions(best, p.Version) < 0 {
		return true, true, bestName + " " + best + " → " + p.Version
	}
	return true, false, ""
}

var verPart = regexp.MustCompile(`\d+`)

// compareVersions : -1, 0 ou 1 (comparaison numérique des groupes de chiffres : 9.10 > 9.9)
func compareVersions(a, b string) int {
	pa, pb := verPart.FindAllString(a, -1), verPart.FindAllString(b, -1)
	for i := 0; i < len(pa) || i < len(pb); i++ {
		var x, y int64
		if i < len(pa) {
			x, _ = strconv.ParseInt(pa[i], 10, 64)
		}
		if i < len(pb) {
			y, _ = strconv.ParseInt(pb[i], 10, 64)
		}
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	return 0
}

// cleanConsole : retire les animations de progression (\r, \b) des sorties winget
func cleanConsole(s string) string {
	lines := strings.Split(strings.ReplaceAll(s, "\r\n", "\n"), "\n")
	for i, l := range lines {
		if k := strings.LastIndex(l, "\r"); k >= 0 {
			l = l[k+1:]
		}
		for strings.Contains(l, "\b") {
			k := strings.Index(l, "\b")
			if k > 0 {
				l = l[:k-1] + l[k+1:]
			} else {
				l = l[1:]
			}
		}
		lines[i] = strings.TrimRight(l, " ")
	}
	return strings.Join(lines, "\n")
}

func firstLine(s string) string {
	for _, l := range strings.Split(s, "\n") {
		if t := strings.TrimSpace(l); t != "" {
			if len(t) > 300 {
				t = t[:300]
			}
			return t
		}
	}
	return ""
}

// checkUpdates : contrôle périodique (toutes les N heures) des logiciels gérés et de tout le poste
func (a *Agent) checkUpdates() {
	body, err := a.client.post("policy", map[string]any{})
	if err != nil {
		log.Printf("mises à jour : politique : %v", err)
		return
	}
	var pol struct {
		Packages []Package `json:"packages"`
	}
	if json.Unmarshal(body, &pol) != nil {
		return
	}
	start := time.Now()
	prepareUpdateCheck() // ex. apt-get update
	invalidateSoftwareCache()
	type res struct {
		PackageID int64  `json:"package_id"`
		Available bool   `json:"available"`
		Detail    string `json:"detail"`
	}
	var results []res
	avail := map[string]PendingUpdate{}
	for i := range pol.Packages {
		tp, err := trustedPackage(a.cfg, &pol.Packages[i])
		if err != nil {
			continue
		}
		p := *tp
		if p.Action == "uninstall" || p.Kind == "script" {
			continue
		}
		known, ok, detail := checkAvailable(&p)
		if !known {
			continue
		}
		results = append(results, res{PackageID: p.ID, Available: ok, Detail: detail})
		if ok && p.AutoUpdate {
			avail[strconv.FormatInt(p.ID, 10)] = PendingUpdate{Package: p, Detail: detail}
		}
	}
	all := listAllUpdates()
	pf := updatePending(func(pf *pendingFile) {
		now := nowUnix()
		for k, v := range avail {
			if old, ok := pf.Items[k]; ok {
				v.Since = old.Since
			} else {
				v.Since = now
			}
			avail[k] = v
		}
		pf.Items = avail
		pf.LastCheck = now
	})
	if _, err := a.client.post("updates", map[string]any{"packages": results, "list": all, "duration": int(time.Since(start).Seconds())}); err != nil {
		log.Printf("envoi des mises à jour disponibles : %v", err)
	}
	log.Printf("mises à jour : %d logiciel(s) géré(s) à mettre à jour, %d mise(s) à jour disponible(s) au total (%s)",
		len(pf.Items), len(all), time.Since(start).Round(time.Second))
}

// ---- application ----------------------------------------------------------------------

// applyUpdates installe les mises à jour en attente, dans la limite de budget
func (a *Agent) applyUpdates(trigger string, budget time.Duration) {
	pf := func() *pendingFile { pendingMu.Lock(); defer pendingMu.Unlock(); return loadPending() }()
	if len(pf.Items) == 0 {
		return
	}
	deadline := time.Now().Add(budget)
	keys := make([]string, 0, len(pf.Items))
	for k := range pf.Items {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	log.Printf("mises à jour (%s) : %d en attente", trigger, len(keys))
	invalidateSoftwareCache()
	type item struct {
		PackageID int64  `json:"package_id"`
		Result    string `json:"result"`
		ExitCode  int    `json:"exit_code"`
		Output    string `json:"output"`
		Detail    string `json:"detail"`
		Trigger   string `json:"trigger"`
	}
	var report []item
	for _, k := range keys {
		if time.Now().After(deadline) {
			log.Printf("mises à jour : temps imparti écoulé, la suite au prochain créneau")
			break
		}
		it := pf.Items[k]
		if t, ok := pf.FailedAt[k]; ok && nowUnix()-t < 24*3600 {
			continue
		}
		p := it.Package
		// toujours revérifier : la mise à jour a pu se faire seule (Firefox, Chrome…) depuis le contrôle
		if known, ok, _ := checkAvailable(&p); !known || !ok {
			updatePending(func(f *pendingFile) { delete(f.Items, k) })
			continue
		}
		if a.light != nil && shuttingDown() {
			break // le script d'arrêt a pris la main
		}
		done := beginBusy(p.Name, "update", 0, nil)
		r := a.runUpdate(&p, nil)
		done()
		invalidateSoftwareCache()
		_, still, detail := checkAvailable(&p)
		res := "success"
		if still {
			res = "failed"
			r.Output += "\n[la commande est terminée mais la mise à jour est toujours signalée comme disponible : " + detail + "]"
		}
		log.Printf("mise à jour %s → %s (code %d)", p.Name, res, r.Code)
		updatePending(func(f *pendingFile) {
			if res == "success" {
				delete(f.Items, k)
				delete(f.FailedAt, k)
			} else {
				f.FailedAt[k] = nowUnix()
			}
		})
		report = append(report, item{PackageID: p.ID, Result: res, ExitCode: r.Code, Output: r.Output, Detail: it.Detail, Trigger: trigger})
	}
	if len(report) > 0 {
		if a.light != nil {
			a.softwareChanged()
		} else {
			invalidateSoftwareCache()
		}
		if _, err := a.client.post("update_result", map[string]any{"items": report}); err != nil {
			log.Printf("compte rendu des mises à jour : %v", err)
		}
	}
}

// runUpdate lance la commande de mise à jour (ou l'installeur, pour un fichier envoyé au serveur)
func (a *Agent) runUpdate(p *Package, cancel <-chan struct{}) cmdResult {
	q := *p
	// le logiciel est déjà présent avant la mise à jour : la détection ne doit pas faire arrêter
	// l'installeur en cours de route (il était fermé au bout de 30 s, la mise à jour restait inachevée)
	q.DetectType = "none"
	if strings.TrimSpace(p.UpdateCmd) != "" {
		q.InstallCmd = p.UpdateCmd
		q.HasFile = false
	}
	return a.execPackage(&q, "install", cancel)
}

// runUpdateTask : « Mettre à jour maintenant » depuis la console (immédiat, sans tenir compte du mode)
func (a *Agent) runUpdateTask(p *Package, cancel <-chan struct{}) (string, cmdResult) {
	invalidateSoftwareCache()
	if known, ok, _ := checkAvailable(p); known && !ok {
		return "success", cmdResult{Code: 0, Output: "Déjà à jour."}
	}
	r := a.runUpdate(p, cancel)
	invalidateSoftwareCache()
	if known, still, detail := checkAvailable(p); known && still {
		r.Output += "\n[la mise à jour est toujours signalée comme disponible : " + detail + "]"
		return "failed", r
	} else if !known && !exitOK(r.Code) {
		return "failed", r
	}
	k := strconv.FormatInt(p.ID, 10)
	updatePending(func(f *pendingFile) { delete(f.Items, k); delete(f.FailedAt, k) })
	a.softwareChanged()
	return "success", r
}

// ---- planification ----------------------------------------------------------------------

func parseHM(s string) int {
	var h, m int
	if _, err := fmt.Sscanf(s, "%d:%d", &h, &m); err != nil {
		return -1
	}
	return h*60 + m
}

// windowRemaining : temps restant dans la plage horaire (0 si hors plage)
func windowRemaining(c UpdCfg, t time.Time) time.Duration {
	s, e := parseHM(c.Start), parseHM(c.End)
	if s < 0 || e < 0 || s == e {
		return 0
	}
	now := t.Hour()*60 + t.Minute()
	day := int(t.Weekday())
	if day == 0 {
		day = 7
	}
	var rem int
	if s < e {
		if now < s || now >= e {
			return 0
		}
		rem = e - now
	} else { // la plage passe minuit : le jour de référence est celui du début
		if now >= s {
			rem = 24*60 - now + e
		} else if now < e {
			rem = e - now
			day = day - 1
			if day == 0 {
				day = 7
			}
		} else {
			return 0
		}
	}
	if len(c.Days) > 0 {
		ok := false
		for _, d := range c.Days {
			if d == day {
				ok = true
			}
		}
		if !ok {
			return 0
		}
	}
	return time.Duration(rem) * time.Minute
}

var (
	windowWait time.Time // instant (aléatoire) de départ dans la plage, pour étaler la charge
	bootDone   bool
)

// scheduleUpdates : appelé à chaque contact
func (a *Agent) scheduleUpdates(c *UpdCfg) {
	if c == nil || c.Mode == "" {
		return
	}
	pf := updatePending(func(p *pendingFile) { p.Cfg = *c })
	every := int64(max(c.CheckHours, 1)) * 3600
	if nowUnix()-pf.LastCheck >= every {
		a.enqueue(&a.updCheckQueued, a.checkUpdates)
		return
	}
	if len(pf.Items) == 0 {
		return
	}
	switch c.Mode {
	case "immediate":
		a.enqueue(&a.updApplyQueued, func() { a.applyUpdates("dès que disponible", 2*time.Hour) })
	case "window":
		rem := windowRemaining(*c, time.Now())
		if rem <= 0 {
			windowWait = time.Time{}
			return
		}
		if windowWait.IsZero() {
			spread := min(15*time.Minute, rem/2)
			windowWait = time.Now().Add(time.Duration(rand.Int63n(int64(spread) + 1)))
		}
		if time.Now().After(windowWait) {
			budget := windowRemaining(*c, time.Now())
			a.enqueue(&a.updApplyQueued, func() { a.applyUpdates("plage horaire", budget) })
		}
	case "shutdown":
		// rattrapage au démarrage : ce qui est encore en attente n'a pas pu être fait à l'arrêt
		// (ou macOS, qui n'offre pas de point d'accroche à l'arrêt)
		if !bootDone && uptimeSeconds() < 20*60 {
			bootDone = true
			waiting := false
			for _, it := range pf.Items {
				if !shutdownHookSupported() || it.Since < nowUnix()-uptimeSeconds() {
					waiting = true
				}
			}
			if waiting {
				a.enqueue(&a.updApplyQueued, func() { a.applyUpdates("démarrage du poste", 30*time.Minute) })
			}
		}
		bootDone = true
	}
}

// cmdShutdownHook : lancé par le système à l'arrêt / au redémarrage (script d'arrêt Windows, unité systemd)
func cmdShutdownHook() {
	setupLogging()
	cfg, err := loadConfig()
	if err != nil || cfg.Server == "" {
		return
	}
	deadline := time.Now().Add(shutdownBudget)
	// à partir d'ici l'agent ne lance plus rien ; le drapeau est effacé au démarrage suivant
	_ = os.WriteFile(shutdownFlag(), []byte(strconv.FormatInt(nowUnix(), 10)), 0o600)
	// 1. installation en cours dans l'agent : l'arrêt l'attend
	waitBusy(deadline)
	a := &Agent{cfg: cfg, client: newClient(cfg), state: newState()}
	// 2. déploiements prévus « à l'arrêt du poste »
	a.applyDeferred("arrêt du poste", deadline)
	// 3. mises à jour en mode « à l'arrêt »
	pf := loadPending()
	if pf.Cfg.Mode == "shutdown" && len(pf.Items) > 0 && time.Until(deadline) > 30*time.Second {
		log.Printf("arrêt du poste : application de %d mise(s) à jour", len(pf.Items))
		a.applyUpdates("arrêt du poste", time.Until(deadline))
	}
}
