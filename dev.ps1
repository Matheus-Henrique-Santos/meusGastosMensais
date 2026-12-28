#Requires -Version 5.1
# Meus Gastos local no Windows com Docker Desktop (backend WSL2), em um comando:
#   .\dev.ps1                 sobe a stack (o mesmo que -Acao Up)
#   .\dev.ps1 -Acao Down      para a stack (o banco e mantido)
#   .\dev.ps1 -Acao Reset     apaga o banco e sobe de novo do zero (pede confirmacao; -Sim pula)
#   .\dev.ps1 -Acao Logs      acompanha os logs (ex.: -Acao Logs -Servico queue)
#   .\dev.ps1 -Acao Status    mostra os containers e se o app responde
#   .\dev.ps1 Validate        sobe se preciso e roda os fluxos no navegador (prints e relatorio em validacao\)
#   .\dev.ps1 Validate Video  idem, gravando um video por fluxo para assistir depois
#   .\dev.ps1 Help            mostra esta ajuda (nao precisa do Docker)
# Roda no Windows PowerShell 5.1 (o que vem no Windows 10/11) e no PowerShell 7.x.
# Se o PowerShell bloquear scripts: powershell -ExecutionPolicy Bypass -File .\dev.ps1
# Portas: APP_PORT e MAILPIT_PORT no .env (padrao 8020 e 8045), ou antes de rodar:
#   $env:APP_PORT = '9000'; .\dev.ps1
param(
    [Parameter(Position = 0)]
    [ValidateSet('Up', 'Down', 'Reset', 'Logs', 'Status', 'Validate', 'Help')]
    [string] $Acao = 'Up',
    # Validate: vazio ou Video.
    [Parameter(Position = 1)]
    [ValidateSet('Video')]
    [string] $SubAcao,
    [string] $Servico,
    [switch] $Sim
)

# Este arquivo fica so em ASCII (o 5.1 le script UTF-8 sem BOM como ANSI e quebra acentos e
# aspas); tests/dev.Tests.ps1 e o job dev-ps1-windows do CI conferem.
$ErrorActionPreference = 'Stop'
Set-Location -Path $PSScriptRoot
$ScriptFile = $PSCommandPath

function Fail([string] $Message) {
    Write-Host "ERRO: $Message" -ForegroundColor Red
    exit 1
}

# No Windows PowerShell 5.1, o stderr de um comando nativo redirecionado vira
# erro (NativeCommandError) e, com ErrorActionPreference = Stop, derruba o
# script antes da mensagem amigavel. As sondagens rodam com Continue e decidem
# so pelo codigo de saida (comando inexistente tambem conta como falha).
function Invoke-Sondagem([scriptblock] $Bloco) {
    $ErrorActionPreference = 'Continue'
    $global:LASTEXITCODE = -1
    try {
        $saida = & $Bloco 2> $null
    } catch {
        return @{ Ok = $false; Saida = $null }
    }
    return @{ Ok = ($LASTEXITCODE -eq 0); Saida = $saida }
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

function Test-AppAnswer {
    try {
        Invoke-WebRequest -Uri "$Url/up" -UseBasicParsing -TimeoutSec 5 | Out-Null
        return $true
    } catch {
        return $false
    }
}

function Start-Stack {
    # Se a stack deste projeto ja esta no ar, as portas sao dela; senao precisam estar livres.
    $running = (Invoke-Sondagem { docker compose ps --status running -q app }).Saida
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
        if (Test-AppAnswer) {
            Write-Host ''
            Write-Host "Pronto: $Url" -ForegroundColor Green
            Write-Host 'Login:  Matheus / 123   (ou demo@meusgastos.test / password)'
            Write-Host "E-mails: http://localhost:$MailPort"
            Write-Host 'Parar:  .\dev.ps1 -Acao Down    (apagar o banco e recomecar: .\dev.ps1 -Acao Reset)'
            return
        }
        Start-Sleep -Seconds 2
    }

    docker compose logs --tail=80 app
    Fail "O app nao respondeu em $Url/up. Veja os logs acima."
}

# Argumentos do node para a validacao (e2e\validate.mjs instala o Playwright na 1a vez,
# roda a suite e2e do CI contra a URL e grava validacao\<data>\).
function Get-ValidateArguments([string] $BaseUrl, [bool] $ComVideo = $false) {
    $arguments = @('e2e/validate.mjs', '--base-url', $BaseUrl)
    if ($ComVideo) { $arguments += '--video' }
    return , $arguments
}

function Invoke-Validate([bool] $ComVideo) {
    if (-not (Get-Command node -ErrorAction SilentlyContinue)) {
        Fail "Node.js nao encontrado (a validacao usa o Playwright). Instale o Node 20+ com 'winget install OpenJS.NodeJS.LTS' e abra outro terminal."
    }
    if (-not (Test-AppAnswer)) { Start-Stack }
    $arguments = Get-ValidateArguments $Url $ComVideo
    & node @arguments
    exit $LASTEXITCODE
}

# A ajuda e o comentario do topo deste arquivo (uma fonte so).
function Show-Help {
    foreach ($line in [System.IO.File]::ReadAllLines($ScriptFile)) {
        if ($line -match '^#Requires') { continue }
        if ($line -notmatch '^#') { break }
        Write-Host ($line -replace '^# ?', '')
    }
}

if ($Acao -eq 'Help') {
    Show-Help
    exit 0
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Fail 'Docker Desktop nao encontrado (comando docker fora do PATH). Instale o Docker Desktop (https://www.docker.com/products/docker-desktop/) com o backend WSL2.'
}

if (-not (Invoke-Sondagem { docker compose version }).Ok) { Fail "Docker Compose v2 nao encontrado ('docker compose'). Atualize o Docker Desktop." }

if (-not (Invoke-Sondagem { docker info }).Ok) { Fail 'O Docker Desktop nao esta rodando. Abra-o, espere ficar "running" e tente de novo.' }

if (-not (Test-Path '.env')) {
    Copy-Item '.env.example' '.env'
    Write-Host 'Criado .env a partir do .env.example.'
}

$AppPort = Resolve-Port 'APP_PORT' '8020'
$MailPort = Resolve-Port 'MAILPIT_PORT' '8045'
$env:APP_PORT = $AppPort
$env:MAILPIT_PORT = $MailPort
$Url = "http://localhost:$AppPort"

switch ($Acao) {
    'Up' {
        Start-Stack
    }
    'Validate' {
        Invoke-Validate ($SubAcao -eq 'Video')
    }
    'Down' {
        docker compose down
        Write-Host 'Stack parada. O banco foi mantido; .\dev.ps1 sobe de novo.'
    }
    'Reset' {
        if (-not $Sim) {
            $answer = Read-Host 'Isso APAGA o banco local do Meus Gastos (volume do PostgreSQL) e recria os dados de exemplo. Continuar? [s/N]'
            if ($answer -notmatch '^(s|sim)$') {
                Write-Host 'Nada foi apagado.'
                exit 0
            }
        }
        docker compose down -v --remove-orphans
        Start-Stack
    }
    'Logs' {
        if ($Servico) { docker compose logs -f --tail=100 $Servico } else { docker compose logs -f --tail=100 }
    }
    'Status' {
        docker compose ps
        if (Test-AppAnswer) {
            Write-Host "App respondendo em $Url" -ForegroundColor Green
        } else {
            Write-Host "App nao esta respondendo em $Url (.\dev.ps1 para subir)." -ForegroundColor Yellow
            exit 1
        }
    }
}
