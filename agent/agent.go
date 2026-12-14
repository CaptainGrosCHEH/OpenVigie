// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"math/rand"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type Task struct {
	ID      int64          `json:"id"`
	Type    string         `json:"type"`
	Payload map[string]any `json:"payload"`
	Package *Package       `json:"package"`
	Blob    string         `json:"blob"` // commande signée (mode signé)
	Sig     string         `json:"sig"`
}

type Package struct {
	ID           int64  `json:"id"`
	Name         string `json:"name"`
	Version      string `json:"version"`
	HasFile      bool   `json:"has_file"`
	FileName     string `json:"file_name"`
	SHA256       string `json:"sha256"`
	Size         int64  `json:"size"`
	InstallCmd   string `json:"install_cmd"`
	UninstallCmd string `json:"uninstall_cmd"`
	DetectType   string `json:"detect_type"`
	DetectValue  string `json:"detect_value"`
	Action       string `json:"action"`
	Kind         string `json:"kind"`
	Shell        string `json:"shell"`
	State        string `json:"state"`
	AutoUpdate   bool   `json:"auto_update"`   // « Maintenir à jour »
	UpdateCheck  string `json:"update_check"`  // commande : code 0 + repère dans la sortie = mise à jour disponible
	UpdateMarker string `json:"update_marker"` //
	UpdateCmd    string `json:"update_cmd"`    // commande de mise à jour (vide = relancer l'installeur)
	Timing       string `json:"timing"`        // immediate | shutdown (déploiement à l'arrêt du poste)
	Manifest     string `json:"manifest"`      // définition signée (mode signé)
	Sig          string `json:"sig"`
}

type RustdeskCfg struct {
	Host     string `json:"host"`
	Relay    string `json:"relay"`
	API      string `json:"api"`
	Key      string `json:"key"`
	Password string `json:"password"`
	Hash     string `json:"hash"`
	Blob     string `json:"blob"`
	Sig      string `json:"sig"`
}

type UpdateInfo struct {
	Blob    string `json:"blob"`
	Sig     string `json:"sig"`
	Version string `json:"version"`
	SHA256  string `json:"sha256"`
	Size    int64  `json:"size"`
}

type HeartbeatResp struct {
	OK             bool         `json:"ok"`
	Interval       int          `json:"interval"`
	PolicyInterval int          `json:"policy_interval"`
	InventoryHours int          `json:"inventory_hours"`
	Spread         int          `json:"spread"` // étalement (s) des déploiements déclenchés pour tout le parc
	PolicyHash     string       `json:"policy_hash"`
	Tasks          []Task       `json:"tasks"`
	Rustdesk       *RustdeskCfg `json:"rustdesk"`
	Update         *UpdateInfo  `json:"update"`
	WatchServices  []string     `json:"watch_services"`
	Cancel         []int64      `json:"cancel"`
	Updates        *UpdCfg      `json:"updates"`
	Signing        *SigningInfo `json:"signing"`
	Processes      bool         `json:"processes"` // la console affiche la liste des processus : l'envoyer
}

type Agent struct {
	cfg     *Config
	client  *Client
	state   *State
	jobs    chan func() // travaux longs, un à la fois (installations, scripts, politique)
	light   chan func() // travaux courts, jamais bloqués par une installation (inventaire, journal…)
	running sync.Map    // tâches en cours : id → canal d'annulation
	aborted sync.Map    // tâches annulées avant leur démarrage

	policyQueued    atomic.Bool
	wantProcesses   atomic.Bool
	inventoryQueued atomic.Bool
	rustdeskQueued  atomic.Bool
	updateQueued    atomic.Bool
	refreshQueued   atomic.Bool
	updCheckQueued  atomic.Bool
	updApplyQueued  atomic.Bool
	seenTasks       sync.Map

	watch []string
}

