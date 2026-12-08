<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Gestionnaire de logiciels : analyse des installeurs, génération des commandes, catalogue

const PACKAGE_KINDS = [
    'file'    => 'Installeur envoyé',
    'winget'  => 'winget',
    'linux'   => 'Paquet Linux (apt/dnf)',
    'brew'    => 'Homebrew',
    'script'  => 'Script',
    'portable' => 'Application portable (ZIP)',
    'custom'  => 'Avancé',
];

/** Marqueur de commande : l'agent retrouve et lance lui-même le désinstalleur */
const AUTO_UNINSTALL = '{auto}';

const PACKAGE_CATEGORIES = [
    'navigateur' => ['Navigateurs', '🌐'], 'bureautique' => ['Bureautique & PDF', '📄'], 'communication' => ['Communication', '💬'],
    'multimedia' => ['Multimédia', '🎬'], 'graphisme' => ['Graphisme', '🎨'], 'utilitaire' => ['Utilitaires', '🧰'],
    'securite' => ['Sécurité', '🛡'], 'admin' => ['Administration & accès distant', '🖧'], 'dev' => ['Développement', '⌨'],
    'runtime' => ['Composants & runtimes', '⚙'], 'metier' => ['Logiciels métier', '🏢'], 'autre' => ['Autres', '📦'],
];

/** Catégorie probable d'un logiciel d'après son nom (pour les paquets créés sans catégorie) */
function guess_category(string $name): string
{
    $n = strtolower($name);
    foreach (QUICK_CATALOG as $c) if (strtolower($c[0]) === $n || ($c[4] !== '' && str_contains($n, strtolower($c[4])))) return $c[5];
    $rules = ['navigateur' => '/firefox|chrome|edge|brave|opera|vivaldi/', 'bureautique' => '/office|pdf|acrobat|reader|word|excel/',
        'communication' => '/teams|zoom|slack|thunderbird|outlook|discord|signal/', 'multimedia' => '/vlc|audio|video|media|player/',
        'securite' => '/antivirus|defender|eset|sophos|kaspersky|bitdefender|keepass|bitwarden|veracrypt/', 'admin' => '/rustdesk|anydesk|teamviewer|vnc|putty|winscp|ssh|rdp/',
        'dev' => '/python|node|git|visual studio|code|java jdk|docker/', 'runtime' => '/runtime|redistributable|vcredist|\.net|java|jre/'];
    foreach ($rules as $cat => $re) if (preg_match($re, $n)) return $cat;
    return 'autre';
}

/**
 * Catalogue d'ajout rapide : [nom, winget, apt/dnf, cask brew, nom de détection, catégorie, description]
 * Les identifiants winget proviennent du dépôt officiel winget-pkgs.
 */
