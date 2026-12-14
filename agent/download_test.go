// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

// TestDownloadResume : connexion coupée au milieu du fichier, reprise avec Range
func TestDownloadResume(t *testing.T) {
	data := []byte(strings.Repeat("OpenVigie-", 300000)) // 3 Mo
	sum := sha256.Sum256(data)
	calls, ranges := 0, []string{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		from := 0
		if rg := r.Header.Get("Range"); rg != "" {
			ranges = append(ranges, rg)
			from, _ = strconv.Atoi(strings.TrimSuffix(strings.TrimPrefix(rg, "bytes="), "-"))
			w.Header().Set("Content-Range", fmt.Sprintf("bytes %d-%d/%d", from, len(data)-1, len(data)))
			w.Header().Set("Content-Length", strconv.Itoa(len(data)-from))
			w.WriteHeader(http.StatusPartialContent)
		} else {
			w.Header().Set("Content-Length", strconv.Itoa(len(data)))
		}
		chunk := data[from:]
		if calls == 1 { // première tentative : coupure brutale au tiers
			w.Write(chunk[:len(data)/3])
			w.(http.Flusher).Flush()
			hj, _ := w.(http.Hijacker)
			conn, _, _ := hj.Hijack()
			conn.Close()
			return
		}
		w.Write(chunk)
	}))
	defer srv.Close()
	c := newClient(&Config{Server: srv.URL + "/", AgentID: "x", Secret: "y"})
	dst := filepath.Join(t.TempDir(), "paquet.msi")
	if err := c.download("download", map[string]any{}, dst, hex.EncodeToString(sum[:]), int64(len(data))); err != nil {
		t.Fatalf("téléchargement : %v", err)
	}
	got, _ := os.ReadFile(dst)
	if len(got) != len(data) {
		t.Fatalf("taille %d au lieu de %d", len(got), len(data))
	}
	if calls != 2 || len(ranges) != 1 || ranges[0] != fmt.Sprintf("bytes=%d-", len(data)/3) {
		t.Fatalf("reprise attendue : %d appels, Range %v", calls, ranges)
	}
}
