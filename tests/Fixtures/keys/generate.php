<?php

declare(strict_types=1);

/**
 * Generates the throwaway key material used by the test suite.
 *
 * NCHL issues a PKCS#12 (.pfx) bundle in production; these fixtures mirror that
 * shape so the KeyStore path is exercised for real rather than mocked.
 *
 * Run: php tests/Fixtures/keys/generate.php
 */
$directory = __DIR__;

$key = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);

if ($key === false) {
    fwrite(STDERR, "Unable to generate a key pair.\n");
    exit(1);
}

$privatePem = '';
openssl_pkey_export($key, $privatePem);

$details = openssl_pkey_get_details($key);

if ($details === false || ! isset($details['key'])) {
    fwrite(STDERR, "Unable to read public key details.\n");
    exit(1);
}

$csr = openssl_csr_new(['commonName' => 'NPI TEST'], $key, ['digest_alg' => 'sha256']);
$certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);

if ($certificate === false) {
    fwrite(STDERR, "Unable to self-sign a certificate.\n");
    exit(1);
}

$certificatePem = '';
openssl_x509_export($certificate, $certificatePem);

$pkcs12 = '';
// Argument order is (certificate, output, private key, passphrase).
$exported = openssl_pkcs12_export($certificatePem, $pkcs12, $key, 'test-passphrase');

if ($exported !== true) {
    fwrite(STDERR, "Unable to export PKCS#12.\n");
    exit(1);
}

file_put_contents($directory.'/private.pem', $privatePem);
file_put_contents($directory.'/public.pem', $details['key']);
file_put_contents($directory.'/cert.pem', $certificatePem);
file_put_contents($directory.'/keystore.p12', $pkcs12);

echo "Wrote private.pem, public.pem, cert.pem, keystore.p12\n";
