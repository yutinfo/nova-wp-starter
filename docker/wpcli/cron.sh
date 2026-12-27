#!/bin/sh
# WordPress scheduled tasks, run on a timer instead of by visitors.
# With the page cache most visits never reach WordPress, so "run cron on page load" would fire late or never.
INTERVAL="${NOVA_CRON_INTERVAL:-300}"

while :; do
	if wp core is-installed --path=/var/www/html 2>/dev/null; then
		# One task that fails must not stop the others or the loop; its error is in the container log.
		wp cron event run --due-now --path=/var/www/html --quiet || echo "nova-cron: a scheduled task failed (see above)" >&2
	fi
	sleep "$INTERVAL" &
	wait $!
done
