#!/usr/bin/env bash
# Migrasi skema + data seed JejakDana ke Supabase.
#
# Prasyarat: isi kredensial di apps/api/.env.supabase (JANGAN commit file itu).
# Ambil nilainya dari Supabase Dashboard -> Connect -> Connection string (Session pooler
# atau Direct). Password database tidak boleh dikirim lewat chat.
#
# Pemakaian:
#   bash scripts/migrate-to-supabase.sh check     # uji koneksi + prasyarat, tidak mengubah apa pun
#   bash scripts/migrate-to-supabase.sh migrate   # jalankan migrasi Laravel
#   bash scripts/migrate-to-supabase.sh seed      # isi data wilayah/coverage/hari libur
#   bash scripts/migrate-to-supabase.sh verify    # cocokkan jumlah baris vs lokal
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && (pwd -W 2>/dev/null || pwd))"
ENV_FILE="${SUPABASE_ENV_FILE:-$ROOT/apps/api/.env.supabase}"
COMPOSE=(docker compose -f "$ROOT/docker-compose.yml")

if [[ ! -f "$ENV_FILE" ]]; then
  echo "GAGAL: $ENV_FILE belum ada. Salin dari .env.supabase.example lalu isi." >&2
  exit 1
fi

# only export the DB_* / SUPABASE_* keys; nothing else from the file
set -a
# shellcheck disable=SC1090
source <(grep -E '^(DB_|SUPABASE_)' "$ENV_FILE")
set +a

for key in DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD; do
  if [[ -z "${!key:-}" ]]; then
    echo "GAGAL: $key kosong di $ENV_FILE" >&2
    exit 1
  fi
done

run_artisan() {
  "${COMPOSE[@]}" run --rm --no-deps \
    -e DB_CONNECTION=pgsql \
    -e DB_HOST="$DB_HOST" \
    -e DB_PORT="$DB_PORT" \
    -e DB_DATABASE="$DB_DATABASE" \
    -e DB_USERNAME="$DB_USERNAME" \
    -e DB_PASSWORD="$DB_PASSWORD" \
    -e DB_SSLMODE="${DB_SSLMODE:-require}" \
    -e APP_ENV=production \
    api php artisan "$@"
}

sql() {
  "${COMPOSE[@]}" exec -T -e PGPASSWORD="$DB_PASSWORD" postgres \
    psql "host=$DB_HOST port=$DB_PORT dbname=$DB_DATABASE user=$DB_USERNAME sslmode=${DB_SSLMODE:-require}" \
    -v ON_ERROR_STOP=1 -Atc "$1"
}

case "${1:-}" in
  check)
    echo "== target =="
    echo "host=$DB_HOST port=$DB_PORT db=$DB_DATABASE user=$DB_USERNAME"
    echo "== koneksi =="
    sql "select current_database()||' | '||version();"
    echo "== ekstensi tersedia =="
    sql "select name||' '||default_version||' installed='||coalesce(installed_version,'no') from pg_available_extensions where name in ('postgis','pg_trgm','pgcrypto') order by name;"
    echo "== objek public yang sudah ada (harus kosong untuk project bersih) =="
    sql "select count(*)||' tabel' from information_schema.tables where table_schema='public' and table_type='BASE TABLE';"
    ;;
  migrate)
    echo "Menjalankan migrasi Laravel ke Supabase..."
    run_artisan migrate --force
    ;;
  seed)
    echo "Mengisi seluruh data referensi (idempotent seeders)..."
    run_artisan db:seed --force
    ;;
  verify)
    echo "== Supabase =="
    sql "select 'wilayah='||(select count(*) from wilayah)
             ||' coverage_registry='||(select count(*) from coverage_registry)
             ||' hari_libur='||(select count(*) from hari_libur)
             ||' sumber_dana='||(select count(*) from sumber_dana);"
    echo "== lokal =="
    "${COMPOSE[@]}" exec -T postgres psql -U jejakdana -d jejakdana -Atc \
      "select 'wilayah='||(select count(*) from wilayah)
              ||' coverage_registry='||(select count(*) from coverage_registry)
              ||' hari_libur='||(select count(*) from hari_libur)
              ||' sumber_dana='||(select count(*) from sumber_dana);"
    ;;
  *)
    echo "Pakai: check | migrate | seed | verify" >&2
    exit 2
    ;;
esac
