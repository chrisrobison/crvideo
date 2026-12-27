<?php
declare(strict_types=1);

/** Curated bundles, regional default lineups (set by CURTV), and a viewer's own
 *  lineup synced to their optional account. A viewer's lineup is only ever
 *  changed by that viewer. */
final class Lineups
{
    private const ID = '/^(t-[0-9a-f]{32}|[a-z0-9][a-z0-9-]{0,99})$/';

    private static function ids(mixed $value): array
    {
        if (!is_array($value) || count($value) > 300) {
            throw new ApiError('A lineup is a list of at most 300 channels.');
        }
        foreach ($value as $id) {
            if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
                throw new ApiError('Unknown channel id in lineup.');
            }
        }
        return array_values(array_unique($value));
    }

    public static function published(string $kind, string $region = ''): array
    {
        return array_map(
            static fn (array $r) => ['name' => $r['name'], 'description' => $r['description'], 'region' => $r['region'], 'channels' => json_decode($r['channels'], true)],
            Db::all('SELECT * FROM lineups WHERE kind = ?' . ($region === '' ? '' : ' AND region IN (?, \'\') ORDER BY region = \'\'') , $region === '' ? [$kind] : [$kind, $region]),
        );
    }

    /** The default lineup for a region such as "US", else the general one, else null. */
    public static function defaultFor(string $region): ?array
    {
        $region = preg_match('/^[A-Z]{2}$/', $region) === 1 ? $region : '';
        return self::published('default', $region)[0] ?? null;
    }

    public static function save(array $admin, array $body): void
    {
        $kind = ($body['kind'] ?? null) === 'default' ? 'default' : 'bundle';
        $region = strtoupper((string) ($body['region'] ?? ''));
        if ($region !== '' && preg_match('/^[A-Z]{2}$/', $region) !== 1) {
            throw new ApiError('region is a two-letter country code, or empty.');
        }
        $name = Input::string($body, 'name', 100);
        $channels = self::ids($body['channels'] ?? null);
        if ($channels === []) {
            Db::run('DELETE FROM lineups WHERE kind = ? AND region = ? AND name = ?', [$kind, $region, $name]);
        } else {
            Db::run(
                'INSERT INTO lineups (kind, region, name, description, channels) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE description = VALUES(description), channels = VALUES(channels)',
                [$kind, $region, $name, Input::string($body, 'description', 500, false), json_encode($channels)],
            );
        }
        Audit::log('lineup.save', (int) $admin['id'], null, "$kind:$region:$name");
    }

    public static function mine(array $user): ?array
    {
        $row = Db::one('SELECT data FROM user_lineups WHERE user_id = ?', [$user['id']]);
        return $row === null ? null : json_decode($row['data'], true);
    }

    public static function sync(array $user, array $body): void
    {
        $data = ['channels' => self::ids($body['channels'] ?? null), 'favorites' => self::ids($body['favorites'] ?? [])];
        Db::run('INSERT INTO user_lineups (user_id, data, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)',
            [$user['id'], json_encode($data), time()]);
    }
}
