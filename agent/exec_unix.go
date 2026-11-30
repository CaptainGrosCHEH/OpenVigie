// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build !windows

package main

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
)

func shellCommand(cmdline string) *exec.Cmd {
	c := exec.Command("/bin/sh", "-c", cmdline)
	c.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	c.Env = append(os.Environ(), "LANG=C.UTF-8", "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/opt/homebrew/bin")
	return c
}

func plainCommand(name string, args ...string) *exec.Cmd {
	c := exec.Command(name, args...)
	c.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	c.Env = append(os.Environ(), "LC_ALL=C", "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin")
	return c
}

func scriptCommand(shell, dir, script string) (*exec.Cmd, string, []byte, error) {
	var interp string
	switch shell {
	case "sh":
		interp = "/bin/sh"
	case "bash":
		interp = "/bin/bash"
		if _, err := os.Stat(interp); err != nil {
			interp = "/usr/bin/env bash"
		}
	default:
		return nil, "", nil, fmt.Errorf("interpréteur %q non pris en charge sur %s", shell, platformName())
	}
	path := filepath.Join(dir, "script.sh")
	c := shellCommand(interp + " " + path)
	return c, path, []byte(script), nil
}

func killTree(c *exec.Cmd) {
	if c.Process != nil {
		_ = syscall.Kill(-c.Process.Pid, syscall.SIGKILL)
	}
}

func powerCommand(reboot bool) *exec.Cmd {
	if reboot {
		return plainCommand("/sbin/shutdown", "-r", "+1")
	}
	return plainCommand("/sbin/shutdown", "-h", "+1")
}

func wingetPath() string                                    { return "" }
func expandPath(p string) string                            { return os.ExpandEnv(p) }
func registryKeyExists(key string) bool                     { return false }
func isAdmin() bool                                         { return os.Geteuid() == 0 }
func secureDir(dir string)                                  { _ = os.Chmod(dir, 0o700) }
func supervise() bool                                       { return false }
func rustdeskCommand(path string, args ...string) *exec.Cmd { return plainCommand(path, args...) }

func elevate() bool { return false }

func decodeOEM(s string) string { return s }

// adDN : non disponible hors Windows (la synchronisation LDAP couvre Linux/macOS joints au domaine)
func adDN() string           { return "" }
func gpupdateOutput() string { return "" }
