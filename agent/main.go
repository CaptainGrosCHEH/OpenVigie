// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

// OpenVigie Agent — agent multi-plateforme (Windows, Linux, macOS) pour OpenVigie.
// Aucune dépendance externe : bibliothèque standard Go uniquement.
package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

// Version est injectée à la compilation : -ldflags "-X main.Version=0.1.0"
var Version = "0.1.0-dev"

func usage() {
	fmt.Fprintf(os.Stderr, `OpenVigie Agent %s (%s)

Utilisation :
  vigie-agent install --server https://vigie.exemple.fr/ --token JETON [--fingerprint AB:CD:…] [--ca ac.pem]
                    [--signing-key CLÉ] [--force]
  vigie-agent            (double-clic : installation guidée)
  vigie-agent uninstall
  vigie-agent run          (mode service — lancé par le système)
  vigie-agent status       (affiche la configuration et teste la connexion)
  vigie-agent inventory    (affiche l'inventaire JSON sans l'envoyer)
  vigie-agent signing-reset (oublie la clé de signature — clé perdue)
  vigie-agent version
`, Version, platformName())
}

func main() {
	if len(os.Args) < 2 {
		// lancé sans argument (double-clic) : installation interactive
		interactiveInstall()
		return
	}
	cmd := os.Args[1]
	args := os.Args[2:]
	switch cmd {
	case "install":
		fs := flag.NewFlagSet("install", flag.ExitOnError)
		server := fs.String("server", "", "URL du serveur OpenVigie")
		token := fs.String("token", "", "jeton d'enrôlement")
		ca := fs.String("ca", "", "certificat d'AC (PEM) à approuver pour le serveur")
		fp := fs.String("fingerprint", "", "empreinte SHA-256 du certificat du serveur (certificat auto-signé)")
		force := fs.Bool("force", false, "forcer un nouvel enrôlement")
		sk := fs.String("signing-key", "", "clé publique de signature de l'administrateur (affichée dans Réglages › Signature)")
		_ = fs.Parse(args)
		installSigningKey = *sk
		if err := cmdInstall(*server, *token, *ca, *fp, *force); err != nil {
			fatal(err)
		}
	case "uninstall":
		if len(args) > 0 && args[0] == "--self" {
			cmdSelfUninstall()
			return
		}
		quiet := len(args) > 0 && args[0] == "--quiet"
		err := cmdUninstall()
		if !quiet && len(os.Args) >= 2 && runtime.GOOS == "windows" {
			time.Sleep(4 * time.Second) // fenêtre ouverte depuis « Applications installées » : laisser lire le résultat
		}
		if err != nil {
			fatal(err)
		}
	case "run":
		cmdRun()
	case "shutdown-hook":
		cmdShutdownHook()
	case "signing-reset":
		if err := cmdSigningReset(); err != nil {
			fatal(err)
		}
	case "status":
		migrateLegacyConfig()
		cmdStatus()
	case "inventory":
		inv := collectInventory()
		enc := json.NewEncoder(os.Stdout)
		enc.SetIndent("", "  ")
		_ = enc.Encode(inv)
	case "version", "--version", "-v":
		fmt.Println(Version)
	default:
		usage()
		os.Exit(2)
	}
}

func fatal(err error) {
	fmt.Fprintln(os.Stderr, "Erreur :", err)
	os.Exit(1)
}

// clé de signature fixée à l'installation (--signing-key ou signing_key= dans vigie-agent.ini)
var installSigningKey string

