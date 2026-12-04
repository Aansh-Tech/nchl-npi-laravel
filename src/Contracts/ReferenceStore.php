<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Contracts;

/**
 * Records recently posted batch/instruction identifiers so a repeat within the
 * TTL is rejected before a second debit is attempted.
 */
interface ReferenceStore
{
    /**
     * @return array<string, mixed>|null
     */
    public function get(string $key): ?array;

    /**
     * @param  array<string, mixed>  $value
     */
    public function put(string $key, array $value, int $ttl): void;

    public function forget(string $key): void;
}
