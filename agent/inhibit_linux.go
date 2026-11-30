// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import (
	"io"
	"os/exec"
	"sync"
)

// verrou systemd-inhibit : le bureau (GNOME, KDE…) affiche le motif et refuse l'arrêt tant qu'une installation tourne.
// La commande verrouillée est « cat » : fermer son entrée termine proprement cat puis systemd-inhibit (verrou libéré).
var inhibitor struct {
	sync.Mutex
	cmd    *exec.Cmd
	stdin  io.WriteCloser
	reason string
}

func inhibitUpdate(reason string) {
	inhibitor.Lock()
	defer inhibitor.Unlock()
	if reason == inhibitor.reason {
		return
	}
	if inhibitor.cmd != nil {
		_ = inhibitor.stdin.Close()
		go inhibitor.cmd.Wait()
		inhibitor.cmd = nil
	}
	inhibitor.reason = reason
	if reason == "" {
		return
	}
	bin, err := exec.LookPath("systemd-inhibit")
	if err != nil {
		return
	}
	c := exec.Command(bin, "--what=shutdown:sleep", "--who=OpenVigie", "--why="+reason, "--mode=block", "cat")
	in, err := c.StdinPipe()
	if err != nil {
		return
	}
	if c.Start() == nil {
		inhibitor.cmd, inhibitor.stdin = c, in
	}
}
