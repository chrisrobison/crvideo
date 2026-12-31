#!/usr/bin/env php
<?php
// Backs up the database and tenant workspaces. See docs/deployment.md.
//   php server/tools/backup.php <destination directory> [days to keep, default 14]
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
$dest = rtrim($argv[1] ?? '', '/');
$keep = max(1, (int) ($argv[2] ?? 14));
$dest !== '' || $fail('Usage: backup.php <destination directory> [days]');
is_dir($dest) || mkdir($dest, 0700, true) || $fail('Cannot create the destination.');
$dest = (string) realpath($dest);
$data = Config::dataDir();
foreach ([(string) realpath(Config::REPO_ROOT), $data] as $forbidden) {
    !str_starts_with("$dest/", "$forbidden/") || $fail('The destination must be outside the web root and the data directory.');
}

umask(0077);
$dsn = Config::require('CRVIDEO_DB_DSN');
$part = static fn (string $name, string $default = ''): string => preg_match("/$name=([^;]+)/", $dsn, $m) === 1 ? $m[1] : $default;
$database = $part('dbname');
$database !== '' || $fail('The DSN has no dbname.');
$connection = $part('unix_socket') !== ''
    ? ['--socket=' . $part('unix_socket')]
    : ['--protocol=TCP', '--host=' . $part('host', '127.0.0.1'), '--port=' . $part('port', '3306')];

$stamp = gmdate('Ymd-His');
$sql = "$dest/db-$stamp.sql";
$files = "$dest/data-$stamp.tar.gz";
$run = static function (array $command, array $env = []) use ($fail): void {
    $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
    $error = stream_get_contents($pipes[2]);
    proc_close($process) === 0 || $fail("{$command[0]} failed: $error");
};
// The password goes through the environment so it is not visible in the process list.
$run(['mysqldump', ...$connection, '--user=' . Config::get('CRVIDEO_DB_USER', ''), '--single-transaction', '--no-tablespaces', "--result-file=$sql.tmp", $database],
    ['MYSQL_PWD' => (string) Config::get('CRVIDEO_DB_PASSWORD', '')]);
rename("$sql.tmp", $sql);
$run(['tar', '-czf', "$files.tmp", '-C', $data, '--exclude=./mail', '.']);
rename("$files.tmp", $files);

foreach (glob("$dest/{db,data}-*", GLOB_BRACE) ?: [] as $old) {
    if (filemtime($old) < time() - $keep * 86400) {
        unlink($old);
    }
}
echo "$sql\n$files\n";
