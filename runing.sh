#!/usr/bin/env bash
set -Eeuo pipefail

# Prevent Git Bash / MSYS2 from mangling Linux container paths (e.g. /var/www/html)
if [[ "${OSTYPE:-}" == msys* || "${OSTYPE:-}" == cygwin* ]]; then
    export MSYS_NO_PATHCONV=1
fi

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"

LOG_DIR="$ROOT_DIR/storage/logs"
RUN_LOG="$LOG_DIR/runing.log"
mkdir -p "$LOG_DIR"

COMPOSE_FILE="docker-compose.yml"
MODE="${1:-start}"
DO_SEED=0
FOLLOW_LOGS=1

# Parse options:
# Usage:
#   ./runing.sh            -> Build, migrate, verify health, lalu tampilkan live logs
#   ./runing.sh start      -> Sama seperti default
#   ./runing.sh --seed     -> Jalankan seeder setelah migrate
#   ./runing.sh --no-logs  -> Build & run tanpa menahan terminal di live log
#   ./runing.sh prod       -> Gunakan docker-compose.prod.yml
#   ./runing.sh logs       -> Langsung buka live logs Laravel + Docker containers
#   ./runing.sh stop       -> Hentikan seluruh container
#   ./runing.sh status     -> Cek status container & health endpoint
for arg in "$@"; do
    case "$arg" in
        prod)
            COMPOSE_FILE="docker-compose.prod.yml"
            MODE="start"
            ;;
        logs|stop|down|status|restart)
            MODE="$arg"
            ;;
        --seed|seed)
            DO_SEED=1
            MODE="start"
            ;;
        --no-logs)
            FOLLOW_LOGS=0
            ;;
        start|up)
            MODE="start"
            ;;
        -h|--help)
            echo "Penggunaan: ./runing.sh [start|prod|logs|stop|status] [--seed] [--no-logs]"
            exit 0
            ;;
    esac
done

compose() {
    docker compose -f "$COMPOSE_FILE" "$@"
}

log() {
    local ts
    ts="$(date '+%Y-%m-%d %H:%M:%S')"
    echo "[$ts] $*" | tee -a "$RUN_LOG"
}

load_env_var() {
    local key="$1"
    local default_val="$2"
    if [[ -f "$ROOT_DIR/.env" ]]; then
        local val
        val="$(grep -E "^${key}=" "$ROOT_DIR/.env" | tail -n 1 | cut -d '=' -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//')"
        if [[ -n "$val" ]]; then
            echo "$val"
            return
        fi
    fi
    echo "$default_val"
}

APP_PORT="$(load_env_var APP_PORT 8008)"
if [[ "$COMPOSE_FILE" == "docker-compose.prod.yml" && "$APP_PORT" == "8008" ]]; then
    APP_PORT="$(load_env_var APP_PORT 80)"
fi

stream_logs() {
    log "Menampilkan live logs (Laravel + Container app/nginx/queue-worker/scheduler). Tekan Ctrl+C untuk keluar dari log..."
    echo "=== Log file runner tersimpan di: $RUN_LOG ==="
    if compose ps --status running --services | grep -q '^app$'; then
        (
            compose exec -T app sh -c 'tail -n 50 -f /var/www/html/storage/logs/laravel*.log 2>/dev/null' | sed 's/^/[LARAVEL] /'
        ) &
        local laravel_tail_pid=$!
        trap 'kill "$laravel_tail_pid" 2>/dev/null || true' EXIT INT TERM
    fi
    compose logs -f --tail=80 app nginx queue-worker scheduler
}

case "$MODE" in
    stop|down)
        log "Menghentikan seluruh service ($COMPOSE_FILE)..."
        compose down 2>&1 | tee -a "$RUN_LOG"
        log "Semua container berhasil dihentikan."
        exit 0
        ;;
    status)
        compose ps
        echo ""
        if command -v curl >/dev/null 2>&1; then
            echo "Health Check (http://localhost:${APP_PORT}/api/v1/health):"
            curl -fsS "http://localhost:${APP_PORT}/api/v1/health" || echo "Endpoint health belum merespons."
            echo ""
        fi
        exit 0
        ;;
    logs)
        stream_logs
        exit 0
        ;;
    restart)
        log "Merestart seluruh container ($COMPOSE_FILE)..."
        compose restart 2>&1 | tee -a "$RUN_LOG"
        stream_logs
        exit 0
        ;;