const QUICK_CATALOG = [
    ['Mozilla Firefox',        'Mozilla.Firefox',                  'firefox',        'firefox',             'Mozilla Firefox', 'navigateur', 'Navigateur web libre'],
    ['Google Chrome',          'Google.Chrome',                    '',               'google-chrome',       'Google Chrome', 'navigateur', 'Navigateur web de Google'],
    ['Microsoft Edge',         'Microsoft.Edge',                   '',               'microsoft-edge',      'Microsoft Edge', 'navigateur', 'Navigateur web de Microsoft'],
    ['Brave',                  'Brave.Brave',                      '',               'brave-browser',       'Brave', 'navigateur', 'Navigateur axé sur la vie privée'],
    ['Opera',                  'Opera.Opera',                      '',               'opera',               'Opera', 'navigateur', 'Navigateur web'],
    ['LibreOffice',            'TheDocumentFoundation.LibreOffice','libreoffice',    'libreoffice',         'LibreOffice', 'bureautique', 'Suite bureautique libre'],
    ['ONLYOFFICE',             'ONLYOFFICE.DesktopEditors',        '',               'onlyoffice',          'ONLYOFFICE', 'bureautique', 'Suite bureautique compatible Microsoft Office'],
    ['Adobe Acrobat Reader',   'Adobe.Acrobat.Reader.64-bit',      '',               'adobe-acrobat-reader','Adobe Acrobat', 'bureautique', 'Lecteur PDF'],
    ['Foxit PDF Reader',       'Foxit.FoxitReader',                '',               'foxit-pdf-reader',    'Foxit PDF Reader', 'bureautique', 'Lecteur PDF léger'],
    ['SumatraPDF',             'SumatraPDF.SumatraPDF',            '',               '',                    'SumatraPDF', 'bureautique', 'Lecteur PDF très léger'],
    ['PDF24 Creator',          'geeksoftwareGmbH.PDF24Creator',    '',               '',                    'PDF24', 'bureautique', 'Création, fusion et compression de PDF'],
    ['Notepad++',              'Notepad++.Notepad++',              '',               '',                    'Notepad++', 'bureautique', 'Éditeur de texte avancé'],
    ['Joplin',                 'Joplin.Joplin',                    '',               'joplin',              'Joplin', 'bureautique', 'Prise de notes'],
    ['Obsidian',               'Obsidian.Obsidian',                '',               'obsidian',            'Obsidian', 'bureautique', 'Prise de notes en Markdown'],
    ['Thunderbird',            'Mozilla.Thunderbird',              'thunderbird',    'thunderbird',         'Thunderbird', 'communication', 'Messagerie électronique'],
    ['Microsoft Teams',        'Microsoft.Teams',                  '',               'microsoft-teams',     'Microsoft Teams', 'communication', 'Visioconférence et messagerie'],
    ['Zoom',                   'Zoom.Zoom',                        '',               'zoom',                'Zoom', 'communication', 'Visioconférence'],
    ['Slack',                  'SlackTechnologies.Slack',          '',               'slack',               'Slack', 'communication', 'Messagerie d\'équipe'],
    ['Discord',                'Discord.Discord',                  '',               'discord',             'Discord', 'communication', 'Messagerie vocale et texte'],
    ['Signal',                 'OpenWhisperSystems.Signal',        '',               'signal',              'Signal', 'communication', 'Messagerie chiffrée'],
    ['VLC',                    'VideoLAN.VLC',                     'vlc',            'vlc',                 'VLC', 'multimedia', 'Lecteur audio et vidéo universel'],
    ['Audacity',               'Audacity.Audacity',                'audacity',       'audacity',            'Audacity', 'multimedia', 'Édition audio'],
    ['OBS Studio',             'OBSProject.OBSStudio',             'obs-studio',     'obs',                 'OBS Studio', 'multimedia', 'Enregistrement et diffusion vidéo'],
    ['HandBrake',              'HandBrake.HandBrake',              'handbrake',      '',                    'HandBrake', 'multimedia', 'Conversion vidéo'],
    ['Spotify',                'Spotify.Spotify',                  '',               'spotify',             'Spotify', 'multimedia', 'Musique en ligne'],
    ['K-Lite Codec Pack',      'CodecGuide.K-LiteCodecPack.Standard', '',            '',                    'K-Lite Codec Pack', 'multimedia', 'Codecs audio et vidéo'],
    ['GIMP',                   'GIMP.GIMP',                        'gimp',           'gimp',                'GIMP', 'graphisme', 'Retouche d\'images'],
    ['Inkscape',               'Inkscape.Inkscape',                'inkscape',       'inkscape',            'Inkscape', 'graphisme', 'Dessin vectoriel'],
    ['Krita',                  'KDE.Krita',                        'krita',          'krita',               'Krita', 'graphisme', 'Peinture numérique'],
    ['Blender',                'BlenderFoundation.Blender',        'blender',        'blender',             'Blender', 'graphisme', 'Modélisation et animation 3D'],
    ['Paint.NET',              'dotPDN.PaintDotNet',               '',               '',                    'paint.net', 'graphisme', 'Retouche d\'images simple'],
    ['IrfanView',              'IrfanSkiljan.IrfanView',           '',               '',                    'IrfanView', 'graphisme', 'Visionneuse d\'images'],
    ['Greenshot',              'Greenshot.Greenshot',              '',               '',                    'Greenshot', 'graphisme', 'Captures d\'écran annotées'],
    ['ShareX',                 'ShareX.ShareX',                    '',               '',                    'ShareX', 'graphisme', 'Captures d\'écran et vidéos'],
    ['7-Zip',                  '7zip.7zip',                        'p7zip-full',     '',                    '7-Zip', 'utilitaire', 'Compression d\'archives'],
    ['WinRAR',                 'RARLab.WinRAR',                    '',               '',                    'WinRAR', 'utilitaire', 'Compression d\'archives (payant)'],
    ['Everything',             'voidtools.Everything',             '',               '',                    'Everything', 'utilitaire', 'Recherche instantanée de fichiers'],
    ['PowerToys',              'Microsoft.PowerToys',              '',               '',                    'PowerToys', 'utilitaire', 'Utilitaires Windows de Microsoft'],
    ['WinDirStat',             'WinDirStat.WinDirStat',            '',               '',                    'WinDirStat', 'utilitaire', 'Analyse de l\'espace disque'],
    ['WizTree',                'AntibodySoftware.WizTree',         '',               '',                    'WizTree', 'utilitaire', 'Analyse rapide de l\'espace disque'],
    ['BleachBit',              'BleachBit.BleachBit',              'bleachbit',      '',                    'BleachBit', 'utilitaire', 'Nettoyage du disque'],
    ['CPU-Z',                  'CPUID.CPU-Z',                      '',               '',                    'CPU-Z', 'utilitaire', 'Informations matérielles'],
    ['HWMonitor',              'CPUID.HWMonitor',                  '',               '',                    'HWMonitor', 'utilitaire', 'Températures et tensions'],
    ['CrystalDiskInfo',        'CrystalDewWorld.CrystalDiskInfo',  '',               '',                    'CrystalDiskInfo', 'utilitaire', 'Santé des disques (SMART)'],
    ['Rufus',                  'Rufus.Rufus',                      '',               '',                    'Rufus', 'utilitaire', 'Création de clés USB amorçables'],
    ['WinMerge',               'WinMerge.WinMerge',                '',               '',                    'WinMerge', 'utilitaire', 'Comparaison de fichiers et dossiers'],
    ['KeePassXC',              'KeePassXCTeam.KeePassXC',          'keepassxc',      'keepassxc',           'KeePassXC', 'securite', 'Gestionnaire de mots de passe'],
    ['KeePass',                'DominikReichl.KeePass',            '',               '',                    'KeePass', 'securite', 'Gestionnaire de mots de passe'],
    ['Bitwarden',              'Bitwarden.Bitwarden',              '',               'bitwarden',           'Bitwarden', 'securite', 'Gestionnaire de mots de passe en ligne'],
    ['VeraCrypt',              'IDRIX.VeraCrypt',                  '',               'veracrypt',           'VeraCrypt', 'securite', 'Chiffrement de disques et conteneurs'],
    ['Malwarebytes',           'Malwarebytes.Malwarebytes',        '',               'malwarebytes',        'Malwarebytes', 'securite', 'Anti-logiciels malveillants'],
    ['Wireshark',              'WiresharkFoundation.Wireshark',    'wireshark',      '',                    'Wireshark', 'securite', 'Analyse du trafic réseau'],
    ['Nmap',                   'Insecure.Nmap',                    'nmap',           '',                    'Nmap', 'securite', 'Scanner de réseau'],
    ['RustDesk',               'RustDesk.RustDesk',                '',               'rustdesk',            'RustDesk', 'admin', 'Prise en main à distance (utilisée par OpenVigie)'],
    ['AnyDesk',                'AnyDesk.AnyDesk',                  '',               'anydesk',             'AnyDesk', 'admin', 'Prise en main à distance'],
    ['TeamViewer',             'TeamViewer.TeamViewer',            '',               'teamviewer',          'TeamViewer', 'admin', 'Prise en main à distance'],
    ['PuTTY',                  'PuTTY.PuTTY',                      'putty',          '',                    'PuTTY', 'admin', 'Client SSH et Telnet'],
    ['WinSCP',                 'WinSCP.WinSCP',                    '',               '',                    'WinSCP', 'admin', 'Transfert de fichiers SFTP/FTP'],
    ['FileZilla',              'TimKosse.FileZilla.Client',        'filezilla',      '',                    'FileZilla', 'admin', 'Client FTP/SFTP'],
    ['mRemoteNG',              'mRemoteNG.mRemoteNG',              '',               '',                    'mRemoteNG', 'admin', 'Gestionnaire de connexions RDP/SSH/VNC'],
    ['Advanced IP Scanner',    'Famatech.AdvancedIPScanner',       '',               '',                    'Advanced IP Scanner', 'admin', 'Scanner de réseau local'],
    ['Windows Terminal',       'Microsoft.WindowsTerminal',        '',               '',                    'Windows Terminal', 'admin', 'Terminal moderne pour Windows'],
    ['Visual Studio Code',     'Microsoft.VisualStudioCode',       '',               'visual-studio-code',  'Visual Studio Code', 'dev', 'Éditeur de code'],
    ['Git',                    'Git.Git',                          'git',            '',                    'Git', 'dev', 'Gestion de versions'],
    ['Python 3.12',            'Python.Python.3.12',               'python3',        '',                    'Python 3.12', 'dev', 'Langage Python'],
    ['Node.js LTS',            'OpenJS.NodeJS.LTS',                'nodejs',         '',                    'Node.js', 'dev', 'Environnement JavaScript'],
    ['Sublime Text',           'SublimeHQ.SublimeText.4',          '',               'sublime-text',        'Sublime Text', 'dev', 'Éditeur de texte'],
    ['Postman',                'Postman.Postman',                  '',               'postman',             'Postman', 'dev', 'Test d\'API'],
    ['Docker Desktop',         'Docker.DockerDesktop',             '',               'docker',              'Docker Desktop', 'dev', 'Conteneurs'],
    ['Java (Temurin 21 JRE)',  'EclipseAdoptium.Temurin.21.JRE',   'openjdk-21-jre', 'temurin@21',          'Temurin', 'runtime', 'Environnement d\'exécution Java'],
    ['.NET 8 Desktop Runtime', 'Microsoft.DotNet.DesktopRuntime.8','',               '',                    'Microsoft Windows Desktop Runtime', 'runtime', 'Nécessaire à de nombreuses applications'],
    ['Visual C++ 2015-2022 x64','Microsoft.VCRedist.2015+.x64',    '',               '',                    'Microsoft Visual C++ 2015-2022 Redistributable (x64)', 'runtime', 'Bibliothèques Visual C++'],
];

