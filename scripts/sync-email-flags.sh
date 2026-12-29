#!/bin/bash
# Run every five minutes from a root-owned copy on the shared production host.
set -euo pipefail
exec 9>/run/lock/alert-email-flags.lock
flock -n 9 || exit 0
run_app() {
    local owner=$1 version=$2 path=$3
    shift 3
    (cd "$path" && runuser -u "$owner" -- "/opt/cpanel/ea-php$version/root/usr/bin/php" artisan "$@" --no-ansi --no-interaction)
}
snapshot=$(run_app ugn 84 /home/ugn/api.alert.az email:sync-flags --export)
test -n "$snapshot"
rc=0
run_app ugn 84 /home/ugn/api.satis.az email:import-flags <<< "$snapshot" || rc=1
run_app ugn 84 /home/ugn/api.wallet.az email:import-flags <<< "$snapshot" || rc=1
run_app websiteca 83 /home/websiteca/api.websiteca.com email:import-flags <<< "$snapshot" || rc=1
exit "$rc"
