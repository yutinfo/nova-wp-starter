#!/usr/bin/env bash
# nova-backup: database + wp-content backups for the Nova WordPress stack.
#
#   nova-backup schedule                       run forever, one backup a day at BACKUP_TIME (default command)
#   nova-backup run [--label NAME] [--no-prune] take one backup now; prints its name
#   nova-backup verify [SET] [--identity-stdin] checksums + test import into a throwaway database
#   nova-backup list [--names]                 list backup sets, newest first
#   nova-backup status                         last result as JSON
#   nova-backup health                         exit 0 when the last backup succeeded within 36 hours
#   nova-backup restore SET [--identity-stdin] replace the database and wp-content with SET
#                                              (backup-restore service only; use scripts/backup.sh restore)
#                                              exit 3 = failed before anything was changed
# Every command that touches backups takes one lock on the shared work volume, so the scheduler,
# one-off runs and a restore never overlap (a second one waits up to LOCK_WAIT seconds).
#
# A backup set is a folder in BACKUP_DIR named YYYYmmdd-HHMMSS[-label]:
#   db.sql.gz      mariadb-dump of the WordPress database (one consistent transaction)
#   files.tar.gz   wp-content (uploads, plugins, languages, drop-ins) + .htaccess
#   manifest.json  what, when, sizes, restore-test result
#   SHA256SUMS     checksums of the files above
# With BACKUP_AGE_RECIPIENTS set, db and files are encrypted (*.age): only the private key can read them,
# and the server never needs that key. Plaintext only exists in WORK_DIR while a command runs; a run that
# was killed leaves it there until the next command takes the lock and clears WORK_DIR.
set -Eeuo pipefail
shopt -s inherit_errexit
umask 077

readonly WP_ROOT=${WP_ROOT:-/var/www/html}
readonly BACKUP_DIR=${BACKUP_DIR:-/backups}
readonly WORK_DIR=${WORK_DIR:-/work}
readonly STATUS_FILE=${STATUS_FILE:-/status/status.json}
# On the shared work volume: one lock for every container (scheduler, one-off runs, restore).
readonly LOCK_FILE=${WORK_DIR}/.lock
readonly LOCK_WAIT=${LOCK_WAIT:-3600}
readonly DB_CNF=/run/nova-backup.my.cnf
readonly ERR_FILE=/run/nova-backup.error
readonly AGE_KEY=/run/nova-backup.age-key
readonly VERIFY_RUN=/run/mysqld
readonly VERIFY_SOCK=/run/mysqld/nova-verify.sock
readonly VERIFY_PID=/run/mysqld/nova-verify.pid
readonly VERIFY_DATA=${WORK_DIR}/.verify-db
readonly AUTO_RE='^[0-9]{8}-[0-9]{6}$'
readonly SET_RE='^[0-9]{8}-[0-9]{6}(-[a-z0-9][a-z0-9-]{0,31})?$'
readonly LABEL_RE='^[a-z0-9][a-z0-9-]{0,31}$'
readonly AGE_RECIPIENT_RE='^age1[qpzry9x8gf2tvdw0s3jn54khce6mua7l]{58}$'

DB_HOST=${DB_HOST:-db}
TABLE_PREFIX=${TABLE_PREFIX:-wp_}
BACKUP_TIME=${BACKUP_TIME:-03:00}
BACKUP_VERIFY=${BACKUP_VERIFY:-1}
BACKUP_KEEP_DAILY=${BACKUP_KEEP_DAILY:-7}
BACKUP_KEEP_WEEKLY=${BACKUP_KEEP_WEEKLY:-4}
BACKUP_KEEP_MONTHLY=${BACKUP_KEEP_MONTHLY:-6}
BACKUP_KEEP_MANUAL_DAYS=${BACKUP_KEEP_MANUAL_DAYS:-30}
BACKUP_MIN_FREE_MB=${BACKUP_MIN_FREE_MB:-500}
BACKUP_AGE_RECIPIENTS=${BACKUP_AGE_RECIPIENTS:-}
BACKUP_RCLONE_REMOTE=${BACKUP_RCLONE_REMOTE:-}
BACKUP_REMOTE_KEEP_DAYS=${BACKUP_REMOTE_KEEP_DAYS:-0}
STALE_AFTER=$((36 * 3600))
FIRST_BACKUP_DELAY=300 # seconds a site that was never backed up gets to finish scripts/setup.sh

# Paths (relative to wp-content) that are never backed up and never deleted by a restore.
# themes/nova and plugins/nova-core come from git (bind-mounted into the web container).
readonly SKIP=(themes/nova plugins/nova-core cache upgrade upgrade-temp-backup updraft ewww wflogs
	uploads/wpcf7_uploads debug.log)

DIE_CODE=1 # restore sets 3 while nothing has been changed yet, so the wrapper knows a rollback is not needed

