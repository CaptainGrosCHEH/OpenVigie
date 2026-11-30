<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    audit('logout');
    $_SESSION = [];
    session_destroy();
}
redirect('index.php');
