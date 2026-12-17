# Starts everything Waypoint needs on this laptop, for the app on a phone (docs/road-trip-setup.md):
#
#   powershell -ExecutionPolicy Bypass -File scripts\start-map-stack.ps1          check and start
#   powershell -ExecutionPolicy Bypass -File scripts\start-map-stack.ps1 -Serve   ...then npm run serve
#
# 1. Helm's MariaDB and Apache (Windows services HelmMySQL and HelmApache), started if stopped.
# 2. Valhalla (routing, http://127.0.0.1:8002) and Photon (place search, http://127.0.0.1:2322),
#    each started in the background on the data set DEV_REGIONS names in .env (docker/README.md,
#    "Development regions"), unless it already answers. Each logs into its data folder.
# 3. With -Serve: npm run serve in this window (the PHP server and adb reverse for the phone).
#
# Safe to run again at any time: it starts only what isn't answering.
param(
    [switch]$Serve,
    [string]$Set
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot

function Test-Url([string]$Url) {
    try { return (Invoke-WebRequest -UseBasicParsing -TimeoutSec 3 $Url).StatusCode -eq 200 } catch { return $false }
}

function Wait-Url([string]$Url, [string]$Name, [int]$Seconds) {
    $until = (Get-Date).AddSeconds($Seconds)
    while ((Get-Date) -lt $until) {
        if (Test-Url $Url) { Write-Host "  $Name is ready."; return $true }
        Start-Sleep -Seconds 2
    }
    Write-Warning "$Name didn't answer $Url within $Seconds s. Its log is named above."
    return $false
}

if (-not $Set) {
    $line = Select-String -Path (Join-Path $root '.env') -Pattern '^\s*DEV_REGIONS\s*=\s*(.*)$' | Select-Object -First 1
    if (-not $line) { throw 'DEV_REGIONS is not set in .env, so there is no data set to serve. Pass -Set us.' }
    $Set = (($line.Matches[0].Groups[1].Value.Trim('"', "'", ' ') -split ',') | ForEach-Object { $_.Trim().ToLower() } | Where-Object { $_ }) -join '+'
}
Write-Host "Data set: $Set"

# 1. MariaDB and Apache.
foreach ($name in 'HelmMySQL', 'HelmApache') {
    $service = Get-Service $name -ErrorAction SilentlyContinue
    if (-not $service) { Write-Warning "$name isn't installed. Start Helm."; continue }
    if ($service.Status -ne 'Running') {
        Write-Host "Starting $name..."
        Start-Service $name
    }
    Write-Host "  $name is running."
}

# 2. Valhalla.
$valhallaDir = Join-Path $root "docker\valhalla\custom_files\$Set"
if (Test-Url 'http://127.0.0.1:8002/status') {
    Write-Host 'Valhalla already answers on port 8002.'
} else {
    if (-not (Test-Path (Join-Path $valhallaDir 'valhalla.json'))) { throw "No Valhalla build at $valhallaDir. Build it: php scripts\build_regions.php routing" }
    $site = Join-Path $root 'docker\valhalla\custom_files\vh\Lib\site-packages'
    $env:PATH = "$site\pyvalhalla.libs;$site\valhalla\bin;$env:PATH"
    Write-Host "Starting Valhalla (log: $valhallaDir\service.log)..."
    Start-Process "$site\valhalla\bin\valhalla_service.exe" -ArgumentList 'valhalla.json', '4' -WorkingDirectory $valhallaDir -WindowStyle Hidden `
        -RedirectStandardOutput "$valhallaDir\service.log" -RedirectStandardError "$valhallaDir\service.err.log"
    [void](Wait-Url 'http://127.0.0.1:8002/status' 'Valhalla' 120)
}

# Photon.
$photonDir = Join-Path $root 'docker\photon'
if (Test-Url 'http://127.0.0.1:2322/status') {
    Write-Host 'Photon already answers on port 2322.'
} else {
    if (-not (Test-Path (Join-Path $photonDir "data\$Set\photon_data"))) { throw "No Photon index at docker\photon\data\$Set. Build it: php scripts\build_regions.php search" }
    Write-Host "Starting Photon (log: docker\photon\data\$Set\photon-serve.log)..."
    Start-Process java -ArgumentList '-Xmx2g', '-jar', 'data/bin/photon-1.3.0.jar', 'serve', '-data-dir', "data/$Set", '-listen-ip', '127.0.0.1', '-listen-port', '2322', '-default-language', 'en' `
        -WorkingDirectory $photonDir -WindowStyle Hidden `
        -RedirectStandardOutput "$photonDir\data\$Set\photon-serve.log" -RedirectStandardError "$photonDir\data\$Set\photon-serve.err.log"
    [void](Wait-Url 'http://127.0.0.1:2322/status' 'Photon' 180)
}

# 3. The phone.
if ($Serve) {
    Write-Host "`nnpm run serve (Ctrl+C stops it; leave this window open while driving):"
    Set-Location (Join-Path $root 'mobile\android-shell')
    npm run serve
} else {
    Write-Host "`nNext, with the phone plugged in by USB:  cd mobile\android-shell; npm run serve"
}
