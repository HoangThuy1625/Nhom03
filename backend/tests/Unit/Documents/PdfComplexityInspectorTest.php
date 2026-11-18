<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\ExtractionDeadline;
use App\Services\Documents\Extraction\PdfComplexityInspector;
use Smalot\PdfParser\RawData\FilterHelper;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

class PdfComplexityInspectorTest extends TestCase
{
    use WritesFixtureFiles;

    private const MB = 1024 * 1024;

    private PdfComplexityInspector $inspector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        $this->inspector = new PdfComplexityInspector;
    }

    /**
     * @return array{pages: int, decoded_bytes: int}
     */
    private function inspect(string $pdf): array
    {
        return $this->inspector->inspect($this->fixtureFile('check.pdf', $pdf));
    }

    private function assertTooComplex(string $pdf): void
    {
        try {
            $this->inspect($pdf);
            $this->fail('Đáng lẽ phải từ chối với pdf_too_complex');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::PDF_TOO_COMPLEX, $exception->errorCode);
            $this->assertSame(422, $exception->status);
            $this->assertStringNotContainsString('fixtures', $exception->getMessage());
        }
    }

    private static function flateStream(int $decodedBytes, string $extraDict = ''): array
    {
        return ['dict' => trim('/Filter /FlateDecode '.$extraDict), 'data' => DocumentFixtures::deflateRepeated($decodedBytes)];
    }

    public function test_uses_approved_limits(): void
    {
        $this->assertSame(5_000, config('documents.extraction.pdf_max_pages'));
        $this->assertSame(100 * self::MB, config('documents.extraction.pdf_max_decoded_bytes'));
    }

    // ---------- Ngưỡng số trang ----------

    public function test_exactly_5000_pages_is_allowed(): void
    {
        $this->assertSame(5_000, $this->inspect(DocumentFixtures::structuredPdf(pages: 5_000))['pages']);
    }

    public function test_5001_pages_is_rejected(): void
    {
        $this->assertTooComplex(DocumentFixtures::structuredPdf(pages: 5_001));
    }

    public function test_pages_hidden_in_compressed_object_stream_are_counted(): void
    {
        $report = $this->inspect(DocumentFixtures::structuredPdf(pages: 5_000, pagesInObjectStream: true));
        $this->assertSame(5_000, $report['pages']);

        $this->assertTooComplex(DocumentFixtures::structuredPdf(pages: 5_001, pagesInObjectStream: true));
    }

    public function test_real_text_pdf_page_count_is_exact(): void
    {
        $pdf = DocumentFixtures::pdf(array_fill(0, 40, 'Trang có chữ'), ['compress' => true]);

        $this->assertSame(40, $this->inspect($pdf)['pages']);
    }

    // ---------- Ngưỡng dữ liệu giải nén ----------

    public function test_exactly_100_mb_decoded_is_allowed(): void
    {
        $report = $this->inspect(DocumentFixtures::structuredPdf([
            self::flateStream(60 * self::MB),
            self::flateStream(40 * self::MB),
        ]));

        $this->assertSame(100 * self::MB, $report['decoded_bytes']);
    }

    public function test_more_than_100_mb_decoded_is_rejected(): void
    {
        $this->assertTooComplex(DocumentFixtures::structuredPdf([
            self::flateStream(60 * self::MB),
            self::flateStream(40 * self::MB + 1),
        ]));
    }

    public function test_decompression_bomb_stops_early_with_low_memory(): void
    {
        // ~500 KB trên đĩa nhưng giải nén ra 500 MB
        $pdf = DocumentFixtures::structuredPdf([self::flateStream(500 * self::MB)]);
        $path = $this->fixtureFile('bomb.pdf', $pdf);
        unset($pdf);

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $started = microtime(true);

        try {
            $this->inspector->inspect($path);
            $this->fail('Đáng lẽ phải từ chối');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::PDF_TOO_COMPLEX, $exception->errorCode);
        }

        $extraPeak = memory_get_peak_usage() - $before;
        $this->assertLessThan(16 * self::MB, $extraPeak, 'Bước kiểm tra không được giữ dữ liệu giải nén trong RAM');
        $this->assertLessThan(10, microtime(true) - $started, 'Phải dừng ngay khi vượt 100 MB');
    }

    public function test_image_heavy_pdf_with_little_text_is_allowed_without_counting_images(): void
    {
        $pdf = DocumentFixtures::pdf(
            array_merge(['Trang bìa có chữ'], array_fill(0, 12, '')),
            ['imagePages' => range(1, 12), 'imageBytes' => 1_000_000],
        );
        $this->assertGreaterThan(11 * self::MB, strlen($pdf));

        $report = $this->inspect($pdf);

        $this->assertSame(13, $report['pages']);
        $this->assertLessThan(self::MB, $report['decoded_bytes'], 'Dữ liệu ảnh không được tính');
    }

    public function test_image_without_top_level_type_is_measured_because_smalot_decodes_it(): void
    {
        $compressed = DocumentFixtures::deflateRepeated(50 * self::MB);
        $report = $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Subtype /Image /Width 10 /Height 10 /Filter /FlateDecode', 'data' => $compressed],
            ['dict' => '/Type /XObject /Subtype /Image /Width 10 /Height 10 /Filter /FlateDecode', 'data' => $compressed],
        ]));

        // Thiếu /Type ở cấp ngoài: smalot giải nén → đo đủ 50 MB; ảnh đủ /Type /XObject → 0 (không giải nén)
        $this->assertSame(50 * self::MB, $report['decoded_bytes']);
    }

    // ---------- H1: đọc từ điển đúng cấp ngoài cùng ----------

    public function test_indirect_filter_is_resolved(): void
    {
        foreach (['/FlateDecode', '[/FlateDecode]'] as $filterObject) {
            $report = $this->inspect(DocumentFixtures::rawPdf([
                1 => '<< /Type /Catalog /Pages 2 0 R >>',
                2 => '<< /Type /Pages /Kids [] /Count 0 >>',
                3 => $filterObject,
                4 => DocumentFixtures::streamObject('/Filter 3 0 R', DocumentFixtures::deflateRepeated(10 * self::MB)),
            ]));
            $this->assertSame(10 * self::MB, $report['decoded_bytes'], $filterObject);
        }

        $this->assertTooComplex(DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
            3 => '/FlateDecode',
            4 => DocumentFixtures::streamObject('/Filter 3 0 R', DocumentFixtures::deflateRepeated(101 * self::MB)),
        ]));
    }

    public function test_unresolvable_indirect_filter_is_rejected(): void
    {
        $this->assertTooComplex(DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
            4 => DocumentFixtures::streamObject('/Filter 99 0 R', DocumentFixtures::deflateRepeated(1000)),
        ]));
    }

    public function test_indirect_filter_with_incremental_versions_uses_largest_result(): void
    {
        // Mọi phiên bản của object 3 đều được thử – thứ tự phiên bản không làm giảm số đo
        foreach ([['/JBIG2Decode', '/FlateDecode'], ['/FlateDecode', '/JBIG2Decode']] as [$original, $update]) {
            $report = $this->inspect(DocumentFixtures::rawPdf([
                1 => '<< /Type /Catalog /Pages 2 0 R >>',
                2 => '<< /Type /Pages /Kids [] /Count 0 >>',
                3 => $original,
                4 => DocumentFixtures::streamObject('/Filter 3 0 R', DocumentFixtures::deflateRepeated(10 * self::MB)),
            ], [3 => $update]));

            $this->assertSame(10 * self::MB, $report['decoded_bytes'], "{$original} → {$update}");
        }
    }

    public function test_decoy_keys_in_nested_dictionaries_strings_and_comments_are_ignored(): void
    {
        $flate = DocumentFixtures::deflateRepeated(10 * self::MB);
        $decoys = [
            'tu-dien-con' => '/X << /Filter /JBIG2Decode >> /Filter /FlateDecode',
            'chuoi' => '/Note (/Filter /JBIG2Decode \\) /Type /XObject /Subtype /Image) /Filter /FlateDecode',
            'chuoi-hex' => '/Id <2F46696C746572> /Filter /FlateDecode',
            'comment' => "% /Type /XObject /Subtype /Image /Filter /DCTDecode\n/Filter /FlateDecode",
            'type-trong-tu-dien-con' => '/Subtype /Image /SMask << /Type /XObject >> /Filter /FlateDecode',
            'mang-chua-tu-dien' => '/Decode [<< /Filter /JBIG2Decode >>] /Filter [/FlateDecode]',
        ];

        foreach ($decoys as $label => $dict) {
            $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => $dict, 'data' => $flate]]));
            $this->assertSame(10 * self::MB, $report['decoded_bytes'], $label);
        }

        // Ảnh thật (đủ /Type /XObject /Subtype /Image ở cấp ngoài) vẫn không bị giải nén
        $report = $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Type /XObject /Subtype /Image /Filter /FlateDecode', 'data' => $flate],
        ]));
        $this->assertSame(0, $report['decoded_bytes']);
    }

    public function test_fake_subtype_in_nested_dictionary_does_not_make_stream_an_image(): void
    {
        $flate = DocumentFixtures::deflateRepeated(10 * self::MB);

        foreach ([
            'form-co-subtype-con' => '/Type /XObject /Subtype /Form /Group << /Subtype /Image >> /Filter /FlateDecode',
            'thieu-subtype-ngoai' => '/Type /XObject /Resources << /Subtype /Image >> /Filter /FlateDecode',
        ] as $label => $dict) {
            $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => $dict, 'data' => $flate]]));
            $this->assertSame(10 * self::MB, $report['decoded_bytes'], $label);
        }
    }

    public function test_indirect_length_extends_measured_range_conservatively(): void
    {
        // "endstream" giả nằm giữa dữ liệu: smalot dừng ở đó; /Length gián tiếp dài hơn → đo theo giá trị lớn hơn
        $data = str_repeat('x', 1_000)."\nendstream\n".str_repeat('y', 5_000);
        $pdf = DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
            3 => "<< /Length 4 0 R >>\nstream\n{$data}\nendstream",
            4 => (string) strlen($data),
        ]);

        $this->assertSame(strlen($data), $this->inspect($pdf)['decoded_bytes']);
    }

    // ---------- Cấu trúc không xác định được ----------

    public function test_undeterminable_structures_are_handled_conservatively(): void
    {
        // Từ điển lồng quá sâu: không đọc an toàn được → từ chối
        $deep = str_repeat('<< /A ', 200).str_repeat('>> ', 200);
        $this->assertTooComplex("%PDF-1.4\n1 0 obj << /Filter /FlateDecode /X {$deep} >>\nstream\nabc\nendstream\nendobj\n");

        // Từ điển không đóng trước "stream": vẫn đo theo các khóa đã đọc được (không bỏ qua stream)
        $flate = DocumentFixtures::deflateRepeated(2 * self::MB);
        $report = $this->inspect("%PDF-1.4\n1 0 obj << /Filter /FlateDecode /Length ".strlen($flate)
            ." stream\n{$flate}\nendstream\nendobj\n");
        $this->assertSame(2 * self::MB, $report['decoded_bytes']);

        // /Filter gián tiếp trỏ tới object không phải tên/mảng → không xác định được chuỗi bộ lọc → từ chối
        $this->assertTooComplex(DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
            3 => '<< /Khong /PhaiTen >>',
            4 => DocumentFixtures::streamObject('/Filter 3 0 R', DocumentFixtures::deflateRepeated(1000)),
        ]));
    }

    // ---------- M2: FlateDecode zlib và raw deflate ----------

    public function test_raw_deflate_behind_two_garbage_bytes_is_counted_like_smalot(): void
    {
        $helper = new FilterHelper;
        $cases = [
            'hai-byte-rac' => "\x12\x34".DocumentFixtures::deflateRepeated(3 * self::MB, 'b', ZLIB_ENCODING_RAW),
            // Hai byte đầu là header zlib hợp lệ nhưng phía sau là raw deflate không có adler32
            'header-zlib-gay-nham' => "\x78\x01".DocumentFixtures::deflateRepeated(3 * self::MB, 'c', ZLIB_ENCODING_RAW),
        ];

        foreach ($cases as $label => $data) {
            $smalotBytes = strlen($helper->decodeFilter('FlateDecode', $data));
            $this->assertGreaterThan(self::MB, $smalotBytes, "{$label}: smalot thực sự giải được dữ liệu này");

            $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => '/Filter /FlateDecode', 'data' => $data]]));
            $this->assertGreaterThanOrEqual($smalotBytes, $report['decoded_bytes'], $label);
        }

        // Cùng thủ thuật nhưng vượt 100 MB → bị chặn (trước đây chỉ tính dung lượng gốc)
        $this->assertTooComplex(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter /FlateDecode', 'data' => "\x00\x00".DocumentFixtures::deflateRepeated(101 * self::MB, 'a', ZLIB_ENCODING_RAW)],
        ]));
    }

    public function test_valid_zlib_count_matches_smalot_exactly(): void
    {
        $data = DocumentFixtures::deflateRepeated(5 * self::MB + 123);

        $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => '/Filter /FlateDecode', 'data' => $data]]));

        $this->assertSame(strlen((new FilterHelper)->decodeFilter('FlateDecode', $data)), $report['decoded_bytes']);
    }

    // ---------- M1: số object ----------

    public function test_exactly_50000_objects_is_allowed_and_50001_is_rejected(): void
    {
        // 2 object khung (catalog, cây trang) + object thường
        $this->assertSame(50_000, $this->inspect(DocumentFixtures::structuredPdf(extraObjects: 49_998))['objects']);
        $this->assertTooComplex(DocumentFixtures::structuredPdf(extraObjects: 49_999));
    }

    public function test_objects_inside_object_streams_are_counted(): void
    {
        // 2 object khung + 1 object stream + object nằm trong object stream
        $this->assertSame(50_000, $this->inspect(DocumentFixtures::structuredPdf(extraObjectsInObjectStream: 49_997))['objects']);
        $this->assertTooComplex(DocumentFixtures::structuredPdf(extraObjectsInObjectStream: 49_998));
    }

    public function test_object_stream_with_false_n_is_counted_by_actual_pairs(): void
    {
        $this->assertTooComplex(DocumentFixtures::structuredPdf(extraObjectsInObjectStream: 60_000, declaredObjectStreamCount: 1));
    }

    // ---------- Incremental update ----------

    public function test_incremental_update_does_not_double_count_pages(): void
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [] /Count 3000 >>'];
        $updates = [];
        for ($id = 3; $id < 3003; $id++) {
            $objects[$id] = '<< /Type /Page /Parent 2 0 R >>';
            $updates[$id] = '<< /Type /Page /Parent 2 0 R /Rotate 90 >>';
        }

        $report = $this->inspect(DocumentFixtures::rawPdf($objects, $updates));

        $this->assertSame(3_000, $report['pages']);
        // Object được đếm theo mọi phiên bản (theo hướng an toàn)
        $this->assertSame(2 + 3_000 + 3_000, $report['objects']);
    }

    // ---------- Chuỗi bộ lọc, ngân sách quét, thời gian ----------

    public function test_filter_chain_upper_bound_is_conservative(): void
    {
        // Flate rồi ASCII85: smalot có thể giữ tới 4 × mức trần 32 MB → vượt 100 MB
        $this->assertTooComplex(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter [/FlateDecode /ASCII85Decode]', 'data' => DocumentFixtures::deflateRepeated(1000)],
        ]));
    }

    public function test_crafted_structure_exhausting_scan_budget_is_rejected_quickly(): void
    {
        // Hàng nghìn stream không có "endstream": mỗi lần tìm phải quét đến cuối tệp
        $pdf = "%PDF-1.4\n".str_repeat("1 0 obj << >> stream\nxxxxxxxxxx\n", 20_000);
        $started = microtime(true);

        $this->assertTooComplex($pdf);
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_deadline_stops_inspection(): void
    {
        $path = $this->fixtureFile('slow.pdf', DocumentFixtures::structuredPdf(extraObjects: 500));

        try {
            $this->inspector->inspect($path, ExtractionDeadline::afterSeconds(0));
            $this->fail('Đáng lẽ phải dừng vì hết thời gian');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::RESOURCE_LIMIT, $exception->errorCode);
            $this->assertSame(422, $exception->status);
        }
    }

    public function test_highly_compressed_pdf_with_many_pages_is_rejected(): void
    {
        // Mỗi trang 3.000 ký tự giống nhau: tệp nhỏ nhưng rất nhiều trang
        $this->assertTooComplex(DocumentFixtures::pdf(array_fill(0, 6_000, str_repeat('a', 300)), ['compress' => true]));
    }

    // ---------- Bộ lọc ----------

    public function test_lzw_and_run_length_counts_match_smalot_decoder(): void
    {
        $helper = new FilterHelper;

        // Văn bản không có chuỗi lặp liên tiếp: bộ mã hóa mẫu và smalot phải cho ra đúng văn bản gốc
        $text = str_repeat('Cơ sở dữ liệu – INNER JOIN, LEFT JOIN. ', 60);
        $lzw = DocumentFixtures::lzwEncode($text);
        $this->assertSame($text, $helper->decodeFilter('LZWDecode', $lzw), 'Bộ mã hóa LZW mẫu phải khớp smalot');
        $this->assertSame(strlen($text), $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter /LZWDecode', 'data' => $lzw],
        ]))['decoded_bytes']);

        // Có chuỗi lặp (trường hợp KwKwK): smalot giải khác chuẩn LZW; bộ đếm phải khớp ĐÚNG đầu ra của
        // smalot vì đó là lượng bộ nhớ thực sự bị dùng
        $withRuns = $text.random_bytes(200).str_repeat('z', 500).str_repeat('ab', 300);
        $lzwRuns = DocumentFixtures::lzwEncode($withRuns);
        $this->assertSame(strlen($helper->decodeFilter('LZWDecode', $lzwRuns)), $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter /LZWDecode', 'data' => $lzwRuns],
        ]))['decoded_bytes']);

        $runLength = DocumentFixtures::runLengthEncode($withRuns);
        $this->assertSame($withRuns, $helper->decodeFilter('RunLengthDecode', $runLength));
        $this->assertSame(strlen($withRuns), $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter /RunLengthDecode', 'data' => $runLength],
        ]))['decoded_bytes']);
    }

    public function test_run_length_expansion_beyond_limit_is_rejected(): void
    {
        // Mỗi cặp 2 byte bung thành 128 byte: ~1,7 MB trên đĩa → hơn 100 MB khi giải
        $pairs = str_repeat(chr(129).'x', (int) ceil((100 * self::MB + 1) / 128));

        $this->assertTooComplex(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter /RunLengthDecode', 'data' => $pairs.chr(128)],
        ]));
    }

    public function test_ascii_hex_prefix_chain_is_decoded_before_measuring(): void
    {
        $flate = DocumentFixtures::deflateRepeated(3 * self::MB);

        $report = $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter [/ASCIIHexDecode /FlateDecode]', 'data' => strtoupper(bin2hex($flate)).'>'],
        ]));

        $this->assertSame(3 * self::MB, $report['decoded_bytes']);
    }

    public function test_unsupported_filters_are_counted_by_raw_size_without_error(): void
    {
        $raw = random_bytes(200_000);

        foreach (['/JBIG2Decode', '/DCTDecode', '/JPXDecode', '/Crypt', '/KhongTonTaiDecode'] as $filter) {
            $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => "/Filter {$filter}", 'data' => $raw]]));

            $this->assertSame(strlen($raw), $report['decoded_bytes'], $filter);
        }
    }

    public function test_unmeasurable_filter_chain_counts_smalot_decode_cap(): void
    {
        $report = $this->inspect(DocumentFixtures::structuredPdf([
            ['dict' => '/Filter [/FlateDecode /LZWDecode]', 'data' => DocumentFixtures::deflateRepeated(1000)],
        ]));

        $this->assertSame(config('documents.extraction.pdf_decode_memory_limit'), $report['decoded_bytes']);
    }

    public function test_corrupted_flate_data_is_counted_by_raw_size(): void
    {
        $garbage = random_bytes(10_000);

        $report = $this->inspect(DocumentFixtures::structuredPdf([['dict' => '/Filter /FlateDecode', 'data' => $garbage]]));

        $this->assertSame(strlen($garbage), $report['decoded_bytes']);
    }

    // ---------- Tệp hỏng / mã hóa ----------

    public function test_non_pdf_or_empty_file_is_reported_as_corrupted(): void
    {
        foreach (['', 'không phải PDF', str_repeat("\0", 5_000)] as $contents) {
            try {
                $this->inspect($contents);
                $this->fail('Đáng lẽ phải báo tệp hỏng');
            } catch (DocumentExtractionException $exception) {
                $this->assertSame(DocumentExtractionException::FILE_CORRUPTED, $exception->errorCode);
            }
        }
    }

    public function test_broken_structure_does_not_crash_inspection(): void
    {
        $cases = [
            "%PDF-1.4\nnội dung rác không có object",
            "%PDF-1.4\n1 0 obj << /Length 999999 /Filter /FlateDecode >>\nstream\nabc",   // thiếu endstream
            "%PDF-1.4\n1 0 obj << /Length 5 0 R >>\nstream\nxyz\nendstream\nendobj",      // /Length gián tiếp
            substr(DocumentFixtures::pdf(['Tệp bị cắt'], ['compress' => true]), 0, 300),
        ];

        foreach ($cases as $index => $pdf) {
            $report = $this->inspect($pdf);
            $this->assertLessThan(self::MB, $report['decoded_bytes'], "case {$index}");
        }
    }

    public function test_encrypted_pdf_passes_inspection_so_parser_can_report_encryption(): void
    {
        $report = $this->inspect(DocumentFixtures::pdf(['Bí mật'], ['encrypt' => true]));

        $this->assertSame(1, $report['pages']);
    }
}
