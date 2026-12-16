// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Protection des installations contre l'extinction du poste, et installations différées à l'arrêt.
//
//  - busy.json : installations en cours. Réécrit toutes les 20 s tant qu'une installation tourne ;
//    le script d'arrêt (shutdown-hook) attend qu'il disparaisse avant de laisser le poste s'éteindre.
//    Linux : un verrou systemd-inhibit bloque en plus l'arrêt demandé depuis le bureau (message affiché).
//  - Au démarrage, un busy.json laissé par un autre processus signale une installation interrompue
//    (poste coupé net, agent tué) : elle est signalée à la console puis relancée.
//  - deferred.json : déploiements « à l'arrêt du poste », exécutés par le script d'arrêt
//    (rattrapés au démarrage suivant s'ils n'ont pas pu l'être, et toujours au démarrage sous macOS).
//  - shutdown.flag : écrit par le script d'arrêt ; l'agent ne lance plus d'installation à partir de là.

import (
	"encoding/json"
	"log"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

type busyEntry struct {
	Name      string `json:"name"`
	Action    string `json:"action"`
	PackageID int64  `json:"package_id"`
	Task      *Task  `json:"task,omitempty"` // tâche ponctuelle (reprogrammée par le serveur si interrompue)
	Since     int64  `json:"since"`
}

type busyFile struct {
	PID     int                  `json:"pid"`
	Updated int64                `json:"updated"`
	Items   map[string]busyEntry `json:"items"`
}

var busy struct {
	sync.Mutex
	items map[string]busyEntry
	seq   int
	stop  chan struct{}
}

func busyPath() string     { return filepath.Join(configDir(), "busy.json") }
func shutdownFlag() string { return filepath.Join(configDir(), "shutdown.flag") }

func writeBusyLocked() {
	if len(busy.items) == 0 {
		_ = os.Remove(busyPath())
		return
	}
	b, _ := json.Marshal(busyFile{PID: os.Getpid(), Updated: nowUnix(), Items: busy.items})
	tmp := busyPath() + ".tmp"
	if os.WriteFile(tmp, b, 0o600) == nil {
		_ = os.Rename(tmp, busyPath())
	}
}

// beginBusy déclare une installation en cours ; la fonction renvoyée la termine
func beginBusy(name, action string, pkgID int64, t *Task) func() {
	busy.Lock()
	defer busy.Unlock()
	if busy.items == nil {
		busy.items = map[string]busyEntry{}
	}
	busy.seq++
	key := strconv.Itoa(busy.seq)
	busy.items[key] = busyEntry{Name: name, Action: action, PackageID: pkgID, Task: t, Since: nowUnix()}
	writeBusyLocked()
	if busy.stop == nil {
		busy.stop = make(chan struct{})
		go busyKeeper(busy.stop)
	}
	inhibitUpdate(busyReasonLocked())
	return func() {
		busy.Lock()
		defer busy.Unlock()
		delete(busy.items, key)
		writeBusyLocked()
		if len(busy.items) == 0 && busy.stop != nil {
			close(busy.stop)
			busy.stop = nil
		}
		inhibitUpdate(busyReasonLocked())
	}
}

// busyCount : installations en cours dans ce processus
func busyCount() int {
	busy.Lock()
	defer busy.Unlock()
	return len(busy.items)
}

func busyReasonLocked() string {
	var names []string
	for _, e := range busy.items {
		verb := "Installation"
		if e.Action == "uninstall" {
			verb = "Désinstallation"
		} else if e.Action == "update" {
			verb = "Mise à jour"
		}
		names = append(names, verb+" de "+e.Name)
	}
	sort.Strings(names)
	if len(names) == 0 {
		return ""
	}
	return strings.Join(names, ", ") + " en cours — merci de patienter avant d'éteindre"
}

// busyKeeper : rafraîchit busy.json (un fichier figé depuis plus de 90 s est considéré abandonné)
func busyKeeper(stop chan struct{}) {
	t := time.NewTicker(20 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-stop:
			return
		case <-t.C:
			busy.Lock()
			writeBusyLocked()
			busy.Unlock()
		}
	}
}

// readBusy : installations en cours dans un autre processus (fichier vivant)
func readBusy() (*busyFile, bool) {
	b, err := os.ReadFile(busyPath())
	if err != nil {
		return nil, false
	}
	var f busyFile
	if json.Unmarshal(b, &f) != nil || len(f.Items) == 0 {
		return nil, false
	}
	return &f, nowUnix()-f.Updated < 90
}

// waitBusy : appelé par le script d'arrêt — attend la fin des installations de l'agent
func waitBusy(deadline time.Time) {
	logged := false
	for time.Now().Before(deadline) {
		f, alive := readBusy()
		if !alive || f.PID == os.Getpid() {
			if logged {
				log.Printf("arrêt du poste : installation terminée, l'arrêt continue")
			}
			return
		}
		if !logged {
			var names []string
			for _, e := range f.Items {
				names = append(names, e.Name)
			}
			log.Printf("arrêt du poste : attente de la fin de l'installation en cours (%s)", strings.Join(names, ", "))
			logged = true
		}
		time.Sleep(3 * time.Second)
	}
	log.Printf("arrêt du poste : délai dépassé, l'installation en cours risque d'être interrompue")
}

// shuttingDown : le script d'arrêt a commencé (ne plus lancer d'installation)
func shuttingDown() bool {
	st, err := os.Stat(shutdownFlag())
	return err == nil && time.Since(st.ModTime()) < 30*time.Minute
}

