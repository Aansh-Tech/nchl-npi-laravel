# Security Policy

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Report it privately through GitHub's [Report a vulnerability](https://github.com/Aansh-Tech/nchl-npi-laravel/security/advisories/new)
form. Include the affected version, a description, and a reproduction if you
have one.

Expect an acknowledgement within a few days. This is a small, unpaid project, so
please allow reasonable time before disclosing publicly.

## What counts as a vulnerability here

This package handles payment instructions and signing keys, so these are taken
seriously:

- A forged request being accepted as genuine (signature verification bypass).
- A payment being posted twice because of a retry, a duplicate-detection gap, or
  a `999` being mishandled as retryable.
- Token or refresh-token leakage — into logs, exceptions, cache keys, or error
  messages.
- A keystore passphrase or private key being written somewhere it should not be.
- Any path where a failed TLS or base-URL check still sends credentials.

## Out of scope

- Vulnerabilities in NCHL's systems, or behaviour of the NPI service itself.
  Report those to NCHL.
- Issues that require an attacker to already hold your PFX passphrase, your
  client secret, or write access to your configuration.
- Missing rate limiting on your own application's endpoints.

## Supported versions

The latest `0.x` release receives fixes. `0.x` versions are explicitly unstable:
the public API may change in a minor release, which is why the package is not
yet `1.0`.
