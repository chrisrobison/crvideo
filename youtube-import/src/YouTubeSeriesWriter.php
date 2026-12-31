<?php
declare(strict_types=1);

// youtube-import/src/YouTubeSeriesWriter.php
//
// Reads an existing series.json (if any) and writes a new one atomically,
// keeping one prior-version backup -- same pattern as
// ia-import/src/MetadataCache.php (temp file + rename) and
// server/publish-playlist.php (a single-generation ".bak" alongside the
// live file).

require_once dirname(__DIR__, 2) . '/server/lib/JsonFile.php';

final class YouTubeSeriesWriter
{
    /** @return ?array<string,mixed> null if the file doesn't exist yet; throws on corrupt JSON */
    public static function read(string $path): ?array
    {
        return JsonFile::readStrict($path);
    }

    /**
     * Writes $series to $path: backs up whatever is currently at $path to
     * "$path.bak" (overwriting any previous backup -- one generation, the
     * same convention as playlist.json.bak), then writes the new content
     * to a temp file and renames it into place so a reader never observes
     * a partially written file.
     */
    public static function write(string $path, array $series): void
    {
        JsonFile::writeAtomic(
            $path,
            $series,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            0775,
            true,
            0664,
        );
    }
}
