<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/AdminSupport.php';

/**
 * Managed media in R2.
 *
 * Quota is reserved (under a row lock) before any upload is authorized, the
 * size is part of the upload signature, and nothing counts as uploaded until
 * this server has asked the bucket what it actually holds. Objects are private;
 * playback gets a short-lived URL from media.php after the channel's visibility
 * is checked. Media bytes never pass through this server.
 *
 * Status: reserved -> uploaded -> ready | rejected; quarantined; (deleted rows are removed)
 */
final class Storage
{
    private const TYPES = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
    ];
    public const SINGLE_LIMIT = 64 * 1000 * 1000;
    public const PART_SIZE = 32 * 1000 * 1000;
    private const MAX_FILE = 50 * 1000 ** 3;
    private const RESERVATION_SECONDS = 86400;
    private const PENDING_LIMIT = 20;

    public static function quota(array $org): int
    {
        $plans = require __DIR__ . '/../config/storage-plans.php';
        return (int) ($plans[$org['storage_plan'] ?? 'none']['bytes'] ?? 0);
    }

    private static function used(int $orgId): int
    {
        return (int) Db::one(
            "SELECT COALESCE(SUM(IF(status = 'reserved', declared_bytes, bytes)), 0) AS n FROM media_assets WHERE org_id = ?",
            [$orgId],
        )['n'];
    }

    private static function key(string $orgPublicId, array $asset): string
    {
        return "orgs/$orgPublicId/{$asset['public_id']}/{$asset['kind']}.{$asset['extension']}";
    }

    private static function find(array $user, mixed $orgId, mixed $assetId, string $permission = 'media.edit'): array
    {
        $org = Orgs::authorize($user, $orgId, $permission);
        $asset = is_string($assetId) ? Db::one('SELECT * FROM media_assets WHERE public_id = ? AND org_id = ?', [$assetId, $org['id']]) : null;
        if ($asset === null) {
            throw new ApiError('No such file.', 404);
        }
        return [$org, $asset, self::key($org['public_id'], $asset)];
    }

    /** Reserves quota and returns where the browser should send the bytes. */
    public static function begin(array $user, array $body): array
    {
        $org = Orgs::authorize($user, $body['org_id'] ?? null, 'media.edit');
        $s3 = S3::fromConfig();
        $filename = Input::string($body, 'filename', 200);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $type = self::TYPES[$extension] ?? throw new ApiError('Upload MP4, WebM, MP3, M4A, JPEG, PNG or WebP files.');
        $size = $body['size'] ?? null;
        if (!is_int($size) || $size < 1 || $size > self::MAX_FILE) {
            throw new ApiError('size must be the file size in bytes (up to 50 GB).');
        }
        RateLimit::hit('upload:' . $org['id'], 200, 3600);
        $publicId = bin2hex(random_bytes(16));

        Db::transaction(static function () use ($org, $filename, $extension, $type, $size, $publicId): void {
            $row = Db::one('SELECT * FROM organizations WHERE id = ? FOR UPDATE', [$org['id']]); // serializes reservations
            $pending = (int) Db::one("SELECT COUNT(*) AS n FROM media_assets WHERE org_id = ? AND status = 'reserved'", [$org['id']])['n'];
            if ($pending >= self::PENDING_LIMIT) {
                throw new ApiError('Finish or cancel some uploads first.', 429);
            }
            if (self::used((int) $org['id']) + $size > self::quota($row)) {
                throw new ApiError(self::quota($row) === 0 ? 'Choose a storage plan to upload files.' : 'Not enough storage left for that file.', 403);
            }
            Db::run(
                "INSERT INTO media_assets (public_id, org_id, kind, filename, extension, content_type, declared_bytes, status, created_at, expires_at)
                 VALUES (?, ?, 'source', ?, ?, ?, ?, 'reserved', ?, ?)",
                [$publicId, $org['id'], $filename, $extension, $type, $size, time(), time() + self::RESERVATION_SECONDS],
            );
        });
        $key = self::key($org['public_id'], ['public_id' => $publicId, 'kind' => 'source', 'extension' => $extension]);
        if ($size <= self::SINGLE_LIMIT) {
            return ['asset' => $publicId, 'url' => $s3->presign('PUT', $key, 3600, [], ['content-type' => $type, 'content-length' => $size]), 'content_type' => $type];
        }
        $uploadId = $s3->createMultipart($key, $type);
        Db::run('UPDATE media_assets SET upload_id = ? WHERE public_id = ?', [$uploadId, $publicId]);
        return ['asset' => $publicId, 'multipart' => true, 'part_size' => self::PART_SIZE, 'parts' => (int) ceil($size / self::PART_SIZE)];
    }

    /** Presigned URL for one part; call again to resume. */
    public static function partUrl(array $user, array $body): array
    {
        [, $asset, $key] = self::find($user, $body['org_id'] ?? null, $body['asset'] ?? null);
        $parts = (int) ceil($asset['declared_bytes'] / self::PART_SIZE);
        $n = $body['part'] ?? null;
        if ($asset['status'] !== 'reserved' || $asset['upload_id'] === null || !is_int($n) || $n < 1 || $n > $parts) {
            throw new ApiError('That upload cannot take this part.', 409);
        }
        $length = $n < $parts ? self::PART_SIZE : $asset['declared_bytes'] - ($parts - 1) * self::PART_SIZE;
        return ['url' => S3::fromConfig()->presign('PUT', $key, 3600, ['partNumber' => $n, 'uploadId' => $asset['upload_id']], ['content-length' => $length])];
    }

    /** The client says it finished; the bucket decides whether that is true. */
    public static function complete(array $user, array $body): array
    {
        [$org, $asset, $key] = self::find($user, $body['org_id'] ?? null, $body['asset'] ?? null);
        if ($asset['status'] !== 'reserved') {
            return ['status' => $asset['status']]; // repeated completion is harmless
        }
        $s3 = S3::fromConfig();
        if ($asset['upload_id'] !== null) {
            $parts = [];
            foreach ((array) ($body['parts'] ?? []) as $p) {
                if (is_array($p) && is_int($p['number'] ?? null) && is_string($p['etag'] ?? null) && strlen($p['etag']) < 100) {
                    $parts[] = $p;
                }
            }
            if ($parts === [] || !$s3->completeMultipart($key, $asset['upload_id'], $parts)) {
                throw new ApiError('The upload is incomplete.', 409);
            }
        }
        $head = $s3->head($key);
        if ($head === null) {
            throw new ApiError('The file has not arrived.', 409);
        }
        if ($head['size'] !== (int) $asset['declared_bytes']) {
            $s3->delete($key);
            Db::run('DELETE FROM media_assets WHERE id = ?', [$asset['id']]);
            throw new ApiError('The file did not match the announced size and was discarded.', 409);
        }
        $blocked = $head['etag'] !== '' && Moderation::isBlocked("file:{$head['etag']}:{$head['size']}");
        Db::run("UPDATE media_assets SET status = ?, bytes = ?, etag = ?, upload_id = NULL, expires_at = NULL WHERE id = ? AND status = 'reserved'",
            [$blocked ? 'quarantined' : 'uploaded', $head['size'], substr($head['etag'], 0, 80), $asset['id']]);
        Audit::log($blocked ? 'storage.upload_blocked' : 'storage.upload', (int) $user['id'], (int) $org['id'], $asset['public_id']);
        return ['status' => $blocked ? 'quarantined' : 'uploaded'];
    }

    private static function references(string $orgPublicId): string
    {
        $text = '';
        foreach (glob(Orgs::workspace($orgPublicId) . '/series/*/series.json') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }
        return $text;
    }

    public static function remove(array $user, array $body): void
    {
        [$org, $asset, $key] = self::find($user, $body['org_id'] ?? null, $body['asset'] ?? null);
        if (($body['force'] ?? false) !== true && str_contains(self::references($org['public_id']), $asset['public_id'])) {
            throw new ApiError('A channel uses this file. Remove it there first, or delete anyway.', 409);
        }
        self::destroy($org['public_id'], $asset);
        Audit::log('storage.delete', (int) $user['id'], (int) $org['id'], $asset['public_id']);
    }

    private static function destroy(string $orgPublicId, array $asset): void
    {
        $s3 = S3::fromConfig();
        $key = self::key($orgPublicId, $asset);
        if ($asset['upload_id'] !== null) {
            $s3->abortMultipart($key, $asset['upload_id']);
        }
        $s3->delete($key);
        Db::run('DELETE FROM media_assets WHERE id = ?', [$asset['id']]);
        foreach (Db::all('SELECT * FROM media_assets WHERE parent_id = ?', [$asset['id']]) as $child) {
            self::destroy($orgPublicId, $child);
        }
    }

    public static function dashboard(array $user, mixed $orgId): array
    {
        $org = Orgs::authorize($user, $orgId, 'channel.view');
        $references = self::references($org['public_id']);
        $files = Db::all(
            "SELECT public_id AS id, filename, kind, status, problem, GREATEST(bytes, IF(status = 'reserved', declared_bytes, 0)) AS bytes, duration, width, height, codecs, created_at
             FROM media_assets WHERE org_id = ? AND parent_id IS NULL ORDER BY bytes DESC LIMIT 500",
            [$org['id']],
        );
        foreach ($files as &$f) {
            $f['bytes'] = (int) $f['bytes'];
            $f['in_use'] = str_contains($references, $f['id']);
        }
        return [
            'available' => S3::configured(),
            'plan' => $org['storage_plan'],
            'quota' => self::quota($org),
            'used' => self::used((int) $org['id']),
            'by_kind' => array_column(Db::all('SELECT kind, SUM(bytes) AS n FROM media_assets WHERE org_id = ? GROUP BY kind', [$org['id']]), 'n', 'kind'),
            'files' => $files,
        ];
    }

    /** A URL the player or a presigned fetch can use. Only for files that passed inspection. */
    public static function deliveryUrl(int $orgId, string $orgPublicId, string $assetPublicId): ?string
    {
        $asset = Db::one("SELECT * FROM media_assets WHERE public_id = ? AND org_id = ? AND status = 'ready'", [$assetPublicId, $orgId]);
        return $asset === null ? null : S3::fromConfig()->presign('GET', self::key($orgPublicId, $asset), 6 * 3600);
    }

    /** Cron: look inside new uploads with ffprobe and make a thumbnail. */
    public static function inspect(int $limit = 5): int
    {
        if (!S3::configured()) {
            return 0;
        }
        $rows = Db::all("SELECT a.*, o.public_id AS org_public_id FROM media_assets a JOIN organizations o ON o.id = a.org_id WHERE a.status = 'uploaded' LIMIT " . max(1, $limit));
        $inspected = 0;
        foreach ($rows as $asset) {
            if (Db::run("UPDATE media_assets SET status = 'inspecting', expires_at = ? WHERE id = ? AND status = 'uploaded'", [time() + 900, $asset['id']])->rowCount() !== 1) {
                continue;
            }
            $inspected++;
            try {
                $url = S3::fromConfig()->presign('GET', self::key($asset['org_public_id'], $asset), 900);
                [$status, $problem, $info] = self::probe($url, $asset['extension']);
                if ($status === 'ready' && ($flag = self::screen($url)) !== null) {
                    [$status, $problem] = ['quarantined', "Held for human review: $flag"];
                }
                Db::run('UPDATE media_assets SET status = ?, problem = ?, duration = ?, width = ?, height = ?, codecs = ?, expires_at = NULL WHERE id = ?',
                    [$status, $problem, $info['duration'] ?? null, $info['width'] ?? null, $info['height'] ?? null, $info['codecs'] ?? null, $asset['id']]);
                if ($status === 'ready' && ($info['width'] ?? 0) > 0 && in_array($asset['extension'], ['mp4', 'm4v', 'webm'], true)) {
                    self::thumbnail($asset, $url);
                }
            } catch (Throwable $e) {
                Db::run("UPDATE media_assets SET status = 'uploaded', expires_at = NULL WHERE id = ? AND status = 'inspecting'", [$asset['id']]);
                throw $e;
            }
        }
        return $inspected;
    }

    /** ffmpeg options that pin the container and forbid following references to
     *  local files or other protocols (a crafted "video" can be a playlist). */
    private static function inputArgs(string $url, string $extension): array
    {
        $format = ['mp4' => 'mov', 'm4v' => 'mov', 'm4a' => 'mov', 'webm' => 'matroska', 'mp3' => 'mp3', 'jpg' => 'jpeg_pipe', 'png' => 'png_pipe', 'webp' => 'webp_pipe'][$extension];
        $protocols = str_starts_with($url, 'https:') ? 'https,tls,tcp' : 'http,tcp'; // http only for a local test endpoint
        return ['-protocol_whitelist', $protocols, '-f', $format, '-i', $url];
    }

    /** @return array{0:string,1:?string,2:array} */
    private static function probe(string $url, string $extension): array
    {
        $run = admin_run_subprocess(array_merge(
            [(string) (Config::get('CRVIDEO_FFPROBE') ?: 'ffprobe'), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams'],
            self::inputArgs($url, $extension),
        ));
        $data = json_decode($run['stdout'], true);
        if ($run['exitCode'] !== 0 || empty($data['streams'])) {
            return ['rejected', 'The file is not readable as ' . strtoupper($extension) . '.', []];
        }
        $info = ['duration' => isset($data['format']['duration']) ? (int) round((float) $data['format']['duration']) : null];
        $codecs = [];
        foreach ($data['streams'] as $s) {
            $codecs[] = $s['codec_name'] ?? '?';
            if (($s['codec_type'] ?? '') === 'video') {
                $info += ['width' => $s['width'] ?? null, 'height' => $s['height'] ?? null];
            }
        }
        $info['codecs'] = substr(implode(',', array_unique($codecs)), 0, 80);
        $playable = ['mp4' => ['h264', 'aac', 'mp3', 'av1'], 'm4v' => ['h264', 'aac', 'mp3'], 'm4a' => ['aac'], 'mp3' => ['mp3'],
            'webm' => ['vp8', 'vp9', 'av1', 'opus', 'vorbis'], 'jpg' => ['mjpeg'], 'png' => ['png'], 'webp' => ['webp']][$extension];
        $bad = array_diff($codecs, $playable);
        if ($bad !== []) {
            return ['rejected', 'Browsers cannot play ' . implode(', ', $bad) . '. Re-encode (H.264/AAC MP4 or VP9/Opus WebM) and upload again.', $info];
        }
        return ['ready', null, $info];
    }

    /** Optional operator-supplied screening program: receives a short-lived URL,
     *  prints {"flag": "reason"} to hold a file. Advisory only; it cannot be
     *  relied on to find anything, and no detection data ships with CURTV. */
    private static function screen(string $url): ?string
    {
        $command = (string) Config::get('CRVIDEO_SCREENING_COMMAND');
        if ($command === '') {
            return null;
        }
        $run = admin_run_subprocess([$command, $url]);
        $out = json_decode($run['stdout'], true);
        if ($run['exitCode'] !== 0 || !is_array($out)) {
            return 'screening did not complete';
        }
        return is_string($out['flag'] ?? null) && $out['flag'] !== '' ? mb_substr($out['flag'], 0, 150) : null;
    }

    private static function thumbnail(array $asset, string $url): void
    {
        $base = tempnam(sys_get_temp_dir(), 'thumb');
        $tmp = $base . '.jpg';
        try {
            $run = admin_run_subprocess(array_merge(
                [(string) (Config::get('CRVIDEO_FFMPEG') ?: 'ffmpeg'), '-v', 'error', '-y', '-ss', '1'],
                self::inputArgs($url, $asset['extension']),
                ['-frames:v', '1', '-vf', 'scale=480:-2', $tmp],
            ));
            if ($run['exitCode'] === 0 && is_file($tmp) && filesize($tmp) > 0) {
                $id = bin2hex(random_bytes(16));
                $thumb = ['public_id' => $id, 'kind' => 'thumbnail', 'extension' => 'jpg'];
                S3::fromConfig()->put(self::key($asset['org_public_id'], $thumb), (string) file_get_contents($tmp), 'image/jpeg');
                Db::run("INSERT INTO media_assets (public_id, org_id, parent_id, kind, filename, extension, content_type, declared_bytes, bytes, status, created_at)
                         VALUES (?, ?, ?, 'thumbnail', 'thumbnail.jpg', 'jpg', 'image/jpeg', ?, ?, 'ready', ?)",
                    [$id, $asset['org_id'], $asset['id'], filesize($tmp), filesize($tmp), time()]);
            }
        } finally {
            @unlink($tmp);
            if ($base !== false) {
                @unlink($base);
            }
        }
    }

    /** Cron: release abandoned reservations and recover stuck inspections. */
    public static function expire(): int
    {
        if (!S3::configured()) {
            return 0;
        }
        Db::run("UPDATE media_assets SET status = 'uploaded', expires_at = NULL WHERE status = 'inspecting' AND expires_at < ?", [time()]);
        $rows = Db::all("SELECT a.*, o.public_id AS org_public_id FROM media_assets a JOIN organizations o ON o.id = a.org_id WHERE a.status = 'reserved' AND a.expires_at < ? LIMIT 50", [time()]);
        foreach ($rows as $asset) {
            self::destroy($asset['org_public_id'], $asset);
        }
        return count($rows);
    }

    /** Operator: make the database agree with what the bucket really holds. */
    public static function reconcile(): array
    {
        $objects = S3::fromConfig()->list('orgs/');
        $known = [];
        $report = ['orphans_deleted' => 0, 'missing' => 0, 'resized' => 0];
        foreach (Db::all('SELECT a.*, o.public_id AS org_public_id FROM media_assets a JOIN organizations o ON o.id = a.org_id') as $asset) {
            $key = self::key($asset['org_public_id'], $asset);
            $known[$key] = true;
            if ($asset['status'] === 'reserved') {
                continue;
            }
            if (!isset($objects[$key])) {
                Db::run("UPDATE media_assets SET status = 'rejected', problem = 'Missing from storage.', bytes = 0 WHERE id = ?", [$asset['id']]);
                $report['missing']++;
            } elseif ($objects[$key] !== (int) $asset['bytes']) {
                Db::run('UPDATE media_assets SET bytes = ? WHERE id = ?', [$objects[$key], $asset['id']]);
                $report['resized']++;
            }
        }
        foreach (array_keys(array_diff_key($objects, $known)) as $key) {
            S3::fromConfig()->delete($key);
            $report['orphans_deleted']++;
        }
        return $report;
    }
}
