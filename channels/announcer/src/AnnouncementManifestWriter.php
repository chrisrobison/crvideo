<?php
declare(strict_types=1);

// channels/announcer/src/AnnouncementManifestWriter.php
//
// Atomically maintains channels/<id>/announcements.json -- the published
// manifest linking each transition to its generated script/audio (spec
// section 7), kept deliberately SEPARATE from schedule.json so a TTS/AI
// failure can never make the base schedule invalid or unplayable (spec
// section 5: "A schedule should remain valid and playable even when
// announcement generation fails" / "publish the base schedule first and
// update the announcement manifest as assets become ready").
//
// Unlike schedule.json (written once per publish.php run), this file is
// updated incrementally by many separate announce-worker.php job
// completions over time, so upsert() takes an exclusive flock() for its
// read-modify-write section -- the one place in this feature that
// actually needs real mutual exclusion, since JobQueue's rename()-based
// claims already make the jobs themselves safe to run concurrently.

require_once dirname(__DIR__, 3) . '/server/lib/JsonFile.php';

final class AnnouncementManifestWriter
{
    private const TYPE_SUFFIX = [
        'coming_up_next' => 'next',
        'now_showing' => 'now',
        'still_ahead' => 'ahead',
        'channel_id' => 'id',
        'lineup_preview' => 'preview',
        'return_from_break' => 'return',
    ];

    public static function idFor(string $channelId, string $transitionId, string $type): string
    {
        $suffix = self::TYPE_SUFFIX[$type] ?? $type;
        return "$channelId-$transitionId-$suffix";
    }

    public static function path(string $channelDir): string
    {
        return "$channelDir/announcements.json";
    }

    /** @param array<string,mixed> $record must include "id" */
    public static function upsert(string $channelDir, array $record): void
    {
        $path = self::path($channelDir);
        JsonFile::withLock($path . '.lock', static function () use ($path, $record): void {
            $manifest = self::read($path);
            $id = (string) $record['id'];
            $found = false;
            foreach ($manifest['announcements'] as &$existing) {
                if (($existing['id'] ?? null) === $id) {
                    $existing = $record;
                    $found = true;
                    break;
                }
            }
            unset($existing);
            if (!$found) {
                $manifest['announcements'][] = $record;
            }
            $manifest['updatedAt'] = gmdate('c');
            JsonFile::writeAtomic($path, $manifest, backup: true);
        });
    }

    /** Removes manifest entries whose id is not in $validIds -- garbage
     *  collection for announcements whose transition no longer exists in
     *  the current schedule (spec section 6: force-regeneration/GC). */
    public static function pruneExcept(string $channelDir, array $validIds): int
    {
        $path = self::path($channelDir);
        return (int) JsonFile::withLock($path . '.lock', static function () use ($path, $validIds): int {
            $manifest = self::read($path);
            $before = count($manifest['announcements']);
            $manifest['announcements'] = array_values(array_filter(
                $manifest['announcements'],
                static fn (array $r): bool => in_array($r['id'] ?? null, $validIds, true),
            ));
            $removed = $before - count($manifest['announcements']);
            if ($removed > 0) {
                $manifest['updatedAt'] = gmdate('c');
                JsonFile::writeAtomic($path, $manifest, backup: true);
            }
            return $removed;
        });
    }

    /** @return array{schema_version:int, announcements:list<array<string,mixed>>, updatedAt?:string} */
    public static function read(string $path): array
    {
        if (!is_file($path)) {
            return ['schema_version' => 1, 'announcements' => []];
        }
        $data = JsonFile::read($path);
        if (!is_array($data) || !isset($data['announcements']) || !is_array($data['announcements'])) {
            return ['schema_version' => 1, 'announcements' => []];
        }
        return $data;
    }
}
