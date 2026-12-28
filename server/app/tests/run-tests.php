<?php
declare(strict_types=1);

// Accounts and tenancy tests, run against a real MySQL database and a real
// php -S server.
//
//   CRVIDEO_TEST_DB_DSN='mysql:host=127.0.0.1;dbname=curtv_test' \
//   CRVIDEO_TEST_DB_USER=curtv CRVIDEO_TEST_DB_PASSWORD=... \
//   php server/app/tests/run-tests.php [substring]
//
// The database is EMPTIED on every run, so its name must end in "_test".

$dsn = getenv('CRVIDEO_TEST_DB_DSN') ?: '';
if (!preg_match('/dbname=\w+_test\b/', $dsn)) {
    fwrite(STDERR, "Set CRVIDEO_TEST_DB_DSN to a MySQL database whose name ends in _test.\n");
    exit(2);
}
$tmp = sys_get_temp_dir() . '/curtv-test-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$port = random_int(20000, 40000);
$env = [
    'CRVIDEO_DB_DSN' => $dsn,
    'CRVIDEO_DB_USER' => getenv('CRVIDEO_TEST_DB_USER') ?: '',
    'CRVIDEO_DB_PASSWORD' => getenv('CRVIDEO_TEST_DB_PASSWORD') ?: '',
    'CRVIDEO_DATA_DIR' => "$tmp/data",
    'CRVIDEO_BASE_URL' => "http://127.0.0.1:$port",
    'CRVIDEO_MAIL_DRIVER' => 'log',
    'PHP_CLI_SERVER_WORKERS' => '8',
    'PATH' => (string) getenv('PATH'),
    'CRVIDEO_SQUARE_ACCESS_TOKEN' => 'test-token',
    'CRVIDEO_SQUARE_LOCATION_ID' => 'LTEST',
    'CRVIDEO_SQUARE_API_BASE' => 'http://127.0.0.1:' . ($port + 1),
    'CRVIDEO_SQUARE_WEBHOOK_SIGNATURE_KEY' => 'test-signature-key',
    'FAKE_SQUARE_STATE' => "$tmp/square.json",
];
// Storage tests run against a real S3 server: MinIO, named by CRVIDEO_TEST_MINIO.
$minioPassword = bin2hex(random_bytes(12)); // the local test double only
$minio = getenv('CRVIDEO_TEST_MINIO') ?: '';
if ($minio !== '') {
    $env += [
        'CRVIDEO_R2_ENDPOINT' => 'http://127.0.0.1:' . ($port + 2),
        'CRVIDEO_R2_BUCKET' => 'curtv-test',
        'CRVIDEO_R2_ACCESS_KEY_ID' => 'testaccess',
        'CRVIDEO_R2_SECRET_ACCESS_KEY' => $minioPassword,
        'CRVIDEO_R2_REGION' => 'us-east-1',
    ];
}
foreach ($env as $k => $v) {
    putenv("$k=$v");
}

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../tools/import-legacy.php';

$repo = (string) realpath(__DIR__ . '/../../..');

Db::run('SET FOREIGN_KEY_CHECKS = 0');
foreach (Db::all('SHOW TABLES') as $row) {
    Db::run('DROP TABLE `' . array_values($row)[0] . '`');
}
Db::run('SET FOREIGN_KEY_CHECKS = 1');
Db::migrate();

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", 'router.php'],
    [1 => ['file', "$tmp/server.log", 'w'], 2 => ['file', "$tmp/server.log", 'a']],
    $pipes,
    $repo,
    $env,
);
$square = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . ($port + 1), 'server/app/tests/fake-square.php'],
    [1 => ['file', "$tmp/square.log", 'w'], 2 => ['file', "$tmp/square.log", 'a']],
    $squarePipes,
    $repo,
    $env,
);
if ($minio !== '') {
    mkdir("$tmp/s3");
    $s3Server = proc_open(
        [$minio, 'server', "$tmp/s3", '--address', '127.0.0.1:' . ($port + 2), '--console-address', '127.0.0.1:' . ($port + 3)],
        [1 => ['file', "$tmp/minio.log", 'w'], 2 => ['file', "$tmp/minio.log", 'a']],
        $s3Pipes,
        $repo,
        ['MINIO_UPDATE' => 'off', 'MINIO_ROOT_USER' => 'testaccess', 'MINIO_ROOT_PASSWORD' => $minioPassword, 'PATH' => (string) getenv('PATH'), 'HOME' => $tmp],
    );
    register_shutdown_function(static function () use (&$s3Server): void {
        proc_terminate($s3Server, 9);
    });
}
register_shutdown_function(static function () use (&$square): void {
    proc_terminate($square);
});
register_shutdown_function(static function () use (&$server, $tmp): void {
    // Stop the whole worker group, not only the parent.
    $pid = proc_get_status($server)['pid'] ?? null;
    if ($pid) {
        exec('pkill -P ' . (int) $pid);
    }
    proc_terminate($server);
    channel_admin_rm_tree($tmp);
});
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(50000);
}

/** A browser with its own cookie jar and CSRF token. */
final class Client
{
    private array $cookies = [];
    private ?string $csrf = null;

    public function __construct(private readonly string $base)
    {
    }

