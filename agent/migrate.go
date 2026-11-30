// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Passage de ParcAdmin (ParcAgent ≤ 0.6) à OpenVigie : à la première exécution de la nouvelle version
// depuis l'ancien emplacement (mise à jour automatique), l'agent déplace sa configuration, s'installe
// sous son nouveau nom (binaire, service, script d'arrêt) puis retire l'ancien service.
// L'identité du poste (config.json) est conservée : aucun réenrôlement.

import (
	"io"
	"log"
	"os"
	"path/filepath"
)

// migrateLegacyConfig : appelé avant l'ouverture du journal (Windows refuse de déplacer un dossier ouvert)
func migrateLegacyConfig() {
	oldDir, newDir := legacyConfigDir(), configDir()
	if oldDir == "" || fileExists(filepath.Join(newDir, "config.json")) || !fileExists(filepath.Join(oldDir, "config.json")) {
		return
	}
	if err := os.Rename(oldDir, newDir); err == nil {
		return
	}
	// dossier cible déjà présent ou autre volume : copie
	_ = filepath.Walk(oldDir, func(p string, fi os.FileInfo, err error) error {
		if err != nil {
			return nil
		}
		rel, _ := filepath.Rel(oldDir, p)
		dst := filepath.Join(newDir, rel)
		if fi.IsDir() {
			return os.MkdirAll(dst, 0o700)
		}
		if fileExists(dst) {
			return nil
		}
		return copyFile(p, dst, fi.Mode().Perm())
	})
	if fileExists(filepath.Join(newDir, "config.json")) {
		secureDir(newDir) // dossier recréé : droits restreints (SYSTEM/Administrateurs, root)
		_ = os.RemoveAll(oldDir)
	}
}

// migrateLegacyService : vrai si l'ancien service a été remplacé (le processus courant doit alors s'arrêter)
func migrateLegacyService() bool {
	oldBin := legacyBinaryPath()
	self, err := os.Executable()
	if err != nil || oldBin == "" {
		return false
	}
	self, _ = filepath.EvalSymlinks(self)
	if !sameFile(self, oldBin) {
		return false
	}
	log.Printf("ParcAdmin → OpenVigie : installation sous le nouveau nom (%s)", installedBinaryPath())
	bin, err := installBinary()
	if err != nil {
		log.Printf("migration : copie du binaire : %v", err)
		return false
	}
	if err := switchLegacyService(bin); err != nil {
		log.Printf("migration : %v", err)
		return false
	}
	log.Printf("migration terminée : le service OpenVigie a pris le relais, arrêt de l'ancien service")
	return true
}

func copyFile(src, dst string, mode os.FileMode) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()
	if err := os.MkdirAll(filepath.Dir(dst), 0o700); err != nil {
		return err
	}
	out, err := os.OpenFile(dst, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, mode)
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		return err
	}
	return out.Close()
}
