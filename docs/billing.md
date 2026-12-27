# Billing (Square)

Plans and prices are in `server/config/plans.php`. Card details are entered only on
Square's hosted checkout page; CURTV never sees them. Square is the source of truth:
webhooks and cron make CURTV re-read the subscription from the Square API.

## Setup

Set these (environment or `server/config.local.php`):

| Key | Value |
|---|---|
| `CRVIDEO_SQUARE_ENVIRONMENT` | `sandbox` (default) or `production` |
| `CRVIDEO_SQUARE_ACCESS_TOKEN` | Access token for that environment. Never commit it. |
| `CRVIDEO_SQUARE_LOCATION_ID` | From `php server/tools/square.php locations` |
| `CRVIDEO_SQUARE_WEBHOOK_SIGNATURE_KEY` | From the webhook subscription below |
| `CRVIDEO_SQUARE_WEBHOOK_URL` | Only if Square's URL differs from `<BASE_URL>/api/square-webhook.php` |
| `CRVIDEO_BILLING_GRACE_DAYS` | Days a failed payment keeps the plan (default 14) |

Then:

```
php server/tools/migrate.php
php server/tools/square.php setup
```

In the Square Developer Dashboard add a webhook subscription pointing at
`<BASE_URL>/api/square-webhook.php` for `subscription.created`, `subscription.updated`,
`invoice.payment_made`, `invoice.scheduled_charge_failed`, `invoice.updated` and
`payment.updated`. Run `server/tools/cron.php` every minute.

Changing a price in `plans.php` needs `square.php setup` again. Existing subscribers
stay on their old price; keep their old rows in `square_plans`.

## Behaviour

- Upgrades and downgrades use Square's plan swap, effective at the next billing date.
- Cancelling keeps the plan until the paid period ends.
- A failed payment starts the grace period. After it, the organization drops to the
  free limits: no new channels beyond one, no public listing. Nothing is deleted.
- Square has no hosted subscriber portal. Plan changes and cancellation are on the
  CURTV account page; to replace a card, cancel and subscribe again, or use the
  link in Square's invoice email.
- Complimentary or negotiated access:
  `php server/tools/admin.php set-plan <org id> <plan> [end date] [reason]`, and
  `clear-plan <org id>`. Both are audited.

## What has been verified

Against the Square **sandbox**: plan setup, checkout link creation, creating and
reading a subscription, invoice lookup, plan swap and cancellation. Webhook
handling, grace periods and failures are tested against a local test double.

**Not verified:** completing Square's hosted checkout page (and therefore exactly
how it records the payer; CURTV falls back to the owner's verified email), real
webhook delivery, a real failed renewal, and anything in production. Run one
sandbox purchase through the hosted page on a deployed server before taking money.
