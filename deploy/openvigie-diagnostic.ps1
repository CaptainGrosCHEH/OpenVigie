# SPDX-License-Identifier: AGPL-3.0-or-later
# =============================================================================
#  OpenVigie — diagnostic de l'agent sur un poste Windows
#  A lancer en administrateur :
#    powershell -ExecutionPolicy Bypass -File .\openvigie-diagnostic.ps1
#  Options : -Server https://votre-serveur/ -Share \\domaine\NETLOGON\openvigie
#  Produit un rapport sur le Bureau (aucune modification du poste).
#  Jeton et secret de l'agent sont masqués dans le rapport.
# =============================================================================
param(
    [string]$Server = 'https://vigie.exemple.fr/',
    [string]$Share  = '\\corp.local\NETLOGON\openvigie'
)

$ErrorActionPreference = 'Continue'
# Bureau public : visible même si les droits administrateur viennent d'un autre compte
$report = Join-Path "$env:PUBLIC\Desktop" ("openvigie-diagnostic-{0}-{1:yyyyMMdd-HHmm}.txt" -f $env:COMPUTERNAME, (Get-Date))
$out = New-Object System.Collections.Generic.List[string]
$problems = New-Object System.Collections.Generic.List[string]

function Section($t) { $out.Add(''); $out.Add(('=' * 78)); $out.Add(" $t"); $out.Add(('=' * 78)); Write-Host "-> $t" -ForegroundColor Cyan }
function Line($t)    { $out.Add([string]$t) }
function Problem($t) { $problems.Add($t); $out.Add("  !! $t"); Write-Host "   !! $t" -ForegroundColor Yellow }
function Good($t)    { $out.Add("  OK $t"); Write-Host "   OK $t" -ForegroundColor Green }
function Mask([string]$s) { if (-not $s) { return '' } if ($s.Length -le 8) { return '****' } return $s.Substring(0, 4) + '…' + $s.Substring($s.Length - 4) }
function Tail($path, $n) {
    if (Test-Path -LiteralPath $path) {
        Line "  --- $path (dernières lignes) ---"
        Get-Content -LiteralPath $path -Tail $n -ErrorAction SilentlyContinue | ForEach-Object { Line "  $_" }
    } else { Line "  (fichier absent : $path)" }
}

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) { Write-Host "Relancez ce script en administrateur (clic droit > Exécuter en tant qu'administrateur)." -ForegroundColor Red }

$uri = [Uri]$Server
$hostName = $uri.Host
$port = if ($uri.Port -gt 0) { $uri.Port } else { 443 }

# ---------------------------------------------------------------------------
Section "Poste"
$os = Get-CimInstance Win32_OperatingSystem
$cs = Get-CimInstance Win32_ComputerSystem
Line "  Nom            : $env:COMPUTERNAME"
Line "  Domaine        : $($cs.Domain) (membre d'un domaine : $($cs.PartOfDomain))"
Line "  Windows        : $($os.Caption) $($os.Version) ($env:PROCESSOR_ARCHITECTURE)"
Line "  Démarré le     : $($os.LastBootUpTime)"
Line "  Date du rapport: $(Get-Date -Format 'dd/MM/yyyy HH:mm:ss') (fuseau $((Get-TimeZone).Id))"
Line "  Administrateur : $isAdmin"
Line "  Serveur testé  : $Server"
Line "  Partage testé  : $Share"

# ---------------------------------------------------------------------------
Section "Stratégie de groupe (GPO) appliquée à l'ordinateur"
try {
    $gp = (gpresult /r /scope computer 2>&1) | Out-String
    $gp -split "`r?`n" | Where-Object { $_.Trim() } | Select-Object -First 60 | ForEach-Object { Line "  $_" }
    if ($gp -match 'OpenVigie') { Good "une GPO contenant « OpenVigie » est appliquée" }
    else { Problem "aucune GPO « OpenVigie » dans la liste des stratégies appliquées à l'ordinateur (OU, filtrage de sécurité, ou poste pas encore redémarré ?)" }
} catch { Problem "gpresult impossible : $_" }

