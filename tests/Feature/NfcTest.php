<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Data\NfcPayment;
use Aansh\NchlNpi\Domain\Nfc;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

final class NfcTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
        $this->fakeAuth();
    }

    #[Test]
    public function create_payment_signs_the_seven_field_string_and_injects_token(): void
    {
        // The documented path contains a literal space, so the stub is matched
        // with a wildcard: the URI layer percent-encodes it on the wire.
        Http::fake([
            'npi.test/api/v1/nfc/create*' => Http::response($this->createdResponse('000', 'DEFER')),
        ]);

        $this->nfc()->createPayment($this->payment());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'api/v1/nfc/create')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);

            self::assertArrayHasKey('token', $body);
            self::assertSame('NFC_POS', $body['instrument']);

            // instructionId,nfcCode,acquirerId,amount,merchantBillNo,
            // localTransactionDateTime,merchantCategoryCode,userId
            $this->assertSignedOver(
                'NFC-INST-1,NFCCODE123,00010008,2.50,BILL-9001,20230209120000000,5411,TESTUSER@999',
                (string) $body['token'],
            );

            return true;
        });
    }

    #[Test]
    public function a_deferred_credit_is_success_not_failure(): void
    {
        Http::fake([
            'npi.test/api/v1/nfc/create*' => Http::response($this->createdResponse('000', 'DEFER')),
        ]);

        $result = $this->nfc()->createPayment($this->payment());

        self::assertTrue($result->isSettled(), 'A DEFER credit settled later; it is a success.');
        self::assertTrue($result->wasDebited());
        self::assertFalse($result->isTimelyUnknown());
        self::assertSame('2302090000005018JSD', $result->nfcTransactionId);
    }

    #[Test]
    public function void_signs_the_five_field_string_without_the_user_id(): void
    {
        Http::fake([
            'npi.test/nQR/v1/cancel' => Http::response([
                'responseCode' => '000',
                'responseMessage' => 'SUCCESS',
                'refundType' => 'FULL',
                'amount' => 2.5,
                'refundCancellationFlg' => 'C',
                'refundNQrTxnId' => 'REFUND-1',
                'orgnNfcTxnId' => '2302090000005018JSD',
            ]),
        ]);

        $refund = $this->nfc()->void(
            originalNfcTxnId: '2302090000005018JSD',
            issuerId: '00010008',
            amount: Money::fromDecimal('2.50'),
            refundReasonCode: 'CUST',
            instructionId: 'VOID-1',
        );

        self::assertTrue($refund->isCancelled());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'nQR/v1/cancel')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);
            self::assertSame('NFC', $body['network']);
            self::assertSame('FULL', $body['refundType']);

            $this->assertSignedOver(
                '2302090000005018JSD,00010008,2.50,CUST,VOID-1',
                (string) $body['token'],
            );

            return true;
        });
    }

    #[Test]
    public function report_is_unsigned_and_parses_the_response_body_rows(): void
    {
        Http::fake([
            'npi.test/api/v1/nfc/report' => Http::response([
                'responseCode' => '000',
                'responseMessage' => 'SUCCESS',
                'responseBody' => [
                    [
                        'sessionSrlNo' => 'SESSION-1',
                        'recordDate' => '2023-02-09',
                        'instructionId' => 'NFC-INST-1',
                        'acquirerId' => '00010008',
                        'issuerId' => '00010001',
                        'network' => 'NFC',
                        'amount' => 2.5,
                        'interchangeFee' => 0.05,
                        'transactionFee' => 0.02,
                        'debitStatus' => '000',
                        'creditStatus' => 'DEFER',
                        'payerName' => 'Raj Shrestha',
                        'payerMobileNumber' => '9800000000',
                        'merchantName' => 'Coffee Shop',
                        'merchantTransactionReference' => 'MREF-1',
                        'merchantBillNo' => 'BILL-9001',
                        'nfcTxnId' => '2302090000005018JSD',
                    ],
                ],
            ]),
        ]);

        $rows = $this->nfc()->report(['sessionSrlNo' => 'SESSION-1']);

        self::assertCount(1, $rows);
        self::assertTrue($rows[0]->isDebited());
        self::assertTrue($rows[0]->isCredited());
        self::assertSame('2302090000005018JSD', $rows[0]->nfcTransactionId);
        self::assertSame('2.50', $rows[0]->amount->toDecimal());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'api/v1/nfc/report')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);
            self::assertIsArray($body);

            // The report is a bearer read: a token key would be ignored by NPI.
            self::assertArrayNotHasKey('token', $body);
            self::assertSame('SESSION-1', $body['sessionSrlNo']);

            return true;
        });
    }

    private function nfc(): Nfc
    {
        $domain = app(NchlNpiManager::class)->domain(Nfc::class);

        self::assertInstanceOf(Nfc::class, $domain);

        return $domain;
    }

    private function payment(): NfcPayment
    {
        return new NfcPayment(
            acquirerId: '00010008',
            amount: Money::fromDecimal('2.50'),
            discountFee: Money::fromDecimal('0'),
            instructionId: 'NFC-INST-1',
            localTransactionDateTime: '20230209120000000',
            merchantBillNo: 'BILL-9001',
            merchantCategoryCode: '5411',
            merchantCity: 'KATHMANDU',
            merchantName: 'Coffee Shop',
            merchantPan: 'PAN-1',
            merchantStatus: 'ACTIVE',
            narration: 'NFC tap',
            nfcCode: 'NFCCODE123',
            payerPanId: 'PAYER-1',
            storeLevel: '1',
            terminal: 'T-1',
            transactionFee: Money::fromDecimal('0'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createdResponse(string $responseCode, string $credit): array
    {
        return [
            'responseCode' => $responseCode,
            'responseMessage' => 'SUCCESS',
            'nfcTxnId' => '2302090000005018JSD',
            'instructionId' => 'NFC-INST-1',
            'npiBatchId' => '712329522',
            'npiTransactionId' => '12656518',
            'validationTraceId' => 'TRACE-1',
            'acquirerId' => '00010008',
            'amount' => 2.5,
            'currencyCode' => 'NPR',
            'debitStatus' => '000',
            'creditStatus' => $credit,
            'debitDescription' => 'SUCCESS',
            'creditDescription' => 'DEFERRED',
        ];
    }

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
