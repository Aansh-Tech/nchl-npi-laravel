<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\MandateAuthorisation;
use Aansh\NchlNpi\Data\MandateCancellation;
use Aansh\NchlNpi\Data\MandateCancellationResult;
use Aansh\NchlNpi\Data\MandatePaymentRequest;
use Aansh\NchlNpi\Data\MandatePaymentResult;
use Aansh\NchlNpi\Data\MandateRenewal;
use Aansh\NchlNpi\Data\MandateVerification;
use Aansh\NchlNpi\Data\PaymentToken;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * NPI e-mandate / tokenization (§9.2): a standing authorisation the payer grants
 * once, from which the member can then collect repeatedly.
 *
 * The lifecycle is:
 *
 *   authorise (browser redirect, §9.2.1) → the payer approves the mandate at
 *   NPI's gateway and NPI hands back a mandate token → stage payment (§9.2.2)
 *   → request payment (§9.2.3, within 5 minutes) → verify (§9.2.6) if the
 *   outcome is unclear. A mandate may also be cancelled (§9.2.4) or, once
 *   expired, renewed (§9.2.5).
 *
 * `authorise()` is deliberately unlike every other method here: the tokenization
 * gateway is a browser page, not a JSON API, so the package builds and signs the
 * form but never posts it itself.
 *
 * Signed strings in this domain are plain comma lists — the e-mandate
 * specification does not use the semicolon terminator that the batch endpoints
 * configure, so `ConnectionConfig::$semicolonTerminator` is intentionally not
 * applied here.
 */
final class Tokenization extends Domain
{
    private const GATEWAY_PATH = 'tokenization-gw/loginpage';

    private const STAGE_PAYMENT_PATH = 'tokenization/stagepayment';

    private const REQUEST_PAYMENT_PATH = 'tokenization/requestpayment';

    private const CANCEL_PATH = 'tokenization/cancel';

    private const RENEW_PATH = 'tokenization/renew';

    private const VERIFY_PATH = 'tokenization/verify';

    /**
     * The tokenization gateway URL, form already signed.
     *
     * Because the gateway is reached from the payer's browser, the caller builds
     * a form from these fields and submits it (or opens the URL in a webview).
     * Nothing is sent from the server, and therefore nothing here is retried or
     * idempotent: refreshing the page is the payer's own retry.
     *
     * @return array{url: string, form: array<string, string>}
     */
    public function authorise(MandateAuthorisation $request): array
    {
        return [
            'url' => $this->client->config->url(self::GATEWAY_PATH),
            'form' => $this->signedGatewayForm($request),
        ];
    }

    /**
     * The gateway URL with the signed form encoded as a query string.
     *
     * The specification documents this endpoint as a POST and NPI does not
     * accept a GET, so prefer `authorise()` when the caller controls the form
     * post. This exists for webviews that can only be handed a URL and convert
     * the query string into the body themselves.
     */
    public function authorizeUrl(MandateAuthorisation $request): string
    {
        return $this->client->config->url(self::GATEWAY_PATH)
          .'?'.http_build_query($this->signedGatewayForm($request));
    }

