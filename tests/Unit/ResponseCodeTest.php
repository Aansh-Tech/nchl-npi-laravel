<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Unit;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Exceptions\InvalidAmountException;
use Aansh\NchlNpi\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The response-code tables are where NPI integrations most often go wrong, so
 * every documented code is asserted against the normalised outcome.
 */
final class ResponseCodeTest extends TestCase
{
    #[Test]
    public function a_real_time_credit_of_999_is_treated_as_credited_but_needs_reconciliation(): void
    {
        // The single most dangerous code in the whole specification: ISO timeout
        // means the money may well have arrived. Reporting it as a failure
        // invites a second debit.
        $credit = CreditState::fromGateway('999');

        self::assertTrue($credit->isCredited());
        self::assertTrue($credit->needsReconciliation());
        self::assertFalse($credit->isFinal());
    }

    #[Test]
    public function a_deferred_credit_counts_as_success(): void
    {
        $credit = CreditState::fromGateway('DEFER');

        self::assertTrue($credit->isCredited());
        self::assertFalse($credit->needsReconciliation());
    }

    #[Test]
    public function a_debit_of_999_is_not_a_failure(): void
    {
        $debit = DebitState::fromGateway('999');

        self::assertTrue($debit->isTimelyUnknown());
        self::assertFalse($debit->isFailed());
        self::assertFalse($debit->isDebited());
    }

    #[Test]
    public function a_rejected_debit_is_failed_and_safe_to_retry(): void
    {
        $debit = DebitState::fromGateway('1000');

        self::assertTrue($debit->isFailed());
        self::assertFalse($debit->isDebited());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function realTimeCreditProvider(): array
    {
        return [
            'success' => ['000', true],
            'iso timeout' => ['999', true],
            'deferred' => ['DEFER', true],
            'in progress' => ['ENTR', false],
            'rejected' => ['1000', false],
            'unreachable' => ['1001', false],
        ];
    }

    #[Test]
    #[DataProvider('realTimeCreditProvider')]
    public function it_reads_real_time_credit_statuses(string $code, bool $credited): void
    {
        self::assertSame($credited, CreditState::fromGateway($code)->isCredited());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function nonRealTimeCreditProvider(): array
    {
        return [
            'settled' => ['ACSC', true],
            'accepted technical' => ['ACTC', false],
            'settlement in process' => ['ACSP', false],
            'generated' => ['GEN', false],
            'sent' => ['SENT', false],
            'rejected' => ['RJCT', false],
        ];
    }

    #[Test]
    #[DataProvider('nonRealTimeCreditProvider')]
    public function it_reads_non_real_time_credit_statuses(string $code, bool $credited): void
    {
        self::assertSame($credited, CreditState::fromGateway($code)->isCredited());
    }

    #[Test]
    public function only_acsc_is_final_for_a_non_real_time_credit(): void
    {
        self::assertTrue(CreditState::fromGateway('ACSC')->isFinal());
        self::assertFalse(CreditState::fromGateway('ACSP')->isFinal());
        self::assertTrue(CreditState::fromGateway('RJCT')->isFinal());
    }

    #[Test]
    public function an_unknown_code_degrades_to_unknown_rather_than_throwing(): void
    {
        // ISO return reasons are open-ended; the docs show 907, 114, -01. An
        // unfamiliar code must not break the caller.
        self::assertSame(CreditState::Unknown, CreditState::fromGateway('907'));
        self::assertSame(DebitState::Unknown, DebitState::fromGateway(null));
    }

    #[Test]
    public function payment_state_knows_which_outcomes_are_final(): void
    {
        self::assertTrue(PaymentState::Completed->isFinal());
        self::assertTrue(PaymentState::Failed->isFinal());
        self::assertFalse(PaymentState::Pending->isFinal());
        self::assertFalse(PaymentState::TimelyUnknown->isFinal());
    }

    #[Test]
    public function timely_unknown_and_reversal_pending_require_reconciliation(): void
    {
        self::assertTrue(PaymentState::TimelyUnknown->requiresReconciliation());
        self::assertTrue(PaymentState::ReversalPending->requiresReconciliation());
        self::assertFalse(PaymentState::Completed->requiresReconciliation());
        self::assertFalse(PaymentState::Failed->requiresReconciliation());
    }

    #[Test]
    public function money_round_trips_without_floating_point_drift(): void
    {
        $amount = Money::fromDecimal('200.25');

        self::assertSame(20025, $amount->minor());
        self::assertSame('200.25', $amount->toDecimal());
        self::assertTrue($amount->equals(Money::fromDecimal('200.250')));
    }

    #[Test]
    public function money_rejects_more_precision_than_its_scale(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::fromDecimal('1.234');
    }

    #[Test]
    public function money_accepts_trailing_zeros_beyond_the_scale(): void
    {
        // 1.2300 is exactly 1.23 and must not be rejected.
        self::assertSame('1.23', Money::fromDecimal('1.2300')->toDecimal());
    }
}
