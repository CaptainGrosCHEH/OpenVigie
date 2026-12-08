@echo off
REM SPDX-License-Identifier: AGPL-3.0-or-later
REM =============================================================================
REM  OpenVigie - installation de l'agent par GPO (script de demarrage ordinateur)
REM  GPO > Configuration ordinateur > Strategies > Parametres Windows > Scripts > Demarrage
REM  S'execute en SYSTEM au demarrage du poste ; ne fait rien si l'agent est deja installe.
REM
REM  1. Copiez dans le partage SHARE (lisible par "Ordinateurs du domaine") :
REM       vigie-agent-windows-amd64.exe  et  vigie-agent-windows-arm64.exe
REM     (console OpenVigie > Reglages > Enrolement, ou dossier server\data\agent de l'archive)
REM  2. Renseignez les valeurs ci-dessous (Reglages > Enrolement les affiche toutes).
REM =============================================================================

set SHARE=\\corp.local\NETLOGON\openvigie
set SERVER=https://vigie.exemple.fr/
set TOKEN=COLLER_LE_JETON_ICI
REM Certificat auto-signe : empreinte SHA-256 (Reglages > Enrolement). Laisser vide avec Let's Encrypt.
set FINGERPRINT=
REM Signature activee : cle publique de l'administrateur (Reglages > Signature). Sinon laisser vide.
set SIGNING_KEY=
REM Certificat emis par une AC interne : chemin du certificat de l'AC (PEM). Sinon laisser vide.
set CA_FILE=

set LOG=%ProgramData%\vigie-agent-install.log

REM --- deja installe : rien a faire --------------------------------------------
if exist "%ProgramFiles%\OpenVigie\vigie-agent.exe" (
  schtasks /Query /TN "OpenVigie Agent" >nul 2>&1 && exit /b 0
)
REM ancien agent ParcAdmin : il se met a jour et se renomme seul
if exist "%ProgramFiles%\ParcAgent\parcagent.exe" (
  schtasks /Query /TN ParcAgent >nul 2>&1 && exit /b 0
)

REM --- architecture du poste -----------------------------------------------------
set ARCH=amd64
if /I "%PROCESSOR_ARCHITECTURE%"=="ARM64" set ARCH=arm64
if /I "%PROCESSOR_ARCHITEW6432%"=="ARM64" set ARCH=arm64
set EXE=%SHARE%\vigie-agent-windows-%ARCH%.exe
if not exist "%EXE%" (
  echo %DATE% %TIME% binaire introuvable : %EXE% >> "%LOG%"
  exit /b 1
)

REM --- options -------------------------------------------------------------------
set OPTS=--server %SERVER% --token %TOKEN%
if not "%FINGERPRINT%"=="" set OPTS=%OPTS% --fingerprint %FINGERPRINT%
if not "%SIGNING_KEY%"=="" set OPTS=%OPTS% --signing-key %SIGNING_KEY%
if not "%CA_FILE%"=="" set OPTS=%OPTS% --ca "%CA_FILE%"

echo %DATE% %TIME% installation depuis %EXE% >> "%LOG%"
"%EXE%" install %OPTS% >> "%LOG%" 2>&1
echo %DATE% %TIME% termine (code %ERRORLEVEL%) >> "%LOG%"
exit /b 0
