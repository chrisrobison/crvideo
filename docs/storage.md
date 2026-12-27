# Managed storage (Cloudflare R2)

Optional. Broadcasters can always use their own hosting.

Browsers upload straight to the bucket with short-lived signed URLs, and viewers
stream straight from it. The application server signs, checks and counts.

## Setup

1. Create a private R2 bucket and an API token limited to it.
2. Configure (environment or `server/config.local.php`; never commit):
   `CRVIDEO_R2_ENDPOINT` (`https://<account>.r2.cloudflarestorage.com`),
   `CRVIDEO_R2_BUCKET`, `CRVIDEO_R2_ACCESS_KEY_ID`, `CRVIDEO_R2_SECRET_ACCESS_KEY`.
   Optional: `CRVIDEO_FFPROBE`, `CRVIDEO_FFMPEG`.
3. `php server/tools/storage.php cors` (or set the same rule in the Cloudflare dashboard;
   uploads need `ETag` exposed).
4. `php server/tools/square.php setup` creates the storage subscriptions.
5. Run `server/tools/cron.php` every minute: it inspects uploads with ffprobe, makes
   thumbnails and releases abandoned reservations.

Plans: `server/config/storage-plans.php`. Complimentary storage:
`php server/tools/admin.php set-plan <org id> storage_100`.

## How it behaves

- Quota is reserved before an upload is authorized; concurrent requests cannot oversubscribe it.
- The announced size is part of the upload signature, and the bucket is asked what
  it holds before a file counts.
- Files over 64 MB upload in parts, each retried on its own. Resuming after closing
  the page is not offered by the account page yet; the reservation expires in a day.
- Only formats browsers play are accepted (H.264/AAC MP4, VP8/VP9/AV1 WebM, MP3,
  M4A, JPEG/PNG/WebP). Nothing is transcoded.
- Objects are never public. `media.php` checks the channel's visibility and redirects
  to a URL valid for six hours. A URL already handed out stays valid until it expires.
- Delivery is not cached by a CDN in this version; see the plan's outstanding items.
- `php server/tools/storage.php reconcile` deletes orphan objects and corrects sizes.
  Set an R2 lifecycle rule to abort incomplete multipart uploads after a few days.

## Tests

`CRVIDEO_TEST_MINIO=/path/to/minio` adds storage tests against a real MinIO server.

**Not verified against Cloudflare R2 itself**: signing and behaviour are checked
against MinIO and AWS's published signature example. Upload one file on a real
deployment before offering storage.
