// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"bufio"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// interactiveInstall : utilisé quand l'exécutable est lancé par double-clic.
// Les valeurs peuvent être pré-remplies par un fichier vigie-agent.ini (ou parcagent.ini) placé à côté :
//
//	server=https://vigie.exemple.fr/
//	token=0123456789abcdef
//	ca=ac-interne.pem        (facultatif)
//
// Si server et token sont présents, l'installation se fait sans question.
func interactiveInstall() {
	fmt.Printf("OpenVigie Agent %s — installation de l'agent OpenVigie (%s)\n\n", Version, platformName())

	if !isAdmin() {
		if elevate() {
			return // relancé avec les droits administrateur dans une nouvelle fenêtre
		}
		fmt.Println("Des droits administrateur sont nécessaires.")
		if platformName() == "windows" {
			fmt.Println("Faites un clic droit sur le fichier > « Exécuter en tant qu'administrateur ».")
		} else {
			fmt.Println("Relancez avec : sudo", os.Args[0])
		}
		pause()
		os.Exit(1)
	}

	ini := readIni()
	if isAdmin() {
		migrateLegacyConfig()
	}
	cfg, _ := loadConfig()
	server, token, ca := ini["server"], ini["token"], ini["ca"]
	if cfg != nil {
		if server == "" {
			server = cfg.Server
		}
		if token == "" {
			token = cfg.Token
		}
	}
	in := bufio.NewReader(os.Stdin)
	if ini["server"] == "" || ini["token"] == "" {
		server = prompt(in, "Adresse du serveur OpenVigie (ex. https://vigie.exemple.fr/)", server)
		token = prompt(in, "Jeton d'enrôlement (console > Réglages > Enrôlement)", token)
	} else {
		fmt.Println("Configuration lue dans "+iniName+" :", server)
	}
	if ca != "" && !filepath.IsAbs(ca) {
		ca = filepath.Join(exeDir(), ca)
	}
	if ca == "" {
		if p := filepath.Join(exeDir(), "ca.pem"); fileExists(p) {
			ca = p
		}
	}
	fingerprint := ini["fingerprint"]
	installSigningKey = strings.TrimSpace(ini["signing_key"])
	fmt.Println()
	server = normalizeServer(server)
	if fingerprint == "" && strings.HasPrefix(server, "https://") {
		probeCfg := &Config{Server: server, CAFile: ""}
		if ca != "" {
			probeCfg.CAFile = ca
		}
		if err := probe(probeCfg); err != nil && isCertError(err) {
			fingerprint = trustOnFirstUse(in, server)
			if fingerprint == "" {
				pause()
				os.Exit(1)
			}
		}
	}
	if err := cmdInstall(server, token, ca, fingerprint, false); err != nil {
		fmt.Println()
		fmt.Println("ÉCHEC :", err)
		fmt.Println()
		if strings.Contains(err.Error(), "service") {
			fmt.Println("L'agent est enrôlé mais son démarrage automatique n'a pas pu être configuré.")
			fmt.Println("Relancez l'exécutable après correction ; journal : " + filepath.Join(configDir(), "agent.log"))
		} else {
			fmt.Println("Vérifiez l'adresse du serveur (ouvrez-la dans un navigateur depuis ce poste) et le jeton.")
			fmt.Println("Certificat auto-signé : ajoutez fingerprint=… dans vigie-agent.ini ou acceptez l'empreinte proposée.")
		}
		pause()
		os.Exit(1)
	}
	fmt.Println()
	fmt.Println("Installation terminée : le poste apparaîtra dans la console d'ici une minute.")
	pause()
}

// trustOnFirstUse affiche le certificat du serveur et demande s'il faut lui faire confiance
func trustOnFirstUse(in *bufio.Reader, server string) string {
	cert, fp, err := serverCertificate(server)
	if err != nil {
		fmt.Println("Impossible de lire le certificat du serveur :", err)
		return ""
	}
	fmt.Println("Le certificat du serveur n'est pas signé par une autorité reconnue (certificat auto-signé).")
	fmt.Println("  Émis pour   :", cert.Subject.CommonName, strings.Join(cert.DNSNames, " "))
	fmt.Println("  Valable au  :", cert.NotAfter.Format("02/01/2006"))
	fmt.Println("  Empreinte   :", formatPin(fp))
	fmt.Println()
	fmt.Println("Comparez cette empreinte avec celle affichée par le serveur (fin de l'installation ou")
	fmt.Println("console > Réglages > Enrôlement). Si elle est différente, répondez non.")
	ans := strings.ToLower(prompt(in, "Faire confiance à ce certificat ? (o/n)", "n"))
	if ans != "o" && ans != "oui" && ans != "y" && ans != "yes" {
		fmt.Println("Installation annulée.")
		return ""
	}
	return fp
}

func prompt(in *bufio.Reader, label, def string) string {
	for {
		if def != "" {
			fmt.Printf("%s [%s] : ", label, def)
		} else {
			fmt.Printf("%s : ", label)
		}
		line, err := in.ReadString('\n')
		line = strings.TrimSpace(line)
		if line == "" {
			line = def
		}
		if line != "" {
			return line
		}
		if err != nil {
			return ""
		}
	}
}

func pause() {
	if isAutomated() {
		return
	}
	fmt.Print("\nAppuyez sur Entrée pour fermer…")
	_, _ = bufio.NewReader(os.Stdin).ReadString('\n')
}

func isAutomated() bool {
	st, err := os.Stdin.Stat()
	return err != nil || st.Mode()&os.ModeCharDevice == 0
}

func exeDir() string {
	self, err := os.Executable()
	if err != nil {
		return "."
	}
	return filepath.Dir(self)
}

func fileExists(p string) bool {
	_, err := os.Stat(p)
	return err == nil
}

// iniName : fichier de pré-configuration effectivement lu
var iniName = "vigie-agent.ini"

func readIni() map[string]string {
	m := map[string]string{}
	for _, name := range []string{"vigie-agent.ini", "vigie-agent.txt", "parcagent.ini", "parcagent.txt"} {
		b, err := os.ReadFile(filepath.Join(exeDir(), name))
		if err != nil {
			continue
		}
		iniName = name
		for _, l := range strings.Split(strings.TrimPrefix(string(b), "\ufeff"), "\n") {
			k, v, ok := strings.Cut(strings.TrimSpace(l), "=")
			if ok && !strings.HasPrefix(k, "#") && !strings.HasPrefix(k, ";") {
				m[strings.ToLower(strings.TrimSpace(k))] = strings.Trim(strings.TrimSpace(v), `"`)
			}
		}
		break
	}
	return m
}
