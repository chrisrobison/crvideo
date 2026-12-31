<?php
declare(strict_types=1);

/** Channel identity: the public details, colours and logo. */
final class Branding
{
    public static function update(array $user, array $body): void
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'channel.settings');
        $meta = [];
        foreach (['name' => 80, 'description' => 2000, 'category' => 40, 'editorial_statement' => 2000, 'programmer' => 120] as $field => $max) {
            if (array_key_exists($field, $body)) {
                $meta[$field] = Input::string($body, $field, $max, $field === 'name');
            }
        }
        if (array_key_exists('tags', $body)) {
            $tags = is_string($body['tags']) ? explode(',', $body['tags']) : (array) $body['tags'];
            $meta['tags'] = array_slice(array_values(array_unique(array_filter(array_map(
                static fn ($t) => is_string($t) ? mb_substr(trim($t), 0, 40) : '', $tags,
            )))), 0, 20);
        }
        if (array_key_exists('technical_requirements', $body)) {
            $meta['technical_requirements'] = Input::string($body, 'technical_requirements', 500, false);
        }
        if (array_key_exists('regions', $body)) {
            $regions = is_string($body['regions']) ? preg_split('/[\s,]+/', strtoupper($body['regions']), -1, PREG_SPLIT_NO_EMPTY) : [];
            if (array_filter($regions, static fn (string $r) => preg_match('/^[A-Z]{2}$/', $r) !== 1) !== []) {
                throw new ApiError('Regions are two-letter country codes.');
            }
            $meta['regions'] = array_slice(array_values(array_unique($regions)), 0, 60);
        }
        $theme = null;
        if (isset($body['accent'])) {
            if (!is_string($body['accent']) || preg_match('/^#[0-9a-fA-F]{6}$/', $body['accent']) !== 1) {
                throw new ApiError('accent must be a colour like #4dd8e6.');
            }
            $theme = $body['accent'];
        }
        // Public text is reviewed; changing it takes an approved channel back to review.
        Db::run("UPDATE channels SET review_state = 'submitted' WHERE id = ? AND review_state = 'approved'", [$channel['id']]);
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $meta, $theme): void {
            $path = "$ws/channels/{$channel['slug']}/meta.json";
            $current = json_decode((string) @file_get_contents($path), true) ?: [];
            $merged = array_merge($current, $meta);
            if ($theme !== null) {
                $existingTheme = is_array($current['theme'] ?? null) ? $current['theme'] : [];
                $merged['theme'] = array_merge($existingTheme, ['accent' => $theme]);
            }
            admin_atomic_write_json($path, $merged);
        });
        if (isset($meta['name'])) {
            Db::run('UPDATE channels SET name = ? WHERE id = ?', [$meta['name'], $channel['id']]);
        }
        Audit::log('channel.branding', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
    }

    /** A small PNG, JPEG or WebP logo sent as base64. SVG is refused (it can carry script). */
    public static function logo(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'channel.settings');
        $data = $body['data'] ?? null;
        $bytes = is_string($data) && strlen($data) <= 240000 ? base64_decode($data, true) : false;
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if ($ext === null || $info[0] > 2048 || $info[1] > 2048) {
            throw new ApiError('Upload a PNG, JPEG or WebP image up to 175 KB and 2048 pixels.');
        }
        $file = 'logo-' . substr(hash('sha256', $bytes), 0, 12) . ".$ext";
        Db::run("UPDATE channels SET review_state = 'submitted' WHERE id = ? AND review_state = 'approved'", [$channel['id']]);
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $file, $bytes): void {
            $dir = "$ws/channels/{$channel['slug']}";
            $target = "$dir/$file";
            $tmp = "$target.tmp." . getmypid() . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $target)) {
                @unlink($tmp);
                throw new RuntimeException('Failed to write logo file.');
            }
            @chmod($target, 0664);
            $meta = json_decode((string) @file_get_contents("$dir/meta.json"), true) ?: [];
            admin_atomic_write_json("$dir/meta.json", ['logo' => $file] + $meta);
            foreach (glob("$dir/logo-*") ?: [] as $old) {
                if (basename($old) !== $file && !str_contains(basename($old), '.tmp.')) {
                    @unlink($old);
                }
            }
        });
        Audit::log('channel.logo', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
        return ['logo' => $file];
    }
}
