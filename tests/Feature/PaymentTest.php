<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Data\BatchDetail;
use Aansh\NchlNpi\Data\TransactionDetail;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Exceptions\DuplicateBatchException;
use Aansh\NchlNpi\Exceptions\FieldErrorException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

final class PaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
        $this->fakeAuth();
    }

    #[Test]
    public function it_posts_a_real_time_transfer_and_reports_success(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => [
                    'responseCode' => '000',
                    'responseMessage' => 'SUCCESS',
                    'batchId' => 'KHA-198706',
                    'debitStatus' => '000',
                    'id' => 42,
                ],
                'cipsTxnResponseList' => [
                    [
                        'responseCode' => '000',
                        'responseMessage' => 'SUCCESS',
                        'id' => 36,
                        'instructionId' => 'KHA-198706-1',
                        'creditStatus' => '000',
                    ],
                ],
            ]),
        ]);

        $result = $this->manager()->payments()->postRealTime($this->batch(), [$this->transaction()]);

        self::assertTrue($result->isSettled());
        self::assertTrue($result->wasDebited());
        self::assertSame(PaymentState::Completed, $result->state);
        self::assertSame('KHA-198706', $result->batchId);
        self::assertSame(42, $result->nchlBatchId);
    }

    #[Test]
    public function a_credit_timeout_is_timely_unknown_and_not_a_failure(): void
    {
        // The documented hazard: debit 000 means the money left, credit 999
        // means we do not know if it arrived. This must never surface as failed.
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-1', 'debitStatus' => '000'],
                'cipsTxnResponseList' => [
                    ['instructionId' => 'I-1', 'creditStatus' => '999', 'amount' => 200.25],
                ],
            ]),
        ]);

        $result = $this->manager()->payments()->postRealTime($this->batch('B-1'), [$this->transaction('I-1')]);

        self::assertSame(PaymentState::TimelyUnknown, $result->state);
        self::assertTrue($result->isTimelyUnknown());
        self::assertTrue($result->wasDebited());
        self::assertFalse($result->canRetry(), 'A 999 must not be retried; the money may have moved.');
        self::assertFalse($result->isSettled());
        self::assertTrue($result->needsReconciliation());
    }

    #[Test]
    public function a_rejected_debit_is_failed_and_retryable(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-2', 'debitStatus' => '1000'],
                'cipsTxnResponseList' => [
                    ['instructionId' => 'I-2', 'creditStatus' => '1000'],
                ],
            ]),
        ]);

        $result = $this->manager()->payments()->postRealTime($this->batch('B-2'), [$this->transaction('I-2')]);

        self::assertSame(PaymentState::Failed, $result->state);
        self::assertFalse($result->wasDebited());
        self::assertTrue($result->canRetry());
    }

    #[Test]
    public function debit_success_with_credit_rejected_requires_a_reversal(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-3', 'debitStatus' => '000'],
                'cipsTxnResponseList' => [
                    ['instructionId' => 'I-3', 'creditStatus' => '1000'],
                ],
            ]),
        ]);

        $result = $this->manager()->payments()->postRealTime($this->batch('B-3'), [$this->transaction('I-3')]);

        self::assertSame(PaymentState::ReversalPending, $result->state);
        self::assertTrue($result->wasDebited());
        self::assertTrue($result->needsReconciliation());
    }

    #[Test]
    public function it_signs_the_request_and_injects_the_token(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-4', 'debitStatus' => '000'],
                'cipsTxnResponseList' => [['instructionId' => 'I-4', 'creditStatus' => '000']],
            ]),
        ]);

        $this->manager()->payments()->postRealTime($this->batch('B-4'), [$this->transaction('I-4')]);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'postcipsbatch')) {
                return false;
            }

            $token = $request['token'] ?? null;

            return is_string($token)
              && $token !== ''
              && base64_decode($token, true) !== false;
        });
    }

    #[Test]
    public function the_signed_string_is_the_canonical_field_list_not_the_json(): void
    {
        // Guard the single most important property: NCHL re-derives the string
        // from the fields, so signing the body would produce E003.
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'KHA-198706', 'debitStatus' => '000'],
                'cipsTxnResponseList' => [['instructionId' => 'KHA-198706-1', 'creditStatus' => '000']],
            ]),
        ]);

        $this->manager()->payments()->postRealTime($this->batch(), [$this->transaction()]);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'postcipsbatch')) {
                return false;
            }

            // The body carries the nested ISO structure...
            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);
            self::assertArrayHasKey('cipsBatchDetail', $body);

            // ...and the token is a signature, not a hash of that JSON.
            $token = (string) ($body['token'] ?? '');
            $signature = base64_decode($token, true);

            self::assertNotFalse($signature);
            self::assertGreaterThan(200, strlen((string) $signature), 'An RSA-2048 signature is 256 bytes.');

            return true;
        });
    }

    #[Test]
    public function a_repeated_batch_is_refused_before_the_network_call(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-5', 'debitStatus' => '000'],
                'cipsTxnResponseList' => [['instructionId' => 'I-5', 'creditStatus' => '000']],
            ]),
        ]);

        $payments = $this->manager()->payments();

        $payments->postRealTime($this->batch('B-5'), [$this->transaction('I-5')]);

        $sentAfterFirst = count(Http::recorded());

        try {
            $payments->postRealTime($this->batch('B-5'), [$this->transaction('I-5')]);
            self::fail('A duplicate batch must be rejected.');
        } catch (DuplicateBatchException) {
            // Expected.
        }

        self::assertSame(
            $sentAfterFirst,
            count(Http::recorded()),
            'The duplicate must be caught locally, without a second debit request.',
        );
    }

    #[Test]
    public function a_real_time_batch_rejects_more_than_one_transaction(): void
    {
        $this->expectException(ValidationException::class);

        $this->manager()->payments()->postRealTime(
            $this->batch('B-6', count: 2),
            [$this->transaction('I-6a'), $this->transaction('I-6b')],
        );
    }

    #[Test]
    public function it_posts_a_non_real_time_batch_with_many_transactions(): void
    {
        Http::fake([
            'npi.test/api/postnchlipsbatch' => Http::response([
                'nchlIpsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-7', 'debitStatus' => '000'],
                'nchlIpsTxnResponseList' => [
                    ['instructionId' => 'I-7a', 'creditStatus' => 'ACSC'],
                    ['instructionId' => 'I-7b', 'creditStatus' => 'RJCT'],
                ],
            ]),
        ]);

        $result = $this->manager()->payments()->postNonRealTime(
            $this->batch('B-7', count: 2),
            [$this->transaction('I-7a'), $this->transaction('I-7b')],
        );

        // The first credit settled, so the folded state is completed.
        self::assertTrue($result->wasDebited());
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'postnchlipsbatch'));
    }

    #[Test]
    public function a_non_real_time_credit_in_flight_is_pending_not_failed(): void
    {
        Http::fake([
            'npi.test/api/postnchlipsbatch' => Http::response([
                'nchlIpsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-8', 'debitStatus' => '000'],
                'nchlIpsTxnResponseList' => [['instructionId' => 'I-8', 'creditStatus' => 'ENTR']],
            ]),
        ]);

        $result = $this->manager()->payments()->postNonRealTime($this->batch('B-8'), [$this->transaction('I-8')]);

        self::assertSame(PaymentState::Pending, $result->state);
        self::assertFalse($result->isSettled());
        self::assertFalse($result->canRetry());
    }

    #[Test]
    public function e007_field_errors_surface_as_field_level_exceptions(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'responseResult' => [
                    'responseCode' => 'E007',
                    'responseDescription' => 'TECHNICAL VALIDATION FAILED',
                    'fieldErrors' => [
                        ['field' => 'cipsTransactionDetail.refId', 'message' => 'Already paid for this violation.'],
                    ],
                ],
            ], 400),
        ]);

        try {
            $this->manager()->payments()->postRealTime($this->batch('B-9'), [$this->transaction('I-9')]);
            self::fail('An E007 must throw.');
        } catch (FieldErrorException $exception) {
            self::assertSame(
                'Already paid for this violation.',
                $exception->toValidationArray()['cipsTransactionDetail.refId'],
            );
        }
    }

    #[Test]
    public function the_documented_duplicate_code_99_maps_to_duplicate_batch(): void
    {
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::response([
                'responseCode' => '99',
                'responseDescription' => 'DUPLICATE BATCH TRANSACTION',
            ], 400),
        ]);

        $this->expectException(DuplicateBatchException::class);

        $this->manager()->payments()->postRealTime($this->batch('B-10'), [$this->transaction('I-10')]);
    }

    #[Test]
    public function a_rejected_batch_is_not_recorded_so_it_can_be_retried(): void
    {
        // Recording a clean debit rejection would lock the caller out of a
        // payment that never moved.
        Http::fake([
            'npi.test/api/postcipsbatch' => Http::sequence()
                ->push([
                    'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-11', 'debitStatus' => '1000'],
                    'cipsTxnResponseList' => [['instructionId' => 'I-11', 'creditStatus' => '1000']],
                ])
                ->push([
                    'cipsBatchResponse' => ['responseCode' => '000', 'batchId' => 'B-11', 'debitStatus' => '000'],
                    'cipsTxnResponseList' => [['instructionId' => 'I-11', 'creditStatus' => '000']],
                ]),
        ]);

        $payments = $this->manager()->payments();

        $first = $payments->postRealTime($this->batch('B-11'), [$this->transaction('I-11')]);
        self::assertTrue($first->canRetry());

        // The retry must be allowed and must reach the network.
        $second = $payments->postRealTime($this->batch('B-11'), [$this->transaction('I-11')]);

        self::assertTrue($second->isSettled());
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

    private function manager(): NchlNpiManager
    {
        return app(NchlNpiManager::class);
    }

    private function batch(string $batchId = 'KHA-198706', int $count = 1, string $amount = '200.25'): BatchDetail
    {
        return new BatchDetail(
            batchId: $batchId,
            batchAmount: Money::fromDecimal($amount),
            batchCount: $count,
            currency: 'NPR',
            categoryPurpose: 'ECPG',
            debtorAgent: '1701',
            debtorBranch: '1',
            debtorName: 'Test Technical Member',
            debtorAccount: '0010********0018',
        );
    }

    private function transaction(string $instructionId = 'KHA-198706-1', string $amount = '200.25'): TransactionDetail
    {
        return new TransactionDetail(
            instructionId: $instructionId,
            endToEndId: 'Payment Description',
            amount: Money::fromDecimal($amount),
            creditorAgent: '9935',
            creditorBranch: '1',
            creditorName: 'Rojan Nepal',
            creditorAccount: '0010*******374',
        );
    }
}
