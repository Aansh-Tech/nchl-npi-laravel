<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Exceptions\MalformedResponseException;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Http\Client\Response;

/**
 * NPI does not use a single response envelope. Three shapes appear in the
 * specification and all three have to be understood:
 *
 *   1. {responseResult: {responseCode, responseDescription, fieldErrors}, ...payload}
 *      — lodge/confirm bill, net settlement.
 *   2. {responseCode, responseMessage, data|responseData, responseErrors}
 *      — billers, VPA, directory, reporting.
 *   3. {responseCode, responseDescription, fieldErrors}
 *      — the technical failure format for FORBIDDEN / BAD_REQUEST / 500.
 *
 * A fourth, flat shape appears for payment posts: the debit/credit statuses sit
 * beside `responseResult` rather than inside it.
 */
final class ResponseDecoder
{
    /**
     * @return array<string, mixed>
     */
    public function payload(Response $response): array
    {
        try {
            $json = $response->json();
        } catch (\Throwable $exception) {
            throw new MalformedResponseException(
                'NPI returned a body that is not valid JSON.',
                $response->status(),
                $exception,
            );
        }

        if (! is_array($json)) {
            throw new MalformedResponseException(
                'NPI returned an unexpected response shape.',
                $response->status(),
            );
        }

        return Cast::asStringMap($json);
    }

    /**
     * The NPI response code, wherever it lives in this particular envelope.
     *
     * @param  array<string, mixed>  $payload
     */
    public function code(array $payload): string
    {
        $result = $payload['responseResult'] ?? null;

        if (is_array($result)) {
            $code = $result['responseCode'] ?? null;

            if (is_scalar($code) && trim((string) $code) !== '') {
                return trim((string) $code);
            }
        }

        foreach (['responseCode', 'responseStatus', 'statusCode'] as $key) {
            $code = $payload[$key] ?? null;

            if (is_scalar($code) && trim((string) $code) !== '') {
                return trim((string) $code);
            }
        }

        return '';
    }

    /**
     * Human-readable message, wherever it lives.
     */
    public function message(Response $response, string $fallback = 'NPI request failed.'): string
    {
        try {
            $json = $response->json();
        } catch (\Throwable) {
            $json = null;
        }

        if (is_array($json)) {
            $result = $json['responseResult'] ?? null;

            if (is_array($result)) {
                foreach (['responseDescription', 'responseMessage', 'message'] as $key) {
                    $value = $result[$key] ?? null;

                    if (is_scalar($value) && trim((string) $value) !== '') {
                        return trim((string) $value);
                    }
                }
            }

            foreach (['responseMessage', 'responseDescription', 'message', 'error', 'errorMessage'] as $key) {
                $value = $json[$key] ?? null;

                if (is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        $reason = trim((string) $response->reason());

        return $reason !== '' ? $reason : $fallback;
    }

    /**
     * Field-level validation errors. NPI uses `fieldErrors` on the technical
     * path and `classfielderrorlist` / `responseErrors` on others.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{field: string, message: string}>
     */
    public function fieldErrors(array $payload): array
    {
        $raw = null;

        $result = $payload['responseResult'] ?? null;

        if (is_array($result) && isset($result['fieldErrors'])) {
            $raw = $result['fieldErrors'];
        }

        foreach (['fieldErrors', 'classfielderrorlist', 'responseErrors'] as $key) {
            if ($raw === null && isset($payload[$key])) {
                $raw = $payload[$key];
            }
        }

        if (! is_array($raw)) {
            return [];
        }

        $errors = [];

        foreach ($raw as $error) {
            if (! is_array($error)) {
                continue;
            }

            $field = $error['field'] ?? $error['fieldName'] ?? '';
            $message = $error['message'] ?? $error['errorMessage'] ?? '';

            if (! is_scalar($field) || ! is_scalar($message)) {
                continue;
            }

            if (trim((string) $field) === '' && trim((string) $message) === '') {
                continue;
            }

            $errors[] = [
                'field' => trim((string) $field),
                'message' => trim((string) $message),
            ];
        }

        return $errors;
    }

    /**
     * Pull a named sub-object out of whichever envelope was used.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function section(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        return is_array($value) ? Cast::asStringMap($value) : [];
    }

    /**
     * Unwrap `data` / `responseData` into a list of rows, tolerating a single
     * object where the spec sometimes returns one.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function rows(array $payload): array
    {
        $data = null;

        foreach (['data', 'responseData', 'responseBody'] as $key) {
            if (isset($payload[$key])) {
                $data = $payload[$key];

                break;
            }
        }

        if (! is_array($data)) {
            return [];
        }

        if (! array_is_list($data)) {
            return [Cast::asStringMap($data)];
        }

        return Cast::asRowList($data);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function succeeded(Response $response, array $payload): bool
    {
        if ($response->failed()) {
            return false;
        }

        return $this->isSuccessCode($this->code($payload));
    }

    public function isSuccessCode(string $code): bool
    {
        return $code === '000' || $code === '200';
    }
}
