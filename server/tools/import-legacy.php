#!/usr/bin/env php
<?php
// Copies an existing channels/<id> (and the series it references) into an
// organization's workspace and registers it as that organization's channel.
// The original files are not touched and keep airing at their old address.
//
//   php server/tools/import-legacy.php <org id> <channel id> [<channel id> ...]
//
// Imported channels start unlisted. This is an operator action, so it may
// exceed the organization's channel limit (it says so and audits it).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

const IMPORT_FILES = ['meta.json', 'catalog.json', 'programming.json', 'continuity.json', 'theme.json', 'bump-schedule.json', 'schedule.json'];

/** @return string the new channel's public id */
function import_legacy_channel(string $orgPublicId, string $channelId, string $repo = Config::REPO_ROOT): string
{
    $org = Db::one('SELECT id, public_id, plan FROM organizations WHERE public_id = ?', [$orgPublicId])
        ?? throw new RuntimeException('No such organization.');
    $source = admin_existing_channel_dir($channelId, "$repo/channels")
        ?? throw new RuntimeException("No such channel: $channelId");
    if (!is_file("$source/schedule.json")) {
        throw new RuntimeException("$channelId has no schedule.json to air.");
    }
    if (Db::one('SELECT 1 FROM channels WHERE org_id = ? AND slug = ?', [$org['id'], $channelId]) !== null) {
        throw new RuntimeException("$channelId is already imported into that organization.");
    }
    $meta = json_decode((string) file_get_contents("$source/meta.json"), true);
    $catalog = is_file("$source/catalog.json") ? json_decode((string) file_get_contents("$source/catalog.json"), true) : null;
    $seriesIds = [];
    foreach ($catalog['series'] ?? [] as $entry) {
        if (preg_match('#^\.\./\.\./series/([a-z0-9][a-z0-9-]*)/series\.json$#', (string) ($entry['ref'] ?? ''), $m) !== 1
            || !is_file("$repo/series/{$m[1]}/series.json")) {
            throw new RuntimeException("$channelId: unsupported or missing series reference " . json_encode($entry['ref'] ?? null));
        }
        $seriesIds[] = $m[1];
    }

    Orgs::withLock($org['public_id'], static function (string $ws) use ($source, $repo, $channelId, $seriesIds): void {
        foreach ($seriesIds as $sid) {
            $target = "$ws/series/$sid/series.json";
            if (is_file($target)) {
                continue; // shared with an earlier import: the workspace copy wins
            }
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0770, true);
            }
            copy("$repo/series/$sid/series.json", $target) || throw new RuntimeException("Could not copy series $sid.");
        }
        $dir = "$ws/channels/$channelId";
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        foreach (IMPORT_FILES as $file) {
            if (is_file("$source/$file")) {
                copy("$source/$file", "$dir/$file") || throw new RuntimeException("Could not copy $file.");
            }
        }
        // Episode-set pins keep rotation identical to the original.
        if (is_dir("$source/.publish")) {
            channel_admin_copy_tree("$source/.publish", "$dir/.publish");
        }
    });

    $publicId = bin2hex(random_bytes(16));
    Db::run(
        "INSERT INTO channels (public_id, org_id, slug, name, visibility, share_token) VALUES (?, ?, ?, ?, 'unlisted', ?)",
        [$publicId, $org['id'], $channelId, mb_substr((string) ($meta['name'] ?? $channelId), 0, 100), bin2hex(random_bytes(16))],
    );
    Audit::log('operator.import_channel', null, (int) $org['id'], "$channelId:$publicId");
    return $publicId;
}

if (realpath((string) ($argv[0] ?? '')) === __FILE__) {
    if (count($argv) < 3) {
        fwrite(STDERR, "Usage: php server/tools/import-legacy.php <org id> <channel id> [...]\n");
        exit(1);
    }
    $status = 0;
    foreach (array_slice($argv, 2) as $channelId) {
        try {
            $publicId = import_legacy_channel($argv[1], $channelId);
            $row = Db::one('SELECT c.share_token, o.plan, (SELECT COUNT(*) FROM channels x WHERE x.org_id = o.id) n FROM channels c JOIN organizations o ON o.id = c.org_id WHERE c.public_id = ?', [$publicId]);
            echo "Imported $channelId as $publicId (share: channels/watch.html?ch=t-{$row['share_token']})\n";
            if ($row['n'] > Orgs::plan($row['plan'])['channels']) {
                echo "  Note: the organization now has more channels than its plan includes.\n";
            }
        } catch (Throwable $e) {
            fwrite(STDERR, "Failed $channelId: {$e->getMessage()}\n");
            $status = 1;
        }
    }
    exit($status);
}
