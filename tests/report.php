<?php

declare(strict_types=1);

require __DIR__.'/../Report.php';

use App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin\Report;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $call, string $message): void
{
    try {
        $call();
    } catch (InvalidArgumentException|RuntimeException) {
        return;
    }
    throw new LogicException($message);
}

$expected = Report::expected("/mnt/hdd nfs4 10.0.0.1:/srv/hdd\r\n/disk ext4 /dev/vdb1\n");
check(count($expected) === 2, 'Expected mounts failed');
foreach (["/mnt/../evil nfs4 src", "/mnt//disk nfs4 src", "/mnt/hdd nfs4 a;id", "/mnt/hdd autofs systemd", "/mnt/hdd nfs4 src\n/mnt/hdd nfs4 src"] as $bad) {
    rejects(static fn () => Report::expected($bad), 'Rejected invalid configuration: '.$bad);
}
check(Report::mountStatus(['type' => 'autofs', 'source' => '-'], $expected['/mnt/hdd']) === 'Waiting for automount', 'autofs state');
check(Report::mountStatus(['type' => 'nfs4', 'source' => 'wrong'], $expected['/mnt/hdd']) === 'Wrong filesystem or source', 'wrong source state');
check(Report::mountStatus(['type' => 'missing', 'source' => '-'], $expected['/mnt/hdd']) === 'Missing', 'missing state');
check(Report::mountStatus($expected['/mnt/hdd'], $expected['/mnt/hdd']) === 'Mounted as expected', 'matched state');
check(Report::mountStatus(null, $expected['/mnt/hdd']) === 'Not checked', 'unobserved state');
$out = "DISKHEALTH\t1\tmounts\nEXPECT\t".base64_encode('/mnt/hdd')."\t".base64_encode('missing')."\tLQ==\nEND\tmounts";
check(Report::parse('mounts', $out)['expected']['/mnt/hdd']['type'] === 'missing', 'mount wire format');
$out = "DISKHEALTH\t1\tusage\nCAP\t500\t200\t300\t100\t20\t80\nDIR\t123\t".base64_encode("/var/log/a\nb")."\nSTATE\tpartial\nEND\tusage";
$parsed = Report::parse('usage', $out);
check($parsed['directories'][0]['path'] === '/var/log/a?b' && $parsed['capacity'][3] === 100, 'usage parse and safe path');
$out = "DISKHEALTH\t1\tcleanup\nCLEAN\tapt\t1\t4096\tcomplete\nCLEAN\tlogs\t-\t-\tskipped\nEND\tcleanup";
check(Report::parse('cleanup', $out)['cleanup']['apt']['bytes'] === 4096, 'cleanup parse');
rejects(static fn () => Report::parse('cleanup', "DISKHEALTH\t1\tcleanup\nCLEAN\tlogs\t1\t1\tcomplete"), 'truncated result accepted');
rejects(static fn () => Report::parse('usage', "DISKHEALTH\t1\tusage\nDIR\t-9\tLw==\nEND\tusage"), 'negative usage accepted');
check(Report::bytes(1024 ** 3) === '1.0 GiB', 'units');
$command = Report::command('mounts', ['/vito-disk-health-test']);
$actual = shell_exec($command);
check(is_string($actual) && Report::parse('mounts', $actual)['expected']['/vito-disk-health-test']['type'] === 'missing', 'real probe command');
echo "Report tests passed\n";