    /**
     * Reserve the amount against the mandate and receive a one-time payment
     * token (§9.2.2). Nothing has moved yet.
     *
     * Throws on a rejected request: INVALID ACCOUNT (`400`) and INVALID TOKEN
     * (`E003`) both mean no payment token exists, and a PaymentToken without a
     * token cannot be redeemed.
     *
     * The returned token is valid for five minutes; §9.2.3 must follow promptly.
     */
    public function stagePayment(MandatePaymentRequest $request): PaymentToken
    {
        $response = $this->client->postSigned(
            path: self::STAGE_PAYMENT_PATH,
            body: $request->toArray(),
            tokenString: $this->withUserId($request->tokenSegment()),
            // A replayed stage call creates a second reservation against the
            // same mandate, so this is never retried.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);
        $code = $this->client->decoder->code($payload);

        if ($response->failed() || ($code !== '' && ! $this->client->decoder->isSuccessCode($code))) {
            // Throws the most specific exception for the payload; never returns.
            $this->client->assertSuccess($response, $payload, 'NPI rejected the mandate stage payment.');
        }

        return PaymentToken::fromArray($payload);
    }

    /**
     * Redeem the payment token, moving the money (§9.2.3).
     *
     * Must be called within five minutes of `stagePayment()`; NPI answers an
     * expired token with a rejection and the amount has to be staged again.
     *
     * `$authorizationToken` is the payer's OTP. It is required exactly when the
     * stage call answered `secondaryAuthorizationRequired: Y`, so that pairing is
     * checked before the round trip rather than learnt from a rejection.
     */
    public function requestPayment(
        string $participantId,
        PaymentToken $token,
        Money $amount,
        string $appId,
        ?string $authorizationToken = null,
    ): MandatePaymentResult {
        $authorizationToken = $authorizationToken === null ? null : trim($authorizationToken);

        if ($token->requiresSecondaryAuthorisation() && ($authorizationToken === null || $authorizationToken === '')) {
            throw new ValidationException(
                'NPI required secondary authorisation for this mandate payment, so an authorisation token (OTP) must be supplied.'
            );
        }

        $body = [
            'participantId' => $participantId,
            'paymentToken' => $token->paymentToken,
            'amount' => $amount,
            'appId' => $appId,
        ];

        // Sent only when supplied: NPI validates a present authorizationToken and
        // rejects an empty one, while omitting it is how it is "not required".
        if ($authorizationToken !== null && $authorizationToken !== '') {
            $body['authorizationToken'] = $authorizationToken;
        }

        $response = $this->client->postSigned(
            path: self::REQUEST_PAYMENT_PATH,
            body: $body,
            tokenString: $this->withUserId(TokenString::of([
                $participantId,
                $token->paymentToken,
                $amount,
                $appId,
            ])),
            // Redeeming a token twice is a double debit.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        if ($response->failed()) {
            $this->client->assertSuccess($response, $payload, 'NPI rejected the mandate payment request.');
        }

        return MandatePaymentResult::fromArray($payload);
    }

    /**
     * Cancel a mandate (§9.2.4).
     *
     * A refusal is an ordinary business answer here, not an exception, so the
     * caller inspects `isCancelled()` — unlike `stagePayment()`, a failed cancel
     * leaves the object usable and the mandate untouched.
     */
    public function cancel(MandateCancellation $request): MandateCancellationResult
    {
        $response = $this->client->postSigned(
            path: self::CANCEL_PATH,
            body: $request->toArray(),
            tokenString: $this->withUserId($request->tokenSegment()),
            // Cancelling twice is harmless, but the second call is a wasted round
            // trip with an error answer, so it is treated as a write.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        if ($response->failed()) {
            $this->client->assertSuccess($response, $payload, 'NPI rejected the mandate cancellation.');
        }

        return MandateCancellationResult::fromArray($payload);
    }

    /**
     * Renew an expired mandate (§9.2.5).
     *
     * Only valid for an expired mandate on a participant that is not enabled for
     * auto-renewal. T014 / T015 / T016 are returned as a typed result rather than
     * thrown, because each has a different remedy; see
     * `MandateRenewal::failureReason()`.
     */
    public function renew(string $participantId, string $mandateToken): MandateRenewal
    {
        $response = $this->client->postSigned(
            path: self::RENEW_PATH,
            body: [
                'participantId' => $participantId,
                'mandateToken' => $mandateToken,
            ],
            tokenString: $this->withUserId(TokenString::of([$participantId, $mandateToken])),
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        if ($response->failed()) {
            $this->client->assertSuccess($response, $payload, 'NPI rejected the mandate renewal.');
        }

        return MandateRenewal::fromArray($payload);
    }

    /**
     * Ask NPI whether a payment token was actually paid (§9.2.6).
     *
     * This is the reconciliation path for the §9.2.8 timeout case: a credit of
     * `999` must never be turned into a new payment, so the member verifies
     * instead.
     */
    public function verify(
        string $participantId,
        string $appId,
        Money $amount,
        string $paymentToken,
    ): MandateVerification {
        $response = $this->client->postSigned(
            path: self::VERIFY_PATH,
            body: [
                'participantId' => $participantId,
                'appId' => $appId,
                'amount' => $amount,
                'paymentToken' => $paymentToken,
            ],
            tokenString: $this->withUserId(TokenString::of([
                $participantId,
                $appId,
                $amount,
                $paymentToken,
            ])),
            // A read: a retry cannot move money.
            idempotent: true,
        );

        $payload = $this->client->decoder->payload($response);

        if ($response->failed()) {
            $this->client->assertSuccess($response, $payload, 'NPI rejected the mandate verification.');
        }

        return MandateVerification::fromArray($payload);
    }

    /**
     * The gateway form plus its signature. The signature covers the ten fields
     * and — unusually for this package — does not include the NPI user id.
     *
     * @return array<string, string>
     */
    private function signedGatewayForm(MandateAuthorisation $request): array
    {
        $form = $request->toArray();

        $form['token'] = $this->client->signer->sign(
            $this->client->config,
            $request->tokenSegment(),
        );

        return $form;
    }

    /**
     * Append the NPI user id, which terminates every tokenization string except
     * the gateway form's.
     */
    private function withUserId(TokenString $segment): TokenString
    {
        return $segment->append($this->client->config->requireUserId());
    }
}
