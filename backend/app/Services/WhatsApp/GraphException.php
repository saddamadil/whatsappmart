<?php

namespace App\Services\WhatsApp;

use RuntimeException;

/** An error returned by the Graph API, with the fields needed to decide whether to retry. */
class GraphException extends RuntimeException
{
    /** Error codes Meta documents as temporary (rate limits, throttling, service unavailable). */
    private const TRANSIENT = [1, 2, 4, 17, 341, 80007, 130429, 131000, 131016, 131056, 133004];

    public function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly ?int $graphCode = null,
        public readonly ?int $subcode = null,
        public readonly ?string $details = null,
        public readonly ?string $fbtraceId = null,
    ) {
        parent::__construct($message, $graphCode ?? 0);
    }

    public static function fromResponse(int $status, ?array $body): self
    {
        $e = $body['error'] ?? [];

        return new self(
            message: (string) ($e['error_user_msg'] ?? $e['message'] ?? "Graph API request failed (HTTP {$status})"),
            httpStatus: $status,
            graphCode: isset($e['code']) ? (int) $e['code'] : null,
            subcode: isset($e['error_subcode']) ? (int) $e['error_subcode'] : null,
            details: $e['error_data']['details'] ?? null,
            fbtraceId: $e['fbtrace_id'] ?? null,
        );
    }

    public function isTransient(): bool
    {
        return $this->httpStatus >= 500 || $this->httpStatus === 429 || in_array($this->graphCode, self::TRANSIENT, true);
    }

    public function isAuthError(): bool
    {
        return $this->graphCode === 190 || $this->httpStatus === 401;
    }

    /** A plain sentence for the admin; adds Meta's detail text when it helps. */
    public function friendly(): string
    {
        $hint = match (true) {
            $this->isAuthError() => 'The access token is invalid or expired. Generate a new system user token.',
            $this->graphCode === 100 => 'Meta rejected a parameter. Check the IDs you entered.',
            $this->graphCode === 200 || $this->graphCode === 10 => 'The token lacks a permission (whatsapp_business_messaging and whatsapp_business_management are required).',
            $this->graphCode === 131049 => 'Meta did not deliver this marketing message (per-user marketing limit or the US marketing pause).',
            $this->graphCode === 131026 => 'The recipient cannot receive this message (no WhatsApp account or an old app version).',
            $this->graphCode === 131047 => 'More than 24 hours since the customer last wrote: only a template can be sent.',
            $this->graphCode === 132000 || $this->graphCode === 132012 => 'The template parameters do not match the template.',
            $this->graphCode === 132001 => 'The template does not exist in that language, or is not approved yet.',
            default => null,
        };

        return trim(($hint ? $hint.' ' : '').'Meta said: '.$this->getMessage().($this->details ? ' ('.$this->details.')' : '').($this->graphCode ? " [code {$this->graphCode}]" : ''));
    }
}