/** Extensions d'installeur acceptées → plateforme */
const INSTALLER_EXT = [
    'msi' => 'windows', 'exe' => 'windows', 'msix' => 'windows', 'msixbundle' => 'windows', 'appx' => 'windows',
    'ps1' => 'windows', 'bat' => 'windows', 'cmd' => 'windows', 'zip' => 'windows',
    'deb' => 'linux', 'rpm' => 'linux', 'sh' => 'linux', 'run' => 'linux', 'appimage' => 'linux',
    'pkg' => 'macos', 'dmg' => 'macos',
];

/** Détecte la technologie d'un installeur .exe en cherchant des signatures dans le fichier */
function detect_exe_type(string $path): string
{
    $fh = @fopen($path, 'rb');
    if (!$fh) return 'unknown';
    $found = 'unknown';
    $sigs = [
        'inno' => ['Inno Setup', 'InnoSetupLdrWindow'],
        'nsis' => ['Nullsoft', 'NSIS Error', 'nsis.sf.net'],
        'wixburn' => ['WixBundle', '.wixburn', 'WixStdBA'],
        'installshield' => ['InstallShield'],
        'squirrel' => ['Squirrel', 'SquirrelSetup'],
        'advanced' => ['Advanced Installer', 'Caphyon'],
    ];
    $read = 0;
    $prev = '';
    while (!feof($fh) && $read < 64 * 1024 * 1024) { // 64 premiers Mo
        $buf = fread($fh, 1 << 20);
        $read += strlen($buf);
        $hay = $prev . $buf;
        foreach ($sigs as $type => $list) {
            foreach ($list as $s) {
                if (strpos($hay, $s) !== false) { $found = $type; break 3; }
            }
        }
        $prev = substr($buf, -64);
    }
    fclose($fh);
    return $found;
}

