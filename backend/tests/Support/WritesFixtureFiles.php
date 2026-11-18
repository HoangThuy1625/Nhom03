<?php

namespace Tests\Support;

use App\Models\Document;
use Illuminate\Support\Facades\Storage;

/**
 * Ghi tệp mẫu lên disk private giả (Storage::fake) – không chạm vào storage thật.
 */
trait WritesFixtureFiles
{
    protected function fakeDocumentDisk(): void
    {
        Storage::fake(Document::STORAGE_DISK);
    }

    /**
     * Ghi nội dung vào disk giả và trả về đường dẫn tuyệt đối (chỉ dùng trong test).
     */
    protected function fixtureFile(string $name, string $contents): string
    {
        $disk = Storage::disk(Document::STORAGE_DISK);
        $disk->put("fixtures/{$name}", $contents);

        return $disk->path("fixtures/{$name}");
    }
}
