#!/usr/bin/env bash
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/.." && pwd)"
files=(class-evg-roles.php class-evg-training-calendars.php class-evg-events-sync.php class-evg-event-writes.php class-evg-event-reservations.php class-evg-app-push.php class-evg-event-chat.php class-evg-event-participation.php)
remote_dir="$(ssh -o BatchMode=yes tvm-live 'mktemp -d /tmp/evg-rsvp-tests.XXXXXXXX')"
[[ "$remote_dir" =~ ^/tmp/evg-rsvp-tests\.[A-Za-z0-9]+$ ]] || exit 2
cleanup() { ssh -o BatchMode=yes tvm-live "rm -f '$remote_dir'/*.php; rmdir '$remote_dir'" >/dev/null 2>&1 || true; }
trap cleanup EXIT
scp -q "${files[@]/#/$repo_dir/includes/}" "$repo_dir/tests/event-participation-staging.php" "tvm-live:$remote_dir/"
ssh -o BatchMode=yes tvm-live "cd public_html/test && php83 ~/bin/wp --skip-plugins --skip-themes eval-file '$remote_dir/event-participation-staging.php' '$remote_dir'"