esac

log "========================================================="
log "Memulai Build & Run Aplikasi POS SaaS ($COMPOSE_FILE)"
log "========================================================="

# 1. Pastikan .env tersedia
if [[ ! -f "$ROOT_DIR/.env" && -f "$ROOT_DIR/.env.example" ]]; then
    cp "$ROOT_DIR/.env.example" "$ROOT_DIR/.env"
    log "[1/6] File .env dibuat dari .env.example."
else
    log "[1/6] File .env sudah tersedia."
fi

# 2. Build Frontend Assets (Vite + TypeScript)
if command -v npm >/dev/null 2>&1; then
    log "[2/6] Membangun frontend assets (npm run build)..."
    if [[ ! -d "$ROOT_DIR/node_modules" ]]; then
        npm install 2>&1 | tee -a "$RUN_LOG"
    fi
    npm run build 2>&1 | tee -a "$RUN_LOG"
else
    log "[2/6] Peringatan: npm tidak ditemukan di host, lewati build frontend lokal."
fi

# 3. Build & jalankan container Docker
# Hapus symlink public/storage lama sebelum build agar Docker Desktop BuildKit tidak error
if [[ -L "$ROOT_DIR/public/storage" ]]; then
    rm -f "$ROOT_DIR/public/storage" || true
fi

log "[3/6] Build image Docker & menjalankan container..."
compose up -d --build 2>&1 | tee -a "$RUN_LOG"

# 4. Tunggu database & app siap
log "[4/6] Menunggu PostgreSQL & container app siap..."
for i in $(seq 1 30); do
    if compose exec -T postgres pg_isready -U "$(load_env_var DB_USERNAME pos_user)" -d "$(load_env_var DB_DATABASE pos_saas)" >/dev/null 2>&1 \
        && compose exec -T app php -v >/dev/null 2>&1; then
        break
    fi
    sleep 2
    if [[ "$i" -eq 30 ]]; then
        log "ERROR: PostgreSQL atau container app tidak kunjung siap setelah 60 detik."
        compose logs --tail=50 postgres app | tee -a "$RUN_LOG"
        exit 1
    fi
done

# 5. Setup Laravel (vendor, APP_KEY, storage:link, migrate, optional seed, optimize)
log "[5/6] Menjalankan migrasi database & sinkronisasi Laravel..."
if [[ ! -d "$ROOT_DIR/vendor" ]]; then
    compose exec -T app composer install --no-interaction --prefer-dist 2>&1 | tee -a "$RUN_LOG"
fi

APP_KEY_VAL="$(load_env_var APP_KEY "")"
if [[ -z "$APP_KEY_VAL" ]]; then
    compose exec -T app php artisan key:generate --force 2>&1 | tee -a "$RUN_LOG"
fi

compose exec -T app php artisan storage:link --relative >/dev/null 2>&1 || true
compose exec -T app php artisan migrate --force 2>&1 | tee -a "$RUN_LOG"

if [[ "$DO_SEED" -eq 1 ]]; then
    log "Menjalankan database seeder..."
    compose exec -T app php artisan db:seed --force 2>&1 | tee -a "$RUN_LOG"
fi

compose exec -T app php artisan optimize:clear 2>&1 | tee -a "$RUN_LOG"
if [[ "$COMPOSE_FILE" == "docker-compose.prod.yml" ]]; then
    compose exec -T app php artisan optimize 2>&1 | tee -a "$RUN_LOG"
fi

compose exec -T app php artisan pos:audit 2>&1 | tee -a "$RUN_LOG"

# 6. Verifikasi Health Endpoint
log "[6/6] Memverifikasi endpoint http://localhost:${APP_PORT}/api/v1/health ..."
if command -v curl >/dev/null 2>&1; then
    for i in $(seq 1 15); do
        if HEALTH_OUT="$(curl -fsS "http://localhost:${APP_PORT}/api/v1/health" 2>/dev/null)"; then
            log "Health check OK: $HEALTH_OUT"
            break
        fi
        sleep 2
    done
fi

log "Aplikasi aktif di: http://localhost:${APP_PORT}"
log "Log proses tersimpan di: $RUN_LOG"

if [[ "$FOLLOW_LOGS" -eq 1 ]]; then
    stream_logs
fi
