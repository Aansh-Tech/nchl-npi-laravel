<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Client\CaSignatureVerifier;
use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\SignatureSigner;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Data\R2pInbound;
use Aansh\NchlNpi\Data\R2pRequest;
use Aansh\NchlNpi\Data\R2pResponse;
use Aansh\NchlNpi\Domain\R2p;
use Aansh\NchlNpi\Http\Middleware\VerifyNchlSignature;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\R2pTokenStrings;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * Pins the R2P signing strings, which are the part NPI verifies byte for byte
 * and therefore the part that cannot be inferred from the JSON body.
 */
final class R2pTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The inbound verifier needs NCHL's public key; the fixture keypair
        // stands in for the CA bundle so verification runs for real.
        $this->configureConnection([
            'ca_path' => $this->fixturePath('public.pem'),
        ]);

        $this->fakeAuth();
    }

    #[Test]
    public function participants_signs_only_the_npi_user_id(): void
    {
        Http::fake([
            'npi.test/r2p/v1/participants' => Http::response([
                'responseCode' => '000',
                'responseData' => [
                    'timeStamp' => '2022-10-20 09:54:20',
                    'statusCode' => '200',
                    'status' => 'Success',
                    'message' => 'Successfully retrieved participants.',
                    'responseData' => [
                        [
                            'participantCode' => 'MORU@999',
                            'participantName' => 'Moru wallet',
                            'allowedIdentificationCode' => 'M',
                        ],
                    ],
                ],
                'responseStatus' => 'SUCCESS',
            ]),
        ]);

        $participants = $this->r2p()->participants('MORU@999');

        self::assertCount(1, $participants);
        self::assertSame('MORU@999', $participants[0]->participantCode);
        self::assertTrue($participants[0]->acceptsMobile());
        self::assertFalse($participants[0]->acceptsAccount());

        $this->assertTokenSigns('TESTUSER@999', 'r2p/v1/participants');
    }

    #[Test]
    public function request_signs_the_documented_eight_field_string(): void
    {
        Http::fake([
            'npi.test/r2p/v1/request' => Http::response([
                'responseCode' => '000',
                'responseDescription' => 'SUCCESS',
                'data' => [
                    'responseCode' => '200',
                    'responseStatus' => 'Success',
                    'responseMessage' => 'Request to pay received.',
                    'requestToPayId' => 'IME2210230000827JX9Z',
                    'originatorUniqueId' => '15',
                    'status' => 'RECEIVED',
                    'requestExpiryDate' => '2022-10-24 04:17:29',
                    'amount' => 23.45,
                ],
            ]),
        ]);

        $result = $this->r2p()->request($this->requestToPay());

        self::assertTrue($result->wasReceived());
        self::assertSame('IME2210230000827JX9Z', $result->requestToPayId);
        self::assertSame('23.45', $result->amount?->toDecimal());

        $this->assertTokenSigns(
            '15,MORU@999,M,U,Moru wallet,23.45,N,TESTUSER@999',
            'r2p/v1/request',
        );
    }

    #[Test]
    public function respond_signs_the_documented_nine_field_string(): void
    {
        Http::fake([
            'npi.test/r2p/v1/payment' => Http::response([
                'responseCode' => '000',
                'responseDescription' => 'SUCCESS',
                'data' => [
                    'responseCode' => '200',
                    'requestToPayId' => 'IME2210230000827JX9Z',
                    'originatorUniqueId' => '15',
                    'debitStatus' => '000',
                    'creditStatus' => '000',
                    'amount' => 23.45,
                ],
            ]),
        ]);

        $result = $this->r2p()->respond($this->payerResponse());

        self::assertTrue($result->wasDebited());
        self::assertTrue($result->isSettled());

        $this->assertTokenSigns(
            'IME2210230000827JX9Z,15,A,0010000000000018,1701,Moru wallet,23.45,N,TESTUSER@999',
            'r2p/v1/payment',
        );
    }

    #[Test]
    public function the_inbound_payer_response_uses_the_labelled_token_form(): void
    {
        $payload = [
            'requestToPayId' => 'IME2210230000827JX9Z',
            'originatorUniqueId' => '15',
            'responseCode' => '000',
            'responseMessage' => 'Accepted by payer',
            'timestamp' => '2022-10-23 12:00:00',
            'token' => 'ignored',
        ];

        self::assertSame(
            'REQUESTTOPAYID:IME2210230000827JX9Z,ORIGINATORUNIQUEID:15,RESPONSECODE:000,RESPONSEMESSAGE:Accepted by payer',
            (string) R2pTokenStrings::payerResponse($payload),
        );
    }

    #[Test]
    public function the_ca_verifier_fails_closed_when_no_ca_is_configured(): void
    {
        // Built directly rather than through the container so the absence of a
        // CA is explicit and not masked by the shared test connection.
        $config = ConnectionConfig::fromArray('no-ca', [
            'user_id' => 'TESTUSER@999',
            'base_url' => 'https://npi.test',
            'private_key' => $this->fixturePrivateKey(),
        ]);

        self::assertNull($config->caPath);

        $verifier = new CaSignatureVerifier(
            config: $config,
            keys: new KeyStore,
            signer: new SignatureSigner(new KeyStore),
        );

        self::assertFalse(
            $verifier->verify('anything', base64_encode('not a signature')),
            'Without a CA there is no way to prove the sender, so verification must fail.',
        );
    }

    #[Test]
    public function the_middleware_rejects_a_forged_token(): void
    {
        $middleware = $this->middleware();

        $request = Request::create(
            uri: '/r2p/payer',
            method: 'POST',
            content: json_encode([
                'requestToPayId' => 'IME2210230000827JX9Z',
                'originatorUniqueId' => '15',
                'responseCode' => '000',
                'responseMessage' => 'Accepted by payer',
                'token' => base64_encode('forged'),
            ], JSON_THROW_ON_ERROR),
        );

        $response = $middleware->handle(
            $request,
            static fn (): JsonResponse => new JsonResponse(['status' => 'passed']),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['status' => 'rejected'], json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function the_middleware_passes_a_genuinely_signed_payload(): void
    {
        $plain = 'REQUESTTOPAYID:IME2210230000827JX9Z,ORIGINATORUNIQUEID:15,RESPONSECODE:000,RESPONSEMESSAGE:Accepted by payer';

        $signature = '';
        $signed = openssl_sign($plain, $signature, $this->privateKey(), OPENSSL_ALGO_SHA256);
        self::assertTrue($signed);

        $request = Request::create(
            uri: '/r2p/payer',
            method: 'POST',
            content: json_encode([
                'requestToPayId' => 'IME2210230000827JX9Z',
                'originatorUniqueId' => '15',
                'responseCode' => '000',
                'responseMessage' => 'Accepted by payer',
                'token' => base64_encode($signature),
            ], JSON_THROW_ON_ERROR),
        );

        $response = $this->middleware()->handle(
            $request,
            static fn (): JsonResponse => new JsonResponse(['status' => 'passed']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'passed'], json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function an_accepted_inbound_confirmation_maps_to_an_accepted_data_object(): void
    {
        $inbound = R2pInbound::fromArray([
            'requestToPayId' => 'IME2210230000827JX9Z',
            'originatorUniqueId' => '15',
            'acceptedRejectedFlag' => 'A',
            'debitBankAccount' => '0010000000000018',
            'debitBankCode' => '1701',
            'debitBranchCode' => '1',
            'payBatchId' => 'PB-1',
            'payTxnId' => 'PT-1',
            'debitStatus' => '000',
            'creditStatus' => '000',
            'amount' => '23.45',
            'amountVaryFlag' => 'N',
            'senderName' => 'Moru wallet',
            'payerMessage' => 'Paid',
            'timestamp' => '2022-10-23 12:00:00',
            'token' => 'abc',
        ]);

        self::assertTrue($inbound->wasAccepted());
        self::assertTrue($inbound->debit->isDebited());
        self::assertTrue($inbound->credit->isCredited());
        self::assertSame('23.45', $inbound->amount?->toDecimal());
        self::assertFalse($inbound->amountVaryFlag);
    }

    /**
     * Verify the token that was actually sent signs the expected string with the
     * connection's key. This is the assertion that catches a field-order slip.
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

            $verified = openssl_verify($expectedPlain, $decoded, $this->publicKey(), OPENSSL_ALGO_SHA256);

            $found = $verified === 1;

            return $found;
        });

        self::assertTrue($found, "The token sent to [{$pathFragment}] does not sign [{$expectedPlain}].");
    }

    /**
     * The R2P domain. Resolved through the manager's generic resolver because
     * the manager's own convenience accessor is owned by another change.
     */
    private function r2p(): R2p
    {
        $domain = $this->manager()->domain(R2p::class);

        self::assertInstanceOf(R2p::class, $domain);

        return $domain;
    }

    private function middleware(): VerifyNchlSignature
    {
        $config = $this->manager()->config();

        return new VerifyNchlSignature(
            verifier: new CaSignatureVerifier(
                config: $config,
                keys: new KeyStore,
                signer: new SignatureSigner(new KeyStore),
            ),
            fields: 'REQUESTTOPAYID:requestToPayId,ORIGINATORUNIQUEID:originatorUniqueId,RESPONSECODE:responseCode,RESPONSEMESSAGE:responseMessage',
        );
    }

    private function manager(): NchlNpiManager
    {
        return app(NchlNpiManager::class);
    }

    private function requestToPay(): R2pRequest
    {
        return new R2pRequest(
            originatorUniqueId: '15',
            originatorParticipantCode: 'MORU@999',
            receiverParticipantCode: 'MORU@999',
            payeeIdentifierCode: 'M',
            payerIdentifierCode: 'U',
            creditorName: 'Moru wallet',
            amount: Money::fromDecimal('23.45'),
            canAmountVary: false,
        );
    }

    private function payerResponse(): R2pResponse
    {
        return new R2pResponse(
            requestToPayId: 'IME2210230000827JX9Z',
            originatorUniqueId: '15',
            status: 'A',
            debitBankAccount: '0010000000000018',
            debitBankCode: '1701',
            senderName: 'Moru wallet',
            amount: Money::fromDecimal('23.45'),
            amountVaryFlag: false,
        );
    }

    private function fixturePath(string $file): string
    {
        return __DIR__.'/../Fixtures/keys/'.$file;
    }

    private function privateKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private((string) file_get_contents($this->fixturePath('private.pem')));

        self::assertNotFalse($key);

        return $key;
    }

    private function publicKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public((string) file_get_contents($this->fixturePath('public.pem')));

        self::assertNotFalse($key);

        return $key;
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
