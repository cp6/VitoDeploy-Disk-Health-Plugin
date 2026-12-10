<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin;

use InvalidArgumentException;
use RuntimeException;

final class Report
{
    public const MODES = ['mounts', 'usage', 'cleanup'];

    public const SCOPES = ['/', '/var', '/home', '/srv'];

    public static function expected(string $input): array
    {
        if (strlen($input) > 4096) {
            throw new InvalidArgumentException('The mount list is too long.');
        }
        $mounts = [];
        foreach (preg_split('/\r\n|\r|\n/', $input) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $pieces = preg_split('/[ \t]+/', $line);
            [$path, $type, $source] = $pieces + ['', '', ''];
            if (count($pieces) !== 3 || ! preg_match('~^/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+$~D', $path)
                || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) || strlen($path) > 255
                || ! preg_match('~^[A-Za-z0-9._-]{1,32}$~D', $type) || in_array($type, ['autofs', 'missing', 'ambiguous'], true)
                || ! preg_match('~^[A-Za-z0-9._:/@%+,\[\]=-]{1,255}$~D', $source)
                || $source === '-' || isset($mounts[$path])) {
                throw new InvalidArgumentException('Enter one unique mount per line as: /mount/path filesystem source. Paths and sources cannot contain spaces.');
            }
            $mounts[$path] = ['type' => $type, 'source' => $source];
            if (count($mounts) > 24) {
                throw new InvalidArgumentException('Up to 24 expected mounts are supported per server.');
            }
        }

        return $mounts;
    }

    public static function command(string $mode, array $args): string
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Invalid probe.');
        }
        $script = file_get_contents(__DIR__.'/scripts/probe.sh');
        if ($script === false) {
            throw new RuntimeException('Disk Health probe script not found.');
        }
        // Run only the packaged script. Base64 transports it without relying on
        // shell heredocs, and every argument is passed as a single shell word.
        // Commands are interpreted by the remote Linux shell, not by PHP's
        // host shell (the Vito control plane may be tested on Windows).
        $quote = static fn (string $word): string => "'".str_replace("'", "'\\''", $word)."'";
        return 'printf %s '.$quote(base64_encode($script))
            .' | base64 -d | bash -s -- '.implode(' ', array_map($quote, [$mode, ...$args]));
    }

    public static function parse(string $mode, string $output): array
    {
        if (strlen($output) > 262144 || ! in_array($mode, self::MODES, true)) {
            throw new RuntimeException('Unexpected disk probe output.');
        }
        $lines = explode("\n", trim(str_replace("\r\n", "\n", $output)));
        if (array_shift($lines) !== "DISKHEALTH\t1\t".$mode || array_pop($lines) !== "END\t".$mode) {
            throw new RuntimeException('Disk probe did not return a complete report.');
        }
        $result = ['states' => [], 'mounts' => [], 'expected' => [], 'directories' => [], 'cleanup' => [], 'capacity' => null];
        foreach ($lines as $line) {
            $fields = explode("\t", $line);
            $tag = array_shift($fields);
            if ($tag === 'STATE' && count($fields) === 1 && in_array($fields[0], ['partial','timed_out','inventory_unavailable','inventory_capped','unsafe_scope','invalid_scope'], true)) {
                $result['states'][] = $fields[0];
                continue;
            }
            if ($mode === 'mounts' && in_array($tag, ['MOUNT','EXPECT'], true) && count($fields) === 3) {
                [$path, $type, $source] = array_map([self::class, 'decode'], $fields);
                $entry = ['path' => $path, 'type' => $type, 'source' => $source];
                if ($tag === 'MOUNT') {
                    $result['mounts'][] = $entry;
                } else {
                    $result['expected'][$path] = $entry;
                }
                continue;
            }
            if ($mode === 'usage' && $tag === 'DIR' && count($fields) === 2 && count($result['directories']) < 10) {
                $result['directories'][] = ['bytes' => self::number($fields[0]), 'path' => self::decode($fields[1], false)];
                continue;
            }
            if ($mode === 'usage' && $tag === 'CAP' && count($fields) === 6 && $result['capacity'] === null) {
                $result['capacity'] = array_map([self::class, 'number'], $fields);
                continue;
            }
            if ($mode === 'cleanup' && $tag === 'CLEAN' && count($fields) === 4
                && in_array($fields[0], ['apt','logs'], true) && in_array($fields[3], ['complete','partial','skipped'], true)
                && ! isset($result['cleanup'][$fields[0]])) {
                $result['cleanup'][$fields[0]] = ['count' => self::number($fields[1]), 'bytes' => self::number($fields[2]), 'status' => $fields[3]];
                continue;
            }
            throw new RuntimeException('Disk probe returned an invalid record.');
        }
        return $result;
    }

    public static function mountStatus(?array $actual, array $expected): string
    {
        return match (true) {
            $actual === null => 'Not checked',
            $actual['type'] === 'missing' => 'Missing',
            $actual['type'] === 'autofs' => 'Waiting for automount',
            $actual['type'] === 'ambiguous' => 'Ambiguous mount stack',
            $actual['type'] !== $expected['type'] || $actual['source'] !== $expected['source'] => 'Wrong filesystem or source',
            default => 'Mounted as expected',
        };
    }

    public static function bytes(?int $n): string
    {
        if ($n === null) {
            return 'Unknown';
        }
        $value = (float) $n;
        foreach (['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'] as $unit) {
            if ($value < 1024 || $unit === 'PiB') {
                return number_format($value, $unit === 'B' ? 0 : 1).' '.$unit;
            }
            $value /= 1024;
        }
        return 'Unknown';
    }

    private static function number(string $n): ?int
    {
        if ($n === '-') {
            return null;
        }
        if (! ctype_digit($n) || filter_var($n, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new RuntimeException('Invalid disk count.');
        }
        return (int) $n;
    }

    private static function decode(string $s, bool $mountField = true): string
    {
        $value = base64_decode($s, true);
        if ($value === false || strlen($value) > 4096) {
            throw new RuntimeException('Invalid encoded disk field.');
        }
        if ($mountField) {
            $value = preg_replace_callback('/\\\\(040|011|012|134)/', static fn (array $m): string => chr(octdec($m[1])), $value);
        }
        // Keep untrusted remote control characters out of HTML and log output.
        return preg_replace('/[\x00-\x1f\x7f]/', '?', $value);
    }
}
