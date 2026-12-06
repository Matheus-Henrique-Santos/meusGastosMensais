#!/usr/bin/env bash
# Sobe o Meus Gastos localmente (WSL/Linux/macOS) com Docker: ./dev.sh
# Pré-requisito: Docker com o plugin Compose v2 (Docker Desktop com WSL2 ou Docker Engine).
# Portas: APP_PORT e MAILPIT_PORT no .env (padrão 8020 e 8045), ou na linha de comando:
#   APP_PORT=9000 ./dev.sh
set -euo pipefail

cd "$(dirname "$0")"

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

# Mesma precedência do Docker Compose: variável do shell > .env > padrão do compose.yaml.
env_file_value() {
    grep -E "^$1=" .env 2> /dev/null | tail -n 1 | cut -d= -f2- | tr -d "\"'\r" || true
}
APP_PORT="${APP_PORT:-$(env_file_value APP_PORT)}"
APP_PORT="${APP_PORT:-8020}"
MAILPIT_PORT="${MAILPIT_PORT:-$(env_file_value MAILPIT_PORT)}"
MAILPIT_PORT="${MAILPIT_PORT:-8045}"
export APP_PORT MAILPIT_PORT
URL="http://localhost:$APP_PORT"

port_in_use() { (exec 3<> "/dev/tcp/127.0.0.1/$1") 2> /dev/null; }

# Se a stack deste projeto já está no ar, as portas são dela; senão precisam estar livres.
if [ -z "$(docker compose ps --status running -q app 2> /dev/null)" ]; then
    for port in "$APP_PORT" "$MAILPIT_PORT"; do
        if port_in_use "$port"; then
            owner=$(docker ps --filter "publish=$port" --format '{{.Names}}' | head -n 1)
            who="por outro processo"
            [ -n "$owner" ] && who="pelo container '$owner'"
            fail "A porta $port está em uso $who. Pare quem está usando ou escolha outra porta no .env (APP_PORT / MAILPIT_PORT)."
        fi
    done
fi

echo "Subindo a stack (app, fila, agendador, PostgreSQL e Mailpit). A primeira vez demora alguns minutos..."
docker compose up -d --build --wait --wait-timeout 600

# O app migra e semeia ao subir; o healthcheck só fica verde depois disso.
for _ in $(seq 1 60); do
    if curl -fsS "$URL/up" > /dev/null 2>&1; then
        echo
        echo "Pronto: $URL"
        echo "Login:  Matheus / 123   (ou demo@meusgastos.test / password)"
        echo "E-mails: http://localhost:$MAILPIT_PORT"
        echo "Parar:  docker compose down    (apagar o banco: docker compose down -v)"
        exit 0
    fi
    sleep 2
done

docker compose logs --tail=80 app >&2
fail "O app não respondeu em $URL/up. Veja os logs acima."
