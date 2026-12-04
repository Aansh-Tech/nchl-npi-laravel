<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Config;

use Aansh\NchlNpi\Contracts\ConnectionProvider;
use Aansh\NchlNpi\Support\Cast;

/**
 * Reads connections from config/nchl-npi.php. The default driver.
 */
final class ConfigConnectionProvider implements ConnectionProvider
{
    public function find(string $name): ?array
    {
        $connections = config('nchl-npi.connections', []);

        if (! is_array($connections)) {
            return null;
        }

        $connection = $connections[$name] ?? null;

        return is_array($connection) ? Cast::asStringMap($connection) : null;
    }

    public function all(): array
    {
        $connections = config('nchl-npi.connections', []);

        if (! is_array($connections)) {
            return [];
        }

        $default = $this->defaultName();
        $rows = [];

        foreach ($connections as $name => $connection) {
            if (! is_array($connection)) {
                continue;
            }

            $rows[] = [
                'name' => (string) $name,
                'label' => (string) $name,
                'active' => true,
                'is_default' => (string) $name === $default,
                'user_id' => isset($connection['user_id']) ? Cast::asString($connection['user_id']) : null,
                'debtor_agent' => isset($connection['debtor_agent']) ? Cast::asString($connection['debtor_agent']) : null,
            ];
        }

        return $rows;
    }

    public function defaultName(): string
    {
        // Mirrors the original `(string)` cast: an explicitly null default name
        // stays empty rather than falling back.
        return Cast::asString(config('nchl-npi.default', 'default'));
    }

    public function flush(?string $name = null): void
    {
        // Config connections are read fresh every time; nothing to invalidate.
    }
}