func cmdRun() {
	migrateLegacyConfig() // ParcAdmin → OpenVigie : configuration déplacée
	setupLogging()
	if migrateLegacyService() { // ancien service remplacé par le nouveau
		return
	}
	if supervise() { // Windows : processus superviseur
		return
	}
	cleanupOldBinary()
	log.Printf("OpenVigie Agent %s démarré (%s/%s)", Version, platformName(), runtime.GOARCH)
	var cfg *Config
	for {
		c, err := loadConfig()
		if err == nil && c.Server != "" {
			cfg = c
			break
		}
		log.Printf("configuration absente (%v) — nouvelle tentative dans 60 s", err)
		time.Sleep(60 * time.Second)
	}
	// image disque contenant un agent déjà enrôlé : ce poste prend sa propre identité
	if checkCloned(cfg) {
		for _, f := range []string{"state.json", "deferred.json", "busy.json", "updates.json"} {
			_ = os.Remove(filepath.Join(configDir(), f))
		}
		for cfg.AgentID == "" {
			if cfg.Token == "" {
				log.Printf("poste cloné sans jeton d'enrôlement : réinstallez l'agent (--token)")
				time.Sleep(10 * time.Minute)
				continue
			}
			if err := enroll(cfg); err != nil {
				log.Printf("enrôlement du poste cloné : %v — nouvel essai dans 2 min", err)
				time.Sleep(2 * time.Minute)
				continue
			}
			_ = saveConfig(cfg)
			log.Printf("poste enrôlé sous sa propre identité : %s", cfg.AgentID)
		}
	}
	a := &Agent{cfg: cfg, client: newClient(cfg), state: newState(), jobs: make(chan func(), 64), light: make(chan func(), 32)}
	go ensureShutdownHook() // installations et mises à jour à l'arrêt du poste, attente des installations en cours
	go a.recoverInterrupted()
	go registerUninstallEntry() // « Applications installées » (Windows), version tenue à jour
	go a.worker(a.jobs)
	go a.worker(a.light)
	a.loop()
}

func (a *Agent) worker(q chan func()) {
	for job := range q {
		func() {
			defer func() {
				if r := recover(); r != nil {
					log.Printf("erreur interne : %v", r)
				}
			}()
			job()
		}()
	}
}

// enqueue ajoute un travail si le même type n'est pas déjà en file
func (a *Agent) enqueue(flag *atomic.Bool, job func()) { a.enqueueTo(a.jobs, flag, job) }

func (a *Agent) enqueueTo(q chan func(), flag *atomic.Bool, job func()) {
	if flag != nil && !flag.CompareAndSwap(false, true) {
		return
	}
	select {
	case q <- func() {
		if flag != nil {
			defer flag.Store(false)
		}
		job()
	}:
	default:
		if flag != nil {
			flag.Store(false)
		}
		log.Printf("file de travaux pleine")
	}
}

func (a *Agent) loop() {
	interval := 60 * time.Second
	failures := 0
	for {
		if retired.Load() { // désinstallation en cours : plus aucun contact (ni réenrôlement)
			time.Sleep(10 * time.Second)
			continue
		}
		hb := buildHeartbeat(a.cfg, a.state)
		hb["services"] = servicesStatus(a.watch)
		if a.wantProcesses.Load() { // seulement pendant qu'un technicien regarde la liste
			hb["processes"] = processSnapshot()
		}
		body, err := a.client.post("heartbeat", hb)
		if err != nil {
			failures++
			if errors.Is(err, errUnauthorized) && a.cfg.Token != "" {
				log.Printf("%v — réenrôlement", err)
				if e := enroll(a.cfg); e == nil {
					_ = saveConfig(a.cfg)
					a.client = newClient(a.cfg)
					continue
				} else {
					log.Printf("réenrôlement impossible : %v", e)
				}
			} else {
				log.Printf("heartbeat : %v", err)
			}
			wait := time.Duration(min(failures*15, 300)) * time.Second
			time.Sleep(wait)
			continue
		}
		failures = 0
		var r HeartbeatResp
		if err := json.Unmarshal(body, &r); err != nil || !r.OK {
			log.Printf("réponse heartbeat invalide : %v", err)
			time.Sleep(interval)
			continue
		}
		a.wantProcesses.Store(r.Processes)
		if !r.Processes {
			resetProcessSamples()
		}
		if r.Interval >= 3 {
			interval = time.Duration(r.Interval) * time.Second
		}
		a.watch = r.WatchServices
		a.handle(&r)
		time.Sleep(jitter(interval))
	}
}