    /** @return array{status:int, body:mixed, headers:list<string>} */
    public function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $response = file_get_contents($this->base . $path, false, stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'ignore_errors' => true,
            'content' => $body === null ? '' : json_encode($body),
        ]]));
        $status = (int) explode(' ', $http_response_header[0])[1];
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $header, $m)) {
                $this->cookies[$m[1]] = $m[2];
            }
        }
        return ['status' => $status, 'body' => json_decode((string) $response, true), 'raw' => (string) $response, 'headers' => $http_response_header];
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function csrf(): string
    {
        return $this->csrf ??= $this->get('/api/auth.php?action=session')['body']['csrf'];
    }

    public function post(string $path, array $body): array
    {
        $r = $this->request('POST', $path, $body, ['X-CSRF-Token: ' . $this->csrf()]);
        if (isset($r['body']['csrf'])) {
            $this->csrf = $r['body']['csrf'];
        }
        return $r;
    }

    public function cookie(): ?string
    {
        return $this->cookies['curtv_session'] ?? null;
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expect(int $status, array $response, string $what): array
{
    check($response['status'] === $status, "$what: expected HTTP $status, got {$response['status']} " . json_encode($response['body']));
    return (array) $response['body'];
}

function mail_token(string $email, string $kind): string
{
    $token = null;
    foreach (file(Config::dataDir() . '/mail/outbox.log') ?: [] as $line) {
        $mail = json_decode($line, true);
        if ($mail['to'] === $email && preg_match("/#$kind=([0-9a-f]{64})/", $mail['text'], $m)) {
            $token = $m[1];
        }
    }
    return $token ?? throw new RuntimeException("no $kind mail for $email");
}

function client(): Client
{
    return new Client((string) Config::get('CRVIDEO_BASE_URL'));
}

/** A verified, signed-in broadcaster with one organization. */
function broadcaster(?string $plan = null): array
{
    static $n = 0;
    $email = 'b' . ++$n . '@example.test';
    Db::run('DELETE FROM rate_limits'); // every test client shares 127.0.0.1
    $c = client();
    expect(200, $c->post('/api/auth.php', ['action' => 'register', 'email' => $email, 'password' => 'correct horse battery', 'display_name' => "B$n"]), 'register');
    expect(200, $c->post('/api/auth.php', ['action' => 'verify', 'token' => mail_token($email, 'verify'), 'password' => 'correct horse battery']), 'verify');
    expect(200, $c->post('/api/auth.php', ['action' => 'login', 'email' => $email, 'password' => 'correct horse battery']), 'login');
    $org = expect(200, $c->post('/api/studio.php', ['action' => 'create_org', 'name' => "Org $n"]), 'create org')['org']['id'];
    if ($plan !== null) {
        Db::run('UPDATE organizations SET plan = ? WHERE public_id = ?', [$plan, $org]);
    }
    return ['c' => $c, 'org' => $org, 'email' => $email];
}

/** Broadcaster plus a channel with one published video. */
function on_air(?string $plan = null): array
{
    $b = broadcaster($plan);
    $b['channel'] = expect(200, $b['c']->post('/api/studio.php', ['action' => 'create_channel', 'org_id' => $b['org'], 'name' => 'Night Owl']), 'create channel')['channel']['id'];
    add_video($b);
    expect(200, studio($b, 'publish'), 'publish');
    $b['share'] = Db::one('SELECT share_token FROM channels WHERE public_id = ?', [$b['channel']])['share_token'];
    return $b;
}

function studio(array $b, string $action, array $data = []): array
{
    return $b['c']->post('/api/studio.php', ['action' => $action] + $data + ['channel_id' => $b['channel'] ?? null]);
}

function add_video(array $b, array $overrides = []): array
{
    return studio($b, 'add_video', $overrides + [
        'title' => 'Film', 'url' => 'https://media.example.test/film.mp4', 'duration' => 600,
        'rights_status' => 'own_work', 'rights_attested' => true, 'rights_notes' => 'secret note',
    ]);
}

function view(Client $c, string $key, string $file = 'channels/c/schedule.json'): array
{
    return $c->get("/view.php/$key/$file");
}

function visibility(array $b, string $v): void
{
    expect(200, studio($b, 'set_visibility', ['visibility' => $v]), "set $v");
}

$tests = [];

$tests['operator endpoints refuse anonymous and tenant users'] = static function (): void {
    $b = broadcaster('network');
    foreach (['channel', 'series', 'announcer', 'bump', 'explorer'] as $name) {
        expect(401, client()->get("/server/$name-admin.php?action=list"), "$name anonymous GET");
        expect(403, $b['c']->get("/server/$name-admin.php?action=list"), "$name tenant GET without an org");
        expect(403, $b['c']->post("/server/$name-admin.php", ['action' => 'publish', 'channel_id' => 'comedy-club']), "$name tenant POST");
    }
};

$tests['platform admin keeps operator access, with CSRF on writes'] = static function (): void {
    Db::run(
        "INSERT INTO users (email, password_hash, display_name, platform_role, email_verified_at) VALUES ('root@example.test', ?, 'Root', 'admin', NOW())",
        [password_hash('admin password here', PASSWORD_DEFAULT)],
    );
    $c = client();
    expect(200, $c->post('/api/auth.php', ['action' => 'login', 'email' => 'root@example.test', 'password' => 'admin password here']), 'admin login');
    expect(200, $c->get('/server/channel-admin.php?action=list'), 'admin list');
    expect(403, $c->request('POST', '/server/channel-admin.php', ['action' => 'nope']), 'POST without token');
    expect(400, $c->post('/server/channel-admin.php', ['action' => 'nope']), 'POST with token reaches the handler');
};

$tests['unverified accounts cannot sign in; registration does not reveal accounts'] = static function (): void {
    Db::run('DELETE FROM rate_limits');
    $b = broadcaster();
    $c = client();
    $new = $c->post('/api/auth.php', ['action' => 'register', 'email' => 'new@example.test', 'password' => 'correct horse battery', 'display_name' => 'N']);
    $dup = $c->post('/api/auth.php', ['action' => 'register', 'email' => $b['email'], 'password' => 'another long password', 'display_name' => 'N']);
    check($new['body'] === $dup['body'] && $new['status'] === $dup['status'], 'responses differ');
    expect(401, $c->post('/api/auth.php', ['action' => 'login', 'email' => 'new@example.test', 'password' => 'correct horse battery']), 'unverified login');
    expect(401, $c->post('/api/auth.php', ['action' => 'login', 'email' => $b['email'], 'password' => 'another long password']), 'duplicate registration must not take over');
};

$tests['login rotates the session id; writes need the CSRF token'] = static function (): void {
    $b = broadcaster();
    $c = client();
    $c->csrf();
    $before = $c->cookie();
    expect(200, $c->post('/api/auth.php', ['action' => 'login', 'email' => $b['email'], 'password' => 'correct horse battery']), 'login');
    check($before !== null && $c->cookie() !== $before, 'session id was not rotated');
    expect(403, $c->request('POST', '/api/studio.php', ['action' => 'create_org', 'name' => 'x']), 'missing CSRF');
};

$tests['password reset is single use and ends existing sessions'] = static function (): void {
    $b = broadcaster();
    Db::run('DELETE FROM rate_limits');
    $c = client();
    expect(200, $c->post('/api/auth.php', ['action' => 'request_reset', 'email' => $b['email']]), 'request');
    $token = mail_token($b['email'], 'reset');
    expect(200, $c->post('/api/auth.php', ['action' => 'reset', 'token' => $token, 'password' => 'a brand new password']), 'reset');
    expect(400, $c->post('/api/auth.php', ['action' => 'reset', 'token' => $token, 'password' => 'a third password!']), 'token reuse');
    expect(401, $b['c']->get('/api/studio.php?action=overview'), 'old session');
    expect(200, $c->post('/api/auth.php', ['action' => 'login', 'email' => $b['email'], 'password' => 'a brand new password']), 'new password');
};

$tests['repeated login failures are rate limited'] = static function (): void {
    Db::run('DELETE FROM rate_limits');
    $c = client();
    $last = null;
    for ($i = 0; $i < 11; $i++) {
        $last = $c->post('/api/auth.php', ['action' => 'login', 'email' => 'victim@example.test', 'password' => 'wrong wrong wrong']);
    }
    expect(429, $last, 'eleventh attempt');
    Db::run('DELETE FROM rate_limits');
};

$tests['a free broadcaster shares an unlisted channel with anonymous viewers'] = static function (): void {
    $b = on_air();
    visibility($b, 'unlisted');
    $anon = client();
    $key = $b['share'];
    $meta = expect(200, view($anon, $key, 'channels/c/meta.json'), 'meta');
    check($meta['name'] === 'Night Owl' && isset($meta['anchor']), 'meta content');
    $schedule = expect(200, view($anon, $key), 'schedule');
    check($schedule['blocks'][0]['items'][0]['media_url'] === 'https://media.example.test/film.mp4', 'schedule item');
    check($anon->cookie() === null, 'anonymous viewers must not get a cookie');
    $catalog = expect(200, view($anon, $key, 'channels/c/catalog.json'), 'catalog');
    $ref = $catalog['series'][0]['ref'];
    $series = expect(200, view($anon, $key, substr($ref, 6)), 'series through the catalog ref');
    check(count($series['episodes']) === 1, 'episode');
    check(!str_contains(json_encode($series), 'secret note') && !str_contains(json_encode($series), $b['email']), 'rights notes or provenance leaked');
    check(Channels::catalog() === [], 'unlisted channels are not in the catalog');
};

$tests['private channels need membership or an invitation'] = static function (): void {
    $b = on_air();
    $stranger = broadcaster();
    $anon = client();
    foreach ([$b['channel'], $b['share']] as $key) {
        expect(404, view($anon, $key), 'anonymous');
        expect(404, view($stranger['c'], $key), 'stranger');
    }
    expect(200, view($b['c'], $b['channel']), 'owner');
    expect(200, studio($b, 'add_viewer', ['email' => $stranger['email']]), 'invite');
    expect(200, view($stranger['c'], $b['channel']), 'invited viewer');
    expect(404, $stranger['c']->get("/api/studio.php?action=channel&id={$b['channel']}"), 'viewing is not managing');
    expect(200, studio($b, 'remove_viewer', ['email' => $stranger['email']]), 'revoke');
    expect(404, view($stranger['c'], $b['channel']), 'revoked viewer');
};

$tests['revoking a share link and changing visibility take effect at once'] = static function (): void {
    $b = on_air();
    visibility($b, 'unlisted');
    expect(200, view(client(), $b['share']), 'link works');
    expect(200, studio($b, 'rotate_share_link'), 'rotate');
    expect(404, view(client(), $b['share']), 'old link');
    $new = Db::one('SELECT share_token FROM channels WHERE public_id = ?', [$b['channel']])['share_token'];
    expect(200, view(client(), $new), 'new link');
    visibility($b, 'private');
    expect(404, view(client(), $new), 'private again');
};

$tests['tenants cannot read or change each other'] = static function (): void {
    $a = on_air('network');
    $b = on_air('network');
    $as = ['c' => $b['c'], 'channel' => $a['channel']];
    expect(404, $b['c']->get("/api/studio.php?action=channel&id={$a['channel']}"), 'read');
    foreach (['publish', 'rotate_share_link'] as $action) {
        expect(404, studio($as, $action), $action);
    }
    expect(404, studio($as, 'set_visibility', ['visibility' => 'unlisted']), 'visibility');
    expect(404, add_video($as), 'add video');
    expect(404, studio($as, 'save_programming', ['blocks' => []]), 'programming');
    expect(404, studio($as, 'add_viewer', ['email' => $b['email']]), 'invite self');
    expect(404, $b['c']->post('/api/studio.php', ['action' => 'create_channel', 'org_id' => $a['org'], 'name' => 'x']), 'create in other org');
    expect(404, $b['c']->post('/api/studio.php', ['action' => 'add_member', 'org_id' => $a['org'], 'email' => $b['email'], 'role' => 'programmer']), 'join other org');
    // A block may not point at a series outside the channel's own catalog.
    $foreign = 'ch-' . substr($a['channel'], 0, 12);
    expect(400, studio($b, 'save_programming', ['blocks' => [['id' => 'x', 'series_id' => $foreign, 'duration' => 3600]]]), 'foreign series');
    check(Channels::listForUser(Db::one('SELECT * FROM users WHERE email = ?', [$b['email']]))[0]['id'] === $b['channel'], 'list is scoped');
};

$tests['gateway paths cannot escape the channel'] = static function (): void {
    $b = on_air();
    $other = on_air();
    visibility($b, 'unlisted');
    $otherSeries = 'ch-' . substr($other['channel'], 0, 12);
    foreach (["series/$otherSeries/series.json", 'channels/c/programming.json', 'channels/c/../../../x', '..%2f..%2f.lock', 'channels/c/meta.json/../catalog.json'] as $path) {
        expect(404, view(client(), $b['share'], $path), $path);
    }
};

$tests['secrets and server internals are not served'] = static function (): void {
    foreach (['/.git/config', '/.gitignore', '/server/app/Config.php', '/server/db/migrations/001_accounts.sql', '/server/config/plans.php', '/server/tools/admin.php', '/server/service-account.json', '/channels/comedy-club/.publish/x.json'] as $path) {
        check(client()->get($path)['status'] === 404, "$path is served");
    }
    check(client()->get('/channels/channels.php')['status'] === 200, 'public pages still served');
};

$tests['roles limit what operators can do'] = static function (): void {
    $b = on_air('professional');
    $programmer = broadcaster();
    expect(200, $b['c']->post('/api/studio.php', ['action' => 'add_member', 'org_id' => $b['org'], 'email' => $programmer['email'], 'role' => 'programmer']), 'add');
    $as = ['c' => $programmer['c'], 'channel' => $b['channel']];
    expect(200, studio($as, 'publish'), 'programmer publishes');
    expect(403, add_video($as), 'programmer cannot add media');
    expect(403, studio($as, 'set_visibility', ['visibility' => 'unlisted']), 'programmer cannot share');
    $details = expect(200, $programmer['c']->get("/api/studio.php?action=channel&id={$b['channel']}"), 'details');
    check($details['viewers'] === [], 'viewer emails are owner-only');
    expect(200, $b['c']->post('/api/studio.php', ['action' => 'remove_member', 'org_id' => $b['org'], 'email' => $programmer['email']]), 'remove');
    expect(404, studio($as, 'publish'), 'removed operator');
};

$tests['plan channel limits hold under concurrent requests'] = static function (): void {
    $b = broadcaster();
    $mh = curl_multi_init();
    $handles = [];
    $cookie = 'curtv_session=' . $b['c']->cookie();
    for ($i = 0; $i < 8; $i++) {
        $h = curl_init(Config::get('CRVIDEO_BASE_URL') . '/api/studio.php');
        curl_setopt_array($h, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => $cookie,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $b['c']->csrf()],
            CURLOPT_POSTFIELDS => json_encode(['action' => 'create_channel', 'org_id' => $b['org'], 'name' => "C$i"]),
        ]);
        curl_multi_add_handle($mh, $h);
        $handles[] = $h;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running);
    $codes = array_map(static fn ($h) => curl_getinfo($h, CURLINFO_HTTP_CODE), $handles);
    $count = (int) Db::one('SELECT COUNT(*) n FROM channels c JOIN organizations o ON o.id = c.org_id WHERE o.public_id = ?', [$b['org']])['n'];
    check($count === 1, "limit bypassed: $count channels, codes " . implode(',', $codes));
};

