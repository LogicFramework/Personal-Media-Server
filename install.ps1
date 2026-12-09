# Installs or updates Personal Media Server with Docker Desktop: asks for the media folder, picks
# free ports, writes them to .env, starts the all-in-one image and prints how to sign in the
# first time.
#   powershell -ExecutionPolicy Bypass -File .\install.ps1 [-Media D:\Media]
# Safe to run again: what .env already says is kept.
param([string] $Media = '')

$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
$envFile = Join-Path $PSScriptRoot '.env'

function Stop-Install([string] $Message) {
    Write-Host "ERROR: $Message" -ForegroundColor Red
    exit 1
}

function Get-Setting([string] $Name) {
    $value = ''
    foreach ($line in [IO.File]::ReadAllLines($envFile)) {
        if ($line.StartsWith("$Name=")) { $value = $line.Substring($Name.Length + 1).Trim('"') }
    }
    return $value
}

function Save-Setting([string] $Name, [string] $Value) {
    $text = [IO.File]::ReadAllText($envFile)
    if ($text.Length -gt 0 -and -not $text.EndsWith("`n")) { $text += "`n" }
    [IO.File]::WriteAllText($envFile, "$text$Name=`"$Value`"`n", (New-Object Text.UTF8Encoding $false))
}

function Test-PortBusy([int] $Port) {
    $client = New-Object Net.Sockets.TcpClient
    try { $client.Connect('127.0.0.1', $Port); return $true }
    catch { return $false }
    finally { $client.Close() }
}

function Find-FreePort([int] $Port) {
    while (Test-PortBusy $Port) { $Port++ }
    return $Port
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Stop-Install 'Docker is not installed: https://docs.docker.com/desktop/'
}
$ErrorActionPreference = 'Continue'
docker info *> $null
if ($LASTEXITCODE -ne 0) { Stop-Install 'Docker is not running. Start Docker Desktop and run this again.' }
$ErrorActionPreference = 'Stop'

if (-not (Test-Path -LiteralPath $envFile)) { [IO.File]::WriteAllText($envFile, '') }

$folder = Get-Setting 'PMS_MEDIA_PATH'
if (-not $folder) {
    if (-not $Media) { $Media = Read-Host 'Folder with your movies and shows' }
    $Media = $Media.Trim().Trim('"')
    if (-not $Media -or -not (Test-Path -LiteralPath $Media -PathType Container)) {
        Stop-Install "There is no folder at: $Media"
    }
    if ($Media.Contains('$')) { Stop-Install 'The folder name must not contain $.' }
    $folder = (Resolve-Path -LiteralPath $Media).ProviderPath.Replace('\', '/')
    Save-Setting 'PMS_MEDIA_PATH' $folder
}

$port = Get-Setting 'PMS_HTTP_PORT'
if (-not $port) {
    $port = Find-FreePort 8080
    Save-Setting 'PMS_HTTP_PORT' $port
}
if (-not (Get-Setting 'PMS_HTTPS_PORT')) { Save-Setting 'PMS_HTTPS_PORT' (Find-FreePort 8443) }

Write-Host "Media folder: $folder (mounted read-only)"
Write-Host 'Building and starting. The first time this takes several minutes.'
$ErrorActionPreference = 'Continue'
docker compose -f compose.prod.yaml up -d --build --wait
if ($LASTEXITCODE -ne 0) { Stop-Install 'The server did not start. See: docker compose -f compose.prod.yaml logs' }

$address = Get-Setting 'PMS_BASE_URL'
$domain = Get-Setting 'PMS_TLS_DOMAIN'
if (-not $address) {
    if ($domain) { $address = "https://$domain/" } else { $address = "http://localhost:$port/" }
}

Write-Host ''
Write-Host "Personal Media Server is running: $address" -ForegroundColor Green
docker compose -f compose.prod.yaml exec -T -u www-data pms pms-spark pms:setup:code
