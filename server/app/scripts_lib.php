<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Bibliothèque de scripts : scripts prêts à l'emploi + scripts personnels (table scripts)

const SCRIPT_CATEGORIES = ['diag' => 'Diagnostic', 'reseau' => 'Réseau', 'maintenance' => 'Maintenance', 'maj' => 'Mises à jour',
    'securite' => 'Sécurité', 'utilisateurs' => 'Utilisateurs', 'impression' => 'Impression', 'divers' => 'Divers'];

/** [clé, nom, catégorie, plateforme, interpréteur, description, contenu] */
function builtin_scripts(): array
{
    static $list = null;
    if ($list !== null) return $list;
    $W = 'windows';
    $L = 'linux';
    $M = 'macos';
    $raw = [
        // ---------------------------------------------------------------- Windows
        ['w-sysinfo', 'Résumé du système', 'diag', $W, 'powershell', 'OS, démarrage, processeur, mémoire et disques en un coup d\'œil.', <<<'PS'
$os = Get-CimInstance Win32_OperatingSystem
$cs = Get-CimInstance Win32_ComputerSystem
"Poste      : $env:COMPUTERNAME ($($cs.Manufacturer) $($cs.Model))"
"Système    : $($os.Caption) $($os.Version)"
"Démarré le : $($os.LastBootUpTime)  (depuis $([int]((Get-Date) - $os.LastBootUpTime).TotalHours) h)"
"Mémoire    : $([math]::Round(($os.TotalVisibleMemorySize - $os.FreePhysicalMemory)/1MB,1)) Go utilisés sur $([math]::Round($os.TotalVisibleMemorySize/1MB,1)) Go"
"Utilisateur: $($cs.UserName)"
""
Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=3' | Select-Object DeviceID, @{n='Taille (Go)';e={[math]::Round($_.Size/1GB)}}, @{n='Libre (Go)';e={[math]::Round($_.FreeSpace/1GB,1)}}, @{n='Libre %';e={[math]::Round($_.FreeSpace*100/$_.Size)}} | Format-Table -AutoSize
PS],
        ['w-top', 'Processus les plus gourmands', 'diag', $W, 'powershell', 'Les 15 processus qui consomment le plus de processeur et de mémoire.', <<<'PS'
"== Processeur (temps cumulé) =="
Get-Process | Sort-Object CPU -Descending | Select-Object -First 15 Name, Id, @{n='CPU (s)';e={[math]::Round($_.CPU)}}, @{n='RAM (Mo)';e={[math]::Round($_.WorkingSet64/1MB)}} | Format-Table -AutoSize
"== Mémoire =="
Get-Process | Sort-Object WorkingSet64 -Descending | Select-Object -First 15 Name, Id, @{n='RAM (Mo)';e={[math]::Round($_.WorkingSet64/1MB)}} | Format-Table -AutoSize
PS],
        ['w-services', 'Services automatiques arrêtés', 'diag', $W, 'powershell', 'Services configurés en démarrage automatique mais qui ne tournent pas.', <<<'PS'
Get-CimInstance Win32_Service -Filter "StartMode='Auto' AND State<>'Running'" | Select-Object Name, DisplayName, State, ExitCode | Format-Table -AutoSize
PS],
        ['w-events', 'Erreurs système des dernières 24 h', 'diag', $W, 'powershell', 'Événements critiques et erreurs du journal Système.', <<<'PS'
Get-WinEvent -FilterHashtable @{LogName='System'; Level=1,2; StartTime=(Get-Date).AddHours(-24)} -MaxEvents 50 -ErrorAction SilentlyContinue |
  Select-Object TimeCreated, ProviderName, Id, @{n='Message';e={($_.Message -split "`n")[0]}} | Format-Table -AutoSize -Wrap
PS],
        ['w-reboots', 'Historique des redémarrages', 'diag', $W, 'powershell', 'Derniers démarrages, arrêts et redémarrages (avec leur origine).', <<<'PS'
Get-WinEvent -FilterHashtable @{LogName='System'; Id=6005,6006,6008,1074} -MaxEvents 30 -ErrorAction SilentlyContinue |
  Select-Object TimeCreated, Id, @{n='Événement';e={ switch ($_.Id) { 6005 {'Démarrage'} 6006 {'Arrêt propre'} 6008 {'Arrêt inattendu'} 1074 {($_.Message -split "`n")[0]} } }} | Format-Table -AutoSize -Wrap
PS],
        ['w-recent-sw', 'Logiciels installés récemment', 'diag', $W, 'powershell', 'Logiciels installés ces 30 derniers jours.', <<<'PS'
$limite = (Get-Date).AddDays(-30).ToString('yyyyMMdd')
Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*','HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*' -ErrorAction SilentlyContinue |
  Where-Object { $_.DisplayName -and $_.InstallDate -ge $limite } | Sort-Object InstallDate -Descending |
  Select-Object InstallDate, DisplayName, DisplayVersion, Publisher | Format-Table -AutoSize
PS],
        ['w-ipconfig', 'Configuration réseau complète', 'reseau', $W, 'cmd', 'Adresses IP, passerelles, DNS, DHCP (ipconfig /all).', "ipconfig /all"],
        ['w-dns', 'Vider le cache DNS', 'reseau', $W, 'cmd', 'Vide le cache DNS et réenregistre le poste dans le DNS.', "ipconfig /flushdns\nipconfig /registerdns"],
        ['w-nettest', 'Test de connectivité', 'reseau', $W, 'powershell', 'Passerelle, Internet, résolution DNS et accès au serveur OpenVigie.', <<<'PS'
$gw = (Get-NetRoute -DestinationPrefix '0.0.0.0/0' -ErrorAction SilentlyContinue | Sort-Object RouteMetric | Select-Object -First 1).NextHop
"Passerelle $gw : " + $(if ($gw -and (Test-Connection $gw -Count 2 -Quiet)) { 'OK' } else { 'ÉCHEC' })
"Internet (1.1.1.1) : " + $(if (Test-Connection 1.1.1.1 -Count 2 -Quiet) { 'OK' } else { 'ÉCHEC' })
try { $r = Resolve-DnsName www.microsoft.com -ErrorAction Stop | Select-Object -First 1; "DNS : OK ($($r.Name))" } catch { "DNS : ÉCHEC ($($_.Exception.Message))" }
Test-NetConnection -ComputerName www.microsoft.com -Port 443 | Select-Object ComputerName, RemoteAddress, TcpTestSucceeded | Format-List
PS],
        ['w-gpupdate', 'Appliquer les stratégies de groupe (GPO)', 'maintenance', $W, 'cmd', 'Force l\'application immédiate des GPO ordinateur et utilisateur.', "gpupdate /force"],
        ['w-temp', 'Nettoyer les fichiers temporaires', 'maintenance', $W, 'powershell', 'Supprime les fichiers temporaires de plus de 7 jours (Windows et utilisateurs) et vide la corbeille.', <<<'PS'
$avant = (Get-PSDrive C).Free
$limite = (Get-Date).AddDays(-7)
$dossiers = @("$env:SystemRoot\Temp") + (Get-ChildItem 'C:\Users' -Directory -ErrorAction SilentlyContinue | ForEach-Object { Join-Path $_.FullName 'AppData\Local\Temp' })
foreach ($d in $dossiers) {
  if (Test-Path $d) { Get-ChildItem $d -Recurse -Force -ErrorAction SilentlyContinue | Where-Object { $_.LastWriteTime -lt $limite } | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue }
}
Clear-RecycleBin -Force -ErrorAction SilentlyContinue
"Espace libéré : $([math]::Round(((Get-PSDrive C).Free - $avant)/1MB)) Mo"
PS],
        ['w-bigdirs', 'Dossiers les plus volumineux', 'maintenance', $W, 'powershell', 'Taille des profils utilisateurs et des grands dossiers du disque C:.', <<<'PS'
function Taille($p) { [math]::Round((Get-ChildItem $p -Recurse -Force -File -ErrorAction SilentlyContinue | Measure-Object Length -Sum).Sum / 1GB, 2) }
'== Profils utilisateurs (Go) =='
Get-ChildItem C:\Users -Directory -ErrorAction SilentlyContinue | ForEach-Object { [pscustomobject]@{ Profil = $_.Name; Go = Taille $_.FullName } } | Sort-Object Go -Descending | Format-Table -AutoSize
'== Dossiers système (Go) =='
'C:\Windows','C:\Program Files','C:\Program Files (x86)','C:\ProgramData' | ForEach-Object { [pscustomobject]@{ Dossier = $_; Go = Taille $_ } } | Format-Table -AutoSize
PS],
        ['w-repair', 'Réparer Windows (DISM + SFC)', 'maintenance', $W, 'cmd', 'Répare l\'image système puis les fichiers protégés. Long (15 à 45 min) : augmentez le délai maximal.', "DISM /Online /Cleanup-Image /RestoreHealth\nsfc /scannow"],
        ['w-time', 'Resynchroniser l\'heure', 'maintenance', $W, 'cmd', 'Force la synchronisation de l\'horloge avec la source de temps.', "net start w32time\nw32tm /resync /force\nw32tm /query /status"],
        ['w-wu-list', 'Mises à jour Windows en attente', 'maj', $W, 'powershell', 'Liste les mises à jour disponibles non installées.', <<<'PS'
$s = (New-Object -ComObject Microsoft.Update.Session).CreateUpdateSearcher()
$r = $s.Search("IsInstalled=0 and Type='Software' and IsHidden=0")
if ($r.Updates.Count -eq 0) { 'Aucune mise à jour en attente.' } else { $r.Updates | ForEach-Object { "{0}  ({1} Mo)" -f $_.Title, [math]::Round($_.MaxDownloadSize/1MB) } }
PS],
        ['w-wu-install', 'Installer les mises à jour Windows', 'maj', $W, 'powershell', 'Télécharge et installe les mises à jour en attente, sans redémarrer. Augmentez le délai maximal (1 h).', <<<'PS'
$session = New-Object -ComObject Microsoft.Update.Session
$r = $session.CreateUpdateSearcher().Search("IsInstalled=0 and Type='Software' and IsHidden=0")
if ($r.Updates.Count -eq 0) { 'Aucune mise à jour en attente.'; exit 0 }
$liste = New-Object -ComObject Microsoft.Update.UpdateColl
foreach ($u in $r.Updates) { if (-not $u.EulaAccepted) { $u.AcceptEula() }; [void]$liste.Add($u); "À installer : $($u.Title)" }
$dl = $session.CreateUpdateDownloader(); $dl.Updates = $liste; [void]$dl.Download()
$inst = $session.CreateUpdateInstaller(); $inst.Updates = $liste; $res = $inst.Install()
"Résultat : code $($res.ResultCode) — redémarrage nécessaire : $($res.RebootRequired)"
PS],
        ['w-wu-reset', 'Réinitialiser Windows Update', 'maj', $W, 'cmd', 'Arrête les services, renomme le cache de Windows Update puis relance les services.', "net stop wuauserv\nnet stop bits\nnet stop cryptsvc\nren %SystemRoot%\\SoftwareDistribution SoftwareDistribution.old-%RANDOM%\nnet start cryptsvc\nnet start bits\nnet start wuauserv\necho Termine."],
        ['w-defender', 'Analyse antivirus rapide (Defender)', 'securite', $W, 'powershell', 'Met à jour les signatures puis lance une analyse rapide.', "Update-MpSignature\nStart-MpScan -ScanType QuickScan\nGet-MpComputerStatus | Select-Object AntivirusSignatureLastUpdated, QuickScanEndTime, RealTimeProtectionEnabled | Format-List\nGet-MpThreatDetection | Select-Object -First 10 InitialDetectionTime, ThreatID, ActionSuccess | Format-Table"],
        ['w-bitlocker', 'État du chiffrement BitLocker', 'securite', $W, 'cmd', 'Protection et avancement du chiffrement de chaque volume.', "manage-bde -status"],
        ['w-admins', 'Membres du groupe Administrateurs', 'securite', $W, 'powershell', 'Comptes ayant les droits d\'administration locale.', "Get-LocalGroupMember -SID S-1-5-32-544 | Select-Object Name, ObjectClass, PrincipalSource | Format-Table -AutoSize"],
        ['w-add-admin', 'Ajouter un administrateur local', 'utilisateurs', $W, 'powershell', 'Ajoute un compte (local ou du domaine) au groupe Administrateurs. Modifiez la première ligne.', "\$Compte = 'DOMAINE\\utilisateur'   # <-- à modifier\nAdd-LocalGroupMember -SID S-1-5-32-544 -Member \$Compte\nGet-LocalGroupMember -SID S-1-5-32-544 | Select-Object Name"],
        ['w-sessions', 'Sessions ouvertes', 'utilisateurs', $W, 'cmd', 'Utilisateurs connectés (console et bureau à distance).', "query user 2>nul || echo Aucune session ouverte"],
        ['w-msg', 'Envoyer un message à l\'utilisateur', 'utilisateurs', $W, 'cmd', 'Affiche un message sur la session ouverte. Modifiez le texte.', "msg * /TIME:300 \"Le service informatique va intervenir sur votre poste dans 10 minutes. Merci d'enregistrer votre travail.\""],
        ['w-reboot-20h', 'Redémarrer ce soir à 20 h', 'utilisateurs', $W, 'powershell', 'Programme un redémarrage à 20 h, annoncé à l\'utilisateur.', <<<'PS'
$cible = (Get-Date).Date.AddHours(20)
if ($cible -lt (Get-Date)) { $cible = $cible.AddDays(1) }
$sec = [int]($cible - (Get-Date)).TotalSeconds
shutdown /r /t $sec /c "Redémarrage programmé par le service informatique à $($cible.ToString('HH:mm'))."
"Redémarrage programmé le $cible (annulable avec shutdown /a)."
PS],
        ['w-spooler', 'Redémarrer le spouleur d\'impression', 'impression', $W, 'powershell', 'Vide la file d\'attente bloquée et relance le service d\'impression.', <<<'PS'
Stop-Service Spooler -Force
Remove-Item "$env:SystemRoot\System32\spool\PRINTERS\*" -Force -ErrorAction SilentlyContinue
Start-Service Spooler
Get-Service Spooler | Select-Object Name, Status
PS],
        ['w-printers', 'Imprimantes installées', 'impression', $W, 'powershell', 'Imprimantes, pilotes, ports et imprimante par défaut.', "Get-Printer | Select-Object Name, DriverName, PortName, Shared, PrinterStatus | Format-Table -AutoSize"],

        // ---------------------------------------------------------------- Linux
        ['l-sysinfo', 'Résumé du système', 'diag', $L, 'bash', 'Distribution, noyau, démarrage, mémoire et disques.', "hostnamectl 2>/dev/null || uname -a\necho; uptime\necho; free -h\necho; df -hT -x tmpfs -x devtmpfs -x squashfs -x overlay"],
        ['l-top', 'Processus les plus gourmands', 'diag', $L, 'bash', 'Les 15 processus qui consomment le plus de processeur et de mémoire.', "echo '== Processeur =='\nps aux --sort=-%cpu | head -16\necho\necho '== Mémoire =='\nps aux --sort=-%mem | head -16"],
        ['l-failed', 'Services en échec', 'diag', $L, 'bash', 'Unités systemd en échec.', "systemctl --failed --no-pager"],
        ['l-journal', 'Erreurs récentes du journal', 'diag', $L, 'bash', 'Erreurs enregistrées depuis le dernier démarrage.', "journalctl -p err -b --no-pager | tail -100"],
        ['l-net', 'Configuration réseau', 'reseau', $L, 'bash', 'Interfaces, routes, DNS et test de connectivité.', "ip -brief address\necho; ip route\necho; (resolvectl status 2>/dev/null || cat /etc/resolv.conf) | head -30\necho; ping -c 2 1.1.1.1"],
        ['l-updates', 'Mises à jour disponibles', 'maj', $L, 'bash', 'Paquets pouvant être mis à jour.', "if command -v apt-get >/dev/null; then apt-get update -qq && apt list --upgradable 2>/dev/null; elif command -v dnf >/dev/null; then dnf check-update; fi; exit 0"],
        ['l-upgrade', 'Installer toutes les mises à jour', 'maj', $L, 'bash', 'Met à jour tous les paquets (sans redémarrer).', "if command -v apt-get >/dev/null; then export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get -y -o Dpkg::Options::=--force-confold full-upgrade; elif command -v dnf >/dev/null; then dnf -y upgrade; fi\n[ -f /var/run/reboot-required ] && echo 'Redémarrage nécessaire.' || true"],
        ['l-reboot-req', 'Redémarrage nécessaire ?', 'maj', $L, 'bash', 'Indique si des mises à jour attendent un redémarrage.', "if [ -f /var/run/reboot-required ]; then echo 'OUI :'; cat /var/run/reboot-required.pkgs 2>/dev/null; elif command -v needs-restarting >/dev/null; then needs-restarting -r; else echo 'Non'; fi"],
        ['l-clean', 'Nettoyage du système', 'maintenance', $L, 'bash', 'Paquets inutiles, cache des paquets et journaux de plus de 7 jours.', "df -h / | tail -1\nif command -v apt-get >/dev/null; then apt-get -y autoremove && apt-get clean; elif command -v dnf >/dev/null; then dnf -y autoremove && dnf clean all; fi\njournalctl --vacuum-time=7d\ndf -h / | tail -1"],
        ['l-bigdirs', 'Dossiers les plus volumineux', 'maintenance', $L, 'bash', 'Les plus gros dossiers de /home, /var et /opt.', "du -xh --max-depth=2 /home /var /opt 2>/dev/null | sort -rh | head -25"],
        ['l-time', 'Synchronisation de l\'heure', 'maintenance', $L, 'bash', 'État de la synchronisation NTP.', "timedatectl\n(chronyc tracking 2>/dev/null || timedatectl timesync-status 2>/dev/null) | head -20"],
        ['l-users', 'Utilisateurs connectés et dernières connexions', 'utilisateurs', $L, 'bash', 'Sessions en cours et 20 dernières connexions.', "who\necho; last -n 20"],

        // ---------------------------------------------------------------- macOS
        ['m-sysinfo', 'Résumé du système', 'diag', $M, 'bash', 'Version de macOS, démarrage, matériel et disque.', "sw_vers\necho; uptime\necho; system_profiler SPHardwareDataType | sed -n '5,20p'\necho; df -h /"],
        ['m-top', 'Processus les plus gourmands', 'diag', $M, 'bash', 'Les 15 processus qui consomment le plus de processeur.', "ps aux -r | head -16"],
        ['m-updates', 'Mises à jour disponibles', 'maj', $M, 'bash', 'Mises à jour macOS et logiciels Apple disponibles.', "softwareupdate -l 2>&1"],
        ['m-upgrade', 'Installer les mises à jour', 'maj', $M, 'bash', 'Installe toutes les mises à jour disponibles (sans redémarrer).', "softwareupdate -i -a 2>&1"],
        ['m-dns', 'Vider le cache DNS', 'reseau', $M, 'bash', 'Vide le cache DNS de macOS.', "dscacheutil -flushcache && killall -HUP mDNSResponder && echo 'Cache DNS vidé.'"],
        ['m-security', 'État de sécurité', 'securite', $M, 'bash', 'FileVault, pare-feu, Gatekeeper et protection du système.', "fdesetup status\n/usr/libexec/ApplicationFirewall/socketfilterfw --getglobalstate\nspctl --status\ncsrutil status"],
    ];
    $list = [];
    foreach ($raw as [$key, $name, $cat, $pf, $shell, $desc, $content]) {
        $list[$key] = ['key' => $key, 'name' => $name, 'category' => $cat, 'platform' => $pf, 'shell' => $shell, 'description' => $desc,
            'content' => $content, 'builtin' => true];
    }
    return $list;
}

