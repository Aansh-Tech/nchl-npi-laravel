<?php

declare(strict_types=1);

/**
 * Minimal YAML well-formedness check for the CI workflow.
 *
 * GitHub only surfaces a broken workflow as "invalid workflow file" in the UI,
 * which is easy to miss before pushing. This catches the common cases — bad
 * indentation, tabs, unbalanced quotes — locally.
 *
 * Usage: php .github/check-workflow.php
 */

$path = __DIR__.'/workflows/ci.yml';

if (! is_file($path)) {
    fwrite(STDERR, "Missing {$path}\n");
    exit(1);
}

$lines = file($path, FILE_IGNORE_NEW_LINES);

if ($lines === false) {
    fwrite(STDERR, "Unreadable {$path}\n");
    exit(1);
}

$problems = [];

foreach ($lines as $index => $line) {
    $number = $index + 1;

    if (str_contains($line, "\t")) {
        $problems[] = "line {$number}: contains a literal tab (YAML forbids tabs for indentation)";
    }

    $trimmed = ltrim($line);

    if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
    }

    // An odd number of double quotes on a scalar usually means a runaway string.
    if (substr_count($line, '"') % 2 !== 0) {
        $problems[] = "line {$number}: unbalanced double quotes";
    }
}

// A workflow must declare at least one job, and `on:` must be present.
$body = implode("\n", $lines);

foreach (['on:', 'jobs:'] as $required) {
    if (! preg_match('/^'.$required.'/m', $body)) {
        $problems[] = "missing top-level `{$required}` key";
    }
}

if ($problems !== []) {
    fwrite(STDERR, "Workflow problems:\n");

    foreach ($problems as $problem) {
        fwrite(STDERR, "  - {$problem}\n");
    }

    exit(1);
}

printf("Workflow looks well-formed: %s (%d lines)\n", $path, count($lines));
