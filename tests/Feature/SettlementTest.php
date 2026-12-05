<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Data\SettlementBatch;
use Aansh\NchlNpi\Data\SettlementTransaction;
use Aansh\NchlNpi\Domain\Settlement;
use Aansh\NchlNpi\Exceptions\FieldErrorException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

final class SettlementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
        $this->fakeAuth();
    }

    #[Test]
    public function it_signs_the_batch_segment_then_one_transaction_then_the_user_id(): void
    {
        Http::fake([
            'npi.test/psosettlement/v1/postbatch' => Http::response($this->acceptedResponse()),
        ]);

        $result = $this->settlement()->post(
            $this->batch(batchCount: 1, controlSum: '5000.00', totalDebit: '0', totalCredit: '5000.00'),
            [$this->credit('SETTL-1', '5000.00')],
        );

        self::assertTrue($result->isAccepted());
        self::assertSame(1, $result->batchCount);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'psosettlement/v1/postbatch')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);
            self::assertArrayHasKey('token', $body);
            self::assertArrayHasKey('batchDetails', $body);
            self::assertArrayHasKey('transactionDetailsList', $body);

            $this->assertSignedOver(
                'FONEPAY-SETTL-123,1,5000.00,0.00,5000.00,2021-06-08,NPR,'
                  .'SETTL-1,FONEPAY SETTLEMENT,5000.00,0201,FONEPAY-1633238261,CR,'
                  .'TESTUSER@999',
                (string) $body['token'],
            );

            return true;
        });
    }

    #[Test]
    public function it_repeats_the_transaction_segment_for_every_entry(): void
    {
        Http::fake([
            'npi.test/psosettlement/v1/postbatch' => Http::response($this->acceptedResponse(count: 2)),
        ]);

        $result = $this->settlement()->post(
            $this->batch(batchCount: 2, controlSum: '10000.00', totalDebit: '4000.00', totalCredit: '6000.00'),
            [
                $this->debit('SETTL-DR-1', '4000.00', 'FONEPAY-DR-1'),
                $this->credit('SETTL-CR-1', '6000.00', 'FONEPAY-CR-1'),
            ],
        );

        self::assertTrue($result->isAccepted());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'psosettlement/v1/postbatch')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);

            // The batch segment appears exactly once, then each transaction's six
            // fields in list order, then the user id.
            $this->assertSignedOver(
                'FONEPAY-SETTL-123,2,10000.00,4000.00,6000.00,2021-06-08,NPR,'
                  .'SETTL-DR-1,FONEPAY SETTLEMENT,4000.00,0201,FONEPAY-DR-1,DR,'
                  .'SETTL-CR-1,FONEPAY SETTLEMENT,6000.00,0201,FONEPAY-CR-1,CR,'
                  .'TESTUSER@999',
                (string) $body['token'],
            );

            return true;
        });
    }

    #[Test]
    public function it_rejects_a_control_sum_that_disagrees_with_the_transactions(): void
    {
        try {
            $this->settlement()->post(
                $this->batch(batchCount: 1, controlSum: '9999.00', totalDebit: '0', totalCredit: '5000.00'),
                [$this->credit('SETTL-1', '5000.00')],
            );

            self::fail('A control sum that does not equal the transaction sum must be rejected.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('ctrlSum', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function it_rejects_a_batch_count_that_disagrees_with_the_transaction_list(): void
    {
        try {
            $this->settlement()->post(
                $this->batch(batchCount: 2, controlSum: '5000.00', totalDebit: '0', totalCredit: '5000.00'),
                [$this->credit('SETTL-1', '5000.00')],
            );

            self::fail('A batch count above the transaction count must be rejected.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('batchCount', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function it_rejects_a_direction_other_than_dr_or_cr(): void
    {
        try {
            $this->settlement()->post(
                $this->batch(batchCount: 1, controlSum: '5000.00', totalDebit: '0', totalCredit: '5000.00'),
                [new SettlementTransaction(
                    instructionId: 'SETTL-1',
                    endToEndId: 'FONEPAY SETTLEMENT',
                    amount: Money::fromDecimal('5000.00'),
                    bankId: '0201',
                    transactionId: 'FONEPAY-1633238261',
                    drCr: 'XX',
                )],
            );

            self::fail('A drCr other than DR or CR must be rejected.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('drCr', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function e007_field_errors_surface_as_a_field_error_exception(): void
    {
        Http::fake([
            'npi.test/psosettlement/v1/postbatch' => Http::response([
                'responseCode' => 'E007',
                'responseDescription' => 'TECHNICAL VALIDATION FAILED',
                'fieldErrors' => [
                    ['field' => 'batchDetails.batchCount', 'message' => 'Batch size exceeded!'],
                ],
            ]),
        ]);

        try {
            $this->settlement()->post(
                $this->batch(batchCount: 1, controlSum: '5000.00', totalDebit: '0', totalCredit: '5000.00'),
                [$this->credit('SETTL-1', '5000.00')],
            );

            self::fail('An E007 answer must raise a FieldErrorException.');
        } catch (FieldErrorException $exception) {
            self::assertSame(
                ['batchDetails.batchCount' => 'Batch size exceeded!'],
                $exception->toValidationArray(),
            );
        }
    }

    private function settlement(): Settlement
    {
        $domain = app(NchlNpiManager::class)->domain(Settlement::class);

        self::assertInstanceOf(Settlement::class, $domain);

        return $domain;
    }

    private function batch(
        int $batchCount,
        string $controlSum,
        string $totalDebit,
        string $totalCredit,
    ): SettlementBatch {
        return new SettlementBatch(
            messageId: 'FONEPAY-SETTL-123',
            batchCount: $batchCount,
            controlSum: Money::fromDecimal($controlSum),
            totalDebit: Money::fromDecimal($totalDebit),
            totalCredit: Money::fromDecimal($totalCredit),
            settlementDate: '2021-06-08',
            currencyCode: 'NPR',
        );
    }

    private function credit(string $instructionId, string $amount, string $txnId = 'FONEPAY-1633238261'): SettlementTransaction
    {
        return new SettlementTransaction(
            instructionId: $instructionId,
            endToEndId: 'FONEPAY SETTLEMENT',
            amount: Money::fromDecimal($amount),
            bankId: '0201',
            transactionId: $txnId,
            drCr: 'CR',
        );
    }

    private function debit(string $instructionId, string $amount, string $txnId): SettlementTransaction
    {
        return new SettlementTransaction(
            instructionId: $instructionId,
            endToEndId: 'FONEPAY SETTLEMENT',
            amount: Money::fromDecimal($amount),
            bankId: '0201',
            transactionId: $txnId,
            drCr: 'DR',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function acceptedResponse(int $count = 1): array
    {
        return [
            'responseResult' => [
                'fieldErrors' => [],
                'responseDescription' => 'SUCCESS',
                'responseCode' => '000',
            ],
            'batchDetails' => [
                'msgId' => 'FONEPAY-SETTL-123',
                'batchCount' => $count,
                'ctrlSum' => 5000.00,
                'totalDebit' => 0.00,
                'totalCredit' => 5000.00,
                'settlementDate' => '2021-06-08',
                'currencyCode' => 'NPR',
            ],
            'transactionDetailsList' => [],
        ];
    }

    /**
     * Verify the signature against the canonical string the specification
     * documents, using the public half the fixture private key exposes.
     */
    private function assertSignedOver(string $expectedCanonical, string $signature): void
    {
        $key = openssl_pkey_get_public(
            (string) file_get_contents(__DIR__.'/../Fixtures/keys/public.pem'),
        );

        self::assertNotFalse($key, 'The test fixture public key must load.');

        $decoded = base64_decode($signature, true);
        self::assertNotFalse($decoded, 'The token must be base64.');

        self::assertSame(
            1,
            openssl_verify($expectedCanonical, $decoded, $key, OPENSSL_ALGO_SHA256),
            "The signature must cover [{$expectedCanonical}].",
        );
    }

    private function fakeAuth(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a2', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a3', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a4', 'refresh_token' => 'r1', 'expires_in' => 300]),
        ]);
    }
}
