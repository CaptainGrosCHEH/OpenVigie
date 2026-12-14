// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Identité matérielle du poste. Les postes déployés à partir d'une même image (sans sysprep) partagent
// MachineGuid (Windows) ou /etc/machine-id (Linux) : identifiés par là, ils se disputaient la même fiche
// sur le serveur et se réenrôlaient à tour de rôle. L'identifiant matériel (UUID SMBIOS de la carte mère,
// IOPlatformUUID sur Mac) est propre à chaque machine ; l'ancien identifiant reste envoyé pour retrouver
// les fiches existantes.

import (
	"log"
	"regexp"
	"strings"
	"sync"
)

var hwIDCache struct {
	sync.Once
	v string
}

// UUID SMBIOS de remplissage, livrés à l'identique par certains fabricants
var badUUIDs = map[string]bool{
	"03000200-0400-0500-0006-000700080009": true,
	"00020003-0004-0005-0006-000700080009": true,
	"4c4c4544-0000-2010-8020-80c04f202020": true,
	"12345678-1234-5678-90ab-cddeefaabbcc": true,
}

var uuidRe = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

// validHardwareUUID écarte les valeurs vides ou fictives (00000000-…, FFFFFFFF-…, valeurs d'usine)
func validHardwareUUID(u string) bool {
	u = strings.ToLower(strings.TrimSpace(u))
	if !uuidRe.MatchString(u) || badUUIDs[u] {
		return false
	}
	h := strings.ReplaceAll(u, "-", "")
	return strings.Trim(h, string(h[0])) != "" // pas un seul chiffre répété
}

// hardwareID : « hw:<uuid> », ou vide si la carte mère n'a pas d'UUID exploitable
func hardwareID() string {
	hwIDCache.Do(func() {
		u := strings.ToLower(strings.TrimSpace(platformHardwareUUID()))
		if validHardwareUUID(u) {
			hwIDCache.v = "hw:" + u
		}
	})
	return hwIDCache.v
}

// agentMachineID : identifiant envoyé au serveur (matériel si possible, sinon l'identifiant système)
func agentMachineID() string {
	if id := hardwareID(); id != "" {
		return id
	}
	return machineID()
}

// checkCloned : configuration copiée depuis un autre poste (image disque contenant l'agent) ?
// Dans ce cas l'identité est abandonnée et le poste s'enrôle sous la sienne.
func checkCloned(cfg *Config) bool {
	cur := hardwareID()
	if cur == "" {
		return false
	}
	if cfg.HardwareID == "" { // agent enrôlé par une version antérieure : on retient la machine actuelle
		cfg.HardwareID = cur
		_ = saveConfig(cfg)
		return false
	}
	if cfg.HardwareID == cur || cfg.AgentID == "" {
		return false
	}
	log.Printf("configuration copiée depuis une autre machine (%s ≠ %s) : nouvel enrôlement de ce poste", cfg.HardwareID, cur)
	cfg.AgentID, cfg.Secret, cfg.HardwareID = "", "", cur
	return true
}