func (a *Agent) handle(r *HeartbeatResp) {
	a.syncSigning(r.Signing) // avant tout le reste : la clé détermine ce qui est accepté
	for _, id := range r.Cancel {
		a.aborted.Store(id, true)
		if c, ok := a.running.Load(id); ok {
			log.Printf("arrêt demandé pour la tâche #%d", id)
			func() { defer func() { recover() }(); close(c.(chan struct{})) }()
		}
	}
	for _, t := range r.Tasks {
		t := t
		if _, dup := a.seenTasks.LoadOrStore(t.ID, true); dup {
			continue
		}
		switch t.Type {
		case "package", "script", "uninstall_software", "update":
			a.enqueue(nil, func() { a.runTask(t) })
		default:
			a.enqueueTo(a.light, nil, func() { a.runTask(t) })
		}
	}
	if r.Update != nil && r.Update.Version != Version {
		u := *r.Update
		if err := trustedRelease(a.cfg, u); err != nil {
			logOnce("upd"+u.Version, fmt.Sprintf("mise à jour de l'agent vers %s refusée : %v (version à approuver dans la console)", u.Version, err))
			r.Update = nil
		}
	}
	if r.Update != nil && r.Update.Version != Version {
		u := *r.Update
		// file des travaux courts : une installation en cours ne bloque pas la mise à jour
		a.enqueueTo(a.light, &a.updateQueued, func() { a.selfUpdate(u) })
	}
	if r.Rustdesk != nil && r.Rustdesk.Hash != a.state.RustdeskHash && time.Now().After(rdRetryAfter) {
		cfg := trustedRustdesk(a.cfg, *r.Rustdesk)
		a.enqueue(&a.rustdeskQueued, func() { a.applyRustdesk(cfg) })
	}
	invEvery := int64(max(r.InventoryHours, 1)) * 3600
	// inventaire complet : à l'échéance, ou juste après une mise à jour de l'agent
	if nowUnix()-a.state.LastInventory >= invEvery || a.state.InvVersion != Version {
		a.enqueueTo(a.light, &a.inventoryQueued, a.sendInventory)
	} else if nowUnix()-a.state.LastSwCheck >= softwareCheckEvery {
		// contrôle léger : la liste des logiciels a-t-elle changé (installation par l'utilisateur, mise à jour auto…) ?
		a.enqueueTo(a.light, &a.inventoryQueued, a.checkSoftware)
	}
	polEvery := int64(max(r.PolicyInterval, 1)) * 60
	switch {
	case r.PolicyHash != a.state.PolicyHash && a.state.PolicyHash != "" && r.Spread > 0:
		// nouvelle affectation : chaque poste attend un délai aléatoire pour ne pas saturer le serveur
		if a.policyQueued.CompareAndSwap(false, true) {
			wait := time.Duration(rand.Intn(r.Spread+1)) * time.Second
			log.Printf("politique modifiée : application dans %s", wait.Round(time.Second))
			time.AfterFunc(wait, func() {
				a.policyQueued.Store(false)
				a.enqueue(&a.policyQueued, a.runPolicy)
			})
		}
	case r.PolicyHash != a.state.PolicyHash || nowUnix()-a.state.LastPolicy >= polEvery:
		a.enqueue(&a.policyQueued, a.runPolicy)
	}
	a.scheduleUpdates(r.Updates)
}

func (a *Agent) sendInventory() { _ = a.postInventory() }

func (a *Agent) postInventory() error {
	start := time.Now()
	inv := collectInventory()
	if _, err := a.client.post("inventory", inv); err != nil {
		log.Printf("envoi inventaire : %v", err)
		return err
	}
	a.state.LastInventory = nowUnix()
	a.state.LastSwCheck = nowUnix()
	a.state.InvVersion = Version
	if sw, ok := inv["software"].([]Software); ok {
		a.state.SoftwareHash = softwareHash(sw)
	}
	a.state.save()
	log.Printf("inventaire envoyé (%s)", time.Since(start).Round(time.Second))
	return nil
}

func buildHeartbeat(cfg *Config, st *State) map[string]any {
	name, ver := osInfo()
	installed, rid := rustdeskStatus()
	hb := map[string]any{
		"hostname":      hostname(),
		"platform":      platformName(),
		"os_name":       name,
		"os_version":    ver,
		"arch":          runtime.GOARCH,
		"agent_version": Version,
		"signing_fp":    keyFingerprint(signingKey(cfg)),
		"ip":            primaryIP(cfg.Server),
		"mac":           primaryMAC(cfg.Server),
		"logged_user":   loggedUserCached(),
		"ad_dn":         adDNCached(),
		"uptime":        uptimeSeconds(),
		"rustdesk":      map[string]any{"installed": installed, "id": rid, "hash": st.RustdeskHash, "apply_log": takeRustdeskApplyLog()},
	}
	for k, v := range heartbeatMetrics() {
		hb[k] = v
	}
	return hb
}

func servicesStatus(names []string) map[string]bool {
	out := map[string]bool{}
	for _, n := range names {
		if n = strings.TrimSpace(n); n != "" {
			out[n] = serviceRunning(n)
		}
	}
	return out
}

// ---- utilitaires réseau / divers ----------------------------------------

func hostname() string {
	h, _ := os.Hostname()
	return h
}

func serverHostPort(server string) string {
	u, err := url.Parse(server)
	if err != nil {
		return "8.8.8.8:80"
	}
	port := u.Port()
	if port == "" {
		port = "443"
		if u.Scheme == "http" {
			port = "80"
		}
	}
	return net.JoinHostPort(u.Hostname(), port)
}

