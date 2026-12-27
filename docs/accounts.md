# Accounts, broadcaster channels and deployment

Watching public and unlisted channels never needs an account. Accounts are for
broadcasters, invited viewers of private channels and the platform operator.

## Setup

Requirements: PHP 8.2+ with `pdo_mysql` and `mbstring`, MySQL 8.

```sql
CREATE DATABASE curtv CHARACTER SET utf8mb4;
CREATE USER 'curtv'@'localhost' IDENTIFIED BY '...';
GRANT ALL ON curtv.* TO 'curtv'@'localhost';
```

Configure with environment variables, or an untracked
`server/config.local.php` returning an array with the same keys:

| Key | Meaning |
|---|---|
| `CRVIDEO_DB_DSN` | e.g. `mysql:host=localhost;dbname=curtv;charset=utf8mb4` |
| `CRVIDEO_DB_USER`, `CRVIDEO_DB_PASSWORD` | database credentials |
| `CRVIDEO_DATA_DIR` | tenant workspaces; must be **outside** the web root and writable by the web user |
| `CRVIDEO_BASE_URL` | public URL of the site, used in email links; `https://` also marks the session cookie Secure |
| `CRVIDEO_MAIL_DRIVER` | `mail` to use PHP `mail()`; default `log` writes to `$CRVIDEO_DATA_DIR/mail/outbox.log` (development only: it contains live links) |
| `CRVIDEO_MAIL_FROM` | sender address for `mail` |

```sh
php server/tools/migrate.php
php server/tools/admin.php create-admin you@example.com   # type the password on stdin
```

**Upgrading an existing install:** the admin UI (`scheduler/`) and the
`server/*-admin.php` endpoints now refuse everyone until these steps are done.
Viewer pages, CLI tools and cron jobs need no change.

## Who can do what

| Role | Can |
|---|---|
| Platform administrator | the operator admin UI for the house `channels/` and `series/` |
| Organization owner | everything in the organization: channels, visibility, members, videos, publishing |
| Programmer | edit programming blocks, publish |
| Media manager | add videos |
| Invited viewer | watch that private channel |

Platform administrators are not members of tenant organizations. Permissions
are defined once, in `server/app/Orgs.php`; plan limits in
`server/config/plans.php`.

## Visibility

| Visibility | Who can watch |
|---|---|
| Private (default) | members and invited, signed-in viewers |
| Unlisted | anyone with the share link; the link can be replaced. Not private. |
| Public | as private until approved; then everyone, and listed in `api/catalog.php` |

Public needs an eligible plan **and** human approval. Adding a video to an
approved channel returns it to review. A suspended channel plays for nobody.

```sh
php server/tools/admin.php list
php server/tools/admin.php set-plan <org id> independent
php server/tools/admin.php review <channel id> approved
```

Privacy covers what CURTV serves (metadata and schedule). It cannot protect a
video hosted elsewhere from someone who has its URL.

## Programming a tenant channel

With no programming blocks, publishing plays every video in order and repeats.
With blocks, publishing runs `channels/publish.php` on the organization's
workspace. Blocks are saved with the `save_programming` action of
`api/studio.php` (same schema as `channels/publish/README.md`); there is no
tenant UI for them yet.

## Importing an existing channel

```sh
php server/tools/import-legacy.php <org id> comedy-club
```

Copies the channel and its series into the organization. The original keeps
airing unchanged. Run it as a user that shares a group with the web server.

## Deploying safely

The repository is the web root, so the web server must refuse secrets and
internals: use `.htaccess` (Apache, needs `AllowOverride All` and
`mod_rewrite`) or `deploy/nginx.conf.sample`. Then check; each must be 404:

```sh
curl -sI https://tv.example.com/.git/config
curl -sI https://tv.example.com/server/service-account.json
curl -sI https://tv.example.com/server/config.local.php
curl -sI https://tv.example.com/server/publish.log
```

## Backups

Back up the database and the workspaces together:

```sh
mysqldump --single-transaction curtv > curtv.sql
tar -czf workspaces.tar.gz -C "$CRVIDEO_DATA_DIR" orgs
```

Restore by loading the dump into an empty database and unpacking the archive
into `CRVIDEO_DATA_DIR`. The house `channels/` and `series/` are in git.
Scheduling these and rehearsing a restore is still to do.

## Tests

```sh
CRVIDEO_TEST_DB_DSN='mysql:host=127.0.0.1;dbname=curtv_test' \
CRVIDEO_TEST_DB_USER=curtv CRVIDEO_TEST_DB_PASSWORD=... \
php server/app/tests/run-tests.php
```

The test database is emptied on every run.

## Broadcaster Studio

`scheduler/?org=<organization id>` (the "Open Studio" link on the account page) is
the existing Scheduler, Explorer and Bump Studio scoped to one organization. Every
admin endpoint accepts the same `?org=`, checks the member's role for each action,
and reads and writes only that organization's workspace, including its own bump
library. Members read workspace files through `view.php/o-<org id>/…`.

Broadcasters cannot set speech or AI writer endpoints. Imports and announcement
generation are limited per plan (`server/config/plans.php`). The Guide tab and the
legacy demo schedule view still show the platform's public lineup and demo media.

## Media, publishing and branding

The account page manages each channel:

- **Media**: add, edit, tag, disable, delete, bulk import (JSON), export, and an
  Internet Archive item lookup. Types: program, bumper, station ID, promo, filler,
  advertisement. A media URL cannot be changed in place; delete and add it.
- **Formats**: YouTube, direct MP4/WebM, HLS, DASH, live streams (no seeking), and
  title links to Netflix, Prime Video, Hulu and Disney+. Title links never play on
  CURTV: viewers see a slate with a link. No third-party credentials are collected.
  HLS and DASH use the browser where it can, else the libraries in `channels/vendor/`.
  Remote streams must allow cross-origin requests from your site.
- **Publishing**: publish now or later, restore any of the last 20 versions, and
  check recurring blocks for overlaps and gaps. Later publishes need cron:

  ```
  * * * * * php /path/to/crvideo/server/tools/cron.php
  ```

- **Branding**: name, description, programmer, editorial philosophy, category,
  tags, accent colour and a PNG/JPEG/WebP logo.
- **Embedding**: copy the `<iframe>` snippet. Visibility rules still apply.
- **Deleting a channel** moves its files to the workspace `trash/` folder. Nothing
  purges it automatically.
