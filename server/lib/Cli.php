<?php
declare(strict_types=1);

// server/lib/Cli.php
//
// Shared CLI guards and minimal zero-dependency argument parser.

final class Cli
{
    public static function requireCli(): void
    {
        if (PHP_SAPI !== 'cli') {
            http_response_code(404);
            exit;
        }
    }

    /**
     * Parses argv according to a simple spec:
     *   ['option-name' => 'value' | 'bool' | 'multi']
     * Supports --key=value, --key value, boolean --flag, and positional args.
     *
     * @param list<string> $argv
     * @param array<string, 'value'|'bool'|'multi'> $spec
     * @return array{options: array<string, mixed>, positionals: list<string>}
     */
    public static function parseArgs(array $argv, array $spec = []): array
    {
        $options = [];
        foreach ($spec as $name => $type) {
            if ($type === 'bool') {
                $options[$name] = false;
            } elseif ($type === 'multi') {
                $options[$name] = [];
            } else {
                $options[$name] = null;
            }
        }
        $positionals = [];
        $count = count($argv);
        $afterDoubleDash = false;
        for ($i = 1; $i < $count; $i++) {
            $arg = $argv[$i];
            if ($afterDoubleDash) {
                $positionals[] = $arg;
                continue;
            }
            if ($arg === '--') {
                $afterDoubleDash = true;
                continue;
            }
            if (!str_starts_with($arg, '--')) {
                $positionals[] = $arg;
                continue;
            }
            $eqPos = strpos($arg, '=');
            if ($eqPos !== false) {
                $name = substr($arg, 2, $eqPos - 2);
                $val = substr($arg, $eqPos + 1);
                $type = $spec[$name] ?? 'value';
                if ($type === 'bool') {
                    $options[$name] = !in_array(strtolower($val), ['0', 'false', 'no', 'off', ''], true);
                } elseif ($type === 'multi') {
                    $options[$name][] = $val;
                } else {
                    $options[$name] = $val;
                }
                continue;
            }
            $name = substr($arg, 2);
            $type = $spec[$name] ?? 'bool';
            if ($type === 'bool') {
                $options[$name] = true;
            } elseif ($type === 'multi') {
                if ($i + 1 < $count) {
                    $options[$name][] = $argv[++$i];
                } else {
                    throw new InvalidArgumentException("Missing value for --$name");
                }
            } else {
                if ($i + 1 < $count) {
                    $options[$name] = $argv[++$i];
                } else {
                    throw new InvalidArgumentException("Missing value for --$name");
                }
            }
        }
        return ['options' => $options, 'positionals' => $positionals];
    }
}
