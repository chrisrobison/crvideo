<?php
declare(strict_types=1);

// channels/publish/tests/ScheduleWriterTest.php
//
// Covers the top-level "programs" collection (window-relative, omitted when
// empty) and attributing an unfilled block remainder (a plain "gap" item
// ContinuityFiller never saw, because the channel has no continuity.json) to
// its enclosing program, so the EPG's program cell and this gap never become
// two overlapping guide timeline entries.

final class ScheduleWriterTest
{
    private string $path;

    public function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/schedule-writer-test-' . bin2hex(random_bytes(4)) . '.json';
    }

    public function tearDown(): void
    {
        foreach ([$this->path, $this->path . '.bak'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
    }

    private function utc(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('UTC'));
    }

    private function videoItem(string $id, int $start, int $end, ?string $programId = null): array
    {
        return [
            'start' => $start, 'end' => $end, 'id' => $id, 'title' => "Title $id",
            'source' => ['provider' => 'youtube', 'video_id' => "v-$id", 'url' => "https://example.test/$id"],
            'source_url' => "https://example.test/$id",
            ...($programId !== null ? ['program_id' => $programId] : []),
        ];
    }

    private function program(string $occurrenceId, string $blockId, int $start, int $end, string $title): array
    {
        return [
            'occurrence_id' => $occurrenceId, 'block_id' => $blockId, 'title' => $title, 'description' => null,
            'series_id' => 's', 'series_title' => 'S', 'boundary_mode' => 'hard',
            'nominal_start' => $start, 'nominal_end' => $end, 'start' => $start, 'end' => $end,
        ];
    }

    public function testProgramsKeyIsOmittedEntirelyWhenThereAreNoPrograms(): void
    {
        $items = [$this->videoItem('e1', 0, 500)];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $this->utc('2026-11-02T00:00:00Z'), $this->utc('2026-11-02T00:10:00Z'), []);
        Assert::true(!array_key_exists('programs', $schedule), 'identical to every schedule.json written before this feature existed');
    }

    public function testProgramsAreWrittenAsWindowRelativeSecondsLikeEveryItem(): void
    {
        $windowStart = $this->utc('2026-11-02T00:00:00Z');
        $absoluteStart = $windowStart->getTimestamp() + 3600;
        $items = [$this->videoItem('e1', $absoluteStart, $absoluteStart + 500, 'b@' . $absoluteStart)];
        $programs = [$this->program('b@' . $absoluteStart, 'b', $absoluteStart, $absoluteStart + 3600, 'My Show')];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $windowStart, $windowStart->modify('+1 day'), [], $programs);
        Assert::count(1, $schedule['programs']);
        Assert::same(3600, $schedule['programs'][0]['start'], 'relative to the window start, same convention as items');
        Assert::same(7200, $schedule['programs'][0]['end']);
        Assert::same('b@' . $absoluteStart, $schedule['blocks'][0]['items'][1]['program_id'], 'the video item (after the leading gap) carries the matching reference');
    }

    public function testAGenuinelyUnfilledRemainderInsideAProgramsWindowIsTaggedWithThatProgramId(): void
    {
        // A one-hour program whose single episode only used the first 500s of it
        // (e.g. packing's minimum_remaining deferred the next one) -- and this
        // channel has no continuity.json, so nothing ever filled the remaining
        // 3100s. ScheduleWriter itself is the only place that gap gets written.
        $windowStart = $this->utc('2026-11-02T00:00:00Z');
        $start = $windowStart->getTimestamp();
        $items = [$this->videoItem('e1', $start, $start + 500, 'b@' . $start)];
        $programs = [$this->program('b@' . $start, 'b', $start, $start + 3600, 'My Show')];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $windowStart, $windowStart->modify('+2 hour'), [], $programs);

        $gap = null;
        foreach ($schedule['blocks'][0]['items'] as $it) {
            if ($it['type'] === 'gap' && $it['start'] === 500) {
                $gap = $it;
            }
        }
        Assert::notNull($gap, 'precondition: there is a gap item covering the program\'s own under-filled remainder');
        Assert::same('b@' . $start, $gap['program_id'] ?? null, 'the unfilled remainder belongs to the program whose window fully contains it');
        Assert::same(3100, $gap['duration'], 'bounded by the programs own end -- 3600 (program end) - 500 (where its content stopped)');
    }

    public function testASingleRawGapStraddlingAProgramsEndIsSplitRatherThanLeftUntagged(): void
    {
        // The unfilled remainder (500..3600) is still this program's own slot;
        // what comes after its nominal end (3600..7200, nothing else scheduled
        // in this 2-hour window) is genuinely uncovered time and must not be
        // folded into the program's cell.
        $windowStart = $this->utc('2026-11-02T00:00:00Z');
        $start = $windowStart->getTimestamp();
        $items = [$this->videoItem('e1', $start, $start + 500, 'b@' . $start)];
        $programs = [$this->program('b@' . $start, 'b', $start, $start + 3600, 'My Show')];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $windowStart, $windowStart->modify('+2 hour'), [], $programs);

        $gaps = array_values(array_filter($schedule['blocks'][0]['items'], static fn ($it) => $it['type'] === 'gap'));
        Assert::count(2, $gaps, 'one raw gap split into its in-program and out-of-program segments');
        Assert::same(500, $gaps[0]['start']);
        Assert::same(3100, $gaps[0]['duration']);
        Assert::same('b@' . $start, $gaps[0]['program_id']);
        Assert::same(3600, $gaps[1]['start']);
        Assert::same(3600, $gaps[1]['duration']);
        Assert::true(!isset($gaps[1]['program_id']));
    }

    public function testAnUnownedGapThatRunsIntoALaterProgramsStartStopsRightAtThatBoundary(): void
    {
        // Program A ends at +1800s with nothing left unfilled (its content ran
        // exactly to its own end); a genuine station break follows; program B's
        // own window starts at +2000s, but its first real item (e.g. after
        // ProgrammingCompiler reserves a lead-in -- see its
        // $minimumLeadInSeconds doc) doesn't begin until +2010s. The ONE raw
        // gap this leaves (1800..2010) starts in genuinely unowned time and
        // must stop exactly at 2000 (B's own start), not run 10s into B's
        // window unattributed.
        $windowStart = $this->utc('2026-11-02T00:00:00Z');
        $start = $windowStart->getTimestamp();
        $items = [
            $this->videoItem('e1', $start, $start + 1800, 'a@' . $start),
            $this->videoItem('e2', $start + 2010, $start + 3000, 'b@' . ($start + 2000)),
        ];
        $programs = [
            $this->program('a@' . $start, 'a', $start, $start + 1800, 'Show A'),
            $this->program('b@' . ($start + 2000), 'b', $start + 2000, $start + 3000, 'Show B'),
        ];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $windowStart, $windowStart->modify('+3000 seconds'), [], $programs);

        $gaps = array_values(array_filter($schedule['blocks'][0]['items'], static fn ($it) => $it['type'] === 'gap'));
        Assert::count(2, $gaps, 'the genuine break, then B\'s own lead-in -- never one segment swallowing both');
        Assert::same(1800, $gaps[0]['start']);
        Assert::same(200, $gaps[0]['duration'], 'stops exactly at B\'s start (2000), never later');
        Assert::true(!isset($gaps[0]['program_id']));
        Assert::same(2000, $gaps[1]['start']);
        Assert::same(10, $gaps[1]['duration']);
        Assert::same('b@' . ($start + 2000), $gaps[1]['program_id']);
    }

    public function testAGapOutsideEveryProgramsWindowIsNeverTagged(): void
    {
        $windowStart = $this->utc('2026-11-02T00:00:00Z');
        $start = $windowStart->getTimestamp();
        // Program ends at +1800s; the next item (unrelated, no program) starts at
        // +2400s -- the 600s in between is a genuine, unattributed station break.
        $items = [
            $this->videoItem('e1', $start, $start + 1800, 'b@' . $start),
            $this->videoItem('e2', $start + 2400, $start + 2700),
        ];
        $programs = [$this->program('b@' . $start, 'b', $start, $start + 1800, 'My Show')];
        $schedule = ScheduleWriter::writeSchedule($this->path, 'Chan', $items, $windowStart, $windowStart->modify('+1 hour'), [], $programs);

        $gap = null;
        foreach ($schedule['blocks'][0]['items'] as $it) {
            if ($it['type'] === 'gap' && $it['start'] === 1800) {
                $gap = $it;
            }
        }
        Assert::notNull($gap);
        Assert::true(!isset($gap['program_id']), 'a genuine inter-program gap must never be mislabeled as part of a program');
    }

    public function testWritesSiblingEpgJsonWithPlayableFlagOnVideoItems(): void
    {
        $dir = sys_get_temp_dir() . '/schedule-writer-epg-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $schedulePath = $dir . '/schedule.json';
        $epgPath = $dir . '/epg.json';
        try {
            $windowStart = $this->utc('2026-11-02T00:00:00Z');
            $start = $windowStart->getTimestamp();
            $items = [
                $this->videoItem('e1', $start, $start + 600, 'p@' . $start),
                ['start' => $start + 600, 'end' => $start + 620, 'kind' => 'continuity', 'id' => 'c1', 'template' => 'generic', 'next_program_id' => null],
            ];
            $programs = [$this->program('p@' . $start, 'p', $start, $start + 600, 'Show P')];
            ScheduleWriter::writeSchedule($schedulePath, 'Chan', $items, $windowStart, $windowStart->modify('+1800 seconds'), [], $programs);

            Assert::true(is_file($epgPath), 'sibling epg.json must be written');
            $epg = json_decode((string) file_get_contents($epgPath), true);
            Assert::same('Chan', $epg['channel']);
            Assert::same($windowStart->format('c'), $epg['anchor']);
            $epgItems = $epg['blocks'][0]['items'];
            Assert::count(3, $epgItems);
            Assert::same('video', $epgItems[0]['type']);
            Assert::same(true, $epgItems[0]['playable']);
            Assert::true(!isset($epgItems[0]['source']), 'epg.json omits heavy source payloads');
            Assert::same('continuity', $epgItems[1]['type']);
            Assert::same(false, $epgItems[1]['playable']);
            Assert::same('gap', $epgItems[2]['type']);
            Assert::same(false, $epgItems[2]['playable']);
        } finally {
            foreach ([$schedulePath, $schedulePath . '.bak', $epgPath] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            rmdir($dir);
        }
    }
}
