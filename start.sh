#!/usr/bin/env sh
# Start the OpenList PHP port with PHP's built-in web server.
# Usage: ./start.sh [port] [host]
set -e
cd "$(dirname "$0")"
PORT="${1:-5244}"
HOST="${2:-0.0.0.0}"
exec php -S "${HOST}:${PORT}" -t public public/index.php
