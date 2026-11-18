<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use XMLReader;

/**
 * DOCX: đọc văn bản từ word/document.xml (đoạn văn, bảng, tab, ngắt dòng).
 * Chỉ lấy w:t (văn bản hiển thị); bỏ qua w:delText (đoạn đã xóa khi theo dõi thay đổi) và
 * w:instrText (mã trường).
 */
class DocxTextExtractor implements TextExtractor
{
    private const MAIN_PART = 'word/document.xml';

    private const NAMESPACES = [
        'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'http://purl.oclc.org/ooxml/wordprocessingml/main', // Strict Open XML
    ];

    public function extract(string $path, int $maxBytes, ?ExtractionDeadline $deadline = null): RawText
    {
        $archive = OfficeArchive::open($path, $deadline);

        try {
            if (! $archive->has(self::MAIN_PART)) {
                throw DocumentExtractionException::corrupted();
            }
            $archive->assertWithinLimit([self::MAIN_PART]);

            $buffer = new TextBuffer($maxBytes);
            $inText = false;
            $runDepth = 0;
            $cellDepth = 0;

            $archive->walk(self::MAIN_PART, function (XMLReader $reader) use ($buffer, &$inText, &$runDepth, &$cellDepth): bool {
                if ($inText && self::isTextNode($reader)) {
                    return $buffer->append($reader->value);
                }

                if (! in_array($reader->namespaceURI, self::NAMESPACES, true)) {
                    return true;
                }

                if ($reader->nodeType === XMLReader::ELEMENT) {
                    switch ($reader->localName) {
                        case 't':
                            $inText = ! $reader->isEmptyElement;
                            break;
                        case 'r':
                            if (! $reader->isEmptyElement) {
                                $runDepth++;
                            }
                            break;
                        case 'tc':
                            if (! $reader->isEmptyElement) {
                                $cellDepth++;
                            }
                            break;
                        case 'tab':
                            // w:tab trong w:pPr/w:tabs là định nghĩa điểm dừng tab, không phải ký tự
                            return $runDepth > 0 ? $buffer->append("\t") : true;
                        case 'br':
                        case 'cr':
                            return $runDepth > 0 ? $buffer->append("\n") : true;
                    }

                    return true;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT) {
                    switch ($reader->localName) {
                        case 't':
                            $inText = false;
                            break;
                        case 'r':
                            $runDepth = max(0, $runDepth - 1);
                            break;
                        case 'p':
                            // Đoạn văn trong ô bảng: nối bằng khoảng trắng để giữ một hàng trên một dòng
                            return $buffer->append($cellDepth > 0 ? ' ' : "\n");
                        case 'tc':
                            $cellDepth = max(0, $cellDepth - 1);

                            return $buffer->append("\t");
                        case 'tr':
                            return $buffer->append("\n");
                    }
                }

                return true;
            });

            return $buffer->toRawText();
        } finally {
            $archive->close();
        }
    }

    private static function isTextNode(XMLReader $reader): bool
    {
        return in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA], true);
    }
}
