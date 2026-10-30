#!/bin/bash
# Start this app's queue worker if it is not already running.
#
# The guard used to be `pgrep -f "queue:work"`, which matches ANY account's
# worker on this shared box. Once ureb.com's worker started on 2026-09-07 the
# guard was permanently true, so when this app's own worker died on 09-13 cron
# never restarted it and 62,000 jobs piled up unnoticed.
#
# The pattern is now scoped to this app's directory, so only our own worker
# counts. Nothing is dispatched here today (see routes/console.php), so this
# should find nothing to do - it exists for when that changes.
APP_DIR=/home/ugn/api.alert.az

pgrep -f "$APP_DIR.*queue:work" > /dev/null || (
  cd "$APP_DIR" && /usr/local/bin/ea-php82 artisan queue:work \
    --sleep=3 --tries=3 --max-time=3600 \
    >> "$APP_DIR/storage/logs/queue.log" 2>&1 &
)