$tests['paying and choosing public does not list a channel; approval does'] = static function (): void {
    $free = on_air();
    expect(403, studio($free, 'set_visibility', ['visibility' => 'public']), 'free plan');
    $b = on_air('independent');
    visibility($b, 'public');
    check(Channels::catalog() === [], 'listed without review');
    expect(404, view(client(), $b['channel']), 'watchable without review');
    Db::run("UPDATE channels SET review_state = 'approved' WHERE public_id = ?", [$b['channel']]);
    $listed = expect(200, client()->get('/api/catalog.php'), 'catalog')['channels'];
    check(array_column($listed, 'watch_key') === ['t-' . $b['channel']], 'not listed after approval');
    expect(200, view(client(), $b['channel']), 'anonymous watches a public channel');
    expect(404, view(client(), $b['share']), 'the unlisted link is not valid while public');
    Db::run("UPDATE organizations SET plan = 'personal' WHERE public_id = ?", [$b['org']]);
    check(Channels::catalog() === [], 'lapsed entitlement still listed');
    expect(404, view(client(), $b['channel']), 'lapsed entitlement still public');
    check(is_file(Orgs::workspace($b['org']) . '/channels/ch-' . substr($b['channel'], 0, 12) . '/schedule.json'), 'content must be kept');
    Db::run("UPDATE organizations SET plan = 'independent' WHERE public_id = ?", [$b['org']]);
    approve_items($b);
    expect(200, add_video($b, ['title' => 'Unreviewed', 'url' => 'https://media.example.test/new.mp4']), 'new media');
    expect(200, studio($b, 'publish'), 'publish');
    $items = expect(200, view(client(), $b['channel']), 'public')['blocks'][0]['items'];
    check(array_column($items, 'type') === ['video', 'gap'], 'unreviewed media must not air publicly: ' . json_encode($items));
    check(Channels::catalog() !== [], 'the channel stays listed');
};

$tests['suspended channels play for nobody'] = static function (): void {
    $b = on_air();
    visibility($b, 'unlisted');
    Db::run("UPDATE channels SET review_state = 'suspended' WHERE public_id = ?", [$b['channel']]);
    expect(404, view(client(), $b['share']), 'share link');
    expect(404, view($b['c'], $b['channel']), 'owner');
};

$tests['video input is validated and needs a rights attestation'] = static function (): void {
    $b = on_air();
    foreach ([
        ['url' => 'javascript:alert(1)'], ['url' => 'file:///etc/passwd.mp4'], ['url' => 'https://u:p@example.test/a.mp4'],
        ['url' => 'https://example.test/page.html'], ['url' => 'https://youtube.com/watch?v=short'],
        ['duration' => -1], ['duration' => 'long'], ['rights_attested' => false], ['rights_status' => 'unverified'],
    ] as $bad) {
        expect(400, add_video($b, $bad), json_encode($bad));
    }
    expect(200, add_video($b, ['url' => 'https://youtu.be/KfODG5REyss']), 'youtube');
};

$tests['recurring programming compiles with the existing publisher'] = static function (): void {
    $b = on_air();
    $series = 'ch-' . substr($b['channel'], 0, 12);
    $block = [
        'id' => 'nightly', 'type' => 'series', 'series_id' => $series, 'duration' => 3600,
        'recurrence' => ['frequency' => 'daily', 'time' => '20:00', 'timezone' => 'America/Los_Angeles'],
        'rotation' => ['mode' => 'sequential', 'loop' => true, 'anchor_date' => '2026-01-01'],
    ];
    expect(200, studio($b, 'save_programming', ['blocks' => [$block]]), 'save');
    check(expect(200, studio($b, 'publish'), 'publish')['mode'] === 'programmed', 'mode');
    visibility($b, 'unlisted');
    $schedule = expect(200, view(client(), $b['share']), 'schedule');
    check(!empty($schedule['programs']) && !isset($schedule['_publish']), 'compiled schedule');
    check(!is_file(Orgs::workspace($b['org']) . "/channels/$series/.announcer"), 'no announcer work for tenants');
};

$tests['an imported channel airs the same schedule and leaves the original alone'] = static function () use ($repo): void {
    $b = broadcaster('network');
    $before = hash_file('sha256', "$repo/channels/comedy-club/schedule.json");
    $id = import_legacy_channel($b['org'], 'comedy-club');
    $workspace = Orgs::workspace($b['org']);
    $original = json_decode((string) file_get_contents("$repo/channels/comedy-club/schedule.json"), true);
    $token = Db::one('SELECT share_token FROM channels WHERE public_id = ?', [$id])['share_token'];
    $served = expect(200, view(client(), $token), 'imported schedule');
    check($served['blocks'] == $original['blocks'], 'schedule differs');
    foreach (expect(200, view(client(), $token, 'channels/c/catalog.json'), 'catalog')['series'] as $entry) {
        expect(200, view(client(), $token, substr($entry['ref'], 6)), $entry['ref']);
    }
    // Recompiling the copy gives what recompiling the original would.
    $compile = static function (string $root) use ($repo): array {
        $r = admin_run_subprocess([PHP_BINARY, "$repo/channels/publish.php", 'comedy-club', "--channels-root=$root", '--days=2', '--window-start=2027-01-01']);
        check($r['exitCode'] === 0, $r['stderr']);
        return json_decode((string) file_get_contents("$root/comedy-club/schedule.json"), true)['blocks'];
    };
    $copy = Config::dataDir() . '/original';
    mkdir("$copy/channels", 0700, true);
    channel_admin_copy_tree("$repo/channels/comedy-club", "$copy/channels/comedy-club");
    @unlink("$copy/channels/comedy-club/announcer.json");
    symlink("$repo/series", "$copy/series");
    check($compile("$workspace/channels") == $compile("$copy/channels"), 'recompiled schedules differ');
    check(hash_file('sha256', "$repo/channels/comedy-club/schedule.json") === $before, 'original was modified');
};

$tests['someone else re-registering an unverified email cannot plant their password'] = static function (): void {
    $victim = client();
    $attacker = client();
    $reg = static fn (Client $c, string $pw) => $c->post('/api/auth.php', ['action' => 'register', 'email' => 'v@example.test', 'password' => $pw, 'display_name' => 'V']);
    expect(200, $reg($victim, 'victim password 1'), 'victim');
    expect(200, $reg($attacker, 'attacker password'), 'attacker');
    $token = mail_token('v@example.test', 'verify');
    expect(400, $victim->post('/api/auth.php', ['action' => 'verify', 'token' => $token, 'password' => 'victim password 1']), 'victim clicks the newest link');
    expect(401, $attacker->post('/api/auth.php', ['action' => 'login', 'email' => 'v@example.test', 'password' => 'attacker password']), 'attacker sign-in');
};

$tests['free accounts cannot multiply channels or probe for accounts'] = static function (): void {
    $b = broadcaster();
    $other = broadcaster();
    expect(403, $b['c']->post('/api/studio.php', ['action' => 'create_org', 'name' => 'second']), 'second free org');
    $add = static fn (string $email) => $b['c']->post('/api/studio.php', ['action' => 'add_member', 'org_id' => $b['org'], 'email' => $email, 'role' => 'programmer']);
    check($add($other['email'])['body'] === $add('nobody@example.test')['body'], 'reveals whether an account exists');
};

