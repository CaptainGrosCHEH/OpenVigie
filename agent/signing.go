// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Signature : l'agent retient la clé publique de l'administrateur (ECDSA P-256) et refuse ensuite
// tout script, commande, logiciel, mise à jour de l'agent ou configuration RustDesk non signés par elle.
// La clé ne peut changer que par une déclaration signée par la clé précédente (ou localement : signing-reset).

import (
	"crypto/ecdsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"math/big"
	"os"
	"runtime"
	"strings"
	"sync"
	"time"
)

type SigningInfo struct {
	Pub   string        `json:"pub"`
	Chain []SignedBlock `json:"chain"`
}

type SignedBlock struct {
	Blob string `json:"blob"`
	Sig  string `json:"sig"`
}

type envelope struct {
	V       int             `json:"v"`
	Kind    string          `json:"kind"`
	Data    json.RawMessage `json:"data"`
	Targets []string        `json:"targets"`
	Nonce   string          `json:"nonce"`
	Iat     int64           `json:"iat"`
	Exp     int64           `json:"exp"`
}

var signingMu sync.Mutex

func signingKey(cfg *Config) string {
	signingMu.Lock()
	defer signingMu.Unlock()
	return cfg.SigningKey
}

func strictMode(cfg *Config) bool { return signingKey(cfg) != "" }

// keyFingerprint : 32 premiers caractères hexadécimaux du SHA-256 de la clé (comme la console)
func keyFingerprint(pub string) string {
	der, err := base64.StdEncoding.DecodeString(pub)
	if pub == "" || err != nil {
		return ""
	}
	h := sha256.Sum256(der)
	return hex.EncodeToString(h[:])[:32]
}

func verifySig(pub, blob, sig string) bool {
	der, err := base64.StdEncoding.DecodeString(pub)
	if err != nil {
		return false
	}
	k, err := x509.ParsePKIXPublicKey(der)
	if err != nil {
		return false
	}
	ek, ok := k.(*ecdsa.PublicKey)
	if !ok {
		return false
	}
	raw, err := base64.StdEncoding.DecodeString(sig)
	if err != nil || len(raw) != 64 {
		return false
	}
	h := sha256.Sum256([]byte(blob))
	return ecdsa.Verify(ek, h[:], new(big.Int).SetBytes(raw[:32]), new(big.Int).SetBytes(raw[32:]))
}

// openEnvelope vérifie la signature avec la clé retenue et le type attendu
func openEnvelope(cfg *Config, blob, sig, kind string) (*envelope, error) {
	pub := signingKey(cfg)
	if blob == "" || sig == "" {
		return nil, errors.New("non signé")
	}
	if !verifySig(pub, blob, sig) {
		return nil, errors.New("signature invalide")
	}
	var e envelope
	if err := json.Unmarshal([]byte(blob), &e); err != nil || e.Kind != kind {
		return nil, errors.New("contenu signé inattendu")
	}
	return &e, nil
}

// syncSigning : clé annoncée par le serveur, chaîne des changements signés, première clé retenue (TOFU)
func (a *Agent) syncSigning(s *SigningInfo) {
	if s == nil {
		return
	}
	signingMu.Lock()
	pinned := a.cfg.SigningKey
	signingMu.Unlock()
	if pinned == s.Pub {
		return
	}
	next := pinned
	for _, c := range s.Chain {
		if next == "" {
			break
		}
		if !verifySig(next, c.Blob, c.Sig) {
			continue
		}
		var e envelope
		var d struct {
			Pub  string `json:"pub"`
			Prev string `json:"prev"`
		}
		if json.Unmarshal([]byte(c.Blob), &e) != nil || e.Kind != "key" || json.Unmarshal(e.Data, &d) != nil || d.Prev != next {
			continue
		}
		next = d.Pub
	}
	if next == "" && s.Pub != "" {
		next = s.Pub // première clé : retenue telle qu'annoncée (ou fixée à l'installation par --signing-key)
	}
	if next == pinned {
		if pinned != "" && s.Pub != pinned {
			logOnce("signing-mismatch", fmt.Sprintf("ATTENTION : le serveur annonce une clé de signature différente (%s) sans changement signé — clé actuelle conservée (%s)",
				keyFingerprint(s.Pub), keyFingerprint(pinned)))
		}
		return
	}
	signingMu.Lock()
	a.cfg.SigningKey = next
	signingMu.Unlock()
	if err := saveConfig(a.cfg); err != nil {
		log.Printf("enregistrement de la clé de signature : %v", err)
	}
	if next == "" {
		log.Printf("signature désactivée par l'administrateur (déclaration signée)")
	} else {
		log.Printf("clé de signature retenue : %s — seules les commandes signées seront exécutées", keyFingerprint(next))
	}
}

var logged sync.Map

func logOnce(key, msg string) {
	if _, dup := logged.LoadOrStore(key+msg, true); !dup {
		log.Print(msg)
	}
}

