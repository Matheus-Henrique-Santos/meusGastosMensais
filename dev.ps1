# Sobe o Meus Gastos localmente no Windows com Docker Desktop (backend WSL2):
#   powershell -ExecutionPolicy Bypass -File .\dev.ps1
$ErrorActionPreference = 'Stop'
Set-Location -Path $PSScriptRoot

$Url = 'http://localhost:8000'

function Fail([string] $Message) {
    Write-Host "ERRO: $Message" -ForegroundColor Red
    exit 1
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
        Write-Host 'E-mails: http://localhost:8025'
        Write-Host 'Parar:  docker compose down    (apagar o banco: docker compose down -v)'
        exit 0
    } catch {
        Start-Sleep -Seconds 2
    }
}

docker compose logs --tail=80 app
Fail "O app nao respondeu em $Url/up. Veja os logs acima."