const EXE_TYPES = [
    'inno' => ['Inno Setup', '"{file}" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /SP-'],
    'nsis' => ['NSIS (Nullsoft)', '"{file}" /S'],
    'wixburn' => ['WiX Burn', '"{file}" /quiet /norestart'],
    'installshield' => ['InstallShield', '"{file}" /s /v"/qn /norestart"'],
    'squirrel' => ['Squirrel', '"{file}" --silent'],
    'advanced' => ['Advanced Installer', '"{file}" /exenoui /qn /norestart'],
    'unknown' => ['Type inconnu', '"{file}" /S'],
];

function guess_name_version(string $filename): array
{
    $base = preg_replace('/\.(msi|exe|msix|msixbundle|appx|deb|rpm|pkg|dmg|sh|run|appimage|zip|ps1|bat|cmd)$/i', '', $filename);
    $version = '';
    if (preg_match('/(\d+(?:[._]\d+){1,3})/', $base, $m)) $version = str_replace('_', '.', $m[1]);
    $name = preg_replace('/(?<![a-z])(x64|x86|x86_64|win64|win32|amd64|arm64|aarch64|i386|i686|64bit|32bit|64-bit|32-bit|setup|installer|install|windows|win|linux|mac|macos|osx|universal|full|en-us|fr-fr|fr|en|multi)(?![a-z])/i', ' ', $base);
    $name = preg_replace('/[-_ .]?(v?\d+(?:[._]\d+)*)/', ' ', $name);
    $name = trim(preg_replace('/[\s_\-.]+/', ' ', $name));
    if (strlen($name) < 3) { // ex. « 7z2408-x64 » : on garde le nom de fichier sans l'architecture
        $name = trim(preg_replace('/[-_. ]*(x64|x86|win64|win32|amd64|arm64)$/i', '', $base));
    }
    return [$name !== '' ? ucfirst($name) : $base, $version];
}

