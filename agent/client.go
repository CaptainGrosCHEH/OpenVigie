// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"
)

var errUnauthorized = errors.New("agent non reconnu par le serveur")

type Client struct {
	cfg  *Config
	http *http.Client
}

func newClient(cfg *Config) *Client {
	tr := &http.Transport{
		Proxy:               http.ProxyFromEnvironment,
		DialContext:         (&net.Dialer{Timeout: 15 * time.Second, KeepAlive: 30 * time.Second}).DialContext,
		TLSHandshakeTimeout: 15 * time.Second,
		IdleConnTimeout:     90 * time.Second,
		TLSClientConfig:     &tls.Config{MinVersion: tls.VersionTLS12},
	}
	if cfg.CAFile != "" {
		if pem, err := os.ReadFile(cfg.CAFile); err == nil {
			pool, _ := x509.SystemCertPool()
			if pool == nil {
				pool = x509.NewCertPool()
			}
			pool.AppendCertsFromPEM(pem)
			tr.TLSClientConfig.RootCAs = pool
		}
	}
	if pin := normalizePin(cfg.PinSHA256); pin != "" {
		// certificat épinglé : seule cette empreinte est acceptée (nom/IP et autorité ignorés)
		tr.TLSClientConfig.InsecureSkipVerify = true
		tr.TLSClientConfig.VerifyPeerCertificate = func(raw [][]byte, _ [][]*x509.Certificate) error {
			if len(raw) == 0 {
				return errors.New("aucun certificat présenté par le serveur")
			}
			sum := sha256.Sum256(raw[0])
			if hex.EncodeToString(sum[:]) != pin {
				return fmt.Errorf("empreinte du certificat du serveur inattendue (%s) — certificat changé ?", formatPin(hex.EncodeToString(sum[:])))
			}
			return nil
		}
	}
	return &Client{cfg: cfg, http: &http.Client{Transport: tr}}
}

func (c *Client) endpoint(action string) string {
	return c.cfg.Server + "api.php?a=" + url.QueryEscape(action)
}

func (c *Client) request(ctx context.Context, action string, payload any) (*http.Response, error) {
	return c.requestFrom(ctx, action, payload, 0)
}

var errRangeDone = errors.New("fichier déjà complet")

// requestFrom : comme request ; offset > 0 demande la suite d'un fichier (en-tête Range, réponse 206)
func (c *Client) requestFrom(ctx context.Context, action string, payload any, offset int64) (*http.Response, error) {
	body, err := json.Marshal(payload)
	if err != nil {
		return nil, err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.endpoint(action), bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	mac := hmac.New(sha256.New, []byte(c.cfg.Secret))
	mac.Write([]byte(ts + "."))
	mac.Write(body)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", "OpenVigie-Agent/"+Version+" ("+platformName()+"; "+runtime.GOARCH+")")
	req.Header.Set("X-Agent-Id", c.cfg.AgentID)
	req.Header.Set("X-Timestamp", ts)
	req.Header.Set("X-Signature", hex.EncodeToString(mac.Sum(nil)))
	if offset > 0 {
		req.Header.Set("Range", "bytes="+strconv.FormatInt(offset, 10)+"-")
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, err
	}
	if offset > 0 && resp.StatusCode == http.StatusRequestedRangeNotSatisfiable {
		resp.Body.Close()
		return nil, errRangeDone // déjà tout reçu
	}
	if resp.StatusCode != http.StatusOK && !(offset > 0 && resp.StatusCode == http.StatusPartialContent) {
		defer resp.Body.Close()
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
		var e struct {
			Error string `json:"error"`
		}
		_ = json.Unmarshal(b, &e)
		if e.Error == "" {
			e.Error = string(b)
		}
		if resp.StatusCode == http.StatusUnauthorized && e.Error != "" && !bytes.Contains(b, []byte("orodatage")) {
			return nil, fmt.Errorf("%w : %s", errUnauthorized, e.Error)
		}
		return nil, fmt.Errorf("HTTP %d : %s", resp.StatusCode, e.Error)
	}
	return resp, nil
}

// post envoie une requête JSON signée et renvoie le corps de la réponse
func (c *Client) post(action string, payload any) ([]byte, error) {
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	resp, err := c.request(ctx, action, payload)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	return io.ReadAll(io.LimitReader(resp.Body, 32<<20))
}

// download télécharge un fichier et vérifie son empreinte SHA-256
func (c *Client) download(action string, payload any, dst, wantSHA string, wantSize int64) error {
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Hour)
	defer cancel()
	if err := os.MkdirAll(filepath.Dir(dst), 0o700); err != nil {
		return err
	}
	tmp := dst + ".part"
	_ = os.Remove(tmp)
	// connexion coupée en route (pare-feu, réseau Wi-Fi, serveur occupé) : reprise là où le transfert
	// s'est arrêté, jusqu'à 6 essais espacés, au lieu d'un échec immédiat
	var lastErr error
	for attempt := 0; attempt < 6; attempt++ {
		if attempt > 0 {
			wait := []time.Duration{0, 5, 15, 30, 60, 120}[attempt] * time.Second
			log.Printf("téléchargement interrompu (%v) — reprise dans %v", lastErr, wait)
			select {
			case <-time.After(wait):
			case <-ctx.Done():
				return lastErr
			}
		}
		done, err := c.downloadPart(ctx, action, payload, tmp)
		if err == nil && done {
			lastErr = nil
			break
		}
		lastErr = err
		if errors.Is(err, errUnauthorized) || ctx.Err() != nil {
			break
		}
	}
	if lastErr != nil {
		_ = os.Remove(tmp)
		return lastErr
	}
	// vérification sur le fichier complet (reconstitué éventuellement en plusieurs fois)
	f, err := os.Open(tmp)
	if err != nil {
		return err
	}
	h := sha256.New()
	n, err := io.Copy(h, f)
	f.Close()
	if err != nil {
		os.Remove(tmp)
		return err
	}
	got := hex.EncodeToString(h.Sum(nil))
	if wantSHA != "" && got != wantSHA {
		os.Remove(tmp)
		return fmt.Errorf("empreinte SHA-256 invalide (%s au lieu de %s)", got, wantSHA)
	}
	if wantSize > 0 && n != wantSize {
		os.Remove(tmp)
		return fmt.Errorf("taille invalide (%d au lieu de %d)", n, wantSize)
	}
	_ = os.Remove(dst)
	return os.Rename(tmp, dst)
}

