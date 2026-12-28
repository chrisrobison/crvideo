<?php
declare(strict_types=1);

/** Finds overlaps and uncovered time in recurring daily/weekly blocks over one week. */
final class ScheduleCheck
{
    private const WEEK = 10080; // minutes

    private const DAYS = ['monday' => 0, 'tuesday' => 1, 'wednesday' => 2, 'thursday' => 3, 'friday' => 4, 'saturday' => 5, 'sunday' => 6,
        'mon' => 0, 'tue' => 1, 'wed' => 2, 'thu' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6];

    public static function analyze(array $blocks): array
    {
        $intervals = [];
        $notes = [];
        $zones = [];
        foreach ($blocks as $b) {
            $r = $b['recurrence'] ?? [];
            $zones[$r['timezone'] ?? 'UTC'] = true;
            $days = match ($r['frequency'] ?? '') {
                'daily' => range(0, 6),
                'weekly' => array_values(array_filter(array_map(
                    static fn ($d) => self::DAYS[strtolower((string) $d)] ?? null,
                    (array) ($r['days'] ?? $r['day'] ?? []),
                ), static fn ($d) => $d !== null)),
                default => [],
            };
            if ($days === []) {
                $notes[] = "Block {$b['id']} is not daily or weekly and was not checked.";
                continue;
            }
            [$h, $m] = array_map('intval', explode(':', (string) ($r['time'] ?? '00:00')) + [1 => 0]);
            $length = max(1, intdiv((int) ($b['duration'] ?? 0), 60));
            foreach ($days as $d) {
                $start = $d * 1440 + $h * 60 + $m;
                $end = $start + $length;
                $intervals[] = [$start, min($end, self::WEEK), $b['id']];
                if ($end > self::WEEK) {
                    $intervals[] = [0, $end - self::WEEK, $b['id']];
                }
            }
        }
        if (count($zones) > 1) {
            $notes[] = 'Blocks use different timezones; overlaps and gaps are approximate.';
        }
        usort($intervals, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        $conflicts = [];
        $gaps = [];
        $covered = 0;
        $owner = null;
        foreach ($intervals as [$start, $end, $id]) {
            if ($start > $covered) {
                $gaps[] = ['from' => self::label($covered), 'to' => self::label($start)];
            } elseif ($start < $covered) {
                $conflicts[] = ['blocks' => [$owner, $id], 'at' => self::label($start)];
            }
            if ($end > $covered) {
                $covered = $end;
                $owner = $id;
            }
        }
        if ($covered < self::WEEK) {
            $gaps[] = ['from' => self::label($covered), 'to' => self::label(self::WEEK)];
        }
        return ['conflicts' => array_slice($conflicts, 0, 50), 'gaps' => array_slice($gaps, 0, 50), 'notes' => array_values(array_unique($notes))];
    }

    private static function label(int $minute): string
    {
        $minute %= self::WEEK;
        return ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][intdiv($minute, 1440)] . sprintf(' %02d:%02d', intdiv($minute % 1440, 60), $minute % 60);
    }
}
