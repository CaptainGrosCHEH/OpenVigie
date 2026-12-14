// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie

package main

import "testing"

func TestValidHardwareUUID(t *testing.T) {
	for u, want := range map[string]bool{
		"4C4C4544-0052-3010-8048-B4C04F4E4B32": true,
		"7a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9": true,
		"00000000-0000-0000-0000-000000000000": false,
		"FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF": false,
		"03000200-0400-0500-0006-000700080009": false,
		"":                                     false,
		"pas-un-uuid":                          false,
	} {
		if got := validHardwareUUID(u); got != want {
			t.Errorf("validHardwareUUID(%q) = %v, attendu %v", u, got, want)
		}
	}
}
