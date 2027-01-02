# Connect Kilo Code to a Synaplan install on Windows.
# Usage: powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 [https://your-synaplan-host]
# Default address: $env:SYNAPLAN_URL, else http://localhost:8000

$ErrorActionPreference = 'Stop'

$Address = if ($args.Count -ge 1 -and $args[0]) { $args[0] } elseif ($env:SYNAPLAN_URL) { $env:SYNAPLAN_URL } else { 'http://localhost:8000' }
$Address = $Address.TrimEnd('/')

function Fail([string]$Message) {
    Write-Error $Message
    exit 1
}

function Find-Kilo {
    $cmd = Get-Command kilo -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }

    $candidates = @(
        (Join-Path $env:LOCALAPPDATA 'Programs\Kilo\kilo.exe'),
        (Join-Path $env:LOCALAPPDATA 'kilo\kilo.exe'),
        (Join-Path $env:USERPROFILE '.local\bin\kilo.exe'),
        (Join-Path $env:APPDATA 'npm\kilo.cmd')
    )
    foreach ($candidate in $candidates) {
        if ($candidate -and (Test-Path $candidate)) { return $candidate }
    }
    return $null
}

function Install-Kilo {
    $npm = Get-Command npm -ErrorAction SilentlyContinue
    if (-not $npm) {
        Fail 'Kilo Code is not installed, and npm is missing. Install Node.js from https://nodejs.org or Kilo Desktop from https://kilo.ai/install, then run this script again.'
    }
    Write-Host 'Kilo Code is not installed. Installing the CLI with npm.'
    npm install -g '@kilocode/cli'
}

function Check-Discovery {
    $url = "$Address/.well-known/opencode"
    try {
        $response = Invoke-WebRequest -Uri $url -UseBasicParsing
    } catch {
        Fail "Could not read $url. Is Synaplan running, and is this the backend address (APP_URL)?"
    }
    $body = [string]$response.Content
    if ($body -match '<!doctype html>' -or $body -match '<!DOCTYPE html>') {
        Fail "$url returned a web page, not the Kilo login document. Restart the Synaplan backend so the reverse proxy passes /.well-known/opencode through, then run this script again."
    }
    try {
        $doc = $body | ConvertFrom-Json
    } catch {
        Fail "$url did not return the Kilo login document."
    }
    $configUrl = [string]$doc.remote_config.url
    if (-not $doc.auth -or -not $configUrl.EndsWith('/v1/coding/config')) {
        Fail "$url did not return the Kilo login document."
    }
}

function Warn-AboutLocalConfig {
    $config = Join-Path $env:USERPROFILE '.config\kilo\kilo.jsonc'
    if ((Test-Path $config) -and (Select-String -Path $config -Pattern '"synaplan"' -Quiet) -and (Select-String -Path $config -Pattern '"provider"' -Quiet)) {
        Write-Host ''
        Write-Host "Note: $config already names a Synaplan provider."
        Write-Host 'Kilo merges that file on top of what Synaplan sends, so a short model list there hides the rest.'
        Write-Host 'After login, keep permissions and your own model choice in that file, and leave the model list to Synaplan.'
    }
}

if (-not (Get-Command curl.exe -ErrorAction SilentlyContinue) -and -not (Get-Command curl -ErrorAction SilentlyContinue)) {
    Fail 'curl is required. It comes with Windows 10 and later.'
}

$kilo = Find-Kilo
if (-not $kilo) {
    Install-Kilo
    $kilo = Find-Kilo
    if (-not $kilo) {
        Fail 'Kilo Code was installed, but the kilo command is still not on PATH. Open a new PowerShell window and run this script again.'
    }
}

Write-Host "Using kilo at $kilo"
Check-Discovery
Warn-AboutLocalConfig

Write-Host ''
Write-Host "Connecting Kilo Code to $Address"
Write-Host 'A browser page will ask you to allow this computer. Check that the code on the page matches the address, then press Allow.'
Write-Host ''

& $kilo auth login $Address
if ($LASTEXITCODE -ne 0) {
    Fail 'Kilo login did not finish.'
}

Write-Host ''
Write-Host 'Kilo Code is connected. Models, context windows and prices come from Synaplan on every start.'
Write-Host 'The coding default is GLM 5.3 when that model is available on this install.'
Write-Host ''
try {
    $models = & $kilo models synaplan
    if ($models) {
        Write-Host 'Models Synaplan offers:'
        $models | ForEach-Object { Write-Host "  $_" }
    }
} catch {
    # The login already succeeded; listing models is only a convenience.
}

Write-Host ''
Write-Host 'Next:'
Write-Host "  & '$kilo'                 start in a project"
Write-Host '  /models              pick another Synaplan model'
Write-Host '  Restart Kilo Desktop, or type /reload in the editor, so the app reads the login.'
if (-not (Get-Command kilo -ErrorAction SilentlyContinue)) {
    Write-Host '  kilo is not on PATH in this window. Use the command above, or open a new PowerShell window after the CLI installer has added it.'
}
