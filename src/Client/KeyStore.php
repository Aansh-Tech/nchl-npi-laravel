<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Exceptions\MalformedSignatureException;

/**
 * Resolves NPI signing material into OpenSSL handles.
 *
 * NCHL issues a PKCS#12 (.pfx / .p12) bundle protected by a passphrase, so the
 * common path is openssl_pkcs12_read(). A bare PEM private key is still accepted
 * because it is what the .pfx is derived from, and it keeps test fixtures simple.
 *
 * Handles are cached per credential source for the life of the process. NCHL
 * rotates certificates on expiry, so flush() exists to drop them on demand.
 */
final class KeyStore
{
    /** @var array<string, \OpenSSLAsymmetricKey> */
    private array $privateKeys = [];

    /** @var array<string, \OpenSSLAsymmetricKey> */
    private array $publicKeys = [];

    public function privateKey(ConnectionConfig $config): \OpenSSLAsymmetricKey
    {
        [$pem, $passphrase] = $this->privateMaterial($config);

        $cacheKey = hash('sha256', $pem.'|'.(string) $passphrase);

        if (isset($this->privateKeys[$cacheKey])) {
            return $this->privateKeys[$cacheKey];
        }

        $key = $passphrase === null
          ? openssl_pkey_get_private($pem)
          : openssl_pkey_get_private($pem, $passphrase);

        if ($key === false) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] has signing material that OpenSSL could not read. %s',
                $config->name,
                $this->lastOpenSslError(),
            ));
        }

        return $this->privateKeys[$cacheKey] = $key;
    }

    /**
     * Derive the public half of the signing key. Used to verify our own
     * signatures in tests and to sanity-check a keystore in the health command.
     */
    public function publicKeyFromPrivate(ConnectionConfig $config): \OpenSSLAsymmetricKey
    {
        $private = $this->privateKey($config);
        $details = openssl_pkey_get_details($private);

        if ($details === false || ! isset($details['key']) || ! is_string($details['key'])) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] signing key has no usable public half.',
                $config->name,
            ));
        }

        $cacheKey = hash('sha256', $details['key']);

        return $this->publicKeys[$cacheKey] ??= $this->parsePublic($details['key'], $config);
    }

    /**
     * Load the NCHL root / issuer CA bundle used to verify inbound payloads
     * (R2P messages, mandate notifications).
     */
    public function caBundle(ConnectionConfig $config): ?string
    {
        $path = $config->caPath;

        if ($path === null || $path === '') {
            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] CA bundle [%s] is missing or unreadable.',
                $config->name,
                $path,
            ));
        }

        $contents = file_get_contents($path);

        if ($contents === false || trim($contents) === '') {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] CA bundle [%s] is empty.',
                $config->name,
                $path,
            ));
        }

        return $contents;
    }

    public function hasSigningMaterial(ConnectionConfig $config): bool
    {
        try {
            $this->privateKey($config);

            return true;
        } catch (ConfigurationException) {
            return false;
        }
    }

    public function flush(): void
    {
        $this->privateKeys = [];
        $this->publicKeys = [];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function privateMaterial(ConnectionConfig $config): array
    {
        $config->requireSigningMaterial();

        if ($config->privateKey !== null) {
            return [$config->privateKey, null];
        }

        $pfx = $this->readPfx($config);

        return [$pfx['pkey'], $config->pfxPassphrase];
    }

    /**
     * @return array{cert: string, pkey: string, extra?: mixed}
     */
    private function readPfx(ConnectionConfig $config): array
    {
        $contents = $config->pfxContents;

        if ($contents === null) {
            $path = (string) $config->pfxPath;

            if (! is_file($path) || ! is_readable($path)) {
                throw new ConfigurationException(sprintf(
                    'NPI connection [%s] keystore [%s] is missing or unreadable.',
                    $config->name,
                    $path,
                ));
            }

            $read = file_get_contents($path);

            if ($read === false) {
                throw new ConfigurationException(sprintf(
                    'NPI connection [%s] keystore [%s] could not be read.',
                    $config->name,
                    $path,
                ));
            }

            $contents = $read;
        }

        $certificates = [];

        $ok = openssl_pkcs12_read(
            $contents,
            $certificates,
            (string) $config->pfxPassphrase,
        );

        if ($ok !== true) {
            throw new MalformedSignatureException(sprintf(
                'NPI connection [%s] keystore could not be opened. Check [pfx_passphrase]. %s',
                $config->name,
                $this->lastOpenSslError(),
            ));
        }

        // openssl_pkcs12_read() populates this by reference with a bare array, so
        // narrow it explicitly before reading a known key out of it.
        if (! is_array($certificates)) {
            throw new MalformedSignatureException(sprintf(
                'NPI connection [%s] keystore returned an unexpected structure.',
                $config->name,
            ));
        }

        $key = $certificates['pkey'] ?? null;
        $cert = $certificates['cert'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new MalformedSignatureException(sprintf(
                'NPI connection [%s] keystore contains no private key.',
                $config->name,
            ));
        }

        return [
            'cert' => is_string($cert) ? $cert : '',
            'pkey' => $key,
        ];
    }

    private function parsePublic(string $pem, ConnectionConfig $config): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] public key could not be parsed.',
                $config->name,
            ));
        }

        return $key;
    }

    private function lastOpenSslError(): string
    {
        $errors = [];

        while (($message = openssl_error_string()) !== false) {
            $errors[] = $message;
        }

        return $errors === [] ? '' : '('.implode('; ', array_slice($errors, 0, 3)).')';
    }
}
