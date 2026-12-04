<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Config;

use Aansh\NchlNpi\Exceptions\ConfigurationException;

/**
 * Refuses a base URL that would send credentials somewhere unexpected.
 *
 * NPI carries bank credentials and payment instructions over a private link, so
 * a plaintext URL is never acceptable outside local development, and a URL that
 * does not look like a host is almost always a pasted env var.
 */
final class NpiBaseUrl
{
    public static function validate(string $url, string $connection): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new ConfigurationException(
                "NPI connection [{$connection}] is missing [base_url]. NCHL supplies this per environment."
            );
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            throw new ConfigurationException("NPI connection [{$connection}] has an unparseable [base_url].");
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme !== 'https') {
            $host = strtolower((string) $parts['host']);
            $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

            if (! $isLocal) {
                throw new ConfigurationException(
                    "NPI connection [{$connection}] must use https; [{$url}] would send credentials in clear text."
                );
            }
        }

        return $url;
    }
}