// recoverInterrupted : au démarrage de l'agent, signale (et relance) les installations interrompues
func (a *Agent) recoverInterrupted() {
	_ = os.Remove(shutdownFlag())
	b, err := os.ReadFile(busyPath())
	if err != nil {
		return
	}
	_ = os.Remove(busyPath())
	var f busyFile
	if json.Unmarshal(b, &f) != nil || len(f.Items) == 0 || f.PID == os.Getpid() {
		return
	}
	why := "interrompue par un arrêt brutal de l'agent"
	if f.Updated < nowUnix()-uptimeSeconds() {
		why = "interrompue par l'extinction du poste"
	}
	var items []reportItem
	for _, e := range f.Items {
		msg := "Opération " + why + " (" + time.Unix(e.Since, 0).Format("02/01 15:04") + ") — nouvelle tentative automatique."
		log.Printf("%s %s : %s", e.Action, e.Name, msg)
		switch {
		case e.Task != nil:
			// code -5 : le serveur reprogramme lui-même les installations et mises à jour ponctuelles
			id := e.Task.ID
			go func() { _ = a.reportTask(id, "failed", -5, msg) }()
		case e.PackageID > 0:
			// déploiement de groupe : la politique le relancera d'elle-même
			items = append(items, reportItem{PackageID: e.PackageID, Action: e.Action, Result: "interrupted", ExitCode: -5, Output: msg})
		}
	}
	if len(items) > 0 {
		if _, err := a.client.post("report", map[string]any{"items": items}); err != nil {
			log.Printf("compte rendu d'interruption : %v", err)
		}
	}
}

// ---- installations différées à l'arrêt du poste ------------------------------------------

type deferredItem struct {
	Package Package `json:"package"`
	Since   int64   `json:"since"`
}

type deferredFile struct {
	Items map[string]deferredItem `json:"items"`
}

var deferredMu sync.Mutex

func deferredPath() string { return filepath.Join(configDir(), "deferred.json") }

func loadDeferred() *deferredFile {
	d := &deferredFile{}
	if b, err := os.ReadFile(deferredPath()); err == nil {
		_ = json.Unmarshal(b, d)
	}
	if d.Items == nil {
		d.Items = map[string]deferredItem{}
	}
	return d
}

func (d *deferredFile) save() {
	if len(d.Items) == 0 {
		_ = os.Remove(deferredPath())
		return
	}
	b, _ := json.Marshal(d)
	tmp := deferredPath() + ".tmp"
	if os.WriteFile(tmp, b, 0o600) == nil {
		_ = os.Rename(tmp, deferredPath())
	}
}

// setDeferred remplace la liste (recalculée à chaque passage de la politique)
func setDeferred(items map[string]Package) {
	deferredMu.Lock()
	defer deferredMu.Unlock()
	d := loadDeferred()
	next := map[string]deferredItem{}
	for k, p := range items {
		since := nowUnix()
		if old, ok := d.Items[k]; ok {
			since = old.Since
		}
		next[k] = deferredItem{Package: p, Since: since}
	}
	d.Items = next
	d.save()
}

// applyDeferred exécute les déploiements différés (arrêt du poste, ou rattrapage au démarrage)
func (a *Agent) applyDeferred(trigger string, deadline time.Time) {
	deferredMu.Lock()
	d := loadDeferred()
	deferredMu.Unlock()
	if len(d.Items) == 0 {
		return
	}
	keys := make([]string, 0, len(d.Items))
	for k := range d.Items {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	log.Printf("déploiements différés (%s) : %d", trigger, len(keys))
	invalidateSoftwareCache()
	var items []reportItem
	for _, k := range keys {
		if time.Now().After(deadline) {
			log.Printf("déploiements différés : temps imparti écoulé, la suite au prochain arrêt")
			break
		}
		p := d.Items[k].Package
		want := p.Action != "uninstall"
		known, present := detect(&p)
		if known && present == want {
			items = append(items, reportItem{PackageID: p.ID, Action: p.Action, Result: "compliant"})
		} else {
			done := beginBusy(p.Name, p.Action, p.ID, nil)
			r := a.execPackage(&p, p.Action, nil)
			done()
			res := "success"
			if r.Err != nil || !exitOK(r.Code) {
				res = "failed"
			} else if known {
				invalidateSoftwareCache()
				if _, now := detect(&p); now != want {
					res = "failed"
					r.Output += "\n[commande terminée mais la détection ne confirme pas le résultat]"
				}
			}
			log.Printf("différé %s %s → %s (code %d)", p.Action, p.Name, res, r.Code)
			items = append(items, reportItem{PackageID: p.ID, Action: p.Action, Result: res, ExitCode: r.Code, Output: r.Output, Trigger: trigger})
		}
		deferredMu.Lock()
		cur := loadDeferred()
		delete(cur.Items, k)
		cur.save()
		deferredMu.Unlock()
	}
	if len(items) > 0 {
		if a.light != nil {
			a.softwareChanged()
		}
		if _, err := a.client.post("report", map[string]any{"items": items}); err != nil {
			log.Printf("compte rendu des déploiements différés : %v", err)
		}
	}
}

var deferBootDone bool

// deferredAtBoot : rattrapage au démarrage de ce qui n'a pas pu être fait à l'arrêt (macOS : toujours)
func (a *Agent) deferredAtBoot() {
	if deferBootDone {
		return
	}
	deferBootDone = true
	if uptimeSeconds() > 20*60 {
		return
	}
	deferredMu.Lock()
	d := loadDeferred()
	deferredMu.Unlock()
	boot := nowUnix() - uptimeSeconds()
	late := false
	for _, it := range d.Items {
		if !shutdownHookSupported() || it.Since < boot {
			late = true
		}
	}
	if late {
		a.applyDeferred("démarrage du poste", time.Now().Add(30*time.Minute))
	}
}
