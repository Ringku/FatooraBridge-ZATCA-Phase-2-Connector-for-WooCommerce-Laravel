<?php

namespace App\Modules\ComplianceEngine\Validation\Sdk;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\SdkValidator;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Runs the official SDK CLI jar with a per-run configuration file, so the SDK's own
 * installer (which edits user environment variables) is never needed. Input files live in
 * a private temporary directory that is removed afterwards.
 */
final class CliSdkValidator implements SdkValidator
{
    /** @param  list<string>  $deferredUntilSigned */
    public function __construct(
        private readonly ?string $home,
        private readonly string $javaBinary,
        private readonly int $timeoutSeconds,
        private readonly array $deferredUntilSigned,
        private readonly SdkOutputParser $parser,
    ) {}

    public function validate(string $xml, bool $signed): LayerResult
    {
        $run = $this->run('-validate', $xml);
        if ($run === null) {
            return LayerResult::unavailable(ValidationLayer::ZatcaSdk, 'ZATCA SDK not installed or not configured (FATOORA_SDK_HOME).');
        }

        return $this->parser->parse($run['output'], $run['version'], $signed, $this->deferredUntilSigned, $run['duration_ms']);
    }

    public function hash(string $xml): ?string
    {
        $run = $this->run('-generateHash', $xml);

        return $run !== null && preg_match('/INVOICE HASH = (\S+)/', $run['output'], $match) === 1 ? $match[1] : null;
    }

    /** @return array{output: string, version: string, duration_ms: int}|null */
    private function run(string $command, string $xml): ?array
    {
        $version = $this->version();
        if ($version === null) {
            return null;
        }

        $workDir = storage_path('app/private/sdk-runs/'.Str::uuid());
        @mkdir($workDir, 0700, true);

        try {
            $invoicePath = "{$workDir}/invoice.xml";
            $configPath = "{$workDir}/config.json";
            file_put_contents($invoicePath, $xml);
            file_put_contents($configPath, json_encode($this->config(), JSON_UNESCAPED_SLASHES));

            $started = hrtime(true);
            $process = Process::timeout($this->timeoutSeconds)
                ->path($workDir)
                ->env(['SDK_CONFIG' => $configPath])
                ->run([
                    // UTF-8 explicitly: with the platform default (Cp1252 on Windows) the SDK
                    // misreads non-ASCII text and reports a different hash (register Z-SDK-06).
                    $this->javaBinary, '-Dfile.encoding=UTF-8', '-Djdk.module.illegalAccess=deny', '-Djdk.sunec.disableNative=false',
                    '-jar', "{$this->home}/Apps/cli-{$version}-jar-with-dependencies.jar",
                    '--globalVersion', $version, '-certpassword', $this->certPassword(),
                    $command, '-invoice', $invoicePath,
                ]);

            return [
                'output' => $process->output().$process->errorOutput(),
                'version' => $version,
                'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            ];
        } finally {
            foreach (glob("{$workDir}/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($workDir);
        }
    }

    /** SDK version from Apps/global.json, or null when the SDK is not present. */
    private function version(): ?string
    {
        $global = $this->home === null ? null : @file_get_contents("{$this->home}/Apps/global.json");
        $version = $global === false || $global === null ? null : (json_decode($global, true)['version'] ?? null);

        return is_string($version) && preg_match('/^[\d.]+$/', $version) === 1 ? $version : null;
    }

    /** The SDK's sample keystore password from its own global.json (not a secret of ours). */
    private function certPassword(): string
    {
        return (string) (json_decode((string) file_get_contents("{$this->home}/Apps/global.json"), true)['certPassword'] ?? '');
    }

    /** @return array<string, string> */
    private function config(): array
    {
        $data = "{$this->home}/Data";

        return [
            'xsdPath' => "{$data}/Schemas/xsds/UBL2.1/xsd/maindoc/UBL-Invoice-2.1.xsd",
            'enSchematron' => "{$data}/Rules/schematrons/CEN-EN16931-UBL.xsl",
            'zatcaSchematron' => (string) (glob("{$data}/Rules/schematrons/*ZATCA*.xsl")[0] ?? ''),
            'certPath' => "{$data}/Certificates/cert.pem",
            'privateKeyPath' => "{$data}/Certificates/ec-secp256k1-priv-key.pem",
            'pihPath' => "{$data}/PIH/pih.txt",
            'certPassword' => $this->certPassword(),
            'inputPath' => "{$data}/Input",
            'usagePathFile' => "{$this->home}/Configuration/usage.txt",
        ];
    }
}
