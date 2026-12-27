# CURTV development plan

The working roadmap for turning CURTV into a multi-tenant commercial platform.
Update the status column and "Progress log" with every milestone.

## 1. Phase 0 audit

### Current architecture

- No build step. PHP (no framework, no Composer) plus browser ES modules and
  Shadow DOM components; LARC/PAN page bus (`vendor/larc/`, `js/bus.js`).
- No database. State is JSON files served straight from the web root.
- `channels/publish.php` compiles `programming.json` + `catalog.json` +
  `series/*/series.json` into `schedule.json`. The player computes what is on
  air from the wall clock. A `schedule.json` with no programming behind it
  loops end to end forever.
- Admin endpoints in `server/*-admin.php` are thin dispatchers over pure
  functions that already accept the channels/series directories as arguments.
  That is the seam tenant isolation uses.

### Inventory: reuse, not rewrite

| Area | Exists | Notes |
|---|---|---|
| Wall-clock sync, EPG, channel surfing, fullscreen, favorites of last channel | yes | `broadcast.js`, `player-view.js`, `viewer/` |
| Recurring programming, rotation, packing, boundaries, continuity, DST | yes | `channels/publish/` |
| Dry-run and compile preview, atomic publish, one-generation `.bak` | yes | no draft history or rollback UI |
| Providers: HTML5 file, YouTube | yes | no HLS/DASH adapter, no capability declaration |
| Bump Studio, bump scheduling, AI announcer, Explorer | yes | operator-only; bumps are one global library |
| Importers: YouTube, Internet Archive | yes | importing never approves |
| Editorial status and rights notes per episode | yes | no platform review state |
| Filler so channels never go dark | yes | also the fallback for failed media |
| Accounts, database, tenancy, billing, storage, moderation, analytics | **no** | |

### Regression baseline (before any change)

510 PHP tests (publish 158, server 157, ia-import 88, youtube-import 56,
announcer 51) and 236 Node tests, all passing on PHP 8.3 / Node 22.

### Launch blockers found

| # | Blocker | Status |
|---|---|---|
| B1 | All five `*-admin.php` endpoints had no authentication (publish, imports, subprocesses open to anyone) | fixed in Phase 1 |
| B2 | Secrets and local state sit under the web root (`server/service-account.json`, `publish-secret.php`, `*.log`, `.git`, `.publish/`) | deny rules added in Phase 1; **must be verified on the real server** |
| B3 | No tenant model: every editor can edit every channel | fixed in Phase 1 |
| B4 | `announcer.json` accepts any `tts.endpoint` URL (SSRF) and `style`/`tone` reach a `claude` CLI prompt | operator-only now; fix before tenants get the announcer |
| B5 | Admin 500 responses echo internal messages, including filesystem paths | operator-only now; fix before tenant use |
| B6 | Bump library is global; bumps have no owner | tenants have no bump access until it is namespaced |
| B7 | No license file in the repository | owner decision |
| B8 | Shipped lineup relies on third-party YouTube/Internet Archive content with mostly `unverified` rights | legal review before commercial launch |
| B9 | No terms of service, privacy policy or copyright complaint path | Phase 4, attorney review |
| B10 | No automated backups | Phase 5 (procedure in `docs/accounts.md`) |

## 2. Architectural decisions

1. **The operator's channels stay where they are.** `channels/` and `series/`
   remain the public house lineup at the same URLs. Only platform admins edit
   them. Nothing existing has to migrate.
2. **Tenant workspaces live outside the web root**, at
   `$CRVIDEO_DATA_DIR/orgs/<org id>/{channels,series}`, in the same layout as
   the repo, so `publish.php --channels-root` compiles them unchanged.
3. **MySQL holds identity and policy; JSON holds programming.** Ownership,
   roles, visibility, review state and audit are rows. Schedules stay files.
