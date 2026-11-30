// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

//go:build !linux

package main

// Windows : l'arrêt attend dans le script d'arrêt de la stratégie locale ; macOS : pas de point d'accroche
func inhibitUpdate(string) {}
