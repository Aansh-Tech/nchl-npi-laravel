<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;

/**
 * A message posted from the gateway iframe/webview to the host app (§4.6).
 *
 * The envelope is `{"session_id":"…","type":"…","data":…}`. Three types exist
 * and each demands a different reaction, which is why they get predicates
 * rather than a string the caller has to remember to compare:
 *
 *   - `submit_form_payload` — the user confirmed; `data` is the npiObject
 *     (JWS+JWE). The host app authorises the debit and posts the confirm.
 *   - `session_expire`      — `data` is null; the host must mint a *new*
 *     session_id. Reusing the expired one is error 601.
 *   - `error`               — `data` is `{type, message}` and is only meaningful
 *     when the page was embedded with `display_error=host_app`; otherwise the
 *     gateway renders the error itself.
 *
 * `data` stays `mixed` on purpose: for `submit_form_payload` it is an opaque
 * encrypted string, for `error` an object, for `session_expire` null. Narrowing
 * it here would force the caller to re-widen for the one case they care about.
 */
final readonly class GatewayMessage
{
    public const TYPE_SUBMIT_PAYLOAD = 'submit_form_payload';

    public const TYPE_SESSION_EXPIRE = 'session_expire';

    public const TYPE_ERROR = 'error';

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $sessionId,
        public string $type,
        public mixed $data = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $message
     *
     * @throws ValidationException when the envelope is not a gateway message at all
     */
    public static function fromArray(array $message): self
    {
        $sessionId = Cast::asString($message['session_id'] ?? null);
        $type = Cast::asString($message['type'] ?? null);

        if (trim($sessionId) === '') {
            throw new ValidationException('The gateway message is missing [session_id].');
        }

        if (trim($type) === '') {
            throw new ValidationException('The gateway message is missing [type].');
        }

        return new self(
            sessionId: $sessionId,
            type: $type,
            data: $message['data'] ?? null,
            raw: $message,
        );
    }

    public function isSubmitPayload(): bool
    {
        return $this->type === self::TYPE_SUBMIT_PAYLOAD;
    }

    public function isSessionExpired(): bool
    {
        return $this->type === self::TYPE_SESSION_EXPIRE;
    }

    public function isError(): bool
    {
        return $this->type === self::TYPE_ERROR;
    }

    /**
     * The error detail for a `type: error` message, when `data` carried the
     * documented `{type, message}` object.
     *
     * @return array{type: string, message: string}
     */
    public function errorDetail(): array
    {
        $data = is_array($this->data) ? Cast::asStringMap($this->data) : [];

        return [
            'type' => Cast::asString($data['type'] ?? null),
            'message' => Cast::asString($data['message'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'type' => $this->type,
            'data' => $this->data,
        ];
    }
}
