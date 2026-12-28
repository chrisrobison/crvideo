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
| B4 | `announcer.json` accepts any `tts.endpoint` URL (SSRF) and `style`/`tone` reach a `claude` CLI prompt | fixed for tenants in Phase 2 (settings pinned server-side); operator config unchanged |
| B5 | Admin 500 responses echo internal messages, including filesystem paths | fixed in Phase 2 |
| B6 | Bump library is global; bumps have no owner | fixed in Phase 2 (per-organization libraries) |
| B7 | No license file in the repository | owner decision |
| B8 | Shipped lineup relies on third-party YouTube/Internet Archive content with mostly `unverified` rights | legal review before commercial launch |
| B9 | No terms of service, privacy policy or copyright complaint path | report workflow and draft pages added; **attorney review outstanding** |
| B10 | No automated backups | `server/tools/backup.php`; restore checked locally, **rehearse on the server** |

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
   it, and the organization is currently entitled. Each video is also approved
   once; public viewers receive only approved videos.
8. Plans and limits live in `server/config/plans.php`. Billing sets an
   organization's plan; an administrator override wins over it.
9. **Square, not Stripe** (owner's choice). Square has no hosted customer
   portal, so plan change and cancellation are in the account page.
10. **Tenant Studio is the operator UI in a tenant context** (`?org=`), with
    role checks per action, not a second set of tools.
11. **Video bytes never pass through PHP:** browsers upload to R2 with presigned
    URLs and `media.php` redirects to signed downloads.
12. **Analytics are anonymous aggregates**, so returning viewers are not measured.

## 3. Milestones

| Phase | Delivered | Docs |
|---|---|---|
| 0 | Audit, baseline, this plan | |
| 1 | Accounts, organizations, roles, visibility, tenant publishing, locked admin endpoints, legacy import | `docs/accounts.md` |
| 2 | Tenant Scheduler/Explorer/Bump Studio, media library, imports, publish history, scheduling and rollback, branding, embed, HLS/DASH/external/live providers | `docs/accounts.md` |
| 3 | Square checkout, signed idempotent webhooks, entitlements, grace period, overrides; R2 presigned uploads, quotas, reconciliation | `docs/billing.md`, `docs/storage.md` |
| 4 | Review queues, blocking and takedowns, counter-notices, catalog, lineups, report form, draft policies, admin console | `docs/moderation.md` |
| 5 | Analytics and CSV, XMLTV import, health checks, backups, CI, browser smoke test, deployment and onboarding | `docs/deployment.md`, `docs/onboarding.md` |

## 4. Verification and outstanding issues

Verified locally: the PHP and Node suites (MinIO stands in for R2, a fake
server for Square), a browser smoke test (`tests/e2e/run.sh`), and a database
restore from a backup.

Verified against Square's **sandbox**: locations, plan setup, checkout link
creation, subscription create, sync, plan swap and cancel.

**Not verified:** completing Square's hosted checkout (and how it records the
payer), real webhook delivery, failed renewals, Square production, Cloudflare
R2, real email delivery, Apache/nginx deny rules, Internet Archive lookup from a
server, YouTube playback in automated tests, any production deployment.

Outstanding:

- Organization invitations only work for existing accounts.
- Private channels use invitations, not per-channel passwords.
- Privacy and blocking do not protect a self-hosted or YouTube URL that someone
  already knows. Blocking matches identity and identical uploads only.
- Approved cloud media is delivered by signed redirect; a cached public media
  domain is not implemented.
- No derivative transcoding; uploads cannot resume after the page is closed.
- Bump Studio cannot use managed uploads; no saved schedule templates (copy
  between channels only); no account deletion.
- No reusable brand kits (logos, colours, fonts, music, voices), holiday themes or
  tonight's-preview generator beyond what Bump Studio already does.
- Commercial break scheduling and white-label playback are not built as features.
- No custom domains, API access or distribution integrations (listed plan
  features in the brief, not built).
- Counter-notice waiting periods are manual. Screening needs an operator-supplied tool.
- Regional availability is shown to viewers, not enforced.
- `server/publish-playlist.php` keeps its own shared-secret token.
- Before commercial launch: license file (B7), rights review of the house
  lineup (B8), attorney review of `legal/`.