// primaryIP : adresse locale utilisée pour joindre le serveur (aucun paquet envoyé)
func primaryIP(server string) string {
	c, err := net.DialTimeout("udp", serverHostPort(server), 2*time.Second)
	if err != nil {
		return ""
	}
	defer c.Close()
	return c.LocalAddr().(*net.UDPAddr).IP.String()
}

func primaryMAC(server string) string {
	ip := primaryIP(server)
	ifs, _ := net.Interfaces()
	for _, i := range ifs {
		addrs, _ := i.Addrs()
		for _, ad := range addrs {
			if n, ok := ad.(*net.IPNet); ok && n.IP.String() == ip {
				return i.HardwareAddr.String()
			}
		}
	}
	return ""
}

func networkInterfaces() []map[string]any {
	var out []map[string]any
	ifs, _ := net.Interfaces()
	for _, i := range ifs {
		if i.Flags&net.FlagLoopback != 0 || len(i.HardwareAddr) == 0 {
			continue
		}
		var ips []string
		addrs, _ := i.Addrs()
		for _, ad := range addrs {
			if n, ok := ad.(*net.IPNet); ok {
				ips = append(ips, n.String())
			}
		}
		out = append(out, map[string]any{"name": i.Name, "mac": i.HardwareAddr.String(), "ips": ips,
			"up": i.Flags&net.FlagUp != 0})
	}
	return out
}

var userCache struct {
	sync.Mutex
	v  string
	at time.Time
}

func loggedUserCached() string {
	userCache.Lock()
	defer userCache.Unlock()
	if time.Since(userCache.at) > 5*time.Minute {
		userCache.v = loggedUser()
		userCache.at = time.Now()
	}
	return userCache.v
}

// metric arrondit au dixième ; une valeur négative signifie « non disponible »
func metric(f float64) any {
	if f < 0 {
		return nil
	}
	return float64(int64(f*10+0.5)) / 10
}

var dnCache struct {
	sync.Mutex
	v  string
	at time.Time
}

// refreshOU : bouton « Actualiser l'OU » — réapplique les stratégies de groupe puis relit l'emplacement AD
func refreshOU() (string, string) {
	if platformName() != "windows" {
		return "", "Emplacement AD remonté uniquement par les postes Windows (les autres sont rattachés par la synchronisation LDAP du serveur)."
	}
	out := gpupdateOutput()
	dn := adDN()
	dnCache.Lock()
	dnCache.v, dnCache.at = dn, time.Now()
	dnCache.Unlock()
	if dn == "" {
		return "", out + "\nAucun emplacement Active Directory : le poste n'est pas dans un domaine, ou le contrôleur de domaine est injoignable."
	}
	return dn, "OU : " + dn + "\n\n" + out
}

// adDNCached : emplacement AD du poste (Windows), relu toutes les 10 minutes
func adDNCached() string {
	dnCache.Lock()
	defer dnCache.Unlock()
	if time.Since(dnCache.at) > 10*time.Minute {
		dnCache.v, dnCache.at = adDN(), time.Now()
	}
	return dnCache.v
}

// softwareChanged : après une installation/désinstallation réussie, la console doit le voir tout de suite
func (a *Agent) softwareChanged() {
	invalidateSoftwareCache()
	resetRustdeskCache()
	a.enqueueTo(a.light, &a.refreshQueued, func() {
		time.Sleep(15 * time.Second) // laisse l'installeur finaliser (services, registre)
		a.sendInventory()
	})
}

// fréquence du contrôle léger de la liste des logiciels
const softwareCheckEvery = 30 * 60

func softwareHash(list []Software) string {
	keys := make([]string, 0, len(list))
	for _, s := range list {
		keys = append(keys, strings.ToLower(s.Name)+"\x00"+s.Version)
	}
	sort.Strings(keys)
	h := sha256.Sum256([]byte(strings.Join(keys, "\n")))
	return hex.EncodeToString(h[:])
}

func (a *Agent) checkSoftware() {
	invalidateSoftwareCache()
	h := softwareHash(installedSoftwareCached())
	a.state.LastSwCheck = nowUnix()
	if h != a.state.SoftwareHash {
		log.Printf("liste des logiciels modifiée : envoi de l'inventaire")
		a.sendInventory()
		return
	}
	a.state.save()
}

// jitter : ±10 % sur l'intervalle, pour que les postes démarrés ensemble ne contactent pas le serveur en même temps
func jitter(d time.Duration) time.Duration {
	if d <= 0 {
		return d
	}
	return d - d/10 + time.Duration(rand.Int63n(int64(d/5)+1))
}
