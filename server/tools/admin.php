#!/usr/bin/env php
<?php
// Operator commands. Day-to-day review happens in admin/.
//
//   php server/tools/admin.php create-admin <email>      (password from CRVIDEO_ADMIN_PASSWORD or stdin)
//   php server/tools/admin.php list
//   php server/tools/admin.php set-plan <org id> <personal|independent|professional|network> [until] [reason]
//   php server/tools/admin.php clear-plan <org id>      (back to what billing says)
//   php server/tools/admin.php review <channel id> <submitted|under_review|changes_requested|approved|suspended|rejected>
//   php server/tools/admin.php disable-user <email>
//   php server/tools/admin.php set-role <email> <none|reviewer|admin>
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

$fail = static function (string $message): never {
    fwrite(STDERR, "$message\n");
    exit(1);
};
[$command, $a, $b] = array_slice($argv, 1) + [null, null, null];

switch ($command) {
    case 'create-admin':
        $email = strtolower((string) $a);
        filter_var($email, FILTER_VALIDATE_EMAIL) !== false || $fail('Give a valid email address.');
        $password = getenv('CRVIDEO_ADMIN_PASSWORD') ?: rtrim((string) fgets(STDIN), "\r\n");
        try {
            Auth::newPassword(['password' => $password]);
        } catch (ApiError $e) {
            $fail($e->getMessage());
        }
        Db::run(
            "INSERT INTO users (email, password_hash, display_name, platform_role, email_verified_at) VALUES (?, ?, 'Administrator', 'admin', NOW())
             ON DUPLICATE KEY UPDATE platform_role = 'admin', password_hash = VALUES(password_hash), session_version = session_version + 1,
             email_verified_at = COALESCE(email_verified_at, NOW()), disabled_at = NULL",
            [$email, password_hash($password, PASSWORD_DEFAULT)],
        );
        Audit::log('operator.create_admin', null, null, $email);
        echo "Administrator ready: $email\n";
        break;

    case 'list':
        foreach (Db::all('SELECT public_id, name, plan FROM organizations ORDER BY name') as $o) {
            echo "org     {$o['public_id']}  {$o['plan']}  {$o['name']}\n";
        }
        foreach (Db::all('SELECT public_id, name, visibility, review_state FROM channels ORDER BY name') as $c) {
            echo "channel {$c['public_id']}  {$c['visibility']}/{$c['review_state']}  {$c['name']}\n";
        }
        break;

    case 'clear-plan':
        $org = Db::one('SELECT id FROM organizations WHERE public_id = ?', [(string) $a]) ?? $fail('No such organization.');
        Billing::override((int) $org['id'], null, null, null);
        echo "Override removed.\n";
        break;

    case 'set-plan':
        isset((require __DIR__ . '/../config/plans.php')[(string) $b]) || $fail('Unknown plan.');
        $org = Db::one('SELECT id FROM organizations WHERE public_id = ?', [(string) $a]) ?? $fail('No such organization.');
        // An override, so a later billing sync does not undo it.
        $until = isset($argv[4]) ? strtotime($argv[4]) : null;
        $until === false && $fail('Unreadable end date.');
        Billing::override((int) $org['id'], (string) $b, $until, $argv[5] ?? 'set by operator');
        echo "Plan set to $b.\n";
        break;

    case 'review':
        in_array($b, Moderation::CHANNEL_STATES, true) || $fail('Unknown review state.');
        Db::one('SELECT id FROM channels WHERE public_id = ?', [(string) $a]) ?? $fail('No such channel.');
        Moderation::reviewChannel(null, (string) $a, (string) $b, 'Set by operator.');
        echo "Review state set to $b.\n";
        break;

    case 'set-role':
        in_array($b, ['none', 'reviewer', 'admin'], true) || $fail('Role must be none, reviewer or admin.');
        $target = Db::one('SELECT id FROM users WHERE email = ?', [strtolower((string) $a)]) ?? $fail('No such account.');
        Db::run('UPDATE users SET platform_role = ? WHERE id = ?', [$b, $target['id']]);
        Audit::log('operator.set_role', null, null, "user:{$target['id']}:$b");
        echo "Role set to $b.\n";
        break;
    case 'disable-user':
        Db::run('UPDATE users SET disabled_at = NOW(), session_version = session_version + 1 WHERE email = ?', [strtolower((string) $a)])->rowCount() === 1
            || $fail('No such user.');
        Audit::log('operator.disable_user', null, null, (string) $a);
        echo "Disabled.\n";
        break;

    default:
        $fail('Commands: create-admin, list, set-plan, review, disable-user (see the header of this file).');
}
