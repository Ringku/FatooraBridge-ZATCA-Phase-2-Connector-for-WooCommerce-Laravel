<?php

namespace Tests\Feature\ZatcaGateway;

use App\Modules\ZatcaGateway\Contracts\Gateway\ApiProfile;
use App\Modules\ZatcaGateway\Contracts\Gateway\GatewayCredential;
use App\Modules\ZatcaGateway\Contracts\Gateway\Outcome;
use App\Modules\ZatcaGateway\Contracts\Gateway\ZatcaClient;
use Database\Seeders\ZatcaApiProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ZatcaSandboxResponses as Zatca;
use Tests\TestCase;

/**
 * The ZATCA client against a mock gateway built from the official sandbox examples.
 * No request leaves the machine (Http::preventStrayRequests).
 */
class ZatcaClientTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal';

    private ZatcaClient $client;

    private GatewayCredential $csid;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(ZatcaApiProfileSeeder::class);
        $this->client = new ZatcaClient(ApiProfile::byCode('zatca-developer-portal'));
        $this->csid = new GatewayCredential(Zatca::TOKEN, 'test-secret-value');
    }

    #[Test]
    public function a_compliance_csid_is_requested_with_otp_version_and_base64_csr(): void
    {
        Http::fake([self::BASE.'/compliance' => Http::response(Zatca::csidIssued(), 200)]);

        $response = $this->client->requestComplianceCsid("-----BEGIN CERTIFICATE REQUEST-----\nABC\n-----END CERTIFICATE REQUEST-----\n", '123345');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::BASE.'/compliance'
            && $r->header('OTP') === ['123345']
            && $r->header('Accept-Version') === ['V2']
            && ! $r->hasHeader('Authorization')
            && base64_decode($r['csr']) === "-----BEGIN CERTIFICATE REQUEST-----\nABC\n-----END CERTIFICATE REQUEST-----\n");
        $this->assertSame(Outcome::Accepted, $response->outcome);
        $this->assertSame('1234567890123', $response->csid->requestId);
        $this->assertSame('ISSUED', $response->status);
        $this->assertSame('TEST-CERT-BASE64', $response->csid->certificateBase64());
        $this->assertSame('test-secret-value', $response->csid->credential->secret);
        $this->assertSame('[REDACTED]', $response->body['secret'], 'the stored body never keeps the secret');
    }

    #[Test]
    public function an_invalid_otp_is_a_permanent_rejection_with_zatcas_code(): void
    {
        Http::fake([self::BASE.'/compliance' => Http::response(Zatca::invalidOtp(), 400)]);

        $response = $this->client->requestComplianceCsid('csr', '111111');

        $this->assertSame(Outcome::Rejected, $response->outcome);
        $this->assertSame('permanent', $response->outcome->failureClass());
        $this->assertSame('Invalid-OTP', $response->errors()[0]['code']);
    }

    #[Test]
    public function reporting_sends_basic_auth_clearance_status_and_the_invoice(): void
    {
        Http::fake([self::BASE.'/invoices/reporting/single' => Http::response(Zatca::reported(), 200)]);

        $response = $this->client->report($this->csid, '<Invoice/>', 'hash==', 'uuid-1', clearanceEnabled: true);

        Http::assertSent(fn (Request $r) => $r->header('Authorization') === ['Basic '.base64_encode(Zatca::TOKEN.':test-secret-value')]
            && $r->header('Clearance-Status') === ['1']
            && $r->header('Accept-Language') === ['en']
            && $r->data() === ['invoiceHash' => 'hash==', 'uuid' => 'uuid-1', 'invoice' => base64_encode('<Invoice/>')]);
        $this->assertSame(Outcome::Accepted, $response->outcome);
        $this->assertSame('REPORTED', $response->status);
        $this->assertSame('XSD_ZATCA_VALID', $response->messages[0]['code']);
    }

    #[Test]
    public function reporting_outcomes_are_classified(): void
    {
        $cases = [
            [Zatca::reportedWithWarnings(), 202, Outcome::AcceptedWithWarnings, null],
            [Zatca::notReported(), 400, Outcome::Rejected, 'permanent'],
            [Zatca::alreadyReported(), 409, Outcome::AlreadySubmitted, null],
            [['timestamp' => 1, 'status' => 401, 'error' => 'Unauthorized'], 401, Outcome::Unauthorized, 'credential'],
            [['Not Acceptable' => 'This Version is not supported or not provided in the header.'], 406, Outcome::NotAcceptable, 'permanent'],
            [Zatca::serverError(), 500, Outcome::ServerError, 'transient'],
            [[], 429, Outcome::ServerError, 'transient'],
        ];

        $sequence = Http::sequence();
        foreach ($cases as [$body, $status]) {
            $sequence->push($body, $status);
        }
        Http::fake([self::BASE.'/invoices/reporting/single' => $sequence]);

        foreach ($cases as [$body, $status, $outcome, $class]) {
            $response = $this->client->report($this->csid, '<Invoice/>', 'h', 'u', true);

            $this->assertSame($outcome, $response->outcome, "HTTP {$status}");
            $this->assertSame($class, $response->outcome->failureClass(), "HTTP {$status}");
            $this->assertSame($status, $response->httpStatus);
        }
    }

    #[Test]
    public function warnings_and_errors_keep_zatcas_own_codes_and_texts(): void
    {
        Http::fake([self::BASE.'/invoices/reporting/single' => Http::sequence()->push(Zatca::reportedWithWarnings(), 202)->push(Zatca::notReported(), 400)]);

        $warning = $this->client->report($this->csid, '<Invoice/>', 'h', 'u', true);
        $rejected = $this->client->report($this->csid, '<Invoice/>', 'h', 'u', true);

        $this->assertSame([['type' => 'WARNING', 'code' => 'BR-KSA-98', 'category' => 'KSA', 'message' => '[BR-KSA-98] - The simplified invoice should be submitted within 24 hours of issuing the invoice.']], $warning->warnings());
        $this->assertSame('INVOICE_HASHING_ERRORS', $rejected->errors()[0]['category']);
        $this->assertSame('NOT_REPORTED', $rejected->status);
    }

    #[Test]
    public function a_timeout_is_a_transient_transport_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $response = $this->client->report($this->csid, '<Invoice/>', 'h', 'u', true);

        $this->assertSame(Outcome::TransportError, $response->outcome);
        $this->assertSame('transient', $response->outcome->failureClass());
        $this->assertNull($response->httpStatus);
        $this->assertStringContainsString('timed out', (string) $response->transportError);
    }

    #[Test]
    public function clearance_returns_the_stamped_invoice_and_handles_303_and_208(): void
    {
        Http::fake([self::BASE.'/invoices/clearance/single' => Http::sequence()
            ->push(Zatca::cleared('<Invoice>cleared</Invoice>'), 200)
            ->push(Zatca::clearanceDisabled(), 303)
            ->push(Zatca::cleared('<Invoice>cleared</Invoice>'), 208)]);

        $cleared = $this->client->clear($this->csid, '<Invoice/>', 'h', 'u');
        $disabled = $this->client->clear($this->csid, '<Invoice/>', 'h', 'u');
        $repeat = $this->client->clear($this->csid, '<Invoice/>', 'h', 'u');

        $this->assertSame([Outcome::Accepted, 'CLEARED', '<Invoice>cleared</Invoice>'], [$cleared->outcome, $cleared->status, $cleared->clearedXml]);
        $this->assertSame(Outcome::ClearanceDisabled, $disabled->outcome);
        $this->assertStringContainsString('/invoices/reporting/single', $disabled->errors()[0]['message']);
        $this->assertSame([Outcome::AlreadySubmitted, '<Invoice>cleared</Invoice>'], [$repeat->outcome, $repeat->clearedXml]);
        Http::assertSent(fn (Request $r) => $r->header('Clearance-Status') === ['1']);
    }

    #[Test]
    public function production_csid_onboarding_and_renewal_use_the_right_calls(): void
    {
        Http::fake([self::BASE.'/production/csids' => Http::sequence()->push(Zatca::csidIssued('1642424139872'), 200)->push(Zatca::notCompliant(), 428)]);

        $issued = $this->client->requestProductionCsid($this->csid, '1234567890123');
        $renewal = $this->client->renewProductionCsid($this->csid, 'csr-pem', '123345');

        $this->assertSame('1642424139872', $issued->csid->requestId);
        $this->assertSame([Outcome::ComplianceRequired, 'NOT_COMPLIANT'], [$renewal->outcome, $renewal->status]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['compliance_request_id'] === '1234567890123');
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->header('OTP') === ['123345'] && base64_decode($r['csr']) === 'csr-pem');
    }

    #[Test]
    public function unverified_profiles_cannot_be_used(): void
    {
        foreach (['zatca-simulation', 'zatca-core'] as $code) {
            try {
                ApiProfile::byCode($code);
                $this->fail("{$code} should be refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not active or has no verified base URL', $e->getMessage());
            }
        }
    }

    #[Test]
    public function secrets_and_otps_never_reach_the_log(): void
    {
        Http::fake([self::BASE.'/compliance' => Http::response(Zatca::csidIssued(), 200)]);
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });

        $this->client->requestComplianceCsid('csr', '123345');

        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('123345', $line);
            $this->assertStringNotContainsString('test-secret-value', $line);
        }
    }
}