/** Tous les scripts (prêts à l'emploi + personnels), éventuellement filtrés par plateforme */
function all_scripts(?string $platform = null): array
{
    $out = builtin_scripts();
    foreach (rows('SELECT * FROM scripts ORDER BY name') as $s) {
        $out['c' . $s['id']] = ['key' => 'c' . $s['id'], 'id' => (int)$s['id'], 'name' => $s['name'], 'category' => $s['category'] ?: 'divers',
            'platform' => $s['platform'], 'shell' => $s['shell'], 'description' => (string)$s['description'], 'content' => $s['content'],
            'builtin' => false, 'created_by' => $s['created_by']];
    }
    if ($platform === 'unix') $out = array_filter($out, fn($s) => $s['platform'] !== 'windows');
    elseif ($platform) $out = array_filter($out, fn($s) => $s['platform'] === $platform);
    uasort($out, fn($a, $b) => [$a['builtin'] ? 1 : 0, $a['category'], $a['name']] <=> [$b['builtin'] ? 1 : 0, $b['category'], $b['name']]);
    return $out;
}

/**
 * Sélecteur de script : remplit le champ texte $textareaId (et la liste d'interpréteurs $shellId) du formulaire.
 * $platform : limite aux scripts d'une plateforme (null = tous, groupés par plateforme).
 */
