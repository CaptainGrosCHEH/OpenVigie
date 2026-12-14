// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"crypto/sha256"
	"encoding/hex"
	"io"
	"os"
	"runtime"
	"sort"
	"strings"
	"sync"
	"time"
)

type Software struct {
	Name      string `json:"name"`
	Version   string `json:"version"`
	Publisher string `json:"publisher"`
	// System : composant du système (bibliothèque, pilote…) plutôt qu'une application ; nil = à déterminer par le serveur
	System *bool `json:"system,omitempty"`
}

// collectInventory : inventaire matériel et logiciel complet
func collectInventory() map[string]any {
	inv := map[string]any{
		"collected_at":  time.Now().Format(time.RFC3339),
		"agent_version": Version,
		"hostname":      hostname(),
		"platform":      platformName(),
		"arch":          runtime.GOARCH,
		"machine_id":    agentMachineID(),
		"network":       networkInterfaces(),
	}
	collectPlatformInventory(inv)
	sw := installedSoftware()
	sort.Slice(sw, func(i, j int) bool { return strings.ToLower(sw[i].Name) < strings.ToLower(sw[j].Name) })
	inv["software"] = sw
	swCache.Lock()
	swCache.list, swCache.at = sw, time.Now()
	swCache.Unlock()
	return inv
}

var swCache struct {
	sync.Mutex
	list []Software
	at   time.Time
}

func installedSoftwareCached() []Software {
	swCache.Lock()
	defer swCache.Unlock()
	if swCache.list == nil || time.Since(swCache.at) > 10*time.Minute {
		swCache.list, swCache.at = installedSoftware(), time.Now()
	}
	return swCache.list
}

func invalidateSoftwareCache() {
	swCache.Lock()
	swCache.list = nil
	swCache.Unlock()
}

func sha256File(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func readTrim(path string) string {
	b, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(b))
}

// cmdOut exécute une commande simple et renvoie sa sortie (vide en cas d'erreur)
func cmdOut(timeout time.Duration, name string, args ...string) string {
	r := runCmdData(plainCommand(name, args...), timeout)
	if r.Err != nil && r.Code != 0 {
		return ""
	}
	return strings.TrimSpace(r.Output)
}

// parseKV : « clé: valeur » ligne par ligne
func parseKV(s, sep string) map[string]string {
	m := map[string]string{}
	for _, l := range strings.Split(s, "\n") {
		if i := strings.Index(l, sep); i > 0 {
			k := strings.TrimSpace(l[:i])
			if _, exists := m[k]; !exists {
				m[k] = strings.TrimSpace(l[i+len(sep):])
			}
		}
	}
	return m
}

type notFoundError string

func (e notFoundError) Error() string {
	return "logiciel « " + string(e) + " » introuvable sur le poste : rien à désinstaller"
}

func errNotFound(name string) error { return notFoundError(name) }

// autoUninstallCommand : désinstallation {auto} d'un paquet du catalogue (nom contenant la valeur)
func autoUninstallCommand(name string) (string, error) { return uninstallCommandFor(name, false) }

// softwarePresent : un logiciel portant exactement ce nom est-il installé ?
func softwarePresent(name string) bool {
	ln := strings.ToLower(strings.TrimSpace(name))
	for _, s := range installedSoftwareCached() {
		if strings.ToLower(strings.TrimSpace(s.Name)) == ln {
			return true
		}
	}
	return false
}
