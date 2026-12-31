<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/JsonFile.php';
require_once dirname(__DIR__) . '/lib/SeriesMerger.php';

final class SharedPrimitivesTest
{
    private string $dir;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crvideo-primitives-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0775, true);
    }

    public function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            unlink($this->dir . '/' . $entry);
        }
        rmdir($this->dir);
    }

    public function testJsonFileReadReturnsNullForMissingOrCorruptFile(): void
    {
        Assert::null(JsonFile::read($this->dir . '/missing.json'));

        $corrupt = $this->dir . '/corrupt.json';
        file_put_contents($corrupt, '{not valid json');
        Assert::null(JsonFile::read($corrupt));
    }

    public function testJsonFileReadStrictThrowsOnCorruptJsonAndReturnsNullWhenMissingOrEmpty(): void
    {
        Assert::null(JsonFile::readStrict($this->dir . '/missing.json'));

        $empty = $this->dir . '/empty.json';
        file_put_contents($empty, "  \n");
        Assert::null(JsonFile::readStrict($empty));

        $corrupt = $this->dir . '/corrupt.json';
        file_put_contents($corrupt, '{broken');
        Assert::throws(RuntimeException::class, static fn () => JsonFile::readStrict($corrupt));
    }

    public function testJsonFileWriteAtomicCreatesBackupWhenRequested(): void
    {
        $path = $this->dir . '/doc.json';
        JsonFile::writeAtomic($path, ['version' => 1]);
        Assert::same(['version' => 1], JsonFile::readStrict($path));
        Assert::true(!is_file($path . '.bak'));

        JsonFile::writeAtomic($path, ['version' => 2], backup: true);
        Assert::same(['version' => 2], JsonFile::readStrict($path));
        Assert::same(['version' => 1], JsonFile::readStrict($path . '.bak'));
    }

    public function testJsonFileWithLockNonBlockingReturnsNullWhenContended(): void
    {
        $lock = $this->dir . '/op.lock';
        $fh = fopen($lock, 'c');
        Assert::true($fh !== false);
        Assert::true(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $called = false;
            $result = JsonFile::withLock($lock, static function () use (&$called): string {
                $called = true;
                return 'ran';
            }, true);
            Assert::null($result);
            Assert::true(!$called, 'callback must not run when non-blocking lock is held');
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        $result = JsonFile::withLock($lock, static fn (): string => 'ran', true);
        Assert::same('ran', $result);
    }

    public function testSeriesMergerInitializePreservesEditorialFieldsAndFillsNulls(): void
    {
        $existing = [
            'title' => 'Editorial Title',
            'description' => null,
            'source' => ['provider' => 'youtube', 'channel_id' => null, 'channel_url' => 'https://existing.test'],
        ];
        $defaults = [
            'title' => 'Imported Title',
            'description' => 'Imported Description',
            'thumbnail_url' => 'https://img.test/show.jpg',
            'source' => ['provider' => 'youtube', 'channel_id' => 'UC123', 'channel_url' => 'https://imported.test'],
            'episodes' => [],
        ];

        $merged = SeriesMerger::initialize($existing, $defaults, ['channel_id', 'channel_url']);
        Assert::same('Editorial Title', $merged['title']);
        Assert::same('Imported Description', $merged['description']);
        Assert::same('https://img.test/show.jpg', $merged['thumbnail_url']);
        Assert::same('UC123', $merged['source']['channel_id']);
        Assert::same('https://existing.test', $merged['source']['channel_url']);
        Assert::same([], $merged['episodes']);
    }

    public function testSeriesMergerIndexEpisodesMaxNumberAndStripPlaceholderNote(): void
    {
        $episodes = [
            ['id' => 'ep-1', 'episode_number' => 2],
            ['id' => 'ep-2', 'episode_number' => 7],
            ['id' => 'ep-1', 'episode_number' => 4],
        ];
        $warnings = [];
        $index = SeriesMerger::indexEpisodes($episodes, static fn (array $ep): ?string => $ep['id'] ?? null, $warnings, 'id');
        Assert::same(['ep-1' => 0, 'ep-2' => 1], $index);
        Assert::count(1, $warnings);
        Assert::same(7, SeriesMerger::maxEpisodeNumber($episodes));

        $series = ['_note' => 'STRUCTURAL PLACEHOLDER. Empty.', 'episodes' => $episodes];
        SeriesMerger::stripPlaceholderNote($series);
        Assert::true(!array_key_exists('_note', $series));

        $empty = ['_note' => 'STRUCTURAL PLACEHOLDER. Empty.', 'episodes' => []];
        SeriesMerger::stripPlaceholderNote($empty);
        Assert::true(array_key_exists('_note', $empty));
    }
}
