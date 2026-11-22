<?php

namespace Tests\Unit\Models;

use App\Enums\DocumentScope;
use App\Models\Document;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Document::isStoredInOwnDirectory() – quy tắc đường dẫn file trên disk private (F1). Hàm thuần, không dùng database.
 */
class DocumentStoragePathTest extends TestCase
{
    private function document(DocumentScope $scope, string $path, int $userId = 7): Document
    {
        return (new Document)->forceFill(['scope' => $scope, 'file_path' => $path, 'user_id' => $userId]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function courseMaterialPaths(): array
    {
        return [
            'uuid.pdf của khóa học 1' => ['course-materials/1/0b9e6a52-6f4e-4c1d-9a39-2f3c1b6d8e10.pdf', true],
            'thư mục của khóa học khác (học liệu đã gắn sang khóa học khác)' => ['course-materials/123/abc.txt', true],
            'xuống dòng ở cuối' => ["course-materials/1/a.pdf\n", false],
            'tên tệp "."' => ['course-materials/1/.', false],
            'tên tệp ".."' => ['course-materials/1/..', false],
            'tên tệp bắt đầu bằng dấu chấm' => ['course-materials/1/.env', false],
            'khoảng trắng' => ['course-materials/1/ ', false],
            'ký tự NUL' => ["course-materials/1/a\0.pdf", false],
            'traversal' => ['course-materials/1/../../documents/7/a.pdf', false],
            'đường dẫn tuyệt đối Unix' => ['/course-materials/1/a.pdf', false],
            'đường dẫn tuyệt đối Windows' => ['C:/storage/course-materials/1/a.pdf', false],
            'dấu \\' => ['course-materials\\1\\a.pdf', false],
            'thư mục con' => ['course-materials/1/sub/a.pdf', false],
            'course_id = 0' => ['course-materials/0/a.pdf', false],
            'course_id có số 0 ở đầu' => ['course-materials/01/a.pdf', false],
            'thiếu course_id' => ['course-materials//a.pdf', false],
            'thư mục tài liệu cá nhân' => ['documents/7/a.pdf', false],
            'rỗng' => ['', false],
        ];
    }

    #[DataProvider('courseMaterialPaths')]
    public function test_course_material_path_rule(string $path, bool $expected): void
    {
        $this->assertSame($expected, $this->document(DocumentScope::Course, $path)->isStoredInOwnDirectory());
    }

    public function test_personal_document_rule_is_unchanged(): void
    {
        $this->assertTrue($this->document(DocumentScope::Personal, 'documents/7/a.pdf')->isStoredInOwnDirectory());
        $this->assertFalse($this->document(DocumentScope::Personal, 'documents/8/a.pdf')->isStoredInOwnDirectory());
        $this->assertFalse($this->document(DocumentScope::Personal, 'documents/7/../8/a.pdf')->isStoredInOwnDirectory());
        $this->assertFalse($this->document(DocumentScope::Personal, 'course-materials/1/a.pdf')->isStoredInOwnDirectory());
    }
}
