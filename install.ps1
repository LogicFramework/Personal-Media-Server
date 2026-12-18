# Installs or updates Personal Media Server with Docker Desktop: asks for the media folder and
# whether other devices on the network should reach it, picks free ports, writes them to .env,
# starts the all-in-one image and prints how to sign in the first time.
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

# This computer's address on the home network, as far as it can be told.
function Get-LanAddress {
    try {
        $adapter = Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } |
            Select-Object -First 1
        if ($adapter) { return @($adapter.IPv4Address)[0].IPAddress }
    } catch { }
    return ''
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

# Asked once: not when .env already says where the server listens or what its address is.
$known = (Get-Setting 'PMS_BIND') + (Get-Setting 'PMS_TLS_DOMAIN') + (Get-Setting 'PMS_BASE_URL')
if (-not $known -and [Environment]::UserInteractive -and -not [Console]::IsInputRedirected) {
    $answer = Read-Host 'Should phones, TVs and other computers on your network reach the server? [y/N]'
    if ($answer -match '^\s*[Yy]') {
        $guess = Get-LanAddress
        $prompt = 'Address of this computer on the network'
        if ($guess) { $prompt += " [$guess]" }
        $lan = (Read-Host $prompt).Trim()
        if (-not $lan) { $lan = $guess }
        if ($lan -notmatch '^[A-Za-z0-9.-]+$') { Stop-Install "That is not an IPv4 address or a host name: $lan" }
        if (-not (Get-Setting 'PMS_HTTPS_PORT')) {
            if (Test-PortBusy 443) { Save-Setting 'PMS_HTTPS_PORT' (Find-FreePort 8443) }
            else { Save-Setting 'PMS_HTTPS_PORT' 443 }
        }
        Save-Setting 'PMS_TLS_INTERNAL' 'true'
        Save-Setting 'PMS_TLS_DOMAIN' $lan
        Save-Setting 'PMS_BIND' '0.0.0.0'
    } else {
        Save-Setting 'PMS_BIND' '127.0.0.1'
    }
}

$port = Get-Setting 'PMS_HTTP_PORT'
if (-not $port) {
    $port = Find-FreePort 7890
    Save-Setting 'PMS_HTTP_PORT' $port
}
if (-not (Get-Setting 'PMS_HTTPS_PORT')) { Save-Setting 'PMS_HTTPS_PORT' (Find-FreePort 8443) }

# The revision being installed (the server compares it with the latest on GitHub) and the one it replaces.
$ErrorActionPreference = 'Continue'
$env:PMS_COMMIT = if (Get-Command git -ErrorAction SilentlyContinue) { "$(git rev-parse HEAD 2>$null)".Trim() } else { '' }
$previousCommit = "$(docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' pms-server 2>$null)" -split "`n" |
    Where-Object { $_ -like 'PMS_COMMIT=*' } | Select-Object -First 1
if ($previousCommit) { $previousCommit = $previousCommit.Substring(11).Trim() }
$ErrorActionPreference = 'Stop'

Write-Host "Media folder: $folder (mounted read-only)"
Write-Host 'Building and starting. The first time this takes several minutes.'
$ErrorActionPreference = 'Continue'
docker compose -f compose.prod.yaml up -d --build --wait
if ($LASTEXITCODE -ne 0) { Stop-Install 'The server did not start. See: docker compose -f compose.prod.yaml logs' }

$address = Get-Setting 'PMS_BASE_URL'
$domain = Get-Setting 'PMS_TLS_DOMAIN'
$internal = (Get-Setting 'PMS_TLS_INTERNAL') -eq 'true'
if (-not $address) {
    if ($domain) {
        $address = "https://$domain/"
        $https = Get-Setting 'PMS_HTTPS_PORT'
        if ($internal -and $https -and $https -ne '443') { $address = "https://${domain}:$https/" }
    } else {
        $address = "http://localhost:$port/"
    }
}

Write-Host ''
if ($internal) {
    Write-Host "Browsers warn until a device trusts this server's certificate authority. Copy its certificate with"
    Write-Host '  docker compose -f compose.prod.yaml cp pms:/data/caddy/data/caddy/pki/authorities/local/root.crt pms-root-ca.crt'
    Write-Host 'and install it on each device: docs/DEPLOYMENT.md, "HTTPS on the home network". If other devices'
    Write-Host 'cannot connect at all, allow Docker Desktop through the Windows firewall for private networks.'
}
Write-Host ''
Write-Host "After setup, open Administration > Mail and security to add this server's own outgoing mail (SMTP)"
Write-Host 'and, optionally, Google reCAPTCHA keys. Members sign in with a code sent by email, so without mail'
Write-Host 'only administrators with a password can sign in. Nothing about mail or CAPTCHA is stored in .env.'
if ($address -match '^https?://\d+\.\d+\.\d+\.\d+') { Write-Host 'reCAPTCHA does not accept a bare IP address: use a host name for this server if you turn it on.' }
Write-Host 'Locked out of the administration? On this computer run: docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:admin:recovery <username>'
docker compose -f compose.prod.yaml exec -T -u www-data pms pms-spark pms:setup:code

# Last, so that the address is the first thing seen when the script ends.
$short = { param([string] $Commit) if ($Commit.Length -gt 9) { $Commit.Substring(0, 9) } else { $Commit } }
$version = & $short $env:PMS_COMMIT
if (-not $version) { $version = 'unknown' }
if ($previousCommit -and $previousCommit -ne $env:PMS_COMMIT) { $version = "$(& $short $previousCommit) -> $version" }
elseif ($previousCommit) { $version = "$version (unchanged)" }
$network = 'this computer only'
if ((Get-Setting 'PMS_BIND') -eq '0.0.0.0') {
    $lan = Get-LanAddress
    $network = if ($lan) { "the network (this computer is $lan)" } else { 'the network' }
}
# Warnings and failures only, each on its own line under the first.
$checks = @(docker compose -f compose.prod.yaml exec -T -u www-data pms pms-spark pms:doctor --brief --no-header 2>$null | Where-Object { $_ })
$checks = if ($checks.Count -gt 0) { $checks -join "`n                   " } else { 'could not be run; see: docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:doctor' }
$line = '=' * 66
Write-Host ''
Write-Host $line -ForegroundColor Green
Write-Host '  Personal Media Server is running' -ForegroundColor Green
Write-Host ''
Write-Host "  Open:            $address" -ForegroundColor Green
Write-Host "  Administration:  $($address.TrimEnd('/'))/admin" -ForegroundColor Green
Write-Host "  Version:         $version" -ForegroundColor Green
Write-Host "  Reachable from:  $network" -ForegroundColor Green
Write-Host "  Next update:     cd '$PSScriptRoot'; git pull; .\install.ps1" -ForegroundColor Green
Write-Host "  Checks:          $checks" -ForegroundColor Green
Write-Host $line -ForegroundColor Green
