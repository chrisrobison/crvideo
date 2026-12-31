<?php
declare(strict_types=1);

// server/lib/JsonFile.php
//
// Zero-dependency helpers for reading, atomically writing, and flock-guarding
// JSON files shared across admin endpoints, publishers, announcers, and importers.

final class JsonFile
{
    /**
     * Best-effort read: returns null if the file does not exist or cannot be
     * decoded as a JSON array/object.
     *
     * @return array<mixed>|null
     */
    public static function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Strict read: returns null if the file does not exist or is empty, but
     * throws RuntimeException if an existing non-empty file fails JSON decoding
     * (prevents silently overwriting a corrupted file with empty state).
     *
     * @return array<mixed>|null
     */
    public static function readStrict(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Failed to read file: $path");
        }
        if (trim($raw) === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            throw new RuntimeException("Corrupt JSON in $path: " . json_last_error_msg());
        }
        return $data;
    }

    /**
     * Atomically writes JSON to $path (unique temp file + fflush + rename).
     * Creates parent directories when missing and cleans up the temp file on failure.
     */
    public static function writeAtomic(
        string $path,
        mixed $data,
        int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        int $dirMode = 0775,
        bool $backup = false,
        int $fileMode = 0664,
    ): void {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, $dirMode, true) && !is_dir($dir)) {
            throw new RuntimeException("Failed to create directory: $dir");
        }
        if ($backup && is_file($path)) {
            // Replace (don't overwrite) a stale .bak: it may be owned by the other user
            // (web server vs CLI) and only needs the directory's group write bit to unlink.
            @unlink($path . '.bak');
            if (!copy($path, $path . '.bak')) {
                throw new RuntimeException("Failed to back up existing file before overwriting: $path.bak");
            }
            @chmod($path . '.bak', $fileMode);
        }
        $json = json_encode($data, $flags);
        if ($json === false) {
            throw new RuntimeException("Failed to encode JSON for: $path (" . json_last_error_msg() . ')');
        }
        $payload = $json . "\n";
        $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            throw new RuntimeException("Failed to open temp file for writing: $tmp");
        }
        try {
            $total = strlen($payload);
            $written = 0;
            while ($written < $total) {
                $chunk = fwrite($fh, substr($payload, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new RuntimeException("Failed to write temp file: $tmp");
                }
                $written += $chunk;
            }
            if (!fflush($fh)) {
                throw new RuntimeException("Failed to flush temp file: $tmp");
            }
        } catch (Throwable $e) {
            fclose($fh);
            @unlink($tmp);
            throw $e;
        }
        fclose($fh);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to finalize write for: $path");
        }
        @chmod($path, $fileMode);
    }

    /**
     * Runs $fn while holding an exclusive flock on $lockPath.
     * When $nonBlocking is true and the lock is already held, returns null
     * without invoking $fn.
     */
    public static function withLock(string $lockPath, callable $fn, bool $nonBlocking = false): mixed
    {
        $dir = dirname($lockPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Failed to create lock directory: $dir");
        }
        $fh = @fopen($lockPath, 'c');
        if ($fh === false) {
            throw new RuntimeException("Failed to open lock file: $lockPath");
        }
        $mode = $nonBlocking ? (LOCK_EX | LOCK_NB) : LOCK_EX;
        if (!flock($fh, $mode)) {
            fclose($fh);
            if ($nonBlocking) {
                return null;
            }
            throw new RuntimeException("Failed to acquire lock: $lockPath");
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
