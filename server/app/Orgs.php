<?php
declare(strict_types=1);

/** Organizations, roles and plan limits. */
final class Orgs
{
    /** role => permissions. The single place authorization is defined. */
    public const PERMISSIONS = [
        'owner' => ['channel.view', 'channel.create', 'channel.settings', 'members.manage', 'billing.manage', 'media.edit', 'schedule.edit', 'publish'],
        'programmer' => ['channel.view', 'schedule.edit', 'publish'],
        'media_manager' => ['channel.view', 'media.edit'],
    ];
    private const MAX_OWNED = 10;

    public static function plan(string $name): array
    {
        static $plans = null;
        $plans ??= require __DIR__ . '/../config/plans.php';
        return $plans[$name] ?? $plans['personal'];
    }

    /** The limits that apply to an organization row (its plan, for now). */
    public static function limits(array $org): array
    {
        return self::plan($org['plan']);
    }

    public static function create(array $user, array $body): array
    {
        $name = Input::string($body, 'name', 100);
        return Db::transaction(static function () use ($user, $name) {
            Db::one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$user['id']]);
            $owned = (int) Db::one("SELECT COUNT(*) n FROM memberships WHERE user_id = ? AND role = 'owner'", [$user['id']])['n'];
            if ($owned >= self::MAX_OWNED) {
                throw new ApiError('You already own the maximum number of organizations.', 403);
            }
            // Otherwise each new organization would be another free channel.
            if (Db::one("SELECT 1 FROM organizations o JOIN memberships m ON m.org_id = o.id WHERE m.user_id = ? AND m.role = 'owner' AND o.plan = 'personal'", [$user['id']]) !== null) {
                throw new ApiError('You already have a free organization.', 403);
            }
            $publicId = bin2hex(random_bytes(16));
            Db::run('INSERT INTO organizations (public_id, name) VALUES (?, ?)', [$publicId, $name]);
            $orgId = Db::lastId();
            Db::run("INSERT INTO memberships (org_id, user_id, role) VALUES (?, ?, 'owner')", [$orgId, $user['id']]);
            Audit::log('org.create', (int) $user['id'], $orgId, $publicId);
            return ['id' => $publicId, 'name' => $name];
        });
    }

    public static function forUser(array $user): array
    {
        return array_map(static fn (array $o) => [
            'id' => $o['public_id'], 'name' => $o['name'], 'role' => $o['role'],
            'plan' => $o['plan'], 'limits' => self::plan($o['plan']),
        ], Db::all(
            'SELECT o.public_id, o.name, o.plan, m.role FROM organizations o JOIN memberships m ON m.org_id = o.id WHERE m.user_id = ? ORDER BY o.name',
            [$user['id']],
        ));
    }

    /** Resolves an org the user may act on. "Not a member" and "no such org"
     *  are the same answer, so ids cannot be probed. */
    public static function authorize(array $user, mixed $publicId, string $permission): array
    {
        $org = is_string($publicId) ? Db::one(
            'SELECT o.*, m.role FROM organizations o JOIN memberships m ON m.org_id = o.id AND m.user_id = ? WHERE o.public_id = ?',
            [$user['id'], $publicId],
        ) : null;
        if ($org === null) {
            throw new ApiError('Not found.', 404);
        }
        self::requirePermission($org['role'], $permission);
        return $org;
    }

    public static function requirePermission(string $role, string $permission): void
    {
        if (!in_array($permission, self::PERMISSIONS[$role] ?? [], true)) {
            throw new ApiError('Your role does not allow that.', 403);
        }
    }

    /** Adds (or re-roles) an existing verified account. */
    public static function addMember(array $user, array $body): void
    {
        $org = self::authorize($user, $body['org_id'] ?? null, 'members.manage');
        $email = Input::email($body);
        $role = $body['role'] ?? '';
        if (!in_array($role, ['programmer', 'media_manager'], true)) {
            throw new ApiError('Role must be programmer or media_manager.');
        }
        RateLimit::hit('members:' . $org['id'], 30, 3600);
        Db::transaction(static function () use ($user, $org, $email, $role) {
            $locked = Db::one('SELECT plan FROM organizations WHERE id = ? FOR UPDATE', [$org['id']]);
            $target = Db::one('SELECT id FROM users WHERE email = ? AND email_verified_at IS NOT NULL', [$email]);
            $current = $target === null ? null : Db::one('SELECT role FROM memberships WHERE org_id = ? AND user_id = ?', [$org['id'], $target['id']]);
            if (($current['role'] ?? null) === 'owner') {
                throw new ApiError('An owner\'s role cannot be changed here.');
            }
            $count = (int) Db::one('SELECT COUNT(*) n FROM memberships WHERE org_id = ?', [$org['id']])['n'];
            if ($current === null && $count >= self::plan($locked['plan'])['members']) {
                throw new ApiError('Your plan does not include more operators.', 403);
            }
            // After the plan check, so a plan with no spare seat cannot be used to probe for accounts.
            if ($target === null) {
                throw new ApiError('No verified account uses that address. Ask them to register first.');
            }
            Db::run('INSERT INTO memberships (org_id, user_id, role) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE role = ?', [$org['id'], $target['id'], $role, $role]);
            Audit::log('org.member_set', (int) $user['id'], (int) $org['id'], "$email:$role");
        });
    }

    public static function removeMember(array $user, array $body): void
    {
        $org = self::authorize($user, $body['org_id'] ?? null, 'members.manage');
        $email = Input::email($body);
        Db::run(
            "DELETE m FROM memberships m JOIN users u ON u.id = m.user_id WHERE m.org_id = ? AND u.email = ? AND m.role <> 'owner'",
            [$org['id'], $email],
        );
        Audit::log('org.member_remove', (int) $user['id'], (int) $org['id'], $email);
    }

    public static function workspace(string $orgPublicId): string
    {
        if (preg_match('/^[0-9a-f]{32}$/', $orgPublicId) !== 1) {
            throw new RuntimeException('Bad organization id.');
        }
        return Config::dataDir() . "/orgs/$orgPublicId";
    }

    /** Serializes read-modify-write cycles and publishes within one workspace. */
    public static function withLock(string $orgPublicId, callable $fn): mixed
    {
        $dir = self::workspace($orgPublicId);
        foreach (["$dir/channels", "$dir/series"] as $sub) {
            if (!is_dir($sub) && !mkdir($sub, 0770, true) && !is_dir($sub)) {
                throw new RuntimeException('Cannot create the workspace.');
            }
        }
        $lock = fopen("$dir/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the workspace.');
        }
        try {
            return $fn($dir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