// trustedPackage : en mode signé, seul le contenu du manifeste signé est utilisé
func trustedPackage(cfg *Config, p *Package) (*Package, error) {
	if !strictMode(cfg) {
		return p, nil
	}
	e, err := openEnvelope(cfg, p.Manifest, p.Sig, "package")
	if err != nil {
		return nil, fmt.Errorf("logiciel « %s » refusé : %v", p.Name, err)
	}
	var q Package
	if err := json.Unmarshal(e.Data, &q); err != nil || q.ID != p.ID {
		return nil, fmt.Errorf("logiciel « %s » refusé : manifeste incohérent", p.Name)
	}
	q.Action, q.State, q.AutoUpdate = p.Action, p.State, p.AutoUpdate
	return &q, nil
}

// trustedCommand : vérifie qu'une tâche (script, redémarrage…) a été signée pour ce poste et renvoie ses paramètres signés
func (a *Agent) trustedCommand(t *Task) (map[string]any, error) {
	e, err := openEnvelope(a.cfg, t.Blob, t.Sig, "command")
	if err != nil {
		return nil, err
	}
	var d struct {
		Type    string         `json:"type"`
		Payload map[string]any `json:"payload"`
	}
	if json.Unmarshal(e.Data, &d) != nil || d.Type != t.Type {
		return nil, errors.New("commande signée différente de celle demandée")
	}
	if e.Exp < nowUnix() {
		return nil, errors.New("signature expirée")
	}
	me := strings.ToLower(a.cfg.AgentID)
	if len(me) > 12 {
		me = me[:12]
	}
	found := false
	for _, x := range e.Targets {
		if x == me {
			found = true
			break
		}
	}
	if !found {
		return nil, errors.New("commande signée pour d'autres postes")
	}
	if !useNonce(t.ID, e.Nonce, e.Exp) {
		return nil, errors.New("commande déjà exécutée (rejeu)")
	}
	if d.Payload == nil {
		d.Payload = map[string]any{}
	}
	return d.Payload, nil
}

// anti-rejeu : une même commande signée n'est exécutée qu'une fois par tâche
var nonceMu sync.Mutex

func useNonce(taskID int64, nonce string, exp int64) bool {
	nonceMu.Lock()
	defer nonceMu.Unlock()
	path := configDir() + string(os.PathSeparator) + "nonces.json"
	m := map[string]int64{}
	if b, err := os.ReadFile(path); err == nil {
		_ = json.Unmarshal(b, &m)
	}
	now := nowUnix()
	for k, v := range m {
		if v < now {
			delete(m, k)
		}
	}
	key := nonce // une commande signée ne s'exécute qu'une fois sur un poste, quelle que soit la tâche qui la porte
	_ = taskID
	if _, seen := m[key]; seen {
		return false
	}
	m[key] = exp
	b, _ := json.Marshal(m)
	_ = os.WriteFile(path, b, 0o600)
	return true
}

// trustedRelease : la nouvelle version de l'agent a-t-elle été approuvée (signée) ?
func trustedRelease(cfg *Config, u UpdateInfo) error {
	if !strictMode(cfg) {
		return nil
	}
	e, err := openEnvelope(cfg, u.Blob, u.Sig, "agent")
	if err != nil {
		return err
	}
	var d struct {
		Version string            `json:"version"`
		Files   map[string]string `json:"files"`
	}
	if json.Unmarshal(e.Data, &d) != nil || d.Version != u.Version {
		return errors.New("version signée différente")
	}
	if !strings.EqualFold(d.Files[runtime.GOOS+"-"+runtime.GOARCH], u.SHA256) {
		return errors.New("empreinte du binaire non signée")
	}
	return nil
}

// trustedRustdesk : serveur RustDesk signé ; sinon seul le mot de passe (propre au poste) est appliqué
func trustedRustdesk(cfg *Config, c RustdeskCfg) RustdeskCfg {
	if !strictMode(cfg) {
		return c
	}
	var d struct{ Host, Relay, API, Key string }
	if e, err := openEnvelope(cfg, c.Blob, c.Sig, "rustdesk"); err == nil && json.Unmarshal(e.Data, &d) == nil {
		c.Host, c.Relay, c.API, c.Key = d.Host, d.Relay, d.API, d.Key
		return c
	}
	if c.Host != "" {
		logOnce("rustdesk-unsigned", "configuration RustDesk non signée : seul le mot de passe est appliqué")
	}
	c.Host, c.Relay, c.API, c.Key = "", "", "", ""
	return c
}

// cmdSigningReset : oubli local de la clé (clé perdue) — droits administrateur requis sur le poste
func cmdSigningReset() error {
	if !isAdmin() {
		return errors.New("droits administrateur / root requis")
	}
	cfg, err := loadConfig()
	if err != nil {
		return err
	}
	old := cfg.SigningKey
	cfg.SigningKey = ""
	if err := saveConfig(cfg); err != nil {
		return err
	}
	fmt.Printf("Clé de signature oubliée (%s). L'agent retiendra la clé annoncée par le serveur à son prochain contact.\n", keyFingerprint(old))
	restartService()
	time.Sleep(time.Second)
	return nil
}
