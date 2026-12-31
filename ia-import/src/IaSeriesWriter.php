<?php
declare(strict_types=1);

// ia-import/src/IaSeriesWriter.php
//
// Reads/writes a series.json for the IA series importer, using the same
// atomic-write convention as youtube-import/src/YouTubeSeriesWriter.php (temp
// file + rename, one-generation ".bak"). Deliberately duplicated rather than
// shared: the two importers have no shared runtime (see
// docs/series-and-channels.md on CatalogResolver.php/catalog-resolver.js being
// kept in lockstep by hand for the same reason).
// by hand" for the same reason), and this file is ~20 lines either way.

require_once dirname(__DIR__, 2) . '/server/lib/JsonFile.php';

final class IaSeriesWriter
{
    /** @return ?array<string,mixed> null if the file doesn't exist yet; throws on corrupt JSON */
    public static function read(string $path): ?array
    {
        return JsonFile::readStrict($path);
    }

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
