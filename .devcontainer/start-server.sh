#!/usr/bin/env bash
set -euo pipefail

PORT="${WEBPORT:-8080}"
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if pgrep -f "php.*0\.0\.0\.0:${PORT}" >/dev/null 2>&1; then
  echo "Hız Testi sunucusu zaten ${PORT} portunda çalışıyor / Speedtest server already running on port ${PORT}."
  exit 0
fi

echo "Hız Testi sunucusu başlatılıyor (Port: ${PORT})..."
nohup env PHP_CLI_SERVER_WORKERS=12 php \
  -d xdebug.mode=off \
  -d post_max_size=128M \
  -d upload_max_filesize=128M \
  -d memory_limit=256M \
  -d max_execution_time=0 \
  -d output_buffering=Off \
  -d zlib.output_compression=Off \
  -S "0.0.0.0:${PORT}" \
  -t "${ROOT_DIR}" \
  >/tmp/speedtest-server.log 2>&1 &

sleep 1
echo "Hazır! http://localhost:${PORT} adresinden erişebilirsiniz."
