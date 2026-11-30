// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"encoding/base64"
	"encoding/json"
	"fmt"
	"log"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"
)

var rdCache struct {
	sync.Mutex
	installed bool
	id        string
	at        time.Time
}

var rdIDRe = regexp.MustCompile(`\b\d{6,12}\b`)

// rustdeskStatus : présence de RustDesk et identifiant.
// Cache de 10 min une fois l'identifiant connu, 1 min sinon (installation récente, service qui démarre).
func rustdeskStatus() (bool, string) {
	rdCache.Lock()
	defer rdCache.Unlock()
	ttl := time.Minute
	if rdCache.id != "" {
		ttl = 10 * time.Minute
	}
	if !rdCache.at.IsZero() && time.Since(rdCache.at) < ttl {
		return rdCache.installed, rdCache.id
	}
	rdCache.at = time.Now()
	path := rustdeskPath()
	if path == "" {
		rdCache.installed, rdCache.id = false, ""
		return false, ""
	}
	rdCache.installed = true
	r := runCmd(rustdeskCommand(path, "--get-id"), 20*time.Second)
	if m := rdIDRe.FindString(r.Output); m != "" {
		rdCache.id = m
	} else if id := rustdeskIDFromConfig(); id != "" {
		rdCache.id = id
	} else {
		log.Printf("RustDesk présent (%s) mais identifiant non lu : %q", path, truncateText(r.Output, 200))
	}
	return true, rdCache.id
}

var rdTomlID = regexp.MustCompile(`(?m)^\s*id\s*=\s*['"](\d{6,12})['"]`)

// rustdeskIDFromConfig : lecture de l'identifiant dans RustDesk.toml (service ou utilisateurs)
func rustdeskIDFromConfig() string {
	for _, pattern := range rustdeskConfigFiles() {
		files, _ := filepath.Glob(pattern)
		for _, f := range files {
			if b, err := os.ReadFile(f); err == nil {
				if m := rdTomlID.FindSubmatch(b); m != nil {
					return string(m[1])
				}
			}
		}
	}
	return ""
}

func truncateText(s string, n int) string {
	if len(s) > n {
		return s[:n] + "…"
	}
	return s
}

func resetRustdeskCache() {
	rdCache.Lock()
	rdCache.at = time.Time{}
	rdCache.Unlock()
}

// configString : format « Exporter la configuration du serveur » de RustDesk
// (JSON encodé en base64 puis inversé)
func rustdeskConfigString(c RustdeskCfg) string {
	b, _ := json.Marshal(map[string]string{"host": c.Host, "relay": c.Relay, "api": c.API, "key": c.Key})
	s := []rune(base64.StdEncoding.EncodeToString(b))
	for i, j := 0, len(s)-1; i < j; i, j = i+1, j-1 {
		s[i], s[j] = s[j], s[i]
	}
	return string(s)
}

// journal de la dernière application, transmis au serveur au contact suivant
var rdApply struct {
	sync.Mutex
	log string
}

func takeRustdeskApplyLog() string {
	rdApply.Lock()
	defer rdApply.Unlock()
	l := rdApply.log
	rdApply.log = ""
	return l
}

func (a *Agent) applyRustdesk(c RustdeskCfg) {
	path := rustdeskPath()
	if path == "" {
		return
	}
	var report []string
	ok := true
	if c.Host != "" {
		log.Printf("application de la configuration RustDesk (%s)", c.Host)
		r := runCmd(rustdeskCommand(path, "--config", rustdeskConfigString(c)), 30*time.Second)
		report = append(report, fmt.Sprintf("--config %s : code %d %s", c.Host, r.Code, strings.TrimSpace(r.Output)))
		if r.Code != 0 {
			ok = false
		}
	}
	if c.Password != "" {
		log.Printf("application du mot de passe permanent RustDesk")
		r := runCmd(rustdeskCommand(path, "--password", c.Password), 30*time.Second)
		report = append(report, fmt.Sprintf("--password : code %d %s", r.Code, strings.TrimSpace(r.Output)))
		if r.Code != 0 {
			ok = false
		}
	}
	rustdeskRestartService()
	report = append(report, time.Now().Format("02/01/2006 15:04:05")+" — "+map[bool]string{true: "appliqué", false: "ÉCHEC (nouvel essai dans 10 min)"}[ok])
	rdApply.Lock()
	rdApply.log = strings.Join(report, "\n")
	rdApply.Unlock()
	log.Printf("RustDesk : %s", strings.Join(report, " | "))
	if ok {
		a.state.RustdeskHash = c.Hash
		a.state.save()
	} else {
		rdRetryAfter = time.Now().Add(10 * time.Minute)
	}
	resetRustdeskCache()
}

// rdRetryAfter : évite de relancer RustDesk à chaque contact quand l'application échoue
var rdRetryAfter time.Time