Line ''
Line "  Exécutions de scripts de démarrage (journal Group Policy, 7 derniers jours) :"
try {
    Get-WinEvent -LogName 'Microsoft-Windows-GroupPolicy/Operational' -MaxEvents 400 -ErrorAction Stop |
        Where-Object { $_.Id -in 5016, 7016, 7017, 6016 -and $_.TimeCreated -gt (Get-Date).AddDays(-7) } |
        Select-Object -First 15 | ForEach-Object { Line ("  {0:dd/MM HH:mm} [{1}] {2}" -f $_.TimeCreated, $_.Id, ($_.Message -replace "`r?`n", ' ')) }
} catch { Line "  (journal indisponible : $_)" }

# ---------------------------------------------------------------------------
Section "Partage d'installation"
foreach ($f in 'vigie-agent-windows-amd64.exe', 'vigie-agent-windows-arm64.exe') {
    $p = Join-Path $Share $f
    if (Test-Path -LiteralPath $p) { $i = Get-Item -LiteralPath $p; Good "$p ($([math]::Round($i.Length/1MB,1)) Mo, $($i.LastWriteTime))" }
    elseif ($f -like '*amd64*') { Problem "binaire introuvable ou partage inaccessible : $p" }
    else { Line "  (absent, utile seulement pour les postes ARM : $p)" }
}
Line "  (test fait avec le compte $env:USERNAME ; au démarrage, c'est le compte ORDINATEUR qui lit le partage)"

# ---------------------------------------------------------------------------
Section "Journal du script GPO"
Tail "$env:ProgramData\vigie-agent-install.log" 40
if (-not (Test-Path "$env:ProgramData\vigie-agent-install.log")) { Problem "le script de démarrage GPO ne s'est jamais exécuté sur ce poste (pas de journal)" }

# ---------------------------------------------------------------------------
Section "Installation de l'agent"
$exe = "$env:ProgramFiles\OpenVigie\vigie-agent.exe"
if (Test-Path -LiteralPath $exe) {
    $v = (& $exe version 2>&1) | Out-String
    Good "agent présent : $exe — $($v.Trim())"
} else { Problem "agent absent : $exe" }
if (Test-Path "$env:ProgramFiles\ParcAgent\parcagent.exe") { Line "  ancien agent ParcAdmin présent : $env:ProgramFiles\ParcAgent\parcagent.exe" }

$task = (schtasks /Query /TN "OpenVigie Agent" /V /FO LIST 2>&1) | Out-String
if ($LASTEXITCODE -eq 0) {
    Good "tâche planifiée « OpenVigie Agent » présente"
    $task -split "`r?`n" | Where-Object { $_ -match 'Statut|Status|Dernier|Last|Prochaine|Next|Exécuter en tant|Run As|Tâche à exécuter|Task To Run' } | ForEach-Object { Line "  $_" }
} else { Problem "tâche planifiée « OpenVigie Agent » absente" }

$procs = Get-Process -Name 'vigie-agent' -ErrorAction SilentlyContinue
if ($procs) { Good "processus en cours : $(($procs | ForEach-Object { "PID $($_.Id)" }) -join ', ')" }
elseif (Test-Path -LiteralPath $exe) { Problem "l'agent est installé mais aucun processus vigie-agent ne tourne" }

$un = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\OpenVigieAgent' -ErrorAction SilentlyContinue
if ($un) { Line "  « Applications installées » : $($un.DisplayName) $($un.DisplayVersion)" }

