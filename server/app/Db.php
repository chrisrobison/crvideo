<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        return self::$pdo ??= new PDO(
            Config::require('CRVIDEO_DB_DSN'),
            Config::get('CRVIDEO_DB_USER'),
            Config::get('CRVIDEO_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
    }

    public static function run(string $sql, array $args = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function one(string $sql, array $args = []): ?array
    {
        $row = self::run($sql, $args)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $args = []): array
    {
        return self::run($sql, $args)->fetchAll();
    }

    public static function lastId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    private static int $txDepth = 0;

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $depth = self::$txDepth;
        $savepoint = "sp_$depth";
        if ($depth === 0) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT $savepoint");
        }
        self::$txDepth++;
        try {
            $result = $fn();
            if ($depth === 0) {
                $pdo->commit();
            } else {
                $pdo->exec("RELEASE SAVEPOINT $savepoint");
            }
            return $result;
        } catch (Throwable $e) {
            if ($depth === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
            }
            throw $e;
        } finally {
            self::$txDepth--;
        }
    }

    /** Applies every server/db/migrations/*.sql not yet recorded, in name order.
     *  @return list<string> the files applied */
    public static function migrate(): array
    {
        $pdo = self::pdo();
        $locked = (int) ($pdo->query("SELECT GET_LOCK('curtv_migrate', 30)")->fetchColumn() ?: 0);
        if ($locked !== 1) {
            throw new RuntimeException('Timed out waiting for migration lock.');
        }
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(100) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
            $done = array_column(self::all('SELECT name FROM schema_migrations'), 'name');
            $applied = [];
            $files = glob(__DIR__ . '/../db/migrations/*.sql') ?: [];
            sort($files);
            foreach ($files as $file) {
                $name = basename($file);
                if (in_array($name, $done, true)) {
                    continue;
                }
                // MySQL DDL auto-commits, so statements run one at a time. Migration
                // files must not contain ";" at a line end inside a literal.
                foreach (preg_split('/;\s*$/m', (string) file_get_contents($file)) ?: [] as $statement) {
                    if (trim($statement) !== '') {
                        $pdo->exec($statement);
                    }
                }
                self::run('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
                $applied[] = $name;
            }
            return $applied;
        } finally {
            $pdo->exec("DO RELEASE_LOCK('curtv_migrate')");
        }
    }
}
