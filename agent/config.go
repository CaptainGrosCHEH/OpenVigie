// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"encoding/json"
	"fmt"
	"log"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

// Config : identité de l'agent (fichier lisible uniquement par root/SYSTEM)
type Config struct {
	Server  string `json:"server"`
	Token   string `json:"token"`
	AgentID string `json:"agent_id"`
	Secret  string `json:"secret"`
	// HardwareID : machine sur laquelle l'agent a été enrôlé (détection des images disque clonées)
	HardwareID string `json:"hardware_id,omitempty"`
	CAFile     string `json:"ca_file,omitempty"`
	// PinSHA256 : empreinte SHA-256 du certificat du serveur (certificat auto-signé)
	PinSHA256 string `json:"pin_sha256,omitempty"`
	// SigningKey : clé publique de signature de l'administrateur (base64 SPKI) ; non vide = mode signé
	SigningKey string `json:"signing_key,omitempty"`
}

func configPath() string { return filepath.Join(configDir(), "config.json") }
func statePath() string  { return filepath.Join(configDir(), "state.json") }

func loadConfig() (*Config, error) {
	b, err := os.ReadFile(configPath())
	if err != nil {
		return nil, err
	}
	var c Config
	if err := json.Unmarshal(b, &c); err != nil {
		return nil, fmt.Errorf("config.json invalide : %w", err)
	}
	return &c, nil
}

func saveConfig(c *Config) error {
	if err := os.MkdirAll(configDir(), 0o700); err != nil {
		return err
	}
	b, _ := json.MarshalIndent(c, "", "  ")
	tmp := configPath() + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	if err := os.Rename(tmp, configPath()); err != nil {
		return err
	}
	secureDir(configDir())
	return nil
}

// State : données de fonctionnement persistées entre redémarrages
type State struct {
	mu            sync.Mutex
	LastInventory int64            `json:"last_inventory"`
	InvVersion    string           `json:"inventory_version"`
	SoftwareHash  string           `json:"software_hash"`
	LastSwCheck   int64            `json:"last_software_check"`
	PolicyHash    string           `json:"policy_hash"`
	LastPolicy    int64            `json:"last_policy"`
	RustdeskHash  string           `json:"rustdesk_hash"`
	FailedAt      map[string]int64 `json:"failed_at"`
}

func newState() *State {
	s := &State{FailedAt: map[string]int64{}}
	if b, err := os.ReadFile(statePath()); err == nil {
		_ = json.Unmarshal(b, s)
	}
	if s.FailedAt == nil {
		s.FailedAt = map[string]int64{}
	}
	return s
}

func (s *State) save() {
	s.mu.Lock()
	defer s.mu.Unlock()
	b, _ := json.Marshal(s)
	_ = os.WriteFile(statePath(), b, 0o600)
}

// ---- journalisation avec rotation simple -------------------------------

type rotatingWriter struct {
	mu   sync.Mutex
	path string
	f    *os.File
	size int64
}

func (w *rotatingWriter) Write(p []byte) (int, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	if w.f == nil || w.size > 5<<20 {
		if w.f != nil {
			w.f.Close()
			_ = os.Rename(w.path, w.path+".1")
		}
		f, err := os.OpenFile(w.path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
		if err != nil {
			return len(p), nil
		}
		st, _ := f.Stat()
		w.f, w.size = f, st.Size()
	}
	n, err := w.f.Write(p)
	w.size += int64(n)
	return n, err
}

func setupLogging() {
	_ = os.MkdirAll(configDir(), 0o700)
	w := &rotatingWriter{path: filepath.Join(configDir(), "agent.log")}
	log.SetOutput(teeWriter{w})
	log.SetFlags(log.LstdFlags)
}

// teeWriter écrit dans le journal puis, si possible, sur la console
// (sans console — tâche planifiée — l'écriture sur stdout échoue et est ignorée)
type teeWriter struct{ file *rotatingWriter }

func (t teeWriter) Write(p []byte) (int, error) {
	_, _ = t.file.Write(p)
	_, _ = os.Stdout.Write(p)
	return len(p), nil
}

func logPath() string { return filepath.Join(configDir(), "agent.log") }

// logTail renvoie les dernières lignes du journal de l'agent
func logTail(lines int) string {
	f, err := os.Open(logPath())
	if err != nil {
		return "journal introuvable : " + err.Error()
	}
	defer f.Close()
	st, _ := f.Stat()
	const max = 256 << 10
	off := st.Size() - max
	if off < 0 {
		off = 0
	}
	buf := make([]byte, st.Size()-off)
	_, _ = f.ReadAt(buf, off)
	all := strings.Split(strings.TrimRight(string(buf), "\n"), "\n")
	if len(all) > lines {
		all = all[len(all)-lines:]
	}
	return strings.Join(all, "\n")
}

func nowUnix() int64 { return time.Now().Unix() }