/** Analyse un installeur envoyé et propose une définition complète */
function analyze_installer(string $path, string $filename): array
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    [$name, $version] = guess_name_version($filename);
    $r = [
        'ok' => true, 'file_name' => $filename, 'size' => filesize($path), 'ext' => $ext,
        'platform' => INSTALLER_EXT[$ext] ?? '', 'name' => $name, 'version' => $version,
        'type_label' => '', 'install_cmd' => '', 'uninstall_cmd' => AUTO_UNINSTALL,
        'detect_type' => 'software', 'detect_value' => $name, 'warning' => '',
    ];
    $case = ($ext === 'exe' && stripos($filename, 'rustdesk') !== false) ? 'rustdesk-exe' : $ext;
    switch ($case) {
        case 'msi':
            $r['type_label'] = 'Windows Installer (MSI)';
            $r['install_cmd'] = 'msiexec /i "{file}" /qn /norestart';
            break;
        case 'rustdesk-exe':
            $r['name'] = 'RustDesk';
            $r['type_label'] = 'RustDesk (installeur officiel)';
            $r['install_cmd'] = '"{file}" --silent-install';
            $r['detect_type'] = 'file';
            $r['detect_value'] = '%ProgramFiles%\\RustDesk\\rustdesk.exe';
            $r['warning'] = 'Pour un déploiement, l\'installeur MSI de RustDesk (rustdesk-x.y.z-x86_64.msi) est le plus fiable. Cet .exe convient aussi : l\'agent reconnaît la fin de l\'installation même si le programme reste ouvert.';
            break;
        case 'exe':
            $t = detect_exe_type($path);
            [$label, $cmd] = EXE_TYPES[$t];
            $r['type_label'] = 'Installeur ' . $label;
            $r['install_cmd'] = $cmd;
            if ($t === 'unknown') $r['warning'] = 'Technologie d\'installation non reconnue : l\'option silencieuse /S est proposée par défaut. Vérifiez-la dans la documentation de l\'éditeur (options « silent » ou « unattended »).';
            break;
        case 'msix': case 'msixbundle': case 'appx':
            $r['type_label'] = 'Paquet MSIX/AppX';
            $r['install_cmd'] = 'powershell -NoProfile -ExecutionPolicy Bypass -Command "Add-AppxProvisionedPackage -Online -PackagePath \'{file}\' -SkipLicense"';
            $r['uninstall_cmd'] = '';
            break;
        case 'ps1':
            $r['type_label'] = 'Script PowerShell';
            $r['install_cmd'] = 'powershell -NoProfile -ExecutionPolicy Bypass -File "{file}"';
            $r['uninstall_cmd'] = ''; $r['detect_type'] = 'none'; $r['detect_value'] = '';
            break;
        case 'bat': case 'cmd':
            $r['type_label'] = 'Script batch';
            $r['install_cmd'] = 'call "{file}"';
            $r['uninstall_cmd'] = ''; $r['detect_type'] = 'none'; $r['detect_value'] = '';
            break;
        case 'zip':
            // application portable possible : liste des .exe de l'archive pour la proposer
            [$r['zip_exes'], $r['zip_root']] = zip_executables($path);
            $r['type_label'] = 'Archive ZIP';
            $r['install_cmd'] = 'powershell -NoProfile -Command "Expand-Archive -Force \'{file}\' \'{dir}\\x\'" && cd /d "{dir}\\x" && (if exist install.cmd (call install.cmd) else (setup.exe /S))';
            $r['uninstall_cmd'] = '';
            break;
        case 'deb':
            $r['type_label'] = 'Paquet Debian/Ubuntu';
            $r['install_cmd'] = 'DEBIAN_FRONTEND=noninteractive apt-get install -y "{file}"';
            break;
        case 'rpm':
            $r['type_label'] = 'Paquet RPM';
            $r['install_cmd'] = 'dnf install -y "{file}" || yum install -y "{file}" || zypper -n install "{file}"';
            break;
        case 'sh': case 'run':
            $r['type_label'] = 'Script shell';
            $r['install_cmd'] = 'sh "{file}"';
            $r['uninstall_cmd'] = ''; $r['detect_type'] = 'none'; $r['detect_value'] = '';
            break;
        case 'appimage':
            $r['type_label'] = 'AppImage';
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
            $r['install_cmd'] = 'install -m 755 "{file}" /opt/' . $slug . '.AppImage';
            $r['uninstall_cmd'] = 'rm -f /opt/' . $slug . '.AppImage';
            $r['detect_type'] = 'file'; $r['detect_value'] = '/opt/' . $slug . '.AppImage';
            break;
        case 'pkg':
            $r['type_label'] = 'Paquet macOS (.pkg)';
            $r['install_cmd'] = 'installer -pkg "{file}" -target /';
            break;
        case 'dmg':
            $r['type_label'] = 'Image disque macOS (.dmg)';
            $r['install_cmd'] = 'm=$(mktemp -d); hdiutil attach -nobrowse -quiet -mountpoint "$m" "{file}" && '
                . '(p=$(ls "$m"/*.pkg 2>/dev/null | head -1); if [ -n "$p" ]; then installer -pkg "$p" -target /; else cp -R "$m"/*.app /Applications/; fi); '
                . 'r=$?; hdiutil detach -quiet "$m"; exit $r';
            break;
        default:
            $r['ok'] = false;
            $r['warning'] = 'Type de fichier non reconnu (.' . $ext . '). Formats acceptés : ' . implode(', ', array_keys(INSTALLER_EXT)) . '.';
    }
    return $r;
}

/** Définition d'un logiciel installé via un gestionnaire de paquets */
function manager_package(string $kind, string $ref, string $name): array
{
    $ref = trim($ref);
    $q = escapeshellarg($ref);
    switch ($kind) {
        case 'winget':
            $common = '-e --silent --accept-package-agreements --accept-source-agreements --disable-interactivity';
            return [
                'platform' => 'windows',
                'install_cmd' => '"{winget}" install --id ' . $ref . ' ' . $common . ' --scope machine || "{winget}" install --id ' . $ref . ' ' . $common,
                'uninstall_cmd' => '"{winget}" uninstall --id ' . $ref . ' -e --silent --accept-source-agreements --disable-interactivity',
                'detect_type' => 'command',
                'detect_value' => '"{winget}" list --id ' . $ref . ' -e --accept-source-agreements --disable-interactivity',
            ];
        case 'linux':
            return [
                'platform' => 'linux',
                'install_cmd' => 'if command -v apt-get >/dev/null; then DEBIAN_FRONTEND=noninteractive apt-get install -y ' . $ref
                    . '; elif command -v dnf >/dev/null; then dnf install -y ' . $ref . '; else zypper -n install ' . $ref . '; fi',
                'uninstall_cmd' => 'if command -v apt-get >/dev/null; then DEBIAN_FRONTEND=noninteractive apt-get remove -y ' . $ref
                    . '; elif command -v dnf >/dev/null; then dnf remove -y ' . $ref . '; else zypper -n remove ' . $ref . '; fi',
                'detect_type' => 'command',
                'detect_value' => 'for p in ' . $ref . '; do dpkg -s "$p" >/dev/null 2>&1 || rpm -q "$p" >/dev/null 2>&1 || exit 1; done',
            ];
        case 'brew':
            $brew = 'u=$(stat -f%Su /dev/console); b=$(ls /opt/homebrew/bin/brew /usr/local/bin/brew 2>/dev/null | head -1); '
                . '[ -n "$b" ] || { echo "Homebrew absent"; exit 1; }; cd /tmp; sudo -u "$u" "$b"';
            return [
                'platform' => 'macos',
                'install_cmd' => $brew . ' install --cask ' . $q,
                'uninstall_cmd' => $brew . ' uninstall --cask ' . $q,
                'detect_type' => 'command',
                'detect_value' => $brew . ' list --cask ' . $q,
            ];
    }
    throw new InvalidArgumentException('type inconnu');
}