function script_picker(string $textareaId, string $shellId, ?string $platform = null): string
{
    $scripts = all_scripts($platform);
    $data = [];
    $h = '<div class="script-pick"><select class="script-picker w100" data-target="' . h($textareaId) . '" data-shell="' . h($shellId) . '"><option value="">📚 Choisir dans la bibliothèque…</option>';
    $byGroup = [];
    foreach ($scripts as $s) {
        $grp = ($s['builtin'] ? '' : 'Mes scripts — ') . (PLATFORMS[$s['platform']] ?? $s['platform']) . ' — ' . (SCRIPT_CATEGORIES[$s['category']] ?? $s['category']);
        $byGroup[$s['builtin'] ? 1 : 0][$grp][] = $s;
    }
    ksort($byGroup);
    foreach ($byGroup as $groups) {
        foreach ($groups as $grp => $items) {
            $h .= '<optgroup label="' . h($grp) . '">';
            foreach ($items as $s) {
                $h .= '<option value="' . h($s['key']) . '" title="' . h($s['description']) . '">' . h($s['name']) . '</option>';
                $data[$s['key']] = ['shell' => $s['shell'], 'content' => $s['content'], 'desc' => $s['description']];
            }
            $h .= '</optgroup>';
        }
    }
    $h .= '</select><script type="application/json" class="script-data">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script><div class="script-desc muted small"></div></div>';
    return $h;
}
