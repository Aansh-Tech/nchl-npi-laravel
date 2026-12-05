<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Data\VpaPayment;
use Aansh\NchlNpi\Domain\Vpa;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

final class VpaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
        $this->fakeAuth();
    }

    #[Test]
    public function fetch_account_puts_the_signature_in_request_token(): void
    {
        Http::fake([
            'npi.test/vpa/account/detail' => Http::response([
                'responseCode' => '000',
                'responseStatus' => 'SUCCESS',
                'responseMessage' => 'Account Detail',
                'responseData' => [
                    'requestIdentifier' => '20221103150555130N0h',
                    'originatorUniqueId' => 'VPA-116',
                    'vpa' => '9855555555',
                    'bankId' => '2501',
                    'acctName' => 'ANKI*****PANE',
                    'accountId' => '0010********0018',
                    'token' => 'server-token',
                    'branchId' => '1',
                ],
                'responseErrors' => [],
            ]),
        ]);

        $account = $this->vpa()->fetchAccount('VPA-116', '9855555555', '2501');

        self::assertTrue($account->isResolved());
        self::assertSame('20221103150555130N0h', $account->requestIdentifier);
        self::assertSame('ANKI*****PANE', $account->accountName);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'vpa/account/detail')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);

            // This endpoint signs into `requestToken`; a `token` field would be
            // ignored by NPI and answered with E003.
            self::assertArrayNotHasKey('token', $body);
            self::assertArrayHasKey('requestToken', $body);

            $this->assertSignedOver(
                'VPA-116,9855555555,2501,TESTUSER@999',
                (string) $body['requestToken'],
            );

            return true;
        });
    }

    #[Test]
    public function pay_signs_the_nine_field_string_and_injects_token(): void
    {
        Http::fake([
            'npi.test/vpa/paywithvpa' => Http::response($this->paidResponse('000', '000')),
        ]);

        $this->vpa()->pay($this->payment());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'vpa/paywithvpa')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);

            self::assertArrayHasKey('token', $body);
            self::assertArrayNotHasKey('requestToken', $body);

            $this->assertSignedOver(
                'VPA-116,REQ-1,9855555555,2501,0401,53,0530039999999999,200.00,TESTUSER@999',
                (string) $body['token'],
            );

            return true;
        });
    }

    #[Test]
    public function a_credit_timeout_is_timely_unknown_and_not_settled(): void
    {
        Http::fake([
            'npi.test/vpa/paywithvpa' => Http::response($this->paidResponse('000', '999')),
        ]);

        $result = $this->vpa()->pay($this->payment());

        self::assertTrue($result->isTimelyUnknown());
        self::assertFalse($result->isSettled());
        self::assertTrue($result->wasDebited(), 'The debit succeeded, so the money may have moved.');
    }

    #[Test]
    public function debit_and_credit_of_zero_are_settled(): void
    {
        Http::fake([
            'npi.test/vpa/paywithvpa' => Http::response($this->paidResponse('000', '000')),
        ]);

        $result = $this->vpa()->pay($this->payment());

        self::assertTrue($result->isSettled());
        self::assertFalse($result->isTimelyUnknown());
        self::assertSame('712020253', $result->npiBatchId);
        self::assertSame('12346404', $result->npiTransactionId);
    }

    #[Test]
    public function a_rejected_debit_is_not_debited(): void
    {
        Http::fake([
            'npi.test/vpa/paywithvpa' => Http::response($this->paidResponse('1000', '1000')),
        ]);

        $result = $this->vpa()->pay($this->payment());

        self::assertFalse($result->wasDebited());
        self::assertFalse($result->isSettled());
        self::assertFalse($result->isTimelyUnknown());
    }

    #[Test]
    public function report_by_date_rejects_a_span_over_ninety_days_before_the_network_call(): void
    {
        try {
            $this->vpa()->reportByDate('2023-01-01', '2023-06-30');
            self::fail('A span over 90 days must be rejected.');
        } catch (ValidationException) {
            // Expected.
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function report_by_date_rejects_an_inverted_range(): void
    {
        $this->expectException(ValidationException::class);

        $this->vpa()->reportByDate('2023-09-01', '2023-08-02');
    }

    #[Test]
    public function report_by_originator_returns_null_when_npi_has_no_record(): void
    {
        Http::fake([
            'npi.test/vpa/transactiondetailbyid' => Http::response([
                'responseCode' => 'E007',
                'responseStatus' => 'FAILED',
                'responseMessage' => 'Transaction Not Found',
                'responseErrors' => [],
            ]),
        ]);

        self::assertNull($this->vpa()->reportByOriginator('WNIC32944911393'));
    }

    #[Test]
    public function participants_are_typed_by_their_kind(): void
    {
        Http::fake([
            'npi.test/vpa/detail' => Http::response([
                'responseCode' => '000',
                'responseStatus' => 'SUCCESS',
                'responseMessage' => 'SUCCESS',
                'responseData' => [
                    ['name' => 'NIC Asia Bank Ltd', 'code' => '2301', 'type' => 'BANK'],
                    ['name' => 'connectIPS', 'code' => 'CONNECTIPS', 'type' => 'CIPS'],
                    ['name' => 'Khalti', 'code' => 'WAL-10-KHA-2', 'type' => 'PSP'],
                ],
                'responseErrors' => [],
            ]),
        ]);

        $participants = $this->vpa()->participants();

        self::assertCount(3, $participants);
        self::assertTrue($participants[0]->isBank());
        self::assertSame('2301', $participants[0]->code);
        self::assertTrue($participants[1]->isCips());
        self::assertTrue($participants[2]->isPsp());
        self::assertSame('WAL-10-KHA-2', $participants[2]->code);
        self::assertFalse($participants[0]->isPsp());
    }

    #[Test]
    public function report_by_date_reads_the_nested_row_list(): void
    {
        Http::fake([
            'npi.test/vpa/transaction/detail' => Http::response([
                'responseCode' => '000',
                'responseStatus' => 'SUCCESS',
                'responseMessage' => 'SUCCESS',
                'responseData' => [
                    'page' => 1,
                    'totalResult' => 1,
                    'totalPages' => 1,
                    'data' => [
                        [
                            'vpa' => '9855555555',
                            'txnAmount' => 200,
                            'requestIdentifier' => 'REQ-1',
                            'isoTxnId' => 'ISO-1',
                            'txnDate' => '2023-08-02',
                            'bankId' => '2501',
                            'creditStatus' => 'DEFER',
                            'debitStatus' => '000',
                            'chargeAmount' => 5,
                            'originatorUniqueId' => 'VPA-116',
                            'endToEndId' => 'E2E-1',
                            'referenceId' => 'REF-1',
                            'data1' => null,
                            'data2' => null,
                            'remarks' => 'Test VPA Payment',
                        ],
                    ],
                ],
                'responseErrors' => [],
            ]),
        ]);

        $rows = $this->vpa()->reportByDate('2023-08-02', '2023-09-01');

        self::assertCount(1, $rows);
        self::assertSame('9855555555', $rows[0]->vpa);
        self::assertSame('200.00', $rows[0]->amount->toDecimal());
        self::assertTrue($rows[0]->isDebited());
        self::assertTrue($rows[0]->isCredited(), 'DEFER is a deferred success.');
        self::assertFalse($rows[0]->needsReconciliation());
        self::assertSame('5.00', $rows[0]->chargeAmount?->toDecimal());
    }

    private function vpa(): Vpa
    {
        $domain = app(NchlNpiManager::class)->domain(Vpa::class);

        self::assertInstanceOf(Vpa::class, $domain);

        return $domain;
    }

    private function payment(): VpaPayment
    {
        return new VpaPayment(
            originatorUniqueId: 'VPA-116',
            vpa: '9855555555',
            bankId: '2501',
            requestIdentifier: 'REQ-1',
            debtorAgent: '0401',
            debtorBranch: '53',
            debtorAccountId: '0530039999999999',
            debtorName: 'Raj Shrestha',
            amount: Money::fromDecimal('200'),
            remark: 'Test VPA Payment',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paidResponse(string $debit, string $credit): array
    {
        return [
            'requestIdentifier' => 'REQ-1',
            'originatorUniqueId' => 'VPA-116',
            'vpa' => '9855555555',
            'debitStatus' => $debit,
            'creditStatus' => $credit,
            'npiBatchId' => '712020253',
            'npiTransactionId' => '12346404',
        ];
    }

    /**
     * Verify the signature against the canonical string the specification
     * documents, using the same public half the fixture private key exposes.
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
