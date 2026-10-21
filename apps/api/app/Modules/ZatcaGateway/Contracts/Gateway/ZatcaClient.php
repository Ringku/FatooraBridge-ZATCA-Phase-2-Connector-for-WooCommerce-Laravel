<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * HTTP client for the ZATCA e-invoicing APIs (contract: docs/zatca-sources/zatca-api-sandbox-2.1.0.md).
 *
 * One call, one outcome: no retries happen here, so the submission pipeline alone decides
 * what to retry. OTPs, secrets and Authorization headers are never logged.
 */
final class ZatcaClient
{
    public function __construct(
        private readonly ApiProfile $profile,
        private readonly int $timeoutSeconds = 30,
        private readonly string $language = 'en',
    ) {}

    /** Compliance CSID from a CSR and the OTP generated in the Fatoora portal. */
    public function requestComplianceCsid(string $csrPem, #[SensitiveParameter] string $otp): GatewayResponse
    {
        return $this->send('compliance_csid', $this->request()->withHeaders(['OTP' => $otp]), ['csr' => base64_encode($csrPem)]);
    }

    /** Compliance check of one sample document during onboarding. */
    public function checkCompliance(GatewayCredential $complianceCsid, string $signedXml, string $invoiceHash, string $uuid): GatewayResponse
    {
        return $this->send('compliance_invoice', $this->request($complianceCsid), $this->invoiceBody($signedXml, $invoiceHash, $uuid));
    }

    /** Production CSID once all compliance checks of the compliance CSID passed. */
    public function requestProductionCsid(GatewayCredential $complianceCsid, string $complianceRequestId): GatewayResponse
    {
        return $this->send('production_csid', $this->request($complianceCsid), ['compliance_request_id' => $complianceRequestId]);
    }

    /** Renewal of a production CSID with a new CSR and OTP. */
    public function renewProductionCsid(GatewayCredential $productionCsid, string $csrPem, #[SensitiveParameter] string $otp): GatewayResponse
    {
        return $this->send('renew_production_csid', $this->request($productionCsid)->withHeaders(['OTP' => $otp]), ['csr' => base64_encode($csrPem)]);
    }

    public function report(GatewayCredential $productionCsid, string $signedXml, string $invoiceHash, string $uuid, bool $clearanceEnabled): GatewayResponse
    {
        return $this->send('reporting', $this->request($productionCsid)->withHeaders(['Clearance-Status' => $clearanceEnabled ? '1' : '0']), $this->invoiceBody($signedXml, $invoiceHash, $uuid));
    }

    public function clear(GatewayCredential $productionCsid, string $signedXml, string $invoiceHash, string $uuid): GatewayResponse
    {
        return $this->send('clearance', $this->request($productionCsid)->withHeaders(['Clearance-Status' => '1']), $this->invoiceBody($signedXml, $invoiceHash, $uuid));
    }

    private function request(?GatewayCredential $credential = null): PendingRequest
    {
        $request = Http::baseUrl($this->profile->baseUrl)
            ->timeout($this->timeoutSeconds)
            ->connectTimeout(min(10, $this->timeoutSeconds))
            ->acceptJson()
            ->asJson()
            ->withHeaders([...$this->profile->headers, 'Accept-Language' => $this->language]);

        return $credential === null ? $request : $request->withBasicAuth($credential->binarySecurityToken, $credential->secret);
    }

    /** @return array{invoiceHash: string, uuid: string, invoice: string} */
    private function invoiceBody(string $signedXml, string $invoiceHash, string $uuid): array
    {
        return ['invoiceHash' => $invoiceHash, 'uuid' => $uuid, 'invoice' => base64_encode($signedXml)];
    }

    /** @param  array<string, string>  $body */
    private function send(string $endpointName, PendingRequest $request, array $body): GatewayResponse
    {
        $endpoint = $this->profile->endpoint($endpointName);
        $started = hrtime(true);

        try {
            $response = $request->send(strtoupper($endpoint['method']), $endpoint['path'], ['json' => $body]);
        } catch (ConnectionException $e) {
            $this->log($endpointName, null, $started);

            return new GatewayResponse(Outcome::TransportError, null, $this->elapsed($started), transportError: $e->getMessage());
        }

        $this->log($endpointName, $response->status(), $started);

        return $this->parse($response, $this->elapsed($started));
    }

    private function parse(Response $response, int $durationMs): GatewayResponse
    {
        $status = $response->status();
        $body = $response->json();
        $body = is_array($body) ? $body : null;

        $outcome = match (true) {
            $status === 200 => Outcome::Accepted,
            $status === 202 => Outcome::AcceptedWithWarnings,
            $status === 208, $status === 409 => Outcome::AlreadySubmitted,
            $status === 303 => Outcome::ClearanceDisabled,
            $status === 400 => Outcome::Rejected,
            $status === 401 => Outcome::Unauthorized,
            $status === 406 => Outcome::NotAcceptable,
            $status === 428 => Outcome::ComplianceRequired,
            $status === 429, $status >= 500 => Outcome::ServerError,
            default => Outcome::Unexpected,
        };

        // A 200 from the compliance check can still carry errors (status ERROR).
        if ($outcome === Outcome::Accepted && ($body['validationResults']['status'] ?? null) === 'ERROR') {
            $outcome = Outcome::Rejected;
        }

        $csid = isset($body['binarySecurityToken'], $body['secret'])
            ? new CsidResult((string) ($body['requestID'] ?? ''), (string) ($body['dispositionMessage'] ?? ''), new GatewayCredential($body['binarySecurityToken'], $body['secret']))
            : null;
        $cleared = isset($body['clearedInvoice']) && is_string($body['clearedInvoice']) ? base64_decode($body['clearedInvoice'], true) : null;

        return new GatewayResponse(
            outcome: $outcome,
            httpStatus: $status,
            durationMs: $durationMs,
            messages: $this->messages($body),
            status: $body['reportingStatus'] ?? $body['clearanceStatus'] ?? $body['dispositionMessage'] ?? null,
            clearedXml: $cleared === false ? null : $cleared,
            csid: $csid,
            body: $this->withoutSecrets($body),
        );
    }

    /**
     * Normalizes ZATCA's two message shapes: validationResults{info,warning,error}Messages and
     * the CSID APIs' errors[] (and the single object returned by 500/303).
     *
     * @param  array<string, mixed>|null  $body
     * @return list<array{type: string, code: ?string, category: ?string, message: string}>
     */
    private function messages(?array $body): array
    {
        if ($body === null) {
            return [];
        }

        $messages = [];
        $add = function (string $type, mixed $items) use (&$messages) {
            // Some examples carry a single object instead of a list.
            $items = is_array($items) && array_is_list($items) ? $items : (is_array($items) ? [$items] : []);
            foreach ($items as $item) {
                $messages[] = ['type' => $type, 'code' => $item['code'] ?? null, 'category' => $item['category'] ?? null, 'message' => (string) ($item['message'] ?? '')];
            }
        };

        $results = $body['validationResults'] ?? [];
        $add('INFO', $results['infoMessages'] ?? []);
        $add('WARNING', $results['warningMessages'] ?? []);
        $add('ERROR', $results['errorMessages'] ?? []);
        $add('ERROR', $body['errors'] ?? []);
        if (! isset($body['validationResults']) && ! isset($body['errors']) && isset($body['message']) && ! isset($body['binarySecurityToken'])) {
            $add('ERROR', [$body]);
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>|null
     */
    private function withoutSecrets(?array $body): ?array
    {
        if ($body !== null && array_key_exists('secret', $body)) {
            $body['secret'] = '[REDACTED]';
        }

        return $body;
    }

    private function log(string $endpoint, ?int $status, int $started): void
    {
        Log::info('zatca.api', ['profile' => $this->profile->code, 'endpoint' => $endpoint, 'status' => $status, 'duration_ms' => $this->elapsed($started)]);
    }

    private function elapsed(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1_000_000);
    }
}
