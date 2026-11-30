// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

// Analyse des sorties winget et des fichiers .ini de la stratégie de groupe locale
// (fonctions pures, testables sur toutes les plateformes)

import (
	"bytes"
	"encoding/binary"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"unicode/utf16"
)

var dashLine = regexp.MustCompile(`^-{10,}$`)

func parseWingetTable(out string) []UpdItem {
	lines := strings.Split(out, "\n")
	var items []UpdItem
	for i := 0; i+1 < len(lines); i++ {
		if !dashLine.MatchString(strings.TrimSpace(lines[i+1])) {
			continue
		}
		head := []rune(lines[i])
		var starts []int
		for k, c := range head {
			if c != ' ' && (k == 0 || head[k-1] == ' ') {
				starts = append(starts, k)
			}
		}
		if len(starts) < 4 {
			continue
		}
		for j := i + 2; j < len(lines); j++ {
			row := []rune(lines[j])
			if strings.TrimSpace(lines[j]) == "" {
				i = j
				break
			}
			col := func(n int) string {
				if n >= len(starts) || starts[n] >= len(row) {
					return ""
				}
				end := len(row)
				if n+1 < len(starts) && starts[n+1] < end {
					end = starts[n+1]
				}
				return strings.TrimSpace(string(row[starts[n]:end]))
			}
			it := UpdItem{Name: col(0), ID: col(1), Version: col(2), Available: col(3)}
			if len(starts) > 4 {
				it.Source = col(4)
			}
			if it.ID == "" || it.Available == "" || strings.ContainsAny(it.ID+it.Version+it.Available, " \t") {
				continue
			}
			items = append(items, it)
		}
	}
	return items
}

type iniSection struct {
	name  string
	lines []string
}

func readGPIni(path string) ([]iniSection, bool) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, false
	}
	wide := len(b) >= 2 && b[0] == 0xFF && b[1] == 0xFE
	var text string
	if wide {
		u := make([]uint16, (len(b)-2)/2)
		for i := range u {
			u[i] = binary.LittleEndian.Uint16(b[2+2*i:])
		}
		text = string(utf16.Decode(u))
	} else {
		text = string(bytes.TrimPrefix(b, []byte{0xEF, 0xBB, 0xBF}))
	}
	var secs []iniSection
	cur := &iniSection{}
	for _, l := range strings.Split(strings.ReplaceAll(text, "\r\n", "\n"), "\n") {
		t := strings.TrimSpace(l)
		if strings.HasPrefix(t, "[") && strings.HasSuffix(t, "]") {
			secs = append(secs, *cur)
			cur = &iniSection{name: t[1 : len(t)-1]}
			continue
		}
		if t != "" {
			cur.lines = append(cur.lines, t)
		}
	}
	secs = append(secs, *cur)
	return secs, wide
}

func writeGPIni(path string, secs []iniSection, wide bool) error {
	var b strings.Builder
	for _, s := range secs {
		if s.name == "" && len(s.lines) == 0 {
			continue
		}
		if s.name != "" {
			b.WriteString("\r\n[" + s.name + "]\r\n")
		}
		for _, l := range s.lines {
			b.WriteString(l + "\r\n")
		}
	}
	_ = os.MkdirAll(filepath.Dir(path), 0o755)
	var data []byte
	if wide {
		u := utf16.Encode([]rune(b.String()))
		data = make([]byte, 2+2*len(u))
		data[0], data[1] = 0xFF, 0xFE
		for i, c := range u {
			binary.LittleEndian.PutUint16(data[2+2*i:], c)
		}
	} else {
		data = []byte(b.String())
	}
	tmp := path + ".vigie-agent.tmp"
	if err := os.WriteFile(tmp, data, 0o644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

func gpSection(secs *[]iniSection, name string) *iniSection {
	for i := range *secs {
		if strings.EqualFold((*secs)[i].name, name) {
			return &(*secs)[i]
		}
	}
	*secs = append(*secs, iniSection{name: name})
	return &(*secs)[len(*secs)-1]
}

// shutdownEntries : couples (CmdLine, Parameters) de la section [Shutdown]
func shutdownEntries(s *iniSection) [][2]string {
	m := map[int]*[2]string{}
	for _, l := range s.lines {
		k := strings.IndexByte(l, '=')
		if k < 0 {
			continue
		}
		key, val := l[:k], l[k+1:]
		n := 0
		for n < len(key) && key[n] >= '0' && key[n] <= '9' {
			n++
		}
		idx, err := strconv.Atoi(key[:n])
		if err != nil {
			continue
		}
		if m[idx] == nil {
			m[idx] = &[2]string{}
		}
		switch strings.ToLower(key[n:]) {
		case "cmdline":
			m[idx][0] = val
		case "parameters":
			m[idx][1] = val
		}
	}
	idx := make([]int, 0, len(m))
	for k := range m {
		idx = append(idx, k)
	}
	sort.Ints(idx)
	out := make([][2]string, 0, len(idx))
	for _, k := range idx {
		out = append(out, *m[k])
	}
	return out
}

func setShutdownEntries(s *iniSection, e [][2]string) {
	s.lines = nil
	for i, v := range e {
		s.lines = append(s.lines, fmt.Sprintf("%dCmdLine=%s", i, v[0]), fmt.Sprintf("%dParameters=%s", i, v[1]))
	}
}
