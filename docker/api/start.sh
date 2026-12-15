#!/bin/sh
# Runs php-fpm, nginx and the queue worker side by side (the job supervisord
# did in the old webdevops image). If php-fpm or nginx exits, the container
# exits so Docker's restart policy can bring it back.

php-fpm -F &
fpm=$!
nginx -g 'daemon off;' &
web=$!

# The queue worker runs grade imports in the background. It shares this
# container's storage (the students' JSON files) and file cache (the locks
# that keep an import and a grade reset from writing the same student at
# once), which a worker in another container would not see. It runs as
# www-data like php-fpm, so the files and logs it writes stay writable for
# the API. --timeout=0 is only the default for jobs that set none: a grade
# import sets its own 30-minute timeout. --max-time restarts the worker hourly
# (after the job in hand) to free memory; the loop brings it back after that
# or after a crash.
(
    while true; do
        su -s /bin/sh -c 'php /app/artisan queue:work --tries=1 --timeout=0 --sleep=3 --max-time=3600' www-data
        sleep 2
    done
) &
worker=$!

trap 'kill -QUIT $fpm $web 2>/dev/null; kill $worker 2>/dev/null' TERM INT QUIT

# The worker loop never ends on its own, so this returns when php-fpm or
# nginx stops.
wait -n
status=$?
kill -QUIT $fpm $web 2>/dev/null
kill $worker 2>/dev/null
wait
exit $status