func cmdInstall(server, token, ca, fingerprint string, force bool) error {
	if !isAdmin() {
		return fmt.Errorf("droits administrateur / root requis")
	}
	migrateLegacyConfig() // poste déjà enrôlé par ParcAdmin : identité conservée
	cfg, _ := loadConfig()
	if cfg == nil {
		cfg = &Config{}
	}
	if server == "" {
		server = cfg.Server
	}
	if token == "" {
		token = cfg.Token
	}
	if server == "" || token == "" {
		return fmt.Errorf("--server et --token sont obligatoires")
	}
	server = normalizeServer(server)
	if ca != "" {
		abs, _ := filepath.Abs(ca)
		pem, err := os.ReadFile(abs)
		if err != nil {
			return fmt.Errorf("lecture du certificat : %w", err)
		}
		if err := os.MkdirAll(configDir(), 0o700); err != nil {
			return err
		}
		dst := filepath.Join(configDir(), "ca.pem")
		if err := os.WriteFile(dst, pem, 0o600); err != nil {
			return err
		}
		cfg.CAFile = dst
	}
	if fingerprint != "" {
		cfg.PinSHA256 = normalizePin(fingerprint)
		if len(cfg.PinSHA256) != 64 {
			return fmt.Errorf("empreinte invalide : 64 caractères hexadécimaux attendus (SHA-256)")
		}
	}
	if installSigningKey != "" {
		if keyFingerprint(installSigningKey) == "" {
			return fmt.Errorf("clé de signature invalide")
		}
		cfg.SigningKey = installSigningKey
	}
	checkCloned(cfg) // configuration venue d'une image disque : nouvel enrôlement
	sameServer := cfg.Server == server
	cfg.Server = server
	cfg.Token = token
	if force || !sameServer || cfg.AgentID == "" {
		fmt.Println("Enrôlement auprès de", server, "…")
		if err := enroll(cfg); err != nil {
			if isCertError(err) {
				msg := "certificat du serveur non reconnu (auto-signé ?)"
				if _, fp, e := serverCertificate(server); e == nil {
					msg += "\n  Empreinte présentée : " + formatPin(fp) +
						"\n  Si elle correspond à celle du serveur, relancez avec : --fingerprint " + formatPin(fp)
				}
				return fmt.Errorf("%s\n  (%v)", msg, err)
			}
			return err
		}
		fmt.Println("Agent enrôlé :", cfg.AgentID)
	} else {
		fmt.Println("Agent déjà enrôlé :", cfg.AgentID)
	}
	if err := saveConfig(cfg); err != nil {
		return err
	}
	bin, err := installBinary()
	if err != nil {
		return err
	}
	legacyCleanup() // ancien agent ParcAdmin présent sur le poste
	if err := serviceInstall(bin); err != nil {
		return fmt.Errorf("installation du service : %w", err)
	}
	fmt.Println("Service installé et démarré. Binaire :", bin)
	return nil
}

func cmdUninstall() error { return uninstallAgent(true) }

// uninstallAgent : notify = prévenir la console (désinstallation faite sur le poste, hors console)
func uninstallAgent(notify bool) error {
	if !isAdmin() {
		if elevateUninstall() { // lancé depuis « Applications installées » sans élévation
			return nil
		}
		return fmt.Errorf("droits administrateur / root requis")
	}
	if notify {
		if cfg, err := loadConfig(); err == nil && cfg.Server != "" {
			// la console marque le poste « agent désinstallé » au lieu de le croire simplement hors ligne
			_, _ = newClient(cfg).post("goodbye", map[string]any{"reason": "local", "user": loggedUser()})
		}
	}
	removeShutdownHook()
	legacyCleanup()
	removeUninstallEntry()
	if err := serviceUninstall(); err != nil {
		fmt.Fprintln(os.Stderr, "Avertissement :", err)
	}
	_ = os.RemoveAll(configDir())
	fmt.Println("Agent OpenVigie désinstallé.")
	return nil
}

func cmdStatus() {
	cfg, err := loadConfig()
	if err != nil || cfg == nil {
		fmt.Println("Non configuré :", err)
		return
	}
	fmt.Println("Version   :", Version)
	fmt.Println("Serveur   :", cfg.Server)
	fmt.Println("Agent ID  :", cfg.AgentID)
	fmt.Println("Config    :", configPath())
	c := newClient(cfg)
	body, err := c.post("heartbeat", buildHeartbeat(cfg, newState()))
	if err != nil {
		fmt.Println("Connexion : ÉCHEC —", err)
		return
	}
	var r map[string]any
	_ = json.Unmarshal(body, &r)
	fmt.Println("Connexion : OK — intervalle", r["interval"], "s")
}

// installBinary copie l'exécutable courant à son emplacement définitif.
func installBinary() (string, error) {
	self, err := os.Executable()
	if err != nil {
		return "", err
	}
	self, _ = filepath.EvalSymlinks(self)
	dst := installedBinaryPath()
	if sameFile(self, dst) {
		return dst, nil
	}
	if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
		return "", err
	}
	serviceStop() // libère le binaire existant
	src, err := os.Open(self)
	if err != nil {
		return "", err
	}
	defer src.Close()
	tmp := dst + ".tmp"
	out, err := os.OpenFile(tmp, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o755)
	if err != nil {
		return "", err
	}
	if _, err := io.Copy(out, src); err != nil {
		out.Close()
		return "", err
	}
	out.Close()
	if _, err := os.Stat(dst); err == nil {
		_ = os.Remove(dst + ".old")
		_ = os.Rename(dst, dst+".old")
	}
	if err := os.Rename(tmp, dst); err != nil {
		return "", err
	}
	return dst, nil
}

func sameFile(a, b string) bool {
	sa, err1 := os.Stat(a)
	sb, err2 := os.Stat(b)
	return err1 == nil && err2 == nil && os.SameFile(sa, sb)
}

func normalizeServer(s string) string {
	s = strings.TrimSpace(s)
	if !strings.HasPrefix(s, "http://") && !strings.HasPrefix(s, "https://") {
		s = "https://" + s
	}
	s = strings.TrimSuffix(s, "api.php")
	if !strings.HasSuffix(s, "/") {
		s += "/"
	}
	return s
}
