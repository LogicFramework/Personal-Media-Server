# Installs or updates Personal Media Server from its published Docker image (Docker Desktop):
#   irm https://personal-media.com/install.ps1 | iex
# It asks for the folder with your movies and shows and whether other devices on your network should
# reach the server, writes compose.yaml and .env into the folder "pms" of your user folder, starts
# the server and prints the address. Run it again to update: nothing is asked twice. It writes only
# inside its folder.
#
# Answers can be given in front instead of typed:
#   $env:PMS_MEDIA_PATH='D:\Media'; $env:PMS_LAN='yes'; irm https://personal-media.com/install.ps1 | iex
#   PMS_DIR         another folder than ~\pms
#   PMS_LAN         yes or no: phones, TVs and other computers on the network may reach the server
#   PMS_TLS_DOMAIN  with PMS_LAN=yes: this computer's address or name on the network
#   PMS_VERSION     a release instead of the newest, for example 0.6.0
#   PMS_DRY_RUN=1   show what would be written and run, and do nothing
# Works in Windows PowerShell 5.1 and later. The whole script is one function, called on the last
# line, so that a download cut off half-way runs nothing.

function Install-PersonalMediaServer {
    $ErrorActionPreference = 'Stop'
    $repo = 'LogicFramework/Personal-Media-Server'
    # The first release whose image has the setup link and the assistant this script relies on.
    $minVersion = '0.5.9'
    $command = 'irm https://personal-media.com/install.ps1 | iex'
    $utf8 = New-Object Text.UTF8Encoding $false
    $restore = @{}
    $failed = $false

    function Stop-Install([string] $Message) {
        Write-Host "ERROR: $Message" -ForegroundColor Red
        throw 'pms-install-stopped'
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

    function Test-CanAsk {
        return [Environment]::UserInteractive -and -not [Console]::IsInputRedirected
    }

    try {
        if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
            Stop-Install 'Docker is not installed: https://docs.docker.com/desktop/'
        }
        $ErrorActionPreference = 'Continue'
        docker info *> $null
        $running = $LASTEXITCODE -eq 0
        $ErrorActionPreference = 'Stop'
        if (-not $running) { Stop-Install 'Docker is not running. Start Docker Desktop and run this again.' }

        $dir = $env:PMS_DIR
        if (-not $dir) { $dir = Join-Path $HOME 'pms' }
        # Absolute, as PowerShell sees it: .NET file calls and docker would otherwise disagree about a relative folder.
        $dir = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($dir)
        $envFile = Join-Path $dir '.env'

        # Every line of .env is kept as it is, comments too; only the installer's own keys are
        # rewritten. Kept in memory until everything is known, then written at once.
        $lines = New-Object System.Collections.Generic.List[string]
        $saved = @{}
        if (Test-Path -LiteralPath $envFile) {
            foreach ($line in [IO.File]::ReadAllLines($envFile)) {
                $lines.Add($line)
                if ($line -match '^([A-Za-z_][A-Za-z0-9_.]*)=(.*)$') {
                    $value = $Matches[2]
                    if ($value -match '^"(.*)"$' -or $value -match "^'(.*)'`$") { $value = $Matches[1] }
                    $saved[($line -replace '=.*$', '')] = $value
                }
            }
        }
        $settings = @{}
        foreach ($key in $saved.Keys) { $settings[$key] = $saved[$key] }
        $owned = New-Object System.Collections.Generic.List[string]
        $removed = New-Object System.Collections.Generic.List[string]
        function Set-Own([string] $Name, [string] $Value) {
            $settings[$Name] = $Value
            if (-not $owned.Contains($Name)) { $owned.Add($Name) }
            [void] $removed.Remove($Name)
        }
        function Remove-Own([string] $Name) {
            $settings.Remove($Name)
            [void] $owned.Remove($Name)
            if (-not $removed.Contains($Name)) { $removed.Add($Name) }
        }

        # Another installation (from source, or made by hand elsewhere) has the same project and volume
        # names: starting here would take over its container and its database.
        $ErrorActionPreference = 'Continue'
        $projects = "$(docker compose ls --all --format json 2>$null)"
        $ErrorActionPreference = 'Stop'
        $other = ''
        try {
            # Assigned first: Windows PowerShell 5.1 hands a JSON array on as one object otherwise.
            $list = $projects | ConvertFrom-Json
            foreach ($project in @($list)) {
                if ($project.Name -eq 'pms-server') { $other = "$($project.ConfigFiles)".Split(',')[0] }
            }
        } catch { }
        if ($other) {
            $otherDir = Split-Path -Parent $other
            if ([IO.Path]::GetFullPath($otherDir).TrimEnd('\', '/') -ne [IO.Path]::GetFullPath($dir).TrimEnd('\', '/')) {
                Stop-Install "Personal Media Server is already installed on this computer, in $otherDir. Nothing was changed. Update it there (docs/DEPLOYMENT.md, `"Updates`"), or set PMS_DIR to that folder if this installer made it."
            }
        }

        # --- The media folder: the environment, then .env, then a question.
        $media = $env:PMS_MEDIA_PATH
        if (-not $media) { $media = $saved['PMS_MEDIA_PATH'] }
        if (-not $media) {
            if (-not (Test-CanAsk)) { Stop-Install "No terminal to ask on. Say where your media is first: `$env:PMS_MEDIA_PATH='D:\Media'" }
            $media = Read-Host 'Folder with your movies and shows (you can drag it here)'
        }
        $media = "$media".Trim().Trim('"')
        if (-not $media -or -not (Test-Path -LiteralPath $media -PathType Container)) { Stop-Install "There is no folder at: $media" }
        if ($media.Contains('$') -or $media.Contains('"')) { Stop-Install 'The folder name must not contain $ or ".' }
        # Forward slashes: Compose reads a backslash in .env as an escape.
        $media = (Resolve-Path -LiteralPath $media).ProviderPath.Replace('\', '/')
        Set-Own 'PMS_MEDIA_PATH' $media

        # --- Other devices: an answer in the environment always wins; otherwise asked once.
        $lan = "$($env:PMS_LAN)"
        if ($lan -and $lan -ne 'yes' -and $lan -ne 'no') { Stop-Install 'PMS_LAN must be yes or no.' }
        $known = "$($saved['PMS_BIND'])$($saved['PMS_TLS_DOMAIN'])$($saved['PMS_BASE_URL'])"
        if (-not $lan -and -not $known) {
            $lan = 'no'
            if (Test-CanAsk) {
                $answer = Read-Host 'Should phones, TVs and other computers on your network reach the server? [y/N]'
                if ($answer -match '^\s*[Yy]') { $lan = 'yes' }
            }
        }
        if ($lan -eq 'yes') {
            $domain = "$($env:PMS_TLS_DOMAIN)"
            if (-not $domain) {
                $domain = "$($saved['PMS_TLS_DOMAIN'])"
                $guess = Get-LanAddress
                if (-not $domain -and (Test-CanAsk)) {
                    $prompt = 'Address of this computer on the network'
                    if ($guess) { $prompt += " [$guess]" }
                    $domain = (Read-Host $prompt).Trim()
                }
                if (-not $domain) { $domain = $guess }
            }
            if ($domain -notmatch '^[A-Za-z0-9.-]+$') { Stop-Install "That is not an IPv4 address or a host name: $domain. Give it as PMS_TLS_DOMAIN." }
            Set-Own 'PMS_BIND' '0.0.0.0'
            Set-Own 'PMS_TLS_INTERNAL' 'true'
            Set-Own 'PMS_TLS_DOMAIN' $domain
            if (-not $settings['PMS_HTTPS_PORT']) {
                if (Test-PortBusy 443) { Set-Own 'PMS_HTTPS_PORT' "$(Find-FreePort 8443)" } else { Set-Own 'PMS_HTTPS_PORT' '443' }
            }
        } elseif ($lan -eq 'no') {
            Set-Own 'PMS_BIND' '127.0.0.1'
            Remove-Own 'PMS_TLS_INTERNAL'
            Remove-Own 'PMS_TLS_DOMAIN'
        }

        if (-not $settings['PMS_HTTP_PORT']) { Set-Own 'PMS_HTTP_PORT' "$(Find-FreePort 7890)" }
        if (-not $settings['PMS_HTTPS_PORT']) { Set-Own 'PMS_HTTPS_PORT' "$(Find-FreePort 8443)" }

        # --- The release: the newest one, pre-releases included, unless one was named.
        $version = "$($env:PMS_VERSION)"
        if (-not $version) {
            try {
                [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
                $releases = @(Invoke-RestMethod -Uri "https://api.github.com/repos/$repo/releases?per_page=1" -Headers @{ 'User-Agent' = 'pms-installer' } -TimeoutSec 20)
                $version = "$($releases[0].tag_name)"
            } catch { $version = '' }
            if (-not $version) { Stop-Install "The newest release could not be read from GitHub. Try again, or name one first: `$env:PMS_VERSION='0.6.0'" }
        }
        $version = $version.TrimStart('v')
        if ($version -notmatch '^(\d+)\.(\d+)\.(\d+)(-[A-Za-z0-9.]+)?$') { Stop-Install "Not a release number: $version" }
        $numbers = New-Object Version ([int] $Matches[1]), ([int] $Matches[2]), ([int] $Matches[3])
        if ($numbers -lt [Version] $minVersion) { Stop-Install "This installer needs release $minVersion or newer; $version is older." }
        Set-Own 'PMS_VERSION' $version

        $composeUrl = "https://raw.githubusercontent.com/$repo/v$version/compose.image.yaml"
        # The lines the installer does not own, exactly as they were; then its own.
        $envText = ''
        foreach ($line in $lines) {
            $name = ''
            if ($line -match '^([A-Za-z_][A-Za-z0-9_.]*)=') { $name = $Matches[1] }
            if (-not $name -or (-not $owned.Contains($name) -and -not $removed.Contains($name))) { $envText += "$line`n" }
        }
        foreach ($name in $owned) { $envText += "$name=`"$($settings[$name])`"`n" }

        # The answers above must reach Compose from .env alone, not from this session; they are put
        # back at the end, because the pasted command runs in the user's own window.
        foreach ($name in 'PMS_MEDIA_PATH', 'PMS_BIND', 'PMS_TLS_DOMAIN', 'PMS_TLS_INTERNAL', 'PMS_HTTP_PORT', 'PMS_HTTPS_PORT', 'PMS_BASE_URL', 'PMS_VERSION') {
            $value = [Environment]::GetEnvironmentVariable($name, 'Process')
            if ($null -ne $value) {
                $restore[$name] = $value
                Remove-Item -Path "Env:$name" -ErrorAction SilentlyContinue
            }
        }

        if ($env:PMS_DRY_RUN -eq '1') {
            Write-Host 'Dry run: nothing is written or started.'
            Write-Host "Folder: $dir"
            Write-Host '--- .env'
            Write-Host $envText.TrimEnd("`n")
            Write-Host "--- compose.yaml from $composeUrl"
            Write-Host 'would run: docker compose pull'
            Write-Host 'would run: docker compose up -d --wait'
            return
        }

        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir | Out-Null }

        # Checked before it replaces the file in use.
        $composeFile = Join-Path $dir 'compose.yaml'
        $composeNew = "$composeFile.new"
        try {
            Invoke-WebRequest -Uri $composeUrl -OutFile $composeNew -UseBasicParsing -TimeoutSec 60
        } catch {
            Remove-Item -LiteralPath $composeNew -ErrorAction SilentlyContinue
            Stop-Install "compose.image.yaml of release $version could not be downloaded from GitHub."
        }
        $composeText = [IO.File]::ReadAllText($composeNew)
        if ($composeText -notmatch '(?m)^name: pms-server\s*$' -or $composeText -notmatch '(?m)^services:') {
            Remove-Item -LiteralPath $composeNew -ErrorAction SilentlyContinue
            Stop-Install "What GitHub answered for release $version is not the Compose file. Nothing was changed."
        }

        $envNew = "$envFile.new"
        [IO.File]::WriteAllText($envNew, $envText, $utf8)

        Write-Host "Media folder: $media (mounted read-only)"
        Write-Host "Downloading release $version. The first time this takes a minute or two."
        Push-Location -LiteralPath $dir
        try {
            # The image first: until it is here, the installation that runs now stays exactly as it is.
            $ErrorActionPreference = 'Continue'
            docker compose -f compose.yaml.new --env-file .env.new pull
            $pulled = $LASTEXITCODE -eq 0
            $ErrorActionPreference = 'Stop'
            if (-not $pulled) {
                Remove-Item -LiteralPath $composeNew, $envNew -ErrorAction SilentlyContinue
                Stop-Install "The image of release $version could not be downloaded, so nothing was changed. Try again in a few minutes: a new release takes a while to publish its image."
            }
            Move-Item -LiteralPath $envNew -Destination $envFile -Force
            Move-Item -LiteralPath $composeNew -Destination $composeFile -Force

            Write-Host 'Starting.'
            $ErrorActionPreference = 'Continue'
            docker compose up -d --wait
            $started = $LASTEXITCODE -eq 0
            if (-not $started) {
                Write-Host ''
                Write-Host 'ERROR: the server did not start. The end of its log:' -ForegroundColor Red
                docker compose logs --no-color --tail 40 pms
                Write-Host ''
                Write-Host "Fix the cause above, then run the installer again: $command"
                throw 'pms-install-stopped'
            }

            $port = $settings['PMS_HTTP_PORT']
            $address = "$($settings['PMS_BASE_URL'])"
            $domain = "$($settings['PMS_TLS_DOMAIN'])"
            $internal = $settings['PMS_TLS_INTERNAL'] -eq 'true'
            if (-not $address) {
                if ($domain) {
                    $address = "https://$domain/"
                    $https = $settings['PMS_HTTPS_PORT']
                    if ($internal -and $https -and $https -ne '443') { $address = "https://${domain}:$https/" }
                } else {
                    $address = "http://localhost:$port/"
                }
            }

            # While no account exists: the link that creates the first administrator, with its code after the #.
            $open = @(docker compose exec -T -u www-data pms pms-spark pms:setup:code --link --base $address 2>$null |
                Where-Object { $_ -match '/setup#code=[0-9a-f-]+$' }) | Select-Object -First 1
            $checks = @(docker compose exec -T -u www-data pms pms-spark pms:doctor --brief --no-header 2>$null | Where-Object { $_ })
        } finally {
            $ErrorActionPreference = 'Stop'
            Pop-Location
        }

        $network = 'this computer only'
        if ($settings['PMS_BIND'] -eq '0.0.0.0') { $network = 'your network' }
        $shown = $address
        if ($open) { $shown = "$open".Trim() }
        $line = '=' * 66
        Write-Host ''
        Write-Host $line -ForegroundColor Green
        Write-Host '  Personal Media Server is running' -ForegroundColor Green
        Write-Host ''
        Write-Host "  Open:            $shown" -ForegroundColor Green
        Write-Host "  Version:         $version" -ForegroundColor Green
        Write-Host "  Reachable from:  $network" -ForegroundColor Green
        Write-Host "  Folder:          $dir" -ForegroundColor Green
        Write-Host "  Next update:     $command" -ForegroundColor Green
        if ($checks.Count -gt 0) { Write-Host "  Checks:          $($checks -join "`n                   ")" -ForegroundColor Green }
        Write-Host $line -ForegroundColor Green
        if ($open) { Write-Host 'The link creates the first administrator; the pages after it finish the setup.' }
        if ($internal) {
            Write-Host "The browser warns once about the server's own certificate: continue past it. The setup"
            Write-Host 'pages then give you the certificate to install on each device, which ends the warning.'
            Write-Host 'If other devices cannot connect at all, allow Docker Desktop through the Windows firewall for private networks.'
        }
        Write-Host "Your own changes (a graphics device, another mount) go in $(Join-Path $dir 'compose.override.yaml'); the installer never touches that file."
    } catch {
        # A stop with its message already shown; anything else is shown as it is. No exit: that
        # would close the window the command was pasted into.
        if ("$($_.Exception.Message)" -ne 'pms-install-stopped') { Write-Host "ERROR: $($_.Exception.Message)" -ForegroundColor Red }
        $global:LASTEXITCODE = 1
        $failed = $true
    } finally {
        foreach ($name in $restore.Keys) { [Environment]::SetEnvironmentVariable($name, $restore[$name], 'Process') }
    }
    # Run from a file (not pasted), a failure is also the exit status, for scripts that call this one.
    if ($failed -and $PSCommandPath) { exit 1 }
}

Install-PersonalMediaServer
