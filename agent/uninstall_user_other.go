// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build !windows

package main

// uninstallPerUser : propre à Windows (logiciels installés dans le profil d'un utilisateur)
func uninstallPerUser(string, <-chan struct{}) (cmdResult, bool) { return cmdResult{}, false }
