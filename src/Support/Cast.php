<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Support;

/**
 * Narrowing helpers for values that arrive as `mixed`.
 *
 * Configuration arrays and decoded JSON bodies are both `array<string, mixed>`,
 * so every read out of them is `mixed`. These helpers reproduce PHP's own
 * casting rules for scalars — so behaviour is unchanged — while returning a
 * stated default for the shapes PHP would only warn about (arrays, objects).
 *
 * @internal
 */
final class Cast
{
    /**
     * Scalar to string, exactly as `(string) $value` would cast it.
     */
    public static function asString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return $default;
    }

    /**
     * Scalar to int, exactly as `(int) $value` would cast it.
     */
    public static function asInt(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (is_string($value)) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * Scalar to float, exactly as `(float) $value` would cast it.
     */
    public static function asFloat(mixed $value, float $default = 0.0): float
    {
        if (is_float($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        if (is_string($value)) {
            return (float) $value;
        }

        return $default;
    }

    /**
     * Boolean, exactly as `(bool) $value` would cast it. Notably `'0'` is false
     * and every other non-empty string is true.
     */
    public static function asBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_float($value)) {
            return $value !== 0.0;
        }

        if (is_string($value)) {
            return $value !== '' && $value !== '0';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        if (is_object($value)) {
            return true;
        }

        return $default;
    }

    /**
     * Trimmed string, or null when the value is absent, null or blank.
     */
    public static function asNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim(self::asString($value));

        return $string === '' ? null : $string;
    }

    /**
     * Keep only the string-keyed entries of an array, preserving their values.
     *
     * @return array<string, mixed>
     */
    public static function asStringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    /**
     * A list of string-keyed maps, dropping entries that are not arrays.
     *
     * @return list<array<string, mixed>>
     */
    public static function asRowList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $rows = [];

        foreach ($value as $row) {
            if (is_array($row)) {
                $rows[] = self::asStringMap($row);
            }
        }

        return $rows;
    }
}
