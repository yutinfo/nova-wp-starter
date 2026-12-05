# Task 17 — review the new backup system (read-only)

## Goal
Find real correctness and security bugs in the new backup system before it ships. **Do not edit any file.**
Report findings only.

## What it is (read these files)
- `docker/backup/nova-backup.sh` — runs in its own container (`docker/backup/Dockerfile`, MariaDB 11.4 / Ubuntu 24.04, bash 5.2).
  Nightly `mariadb-dump` + `tar` of wp-content, test-restore into a throwaway `mariadbd`, optional `age` encryption,
  optional `rclone` off-site copy, GFS retention (`prune`), status JSON for WordPress, `restore` command.
- `scripts/backup.sh` — host wrapper (Git Bash on Windows, bash on Linux): `now`, `list`, `verify`, `restore`
  (confirm → pre-restore snapshot → stop web → restore in `backup-restore` service → flush Redis → start web).
- `docker-compose.yml` (services `backup`, `backup-restore`, anchors `x-backup-env`, `x-backup-hardening`, volume
  `backup_status` mounted read-only into `wordpress`/`wpcli`), `docker-compose.prod.yml` (`backup` override).
- `wp-content/plugins/nova-core/src/Backups.php` — reads the status file; admin page, Site Health test, twice-daily
  e-mail alert. `src/Admin/Overview.php` (`backup_card`), `src/Mail.php` (new `wp_mail_from` / `wp_mail_from_name`).
- Decision record: `docs/DECISIONS.md` D16. Repo rules: `AGENTS.md`, `docs/DECISIONS.md` Contracts.

## Already tested by the lead (no need to re-check these happy paths)
Backup + test restore (27 tables), wrong DB password → status "failed" and no leftovers, encrypted backup + verify
with right/wrong key, restore of a plain and an encrypted set (marker post/file gone, bind mounts intact, owners kept),
retention with 120 fake days (13 kept as expected), alert e-mail sent once then cleared on recovery, security-check 59/59.

## Look hardest at
1. **Data loss**: `safe_rm`, `prune` (could it ever delete the newest good backup or a labelled set too early?),
   `cmd_restore` (DROP of all tables before import, `rsync --delete` scope and the `SKIP` excludes), what happens when a
   step fails half-way, two runs at once (scheduler container vs `docker compose run` one-off vs restore container —
   the lock is per container in `/run`).
2. **bash error handling**: errexit inside subshells / command substitutions / `||` and `if` contexts,
   `inherit_errexit`, traps, `pipefail` with `gzip -dc | tail`, background `mariadbd` inside `$( )`, exit codes the
   wrapper relies on.
3. **Secrets and exposure**: DB password handling (`/run/nova-backup.my.cnf`), age private key via stdin, rclone
   credentials from `.env.backup`, permissions of backup files (umask 077 vs the status file 0644), anything the web
   container can read or write, injection through set names, labels, `TABLE_PREFIX`, `BACKUP_TIME`, table names in
   the DROP query, tar member paths during restore.
4. **Wrong results**: `status.json` fields that `Backups.php` reads, `health` (36 h), `next_run` / schedule loop,
   GFS week/month keys, `verify_plain` table count vs `CREATE TABLE` count (views, triggers, partitions?),
   `wp_mail_from` filter interaction with Contact Form 7 / other senders.
5. **PHP**: escaping, capability checks, `match`/types under `declare(strict_types=1)`, cron alert de-duplication.

## Out of scope
Style, naming, comments, translations, README. Docker Desktop / network behaviour you cannot run.

## Deliver
A list of findings, most severe first, max 15. For each: severity (high / medium / low), `file:line`, the concrete
failing scenario (inputs/state → what goes wrong), and the smallest fix. Say "no finding" for any of areas 1–5 that
you checked and found sound. Do not edit files; do not commit.