$tests['videos added later reach a programmed channel on the next publish'] = static function (): void {
    $b = on_air();
    $series = 'ch-' . substr($b['channel'], 0, 12);
    $block = [
        'id' => 'all-day', 'type' => 'series', 'series_id' => $series, 'duration' => 86400,
        'recurrence' => ['frequency' => 'daily', 'time' => '00:00', 'timezone' => 'UTC'],
        'rotation' => ['mode' => 'sequential', 'loop' => true, 'anchor_date' => '2026-01-01'],
        'packing' => ['enabled' => true, 'mode' => 'sequential'],
    ];
    expect(200, studio($b, 'save_programming', ['blocks' => [$block]]), 'save');
    expect(200, studio($b, 'publish'), 'first publish');
    expect(200, add_video($b, ['title' => 'Second']), 'add');
    expect(200, studio($b, 'publish'), 'second publish');
    $json = (string) file_get_contents(Orgs::workspace($b['org']) . "/channels/$series/schedule.json");
    check(str_contains($json, '"Second"'), 'the new video never airs');
};

$tests['broadcasters use the existing Studio endpoints, scoped to their organization'] = static function (): void {
    $a = on_air('professional');
    $b = on_air('professional');
    $slug = 'ch-' . substr($a['channel'], 0, 12);
    $list = expect(200, $a['c']->get("/server/channel-admin.php?action=list&org={$a['org']}"), 'own channels');
    check(array_column($list['channels'], 'id') === [$slug], 'only the organization\'s channels');
    check(array_column(expect(200, $a['c']->get("/server/series-admin.php?action=list&org={$a['org']}"), 'series')['series'], 'id') === [$slug], 'own series only');
    check(count(expect(200, $a['c']->get("/server/explorer-admin.php?action=series_index&org={$a['org']}"), 'explorer')['series']) === 1, 'explorer scope');
    foreach (['channel', 'series', 'announcer', 'bump'] as $name) {
        expect(404, $b['c']->get("/server/$name-admin.php?action=list&org={$a['org']}"), "$name cross-tenant");
    }
    expect(404, $b['c']->post("/server/channel-admin.php?org={$a['org']}", ['action' => 'publish', 'channel_id' => $slug]), 'cross-tenant publish');
    expect(400, $b['c']->post("/server/channel-admin.php?org={$b['org']}", ['action' => 'save_catalog', 'channel_id' => 'comedy-club', 'series_ids' => []]), 'house channel is out of reach');
    expect(403, $a['c']->post("/server/channel-admin.php?org={$a['org']}", ['action' => 'surprise']), 'unknown action');

    $bump = expect(200, $a['c']->post("/server/bump-admin.php?org={$a['org']}", ['action' => 'create', 'name' => 'Ours', 'background' => ['type' => 'color', 'color' => '#000']]), 'bump')['bump'];
    check(is_file(Orgs::workspace($a['org']) . "/bumps/{$bump['id']}.json") && !is_file(Config::REPO_ROOT . "/bumps/{$bump['id']}.json"), 'bump library is per organization');
    expect(200, $a['c']->post("/server/bump-admin.php?org={$a['org']}", ['action' => 'save_schedule', 'channel_id' => $slug, 'enabled' => true, 'rules' => [['bumpId' => $bump['id'], 'every' => 'hour', 'durationSeconds' => 15]]]), 'schedule bump');
    expect(200, $a['c']->post("/server/channel-admin.php?org={$a['org']}", ['action' => 'save_programming', 'channel_id' => $slug,
        'blocks' => [['id' => 'main', 'type' => 'series', 'recurrence' => ['frequency' => 'daily', 'time' => '00:00', 'timezone' => 'UTC'], 'duration' => 3600, 'series_id' => $slug, 'rotation' => ['mode' => 'sequential', 'loop' => true, 'anchor_date' => '2026-01-01']]]]), 'own programming');
    $published = expect(200, $a['c']->post("/server/channel-admin.php?org={$a['org']}", ['action' => 'publish', 'channel_id' => $slug, 'dry_run' => true]), 'own publish');
    check(($published['exitCode'] ?? 0) === 0 || !str_contains(json_encode($published), getenv('CRVIDEO_DATA_DIR') ?: '/nonexistent'), 'no server paths');
    check(!str_contains(json_encode($published), Orgs::workspace($a['org'])), 'workspace path scrubbed');
    visibility($a, 'unlisted');
    expect(200, view(client(), $a['share'], "bumps/{$bump['id']}.json"), 'viewer loads the scheduled bump');

    expect(200, $a['c']->get("/view.php/o-{$a['org']}/channels/$slug/schedule.json"), 'member reads the workspace');
    expect(200, $a['c']->get("/view.php/o-{$a['org']}/channels/channels.php"), 'member channel list');
    expect(404, $b['c']->get("/view.php/o-{$a['org']}/channels/$slug/schedule.json"), 'other tenant');
    expect(404, client()->get("/view.php/o-{$a['org']}/channels/$slug/schedule.json"), 'anonymous');

    $series = json_decode((string) file_get_contents(Orgs::workspace($a['org']) . "/series/$slug/series.json"), true);
    $saved = $a['c']->post("/server/series-admin.php?org={$a['org']}", ['action' => 'save_episode', 'series_id' => $slug, 'episode_id' => $series['episodes'][0]['id'], 'status' => 'disabled', 'rights_status' => 'own_work', 'rights_notes' => null]);
    expect(200, $saved, 'edit an episode');
};

$tests['broadcasters cannot choose announcer endpoints or writers'] = static function (): void {
    $a = on_air('professional');
    $slug = 'ch-' . substr($a['channel'], 0, 12);
    $config = ['enabled' => true, 'voice' => 'af_heart', 'types' => ['coming_up_next'],
        'tts' => ['provider' => 'kokoro-http', 'endpoint' => 'http://169.254.169.254'], 'writer' => ['provider' => 'mock', 'model' => '--dangerous'], 'mediaRoot' => '../..'];
    expect(200, $a['c']->post("/server/announcer-admin.php?org={$a['org']}", ['action' => 'save_config', 'channel_id' => $slug, 'config' => $config]), 'save');
    $saved = json_decode((string) file_get_contents(Orgs::workspace($a['org']) . "/channels/$slug/announcer.json"), true);
    check(!isset($saved['tts']) && $saved['writer'] === ['provider' => 'claude-cli'] && $saved['mediaRoot'] === "media/announcements/t/{$a['org']}", json_encode($saved));
    $free = on_air();
    $freeSlug = 'ch-' . substr($free['channel'], 0, 12);
    expect(403, $free['c']->post("/server/announcer-admin.php?org={$free['org']}", ['action' => 'generate_queue', 'channel_id' => $freeSlug]), 'no allowance on the free plan');
};

$tests['media can be edited, disabled, deleted and bulk imported by its owner only'] = static function (): void {
    $a = on_air();
    $b = on_air();
    $rights = ['rights_status' => 'own_work', 'rights_attested' => true];
    $added = expect(200, studio($a, 'import_videos', ['channel_id' => $a['channel'], 'videos' => [
        ['title' => 'HLS', 'url' => 'https://cdn.example.test/a/index.m3u8', 'duration' => 60, 'kind' => 'promo', 'tags' => 'x, y'] + $rights,
        ['title' => 'On Netflix', 'url' => 'https://www.netflix.com/title/1', 'duration' => 5400] + $rights,
        ['title' => 'Live desk', 'url' => 'https://live.example.test/s.m3u8', 'duration' => 3600, 'live' => true] + $rights,
    ]]), 'import');
    check($added['added'] === 3, 'three added');
    expect(400, studio($a, 'import_videos', ['channel_id' => $a['channel'], 'videos' => [['title' => 'ok', 'url' => 'https://e.test/a.mp4', 'duration' => 60] + $rights, ['title' => 'no rights', 'url' => 'https://e.test/b.mp4', 'duration' => 60]]]), 'all or nothing');
    $videos = expect(200, $a['c']->get("/api/studio.php?action=channel&id={$a['channel']}"), 'list')['videos'];
    check(count($videos) === 4 && array_column($videos, 'provider') === ['html5', 'hls', 'external', 'live'], json_encode(array_column($videos, 'provider')));
    expect(404, studio($b, 'update_videos', ['channel_id' => $a['channel'], 'video_ids' => [$videos[0]['id']], 'delete' => true]), 'cross-tenant delete');
    expect(404, studio($b, 'update_videos', ['channel_id' => $b['channel'], 'video_ids' => [$videos[0]['id']], 'delete' => true]), 'foreign video id');
    expect(200, studio($a, 'update_videos', ['channel_id' => $a['channel'], 'video_ids' => [$videos[0]['id']], 'status' => 'disabled']), 'disable');
    expect(200, studio($a, 'publish', ['channel_id' => $a['channel']]), 'publish');
    visibility($a, 'unlisted');
    $items = expect(200, view(client(), $a['share'], 'channels/c/schedule.json'), 'schedule')['blocks'][0]['items'];
    check(array_column($items, 'title') === ['HLS', 'On Netflix', 'Live desk'] && $items[1]['media_url'] === null && $items[2]['source']['provider'] === 'live', json_encode($items));
    expect(200, studio($a, 'update_videos', ['channel_id' => $a['channel'], 'video_ids' => [$videos[1]['id'], $videos[2]['id']], 'delete' => true]), 'bulk delete');
    check(count(expect(200, $a['c']->get("/api/studio.php?action=channel&id={$a['channel']}"), 'list')['videos']) === 2, 'two left');
};

