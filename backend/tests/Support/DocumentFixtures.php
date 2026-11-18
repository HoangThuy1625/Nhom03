<?php

namespace Tests\Support;

use RuntimeException;
use ZipArchive;

/**
 * Sinh tệp PDF/DOCX/PPTX/TXT mẫu bằng code cho kiểm thử trích xuất (không commit file nhị phân).
 */
final class DocumentFixtures
{
    /**
     * PDF có lớp văn bản Unicode (font Type0 Identity-H + ToUnicode, đọc được tiếng Việt).
     *
     * Tùy chọn: compress (FlateDecode), encrypt (khai báo /Encrypt), imagePages (chỉ số trang 0-based
     * chỉ chứa ảnh, không có văn bản), imageBytes (kích thước ảnh xám).
     *
     * @param  list<string>  $pages  Văn bản từng trang; "\n" tách dòng
     * @param  array{compress?: bool, encrypt?: bool, imagePages?: list<int>, imageBytes?: int}  $options
     */
    public static function pdf(array $pages, array $options = []): string
    {
        $compress = $options['compress'] ?? false;
        $imagePages = $options['imagePages'] ?? [];
        $imageBytes = $options['imageBytes'] ?? 1024;

        // Gán mã CID cho từng ký tự xuất hiện
        $cids = [];
        foreach ($pages as $index => $pageText) {
            if (in_array($index, $imagePages, true)) {
                continue;
            }
            foreach (mb_str_split(str_replace("\n", '', $pageText)) as $char) {
                $cids[$char] ??= count($cids) + 1;
            }
        }

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        // 2: Pages – điền sau khi biết id các trang
        $objects[3] = '<< /Type /Font /Subtype /Type0 /BaseFont /FixtureFont /Encoding /Identity-H '
            .'/DescendantFonts [4 0 R] /ToUnicode 5 0 R >>';
        $objects[4] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /FixtureFont '
            .'/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
            .'/FontDescriptor 6 0 R /DW 500 >>';
        $objects[5] = self::stream(self::toUnicodeCMap($cids), $compress);
        $objects[6] = '<< /Type /FontDescriptor /FontName /FixtureFont /Flags 32 '
            .'/FontBBox [0 -200 1000 900] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 >>';

        $nextId = 7;
        $side = max(1, (int) floor(sqrt($imageBytes)));

        $pageIds = [];
        foreach ($pages as $index => $pageText) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageIds[] = $pageId;

            if (in_array($index, $imagePages, true)) {
                // Mỗi trang ảnh có ảnh riêng (dữ liệu ngẫu nhiên, giống ảnh scan không nén được)
                $imageId = $nextId++;
                $pixels = random_bytes($side * $side);
                $objects[$imageId] = "<< /Type /XObject /Subtype /Image /Width {$side} /Height {$side} "
                    .'/ColorSpace /DeviceGray /BitsPerComponent 8 /Length '.strlen($pixels)." >>\nstream\n{$pixels}\nendstream";
                $content = "q 400 0 0 400 100 300 cm /Im1 Do Q\n";
                $resources = "<< /XObject << /Im1 {$imageId} 0 R >> >>";
            } else {
                $content = "BT\n/F1 12 Tf\n14 TL\n50 780 Td\n";
                foreach (explode("\n", $pageText) as $line) {
                    $hex = '';
                    foreach (mb_str_split($line) as $char) {
                        $hex .= sprintf('%04X', $cids[$char]);
                    }
                    $content .= "<{$hex}> Tj T*\n";
                }
                $content .= "ET\n";
                $resources = '<< /Font << /F1 3 0 R >> >>';
            }

            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources {$resources} /Contents {$contentId} 0 R >>";
            $objects[$contentId] = self::stream($content, $compress);
        }

        $kids = implode(' ', array_map(fn (int $id) => "{$id} 0 R", $pageIds));
        $objects[2] = '<< /Type /Pages /Kids ['.$kids.'] /Count '.count($pageIds).' >>';