# ---------------------------------------------------------------------------
Section "Configuration de l'agent"
$cfgPath = "$env:ProgramData\OpenVigie\config.json"
$cfg = $null
if (Test-Path -LiteralPath $cfgPath) {
    try {
        $cfg = Get-Content -LiteralPath $cfgPath -Raw | ConvertFrom-Json
        Line "  serveur        : $($cfg.server)"
        Line "  agent_id       : $($cfg.agent_id)"
        Line "  secret         : $(if ($cfg.secret) { 'présent (' + (Mask $cfg.secret) + ')' } else { 'ABSENT — poste non enrôlé' })"
        Line "  jeton          : $(Mask $cfg.token)"
        Line "  empreinte      : $($cfg.pin_sha256)"
        Line "  certificat AC  : $($cfg.ca_file)"
        Line "  clé signature  : $(if ($cfg.signing_key) { 'oui (' + (Mask $cfg.signing_key) + ')' } else { 'non' })"
        if (-not $cfg.agent_id -or -not $cfg.secret) { Problem "config.json présent mais l'enrôlement n'a pas abouti (pas d'agent_id / secret)" }
        if ($cfg.server -and ($cfg.server.TrimEnd('/') -ne $Server.TrimEnd('/'))) { Problem "l'agent pointe vers $($cfg.server), différent du serveur attendu $Server" }
    } catch { Problem "config.json illisible : $_" }
} else { Problem "pas de configuration ($cfgPath) : l'agent n'a jamais été enrôlé" }

# ---------------------------------------------------------------------------
Section "Réseau vers le serveur"
try {
    $ips = [System.Net.Dns]::GetHostAddresses($hostName) | ForEach-Object { $_.IPAddressToString }
    Good "DNS : $hostName -> $($ips -join ', ')"
} catch { Problem "DNS : $hostName introuvable ($($_.Exception.InnerException.Message)) — ajoutez l'enregistrement dans la zone DNS" }

$tcp = Test-NetConnection -ComputerName $hostName -Port $port -WarningAction SilentlyContinue
if ($tcp.TcpTestSucceeded) { Good "port $port joignable ($($tcp.RemoteAddress))" } else { Problem "port $port injoignable sur $hostName (pare-feu, serveur arrêté ?)" }

$proxy = (netsh winhttp show proxy) -join ' '
Line "  Proxy WinHTTP  : $($proxy -replace '\s+', ' ')"

# certificat présenté par le serveur (accepté quel qu'il soit, pour pouvoir l'examiner)
$srvFp = $null
if ($tcp.TcpTestSucceeded -and $uri.Scheme -eq 'https') {
    try {
        $client = New-Object System.Net.Sockets.TcpClient($hostName, $port)
        $ssl = New-Object System.Net.Security.SslStream($client.GetStream(), $false, ({ $true }))
        $ssl.AuthenticateAsClient($hostName)
        $cert = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2($ssl.RemoteCertificate)
        $sha = [System.Security.Cryptography.SHA256]::Create().ComputeHash($cert.RawData)
        $srvFp = ($sha | ForEach-Object { $_.ToString('X2') }) -join ':'
        Line "  Certificat     : $($cert.Subject) — émis par $($cert.Issuer)"
        Line "  Valide         : du $($cert.NotBefore) au $($cert.NotAfter)"
        Line "  Empreinte      : $srvFp"
        Line "  Protocole TLS  : $($ssl.SslProtocol)"
        $chain = New-Object System.Security.Cryptography.X509Certificates.X509Chain
        if ($chain.Build($cert)) { Good "certificat approuvé par Windows" } else { Line "  certificat NON approuvé par Windows (normal s'il est auto-signé : l'agent utilise l'empreinte)" }
        $ssl.Dispose(); $client.Dispose()
        if ($cfg -and $cfg.pin_sha256) {
            $a = ($cfg.pin_sha256 -replace '[^0-9A-Fa-f]', '').ToUpper(); $b = ($srvFp -replace ':', '')
            if ($a -eq $b) { Good "l'empreinte configurée dans l'agent correspond au certificat du serveur" }
            else { Problem "EMPREINTE DIFFÉRENTE : agent = $($cfg.pin_sha256) / serveur = $srvFp" }
        }
    } catch { Problem "connexion TLS impossible : $($_.Exception.Message)" }
}

