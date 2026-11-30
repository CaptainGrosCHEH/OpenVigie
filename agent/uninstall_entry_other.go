// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build !windows

package main

func registerUninstallEntry() {}
func removeUninstallEntry()   {}
func elevateUninstall() bool  { return false }