        $trailerExtra = '';
        if ($options['encrypt'] ?? false) {
            $encryptId = $nextId++;
            $objects[$encryptId] = '<< /Filter /Standard /V 1 /R 2 /O <'.str_repeat('00', 32).'> /U <'
                .str_repeat('00', 32).'> /P -4 >>';
            $trailerExtra = " /Encrypt {$encryptId} 0 R /ID [<00112233445566778899AABBCCDDEEFF> <00112233445566778899AABBCCDDEEFF>]";
        }

        ksort($objects);

        return self::assemblePdf($objects, $trailerExtra);
    }

    /**
     * PDF cấu trúc tối giản để kiểm tra bước đếm trang/dữ liệu giải nén (không dùng để đọc chữ).
     *
     * Số header "N 0 obj" = 2 (catalog, cây trang) + trang thường + $extraObjects + số stream + 1 nếu có ObjStm.
     *
     * @param  list<array{dict: string, data: string}>  $streams  Stream bổ sung: phần từ điển (không gồm /Length) và dữ liệu đã mã hóa
     * @param  int  $pages  Số trang (object /Type /Page không có nội dung)
     * @param  bool  $pagesInObjectStream  Đặt các trang trong một object stream nén (/Type /ObjStm, FlateDecode)
     * @param  int  $extraObjects  Số object thường bổ sung ("<< /X 1 >>")
     * @param  int  $extraObjectsInObjectStream  Số object bổ sung đặt trong object stream
     * @param  int|null  $declaredObjectStreamCount  Ghi đè /N của object stream (mô phỏng khai báo sai)
     */
    public static function structuredPdf(
        array $streams = [],
        int $pages = 0,
        bool $pagesInObjectStream = false,
        int $extraObjects = 0,
        int $extraObjectsInObjectStream = 0,
        ?int $declaredObjectStreamCount = null,
    ): string {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $nextId = 3;

        $pageIds = $pages > 0 ? range($nextId, $nextId + $pages - 1) : [];
        $nextId += $pages;
        $kids = implode(' ', array_map(fn (int $id) => "{$id} 0 R", $pageIds));
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count {$pages} >>";

        $pageBody = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
        $inStream = [];
        if ($pagesInObjectStream) {
            foreach ($pageIds as $id) {
                $inStream[$id] = $pageBody;
            }
        } else {
            foreach ($pageIds as $id) {
                $objects[$id] = $pageBody;
            }
        }

        for ($i = 0; $i < $extraObjects; $i++) {
            $objects[$nextId++] = '<< /X 1 >>';
        }
        for ($i = 0; $i < $extraObjectsInObjectStream; $i++) {
            $inStream[$nextId++] = '<< /X 1 >>';
        }

        if ($inStream !== []) {
            $header = '';
            $body = '';
            foreach ($inStream as $id => $content) {
                $header .= $id.' '.strlen($body).' ';
                $body .= $content."\n";
            }
            $data = gzcompress($header.$body, 9);
            $objects[$nextId++] = '<< /Type /ObjStm /N '.($declaredObjectStreamCount ?? count($inStream)).' /First '.strlen($header)
                .' /Filter /FlateDecode /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
        }

        foreach ($streams as $stream) {
            $objects[$nextId++] = '<< '.$stream['dict'].' /Length '.strlen($stream['data'])
                ." >>\nstream\n{$stream['data']}\nendstream";
        }

        ksort($objects);

        return self::assemblePdf($objects, '');
    }

    /**
     * PDF ghép từ danh sách object tùy ý (phần thân sau "N 0 obj"), có thể thêm phần cập nhật nối tiếp
     * (incremental update): các object của $updates được ghi lại ở cuối tệp với cùng số object.
     *
     * @param  array<int, string>  $objects
     * @param  array<int, string>  $updates
     */
    public static function rawPdf(array $objects, array $updates = []): string
    {
        ksort($objects);
        $pdf = self::assemblePdf($objects, '');

        foreach ($updates as $id => $body) {
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        return $updates === [] ? $pdf : $pdf."trailer\n<< /Size ".(max(array_keys($objects + $updates)) + 1)." /Root 1 0 R >>\n%%EOF\n";
    }

    /**
     * Stream "<< $dict /Length n >> stream ... endstream" để dùng với rawPdf().
     */
    public static function streamObject(string $dict, string $data): string
    {
        return '<< '.$dict.' /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
    }

    /**
     * Dữ liệu zlib (FlateDecode) của $bytes byte lặp lại – nén theo từng khối để không tạo chuỗi lớn trong RAM.
     */
    public static function deflateRepeated(int $bytes, string $fill = 'a', int $encoding = ZLIB_ENCODING_DEFLATE): string
    {
        $context = deflate_init($encoding, ['level' => 9]);
        $block = str_repeat($fill, 1024 * 1024);
        $output = '';
        for ($remaining = $bytes; $remaining > 0; $remaining -= strlen($block)) {
            $output .= deflate_add($context, $remaining >= strlen($block) ? $block : substr($block, 0, $remaining), ZLIB_NO_FLUSH);
        }

        return $output.deflate_add($context, '', ZLIB_FINISH);
    }

    /**
     * Mã hóa LZW theo đúng quy ước giải mã của smalot (mã xóa 256 ở đầu, EOD 257, tăng độ rộng sớm).
     */
    public static function lzwEncode(string $data): string
    {
        $dictionary = [];
        for ($i = 0; $i < 256; $i++) {
            $dictionary[chr($i)] = $i;
        }
        $next = 258;
        $codes = [[256, 9]];
        $width = static fn (int $decoderNext): int => $decoderNext >= 2047 ? 12 : ($decoderNext >= 1023 ? 11 : ($decoderNext >= 511 ? 10 : 9));

        $word = '';
        $emitted = 0;
        foreach (str_split($data) as $char) {
            if (isset($dictionary[$word.$char])) {
                $word .= $char;

                continue;
            }
            // Bộ giải mã chậm hơn một bước: khi đọc mã thứ n (n ≥ 2) từ điển của nó có next - 1 mục
            $codes[] = [$dictionary[$word], $emitted === 0 ? 9 : $width($next - 1)];
            $emitted++;
            if ($next < 4000) {
                $dictionary[$word.$char] = $next++;
            }
            $word = $char;
        }
        if ($word !== '') {
            $codes[] = [$dictionary[$word], $emitted === 0 ? 9 : $width($next - 1)];
            $emitted++;
        }
        $codes[] = [257, $emitted === 0 ? 9 : $width($next - 1)];

        $bits = '';
        foreach ($codes as [$code, $bitLength]) {
            $bits .= str_pad(decbin($code), $bitLength, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);

        return implode('', array_map(fn (string $byte) => chr(bindec($byte)), str_split($bits, 8)));
    }

    /**
     * Mã hóa RunLength: chuỗi lặp → (257 - n, byte), còn lại → (n - 1, n byte).
     */
    public static function runLengthEncode(string $data): string
    {
        $output = '';
        $length = strlen($data);
        for ($i = 0; $i < $length;) {
            $run = 1;
            while ($i + $run < $length && $run < 128 && $data[$i + $run] === $data[$i]) {
                $run++;
            }
            if ($run >= 2) {
                $output .= chr(257 - $run).$data[$i];
                $i += $run;

                continue;
            }
            $literal = substr($data, $i, min(128, $length - $i));
            $output .= chr(strlen($literal) - 1).$literal;
            $i += strlen($literal);
        }

        return $output.chr(128);
    }

    /**
     * Ghép các object thành tệp PDF hoàn chỉnh có bảng xref đúng offset.
     *
     * @param  array<int, string>  $objects
     */
    private static function assemblePdf(array $objects, string $trailerExtra): string
    {
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $size = max(array_keys($objects)) + 1;
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= isset($offsets[$id])
                ? sprintf("%010d 00000 n \n", $offsets[$id])
                : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R{$trailerExtra} >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private static function stream(string $data, bool $compress): string
    {
        if ($compress) {
            $data = gzcompress($data, 9);

            return '<< /Length '.strlen($data)." /Filter /FlateDecode >>\nstream\n{$data}\nendstream";
        }

        return '<< /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
    }

    /**
     * @param  array<string, int>  $cids
     */
    private static function toUnicodeCMap(array $cids): string
    {
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            ."/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";

        foreach (array_chunk($cids, 100, true) as $chunk) {
            $cmap .= count($chunk)." beginbfchar\n";
            foreach ($chunk as $char => $cid) {
                $cmap .= sprintf('<%04X> <%s>', $cid, strtoupper(bin2hex(mb_convert_encoding($char, 'UTF-16BE', 'UTF-8'))))."\n";
            }
            $cmap .= "endbfchar\n";
        }

        return $cmap."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    /**
     * DOCX tối giản hợp lệ. Mỗi phần tử $blocks là một đoạn văn (string) hoặc một bảng (list<list<string>>).
     *
     * @param  list<string|list<list<string>>>  $blocks
     * @param  array<string, string>  $extraEntries  Ghi đè/thêm mục ZIP (vd: làm hỏng document.xml)
     */
    public static function docx(array $blocks, array $extraEntries = []): string
    {
        $body = '';
        foreach ($blocks as $block) {
            if (is_array($block)) {
                $body .= '<w:tbl>';
                foreach ($block as $row) {
                    $body .= '<w:tr>';
                    foreach ($row as $cell) {
                        $body .= '<w:tc><w:p><w:r><w:t>'.self::xml($cell).'</w:t></w:r></w:p></w:tc>';
                    }
                    $body .= '</w:tr>';
                }
                $body .= '</w:tbl>';

                continue;
            }

            $runs = [];
            foreach (explode("\n", $block) as $line) {
                $parts = explode("\t", $line);
                $segments = [];
                foreach ($parts as $part) {
                    $segments[] = '<w:t xml:space="preserve">'.self::xml($part).'</w:t>';
                }
                $runs[] = implode('<w:tab/>', $segments);
            }
            $body .= '<w:p><w:pPr><w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs></w:pPr>'
                .'<w:r>'.implode('<w:br/>', $runs).'</w:r>'
                .'<w:r><w:delText>DA XOA</w:delText></w:r></w:p>';
        }

        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.$body.'<w:sectPr/></w:body></w:document>';

        return self::zip(array_merge([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                .'</Relationships>',
            'word/document.xml' => $document,
        ], $extraEntries));
    }

    /**
     * PPTX tối giản hợp lệ.
     *
     * @param  list<list<string>>  $slides  Mỗi slide là danh sách đoạn văn
     * @param  list<int>|null  $order  Thứ tự trình chiếu theo chỉ số slide (null = theo thứ tự tạo)
     * @param  array<string, string|null>  $extraEntries  Ghi đè/thêm/xóa (null) mục ZIP
     */
    public static function pptx(array $slides, ?array $order = null, array $extraEntries = []): string
    {
        $entries = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
                .'</Types>',
        ];

        $relations = '';
        foreach ($slides as $index => $paragraphs) {
            $number = $index + 1;
            $shapes = '';
            foreach ($paragraphs as $paragraph) {
                $shapes .= '<a:p><a:r><a:t>'.self::xml($paragraph).'</a:t></a:r></a:p>';
            }
            $entries["ppt/slides/slide{$number}.xml"] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
                .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
                .'<p:cSld><p:spTree><p:sp><p:txBody><a:bodyPr/>'.$shapes.'</p:txBody></p:sp></p:spTree></p:cSld></p:sld>';
            $relations .= '<Relationship Id="rId'.($number + 10).'" '
                .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" '
                .'Target="slides/slide'.$number.'.xml"/>';
        }

        $sldIds = '';
        foreach ($order ?? array_keys($slides) as $position => $index) {
            $sldIds .= '<p:sldId id="'.(256 + $position).'" r:id="rId'.($index + 11).'"/>';
        }

        $entries['ppt/presentation.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:sldIdLst>'.$sldIds.'</p:sldIdLst></p:presentation>';
        $entries['ppt/_rels/presentation.xml.rels'] = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations.'</Relationships>';

        return self::zip(array_merge($entries, $extraEntries));
    }

    /**
     * @param  array<string, string|null>  $entries  null = bỏ mục đó
     */
    public static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fixture');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Không tạo được ZIP mẫu.');
        }
        foreach ($entries as $name => $content) {
            if ($content !== null) {
                $zip->addFromString($name, $content);
            }
        }
        $zip->close();

        $binary = file_get_contents($path);
        @unlink($path);

        return $binary;
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
