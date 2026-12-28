# Founding broadcasters

## Operator, before the first invitation
- [ ] [Deployment checks](deployment.md) pass on the real server, including a restore rehearsal.
- [ ] Verification and reset email arrives in a real mailbox.
- [ ] Square: a sandbox checkout completed in the browser and its webhook received, then production credentials and `php server/tools/square.php setup`.
- [ ] R2 (only if offering storage): `php server/tools/storage.php cors`, then one real upload and playback.
- [ ] Policy pages in `legal/` reviewed by an attorney and completed.
- [ ] Rights reviewed for the shipped house lineup.
- [ ] A named person checks the review console daily.

For a complimentary or negotiated account: console → Organizations → grant a
plan, with a reason. Partners with their own delivery use the same grant and
add their stream as a live source.

## Broadcaster
1. Create an account at `account/`, confirm your email, start an organization.
2. Create a channel. Add videos you have the right to broadcast (URL, YouTube,
   Internet Archive, upload, or an authorized live stream).
3. Programme it in the Scheduler, or let it loop. Add identity with Bump Studio.
4. Publish. Choose **unlisted** and share the link; it is not private.
5. For the public catalog: a paid plan, choose **public**, and wait for review.
   Payment does not guarantee approval.
6. Embed the player from the channel's Manage panel; watch Analytics there.

Read the [content standards](../legal/content.html) first.
