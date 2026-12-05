<?php

declare(strict_types=1);

/**
 * Runs the three quality gates and prints one verdict line each.
 *
 * PowerShell turns any stderr output into a non-zero-looking error block, and
 * phpstan writes its config banner to stderr, so piping these commands
 * directly gives a misleading exit code. This script checks real exit codes.
 *
 * Usage: php run-gates.php
 */
$root = __DIR__;

$gates = [
    'phpunit' => [$root.'/vendor/bin/phpunit', []],
    'phpstan' => [$root.'/vendor/bin/phpstan', ['analyse', '--no-progress', '--memory-limit=1G', '--level=max']],
    'pint' => [$root.'/vendor/bin/pint', ['--test']],
];

$failed = 0;

foreach ($gates as $name => [$binary, $args]) {
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($binary);

    foreach ($args as $arg) {
        $command .= ' '.escapeshellarg($arg);
    }

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes, $root);

    if (! is_resource($process)) {
        fwrite(STDERR, "{$name}: could not start\n");
        $failed++;

        continue;
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exit = proc_close($process);
    $status = $exit === 0 ? 'PASS' : 'FAIL';

    if ($exit !== 0) {
        $failed++;
    }

    printf("%-9s %s (exit %d)\n", $name, $status, $exit);

    if ($exit !== 0) {
        $combined = trim($stdout."\n".$stderr);
        $lines = explode("\n", $combined);
        echo '  ', implode("\n  ", array_slice($lines, -15)), PHP_EOL;
    }
}

exit($failed === 0 ? 0 : 1);