$tests['publishes can be rolled back and scheduled'] = static function (): void {
    $a = on_air();
    expect(200, add_video($a, ['title' => 'Second']), 'second');
    expect(200, studio($a, 'publish', ['channel_id' => $a['channel']]), 'publish');
    $history = expect(200, $a['c']->get("/api/studio.php?action=channel&id={$a['channel']}"), 'list')['history'];
    check(count($history) === 2, 'two versions');
    $titles = static fn (): array => array_column(expect(200, $a['c']->get("/view.php/{$a['channel']}/channels/c/schedule.json"), 's')['blocks'][0]['items'], 'title');
    $lengths = [];
    foreach ($history as $h) {
        expect(200, studio($a, 'rollback', ['channel_id' => $a['channel'], 'version' => $h['version']]), 'rollback');
        $lengths[] = count($titles());
    }
    sort($lengths);
    check($lengths === [1, 2], 'each version restores');
    expect(404, studio($a, 'rollback', ['channel_id' => $a['channel'], 'version' => '../../x']), 'bad version');
    expect(400, studio($a, 'schedule_publish', ['channel_id' => $a['channel'], 'publish_at' => '2001-01-01T00:00:00Z']), 'past');
    expect(200, studio($a, 'schedule_publish', ['channel_id' => $a['channel'], 'publish_at' => gmdate('c', time() + 3600)]), 'schedule');
    Db::run('UPDATE scheduled_publishes SET publish_at = ?', [time() - 1]);
    check(Studio::runDuePublishes() === 1 && Studio::runDuePublishes() === 0, 'runs once');
    $job = Db::one('SELECT * FROM scheduled_publishes ORDER BY id DESC LIMIT 1');
    check($job['done_at'] !== null && $job['error'] === null, (string) $job['error']);
};

$tests['schedule checks find overlaps and gaps'] = static function (): void {
    $block = static fn (string $id, string $time, int $duration) => ['id' => $id, 'duration' => $duration, 'recurrence' => ['frequency' => 'daily', 'time' => $time, 'timezone' => 'UTC']];
    $full = ScheduleCheck::analyze([$block('am', '00:00', 43200), $block('pm', '12:00', 43200)]);
    check($full['conflicts'] === [] && $full['gaps'] === [], json_encode($full));
    $bad = ScheduleCheck::analyze([$block('a', '00:00', 7200), $block('b', '01:00', 3600)]);
    check(count($bad['conflicts']) === 7 && $bad['gaps'][0] === ['from' => 'Mon 02:00', 'to' => 'Tue 00:00'], json_encode($bad));
};

$tests['branding and logos are validated, and deleting a channel is owner-only'] = static function (): void {
    $a = on_air();
    visibility($a, 'unlisted');
    expect(200, studio($a, 'update_channel', ['channel_id' => $a['channel'], 'name' => 'Owl TV', 'description' => 'Late films', 'accent' => '#ff0000']), 'details');
    expect(400, studio($a, 'update_channel', ['channel_id' => $a['channel'], 'accent' => 'red;}']), 'bad colour');
    expect(400, studio($a, 'upload_logo', ['channel_id' => $a['channel'], 'data' => base64_encode('<svg onload=alert(1)>')]), 'svg');
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    $logo = expect(200, studio($a, 'upload_logo', ['channel_id' => $a['channel'], 'data' => $png]), 'logo')['logo'];
    $meta = expect(200, view(client(), $a['share'], 'channels/c/meta.json'), 'meta');
    check($meta['name'] === 'Owl TV' && $meta['logo'] === $logo && $meta['theme'] === ['accent' => '#ff0000'], json_encode($meta));
    $image = client()->get("/view.php/{$a['share']}/channels/c/$logo");
    check($image['status'] === 200 && str_starts_with($image['raw'] ?? '', "\x89PNG"), 'logo served');
    $b = broadcaster();
    expect(404, studio($b, 'delete_channel', ['channel_id' => $a['channel'], 'confirm_name' => 'Owl TV']), 'cross-tenant');
    expect(400, studio($a, 'delete_channel', ['channel_id' => $a['channel'], 'confirm_name' => 'wrong']), 'confirm');
    expect(200, studio($a, 'delete_channel', ['channel_id' => $a['channel'], 'confirm_name' => 'Owl TV']), 'delete');
    expect(404, view(client(), $a['share'], 'channels/c/schedule.json'), 'gone');
    check(count(glob(Orgs::workspace($a['org']) . '/trash/*') ?: []) === 1, 'files kept aside');
};

function square_state(?callable $change = null): array
{
    $file = getenv('FAKE_SQUARE_STATE');
    $s = json_decode((string) file_get_contents($file), true);
    if ($change !== null) {
        $change($s);
        file_put_contents($file, json_encode($s));
    }
    return $s;
}

/** Posts a signed (or deliberately mis-signed) webhook. */
function webhook(string $eventId, string $type, array $object, ?string $signature = null): array
{
    $event = ['event_id' => $eventId, 'type' => $type, 'data' => ['object' => $object]];
    $url = getenv('CRVIDEO_BASE_URL') . '/api/square-webhook.php';
    $signature ??= base64_encode(hash_hmac('sha256', $url . json_encode($event), 'test-signature-key', true));
    return client()->request('POST', '/api/square-webhook.php', $event, ["x-square-hmacsha256-signature: $signature"]);
}

function billing(array $b, string $action, array $data = []): array
{
    return $b['c']->post('/api/billing.php', ['action' => $action] + $data + ['org_id' => $b['org']]);
}

/** Simulates the buyer paying a checkout on Square. */
function pay_checkout(string $orderId, string $customer, string $sub, ?string $invoiceStatus = 'PAID'): void
{
    square_state(static function (array &$s) use ($orderId, $customer, $sub, $invoiceStatus): void {
        $s['orders'][$orderId]['tenders'] = [['payment_id' => "PAY$sub"]];
        $s['payments']["PAY$sub"] = ['customer_id' => $customer, 'order_id' => $orderId];
        $s['subscriptions'][$sub] = ['id' => $sub, 'customer_id' => $customer, 'status' => 'ACTIVE', 'plan_variation_id' => $s['orders'][$orderId]['variation'],
            'created_at' => gmdate('c'), 'charged_through_date' => gmdate('Y-m-d', time() + 30 * 86400), 'invoice_ids' => ["INV$sub"]];
        $s['invoices']["INV$sub"] = ['status' => $invoiceStatus, 'payment_requests' => [['due_date' => gmdate('Y-m-d', time() - 86400)]]];
    });
}

function plan_of(array $b): string
{
    return Db::one('SELECT plan FROM organizations WHERE public_id = ?', [$b['org']])['plan'];
}

$tests['square: checkout, signed webhooks, duplicates, upgrade and cancel drive entitlements'] = static function (): void {
    file_put_contents(getenv('FAKE_SQUARE_STATE'), json_encode(['n' => 0, 'orders' => [], 'subscriptions' => [], 'invoices' => [], 'payments' => []]));
    Billing::setupCatalog();
    check(Billing::setupCatalog() === [], 'setup repeats safely');
    $a = broadcaster();
    $other = broadcaster();
    expect(404, billing($other, 'checkout', ['org_id' => $a['org'], 'plan' => 'independent']), 'not your organization');
    expect(400, billing($a, 'checkout', ['plan' => 'personal']), 'free plan has no checkout');
    $url = expect(200, billing($a, 'checkout', ['plan' => 'independent']), 'checkout')['url'];
    $order = basename($url);
    check(plan_of($a) === 'personal', 'a checkout alone grants nothing');
    pay_checkout($order, 'CUST1', 'SUB1');
    $payment = ['payment' => ['order_id' => $order, 'customer_id' => 'CUST1']];
    expect(401, webhook('e1', 'payment.updated', $payment, 'forged'), 'bad signature');
    check(plan_of($a) === 'personal', 'forged event changes nothing');
    check(expect(200, webhook('e1', 'payment.updated', $payment), 'event')['result'] === 'processed', 'processed');
    check(plan_of($a) === 'independent', plan_of($a));
    $audits = Db::one("SELECT COUNT(*) AS n FROM audit_log WHERE action = 'billing.plan'")['n'];
    check(expect(200, webhook('e1', 'payment.updated', $payment), 'replay')['result'] === 'duplicate', 'duplicate ignored');
    check(Db::one("SELECT COUNT(*) AS n FROM audit_log WHERE action = 'billing.plan'")['n'] === $audits, 'no second change');
    expect(409, billing($a, 'checkout', ['plan' => 'network']), 'already subscribed');

    expect(200, billing($a, 'change_plan', ['plan' => 'professional']), 'upgrade');
    check(plan_of($a) === 'professional', plan_of($a));
    expect(200, billing($a, 'cancel'), 'cancel');
    check(plan_of($a) === 'professional', 'paid-through access remains');
    square_state(static function (array &$s): void {
        $s['subscriptions']['SUB1']['status'] = 'CANCELED';
        $s['subscriptions']['SUB1']['charged_through_date'] = gmdate('Y-m-d', time() - 86400);
    });
    expect(200, webhook('e2', 'subscription.updated', ['subscription' => ['id' => 'SUB1', 'customer_id' => 'CUST1']]), 'ended');
    check(plan_of($a) === 'personal', plan_of($a));

    // The same payer buying for a second organization does not move the first one's subscription.
    $url = expect(200, billing($other, 'checkout', ['plan' => 'independent']), 'second org')['url'];
    pay_checkout(basename($url), 'CUST1', 'SUB2');
    expect(200, billing($other, 'refresh'), 'refresh');
    check(plan_of($other) === 'independent' && plan_of($a) === 'personal', plan_of($other) . '/' . plan_of($a));
};