4. **One viewer gateway, `view.php`.** Tenant files are only readable through
   it. It authorizes per request and returns a filtered projection. The player
   addresses a tenant channel as `ch=t-<32 hex>`; relative catalog references
   keep working.
5. **Fail closed.** No database configured means the admin endpoints refuse
   everything. There is no "auth off" switch.
6. **Tenants get a narrow new API (`api/studio.php`)**, not the operator
   endpoints. That keeps subprocess, outbound-fetch and global-library
   features (announcer, importers, bumps) unreachable until each is hardened.
7. **Public means three things at once:** owner chose public, a human approved
   it, and the organization is currently entitled. Until per-asset review
   exists (Phase 4), adding media to an approved channel sends it back to
   review.
8. Plans and limits live in `server/config/plans.php`. Until billing (Phase 3)
   an operator sets an organization's plan with `server/tools/admin.php`.

## 3. Milestones

| Phase | Milestone | Status |
|---|---|---|
| 0 | Audit, baseline, this plan | done |
| 1 | MySQL migrations; registration, verification, login, reset; CSRF; rate limits; audit log | done |
| 1 | Organizations, roles, permissions; channel ownership; plan limits | done |
| 1 | Operator endpoints locked; web-root deny rules | done |
| 1 | Private / unlisted / public; share links; invitations; viewer gateway | done |
| 1 | Secure tenant publishing; legacy channel import | done |
| 1 | Account and "My channels" page | done (minimal) |
| 2 | Scheduler and Explorer UI running against a tenant workspace | next |
| 2 | Tenant media library: edit, delete, bulk, search, thumbnails; delete channel | |
| 2 | Per-org bump library and Bump Studio (needs B6) | |
| 2 | YouTube / Internet Archive import for tenants, with quotas; HLS adapter; provider capabilities | |
| 2 | Embeddable player, channel branding upload | |
| 3 | Stripe Checkout, portal, signed idempotent webhooks, grace periods, overrides UI | |
| 3 | R2: presigned multipart upload, quota reservation, verification, reconciliation | |
| 4 | Review queues, per-asset platform states, catalog UI, personal lineups, takedowns | |
| 5 | Analytics, XMLTV and partner streams, monitoring, backups, deployment, onboarding | |

### Dependencies

- Phase 3 needs Stripe test keys and an R2 bucket and token. Without them,
  build against test doubles and do not claim live verification.
- Verification and reset email needs a working transactional mail path.
- Phase 4 approval UI needs platform roles (done) and per-asset records.

### Acceptance tests per phase

- **1** (in `server/app/tests/`): anonymous viewers watch unlisted channels;
  private channels refuse strangers; no tenant can read or change another's
  channel; plan channel limits hold under concurrency; paying or choosing
  "public" does not list a channel; operator endpoints refuse anonymous and
  tenant users; imported channels compile to the same schedule.
- **2:** a new broadcaster goes from sign-up to a shared, on-air channel with
  no operator help; existing Bump Studio tests still pass.
- **3:** duplicate webhooks change nothing; concurrent uploads cannot exceed
  quota; uploads never pass through PHP.
- **4:** blocked assets play nowhere; a takedown applies to every schedule.
- **5:** backup restore rehearsed; security regression suite in CI.

## 4. Progress log and outstanding issues

**Phase 1** delivered the foundation above. Still open:

- Organization invitations only work for people who already have an account.
- Private channels use invitations, not per-channel passwords.
- Tenant media is added one URL at a time; direct MP4/WebM and YouTube only.
  Durations are entered by the broadcaster, not probed.
- No channel, media or account deletion in the UI yet.
- Privacy protects CURTV's metadata and schedule, not the media URL itself:
  anyone who learns a self-hosted or YouTube URL can open it directly.
- Email is `mail()` or a log driver; no delivery has been verified.
- Deny rules (`.htaccess`, `deploy/nginx.conf.sample`) are untested against a
  real Apache or nginx.
- `server/publish-playlist.php` keeps its own shared-secret token.
- No CI workflow runs the test suites.
