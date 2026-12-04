<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\ReportedTransaction;
use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Exceptions\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The reporting API: what NPI says actually happened.
 *
 * These are the only endpoints a reconciliation job should trust. They are
 * unsigned but still bearer-authenticated, and they are read-only, so every call
 * is made idempotent to let the transport retry a transient 502/503.
 *
 * The VPA reporting endpoint is a different family with its own 90-day window;
 * no such limit applies here.
 */
final class Reports extends Domain
{
    /**
     * Transactions settled between two dates, inclusive.
     *
     * @return list<ReportedTransaction>
     */
    public function byDate(string $from, string $to, bool $realTime = true): array
    {
        $this->assertDate($from, 'from');
        $this->assertDate($to, 'to');

        if ($from > $to) {
            // Lexicographic comparison is safe: both sides are validated
            // YYYY-MM-DD, which sorts chronologically.
            throw new ValidationException("Report range start [{$from}] is after its end [{$to}].");
        }

        $mode = TransferMode::fromBoolean($realTime);

        return $this->fetch(
            $realTime ? '/api/getcipstxnlistbydate' : '/api/getnchlipstxnlistbydate',
            ['txnDateFrom' => $from, 'txnDateTo' => $to],
            $mode,
        );
    }

    /**
     * Every transaction in one submitted batch.
     *
     * @return list<ReportedTransaction>
     */
    public function byBatchId(string $batchId, bool $realTime = true): array
    {
        $this->assertIdentifier($batchId, 'batchId');

        $mode = TransferMode::fromBoolean($realTime);

        return $this->fetch(
            $realTime ? '/api/getcipstxnlistbybatchid' : '/api/getnchlipstxnlistbybatchid',
            ['batchId' => $batchId],
            $mode,
        );
    }

    /**
     * One instruction inside one batch — the narrowest lookup NPI offers.
     *
     * @return list<ReportedTransaction>
     */
    public function byInstructionId(string $batchId, string $instructionId, bool $realTime = true): array
    {
        $this->assertIdentifier($batchId, 'batchId');
        $this->assertIdentifier($instructionId, 'instructionId');

        $mode = TransferMode::fromBoolean($realTime);

        return $this->fetch(
            // The real-time path omits the `list` segment; the two systems do not
            // name this endpoint symmetrically. Preserved verbatim.
            $realTime ? '/api/getcipstxnbyinstructionid' : '/api/getnchlipstxnlistbyinstructionid',
            ['batchId' => $batchId, 'instructionId' => $instructionId],
            $mode,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<ReportedTransaction>
     */
    private function fetch(string $path, array $body, TransferMode $mode): array
    {
        $response = $this->client->post($path, $body, idempotent: true);

        $payload = $this->client->decodeOrFail($response, 'NPI reporting request failed.');

        // `rows()` already tolerates a single object returned where a list was
        // expected, which the reporting API does for a one-row result.
        return array_map(
            static fn (array $row): ReportedTransaction => ReportedTransaction::fromArray($row, $mode),
            $this->client->decoder->rows($payload),
        );
    }

    private function assertDate(string $value, string $field): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        // createFromFormat is lenient about overflow (2026-02-30 becomes 03-02),
        // so the round-trip check is what actually enforces a real calendar date.
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new ValidationException("NPI reporting expects [{$field}] as a valid YYYY-MM-DD date; got [{$value}].");
        }
    }

    private function assertIdentifier(string $value, string $field): void
    {
        if (trim($value) === '') {
            throw new ValidationException("NPI reporting requires a non-empty [{$field}].");
        }
    }
}