$tests['square: a subscription is found by the owner email when the order names no payer'] = static function (): void {
    file_put_contents(getenv('FAKE_SQUARE_STATE'), json_encode(['n' => 200, 'orders' => [], 'subscriptions' => [], 'invoices' => [], 'payments' => []]));
    $a = broadcaster();
    $order = basename(expect(200, billing($a, 'checkout', ['plan' => 'independent']), 'checkout')['url']);
    $email = Db::one('SELECT u.email FROM users u JOIN memberships m ON m.user_id = u.id JOIN organizations o ON o.id = m.org_id WHERE o.public_id = ?', [$a['org']])['email'];
    expect(200, billing($a, 'refresh'), 'unpaid');
    check(plan_of($a) === 'personal', 'nothing yet');
    pay_checkout($order, 'CUSTMAIL', 'SUBMAIL');
    square_state(static function (array &$s) use ($order, $email): void {
        $s['orders'][$order]['tenders'] = [];
        $s['customers'] = [['id' => 'CUSTMAIL', 'email_address' => $email]];
    });
    expect(200, billing($a, 'refresh'), 'refresh');
    check(plan_of($a) === 'independent', plan_of($a));
};

$tests['square: a failed payment has a grace period, deletes nothing, and overrides are audited'] = static function (): void {
    file_put_contents(getenv('FAKE_SQUARE_STATE'), json_encode(['n' => 100, 'orders' => [], 'subscriptions' => [], 'invoices' => [], 'payments' => []]));
    $a = broadcaster();
    $order = basename(expect(200, billing($a, 'checkout', ['plan' => 'professional']), 'checkout')['url']);
    pay_checkout($order, 'CUST9', 'SUB9', 'UNPAID');
    expect(200, billing($a, 'refresh'), 'refresh');
    check(plan_of($a) === 'professional', 'grace keeps the plan');
    foreach (['One', 'Two'] as $name) {
        expect(200, $a['c']->post('/api/studio.php', ['action' => 'create_channel', 'org_id' => $a['org'], 'name' => $name]), $name);
    }
    check(expect(200, $a['c']->get("/api/billing.php?action=status&org_id={$a['org']}"), 'status')['past_due_until'] > time(), 'warns');
    Db::run('UPDATE org_billing SET past_due_since = ? WHERE subscription_id = ?', [time() - 30 * 86400, 'SUB9']);
    Billing::reconcile();
    check(plan_of($a) === 'personal', 'grace expired');
    check(Db::one('SELECT COUNT(*) AS n FROM channels c JOIN organizations o ON o.id = c.org_id WHERE o.public_id = ?', [$a['org']])['n'] === 2, 'nothing deleted');
    expect(403, $a['c']->post('/api/studio.php', ['action' => 'create_channel', 'org_id' => $a['org'], 'name' => 'Three']), 'over the free limit');

    $orgId = (int) Db::one('SELECT id FROM organizations WHERE public_id = ?', [$a['org']])['id'];
    Billing::override($orgId, 'network', time() + 3600, 'founding broadcaster');
    check(plan_of($a) === 'network', 'complimentary access');
    check(Db::one("SELECT COUNT(*) AS n FROM audit_log WHERE action = 'billing.override' AND org_id = ?", [$orgId])['n'] === 1, 'audited');
    Db::run('UPDATE org_billing SET override_until = ? WHERE org_id = ?', [time() - 1, $orgId]);
    Billing::reconcile();
    check(plan_of($a) === 'personal', 'override expired');
};

$tests['S3 request signing matches the published AWS example'] = static function (): void {
    $s3 = new S3('https://s3.amazonaws.com', 'examplebucket', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', true);
    $url = $s3->presign('GET', 'test.txt', 86400, [], [], 1369353600);
    check(str_ends_with($url, 'aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404'), $url);
};

/** PUT as a browser would, straight to the bucket. Returns [status, etag]. */
function bucket_put(string $url, string $body, ?string $type = null): array
{
    $ch = curl_init($url);
    $etag = null;
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [$type === null ? 'Content-Type:' : "Content-Type: $type", 'Expect:'],
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$etag) {
            if (stripos($line, 'etag:') === 0) {
                $etag = trim(substr($line, 5));
            }
            return strlen($line);
        }]);
    curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $etag];
}

function storage(array $b, string $action, array $data = []): array
{
    return $b['c']->post('/api/storage.php', ['action' => $action] + $data + ['org_id' => $b['org']]);
}

function video_bytes(string $codec = 'libvpx'): string
{
    $file = sys_get_temp_dir() . '/curtv-clip-' . bin2hex(random_bytes(4)) . '.webm';
    exec('ffmpeg -y -loglevel error -f lavfi -i testsrc=size=160x90:rate=10 -t 12 -c:v ' . $codec . ' -b:v 60k ' . escapeshellarg($file));
    $bytes = (string) file_get_contents($file);
    unlink($file);
    return $bytes;
}

if (getenv('CRVIDEO_R2_ENDPOINT')) {
    $tests['managed uploads go to the bucket, are verified, inspected, delivered and counted'] = static function (): void {
        for ($i = 0; $i < 100 && S3::fromConfig()->send('PUT', '')['status'] >= 500; $i++) {
            usleep(100000);
        }
        $a = on_air();
        expect(403, storage($a, 'begin', ['filename' => 'a.webm', 'size' => 1000]), 'no storage plan');
        $orgId = (int) Db::one('SELECT id FROM organizations WHERE public_id = ?', [$a['org']])['id'];
        Billing::override($orgId, 'storage_100', null, 'test');
        $bytes = video_bytes();
        expect(400, storage($a, 'begin', ['filename' => 'a.exe', 'size' => 10]), 'type');
        $up = expect(200, storage($a, 'begin', ['filename' => 'clip.webm', 'size' => strlen($bytes)]), 'begin');
        expect(409, storage($a, 'complete', ['asset' => $up['asset']]), 'nothing there yet');
        check(bucket_put($up['url'], $bytes . 'extra', $up['content_type'])[0] === 403, 'a larger file than announced is refused by the bucket');
        check(bucket_put($up['url'], $bytes, $up['content_type'])[0] === 200, 'upload');
        $b = broadcaster();
        expect(404, storage($b, 'complete', ['asset' => $up['asset']]), 'cross-tenant complete');
        expect(404, storage($b, 'delete', ['asset' => $up['asset']]), 'cross-tenant delete');
        expect(200, storage($a, 'complete', ['asset' => $up['asset']]), 'complete');
        expect(404, studio($a, 'add_video', ['asset' => $up['asset'], 'title' => 'Early', 'rights_status' => 'own_work', 'rights_attested' => true]), 'not before inspection');
        check(Storage::inspect() === 1, 'inspected');
        $d = expect(200, $a['c']->get("/api/storage.php?action=dashboard&org_id={$a['org']}"), 'dashboard');
        check($d['files'][0]['status'] === 'ready' && $d['files'][0]['duration'] === 12 && $d['files'][0]['width'] === 160, json_encode($d['files']));
        check($d['used'] > strlen($bytes) && isset($d['by_kind']['thumbnail']), 'thumbnail counted');

        expect(404, studio($b, 'add_video', ['asset' => $up['asset'], 'title' => 'Stolen', 'rights_status' => 'own_work', 'rights_attested' => true]), 'another tenant cannot use it');
        expect(200, studio($a, 'add_video', ['asset' => $up['asset'], 'title' => 'Cloud clip', 'rights_status' => 'own_work', 'rights_attested' => true]), 'add');
        expect(200, studio($a, 'publish'), 'publish');
        visibility($a, 'unlisted');
        $items = expect(200, view(client(), $a['share']), 'schedule')['blocks'][0]['items'];
        $media = $items[1]['media_url'];
        check(str_contains($media, "/media.php/{$a['share']}/{$up['asset']}.webm"), $media);
        $redirect = file_get_contents($media, false, stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true]]));
        $location = current(array_filter($http_response_header, static fn ($h) => stripos($h, 'location:') === 0));
        check($location !== false && str_contains($location, 'X-Amz-Signature'), 'redirects to a signed URL');
        $signed = trim(substr($location, 9));
        $head = file_get_contents($signed, false, stream_context_create(['http' => ['header' => 'Range: bytes=0-3', 'ignore_errors' => true]]));
        check(str_contains($http_response_header[0], '206') && $head === substr($bytes, 0, 4), 'range request served by the bucket');
        check(file_get_contents(strtok($signed, '?'), false, stream_context_create(['http' => ['ignore_errors' => true]])) !== $bytes, 'objects are not public');

        visibility($a, 'private');
        expect(404, client()->get(parse_url($media, PHP_URL_PATH)), 'private again: the media link stops working');
        expect(409, storage($a, 'delete', ['asset' => $up['asset']]), 'in use');
        expect(200, storage($a, 'delete', ['asset' => $up['asset'], 'force' => true]), 'delete');
        check(expect(200, $a['c']->get("/api/storage.php?action=dashboard&org_id={$a['org']}"), 'd')['used'] === 0, 'released');
    };

    $tests['storage quota cannot be exceeded by parallel reservations; multipart, bad files and reconciliation'] = static function (): void {
        $a = broadcaster();
        $orgId = (int) Db::one('SELECT id FROM organizations WHERE public_id = ?', [$a['org']])['id'];
        Billing::override($orgId, 'storage_100', null, 'test');
        $csrf = $a['c']->csrf();
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 6; $i++) {
            $ch = curl_init(getenv('CRVIDEO_BASE_URL') . '/api/storage.php');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $csrf", 'Cookie: curtv_session=' . $a['c']->cookie()],
                CURLOPT_POSTFIELDS => json_encode(['action' => 'begin', 'org_id' => $a['org'], 'filename' => 'big.mp4', 'size' => 40 * 1000 ** 3])]);
            curl_multi_add_handle($multi, $ch);
            $handles[] = $ch;
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running);
        $codes = array_count_values(array_map(static fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles));
        check(($codes[200] ?? 0) === 2 && ($codes[403] ?? 0) === 4, '100 GB holds two 40 GB reservations: ' . json_encode($codes));
        Db::run('UPDATE media_assets SET expires_at = 0 WHERE org_id = ?', [$orgId]);
        check(Storage::expire() === 2 && expect(200, $a['c']->get("/api/storage.php?action=dashboard&org_id={$a['org']}"), 'd')['used'] === 0, 'abandoned reservations released');

        $size = Storage::PART_SIZE * 2 + 1234;
        $data = random_bytes($size);
        $up = expect(200, storage($a, 'begin', ['filename' => 'noise.mp4', 'size' => $size]), 'multipart begin');
        check($up['parts'] === 3, 'three parts');
        $parts = [];
        foreach ([2, 1, 3] as $n) {
            $url = expect(200, storage($a, 'part_url', ['asset' => $up['asset'], 'part' => $n]), 'part url')['url'];
            [$code, $etag] = bucket_put($url, substr($data, ($n - 1) * Storage::PART_SIZE, Storage::PART_SIZE));
            check($code === 200, "part $n: $code");
            $parts[] = ['number' => $n, 'etag' => $etag];
        }
        expect(200, storage($a, 'complete', ['asset' => $up['asset'], 'parts' => $parts]), 'complete');
        check(Storage::inspect() === 1, 'inspected');
        $file = expect(200, $a['c']->get("/api/storage.php?action=dashboard&org_id={$a['org']}"), 'd')['files'][0];
        check($file['bytes'] === $size && $file['status'] === 'rejected', 'random bytes are not a video: ' . json_encode($file));

        S3::fromConfig()->put("orgs/{$a['org']}/orphan/source.mp4", 'x', 'video/mp4');
        check(Storage::reconcile()['orphans_deleted'] === 1, 'orphan removed');
        check(S3::fromConfig()->head("orgs/{$a['org']}/orphan/source.mp4") === null, 'gone');
    };
}

