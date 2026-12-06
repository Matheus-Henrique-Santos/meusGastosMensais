# Sobe o Meus Gastos localmente no Windows com Docker Desktop (backend WSL2):
#   powershell -ExecutionPolicy Bypass -File .\dev.ps1
# Portas: APP_PORT e MAILPIT_PORT no .env (padrao 8020 e 8045), ou antes de rodar:
#   $env:APP_PORT = '9000'; .\dev.ps1
$ErrorActionPreference = 'Stop'
Set-Location -Path $PSScriptRoot

function Fail([string] $Message) {
    Write-Host "ERRO: $Message" -ForegroundColor Red
    exit 1
}

# Mesma precedencia do Docker Compose: variavel de ambiente > .env > padrao do compose.yaml.
function Get-EnvFileValue([string] $Name) {
    if (-not (Test-Path '.env')) { return $null }
    $line = Get-Content '.env' | Where-Object { $_ -match "^$Name=" } | Select-Object -Last 1
    if ($line) { return ($line -replace "^$Name=", '').Trim().Trim('"', "'") }
    return $null
}

function Resolve-Port([string] $Name, [string] $Default) {
    $fromShell = [Environment]::GetEnvironmentVariable($Name)
    if ($fromShell) { return $fromShell }
    $fromFile = Get-EnvFileValue $Name
    if ($fromFile) { return $fromFile }
    return $Default
}

function Test-PortInUse([int] $Port) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $connect = $client.BeginConnect('127.0.0.1', $Port, $null, $null)
        if ($connect.AsyncWaitHandle.WaitOne(500) -and $client.Connected) { return $true }
        return $false
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Fail 'Docker nao encontrado. Instale o Docker Desktop (https://www.docker.com/products/docker-desktop/) com o backend WSL2.'
}

docker compose version *> $null
if ($LASTEXITCODE -ne 0) { Fail "Docker Compose v2 nao encontrado ('docker compose'). Atualize o Docker Desktop." }

docker info *> $null
if ($LASTEXITCODE -ne 0) { Fail 'O Docker Desktop nao esta rodando. Abra-o, espere ficar "running" e tente de novo.' }

if (-not (Test-Path '.env')) {
    Copy-Item '.env.example' '.env'
    Write-Host 'Criado .env a partir do .env.example.'
}

$AppPort = Resolve-Port 'APP_PORT' '8020'
$MailPort = Resolve-Port 'MAILPIT_PORT' '8045'
$env:APP_PORT = $AppPort
$env:MAILPIT_PORT = $MailPort
$Url = "http://localhost:$AppPort"

# Se a stack deste projeto ja esta no ar, as portas sao dela; senao precisam estar livres.
$running = docker compose ps --status running -q app 2> $null
if (-not $running) {
    foreach ($port in @($AppPort, $MailPort)) {
        if (Test-PortInUse ([int] $port)) {
            $owner = docker ps --filter "publish=$port" --format '{{.Names}}' | Select-Object -First 1
            $who = if ($owner) { "pelo container '$owner'" } else { 'por outro processo' }
            Fail "A porta $port esta em uso $who. Pare quem esta usando ou escolha outra porta no .env (APP_PORT / MAILPIT_PORT)."
        }
    }
}

Write-Host 'Subindo a stack (app, fila, agendador, PostgreSQL e Mailpit). A primeira vez demora alguns minutos...'
docker compose up -d --build --wait --wait-timeout 600
if ($LASTEXITCODE -ne 0) {
    docker compose logs --tail=80 app
    Fail 'A stack nao ficou saudavel. Veja os logs acima.'
}

# O app migra e semeia ao subir; o healthcheck so fica verde depois disso.
for ($i = 0; $i -lt 60; $i++) {
    try {
        Invoke-WebRequest -Uri "$Url/up" -UseBasicParsing -TimeoutSec 5 | Out-Null
        Write-Host ''
        Write-Host "Pronto: $Url" -ForegroundColor Green
        Write-Host 'Login:  Matheus / 123   (ou demo@meusgastos.test / password)'
        Write-Host "E-mails: http://localhost:$MailPort"
        Write-Host 'Parar:  docker compose down    (apagar o banco: docker compose down -v)'
        exit 0
    } catch {
        Start-Sleep -Seconds 2
    }
}

docker compose logs --tail=80 app
Fail "O app nao respondeu em $Url/up. Veja os logs acima."