log() { printf '%s nova-backup: %s\n' "$(date '+%F %T %Z')" "$*" >&2; }
die() { log "ERROR: $*"; printf '%s' "$*" > "$ERR_FILE" 2>/dev/null || true; exit "$DIE_CODE"; }
step() { log "$*"; printf '%s failed' "$*" > "$ERR_FILE" 2>/dev/null || true; }
now() { date +%s; }

is_uint() { [[ $1 =~ ^[0-9]+$ ]]; }

check_config() {
	local v
	for v in BACKUP_KEEP_DAILY BACKUP_KEEP_WEEKLY BACKUP_KEEP_MONTHLY BACKUP_KEEP_MANUAL_DAYS \
		BACKUP_MIN_FREE_MB BACKUP_REMOTE_KEEP_DAYS BACKUP_VERIFY; do
		is_uint "${!v}" || die "$v must be a whole number (got '${!v}')"
		printf -v "$v" '%d' "$((10#${!v}))" # "030" is 30, not octal 24
	done
	((BACKUP_KEEP_DAILY >= 1)) || die "BACKUP_KEEP_DAILY must be at least 1"
	((BACKUP_KEEP_MANUAL_DAYS >= 1)) || die "BACKUP_KEEP_MANUAL_DAYS must be at least 1"
	[[ $BACKUP_TIME =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || die "BACKUP_TIME must be HH:MM (got '$BACKUP_TIME')"
	[[ $TABLE_PREFIX =~ ^[A-Za-z0-9_]{1,32}$ ]] || die "TABLE_PREFIX has unexpected characters"
	AGE_ARGS=()
	local r
	for r in ${BACKUP_AGE_RECIPIENTS//,/ }; do
		[[ $r =~ $AGE_RECIPIENT_RE ]] || die "BACKUP_AGE_RECIPIENTS: '$r' is not an age public key (age1...)"
		AGE_ARGS+=(-r "$r")
	done
}

# Delete only inside our own directories, never a bare root or a path with "..".
safe_rm() {
	local p=$1
	[[ $p != *..* ]] || die "refusing to delete $p"
	case $p in
		"$WORK_DIR"/?* | "$BACKUP_DIR"/?* | "$WP_ROOT"/.nova-restore) rm -rf -- "$p" ;;
		*) die "refusing to delete $p" ;;
	esac
}

# Take the shared lock (waits up to LOCK_WAIT seconds), then clear what a killed run left in the work
# volume: with the lock held nothing else can be using it, and it may hold plaintext of encrypted backups.
lock() {
	local f
	exec 9>"$LOCK_FILE"
	if ! flock -n 9; then
		log "another backup or restore is running: waiting up to $((LOCK_WAIT / 60)) minutes"
		flock -w "$LOCK_WAIT" 9 || die "another backup or restore is still running"
	fi
	for f in "$WORK_DIR"/* "$WORK_DIR"/.verify-db; do
		[[ -e $f ]] || continue
		log "removing leftover $f"
		safe_rm "$f"
	done
	if [[ -w $BACKUP_DIR ]]; then
		for f in "$BACKUP_DIR"/.incoming-*; do
			[[ -d $f ]] && safe_rm "$f"
		done
	fi
	return 0
}

write_db_cnf() {
	: "${DB_NAME:?DB_NAME is not set}" "${DB_USER:?DB_USER is not set}" "${DB_PASSWORD:?DB_PASSWORD is not set}"
	local pw=${DB_PASSWORD//\\/\\\\} user=${DB_USER//\\/\\\\}
	pw=${pw//\"/\\\"}
	user=${user//\"/\\\"}
	# Password in a 0600 file in tmpfs, not on the command line (visible in ps).
	printf '[client]\nhost=%s\nuser="%s"\npassword="%s"\n' "$DB_HOST" "$user" "$pw" > "${1:-$DB_CNF}"
}

# True once WordPress is installed in the database (its options table exists); false also while the
# database cannot be reached. Own credentials file: a backup may be reading the shared one.
site_installed() {
	local n
	write_db_cnf "$DB_CNF.schedule"
	n=$(mariadb --defaults-extra-file="$DB_CNF.schedule" -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM
		information_schema.tables WHERE table_schema = DATABASE() AND table_name = '${TABLE_PREFIX}options'" 2>/dev/null) || return 1
	[[ $n == 1 ]]
}

# ---------------------------------------------------------------- status
status_update() { # jq-filter [jq --arg/--argjson options...]
	local filter=$1 cur='{}' tmp
	shift
	[[ -d ${STATUS_FILE%/*} && -w ${STATUS_FILE%/*} ]] || return 0
	if [[ -s $STATUS_FILE ]] && jq -e 'type == "object"' "$STATUS_FILE" >/dev/null 2>&1; then
		cur=$(cat "$STATUS_FILE")
	fi
	tmp="$STATUS_FILE.tmp.$$"
	if jq "$@" --argjson now "$(now)" "$filter | .version = 1 | .updated_at = \$now" <<<"$cur" > "$tmp"; then
		chmod 0644 "$tmp" # read by the web container (mounted read-only there)
		mv -f "$tmp" "$STATUS_FILE"
	else
		rm -f -- "$tmp"
		log "could not write $STATUS_FILE"
	fi
}

set_names() { # newest first; only complete sets (SHA256SUMS is written last)
	local d
	for d in "$BACKUP_DIR"/*/; do
		d=${d%/}
		d=${d##*/}
		[[ $d =~ $SET_RE && -f $BACKUP_DIR/$d/SHA256SUMS ]] || continue
		printf '%s\n' "$d"
	done | sort -r
}

sets_json() { # newest 30 sets, from their manifests
	local -a names
	local n
	mapfile -t names < <(set_names)
	for n in "${names[@]:0:30}"; do
		jq -c --arg n "$n" '{name: $n, label: (.label // ""), created_at: (.created_at // 0),
			bytes: ((.bytes.db // 0) + (.bytes.files // 0)), encrypted: (.encrypted // false),
			verified: (.verified // false)}' "$BACKUP_DIR/$n/manifest.json" 2>/dev/null || true
	done | jq -s -c '.'
}

free_mb() { df -Pk "$1" | awk 'NR==2 { print int($4 / 1024) }'; }

# ------------------------------------------------- restore test: import into a throwaway MariaDB
start_verify_db() {
	safe_rm "$VERIFY_DATA"
	install -d -o mysql -g mysql -m 0700 "$VERIFY_DATA"
	install -d -o mysql -g mysql -m 0755 "$VERIFY_RUN"
	mariadb-install-db --user=mysql --datadir="$VERIFY_DATA" --skip-test-db \
		--auth-root-authentication-method=socket >"$VERIFY_RUN/nova-verify-install.log" 2>&1 ||
		die "could not create the test database server: $(tail -n 3 "$VERIFY_RUN/nova-verify-install.log")"
	mariadbd --user=mysql --datadir="$VERIFY_DATA" --socket="$VERIFY_SOCK" --pid-file="$VERIFY_PID" \
		--skip-networking --innodb-buffer-pool-size=64M --innodb-log-file-size=16M \
		--log-error="$VERIFY_RUN/nova-verify.err" </dev/null >/dev/null 2>&1 &
	# (detached from stdout: this runs inside $(...), which would otherwise wait for the server to exit)
	local i
	for i in $(seq 1 120); do
		mariadb-admin --socket="$VERIFY_SOCK" -uroot ping >/dev/null 2>&1 && return 0
		sleep 0.5
	done
	die "test database server did not start: $(tail -n 3 "$VERIFY_RUN/nova-verify.err" 2>/dev/null)"
}

stop_verify_db() {
	if [[ -S $VERIFY_SOCK ]]; then
		mariadb-admin --socket="$VERIFY_SOCK" -uroot shutdown >/dev/null 2>&1 || true
	fi
	if [[ -f $VERIFY_PID ]]; then
		local pid
		pid=$(cat "$VERIFY_PID" 2>/dev/null || true)
		for _ in $(seq 1 60); do
			[[ -n $pid ]] && kill -0 "$pid" 2>/dev/null || break
			sleep 0.5
		done
		[[ -n $pid ]] && kill -9 "$pid" 2>/dev/null || true
		rm -f -- "$VERIFY_PID"
	fi
	[[ -d $VERIFY_DATA ]] && safe_rm "$VERIFY_DATA"
	return 0
}

vq() { mariadb --socket="$VERIFY_SOCK" -uroot -N -B -e "$1"; }

# Checks plaintext db.sql.gz + files.tar.gz in DIR; prints a JSON object with what the test found.
verify_plain() {
	local dir=$1 expected tables posts siteurl
	gzip -t "$dir/db.sql.gz" || die "db.sql.gz is corrupt"
	gzip -t "$dir/files.tar.gz" || die "files.tar.gz is corrupt"
	tar -tzf "$dir/files.tar.gz" >/dev/null || die "files.tar.gz is not a readable archive"
	[[ $(gzip -dc "$dir/db.sql.gz" | tail -n 1) == "-- Dump completed"* ]] || die "the database dump is incomplete"
	expected=$(gzip -dc "$dir/db.sql.gz" | grep -c '^CREATE TABLE ' || true)
	((expected > 0)) || die "the database dump has no tables"

	start_verify_db
	vq 'CREATE DATABASE nova_verify'
	gzip -dc "$dir/db.sql.gz" | mariadb --socket="$VERIFY_SOCK" -uroot nova_verify || die "the dump did not import cleanly"
	tables=$(vq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'nova_verify' AND table_type = 'BASE TABLE'")
	[[ $tables == "$expected" ]] || die "imported $tables tables, the dump has $expected"
	posts=$(vq "SELECT COUNT(*) FROM nova_verify.\`${TABLE_PREFIX}posts\` WHERE post_status = 'publish'") ||
		die "no ${TABLE_PREFIX}posts table: is TABLE_PREFIX right?"
	siteurl=$(vq "SELECT option_value FROM nova_verify.\`${TABLE_PREFIX}options\` WHERE option_name = 'siteurl'")
	[[ -n $siteurl ]] || die "no siteurl in ${TABLE_PREFIX}options: not a WordPress database"
	stop_verify_db

	jq -n -c --argjson t "$tables" --argjson p "$posts" --arg s "$siteurl" '{tables: $t, published_posts: $p, siteurl: $s}'
}

# ---------------------------------------------------------------- backup
archive_files() { # out-file
	local out=$1 rc=0 items=(wp-content) excludes=() s
	[[ -f $WP_ROOT/.htaccess ]] && items+=(.htaccess)
	for s in "${SKIP[@]}"; do excludes+=("--exclude=wp-content/$s"); done
	tar --anchored "${excludes[@]}" --warning=no-file-changed --warning=no-file-removed \
		-C "$WP_ROOT" -czf "$out" "${items[@]}" || rc=$?
	# 1 = a file changed while it was read (an upload during the backup): the archive is still valid.
	((rc <= 1)) || die "could not archive wp-content (tar exit $rc)"
}

wp_version() {
	sed -n "s/^\$wp_version = '\([^']*\)';.*/\1/p" "$WP_ROOT/wp-includes/version.php" 2>/dev/null | head -n 1
}

offsite_copy() { # set-name -> prints none|ok|failed
	local name=$1
	[[ -n $BACKUP_RCLONE_REMOTE ]] || { echo none; return 0; }
	log "copying $name to $BACKUP_RCLONE_REMOTE"
	# --immutable: never overwrite an existing remote file. Remote copies are never deleted unless
	# BACKUP_REMOTE_KEEP_DAYS is set, so a wiped server cannot wipe the off-site copies.
	if ! rclone copy "$BACKUP_DIR/$name" "$BACKUP_RCLONE_REMOTE/$name" --immutable --retries 3 \
		--low-level-retries 10 --stats 0 >&2; then
		log "off-site copy failed (the local backup is fine)"
		echo failed
		return 0
	fi
	((BACKUP_REMOTE_KEEP_DAYS > 0)) && prune_remote
	echo ok
}

set_epoch() { # set-name -> unix time from the name
	local n=$1
	date -d "${n:0:4}-${n:4:2}-${n:6:2} ${n:9:2}:${n:11:2}:${n:13:2}" +%s
}

# Off-site retention, whole sets only: folders named like our sets, aged by the date in the name.
# Anything else in the remote folder is never touched.
prune_remote() {
	local n cutoff
	cutoff=$(($(now) - BACKUP_REMOTE_KEEP_DAYS * 86400))
	while read -r n; do
		n=${n%/}
		[[ $n =~ $SET_RE ]] || continue
		(($(set_epoch "$n") < cutoff)) || continue
		log "removing off-site copy $n"
		rclone purge "$BACKUP_RCLONE_REMOTE/$n" --stats 0 >&2 || log "could not remove off-site copy $n"
	done < <(rclone lsf --dirs-only "$BACKUP_RCLONE_REMOTE" 2>/dev/null || true)
	return 0
}

# Grandfather-father-son: newest set of each of the last N days, weeks and months.
# Labelled sets (manual, pre-restore) are kept BACKUP_KEEP_MANUAL_DAYS days.
prune() {
	local -a names
	local -A keep=() days=() weeks=() months=()
	local n d w m t
	mapfile -t names < <(set_names)
	for n in "${names[@]}"; do
		d=${n:0:8}
		if [[ $n =~ $AUTO_RE ]]; then
			w=$(date -d "${d:0:4}-${d:4:2}-${d:6:2}" +%G-W%V)
			m=${d:0:6}
			if [[ -z ${days[$d]:-} ]] && ((${#days[@]} < BACKUP_KEEP_DAILY)); then days[$d]=1; keep[$n]=1; fi
			if [[ -z ${weeks[$w]:-} ]] && ((${#weeks[@]} < BACKUP_KEEP_WEEKLY)); then weeks[$w]=1; keep[$n]=1; fi
			if [[ -z ${months[$m]:-} ]] && ((${#months[@]} < BACKUP_KEEP_MONTHLY)); then months[$m]=1; keep[$n]=1; fi
		else
			t=$(set_epoch "$n")
			(($(now) - t < BACKUP_KEEP_MANUAL_DAYS * 86400)) && keep[$n]=1
		fi
	done
	for n in "${names[@]}"; do
		[[ -n ${keep[$n]:-} ]] && continue
		log "removing old backup $n"
		safe_rm "$BACKUP_DIR/$n"
	done
}

backup_body() { # set-name label start-epoch prune(1|0)
	local name=$1 label=$2 started=$3 do_prune=$4 work="$WORK_DIR/$1" inc="$BACKUP_DIR/.incoming-$1"
	local verify='null' verified=false encrypted=false dbb fb ver f offsite

	step "checking free space"
	(($(free_mb "$BACKUP_DIR") >= BACKUP_MIN_FREE_MB)) || die "less than ${BACKUP_MIN_FREE_MB} MB free in the backup folder"
	(($(free_mb "$WORK_DIR") >= BACKUP_MIN_FREE_MB)) || die "less than ${BACKUP_MIN_FREE_MB} MB free in the work volume"
	mkdir -m 0700 "$work"

	step "dumping the database"
	write_db_cnf
	mariadb-dump --defaults-extra-file="$DB_CNF" --single-transaction --quick --routines --triggers --events \
		--hex-blob --default-character-set=utf8mb4 --no-tablespaces "$DB_NAME" | gzip -6 > "$work/db.sql.gz"

	step "archiving wp-content"
	archive_files "$work/files.tar.gz"

	if ((BACKUP_VERIFY)); then
		step "test-restoring the backup"
		verify=$(verify_plain "$work")
		verified=true
	fi

	step "writing the backup set"
	mkdir -m 0700 "$inc"
	if ((${#AGE_ARGS[@]})); then
		encrypted=true
		for f in db.sql.gz files.tar.gz; do
			age "${AGE_ARGS[@]}" -o "$inc/$f.age" "$work/$f"
		done
	else
		cp -- "$work/db.sql.gz" "$work/files.tar.gz" "$inc/"
	fi
	dbb=$(stat -c %s "$inc"/db.sql.gz*)
	fb=$(stat -c %s "$inc"/files.tar.gz*)
	ver=$(wp_version)
	jq -n --arg name "$name" --arg label "$label" --argjson created "$started" \
		--arg created_iso "$(date -d "@$started" --iso-8601=seconds)" --arg wp "$ver" \
		--arg db "$DB_NAME" --arg prefix "$TABLE_PREFIX" --argjson verify "$verify" \
		--argjson verified "$verified" --argjson encrypted "$encrypted" --argjson dbb "$dbb" --argjson fb "$fb" \
		'{format: 1, name: $name, label: $label, created_at: $created, created: $created_iso,
		  wordpress: $wp, database: {name: $db, table_prefix: $prefix}, restore_test: $verify,
		  verified: $verified, encrypted: $encrypted, bytes: {db: $dbb, files: $fb},
		  files: (if $encrypted then ["db.sql.gz.age", "files.tar.gz.age"] else ["db.sql.gz", "files.tar.gz"] end)}' \
		> "$inc/manifest.json"
	(cd "$inc" && sha256sum -- db.sql.gz* files.tar.gz* manifest.json > SHA256SUMS)
	mv -- "$inc" "$BACKUP_DIR/$name"
	safe_rm "$work"

	offsite=$(offsite_copy "$name")

	if ((do_prune)); then
		step "removing old backups"
		prune
	fi

	status_update '.state = "ok"
		| .last_run = {started_at: $started, finished_at: $now, result: "ok", set: $name, message: ""}
		| .last_success = {set: $name, finished_at: $now, db_bytes: $dbb, files_bytes: $fb, verified: $verified,
			encrypted: $encrypted, offsite: $offsite, restore_test: $verify}
		| .sets = $sets | .disk = {free_mb: $free}' \
		--argjson started "$started" --arg name "$name" --argjson dbb "$dbb" --argjson fb "$fb" \
		--argjson verified "$verified" --argjson encrypted "$encrypted" --arg offsite "$offsite" \
		--argjson verify "$verify" --argjson sets "$(sets_json)" --argjson free "$(free_mb "$BACKUP_DIR")"
	log "backup $name done (database $((dbb / 1024)) KB, files $((fb / 1024 / 1024)) MB, verified=$verified, encrypted=$encrypted, off-site=$offsite)"
}

cleanup_run() { # set-name
	stop_verify_db
	[[ -d $WORK_DIR/$1 ]] && safe_rm "$WORK_DIR/$1"
	[[ -d $BACKUP_DIR/.incoming-$1 ]] && safe_rm "$BACKUP_DIR/.incoming-$1"
	rm -f -- "$DB_CNF"
	return 0
}

run_backup() { # label prune(1|0) -> prints the new set name on stdout
	local label=${1:-} do_prune=${2:-1} name started rc=0 msg
	if [[ -n $label ]]; then
		[[ $label =~ $LABEL_RE ]] || die "label must be lowercase letters, digits and dashes"
	fi
	check_config
	lock
	started=$(now)
	name=$(date -d "@$started" +%Y%m%d-%H%M%S)${label:+-$label}
	[[ ! -e $BACKUP_DIR/$name ]] || die "backup $name already exists"
	rm -f -- "$ERR_FILE"
	status_update '.state = "running" | .last_run = {started_at: $s, result: "running", set: $n, message: ""}' \
		--argjson s "$started" --arg n "$name"
	log "starting backup $name"

	# Body in a subshell with errexit, so any failure lands here with a readable reason.
	set +e
	(
		set -Eeuo pipefail
		backup_body "$name" "$label" "$started" "$do_prune" >&2
	)
	rc=$?
	set -e
	cleanup_run "$name"
	if ((rc != 0)); then
		msg=$(cat "$ERR_FILE" 2>/dev/null || echo "unknown error")
		status_update '.state = "failed" | .last_run = {started_at: $s, finished_at: $now, result: "failed", set: $n, message: $m}
			| .sets = $sets' --argjson s "$started" --arg n "$name" --arg m "$msg" --argjson sets "$(sets_json)"
		log "backup $name FAILED: $msg"
	else
		printf '%s\n' "$name"
	fi
	flock -u 9
	return "$rc"
}

# ---------------------------------------------------------------- commands
last_success() { # time of the last successful backup (0 = never)
	local t
	t=$(jq -r '.last_success.finished_at // 0' "$STATUS_FILE" 2>/dev/null || echo 0)
	is_uint "$t" && printf '%s\n' "$t" || echo 0
}

cmd_schedule() {
	local last next due
	trap 'log "stopping"; exit 0' TERM INT
	if ! (check_config); then
		# A bad setting should be visible in WordPress, not only in a restart loop.
		status_update '.state = "failed" | .last_run = {started_at: $now, finished_at: $now, result: "failed", set: "", message: $m}' \
			--arg m "$(cat "$ERR_FILE" 2>/dev/null || echo "invalid configuration")"
		log "fix the setting in .env, then: docker compose up -d backup"
		while true; do
			sleep 3600 &
			wait $! || true
		done
	fi
	check_config
	log "scheduler started: every day at $BACKUP_TIME ($(date +%Z)), keep ${BACKUP_KEEP_DAILY} daily / ${BACKUP_KEEP_WEEKLY} weekly / ${BACKUP_KEEP_MONTHLY} monthly"
	# Catch up when the most recent scheduled time passed without a successful backup after it
	# (first start, or the container/computer was off at BACKUP_TIME).
	last=$(last_success)
	due=$(date -d "today $BACKUP_TIME" +%s)
	((due <= $(now))) || due=$(date -d "yesterday $BACKUP_TIME" +%s)
	if ((last < due)); then
		log "missed the backup of $(date -d "@$due" '+%F %H:%M'): taking one in 1 minute"
		sleep 60 &
		wait $! || true
		# Never backed up: probably a new site. Its tables appear when scripts/setup.sh starts (the
		# stack is up first) and setup keeps installing for minutes. Wait for both, at most until the
		# next scheduled time, instead of recording a failed or half-installed backup on day one.
		if ((last == 0)); then
			next=$(date -d "today $BACKUP_TIME" +%s)
			((next > $(now))) || next=$(date -d "tomorrow $BACKUP_TIME" +%s)
			if ! site_installed; then
				log "WordPress is not installed in this database yet: the first backup starts once it is"
				while (($(now) < next)) && ! site_installed; do
					sleep 60 &
					wait $! || true
				done
			fi
			if (($(now) + FIRST_BACKUP_DELAY < next)); then
				log "no backup yet: taking the first one in $((FIRST_BACKUP_DELAY / 60)) minutes"
				sleep "$FIRST_BACKUP_DELAY" &
				wait $! || true
			fi
		fi
		# Not when a backup taken by hand ("backup.sh now") succeeded during the wait.
		if (($(last_success) < due)); then
			"$0" run >/dev/null || true # own process: errexit is not suppressed by "|| true"
		fi
	fi
	while true; do
		next=$(date -d "today $BACKUP_TIME" +%s)
		((next > $(now))) || next=$(date -d "tomorrow $BACKUP_TIME" +%s)
		status_update '.next_run = $n | .schedule = {time: $t, tz: $z, keep: {daily: $kd, weekly: $kw, monthly: $km, manual_days: $kx},
			encrypted: $e, offsite: $o, verify: $v}' --argjson n "$next" --arg t "$BACKUP_TIME" --arg z "$(date +%Z)" \
			--argjson kd "$BACKUP_KEEP_DAILY" --argjson kw "$BACKUP_KEEP_WEEKLY" --argjson km "$BACKUP_KEEP_MONTHLY" \
			--argjson kx "$BACKUP_KEEP_MANUAL_DAYS" --argjson e "$( ((${#AGE_ARGS[@]})) && echo true || echo false)" \
			--argjson o "$([[ -n $BACKUP_RCLONE_REMOTE ]] && echo true || echo false)" \
			--argjson v "$( ((BACKUP_VERIFY)) && echo true || echo false)"
		log "next backup at $(date -d "@$next" '+%F %H:%M %Z')"
		# Short sleeps so a laptop that slept through the time still catches up when it wakes.
		while (($(now) < next)); do
			sleep "$(( next - $(now) < 300 ? next - $(now) : 300 ))" &
			wait $! || true
		done
		"$0" run >/dev/null || true # own process: errexit is not suppressed by "|| true"
	done
}

resolve_set() { # [name] -> validated existing set name (default newest)
	local n=${1:-}
	local -a names
	if [[ -z $n ]]; then
		mapfile -t names < <(set_names)
		((${#names[@]})) || die "there are no backups yet"
		n=${names[0]}
	fi
	[[ $n =~ $SET_RE ]] || die "'$n' is not a backup name (YYYYmmdd-HHMMSS[-label])"
	[[ -f $BACKUP_DIR/$n/SHA256SUMS ]] || die "backup $n not found"
	printf '%s' "$n"
}

check_sums() { # set-name
	(cd "$BACKUP_DIR/$1" && sha256sum --quiet -c SHA256SUMS) || die "checksums of $1 do not match: the files are damaged"
}

read_identity() { # private age key from stdin -> $AGE_KEY (tmpfs, 0600)
	cat > "$AGE_KEY"
	grep -q '^AGE-SECRET-KEY-1' "$AGE_KEY" || { rm -f -- "$AGE_KEY"; die "stdin is not an age private key (AGE-SECRET-KEY-1...)"; }
}

# Make plaintext copies of an encrypted set in DIR (or point DIR at the set itself when not encrypted).
open_set() { # set-name work-dir -> prints the directory holding db.sql.gz + files.tar.gz
	local n=$1 work=$2 f
	if [[ -f $BACKUP_DIR/$n/db.sql.gz ]]; then
		printf '%s' "$BACKUP_DIR/$n"
		return 0
	fi
	[[ -f $AGE_KEY ]] || die "backup $n is encrypted: pass the private key (--identity FILE)"
	mkdir -m 0700 "$work"
	for f in db.sql.gz files.tar.gz; do
		age -d -i "$AGE_KEY" -o "$work/$f" "$BACKUP_DIR/$n/$f.age" || die "could not decrypt $f: wrong key?"
	done
	printf '%s' "$work"
}

cmd_verify() {
	local n="" identity=0 dir work out
	while (($#)); do
		case $1 in
			--identity-stdin) identity=1 ;;
			-*) die "unknown option $1" ;;
			*) n=$1 ;;
		esac
		shift
	done
	check_config
	n=$(resolve_set "$n")
	lock
	check_sums "$n"
	log "checksums of $n match"
	if [[ ! -f $BACKUP_DIR/$n/db.sql.gz && $identity == 0 ]]; then
		log "encrypted backup: checksums only (pass --identity to test the content as well)"
		return 0
	fi
	((identity)) && read_identity
	work="$WORK_DIR/verify-$n"
	trap 'stop_verify_db; [[ -d "'"$work"'" ]] && safe_rm "'"$work"'"; rm -f -- "$AGE_KEY"' EXIT
	dir=$(open_set "$n" "$work")
	out=$(verify_plain "$dir")
	log "restore test of $n passed: $out"
	printf '%s\n' "$out"
}

cmd_list() {
	local n
	if [[ ${1:-} == --names ]]; then
		set_names
		return 0
	fi
	printf '%-28s %10s  %-9s  %-8s\n' NAME SIZE ENCRYPTED VERIFIED
	set_names | while read -r n; do
		jq -r --arg n "$n" '[$n, (((.bytes.db // 0) + (.bytes.files // 0)) / 1048576 * 10 | floor / 10 | tostring + " MB"),
			(if .encrypted then "yes" else "no" end), (if .verified then "yes" else "no" end)] | @tsv' \
			"$BACKUP_DIR/$n/manifest.json" 2>/dev/null |
			awk -F'\t' '{ printf "%-28s %10s  %-9s  %-8s\n", $1, $2, $3, $4 }'
	done
}

cmd_status() { [[ -s $STATUS_FILE ]] && jq . "$STATUS_FILE" || echo '{}'; }

cmd_health() {
	local last result
	[[ -s $STATUS_FILE ]] || exit 1
	last=$(jq -r '.last_success.finished_at // 0' "$STATUS_FILE")
	result=$(jq -r '.last_run.result // ""' "$STATUS_FILE")
	is_uint "$last" && (($(now) - last < STALE_AFTER)) && [[ $result != failed ]]
}

cmd_restore() {
	local n="" identity=0 dir work stage s rsync_ex=() drops
	while (($#)); do
		case $1 in
			--identity-stdin) identity=1 ;;
			-*) die "unknown option $1" ;;
			*) n=$1 ;;
		esac
		shift
	done
	[[ -n $n ]] || die "name the backup to restore (nova-backup list)"
	# Until the database is touched, a failure exits 3: "nothing changed", the wrapper skips the rollback.
	DIE_CODE=3
	check_config
	n=$(resolve_set "$n")
	[[ -w $WP_ROOT/wp-content ]] || die "no write access to $WP_ROOT: run this through scripts/backup.sh restore"
	lock
	check_sums "$n"
	((identity)) && read_identity
	work="$WORK_DIR/restore-$n"
	stage="$WP_ROOT/.nova-restore"
	trap 'stop_verify_db; [[ -d "'"$work"'" ]] && safe_rm "'"$work"'"; [[ -d "'"$stage"'" ]] && safe_rm "'"$stage"'"; rm -f -- "$AGE_KEY" "$DB_CNF"' EXIT
	dir=$(open_set "$n" "$work")
	gzip -t "$dir/db.sql.gz" && gzip -t "$dir/files.tar.gz" || die "backup $n is damaged"
	[[ $(gzip -dc "$dir/db.sql.gz" | tail -n 1) == "-- Dump completed"* ]] || die "the database dump in $n is incomplete"

	# Unpack and check the files first, so a bad archive or a full disk stops us before anything changes.
	log "unpacking wp-content from $n"
	# (grep without -q reads to the end: an early exit would SIGPIPE tar and pipefail would hide the match)
	if tar -tzf "$dir/files.tar.gz" | grep -E '^/|(^|/)\.\.(/|$)' >/dev/null; then
		die "files.tar.gz contains absolute or ../ paths"
	fi
	[[ -d $stage ]] && safe_rm "$stage"
	mkdir -m 0700 "$stage"
	tar -xzf "$dir/files.tar.gz" -C "$stage" || die "could not unpack files.tar.gz (disk full?)"
	[[ -d $stage/wp-content && ! -L $stage/wp-content ]] || die "files.tar.gz has no wp-content folder"

	log "restoring the database from $n"
	write_db_cnf
	DIE_CODE=1
	# Everything in the schema goes, so nothing newer than the backup survives (tables, views, routines, events).
	drops=$(mariadb --defaults-extra-file="$DB_CNF" -N -B "$DB_NAME" -e "
		SELECT CONCAT('DROP ', IF(table_type = 'VIEW', 'VIEW', 'TABLE'), ' IF EXISTS \`', REPLACE(table_name, '\`', '\`\`'), '\`;')
		  FROM information_schema.tables WHERE table_schema = DATABASE()
		UNION ALL
		SELECT CONCAT('DROP ', routine_type, ' IF EXISTS \`', REPLACE(routine_name, '\`', '\`\`'), '\`;')
		  FROM information_schema.routines WHERE routine_schema = DATABASE() AND routine_type IN ('PROCEDURE', 'FUNCTION')
		UNION ALL
		SELECT CONCAT('DROP EVENT IF EXISTS \`', REPLACE(event_name, '\`', '\`\`'), '\`;')
		  FROM information_schema.events WHERE event_schema = DATABASE()")
	if [[ -n $drops ]]; then
		printf 'SET FOREIGN_KEY_CHECKS = 0;\n%s\n' "$drops" | mariadb --defaults-extra-file="$DB_CNF" "$DB_NAME" ||
			die "could not clear the current database"
	fi
	gzip -dc "$dir/db.sql.gz" | mariadb --defaults-extra-file="$DB_CNF" "$DB_NAME" || die "database import failed"

	log "restoring wp-content from $n"
	for s in "${SKIP[@]}"; do rsync_ex+=("--exclude=/$s"); done
	rsync -a --delete "${rsync_ex[@]}" "$stage/wp-content/" "$WP_ROOT/wp-content/" || die "could not copy wp-content into place"
	if [[ -f $stage/.htaccess ]]; then
		cp -p -- "$stage/.htaccess" "$WP_ROOT/.htaccess"
	fi

	status_update '.last_restore = {set: $n, finished_at: $now}' --arg n "$n"
	log "restore of $n finished"
}

main() {
	local cmd=${1:-schedule}
	(($#)) && shift
	case $cmd in
		schedule) cmd_schedule ;;
		run)
			local label="" do_prune=1
			while (($#)); do
				case $1 in
					--label) label=${2:-}; shift ;;
					--no-prune) do_prune=0 ;;
					*) die "unknown option $1" ;;
				esac
				shift
			done
			run_backup "$label" "$do_prune"
			;;
		verify) cmd_verify "$@" ;;
		list) cmd_list "$@" ;;
		status) cmd_status ;;
		health) cmd_health ;;
		restore) cmd_restore "$@" ;;
		-h | --help | help) awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0" ;;
		*) die "unknown command '$cmd' (try: nova-backup help)" ;;
	esac
}

# Sourcing the file (tests) only defines the functions.
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
	main "$@"
fi
