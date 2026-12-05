<?php

namespace App\Services\Chat;

/**
 * Ngữ cảnh học liệu cho một câu hỏi (CHATBOT-MVP).
 *
 * @property-read string $text  các đoạn học liệu liên quan (rỗng = không tìm thấy)
 * @property-read list<array{document_id: int, title: string}> $sources  học liệu có đoạn được đưa vào $text, theo thứ tự [Tài liệu N]
 * @property-read int $readyDocumentCount  số học liệu được phép và đã trích xuất văn bản (0 = khóa học chưa có văn bản)
 */
final class ChatContext
{
    /**
     * @param  list<array{document_id: int, title: string}>  $sources
     */
    public function __construct(
        public readonly string $text,
        public readonly array $sources,
        public readonly int $readyDocumentCount,
    ) {}

    public function isEmpty(): bool
    {
        return $this->text === '';
    }
}
