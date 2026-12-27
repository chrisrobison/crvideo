# Deployment

Nothing here has been run against a production server yet. Treat each step as
unverified until you have checked it on yours.

## Requirements
PHP 8.3 (`pdo_mysql`, `curl`, `mbstring`), MySQL 8, `ffmpeg`/`ffprobe`, HTTPS,
a transactional mail path, and Apache or nginx (`deploy/nginx.conf.sample`).
No build step.

## Configuration
Set environment variables, or return them from the untracked
`server/config.local.php`. Never commit real values.

| Variable | Purpose |
|---|---|
| `CRVIDEO_DB_DSN`, `_DB_USER`, `_DB_PASSWORD` | database |
| `CRVIDEO_DATA_DIR` | tenant workspaces, **outside** the web root |
| `CRVIDEO_BASE_URL` | public https address, used in links |
| `CRVIDEO_MAIL_DRIVER`, `_MAIL_FROM` | `mail`, or `log` for development only |
| `CRVIDEO_SQUARE_*` | billing, see [billing.md](billing.md) |
| `CRVIDEO_R2_*` | managed storage, see [storage.md](storage.md) |
| `CRVIDEO_REPEAT_INFRINGER_LIMIT`, `_COMPLAINT_RETENTION_DAYS`, `_SCREENING_COMMAND` | see [moderation.md](moderation.md) |
| `CRVIDEO_FFMPEG`, `_FFPROBE` | paths, if not on `PATH` |

## First install
```bash
php server/tools/migrate.php
```
```bash
CRVIDEO_ADMIN_PASSWORD='choose a long one' php server/tools/admin.php create-admin you@example.com
```
To bring existing channels into an organization, see [accounts.md](accounts.md).

Cron, as the web server user:
```
* * * * *  php /srv/crvideo/server/tools/cron.php
15 3 * * * php /srv/crvideo/server/tools/backup.php /var/backups/curtv 14
```

## Check the deny rules
Each of these must return 404:
```bash
for p in /.git/config /server/app/Config.php /server/config.local.php /server/db/migrations/001_accounts.sql /server/tools/backup.php /tests/e2e/smoke.js; do curl -s -o /dev/null -w "%{http_code} $p\n" "https://tv.example.com$p"; done
```

## Monitoring
`php server/tools/health.php` exits 1 when the data directory is not writable or
cron has stopped or failed; the console's Health tab shows the same. Watch the
PHP error log for lines starting `curtv`.

## Backups and recovery
`backup.php` writes a database dump and an archive of the data directory
(private files, mode 0600). **Copy them off the server**, encrypted. Not
included: media in R2 (enable bucket versioning or replication), the house
channels (in git), and your configuration and secrets (keep them separately).

To restore on a clean server:
1. Check out the same release and set the configuration.
2. `mysql curtv < db-YYYYmmdd-HHMMSS.sql`
3. `tar -xzf data-YYYYmmdd-HHMMSS.tar.gz -C "$CRVIDEO_DATA_DIR"`, then give the web user ownership.
4. `php server/tools/migrate.php`, then `php server/tools/health.php` after a cron run.
5. Watch one public and one unlisted channel; run `php server/tools/storage.php reconcile`.

Rehearse this before launch and after schema changes.

## Upgrades and rollback
Back up, deploy the new code, run `migrate.php`. Migrations only go forward; to
roll back, restore the previous code together with the backup.
