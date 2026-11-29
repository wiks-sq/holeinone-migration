#!/usr/bin/env bash
# Stop a local site started with dev/up.sh. With --wipe, also delete its files
# and database.
#   dev/down.sh [--wipe]          the original dev site
#   dev/down.sh <name> [--wipe]   the site <name>
set -euo pipefail
cd "$(dirname "$0")"
NAME=dev PROJECT=holemi-dev WIPE=""
for a in "$@"; do
	case $a in
		--wipe) WIPE=1 ;;
		*) NAME=$a PROJECT=holemi-dev-$a ;;
	esac
done
export DEV_PORT=$(cat ".sites/$NAME.port" 2>/dev/null || echo 8080)
if [ -n "$WIPE" ]; then
	docker compose -p "$PROJECT" -f docker-compose.yml down -v
	rm -f ".sites/$NAME.port" ".sites/$NAME.extra"
else
	docker compose -p "$PROJECT" -f docker-compose.yml down
fi
