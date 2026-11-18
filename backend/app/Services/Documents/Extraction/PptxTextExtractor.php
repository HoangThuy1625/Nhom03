<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use XMLReader;

/**
 * PPTX: đọc văn bản từng slide theo đúng thứ tự trình chiếu
 * (ppt/presentation.xml → p:sldIdLst → ppt/_rels/presentation.xml.rels).
 */
class PptxTextExtractor implements TextExtractor
{
    private const PRESENTATION = 'ppt/presentation.xml';

    private const PRESENTATION_RELS = 'ppt/_rels/presentation.xml.rels';

    private const DRAWING_NAMESPACES = [
        'http://schemas.openxmlformats.org/drawingml/2006/main',
        'http://purl.oclc.org/ooxml/drawingml/main',
    ];

    private const RELATIONSHIP_NAMESPACES = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        'http://purl.oclc.org/ooxml/officeDocument/relationships',
    ];

    public function extract(string $path, int $maxBytes, ?ExtractionDeadline $deadline = null): RawText
    {
        $archive = OfficeArchive::open($path, $deadline);

        try {
            if (! $archive->has(self::PRESENTATION)) {
                throw DocumentExtractionException::corrupted();
            }

            $slides = $this->slidesInOrder($archive);
            $maxSlides = (int) config('documents.extraction.pptx_max_slides');
            $slideLimitHit = count($slides) > $maxSlides;
            $slides = array_slice($slides, 0, $maxSlides);

            $archive->assertWithinLimit($slides);

            $buffer = new TextBuffer($maxBytes);
            foreach ($slides as $slide) {
                $this->readSlide($archive, $slide, $buffer);
                if (! $buffer->append("\n\n")) {
                    break;
                }
            }

            $raw = $buffer->toRawText();

            return new RawText($raw->text, $raw->truncated || $slideLimitHit);
        } finally {
            $archive->close();
        }
    }

    /**
     * @return list<string> Tên mục ZIP của các slide theo thứ tự trình chiếu
     */
    private function slidesInOrder(OfficeArchive $archive): array
    {
        $archive->assertWithinLimit(array_values(array_filter(
            [self::PRESENTATION, self::PRESENTATION_RELS],
            fn (string $name) => $archive->has($name),
        )));

        // r:id của slide theo thứ tự trong p:sldIdLst
        $relationshipIds = [];
        $archive->walk(self::PRESENTATION, function (XMLReader $reader) use (&$relationshipIds): bool {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'sldId') {
                foreach (self::RELATIONSHIP_NAMESPACES as $namespace) {
                    $id = $reader->getAttributeNs('id', $namespace);
                    if ($id !== null) {
                        $relationshipIds[] = $id;
                        break;
                    }
                }
            }

            return true;
        });

        $targets = [];
        if ($archive->has(self::PRESENTATION_RELS)) {
            $archive->walk(self::PRESENTATION_RELS, function (XMLReader $reader) use (&$targets): bool {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Relationship') {
                    $id = $reader->getAttribute('Id');
                    $target = $reader->getAttribute('Target');
                    if ($id !== null && $target !== null && $reader->getAttribute('TargetMode') !== 'External') {
                        $targets[$id] = $this->resolveTarget($target);
                    }
                }

                return true;
            });
        }

        $slides = [];
        foreach ($relationshipIds as $id) {
            $entry = $targets[$id] ?? null;
            if ($entry !== null && $archive->has($entry) && ! in_array($entry, $slides, true)) {
                $slides[] = $entry;
            }
        }

        if ($slides !== []) {
            return $slides;
        }

        // Không đọc được thứ tự (thiếu/hỏng rels): lấy các ppt/slides/slideN.xml theo số N tăng dần
        $fallback = array_values(array_filter(
            $archive->entryNames(),
            fn (string $name) => preg_match('#^ppt/slides/slide\d+\.xml$#', $name) === 1,
        ));
        natsort($fallback);

        return array_values($fallback);
    }

    /**
     * Target trong rels là đường dẫn tương đối với thư mục ppt/ (vd: "slides/slide1.xml"),
     * hoặc tuyệt đối trong gói (vd: "/ppt/slides/slide1.xml").
     */
    private function resolveTarget(string $target): ?string
    {
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'ppt/'.$target;

        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return $segments === [] ? null : implode('/', $segments);
    }

    private function readSlide(OfficeArchive $archive, string $slide, TextBuffer $buffer): void
    {
        $inText = false;

        $archive->walk($slide, function (XMLReader $reader) use ($buffer, &$inText): bool {
            $isTextNode = in_array(
                $reader->nodeType,
                [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA],
                true,
            );
            if ($inText && $isTextNode) {
                return $buffer->append($reader->value);
            }

            if (! in_array($reader->namespaceURI, self::DRAWING_NAMESPACES, true)) {
                return true;
            }

            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 't':
                        $inText = ! $reader->isEmptyElement;
                        break;
                    case 'br':
                        return $buffer->append("\n");
                }

                return true;
            }

            if ($reader->nodeType === XMLReader::END_ELEMENT) {
                switch ($reader->localName) {
                    case 't':
                        $inText = false;
                        break;
                    case 'p':
                    case 'tr':
                        return $buffer->append("\n");
                    case 'tc':
                        return $buffer->append("\t");
                }
            }

            return true;
        });
    }
}
