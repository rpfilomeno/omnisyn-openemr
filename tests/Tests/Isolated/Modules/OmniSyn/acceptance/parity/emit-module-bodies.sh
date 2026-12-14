#!/bin/sh
# Builds the module's validate body for every class P and G reference scenario and prints it as JSON on stdout.
# PHP runs in a throwaway openemr/openemr container: the module and the test Support classes are copied in, vendor is
# the image's own. Nothing is written to the worktree, no database or network is used, no secret is passed in.
# Usage: emit-module-bodies.sh [service-date]
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../../../../../../.." && pwd)
DATE=${1:-2026-11-27}
exec sudo docker run --rm --network none -v "$ROOT":/src:ro openemr/openemr:latest sh -c '
set -e
W=/tmp/w
mkdir -p "$W/interface/modules/custom_modules" "$W/tests/Tests/Isolated/Modules"
cp -r /src/interface/modules/custom_modules/oe-module-omnisyn "$W/interface/modules/custom_modules/"
cp -r /src/tests/Tests/Isolated/Modules/OmniSyn "$W/tests/Tests/Isolated/Modules/"
ln -s /var/www/localhost/htdocs/openemr/vendor "$W/vendor"
php "$W/tests/Tests/Isolated/Modules/OmniSyn/acceptance/parity/emit-module-bodies.php" "$1"
' emit "$DATE"
