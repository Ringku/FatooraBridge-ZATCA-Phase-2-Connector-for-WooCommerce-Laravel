<?php

namespace App\Modules\ComplianceEngine\Contracts\Xml;

final readonly class GeneratedXml
{
    public function __construct(
        public string $xml,
        public string $mapperKey,
        public string $fileName,
    ) {}

    public function sha256(): string
    {
        return hash('sha256', $this->xml);
    }
}
