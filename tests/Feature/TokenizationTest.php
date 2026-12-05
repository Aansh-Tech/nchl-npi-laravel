<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Data\MandateAuthorisation;
use Aansh\NchlNpi\Data\MandateCancellation;
use Aansh\NchlNpi\Data\MandatePaymentRequest;
use Aansh\NchlNpi\Data\MandatePaymentResult;
use Aansh\NchlNpi\Data\PaymentToken;
use Aansh\NchlNpi\Domain\Tokenization;
use Aansh\NchlNpi\Events\MandateCancelled;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Http\Controllers\MandateCancellationController;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * Pins the e-mandate signing strings and the §9.2.8 recovery rules.
 *
 * The signed strings are the part NPI verifies byte for byte — they cannot be
 * inferred from the JSON body — and the debit/credit fold is the part where a
 * wrong answer costs a real debit, so both are asserted explicitly.
 */
final class TokenizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
        $this->fakeAuth();
    }

    #[Test]
    public function authorise_signs_the_ten_field_string_and_makes_no_http_call(): void
    {
        // The tokenization gateway is a browser page, so the package must build
        // and sign the form without ever posting it.
        $result = $this->tokenization()->authorise($this->authorisation());

        self::assertSame('https://npi.test/tokenization-gw/loginpage', $result['url']);
        self::assertSame('MOCO@999', $result['form']['participantId']);
        self::assertSame('1000.00', $result['form']['amount']);
        self::assertSame('F', $result['form']['debitType']);

        $this->assertSignedOver(
            'MOCO@999,9800000000,USER@999,9800000000,payer@example.com,1000.00,F,1,2026-01-01,2026-12-31',
            $result['form']['token'],
        );

        // The gateway string is the only one in this domain that does NOT
        // terminate with the NPI user id, so the expected string above is also
        // the regression test for that.
        Http::assertNothingSent();
    }

    #[Test]
    public function authorize_url_appends_the_signed_form_as_a_query_string(): void
    {
        $url = $this->tokenization()->authorizeUrl($this->authorisation());

        self::assertStringStartsWith('https://npi.test/tokenization-gw/loginpage?', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame('MOCO@999', $query['participantId'] ?? null);
        self::assertArrayHasKey('token', $query);

        $this->assertSignedOver(
            'MOCO@999,9800000000,USER@999,9800000000,payer@example.com,1000.00,F,1,2026-01-01,2026-12-31',
            (string) $query['token'],
        );

        Http::assertNothingSent();
    }

    #[Test]
    public function stage_payment_signs_the_eight_field_string_byte_for_byte(): void
    {
        Http::fake([
            'npi.test/tokenization/stagepayment' => Http::response([
                'responseCode' => '000',
                'responseMessage' => 'SUCCESS',
                'recDate' => '20220505035359672',
                'participantId' => 'MOCO@999',
                'paymentToken' => 'PT-1',
                'amount' => 10.00,
                'chargeAmount' => 0.00,
                'chargeLiability' => 'CG',
                'appId' => 'GON-7-TVRS-1',
                'instructionId' => '123456',
                'refId' => '123',
                'particulars' => 'test',
                'remarks' => 'test',
                'addnField1' => '',
                'addnField2' => '',
                'secondaryAuthorizationRequired' => 'Y',
                'token' => '',
            ]),
        ]);

        $token = $this->tokenization()->stagePayment($this->paymentRequest());

        self::assertTrue($token->isSuccessful());
        self::assertTrue($token->requiresSecondaryAuthorisation());
        self::assertSame('PT-1', $token->paymentToken);
        self::assertSame('10.00', $token->amount->toDecimal());

        $this->assertTokenSigns(
            'MOCO@999,MANDATE-1,USER@999,10.00,GON-7-TVRS-1,123456,123,TESTUSER@999',
            'tokenization/stagepayment',
        );
    }

    #[Test]
    public function request_payment_signs_the_five_field_string_and_sends_the_otp_only_when_given(): void
    {
        Http::fake([
            'npi.test/tokenization/requestpayment' => Http::response($this->paymentResponse('000', '000')),
        ]);

        $this->tokenization()->requestPayment(
            participantId: 'SIDP1',
            token: $this->stagedToken(requiresSecondary: false),
            amount: Money::fromDecimal('10'),
            appId: 'R2P-884-APP-1',
        );

        Http::assertSent(function (ClientRequest $request): bool {
            if (! str_contains($request->url(), 'tokenization/requestpayment')) {
                return false;
            }

            // Without `secondaryAuthorizationRequired: Y` there is no OTP to
            // send, and an explicit null would be validated and rejected.
            self::assertArrayNotHasKey('authorizationToken', $request->data());

            return true;
        });

        $this->assertTokenSigns(
            'SIDP1,PT-1,10.00,R2P-884-APP-1,TESTUSER@999',
            'tokenization/requestpayment',
        );
    }

    #[Test]
    public function request_payment_includes_the_authorization_token_when_supplied(): void
    {
        Http::fake([
            'npi.test/tokenization/requestpayment' => Http::response($this->paymentResponse('000', '000')),
        ]);

        $this->tokenization()->requestPayment(
            participantId: 'SIDP1',
            token: $this->stagedToken(requiresSecondary: true),
            amount: Money::fromDecimal('10'),
            appId: 'R2P-884-APP-1',
            authorizationToken: '123456',
        );

        Http::assertSent(function (ClientRequest $request): bool {
            if (! str_contains($request->url(), 'tokenization/requestpayment')) {
                return false;
            }

            self::assertSame('123456', $request->data()['authorizationToken'] ?? null);

            return true;
        });
    }

    #[Test]
    public function request_payment_refuses_to_call_npi_when_the_otp_is_required_but_missing(): void
    {
        try {
            $this->tokenization()->requestPayment(
                participantId: 'SIDP1',
                token: $this->stagedToken(requiresSecondary: true),
                amount: Money::fromDecimal('10'),
                appId: 'R2P-884-APP-1',
            );

            self::fail('A mandatory OTP must be enforced before the round trip.');
        } catch (ValidationException) {
            // Expected.
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function renew_signs_the_three_field_string_and_maps_t015_to_a_readable_reason(): void
    {
        Http::fake([
            'npi.test/tokenization/renew' => Http::response([
                'responseCode' => 'T015',
                'responseMessage' => 'Invalid Mandate Token',
                'responseStatus' => 'FAILED',
            ]),
        ]);

        $renewal = $this->tokenization()->renew('SIDP1', 'MANDATE-EXPIRED');

        self::assertFalse($renewal->isRenewed());
        self::assertNotNull($renewal->failureReason());
        self::assertStringContainsString('invalid', strtolower((string) $renewal->failureReason()));

        $this->assertTokenSigns(
            'SIDP1,MANDATE-EXPIRED,TESTUSER@999',
            'tokenization/renew',
        );
    }

    #[Test]
    public function verify_maps_the_paid_status_to_is_paid(): void
    {
        Http::fake([
            'npi.test/tokenization/verify' => Http::response([
                'responseCode' => '000',
                'responseStatus' => 'PAID',
                'responseMessage' => 'Success',
                'debitReasonDesc' => 'SUCCESS',
                'creditReasonDesc' => 'SUCCESS',
                'token' => '',
            ]),
        ]);

        $verification = $this->tokenization()->verify('SIDP1', 'R2P-884-APP-1', Money::fromDecimal('10'), 'PT-1');

        self::assertTrue($verification->isPaid());
        self::assertSame('PAID', $verification->responseStatus);

        $this->assertTokenSigns(
            'SIDP1,R2P-884-APP-1,10.00,PT-1,TESTUSER@999',
            'tokenization/verify',
        );
    }

    #[Test]
    public function a_credit_timeout_is_timely_unknown_and_must_not_be_repaid(): void
    {
        // §9.2.8: a credit of 999 may have landed, so the member reconciles and
        // must not raise a new payment.
        $result = MandatePaymentResult::fromArray($this->paymentResponse('000', '999'));

        self::assertTrue($result->isTimelyUnknown());
        self::assertFalse($result->isSettled());
        self::assertTrue($result->wasDebited());
        self::assertFalse($result->needsNewPayment(), 'A timed-out credit must be reconciled, never repaid.');
    }

    #[Test]
    public function a_failed_credit_after_a_good_debit_needs_a_new_payment(): void
    {
        // §9.2.8: connectIPS reverses the debit, so the member has to initiate a
        // new payment to actually collect.
        $result = MandatePaymentResult::fromArray($this->paymentResponse('000', '1000'));

        self::assertFalse($result->isSettled());
        self::assertFalse($result->isTimelyUnknown());
        self::assertTrue($result->wasDebited());
        self::assertTrue($result->needsNewPayment());
    }

    #[Test]
    public function a_failed_debit_never_needs_a_new_payment(): void
    {
        $result = MandatePaymentResult::fromArray($this->paymentResponse('1000', '1000'));

        self::assertFalse($result->wasDebited());
        self::assertFalse($result->needsNewPayment());
    }

    #[Test]
    public function cancel_signs_the_five_field_string(): void
    {
        Http::fake([
            'npi.test/tokenization/cancel' => Http::response([
                'responseCode' => '000',
                'responseMessage' => 'SUCCESS',
                'data' => [
                    'participantId' => 'MOCO@999',
                    'identifier' => '9800000000',
                    'userIdentifier' => 'USER@999',
                    'mandateToken' => 'MANDATE-1',
                ],
            ]),
        ]);

        $result = $this->tokenization()->cancel($this->cancellation());

        self::assertTrue($result->isCancelled());
        self::assertSame('MANDATE-1', $result->mandateToken);

        $this->assertTokenSigns(
            'MOCO@999,9800000000,USER@999,MANDATE-1,CUST,TESTUSER@999',
            'tokenization/cancel',
        );
    }

    #[Test]
    public function the_cancellation_controller_acknowledges_with_a_signature_over_the_identifier_trio(): void
    {
        Event::fake([MandateCancelled::class]);

        $request = Request::create(
            uri: '/api/nchl-npi/mandate/cancel',
            method: 'POST',
            content: json_encode([
                'identifier' => '9800000000',
                'amount' => '1000.00',
                'debitType' => 'F',
                'mobileNo' => '9800000000',
                'mandateTokenNickName' => 'Rent',
                'mandateTokenType' => 'EMANDATE',
                'entryId' => 'ENTRY-1',
                'participantId' => 'MOCO@999',
                'userIdentifier' => 'USER@999',
                'mandateToken' => 'MANDATE-1',
                'remarks' => 'cancelled by payer',
                'email' => 'payer@example.com',
                'token' => 'inbound-signature',
            ], JSON_THROW_ON_ERROR),
        );

        $response = app(MandateCancellationController::class)($request);

        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);

        self::assertSame('000', $body['responseCode'] ?? null);
        self::assertSame('SUCCESS', $body['responseMessage'] ?? null);
        self::assertSame('ENTRY-1', $body['data']['entryId'] ?? null);

        $token = $body['data']['token'] ?? null;
        self::assertIsString($token);
        self::assertNotSame('', $token);

        // The ack signs identifier,participantId,entryId — not the payload — so
        // NPI can tell the notification reached the right participant.
        $this->assertSignedOver('9800000000,MOCO@999,ENTRY-1', $token);

        Event::assertDispatched(MandateCancelled::class);
    }

    private function tokenization(): Tokenization
    {
        $domain = app(NchlNpiManager::class)->domain(Tokenization::class);

        self::assertInstanceOf(Tokenization::class, $domain);

        return $domain;
    }

    private function authorisation(): MandateAuthorisation
    {
        return new MandateAuthorisation(
            participantId: 'MOCO@999',
            identifier: '9800000000',
            userIdentifier: 'USER@999',
            mobileNo: '9800000000',
            email: 'payer@example.com',
            amount: Money::fromDecimal('1000'),
            debitType: 'F',
            frequency: '1',
            mandateStartDate: '2026-01-01',
            mandateExpiryDate: '2026-12-31',
        );
    }

    private function paymentRequest(): MandatePaymentRequest
    {
        return new MandatePaymentRequest(
            participantId: 'MOCO@999',
            mandateToken: 'MANDATE-1',
            userIdentifier: 'USER@999',
            amount: Money::fromDecimal('10'),
            appId: 'GON-7-TVRS-1',
            instructionId: '123456',
            refId: '123',
            particulars: 'test',
            remarks: 'test',
        );
    }

    private function cancellation(): MandateCancellation
    {
        return new MandateCancellation(
            participantId: 'MOCO@999',
            identifier: '9800000000',
            userIdentifier: 'USER@999',
            mandateToken: 'MANDATE-1',
            cancelReasonCode: 'CUST',
            cancelReasonMessage: 'Cancelled by customer',
        );
    }

    private function stagedToken(bool $requiresSecondary): PaymentToken
    {
        return PaymentToken::fromArray([
            'responseCode' => '000',
            'participantId' => 'SIDP1',
            'paymentToken' => 'PT-1',
            'amount' => 10.0,
            'appId' => 'R2P-884-APP-1',
            'secondaryAuthorizationRequired' => $requiresSecondary ? 'Y' : 'N',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentResponse(string $debit, string $credit): array
    {
        return [
            'responseCode' => '000',
            'responseMessage' => 'SUCCESS',
            'participantId' => 'SIDP1',
            'paymentToken' => 'PT-1',
            'debitStatus' => $debit,
            'creditStatus' => $credit,
            'amount' => 10.0,
            'appId' => 'R2P-884-APP-1',
            'txnId' => 13559135,
            'debitDescription' => 'SUCCESS',
            'creditDescription' => $credit === '000' ? 'SUCCESS' : 'FAILED',
        ];
    }

    /**
     * Verify a signature against the documented canonical string, using the
     * public half of the fixture key the connection signs with.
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

    /**
     * Verify the token actually sent to $pathFragment signs $expectedPlain.
     */
    private function assertTokenSigns(string $expectedPlain, string $pathFragment): void
    {
        $found = false;

        Http::assertSent(function (ClientRequest $request) use ($expectedPlain, $pathFragment, &$found): bool {
            if (! str_contains($request->url(), $pathFragment)) {
                return false;
            }

            $token = $request['token'] ?? null;
            $decoded = is_string($token) ? base64_decode($token, true) : false;

            if ($decoded === false) {
                return false;
            }

            $found = $this->verifiesWithFixtureKey($expectedPlain, $decoded);

            return $found;
        });

        self::assertTrue($found, "The token sent to [{$pathFragment}] does not sign [{$expectedPlain}].");
    }

    private function verifiesWithFixtureKey(string $plain, string $signature): bool
    {
        $key = openssl_pkey_get_public(
            (string) file_get_contents(__DIR__.'/../Fixtures/keys/public.pem'),
        );

        if ($key === false) {
            return false;
        }

        return openssl_verify($plain, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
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
