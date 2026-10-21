<?php

namespace App\Modules\Documents\Infrastructure;

use App\Modules\Documents\Domain\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores document files (signed XML, later PDF) on a private disk under the organization's
 * prefix, with their checksum in document_artifacts. Files are never publicly reachable.
 */
final class ArtifactStore
{
    public function __construct(private readonly string $disk) {}

    public function put(Document $document, string $kind, string $contents, string $contentType, string $extension): string
    {
        $key = "org/{$document->organization_id}/documents/{$document->id}/{$kind}.{$extension}";
        Storage::disk($this->disk)->put($key, $contents);

        DB::table('document_artifacts')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $document->organization_id,
            'document_id' => $document->id,
            'kind' => $kind,
            'storage_key' => $key,
            'content_type' => $contentType,
            'sha256' => hash('sha256', $contents),
            'size_bytes' => strlen($contents),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $key;
    }

    /** Stores a file under the document's prefix without registering it as an artifact (e.g. raw ZATCA responses). */
    public function putRaw(Document $document, string $name, string $contents): string
    {
        $key = "org/{$document->organization_id}/documents/{$document->id}/{$name}";
        Storage::disk($this->disk)->put($key, $contents);

        return $key;
    }

    public function has(Document $document, string $kind): bool
    {
        return DB::table('document_artifacts')->where('document_id', $document->id)->where('kind', $kind)->exists();
    }

    public function get(Document $document, string $kind): ?string
    {
        $key = DB::table('document_artifacts')->where('document_id', $document->id)->where('kind', $kind)->value('storage_key');

        return $key === null ? null : Storage::disk($this->disk)->get($key);
    }
}