/** Liste des noms de logiciels connus (inventaire) pour l'autocomplétion */
function known_software_names(int $limit = 3000): array
{
    return array_column(rows('SELECT name, COUNT(*) n FROM software GROUP BY name ORDER BY n DESC LIMIT ' . (int)$limit), 'name');
}

function create_package(array $data, ?int $assignGroup = null): int
{
    $data += ['version' => '', 'description' => '', 'uninstall_cmd' => '', 'detect_type' => 'none', 'detect_value' => '',
        'kind' => 'custom', 'ref' => null, 'category' => ''];
    if (!isset(PACKAGE_CATEGORIES[$data['category']])) $data['category'] = guess_category($data['name']);
    $id = db_insert('packages', [
        'name' => $data['name'], 'version' => $data['version'], 'platform' => $data['platform'],
        'description' => $data['description'], 'install_cmd' => $data['install_cmd'], 'uninstall_cmd' => $data['uninstall_cmd'],
        'detect_type' => $data['detect_type'], 'detect_value' => $data['detect_value'], 'kind' => $data['kind'],
        'ref' => $data['ref'], 'category' => $data['category'], 'created_at' => time(), 'updated_at' => time(),
        'auto_update' => (int)($data['auto_update'] ?? (setting('update_default_auto', '1') === '1' && package_updatable($data) === null)),
    ]);
    if ($assignGroup && val('SELECT 1 FROM pc_groups WHERE id = ?', [$assignGroup])) {
        db_insert('group_packages', ['group_id' => $assignGroup, 'package_id' => $id, 'action' => 'install']);
    }
    if (signing_enabled()) $GLOBALS['sign_needed'] = true;
    audit('package.create', $data['name'] . ' [' . $data['platform'] . ']' . ($assignGroup ? " → groupe #$assignGroup" : ''));
    return $id;
}

/** Attache un fichier envoyé par morceaux (data/tmp/<id>.bin) à un paquet */
function attach_upload(int $packageId, string $uploadId, string $fileName): bool
{
    if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) return false;
    $src = cfg('data_dir') . '/tmp/' . $uploadId . '.bin';
    if (!is_file($src)) return false;
    $name = preg_replace('/[^A-Za-z0-9._ +()-]/', '_', basename($fileName)) ?: 'installeur.bin';
    $dir = cfg('packages_dir') . '/' . $packageId;
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    foreach (glob($dir . '/*') ?: [] as $old) @unlink($old);
    if (!rename($src, $dir . '/' . $name)) return false;
    @unlink(cfg('data_dir') . '/tmp/' . $uploadId . '.json');
    db_update('packages', ['file_name' => $name, 'file_sha256' => hash_file('sha256', $dir . '/' . $name),
        'file_size' => filesize($dir . '/' . $name), 'updated_at' => time()], 'id = ?', [$packageId]);
    return true;
}

// ---- logiciels installés : applications, composants système, logiciels déployés par OpenVigie ----------

/** Heuristique pour les inventaires sans indication de l'agent (Windows, macOS, agents Linux < 0.5.3) */
function software_is_system(string $platform, string $name, string $publisher = ''): bool
{
    $n = strtolower($name);
    if ($platform === 'windows') {
        return (bool)preg_match('/redistributable|runtime|\.net (framework|desktop)|microsoft visual c\+\+|webview2|update for |hotfix|\bsdk\b|'
            . 'driver|pilote|chipset|management engine|microsoft edge update|windows app certification|vs_|vcredist|intel\(r\)|realtek|'
            . 'microsoft (?:windows )?desktop runtime|microsoft update health|teams machine-wide|office 16 click-to-run|microsoft gameinput/', $n);
    }
    if ($platform === 'macos') return str_starts_with($n, 'lib') || str_ends_with($n, '-dev');
    return (bool)preg_match('/^(lib(?!reoffice|recad)|linux-|fonts?-|gir1\.2-|python3?-|perl-|ruby-|golang-|xserver-|x11-|xfonts-|gstreamer|language-pack|'
        . 'firmware|grub|systemd|util-linux|ubuntu-|debian-|base-|kernel|glibc|gcc|binutils)|(-dev|-common|-data|-doc|-l10n-.*|-locale-.*)$/', $n);
}