# l'API répond-elle ? (requête d'enrôlement vide : le serveur doit répondre « jeton invalide »)
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    [Net.ServicePointManager]::ServerCertificateValidationCallback = { $true }
    $req = [Net.WebRequest]::Create(($Server.TrimEnd('/') + '/api.php?a=enroll'))
    $req.Method = 'POST'; $req.ContentType = 'application/json'; $req.Timeout = 15000
    $bytes = [Text.Encoding]::UTF8.GetBytes('{}'); $req.ContentLength = $bytes.Length
    $s = $req.GetRequestStream(); $s.Write($bytes, 0, $bytes.Length); $s.Close()
    try { $resp = $req.GetResponse() } catch [Net.WebException] { $resp = $_.Exception.Response }
    if ($resp) {
        $body = (New-Object IO.StreamReader($resp.GetResponseStream())).ReadToEnd()
        $date = $resp.Headers['Date']
        Line "  API (HTTP $([int]$resp.StatusCode)) : $($body.Substring(0, [Math]::Min(200, $body.Length)))"
        if ($body -match 'invalide') { Good "API des agents opérationnelle" } else { Problem "réponse inattendue de l'API" }
        if ($date) {
            $srvTime = [DateTime]::ParseExact($date, 'r', [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]'AssumeUniversal,AdjustToUniversal')
            $skew = [int][Math]::Abs(((Get-Date).ToUniversalTime() - $srvTime).TotalSeconds)
            if ($skew -gt 240) { Problem "horloge décalée de $skew s avec le serveur (5 min maximum) : vérifiez la synchronisation de l'heure" }
            else { Good "horloge synchronisée avec le serveur (écart $skew s)" }
        }
        $resp.Close()
    }
} catch { Problem "appel de l'API impossible : $($_.Exception.Message)" }
finally { [Net.ServicePointManager]::ServerCertificateValidationCallback = $null }

# ---------------------------------------------------------------------------
Section "Test de l'agent (vigie-agent status)"
if (Test-Path -LiteralPath $exe) {
    $st = (& $exe status 2>&1) | Out-String
    $st -split "`r?`n" | Where-Object { $_.Trim() } | ForEach-Object { Line "  $_" }
    if ($st -match 'Connexion : OK') { Good "l'agent communique avec le serveur" }
    elseif ($st -match 'ÉCHEC|ECHEC|Non configur') { Problem "l'agent ne communique pas avec le serveur (voir ci-dessus)" }
}

# ---------------------------------------------------------------------------
Section "Journal de l'agent"
Tail "$env:ProgramData\OpenVigie\agent.log" 60

# ---------------------------------------------------------------------------
Section "Résumé"
if ($problems.Count -eq 0) { Good "aucun problème détecté" }
else { $problems | ForEach-Object { Line "  - $_" } }

$text = @("RAPPORT DE DIAGNOSTIC OPENVIGIE") + $out
# résumé en tête de rapport
$summary = @('', 'PROBLÈMES DÉTECTÉS :') + $(if ($problems.Count) { $problems | ForEach-Object { "  - $_" } } else { '  aucun' })
($text[0..0] + $summary + $text[1..($text.Count - 1)]) | Set-Content -LiteralPath $report -Encoding UTF8

Write-Host ''
if ($problems.Count) { Write-Host "$($problems.Count) problème(s) détecté(s)." -ForegroundColor Yellow } else { Write-Host "Aucun problème détecté." -ForegroundColor Green }
Write-Host "Rapport enregistré : $report" -ForegroundColor Cyan
Write-Host "Copiez son contenu dans la conversation pour l'analyse."
Start-Process notepad.exe -ArgumentList "`"$report`""
