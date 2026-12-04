<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Contracts;

interface ConnectionProvider
{
    /**
     * @return array<string, mixed>|null
     */
    public function find(string $name): ?array;

    /**
     * @return list<array{name: string, label: string, active: bool, is_default: bool, user_id: ?string, debtor_agent: ?string}>
     */
    public function all(): array;

    public function defaultName(): string;

    public function flush(?string $name = null): void;
}