function reviewer(string $role = 'reviewer'): array
{
    $b = broadcaster();
    Db::run('UPDATE users u JOIN memberships m ON m.user_id = u.id JOIN organizations o ON o.id = m.org_id SET u.platform_role = ? WHERE o.public_id = ?', [$role, $b['org']]);
    return $b;
}

function approve_items(array $b): void
{
    Db::run("UPDATE content_items i JOIN organizations o ON o.id = i.org_id SET i.state = 'approved' WHERE o.public_id = ?", [$b['org']]);
}

$tests['review: only approved media airs publicly; reviewers decide, broadcasters cannot'] = static function (): void {
    $b = on_air('independent');
    expect(200, add_video($b, ['title' => 'Filler', 'url' => 'https://media.example.test/filler.mp4', 'duration' => 30, 'kind' => 'filler']), 'filler');
    expect(200, studio($b, 'publish'), 'publish');
    visibility($b, 'public');
    $r = reviewer();
    expect(403, $b['c']->post('/api/admin.php', ['action' => 'review_channel', 'id' => $b['channel'], 'state' => 'approved']), 'broadcaster cannot approve');
    expect(403, $b['c']->get('/api/admin.php?action=queue'), 'broadcaster cannot see the queue');
    expect(403, $r['c']->post('/api/admin.php', ['action' => 'set_plan', 'org_id' => $b['org'], 'plan' => 'network', 'note' => 'x']), 'reviewer is not an admin');
    expect(403, $r['c']->get('/api/admin.php?action=audit'), 'audit is admin only');
    $queue = expect(200, $r['c']->get('/api/admin.php?action=queue'), 'queue');
    $items = array_column($queue['items'], 'id', 'title');
    check(isset($items['Film'], $items['Filler']), 'media queued');
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'review_channel', 'id' => $b['channel'], 'state' => 'approved']), 'approve channel');
    $schedule = static fn (): array => expect(200, view(client(), $b['channel']), 'schedule')['blocks'][0]['items'];
    check(array_column($schedule(), 'type') === ['gap', 'gap'], 'nothing approved yet');
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'review_item', 'id' => $items['Filler'], 'state' => 'approved']), 'approve filler');
    check(array_column($schedule(), 'title') === ['Filler', 'Filler'], 'approved filler substitutes: ' . json_encode($schedule()));
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'review_item', 'id' => $items['Film'], 'state' => 'approved']), 'approve film');
    expect(200, studio($b, 'update_videos', ['video_ids' => [expect(200, $b['c']->get("/api/studio.php?action=channel&id={$b['channel']}"), 'l')['videos'][0]['id']], 'title' => 'Renamed after review']), 'rename');
    expect(200, studio($b, 'publish'), 'republish');
    check($schedule()[0]['title'] === 'Film', 'public sees the reviewed title');
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'review_item', 'id' => $items['Film'], 'state' => 'restricted']), 'restrict');
    check($schedule()[0]['title'] === 'Filler', 'restricted media is off public air');
};

$tests['takedown blocks media on every channel; counter-notice, restore and repeat infringers'] = static function (): void {
    $a = on_air('independent');
    $b = on_air();
    visibility($a, 'unlisted');
    visibility($b, 'unlisted');
    $r = reviewer();
    $report = expect(200, client()->request('POST', '/api/report.php', ['type' => 'copyright', 'name' => 'Rights Owner', 'email' => 'owner@example.test',
        'link' => "https://x.test/channels/watch.html?ch={$a['share']}", 'media' => 'https://media.example.test/film.mp4', 'description' => 'Mine.', 'good_faith' => true]), 'report');
    expect(400, client()->request('POST', '/api/report.php', ['type' => 'copyright', 'name' => 'x', 'email' => 'x@example.test', 'link' => 'l', 'description' => 'd']), 'needs statement');
    $c = expect(200, $r['c']->get('/api/admin.php?action=queue'), 'queue')['complaints'];
    $mine = array_values(array_filter($c, static fn ($x) => $x['public_id'] === $report['reference']))[0];
    check($mine['channel_name'] === 'Night Owl', 'channel found from the link');
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'complaint', 'id' => $mine['id'], 'status' => 'actioned', 'note' => 'Removed.']), 'takedown');
    foreach ([$a, $b] as $x) {
        check(expect(200, view(client(), $x['share']), 's')['blocks'][0]['items'][0]['type'] === 'gap', 'blocked everywhere');
        check(expect(200, view(client(), $x['share'], 'series/ch-' . substr($x['channel'], 0, 12) . '/series.json'), 'series')['episodes'] === [], 'not in the series either');
    }
    expect(403, add_video($a, ['title' => 'Again', 'url' => 'https://MEDIA.example.test/film.mp4#t=1']), 'cannot re-add');
    $reports = expect(200, $a['c']->get("/api/studio.php?action=reports&org_id={$a['org']}"), 'reports')['reports'];
    check(count($reports) === 1 && !isset($reports[0]['claimant_email']), 'owner sees it without the reporter\'s details');
    expect(404, studio($b, 'counter_notice', ['org_id' => $b['org'], 'reference' => $report['reference'], 'statement' => 's', 'good_faith' => true]), 'not their report');
    expect(200, studio($a, 'counter_notice', ['org_id' => $a['org'], 'reference' => $report['reference'], 'statement' => 'I made it.', 'good_faith' => true]), 'counter');
    expect(200, $r['c']->post('/api/admin.php', ['action' => 'complaint', 'id' => $mine['id'], 'status' => 'restored', 'note' => 'Restored.']), 'restore');
    check(expect(200, view(client(), $a['share']), 's')['blocks'][0]['items'][0]['type'] === 'video', 'restored');

    for ($i = 1; $i <= 3; $i++) {
        Complaints::submit(['type' => 'copyright', 'name' => 'n', 'email' => 'n@example.test', 'link' => $a['channel'], 'media' => "https://media.example.test/$i.mp4", 'description' => 'd', 'good_faith' => true]);
        Db::run('DELETE FROM rate_limits');
        $id = (int) Db::one('SELECT MAX(id) AS id FROM complaints')['id'];
        expect(200, $r['c']->post('/api/admin.php', ['action' => 'complaint', 'id' => $id, 'status' => 'actioned', 'note' => 'n']), "strike $i");
    }
    check(Db::one('SELECT review_state FROM channels WHERE public_id = ?', [$a['channel']])['review_state'] === 'suspended', 'repeat infringer suspended');
    expect(404, view(client(), $a['share']), 'suspended channel is off air');
};

