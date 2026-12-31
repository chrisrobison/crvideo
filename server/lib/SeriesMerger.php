<?php
declare(strict_types=1);

// server/lib/SeriesMerger.php
//
// Shared series.json metadata-initialization, indexing, and placeholder-cleanup
// primitives used by IaSeriesBuilder and YouTubeSeriesBuilder so both importers
// stay consistent without duplicating editorial-preservation rules.

final class SeriesMerger
{
    /**
     * Initializes a series array from existing data (or defaults), filling in
     * only missing/null show-level and source-level metadata without ever
     * overwriting existing editorial edits.
     *
     * @param ?array<string,mixed> $existingSeries
     * @param array<string,mixed> $seriesDefaults
     * @param list<string> $sourceFields
     * @return array<string,mixed>
     */
    public static function initialize(?array $existingSeries, array $seriesDefaults, array $sourceFields): array
    {
        $series = $existingSeries ?? $seriesDefaults;
        if (!isset($series['episodes']) || !is_array($series['episodes'])) {
            $series['episodes'] = [];
        }
        foreach (['title', 'description', 'thumbnail_url', 'logo_url', 'creator', 'year'] as $field) {
            if (($series[$field] ?? null) === null && ($seriesDefaults[$field] ?? null) !== null) {
                $series[$field] = $seriesDefaults[$field];
            }
        }
        $series['source'] = is_array($series['source'] ?? null) ? $series['source'] : [];
        foreach ($sourceFields as $field) {
            if (($series['source'][$field] ?? null) === null && ($seriesDefaults['source'][$field] ?? null) !== null) {
                $series['source'][$field] = $seriesDefaults['source'][$field];
            }
        }
        return $series;
    }

    /**
     * Indexes existing episodes using $keyFn($episode) => ?string and warns on duplicates.
     *
     * @param list<array<string,mixed>> $episodes
     * @param list<string> $warnings
     * @return array<string,int> key => episode array index
     */
    public static function indexEpisodes(array $episodes, callable $keyFn, array &$warnings, string $label = 'key'): array
    {
        $index = [];
        foreach ($episodes as $i => $ep) {
            if (!is_array($ep)) {
                continue;
            }
            $key = $keyFn($ep);
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (isset($index[$key])) {
                $warnings[] = "series.json already contained more than one episode for $label \"$key\"; only the first is updated.";
                continue;
            }
            $index[$key] = $i;
        }
        return $index;
    }

    /** @param list<array<string,mixed>> $episodes */
    public static function maxEpisodeNumber(array $episodes): int
    {
        $max = 0;
        foreach ($episodes as $ep) {
            if (is_array($ep) && is_int($ep['episode_number'] ?? null)) {
                $max = max($max, $ep['episode_number']);
            }
        }
        return $max;
    }

    /** Removes the phase-1 structural placeholder note once episodes exist. */
    public static function stripPlaceholderNote(array &$series): void
    {
        if (!empty($series['episodes']) && is_string($series['_note'] ?? null)
            && str_contains($series['_note'], 'STRUCTURAL PLACEHOLDER')) {
            unset($series['_note']);
        }
    }
}
