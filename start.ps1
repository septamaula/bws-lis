<#
.SYNOPSIS
  Smart Docker Launcher for Bank Woori Saudara (BWS) LIS.
  Secara otomatis memeriksa ketersediaan port (Backend, Frontend, MySQL, PostgreSQL).
  Jika port default sedang dipakai oleh aplikasi atau container lain di komputer,
  launcher ini otomatis mencari port kosong berikutnya dan memperbarui file .env.
#>

param(
    [switch]$Build = $false,
    [switch]$Down = $false,
    [switch]$Prod = $false
)

$ErrorActionPreference = "Stop"

$composeArgs = @()
if ($Prod) {
    $composeArgs += @("-f", "docker-compose.prod.yml")
}

if ($Down) {
    Write-Host "[BWS-LIS] Menghentikan semua container..." -ForegroundColor Yellow
    docker compose @composeArgs down
    exit 0
}

# 1. Pastikan file .env ada
if (-not (Test-Path .env)) {
    if (Test-Path .env.docker.example) {
        Write-Host "[BWS-LIS] Menyiapkan .env dari .env.docker.example..." -ForegroundColor Cyan
        Copy-Item .env.docker.example .env
    } else {
        Write-Host "[BWS-LIS] Error: File .env atau .env.docker.example tidak ditemukan." -ForegroundColor Red
        exit 1
    }
}

# 2. Hentikan container bws-lis yang sedang berjalan agar port internalnya dilepas
$existingContainers = docker ps -q --filter "name=bws-lis-" 2>$null
if ($existingContainers) {
    Write-Host "[BWS-LIS] Melepas port container bws-lis yang aktif..." -ForegroundColor DarkGray
    docker compose @composeArgs down | Out-Null
}

# 3. Kumpulkan port host yang sedang dipublish oleh container Docker lain
$dockerBusyPorts = [System.Collections.Generic.HashSet[int]]::new()
$dockerPortLines = docker ps --format "{{.Ports}}" 2>$null
foreach ($line in $dockerPortLines) {
    if (-not $line) { continue }
    $matches = [regex]::Matches($line, ':(\d+)->')
    foreach ($m in $matches) {
        $null = $dockerBusyPorts.Add([int]$m.Groups[1].Value)
    }
}

# 4. Fungsi pencari port kosong (seperti konsep auto-port Vite FE)
$allocated = [System.Collections.Generic.List[int]]::new()

function Test-PortBusy {
    param([int]$Port)

    if ($dockerBusyPorts.Contains($Port)) {
        return $true
    }

    foreach ($addr in @([System.Net.IPAddress]::Any, [System.Net.IPAddress]::IPv6Any)) {
        try {
            $listener = [System.Net.Sockets.TcpListener]::new($addr, $Port)
            $listener.Server.ExclusiveAddressUse = $true
            $listener.Start()
            $listener.Stop()
        } catch {
            return $true
        }
    }

    $conn = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
    if ($conn) {
        return $true
    }

    return $false
}

function Get-AvailablePort {
    param(
        [int]$StartPort,
        [string]$ServiceName
    )

    $candidate = $StartPort
    while ($true) {
        if ($allocated.Contains($candidate) -or (Test-PortBusy -Port $candidate)) {
            $candidate++
            continue
        }

        $allocated.Add($candidate)
        if ($candidate -ne $StartPort) {
            Write-Host "  * [AUTO-RESOLVE] Port $StartPort sedang dipakai. $ServiceName dialihkan ke port: $candidate" -ForegroundColor Yellow
        } else {
            Write-Host "  * Port $candidate tersedia untuk $ServiceName" -ForegroundColor Green
        }
        return $candidate
    }
}

Write-Host "============================================================" -ForegroundColor Cyan
Write-Host "  BWS LIS - Deteksi Port Otomatis & Docker Launcher" -ForegroundColor Cyan
Write-Host "============================================================" -ForegroundColor Cyan

$bePort = Get-AvailablePort -StartPort 8000 -ServiceName "Backend (Laravel REST API)"
if ($Prod) {
    $fePort    = Get-AvailablePort -StartPort 8080 -ServiceName "Frontend Production (Nginx)"
    $pgsqlPort = Get-AvailablePort -StartPort 5433 -ServiceName "PostgreSQL 17 Database"
} else {
    $fePort    = Get-AvailablePort -StartPort 5173 -ServiceName "Frontend (Vue 3 Unified Portal)"
    $mysqlPort = Get-AvailablePort -StartPort 3307 -ServiceName "MySQL 8.4 Database"
}

# 5. Update file .env
$envContent = Get-Content .env -Raw

function Set-EnvVar {
    param([string]$Key, [string]$Value)
    $pattern = "(?m)^$([regex]::Escape($Key))=[^\r\n]*"
    if ($script:envContent -match $pattern) {
        $script:envContent = [regex]::Replace($script:envContent, $pattern, "$Key=$Value")
    } else {
        $script:envContent = $script:envContent.TrimEnd() + "`r`n$Key=$Value`r`n"
    }
}

Set-EnvVar "DOCKER_BE_PORT" $bePort
if ($Prod) {
    Set-EnvVar "DOCKER_FE_PROD_PORT" $fePort
    Set-EnvVar "DOCKER_PGSQL_PORT" $pgsqlPort
} else {
    Set-EnvVar "DOCKER_FE_PORT" $fePort
    Set-EnvVar "DOCKER_MYSQL_PORT" $mysqlPort
}

Set-Content -Path .env -Value $envContent -NoNewline

Write-Host "`n[BWS-LIS] Menjalankan Docker Compose..." -ForegroundColor Cyan
if ($Build) {
    docker compose @composeArgs up -d --build --remove-orphans
} else {
    docker compose @composeArgs up -d --remove-orphans
}

if ($LASTEXITCODE -ne 0) {
    Write-Host "[BWS-LIS] Gagal menjalankan docker compose." -ForegroundColor Red
    exit 1
}

Write-Host "`n============================================================" -ForegroundColor Green
Write-Host "  BWS LEARNING INTEGRATED SYSTEM (LIS) AKTIF BERJALAN" -ForegroundColor Green
Write-Host "============================================================" -ForegroundColor Green
Write-Host "  * Admin & Ops Panel     : http://localhost:$fePort" -ForegroundColor White
Write-Host "  * Portal Karyawan (PWA) : http://localhost:$fePort/employee" -ForegroundColor White
Write-Host "  * Backend REST API      : http://localhost:$bePort/api" -ForegroundColor White
if ($Prod) {
    Write-Host "  * PostgreSQL Database   : localhost:$pgsqlPort (DB: bws_lis_db)" -ForegroundColor White
} else {
    Write-Host "  * MySQL Database        : localhost:$mysqlPort (DB: bws_lis_db)" -ForegroundColor White
}
Write-Host "============================================================" -ForegroundColor Green