$tests['outbound checks refuse private and local addresses'] = static function (): void {
    foreach (['127.0.0.1', '10.1.2.3', '192.168.0.1', '169.254.169.254', '100.64.0.1', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '0.0.0.0'] as $ip) {
        check(!SafeFetch::isPublicIp($ip), $ip);
    }
    check(SafeFetch::isPublicIp('93.184.216.34') && SafeFetch::isPublicIp('2606:4700::1111'), 'public addresses allowed');
    foreach (['file:///etc/passwd', 'http://127.0.0.1/', 'http://localhost/', 'http://[::1]/', 'http://example.com:22/', 'http://user:pw@example.com/', 'gopher://x/', 'http://2130706433/'] as $url) {
        try {
            SafeFetch::check($url);
            check(false, "allowed $url");
        } catch (ApiError) {
        }
    }
};

$tests['a changed source goes back to review'] = static function (): void {
    $b = on_air('independent');
    approve_items($b);
    $signature = 'aaa';
    $check = static function () use (&$signature): int {
        Db::run('UPDATE content_items SET checked_at = 0');
        return Moderation::revalidate(100, static function () use (&$signature): string {
            return hash('sha256', $signature);
        });
    };
    check($check() === 0 && $check() === 0, 'unchanged');
    $signature = 'bbb';
    check($check() >= 1, 'change noticed');
    check(Db::one('SELECT i.state FROM content_items i JOIN organizations o ON o.id = i.org_id WHERE o.public_id = ?', [$b['org']])['state'] === 'pending', 'pending again');
};

$tests['catalog search, curated lineups and viewer lineup sync'] = static function (): void {
    $b = on_air('independent');
    expect(200, studio($b, 'update_channel', ['name' => 'Silent Cinema Hour', 'description' => 'Restored silent films', 'category' => 'Film', 'tags' => 'silent, classics']), 'details');
    visibility($b, 'public');
    $admin = reviewer('admin');
    expect(200, $admin['c']->post('/api/admin.php', ['action' => 'review_channel', 'id' => $b['channel'], 'state' => 'approved']), 'approve');
    expect(200, $admin['c']->post('/api/admin.php', ['action' => 'feature', 'id' => $b['channel'], 'featured' => true]), 'feature');
    expect(200, $admin['c']->post('/api/admin.php', ['action' => 'lineup', 'kind' => 'default', 'region' => 'US', 'name' => 'US default', 'channels' => ['t-' . $b['channel'], 'science']]), 'default');
    $find = static fn (string $q): array => array_column(expect(200, client()->get('/api/catalog.php?' . $q), 'catalog')['channels'], 'name');
    check($find('q=silent+restored') === ['Silent Cinema Hour'] && $find('q=classics') !== [] && $find('q=westerns') === [] && $find('category=film') !== [], 'search');
    check(in_array($b['channel'], expect(200, client()->get('/api/catalog.php'), 'c')['featured'], true), 'featured');
    check(expect(200, client()->get('/api/catalog.php?action=default&region=US'), 'd')['lineup']['channels'][1] === 'science', 'regional default');
    check(expect(200, client()->get('/api/catalog.php?action=default&region=FR'), 'd')['lineup'] === null, 'no lineup for the region');
    $viewer = broadcaster();
    expect(200, $viewer['c']->post('/api/lineup.php', ['action' => 'save', 'channels' => ['science', 't-' . $b['channel']], 'favorites' => ['science']]), 'save');
    check(expect(200, $viewer['c']->get('/api/lineup.php?action=get'), 'mine')['lineup']['favorites'] === ['science'], 'synced');
    expect(400, $viewer['c']->post('/api/lineup.php', ['action' => 'save', 'channels' => ['../x']]), 'bad id');
    expect(401, client()->get('/api/lineup.php?action=get'), 'account only');
};

$tests['analytics: anonymous aggregate counts, plan-gated reports and CSV'] = static function (): void {
    $b = on_air('professional');
    visibility($b, 'unlisted');
    $send = static fn (array $e) => client()->request('POST', '/api/metrics.php', $e + ['session' => str_repeat('a', 32), 'channel' => 't-' . $b['share']]);
    expect(204, $send(['event' => 'tune', 'program' => '=Film']), 'tune');
    expect(204, $send(['event' => 'beat', 'program' => '=Film']), 'beat');
    expect(204, $send(['event' => 'beat', 'program' => '=Film']), 'repeat in the same minute');
    expect(204, $send(['event' => 'error']), 'error');
    expect(400, $send(['event' => 'nope']), 'bad event');
    expect(400, $send(['event' => 'tune', 'channel' => 't-' . str_repeat('0', 32)]), 'unknown channel');
    $r = expect(200, $b['c']->get("/api/studio.php?action=analytics&id={$b['channel']}&period=daily"), 'report')['report'];
    check($r['tune_ins'] === 1 && $r['minutes'] === 1 && $r['viewing_sessions'] === 1 && $r['playback_errors'] === 1 && $r['peak_concurrent'] === 1, json_encode($r));
    $csv = $b['c']->get("/api/export.php?id={$b['channel']}&period=daily");
    check($csv['status'] === 200 && str_contains($csv['raw'], "'=Film"), 'CSV neutralises formulas: ' . $csv['raw']);
    $free = on_air();
    expect(403, $free['c']->get("/api/studio.php?action=analytics&id={$free['channel']}"), 'personal plan');
    expect(404, $free['c']->get("/api/studio.php?action=analytics&id={$b['channel']}"), 'other tenant');
    expect(401, client()->get("/api/export.php?id={$b['channel']}"), 'anonymous');
    check(!str_contains(json_encode(Db::all('SELECT * FROM metrics_sessions')), str_repeat('a', 32)), 'session ids are hashed');
};

$tests['XMLTV guide import is scoped, bounded and refuses entities'] = static function (): void {
    $b = on_air('independent');
    $start = gmdate('YmdHis', time() + 3600) . ' +0000';
    $stop = gmdate('YmdHis', time() + 7200) . ' +0000';
    $xml = "<?xml version=\"1.0\"?><!DOCTYPE tv SYSTEM \"xmltv.dtd\"><tv><programme channel=\"one\" start=\"$start\" stop=\"$stop\"><title>Evening News</title><desc>Today.</desc></programme></tv>";
    check(expect(200, studio($b, 'import_guide', ['xmltv' => $xml]), 'import')['programmes'] === 1, 'count');
    visibility($b, 'unlisted');
    check(expect(200, view(client(), $b['share'], 'channels/c/meta.json'), 'meta')['guide'] === 'guide.json', 'meta points at the guide');
    check(expect(200, view(client(), $b['share'], 'channels/c/guide.json'), 'guide')['programmes'][0]['title'] === 'Evening News', 'served');
    $large = str_replace('<desc>Today.</desc>', '<desc>' . str_repeat('x', 500000) . '</desc>', $xml);
    expect(200, studio($b, 'import_guide', ['xmltv' => $large]), 'a large guide file');
    expect(400, studio($b, 'import_guide', ['xmltv' => '<!DOCTYPE tv [<!ENTITY x SYSTEM "file:///etc/passwd">]><tv/>']), 'entities');
    expect(400, studio($b, 'import_guide', ['xmltv' => '<html/>']), 'not xmltv');
    expect(404, studio(on_air(), 'import_guide', ['channel_id' => $b['channel'], 'xmltv' => $xml]), 'other tenant');
};

$tests['health is for administrators and reports cron'] = static function (): void {
    expect(403, reviewer()['c']->get('/api/admin.php?action=health'), 'reviewer');
    Health::heartbeat(false);
    $h = expect(200, reviewer('admin')['c']->get('/api/admin.php?action=health'), 'health');
    check($h['checks']['cron_ran_recently'] === true && $h['checks']['data_directory_writable'] === true, json_encode($h));
};

$tests['security sweep: private APIs refuse anonymous callers and internals are not served'] = static function (): void {
    $public = ['auth', 'blocklist', 'catalog', 'metrics', 'report', 'square-webhook'];
    foreach (glob(__DIR__ . '/../../../api/*.php') as $file) {
        $name = basename($file, '.php');
        if (!in_array($name, $public, true)) {
            expect(401, client()->get("/api/$name.php?action=overview"), "$name GET");
            $post = client()->request('POST', "/api/$name.php", ['action' => 'x']);
            check(in_array($post['status'], [401, 403], true), "$name POST returned {$post['status']}");
        }
    }
    foreach (['/server/app/Config.php', '/server/config.local.php', '/server/db/migrations/001_accounts.sql', '/server/tools/backup.php',
        '/.git/config', '/server/app/tests/run-tests.php', '/tests/e2e/smoke.js', '/.github/workflows/ci.yml'] as $path) {
        expect(404, client()->get($path), $path);
    }
};

$filter = $argv[1] ?? '';
$passed = $failed = 0;
foreach ($tests as $name => $test) {
    if ($filter !== '' && !str_contains($name, $filter)) {
        continue;
    }
    try {
        Db::run('DELETE FROM rate_limits');
        $test();
        echo "PASS  $name\n";
        $passed++;
    } catch (Throwable $e) {
        echo "FAIL  $name\n      {$e->getMessage()}\n";
        $failed++;
    }
}
echo "\n" . ($passed + $failed) . " tests, $passed passed, $failed failed.\n";
if ($failed > 0) {
    echo (string) file_get_contents("$tmp/server.log", false, null, max(0, filesize("$tmp/server.log") - 3000));
}
exit($failed > 0 ? 1 : 0);
