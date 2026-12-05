<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Contracts\GatewayTokenCodec;
use Aansh\NchlNpi\Data\GatewayMessage;
use Aansh\NchlNpi\Data\GatewaySession;
use Aansh\NchlNpi\Domain\BillersGateway;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The gateway is a browser flow, so almost everything it does is local: build a
 * URL, decode an envelope, compose a token string. That makes these cheap tests
 * the primary safety net — the confirm POST is the only networked part.
 */
final class BillersGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The gateway token strings are terminated by the NPI user id. Use the
        // participant id from the specification's worked examples so the
        // expected strings below can be compared to the document verbatim.
        $this->configureConnection(['user_id' => 'BILLER@999']);
    }

    #[Test]
    public function it_builds_a_biller_form_landing_url_with_the_required_parameters(): void
    {
        $url = $this->gateway()->landingUrl($this->gatewaySession('biller-form'));

        $query = $this->parseQuery($url);

        self::assertStringStartsWith('https://npi.test/billers?', $url);
        self::assertSame('himalayan', $query['participant_code']);
        self::assertSame('himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba', $query['session_id']);
        self::assertSame('web', $query['channel']);
        self::assertSame('biller-form', $query['landing_page']);
        self::assertSame('MER-1544-APP-1', $query['biller_code']);
        self::assertArrayHasKey('token', $query);
        self::assertNotSame('', $query['token']);
    }

    #[Test]
    public function it_refuses_a_token_whose_channel_disagrees_with_the_query_string(): void
    {
        // The default codec cannot produce this state — which is exactly why the
        // check exists. A substituted codec (or a key mix-up) can, and the
        // gateway would answer 902; failing here turns a blank iframe into a
        // stack trace at the call site.
        $gateway = new BillersGateway(
            client: $this->manager()->client(),
            codec: new class implements GatewayTokenCodec
            {
                /**
                 * @param  array<string, mixed>  $payload
                 */
                public function encode(array $payload): string
                {
                    return 'tampered';
                }

                /**
                 * Return claims whose channel is the *other* value, simulating a
                 * token minted for a web page but presented on a mobile channel.
                 *
                 * @return array<string, mixed>
                 */
                public function decode(string $token): array
                {
                    return [
                        'participant_code' => 'himalayan',
                        'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
                        'channel' => 'mob',
                        'txn_type' => 'RT',
                    ];
                }
            },
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/902: channel mismatch/');

        $gateway->landingUrl($this->gatewaySession('biller-form'));
    }

    #[Test]
    public function it_refuses_a_session_id_without_the_participant_prefix_and_uuid(): void
    {
        $session = new GatewaySession(
            participantCode: 'himalayan',
            sessionId: 'not-a-prefixed-uuid',
            channel: 'web',
            landingPage: 'biller-all',
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/805: invalid session_id format/');

        $this->gateway()->landingUrl($session);
    }

    #[Test]
    public function the_real_time_token_string_includes_the_transaction_id(): void
    {
        $token = (string) $this->gateway()->confirmTokenString(
            $this->nrtBatch(),
            $this->nrtTransaction() + ['id' => '77', 'endToEndId' => '9800000000', 'amount' => '100'],
            realTime: true,
        );

        self::assertSame(
            'NPIBG-128,0401,1,01000000001,100,NPR,77,NRT-128,9800000000,MER-1544-APP-1,9800000000,100,BILLER@999',
            $token,
        );
    }

    #[Test]
    public function the_non_real_time_token_string_matches_the_documented_example(): void
    {
        // Straight from §4.7. This is the one assertion that proves the NRT form
        // has no transaction id and no amount — the asymmetry with RT is real.
        $token = (string) $this->gateway()->confirmTokenString(
            $this->nrtBatch(),
            $this->nrtTransaction(),
            realTime: false,
        );

        self::assertSame(
            'NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999',
            $token,
        );
    }

    #[Test]
    public function it_parses_a_submit_form_payload_envelope(): void
    {
        $raw = json_encode([
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'type' => 'submit_form_payload',
            'data' => 'header.key.iv.ciphertext.tag',
        ]);

        self::assertIsString($raw);

        $message = $this->gateway()->decodeMessage($raw);

        self::assertTrue($message->isSubmitPayload());
        self::assertFalse($message->isError());
        self::assertSame('himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba', $message->sessionId);
        self::assertSame('header.key.iv.ciphertext.tag', $message->data);
    }

    #[Test]
    public function it_recognises_a_session_expire_message(): void
    {
        $raw = json_encode([
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'type' => 'session_expire',
            'data' => null,
        ]);

        self::assertIsString($raw);

        $message = $this->gateway()->decodeMessage($raw);

        self::assertTrue($message->isSessionExpired());
        self::assertFalse($message->isSubmitPayload());
        self::assertNull($message->data);
    }

    #[Test]
    public function the_error_code_table_names_the_mismatch(): void
    {
        self::assertStringContainsString('participant_code mismatch', GatewaySession::errorMessage(900));
        self::assertStringContainsString('901: session_id mismatch', GatewaySession::errorMessage(901));
        self::assertStringContainsString('902: channel mismatch', GatewaySession::errorMessage('902'));
    }

    /**
     * A typed message as well, so the envelope shape is covered by more than a
     * string round-trip.
     */
    #[Test]
    public function an_error_message_exposes_its_detail(): void
    {
        $message = GatewayMessage::fromArray([
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'type' => 'error',
            'data' => ['type' => 'validation', 'message' => 'biller not available'],
        ]);

        self::assertTrue($message->isError());
        self::assertSame(
            ['type' => 'validation', 'message' => 'biller not available'],
            $message->errorDetail(),
        );
    }

    private function gateway(): BillersGateway
    {
        return new BillersGateway($this->manager()->client());
    }

    private function manager(): NchlNpiManager
    {
        return app(NchlNpiManager::class);
    }

    private function gatewaySession(string $landingPage): GatewaySession
    {
        return new GatewaySession(
            participantCode: 'himalayan',
            sessionId: 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            channel: 'web',
            landingPage: $landingPage,
            billerCode: $landingPage === 'biller-form' ? 'MER-1544-APP-1' : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function nrtBatch(): array
    {
        return [
            'batchId' => 'NPIBG-128',
            'debtorAgent' => '0401',
            'debtorBranch' => '1',
            'debtorAccount' => '01000000001',
            'batchAmount' => 100,
            'currency' => 'NPR',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nrtTransaction(): array
    {
        return [
            'instructionId' => 'NRT-128',
            'appId' => 'MER-1544-APP-1',
            'refId' => '9800000000',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function parseQuery(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);

        self::assertIsString($query);

        $parsed = [];

        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parsed[urldecode($key)] = urldecode($value);
        }

        return $parsed;
    }
}
