<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Support;

use Stringable;

/**
 * The canonical pre-signing string NCHL re-derives server-side.
 *
 * This is deliberately a dumb value object: it joins the parts it is given and
 * nothing else. Deciding *which* fields belong in a given endpoint's string is
 * the job of the per-endpoint builder, because NCHL's field orderings differ in
 * substance between endpoints (postcipsbatch omits the row id; the Billers
 * gateway RT confirm string includes it).
 *
 * An empty part is emitted as an empty string, not skipped, because NCHL
 * concatenates positionally.
 */
final class TokenString implements Stringable
{
    /** @var list<string> */
    private readonly array $parts;

    /**
     * @param  list<string>  $parts
     */
    private function __construct(array $parts)
    {
        $this->parts = $parts;
    }

    /**
     * @param  array<int, string|int|float|Money|Stringable|bool|null>  $parts
     */
    public static function of(array $parts, bool $semicolonTerminator = false): self
    {
        $normalised = [];

        foreach ($parts as $part) {
            $normalised[] = self::stringify($part);
        }

        if ($semicolonTerminator) {
            $last = array_key_last($normalised);

            if ($last !== null) {
                $normalised[$last] .= ';';
            }
        }

        return new self($normalised);
    }

    /**
     * Escape hatch for endpoints whose string is built progressively (the
     * per-transaction segments of a batch post).
     */
    public static function raw(string $value): self
    {
        return new self([$value]);
    }

    public function append(string $part): self
    {
        return new self([...$this->parts, $part]);
    }

    public function join(self $other): self
    {
        return new self([...$this->parts, ...$other->parts]);
    }

    /**
     * @return list<string>
     */
    public function parts(): array
    {
        return $this->parts;
    }

    public function __toString(): string
    {
        return implode(',', $this->parts);
    }

    public static function stringify(mixed $part): string
    {
        if ($part === null) {
            return '';
        }

        if ($part === true) {
            return 'Y';
        }

        if ($part === false) {
            return 'N';
        }

        if ($part instanceof Money) {
            return $part->toTokenString();
        }

        if (is_float($part)) {
            return rtrim(rtrim(sprintf('%.10F', $part), '0'), '.');
        }

        if (is_string($part) || is_int($part) || $part instanceof Stringable) {
            return (string) $part;
        }

        return '';
    }
}