/** Les logiciels de l'inventaire qui correspondent à un paquet du catalogue (paquets liés compris sous Linux : vlc → vlc-bin, vlc-plugin-…) */
function package_sw_matcher(array $p): callable
{
    $kind = $p['kind'] ?? 'custom';
    if ($kind === 'linux') {
        $names = array_filter(preg_split('/\s+/', strtolower((string)$p['ref'])));
        return function (string $n) use ($names) {
            $n = strtolower($n);
            foreach ($names as $r) if ($n === $r || str_starts_with($n, $r . '-') || $n === 'lib' . $r || str_starts_with($n, 'lib' . $r)) return true;
            return false;
        };
    }
    static $catalog = null;
    if ($catalog === null) {
        $catalog = [];
        foreach (QUICK_CATALOG as $c) foreach ([$c[1], $c[2], $c[3]] as $r) if ($r !== '') $catalog[$r] = $c[4];
    }
    $needle = strtolower(trim(($p['detect_type'] ?? '') === 'software' && ($p['detect_value'] ?? '') !== '' ? $p['detect_value'] : ($catalog[(string)$p['ref']] ?? $p['name'])));
    return fn(string $n) => $needle !== '' && str_contains(strtolower($n), $needle);
}


// ---- application portable (ZIP sans installeur) ------------------------------------------------
// L'archive est copiée dans « Program Files\<dossier> », avec raccourcis et une entrée dans
// « Programmes et fonctionnalités » (nom + version) : l'inventaire la voit, la console la relie au
// catalogue et « Maintenir à jour » fonctionne comme pour un installeur classique.

/** .exe d'une archive (chemins relatifs, dossier racine unique retiré) et ce dossier racine */
function zip_executables(string $path): array
{
    if (!class_exists('ZipArchive')) return [[], ''];
    $z = new ZipArchive();
    if ($z->open($path) !== true) return [[], ''];
    $names = [];
    for ($i = 0; $i < min($z->numFiles, 20000); $i++) $names[] = str_replace('\\', '/', (string)$z->getNameIndex($i));
    $z->close();
    $tops = array_unique(array_map(fn($n) => explode('/', $n)[0], array_filter($names, fn($n) => $n !== '')));
    $root = count($tops) === 1 && array_filter($names, fn($n) => str_contains($n, '/')) ? reset($tops) . '/' : '';
    $exes = [];
    foreach ($names as $n) {
        if (!preg_match('/\.exe$/i', $n) || ($root !== '' && !str_starts_with($n, $root))) continue;
        $rel = substr($n, strlen($root));
        if (preg_match('/(^|\/)(unins|uninstall|setup|install|update|crash|vcredist|dotnet)[^\/]*$/i', $rel)) $exes[] = [$rel, 1];
        else $exes[] = [$rel, 0];
    }
    // exécutables « principaux » d'abord : hors désinstalleurs, le moins profond, le plus gros nom commun
    usort($exes, fn($a, $b) => [$a[1], substr_count($a[0], '/'), strlen($a[0])] <=> [$b[1], substr_count($b[0], '/'), strlen($b[0])]);
    return [array_slice(array_map(fn($e) => str_replace('/', '\\', $e[0]), $exes), 0, 30), rtrim($root, '/')];
}

function portable_opts(array $p): array
{
    $o = json_decode((string)($p['ref'] ?? ''), true);
    return (is_array($o) ? $o : []) + ['exe' => '', 'dir' => '', 'menu' => 1, 'desktop' => 0];
}

/** Contrôle et normalise les champs ; lève une exception lisible */
function portable_clean(string $name, string $version, string $exe, string $dir, bool $menu, bool $desktop): array
{
    $exe = trim(str_replace('/', '\\', $exe), "\\ ");
    if ($exe === '' || mb_strlen($exe) > 120 || !preg_match('/\.exe$/i', $exe) || str_contains($exe, '..') || preg_match('/[<>:"|?*]/', $exe)) {
        throw new RuntimeException('Indiquez l\'exécutable à lancer, tel qu\'il est dans l\'archive (ex. MonAppli.exe ou bin\\MonAppli.exe).');
    }
    $dir = trim($dir) !== '' ? trim($dir) : $name;
    $dir = trim(preg_replace('/[<>:"\/\\\\|?*]+/', ' ', $dir), ' .');
    if ($dir === '') throw new RuntimeException('Nom de dossier d\'installation invalide.');
    if (trim($version) === '') throw new RuntimeException('Indiquez la version : elle sert à mettre à jour les postes quand vous envoyez une nouvelle archive.');
    return ['exe' => $exe, 'dir' => mb_substr($dir, 0, 80), 'menu' => $menu ? 1 : 0, 'desktop' => $desktop ? 1 : 0];
}

function ps_quote(string $s): string { return "'" . str_replace("'", "''", $s) . "'"; }

/**
 * Commande PowerShell sur une seule ligne, passée par cmd.exe : entre guillemets (les | et & restent
 * à PowerShell), sans guillemet double ni % dans le script (cmd les interpréterait). Limite cmd : 8191 car.
 */
function ps_line(array $stmts): string
{
    return 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "' . implode('; ', $stmts) . '"';
}

