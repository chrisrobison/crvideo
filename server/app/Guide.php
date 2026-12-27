<?php
declare(strict_types=1);

/** XMLTV programme data for a channel, typically a live feed. The broadcaster
 *  sends the file's text; nothing is fetched and no external entity is read. */
final class Guide
{
    public static function import(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'schedule.edit');
        $xml = $body['xmltv'] ?? null;
        if (!is_string($xml) || $xml === '' || strlen($xml) > 900000) {
            throw new ApiError('Send XMLTV text of at most 900 KB.');
        }
        $programmes = self::parse($xml, is_string($body['xmltv_channel'] ?? null) ? $body['xmltv_channel'] : '');
        // Titles are public text, so an approved channel is looked at again.
        Db::run("UPDATE channels SET review_state = 'submitted' WHERE id = ? AND review_state = 'approved'", [$channel['id']]);
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $programmes): void {
            $dir = "$ws/channels/{$channel['slug']}";
            admin_atomic_write_json("$dir/guide.json", ['programmes' => $programmes]);
            $meta = json_decode((string) @file_get_contents("$dir/meta.json"), true) ?: [];
            admin_atomic_write_json("$dir/meta.json", ['guide' => 'guide.json'] + $meta);
        });
        Audit::log('guide.import', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
        return ['programmes' => count($programmes)];
    }

    /** @return list<array{start:int,stop:int,title:string,description:string}> */
    public static function parse(string $xml, string $channelId = '', ?int $now = null): array
    {
        $now ??= time();
        // A DTD declaration is normal in XMLTV; inline definitions (entity tricks) are not.
        if (preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $xml) === 1) {
            throw new ApiError('XML entity definitions are not accepted.');
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if ($doc === false || $doc->getName() !== 'tv') {
            throw new ApiError('That is not an XMLTV file.');
        }
        $channels = [];
        foreach ($doc->programme as $p) {
            $channels[(string) $p['channel']] = true;
        }
        if ($channelId === '') {
            if (count($channels) > 1) {
                throw new ApiError('The file describes several channels. Choose one of: ' . mb_substr(implode(', ', array_keys($channels)), 0, 300));
            }
            $channelId = (string) array_key_first($channels);
        }
        $time = static function (string $value): ?int {
            $date = DateTimeImmutable::createFromFormat('YmdHis O', trim($value), new DateTimeZone('UTC'))
                ?: DateTimeImmutable::createFromFormat('!YmdHis', trim($value), new DateTimeZone('UTC'));
            return $date ? $date->getTimestamp() : null;
        };
        $out = [];
        foreach ($doc->programme as $p) {
            $start = $time((string) $p['start']);
            $stop = $time((string) $p['stop']);
            if ((string) $p['channel'] !== $channelId || $start === null || $stop === null || $stop <= $start || $stop < $now - 86400 || $start > $now + 45 * 86400) {
                continue;
            }
            $out[$start] = ['start' => $start, 'stop' => $stop, 'title' => mb_substr(trim((string) $p->title), 0, 200), 'description' => mb_substr(trim((string) $p->desc), 0, 600)];
        }
        if ($out === []) {
            throw new ApiError('No current or upcoming programmes with start and stop times were found.');
        }
        ksort($out);
        return array_slice(array_values($out), 0, 3000);
    }
}
