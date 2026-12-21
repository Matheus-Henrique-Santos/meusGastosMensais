#!/usr/bin/env bash
# Meus Gastos local (WSL/Linux/macOS) com Docker, em um comando:
#   ./dev.sh            sobe a stack (o mesmo que ./dev.sh up)
#   ./dev.sh down       para a stack (o banco é mantido)
#   ./dev.sh reset      apaga o banco e sobe de novo do zero (pede confirmação; -y pula)
#   ./dev.sh logs       acompanha os logs (ex.: ./dev.sh logs queue)
#   ./dev.sh status     mostra os containers e se o app responde
#   ./dev.sh validate [video]   sobe se preciso e roda os fluxos no navegador (prints e relatório
#                       em validacao/); com video, grava um vídeo por fluxo para assistir depois
# Pré-requisito: Docker com o plugin Compose v2 (Docker Desktop com WSL2 ou Docker Engine).
# Portas: APP_PORT e MAILPIT_PORT no .env (padrão 8020 e 8045), ou na linha de comando:
#   APP_PORT=9000 ./dev.sh
set -euo pipefail

cd "$(dirname "$0")"

fail() { echo "ERRO: $*" >&2; exit 1; }

usage() {
    sed -n '2,9p' "$0" | sed 's/^# \{0,1\}//'
}

ACTION="${1:-up}"
[ $# -gt 0 ] && shift
case "$ACTION" in
    up | down | reset | logs | status | validate) ;;
    -h | --help | help) usage; exit 0 ;;
    *) usage >&2; fail "Comando desconhecido: '$ACTION'." ;;
esac

command -v docker > /dev/null 2>&1 \
    || fail "Docker não encontrado. Instale o Docker Desktop (com integração WSL2) ou o Docker Engine."
docker compose version > /dev/null 2>&1 \
    || fail "Docker Compose v2 não encontrado ('docker compose'). Atualize o Docker."
docker info > /dev/null 2>&1 \
    || fail "O Docker não está rodando. Abra o Docker Desktop (ou 'sudo service docker start') e tente de novo."
command -v curl > /dev/null 2>&1 \
    || fail "curl não encontrado. Instale com 'sudo apt install curl'."

case "$PWD" in
    /mnt/[a-z]/*)
        echo "AVISO: o projeto está no disco do Windows ($PWD). No WSL o Docker fica bem mais lento assim;"
        echo "       clone dentro do Linux (ex.: ~/projetos) para builds e páginas rápidas."
        ;;
esac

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
stack_running() { [ -n "$(docker compose ps --status running -q app 2> /dev/null)" ]; }
app_answers() { curl -fsS "$URL/up" > /dev/null 2>&1; }

up() {
    # Se a stack deste projeto já está no ar, as portas são dela; senão precisam estar livres.
    if ! stack_running; then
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
        if app_answers; then
            echo
            echo "Pronto: $URL"
            echo "Login:  Matheus / 123   (ou demo@meusgastos.test / password)"
            echo "E-mails: http://localhost:$MAILPIT_PORT"
            echo "Parar:  ./dev.sh down    (apagar o banco e recomeçar: ./dev.sh reset)"
            return 0
        fi
        sleep 2
    done

    docker compose logs --tail=80 app >&2
    fail "O app não respondeu em $URL/up. Veja os logs acima."
}

# Validação de 1 comando: garante a stack de pé e roda a suíte e2e do CI contra ela;
# e2e/validate.mjs instala o Playwright na 1ª vez e grava validacao/<data>/.
validate() {
    local -a options=()
    case "$*" in
        "") ;;
        video) options+=(--video) ;;
        *) fail "Use: ./dev.sh validate [video]" ;;
    esac
    command -v node > /dev/null 2>&1 \
        || fail "Node.js não encontrado (a validação usa o Playwright). Instale o Node 20+ (ex.: nvm install --lts)."
    app_answers || up
    node e2e/validate.mjs --base-url "$URL" ${options[@]+"${options[@]}"}
}

case "$ACTION" in
    up)
        up
        ;;
    validate)
        validate "$@"
        ;;
    down)
        docker compose down
        echo "Stack parada. O banco foi mantido; ./dev.sh sobe de novo."
        ;;
    reset)
        if [ "${1:-}" != "-y" ] && [ "${1:-}" != "--yes" ]; then
            printf 'Isso APAGA o banco local do Meus Gastos (volume do PostgreSQL) e recria os dados de exemplo. Continuar? [s/N] '
            read -r answer || answer=""
            case "$answer" in s | S | sim | SIM) ;; *) echo "Nada foi apagado."; exit 0 ;; esac
        fi
        docker compose down -v --remove-orphans
        up
        ;;
    logs)
        docker compose logs -f --tail=100 "$@"
        ;;
    status)
        docker compose ps
        if app_answers; then
            echo "App respondendo em $URL"
        else
            echo "App não está respondendo em $URL (./dev.sh para subir)."
            exit 1
        fi
        ;;
esac
