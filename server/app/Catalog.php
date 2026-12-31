<?php
declare(strict_types=1);

/** The public directory of reviewed channels. No popularity ranking and no feed:
 *  alphabetical, plus what editors feature and what was recently listed. */
final class Catalog
{
    /** @return list<array<string,mixed>> */
    public static function channels(): array
    {
        $rows = Db::all(
            "SELECT c.public_id, c.slug, c.name, c.featured, c.listed_at, o.name AS org_name, o.public_id AS org_public_id, o.plan
             FROM channels c JOIN organizations o ON o.id = c.org_id
             WHERE c.visibility = 'public' AND c.review_state = 'approved' ORDER BY c.name, c.id",
        );
        $out = [];
        foreach ($rows as $c) {
            if (!Orgs::plan($c['plan'])['public_eligible']) {
                continue;
            }
            $ws = Orgs::workspace($c['org_public_id']);
            $meta = json_decode((string) @file_get_contents("$ws/channels/{$c['slug']}/meta.json"), true) ?: [];
            $out[] = [
                'id' => $c['public_id'],
                'watch_key' => 't-' . $c['public_id'],
                'name' => $c['name'],
                'programmer' => ($meta['programmer'] ?? '') ?: $c['org_name'],
                'description' => (string) ($meta['description'] ?? ''),
                'editorial_statement' => (string) ($meta['editorial_statement'] ?? ''),
                'category' => (string) ($meta['category'] ?? ''),
                'tags' => array_values((array) ($meta['tags'] ?? [])),
                'logo' => isset($meta['logo']) ? "view.php/{$c['public_id']}/channels/c/{$meta['logo']}" : null,
                'regions' => array_values((array) ($meta['regions'] ?? [])),
                'technical_requirements' => (string) ($meta['technical_requirements'] ?? ''),
                'featured' => (bool) $c['featured'],
                'listed_at' => (int) $c['listed_at'],
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function search(string $query = '', string $category = '', ?array $all = null): array
    {
        $words = preg_split('/\s+/', mb_strtolower(trim(mb_substr($query, 0, 100))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $channels = $all ?? self::channels();
        return array_values(array_filter($channels, static function (array $c) use ($words, $category): bool {
            if ($category !== '' && strcasecmp($c['category'], $category) !== 0) {
                return false;
            }
            $haystack = mb_strtolower(implode(' ', [$c['name'], $c['programmer'], $c['description'], $c['editorial_statement'], implode(' ', $c['tags'])]));
            foreach ($words as $w) {
                if (!str_contains($haystack, $w)) {
                    return false;
                }
            }
            return true;
        }));
    }

    public static function response(array $query): array
    {
        $all = self::channels();
        $recent = $all;
        usort($recent, static fn (array $a, array $b) => $b['listed_at'] <=> $a['listed_at']);
        return [
            'channels' => self::search((string) ($query['q'] ?? ''), (string) ($query['category'] ?? ''), $all),
            'categories' => array_values(array_unique(array_filter(array_column($all, 'category')))),
            'featured' => array_values(array_column(array_filter($all, static fn (array $c) => $c['featured']), 'id')),
            'recent' => array_column(array_slice($recent, 0, 8), 'id'),
            'bundles' => Lineups::published('bundle'),
        ];
    }
}
