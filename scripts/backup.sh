#!/usr/bin/env bash
# Backups for the Nova stack. Run from the repo root (Git Bash on Windows, bash on Linux).
#
#   bash scripts/backup.sh now [label]                       back up now (label default: manual)
#   bash scripts/backup.sh list                              backups, newest first
#   bash scripts/backup.sh status                            last result (JSON)
#   bash scripts/backup.sh verify [NAME] [--identity FILE]   checksums + test restore (newest by default)
#   bash scripts/backup.sh restore NAME [--identity FILE] [--migrate-url] [--yes]
#   bash scripts/backup.sh logs                              scheduler log
#
# Nightly backups run by themselves (the "backup" service). Encrypted backups need the private key file
# (--identity) only to verify content or restore; the server never stores it.
# Production: put COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml in .env so this script (and every
# docker compose command) uses the production override.
set -euo pipefail
export MSYS_NO_PATHCONV=1 # Git Bash: keep /backups etc. as container paths
cd "$(dirname "$0")/.."

dc() { docker compose "$@"; }
say() { printf '\033[1m==> %s\033[0m\n' "$*"; }
fail() { printf '\033[31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }
usage() { sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

running() { [[ -n "$(dc ps -q --status running backup 2>/dev/null)" ]]; }

# nova-backup in the scheduler container if it runs, else in a one-off container.
nb() {
	if running; then
		dc exec -T backup nova-backup "$@"
	else
		dc run --rm --no-deps -T backup nova-backup "$@" 2> >(grep -v '^ *Container ' >&2)
	fi
}

flush_caches() { # object cache (Redis DB 0) and page cache (DB 1); every DB must answer OK
	dc exec -T redis sh -c 'rc=0; for n in 0 1; do r=$(redis-cli -a "$REDIS_PASSWORD" --no-auth-warning -n "$n" FLUSHDB 2>&1);
		[ "$r" = OK ] || { echo "redis DB $n: $r" >&2; rc=1; }; done; exit $rc' ||
		echo "WARN: could not clear the Redis caches; run: docker compose restart redis" >&2
}

start_web() {
	flush_caches
	dc start wordpress >/dev/null
}

restore_into() { # set [key-file] -> exit code of nova-backup restore (3 = nothing was changed)
	if [[ -n ${2:-} ]]; then
		dc run --rm --no-deps -T backup-restore nova-backup restore "$1" --identity-stdin < "$2"
	else
		dc run --rm --no-deps -T backup-restore nova-backup restore "$1"
	fi
}

cmd_restore() {
	local name="" identity="" yes=0 migrate=0 answer safety rc=0 rb=0 info wp_url siteurl
	while (($#)); do
		case $1 in
			--identity) identity=${2:-}; shift ;;
			--yes) yes=1 ;;
			--migrate-url) migrate=1 ;;
			-*) fail "unknown option $1" ;;
			*) name=$1 ;;
		esac
		shift
	done
	[[ -n $name ]] || usage 1
	if [[ -n $identity ]]; then [[ -r $identity ]] || fail "cannot read key file $identity"; fi
	nb list --names | grep -qxF -- "$name" || fail "no backup named $name (see: bash scripts/backup.sh list)"
	if [[ -z $identity && $(nb list | awk -v n="$name" '$1 == n { print $4 }') == yes ]]; then
		fail "backup $name is encrypted: add --identity <private key file>"
	fi

	echo "This REPLACES the database and wp-content (uploads, plugins) with backup $name."
	echo "A safety backup labelled pre-restore is taken first, so this can be undone."
	if ((!yes)); then
		read -r -p "Type the backup name to continue: " answer
		[[ $answer == "$name" ]] || fail "cancelled"
	fi

	# Stop the web first: nothing (form messages, edits) can arrive after the safety backup and get lost.
	say "stopping the web container"
	dc stop wordpress >/dev/null

	say "safety backup of the current site"
	if ! safety=$(nb run --label pre-restore --no-prune) || [[ -z $safety ]]; then
		dc start wordpress >/dev/null
		fail "the safety backup failed; nothing was changed and the site is back up"
	fi

	say "restoring $name"
	restore_into "$name" "$identity" || rc=$?
	if ((rc == 3)); then
		dc start wordpress >/dev/null
		fail "the restore stopped before changing anything (see above); the site is back up"
	fi
	if ((rc != 0)); then
		say "restore failed (exit $rc): putting back $safety"
		restore_into "$safety" "$identity" || rb=$?
		if ((rb != 0)); then
			fail "putting back $safety failed too, so the web container stays stopped. Fix the cause above, then: bash scripts/backup.sh restore $safety --yes"
		fi
		start_web
		fail "restore of $name failed; the site is back to how it was ($safety)"
	fi

	say "clearing caches and starting the web container"
	start_web

	info=$(dc run --rm -T wpcli sh -c 'printf "%s\n" "$WP_URL"; wp option get siteurl; wp core is-installed && echo installed' 2>/dev/null | tr -d '\r')
	wp_url=$(sed -n 1p <<<"$info")
	siteurl=$(sed -n 2p <<<"$info")
	[[ $(sed -n 3p <<<"$info") == installed ]] || fail "WordPress does not load after the restore. Undo with: bash scripts/backup.sh restore $safety --yes"

	if [[ -n $wp_url && -n $siteurl && ${wp_url%/} != "${siteurl%/}" ]]; then
		if ((migrate)); then
			say "changing URLs $siteurl -> $wp_url"
			dc run --rm -T wpcli wp search-replace "${siteurl%/}" "${wp_url%/}" --all-tables --skip-columns=guid --report-changed-only
			flush_caches
		else
			echo
			echo "Note: this backup comes from $siteurl but WP_URL is $wp_url."
			echo "Move it to this address with: bash scripts/backup.sh restore $name --migrate-url --yes"
			echo "or: docker compose run --rm wpcli wp search-replace '${siteurl%/}' '${wp_url%/}' --all-tables --skip-columns=guid"
		fi
	fi
	echo
	say "restored $name. Undo with: bash scripts/backup.sh restore $safety"
}

cmd=${1:-help}
(($#)) && shift
case $cmd in
	now) nb run --label "${1:-manual}" ;;
	list) nb list ;;
	status) nb status ;;
	logs) dc logs --tail "${1:-100}" backup ;;
	verify)
		args=() identity=""
		while (($#)); do
			case $1 in
				--identity) identity=${2:-}; shift ;;
				-*) fail "unknown option $1" ;;
				*) args+=("$1") ;;
			esac
			shift
		done
		if [[ -n $identity ]]; then
			[[ -r $identity ]] || fail "cannot read key file $identity"
			nb verify "${args[@]}" --identity-stdin < "$identity"
		else
			nb verify "${args[@]}"
		fi
		;;
	restore) cmd_restore "$@" ;;
	help | -h | --help) usage ;;
	*) usage 1 ;;
esac
