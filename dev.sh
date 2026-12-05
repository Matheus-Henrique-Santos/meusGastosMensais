#!/usr/bin/env bash
# Sobe o Meus Gastos localmente (WSL/Linux/macOS) com Docker: ./dev.sh
# Pré-requisito: Docker com o plugin Compose v2 (Docker Desktop com WSL2 ou Docker Engine).
set -euo pipefail

cd "$(dirname "$0")"

URL="http://localhost:8000"

fail() { echo "ERRO: $*" >&2; exit 1; }

command -v docker > /dev/null 2>&1 \
    || fail "Docker não encontrado. Instale o Docker Desktop (com integração WSL2) ou o Docker Engine."
docker compose version > /dev/null 2>&1 \
    || fail "Docker Compose v2 não encontrado ('docker compose'). Atualize o Docker."
docker info > /dev/null 2>&1 \
    || fail "O Docker não está rodando. Abra o Docker Desktop (ou 'sudo service docker start') e tente de novo."
command -v curl > /dev/null 2>&1 \
    || fail "curl não encontrado. Instale com 'sudo apt install curl'."

if [ ! -f .env ]; then
    cp .env.example .env
    echo "Criado .env a partir do .env.example."
fi

echo "Subindo a stack (app, fila, agendador, PostgreSQL e Mailpit). A primeira vez demora alguns minutos..."
docker compose up -d --build --wait --wait-timeout 600

# O app migra e semeia ao subir; o healthcheck só fica verde depois disso.
for _ in $(seq 1 60); do
    if curl -fsS "$URL/up" > /dev/null 2>&1; then
        echo
        echo "Pronto: $URL"
        echo "Login:  Matheus / 123   (ou demo@meusgastos.test / password)"
        echo "E-mails: http://localhost:8025"
        echo "Parar:  docker compose down    (apagar o banco: docker compose down -v)"
        exit 0
    fi
    sleep 2
done

docker compose logs --tail=80 app >&2
fail "O app não respondeu em $URL/up. Veja os logs acima."
