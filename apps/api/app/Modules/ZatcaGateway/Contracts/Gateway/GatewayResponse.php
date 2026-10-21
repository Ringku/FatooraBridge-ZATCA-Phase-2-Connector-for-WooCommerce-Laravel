<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

/**
 * Parsed result of one ZATCA call. `messages` keeps ZATCA's own codes and texts verbatim;
 * nothing is reinterpreted here.
 */
final readonly class GatewayResponse
{
    /**
     * @param  list<array{type: string, code: ?string, category: ?string, message: string}>  $messages
     * @param  array<string, mixed>|null  $body
     */
    public function __construct(
        public Outcome $outcome,
        public ?int $httpStatus,
        public int $durationMs,
        public array $messages = [],
        /** REPORTED / NOT_REPORTED / CLEARED / NOT_CLEARED / ISSUED / … */
        public ?string $status = null,
        /** Cleared XML returned by clearance (decoded), with ZATCA's stamp and QR. */
        public ?string $clearedXml = null,
        public ?CsidResult $csid = null,
        public ?array $body = null,
        public ?string $transportError = null,
    ) {}

    /** @return list<array{type: string, code: ?string, category: ?string, message: string}> */
    public function errors(): array
    {
        return array_values(array_filter($this->messages, fn (array $m) => $m['type'] === 'ERROR'));
    }

    /** @return list<array{type: string, code: ?string, category: ?string, message: string}> */
    public function warnings(): array
    {
        return array_values(array_filter($this->messages, fn (array $m) => $m['type'] === 'WARNING'));
    }
}
