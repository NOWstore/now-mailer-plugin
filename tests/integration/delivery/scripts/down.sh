#!/usr/bin/env bash
# Stop the stack. Default keeps .work (core copies + captures); --destroy also
# removes volumes and .work so the next prepare.sh is a cold rebuild.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
if [ "${1:-}" = "--destroy" ]; then
	dc down -v --remove-orphans
	rm -rf "${WORK_DIR}"
else
	dc down --remove-orphans
fi
