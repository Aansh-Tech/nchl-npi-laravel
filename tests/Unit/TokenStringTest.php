<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Unit;

use Aansh\NchlNpi\Data\BatchDetail;
use Aansh\NchlNpi\Data\TransactionDetail;
use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The token string is the one thing NCHL verifies byte-for-byte and the one
 * thing that cannot be checked without sandbox access, so every format asserted
 * here is copied verbatim from the specification.
 */
final class TokenStringTest extends TestCase
{
    #[Test]
    public function it_joins_parts_with_commas(): void
    {
        $token = TokenString::of(['A', 'B', 'C']);

        self::assertSame('A,B,C', (string) $token);
    }

    #[Test]
    public function it_renders_money_as_a_bare_decimal(): void
    {
        $token = TokenString::of([Money::fromDecimal('200.25'), 'NPR']);

        self::assertSame('200.25,NPR', (string) $token);
    }

    #[Test]
    public function it_renders_null_as_an_empty_position(): void
    {
        // NCHL concatenates positionally, so a null field must still occupy
        // its slot rather than being skipped.
        $token = TokenString::of(['A', null, 'C']);

        self::assertSame('A,,C', (string) $token);
    }

    #[Test]
    public function it_renders_booleans_as_the_npi_flag_letters(): void
    {
        self::assertSame('Y,N', (string) TokenString::of([true, false]));
    }

    #[Test]
    public function it_appends_a_semicolon_only_when_asked(): void
    {
        self::assertSame('A,B', (string) TokenString::of(['A', 'B']));
        self::assertSame('A,B;', (string) TokenString::of(['A', 'B'], semicolonTerminator: true));
    }

    #[Test]
    public function it_matches_the_documented_service_payment_example(): void
    {
        // Specification, NPI Billers Gateway §4.7.2, worked example:
        // NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999
        $token = TokenString::of([
            'NPIBG-128',
            '0401',
            '1',
            '01000000001',
            '100',
            'NPR',
            'NRT-128',
            'MER-1544-APP-1',
            '9800000000',
            'BILLER@999',
        ]);

        self::assertSame(
            'NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999',
            (string) $token,
        );
    }

    #[Test]
    public function it_builds_the_documented_postcipsbatch_string(): void
    {
        // Specification §5.4.1: batch fields, then the transaction fields, then
        // the NPI user id. Note there is no transaction row id in this one,
        // unlike the billers confirm string.
        $batch = new BatchDetail(
            batchId: 'KHA-198706',
            batchAmount: Money::fromDecimal('200.25'),
            batchCount: 1,
            currency: 'NPR',
            categoryPurpose: 'ECPG',
            debtorAgent: '1701',
            debtorBranch: '1',
            debtorName: 'Test Technical Member',
            debtorAccount: '0010********0018',
        );

        $transaction = new TransactionDetail(
            instructionId: 'KHA-198706-1',
            endToEndId: 'Payment Description',
            amount: Money::fromDecimal('200.25'),
            creditorAgent: '9935',
            creditorBranch: '1',
            creditorName: 'Rojan Nepal',
            creditorAccount: '0010*******374',
        );

        $token = $batch->tokenSegment()
            ->join($transaction->tokenSegment())
            ->append('LAXMI@1701');

        self::assertSame(
            'KHA-198706,1701,1,0010********0018,200.25,NPR,KHA-198706-1,9935,1,0010*******374,200.25,LAXMI@1701',
            (string) $token,
        );
    }

    #[Test]
    public function it_builds_the_documented_vpa_account_fetch_string(): void
    {
        // Specification §7.3: originatorUniqueId, vpa, bankId, userId.
        $token = TokenString::of(['VPA-116', '9855555555', '2501', 'TESTUSER@999']);

        self::assertSame('VPA-116,9855555555,2501,TESTUSER@999', (string) $token);
    }

    #[Test]
    public function it_builds_the_documented_vpa_payment_string(): void
    {
        // Specification §7.4: originatorUniqueId, requestIdentifier, vpa, bankId,
        // debtorAgent, debtorBranch, debtorAccountId, amount, userId.
        $token = TokenString::of([
            'VPA-116',
            '20221103150555130N0h',
            '9855555555',
            '2501',
            '0401',
            '53',
            '0530039999999999',
            Money::fromDecimal('200'),
            'TESTUSER@999',
        ]);

        self::assertSame(
            'VPA-116,20221103150555130N0h,9855555555,2501,0401,53,0530039999999999,200.00,TESTUSER@999',
            (string) $token,
        );
    }

    #[Test]
    public function a_multi_transaction_batch_appends_each_segment_in_order(): void
    {
        // NCHL-IPS batches carry up to 10,000 credits; every one contributes its
        // own five-field segment before the user id.
        $batch = new BatchDetail(
            batchId: 'TEST20250803',
            batchAmount: Money::fromDecimal('20'),
            batchCount: 2,
            currency: 'NPR',
            categoryPurpose: 'CUST',
            debtorAgent: '2501',
            debtorBranch: '1',
            debtorName: 'Ankit Neupane',
            debtorAccount: '0010********0018',
        );

        $first = new TransactionDetail(
            instructionId: 'TEST20250803-1',
            endToEndId: 'TEST20250803-1',
            amount: Money::fromDecimal('15'),
            creditorAgent: '4501',
            creditorBranch: '23',
            creditorName: 'shreya karki',
            creditorAccount: '0010*******374',
        );

        $second = new TransactionDetail(
            instructionId: 'TEST20250803-2',
            endToEndId: 'TEST20250803-2',
            amount: Money::fromDecimal('5'),
            creditorAgent: '4501',
            creditorBranch: '23',
            creditorName: 'KESHAB G.C',
            creditorAccount: '023011050000749',
        );

        $token = $batch->tokenSegment()
            ->join($first->tokenSegment())
            ->join($second->tokenSegment())
            ->append('TESTUSER@999');

        self::assertSame(
            'TEST20250803,2501,1,0010********0018,20.00,NPR,'
              .'TEST20250803-1,4501,23,0010*******374,15.00,'
              .'TEST20250803-2,4501,23,023011050000749,5.00,'
              .'TESTUSER@999',
            (string) $token,
        );
    }

    #[Test]
    public function a_zero_amount_batch_keeps_its_scale_in_the_token(): void
    {
        // Lodge bill posts 0 when the creditor determines the amount; the token
        // must say 0.00, not 0, because NCHL re-derives it from the request body.
        $token = TokenString::of([Money::fromDecimal('0'), 'NPR']);

        self::assertSame('0.00,NPR', (string) $token);
    }

    #[Test]
    public function transfer_mode_carries_the_specification_limits(): void
    {
        self::assertSame(1, TransferMode::RealTime->maxBatchCount());
        self::assertSame(10_000, TransferMode::NonRealTime->maxBatchCount());
        self::assertTrue(TransferMode::RealTime->isRealTime());
        self::assertFalse(TransferMode::NonRealTime->isRealTime());
    }
}
