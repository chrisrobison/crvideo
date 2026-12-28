# Review, rights and takedowns

This describes what the software does. It is not legal advice, and it does not
establish legal compliance or safe-harbour protection. The policy pages in
`legal/` are drafts for an attorney.

## Two separate approvals
- **Editorial** (the broadcaster): a video must be `approved` in the Studio
  before it is scheduled.
- **Distribution** (CURTV): for public channels, a reviewer approves the channel
  and each video once. Scheduling approved videos needs no further review.

Public viewers receive only approved videos, with the reviewed title. Anything
else keeps its time slot: an approved filler plays if the channel has one,
otherwise the slate shows. Restricted videos stay on private and unlisted
channels but never air publicly.

## Blocking
`takedown` and `quarantined` block a media identity (YouTube id, normalized URL,
or uploaded file) on every channel, including this site's own static channels
(through `api/blocklist.php`), and prevent re-adding it. Uploaded files are also
matched by storage checksum and size, so an identical re-upload is held. A
re-encoded or re-hosted copy has a new identity and is **not** detected.

A file already being played can continue until the viewer's player reloads the
schedule, and signed media links remain valid until they expire.

## Reports
`legal/report.html` needs no account. In the console (`admin/`), *remove media*
blocks it and notifies every broadcaster using it. Owners send counter-notices
from their account page; *restored* lifts the block. After
`CRVIDEO_REPEAT_INFRINGER_LIMIT` (default 3) upheld copyright removals, the
organization's channels are suspended. Reporter details in closed reports are
removed after `CRVIDEO_COMPLAINT_RETENTION_DAYS` (default 1095) by
`server/tools/cron.php`. Counter-notice waiting periods are not automated.

## Source changes
Cron rechecks approved remote videos daily (size, ETag, date; YouTube title and
author). A detected change returns the video to review. Changes a host does not
expose go unnoticed.

## Screening
`CRVIDEO_SCREENING_COMMAND` may name a program that is given a short-lived URL
for each upload and prints `{"flag": "reason"}` to hold it for review. None is
included. Screening is advisory and cannot be relied on to detect anything.
Do not include or procure sensitive detection datasets without authorization.

## Roles
`reviewer`: review queue, reports, blocking. `admin`: also entitlements,
lineups, announcements, accounts, storage reconciliation and the audit log.
Grant with `php server/tools/admin.php set-role <email> <reviewer|admin>`.
