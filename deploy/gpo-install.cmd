@echo off
REM SPDX-License-Identifier: AGPL-3.0-or-later
REM Script de démarrage ordinateur (GPO > Configuration ordinateur > Stratégies > Paramètres Windows > Scripts > Démarrage)
REM Déposez vigie-agent-windows-amd64.exe dans un partage lisible par "Ordinateurs du domaine".
set SHARE=\\corp.local\NETLOGON\openvigie
set SERVER=https://vigie.exemple.fr/
set TOKEN=COLLER_LE_JETON_ICI

if exist "%ProgramFiles%\OpenVigie\vigie-agent.exe" (
  schtasks /Query /TN "OpenVigie Agent" >nul 2>&1 && exit /b 0
)
REM Ancien agent ParcAdmin : il se met à jour et se renomme seul, rien à faire
if exist "%ProgramFiles%\ParcAgent\parcagent.exe" (
  schtasks /Query /TN ParcAgent >nul 2>&1 && exit /b 0
)
"%SHARE%\vigie-agent-windows-amd64.exe" install --server %SERVER% --token %TOKEN% >> "%ProgramData%\vigie-agent-install.log" 2>&1
REM Avec une AC interne : ajoutez  --ca "%SHARE%\ac-interne.pem"
