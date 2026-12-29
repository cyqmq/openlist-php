#!/usr/bin/env sh
# Start the standalone S3 server port (config.json s3.enable must be true).
# Usage: ./start-s3.sh [port] [host]
set -e
cd "$(dirname "$0")"
PORT="${1:-5246}"
HOST="${2:-0.0.0.0}"
exec php -S "${HOST}:${PORT}" -t public public/s3.php