/** Commandes d'installation / désinstallation et détection d'une application portable */
function portable_build(string $name, string $version, array $o): array
{
    $clean = fn($v) => str_replace(['"', '%'], '', $v);
    $name = $clean($name); $version = $clean($version);
    $o['dir'] = $clean($o['dir']); $o['exe'] = $clean($o['exe']);
    $lnk = trim(preg_replace('/[<>:"\/\\\\|?*]+/', ' ', $name)) . '.lnk';
    $common = [
        '$ErrorActionPreference = \'Stop\'',
        '$dest = Join-Path $env:ProgramFiles ' . ps_quote($o['dir']),
        '$key = ' . ps_quote('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\OpenVigie-' . $o['dir']),
        '$links = @((Join-Path $env:ProgramData ' . ps_quote('Microsoft\Windows\Start Menu\Programs\\' . $lnk) . '), (Join-Path $env:PUBLIC ' . ps_quote('Desktop\\' . $lnk) . '))',
        // l'application ouverte bloquerait la copie : arrêtée
        'Get-Process -ErrorAction SilentlyContinue | Where-Object { $_.Path -and $_.Path.StartsWith($dest + \'\\\', [StringComparison]::OrdinalIgnoreCase) } | Stop-Process -Force -ErrorAction SilentlyContinue',
        'Start-Sleep -Milliseconds 800',
    ];
    $removal = [
        'foreach ($l in $links) { Remove-Item -LiteralPath $l -Force -ErrorAction SilentlyContinue }',
        'if (Test-Path -LiteralPath $dest) { Remove-Item -LiteralPath $dest -Recurse -Force }',
        'Remove-Item -Path $key -Recurse -Force -ErrorAction SilentlyContinue',
    ];
    $uninstall = array_merge($common, $removal, ['Write-Output ' . ps_quote($name . ' retiré.')]);
    $install = array_merge($common, [
        // l'agent lance la commande dans le dossier où il a téléchargé l'archive
        '$zip = Get-ChildItem -LiteralPath . -Filter *.zip | Select-Object -First 1',
        'if (-not $zip) { throw \'Archive introuvable\' }',
        '$tmp = Join-Path $env:TEMP (\'openvigie-\' + [guid]::NewGuid())',
        'Expand-Archive -LiteralPath $zip.FullName -DestinationPath $tmp -Force',
        // archive contenant un seul dossier : son contenu est l'application
        '$src = $tmp', '$top = @(Get-ChildItem -LiteralPath $tmp -Force)',
        'if ($top.Count -eq 1 -and $top[0].PSIsContainer) { $src = $top[0].FullName }',
        'New-Item -ItemType Directory -Force -Path $dest | Out-Null',
        // copie par-dessus : les fichiers créés par l'application (réglages) sont conservés
        'Copy-Item -Path (Join-Path $src \'*\') -Destination $dest -Recurse -Force',
        'Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue',
        '$exe = Join-Path $dest ' . ps_quote($o['exe']),
        'if (-not (Test-Path -LiteralPath $exe)) { throw ' . ps_quote($o['exe'] . ' absent de l\'archive') . ' }',
        '$ws = New-Object -ComObject WScript.Shell',
        '$want = @(' . (int)$o['menu'] . ', ' . (int)$o['desktop'] . ')',
        'for ($i = 0; $i -lt 2; $i++) { if ($want[$i]) { $s = $ws.CreateShortcut($links[$i]); $s.TargetPath = $exe; $s.WorkingDirectory = (Split-Path $exe); $s.IconLocation = $exe; $s.Save() } else { Remove-Item -LiteralPath $links[$i] -Force -ErrorAction SilentlyContinue } }',
        // entrée « Programmes et fonctionnalités » : nom et version visibles par l'inventaire
        '$un = \'powershell.exe -NoProfile -Command \' + [char]34 + \'Remove-Item -LiteralPath \' + [char]39 + $dest + [char]39 + \' -Recurse -Force; Remove-Item -LiteralPath \' + [char]39 + $links[0] + [char]39 + \',\' + [char]39 + $links[1] + [char]39 + \' -Force -EA 0; Remove-Item -Path \' + [char]39 + $key + [char]39 + \' -Recurse -Force\' + [char]34',
        'New-Item -Path $key -Force | Out-Null',
        '$props = [ordered]@{ DisplayName = ' . ps_quote($name) . '; DisplayVersion = ' . ps_quote($version) . '; Publisher = \'Application portable (OpenVigie)\'; InstallLocation = $dest; DisplayIcon = $exe; UninstallString = $un }',
        'foreach ($n in $props.Keys) { New-ItemProperty -Path $key -Name $n -Value $props[$n] -PropertyType String -Force | Out-Null }',
        'foreach ($n in @(\'NoModify\', \'NoRepair\')) { New-ItemProperty -Path $key -Name $n -Value 1 -PropertyType DWord -Force | Out-Null }',
        'Write-Output (' . ps_quote($name . ' ' . $version . ' installé dans ') . ' + $dest)',
    ]);
    $installCmd = ps_line($install);
    if (strlen($installCmd) > 8000) throw new RuntimeException('Nom, dossier ou exécutable trop longs.');
    return [
        'install_cmd' => $installCmd,
        'uninstall_cmd' => ps_line($uninstall),
        'detect_type' => 'file',
        'detect_value' => '%ProgramFiles%\\' . $o['dir'] . '\\' . $o['exe'],
        'ref' => json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}