// downloadPart : télécharge (ou complète) tmp ; done = fichier reçu jusqu'au bout
func (c *Client) downloadPart(ctx context.Context, action string, payload any, tmp string) (bool, error) {
	var offset int64
	if st, err := os.Stat(tmp); err == nil {
		offset = st.Size()
	}
	resp, err := c.requestFrom(ctx, action, payload, offset)
	if errors.Is(err, errRangeDone) {
		return true, nil
	}
	if err != nil {
		return false, err
	}
	defer resp.Body.Close()
	flags := os.O_CREATE | os.O_WRONLY | os.O_APPEND
	if resp.StatusCode != http.StatusPartialContent { // serveur sans reprise : on repart de zéro
		flags = os.O_CREATE | os.O_WRONLY | os.O_TRUNC
	}
	f, err := os.OpenFile(tmp, flags, 0o700)
	if err != nil {
		return false, err
	}
	_, err = io.Copy(f, resp.Body)
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return false, err
	}
	return true, nil
}

func enroll(cfg *Config) error {
	c := newClient(cfg)
	name, ver := osInfo()
	payload := map[string]any{
		"token":         cfg.Token,
		"machine_id":    agentMachineID(),
		"legacy_id":     machineID(), // ancien identifiant (fiches existantes)
		"hostname":      hostname(),
		"platform":      platformName(),
		"os_name":       name + " " + ver,
		"arch":          runtime.GOARCH,
		"agent_version": Version,
		"ip":            primaryIP(cfg.Server),
	}
	body, _ := json.Marshal(payload)
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, c.endpoint("enroll"), bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	var r struct {
		OK      bool         `json:"ok"`
		Error   string       `json:"error"`
		AgentID string       `json:"agent_id"`
		Secret  string       `json:"secret"`
		Signing *SigningInfo `json:"signing"`
	}
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err := json.Unmarshal(b, &r); err != nil {
		return fmt.Errorf("réponse inattendue du serveur (HTTP %d) — vérifiez l'URL", resp.StatusCode)
	}
	if !r.OK {
		return fmt.Errorf("enrôlement refusé : %s", r.Error)
	}
	cfg.AgentID, cfg.Secret = r.AgentID, r.Secret
	cfg.HardwareID = hardwareID()
	if cfg.SigningKey == "" && r.Signing != nil && r.Signing.Pub != "" {
		cfg.SigningKey = r.Signing.Pub // première clé retenue à l'enrôlement
	}
	return nil
}

// normalizePin accepte « AB:CD:… », « abcd… » ou « sha256/AB CD … »
func normalizePin(p string) string {
	p = strings.ToLower(strings.TrimSpace(p))
	p = strings.TrimPrefix(p, "sha256/")
	p = strings.TrimPrefix(p, "sha256 fingerprint=")
	return strings.NewReplacer(":", "", " ", "", "-", "").Replace(p)
}

func formatPin(h string) string {
	h = strings.ToUpper(h)
	var parts []string
	for i := 0; i+2 <= len(h); i += 2 {
		parts = append(parts, h[i:i+2])
	}
	return strings.Join(parts, ":")
}

// isCertError : le serveur présente un certificat non reconnu
func isCertError(err error) bool {
	var ua x509.UnknownAuthorityError
	var he x509.HostnameError
	var ci x509.CertificateInvalidError
	var cv *tls.CertificateVerificationError
	return errors.As(err, &ua) || errors.As(err, &he) || errors.As(err, &ci) || errors.As(err, &cv)
}

// serverCertificate récupère le certificat du serveur sans le vérifier (pour affichage)
func serverCertificate(server string) (*x509.Certificate, string, error) {
	d := &net.Dialer{Timeout: 10 * time.Second}
	conn, err := tls.DialWithDialer(d, "tcp", serverHostPort(server), &tls.Config{InsecureSkipVerify: true}) // #nosec : affichage seulement
	if err != nil {
		return nil, "", err
	}
	defer conn.Close()
	certs := conn.ConnectionState().PeerCertificates
	if len(certs) == 0 {
		return nil, "", errors.New("aucun certificat")
	}
	sum := sha256.Sum256(certs[0].Raw)
	return certs[0], hex.EncodeToString(sum[:]), nil
}

// probe teste la connexion HTTPS avec la configuration courante
func probe(cfg *Config) error {
	c := newClient(cfg)
	c.http.Timeout = 15 * time.Second
	resp, err := c.http.Get(cfg.Server + "api.php")
	if err != nil {
		return err
	}
	resp.Body.Close()
	return nil
}
