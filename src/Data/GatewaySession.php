<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Exceptions\ValidationException;

/**
 * One embedding of the NPI Billers Gateway landing page (§4.2–4.4).
 *
 * The gateway is reached by URL, not by API call: the host app builds this
 * object, the gateway mints a token from `payload()`, and drops both the token
 * and the query parameters into the iframe/webview source. The gateway then
 * re-reads the claims out of the token and refuses the page when they disagree
 * with the query string — error 900/901/902 — so the three identity fields
 * (`participant_code`, `session_id`, `channel`) must be derived from one source.
 * That is why they are stored once, here, and read twice.
 *
 * `session_id` is `<participant_code>_<uuid>` because the gateway uses the
 * prefix to attribute the session without trusting a separate field; a session
 * id from another participant is a session-hijack vector, not a typo.
 */
final readonly class GatewaySession
{
    /** Channels the gateway accepts (§4.3). `mob` additionally demands `os`. */
    public const CHANNELS = ['web', 'mob'];

    /** Landing pages the gateway accepts. Only the shown one takes an extra code. */
    public const LANDING_PAGES = ['biller-all', 'biller-group', 'biller-form'];

    public const LANGUAGES = ['en', 'ne'];

    public const DISPLAY_MODES = ['light', 'dark'];

    public const OPERATING_SYSTEMS = ['android', 'ios'];

    /**
     * §4.5 error codes. Kept as one flat table because that is how the
     * specification documents them, and because callers log the number while
     * support staff quote the text.
     *
     * @var array<int, string>
     */
    private const ERROR_MESSAGES = [
        600 => 'session expired',
        601 => 'session already created',
        700 => 'missing token',
        701 => 'missing channel',
        704 => 'missing os',
        705 => 'missing session_id',
        706 => 'missing participant_code',
        707 => 'missing landing_page',
        708 => 'missing biller_group',
        709 => 'missing biller_code',
        800 => 'token validation failed',
        801 => 'invalid channel',
        802 => 'invalid language',
        803 => 'invalid display_mode',
        804 => 'invalid os',
        805 => 'invalid session_id format',
        806 => 'participant_code validation failed',
        807 => 'invalid landing_page',
        808 => 'biller_group validation failed',
        809 => 'biller_code validation failed',
        900 => 'participant_code mismatch',
        901 => 'session_id mismatch',
        902 => 'channel mismatch',
        100 => 'internal error',
    ];

    public function __construct(
        public string $participantCode,
        public string $sessionId,
        /** @var 'web'|'mob'|string */
        public string $channel,
        /** @var 'biller-all'|'biller-group'|'biller-form'|string */
        public string $landingPage,
        public ?string $billerGroup = null,
        public ?string $billerCode = null,
        /** @var 'RT'|'NRT'|string */
        public string $txnType = 'RT',
        public ?string $bankId = null,
        public string $lang = 'en',
        public string $displayMode = 'light',
        public ?string $os = null,
        /** @var 'toast'|'embedded'|'host_app'|string */
        public string $displayError = 'toast',
        public ?string $webType = null,
    ) {}

    /**
     * The JWT claims (§4.4). This is what gets JWS-signed and JWE-encrypted;
     * it is deliberately *not* the query string, because the query string also
     * carries presentation preferences the gateway does not need to trust.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $payload = [
            'participant_code' => $this->participantCode,
            'session_id' => $this->sessionId,
            'channel' => $this->channel,
            'txn_type' => $this->txnType,
        ];

        // `bank_id` identifies the debtor bank that the non-real-time debit is
        // routed to. A real-time payment names its debtor inside the transaction
        // itself, so the gateway rejects the field on RT and assertValid() keeps
        // that mistake from reaching it.
        if ($this->txnType === 'NRT' && $this->bankId !== null) {
            $payload['bank_id'] = $this->bankId;
        }

        return $payload;
    }

    /**
     * The query half of the landing URL, in the specification's documented
     * order so a support engineer can compare two URLs by eye.
     *
     * Returns the bare query string (no leading `?`); `$extra` is appended last
     * and is where `token` goes, since only the gateway's codec can mint it.
     *
     * @param  array<string, string>  $extra
     */
    public function queryString(array $extra = []): string
    {
        return http_build_query(array_merge($this->queryParameters(), $extra), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Only parameters the caller actually set are emitted. The gateway treats
     * `biller_code` on a `biller-all` landing page as an error (809), so
     * defaulting optional keys to '' would be actively harmful.
     *
     * @return array<string, string>
     */
    public function queryParameters(): array
    {
        $parameters = [
            'participant_code' => $this->participantCode,
            'landing_page' => $this->landingPage,
        ];

        if ($this->billerGroup !== null) {
            $parameters['biller_group'] = $this->billerGroup;
        }

        if ($this->billerCode !== null) {
            $parameters['biller_code'] = $this->billerCode;
        }

        $parameters['channel'] = $this->channel;
        $parameters['lang'] = $this->lang;
        $parameters['display_mode'] = $this->displayMode;

        if ($this->os !== null) {
            $parameters['os'] = $this->os;
        }

        $parameters['session_id'] = $this->sessionId;
        $parameters['display_error'] = $this->displayError;

        if ($this->webType !== null) {
            $parameters['web_type'] = $this->webType;
        }

        return $parameters;
    }

    /**
     * Reject a session the gateway would reject, before spending a round trip.
     * Messages carry the §4.5 code so callers can log one string and support can
     * match it to the table.
     *
     * @throws ValidationException
     */
    public function assertValid(): void
    {
        $this->assertPresent($this->participantCode, 706, 'participant_code');
        $this->assertPresent($this->sessionId, 705, 'session_id');
        $this->assertPresent($this->channel, 701, 'channel');
        $this->assertPresent($this->landingPage, 707, 'landing_page');

        if (! in_array($this->channel, self::CHANNELS, true)) {
            throw self::failure(801);
        }

        if ($this->channel === 'mob') {
            $this->assertPresent((string) $this->os, 704, 'os');
        }

        if ($this->os !== null && ! in_array($this->os, self::OPERATING_SYSTEMS, true)) {
            throw self::failure(804);
        }

        if (! in_array($this->landingPage, self::LANDING_PAGES, true)) {
            throw self::failure(807);
        }

        if ($this->landingPage === 'biller-group') {
            $this->assertPresent((string) $this->billerGroup, 708, 'biller_group');
        }

        if ($this->landingPage === 'biller-form') {
            $this->assertPresent((string) $this->billerCode, 709, 'biller_code');
        }

        if (! in_array($this->lang, self::LANGUAGES, true)) {
            throw self::failure(802);
        }

        if (! in_array($this->displayMode, self::DISPLAY_MODES, true)) {
            throw self::failure(803);
        }

        if ($this->txnType !== 'RT' && $this->txnType !== 'NRT') {
            throw new ValidationException("txn_type must be 'RT' or 'NRT'.");
        }

        if ($this->bankId !== null && $this->txnType !== 'NRT') {
            throw new ValidationException('bank_id is only sent for non real time payments (txn_type=NRT).');
        }
    }

    /**
     * `<participant_code>_<uuid>`, exactly. The gateway derives the participant
     * from this prefix, so anything looser risks a session attributed to the
     * wrong party.
     *
     * @throws ValidationException
     */
    public function assertSessionIdFormat(): void
    {
        $pattern = '/^'.preg_quote($this->participantCode, '/')
          .'_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

        if ($this->participantCode === '' || preg_match($pattern, $this->sessionId) !== 1) {
            throw self::failure(805, sprintf(
                'invalid session_id format; expected [%s_<uuid>] but received [%s]',
                $this->participantCode,
                $this->sessionId,
            ));
        }
    }

    /**
     * The documented text for a §4.5 code, prefixed with the code itself so a
     * single log line is self-describing.
     */
    public static function errorMessage(int|string $code): string
    {
        $numeric = is_int($code) ? $code : (int) trim($code);
        $message = self::ERROR_MESSAGES[$numeric] ?? null;

        if ($message === null) {
            return sprintf('%s: unknown NPI Billers Gateway error code', (string) $code);
        }

        return $numeric.': '.$message;
    }

    /**
     * @throws ValidationException
     */
    private function assertPresent(string $value, int $code, string $parameter): void
    {
        if (trim($value) === '') {
            // Wording mirrors the specification's own example messages, e.g.
            // "701: missing query param 'channel'".
            throw new ValidationException(sprintf("%d: missing query param '%s'", $code, $parameter));
        }
    }

    private static function failure(int $code, ?string $detail = null): ValidationException
    {
        $message = self::errorMessage($code);

        return new ValidationException($detail === null ? $message : $message.' ('.$detail.')');
    }
}
