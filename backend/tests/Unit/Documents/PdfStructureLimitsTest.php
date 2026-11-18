<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\PdfComplexityInspector;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

/**
 * Regression test cho 3 lỗi High của Phase 2:
 *  H-A – /Type trùng lặp (smalot dùng lần xuất hiện cuối cho Page/ObjStm, lần đầu cho bỏ qua ảnh);
 *  H-B – chỉ mục /ObjStm không khớp /N, /First;
 *  H-C – phần tử cấu trúc (mảng/từ điển) ngoài stream và trong /ObjStm.
 */
class PdfStructureLimitsTest extends TestCase
{
    use WritesFixtureFiles;

    /** Phần tử của 2 object khung trong rawPdf(): catalog (2 cặp) + cây trang (3 cặp, Kids rỗng) */
    private const FRAME_ELEMENTS = 5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
    }

    /**
     * @return array{pages: int, decoded_bytes: int, objects: int, elements: int}
     */
    private function inspect(string $pdf): array
    {
        return (new PdfComplexityInspector)->inspect($this->fixtureFile('check.pdf', $pdf));
    }

    private function assertRejected(string $pdf, string $label = ''): void
    {
        try {
            $this->inspect($pdf);
            $this->fail("{$label}: đáng lẽ phải từ chối");
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::PDF_TOO_COMPLEX, $exception->errorCode, $label);
        }
    }

    /**
     * @param  array<int, string>  $objects
     */
    private static function pdf(array $objects): string
    {
        return DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
        ] + $objects);
    }

    private static function objectStream(string $content, string $dict): string
    {
        $data = gzcompress($content, 9);

        return '<< /Type /ObjStm '.$dict.' /Filter /FlateDecode /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
    }

    // =====================================================================================
    // H-A – /Type trùng lặp
    // =====================================================================================

    public function test_single_type_page_is_counted(): void
    {
        $this->assertSame(1, $this->inspect(self::pdf([3 => '<< /Type /Page /Parent 2 0 R >>']))['pages']);
    }

    public function test_identical_duplicate_type_page_counts_once(): void
    {
        $this->assertSame(1, $this->inspect(self::pdf([3 => '<< /Type /Page /Type /Page >>']))['pages']);
    }

    public function test_conflicting_type_involving_page_is_rejected_in_either_order(): void
    {
        $this->assertRejected(self::pdf([3 => '<< /Type /Other /Type /Page >>']), 'Other → Page (smalot dùng lần cuối = Page)');
        $this->assertRejected(self::pdf([3 => '<< /Type /Page /Type /Other >>']), 'Page → Other');
        $this->assertRejected(self::pdf([3 => '<< /Type /Font /Type /Page /Type /XObject >>']), 'nhiều giá trị mâu thuẫn');
    }

    public function test_conflicting_types_not_involving_page_or_object_stream_are_not_pages(): void
    {
        $report = $this->inspect(self::pdf([3 => '<< /Type /Font /Type /Encoding >>']));

        $this->assertSame(0, $report['pages']);
    }

    public function test_indirect_type_is_rejected(): void
    {
        $this->assertRejected(self::pdf([3 => '<< /Type 4 0 R >>', 4 => '/Page']));
    }

    public function test_object_stream_with_conflicting_duplicate_type_is_rejected(): void
    {
        $this->assertRejected(self::pdf([3 => self::objectStream('10 0 <<>>', '/Type /XRef /N 1 /First 5')]), 'ObjStm + XRef');

        // Trùng lặp nhưng giống nhau → vẫn là ObjStm và được phân tích bình thường
        $report = $this->inspect(self::pdf([3 => self::objectStream('10 0 << /Type /Page >>', '/Type /ObjStm /N 1 /First 5')]));
        $this->assertSame(1, $report['pages']);
    }

    public function test_page_limit_bypass_through_duplicate_type_is_rejected(): void
    {
        $objects = [];
        for ($id = 3; $id < 6003; $id++) {
            $objects[$id] = '<< /Type /Khac /Type /Page /Parent 2 0 R >>';
        }

        $this->assertRejected(self::pdf($objects));
    }

    public function test_image_duplicate_type_follows_smalot_raw_image_skip(): void
    {
        $flate = DocumentFixtures::deflateRepeated(10 * 1024 * 1024);

        // Lần đầu /Type = XObject → smalot bỏ qua dữ liệu ảnh ở bước đọc thô → inspector cũng tính 0
        $skipped = self::pdf([3 => '<< /Type /XObject /Type /Foo /Subtype /Image /Filter /FlateDecode /Length '
            .strlen($flate)." >>\nstream\n{$flate}\nendstream"]);
        $this->assertSame(0, $this->inspect($skipped)['decoded_bytes']);

        $config = new Config;
        $config->setRetainImageContent(false);
        $document = (new Parser([], $config))->parseContent($skipped);
        $this->assertSame('', (string) $document->getObjectById('3_0')->getContent(), 'smalot thực sự không giữ dữ liệu');

        // Lần đầu /Type = Foo → smalot giải nén ở bước đọc thô → inspector đo đủ 10 MB
        $measured = self::pdf([3 => '<< /Type /Foo /Type /XObject /Subtype /Image /Filter /FlateDecode /Length '
            .strlen($flate)." >>\nstream\n{$flate}\nendstream"]);
        $this->assertSame(10 * 1024 * 1024, $this->inspect($measured)['decoded_bytes']);
    }

    // =====================================================================================
    // H-B – chỉ mục /ObjStm
    // =====================================================================================

    public function test_valid_object_stream(): void
    {
        $report = $this->inspect(self::pdf([3 => self::objectStream('10 0 11 10 <</A 1>>  <</B 2>>', '/N 2 /First 11')]));

        $this->assertSame(2 + 1 + 2, $report['objects']); // 2 object khung + ObjStm + 2 object bên trong
    }

    public function test_declared_n_larger_than_actual_pairs_is_rejected(): void
    {
        $this->assertRejected(self::pdf([3 => self::objectStream('10 0 <</A 1>>', '/N 5 /First 5')]));
    }

    public function test_declared_n_smaller_than_pairs_parser_reads_is_rejected(): void
    {
        // Đúng ca tái hiện trong review: 80.000 cặp liên tiếp, /N 2 /First 4 (smalot tạo 80.002 object)
        $pairs = '';
        $bodies = '';
        for ($i = 0; $i < 80_000; $i++) {
            $pairs .= (1000 + $i).' '.strlen($bodies).' ';
            $bodies .= '1 ';
        }
        $this->assertRejected(self::pdf([3 => self::objectStream($pairs.$bodies, '/N 2 /First 4')]), '80.000 cặp, /N 2 /First 4');

        // /N nhỏ nhưng vùng /First chứa nhiều cặp hơn
        $this->assertRejected(self::pdf([3 => self::objectStream('10 0 11 4 12 8 <<>> <<>> <<>>', '/N 1 /First 15')]), '/N 1, 3 cặp');
    }

    public function test_abnormal_first_values_are_rejected(): void
    {
        $content = '10 0 11 10 <</A 1>>  <</B 2>>';
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/N 2 /First 0')]), '/First = 0');
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/N 2 /First 3')]), '/First nằm giữa số');
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/N 2 /First 999999')]), '/First vượt nội dung');
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/N 2')]), 'thiếu /First');
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/First 11')]), 'thiếu /N');
        $this->assertRejected(self::pdf([3 => self::objectStream($content, '/N 2 /First 11 0 R')]), '/First gián tiếp');
    }

    public function test_consecutive_integer_pairs_beyond_header_are_counted_conservatively(): void
    {
        // Thân object là số nguyên (hợp lệ): chuỗi cặp kéo dài sang phần thân → đếm theo chuỗi dài nhất
        $report = $this->inspect(self::pdf([3 => self::objectStream('10 0 11 3 12 6 111 222 333', '/N 3 /First 15')]));

        $this->assertSame(2 + 1 + 4, $report['objects']); // 3 cặp chỉ mục + "111 222" → 4 cặp liên tiếp
    }

    public function test_invalid_object_stream_data_is_rejected(): void
    {
        $garbage = random_bytes(500);
        $object = '<< /Type /ObjStm /N 3 /First 10 /Filter /FlateDecode /Length '.strlen($garbage)." >>\nstream\n{$garbage}\nendstream";

        $this->assertRejected(self::pdf([3 => $object]));
    }

    public function test_regular_plus_object_stream_objects_over_50000_are_rejected(): void
    {
        $this->assertRejected(DocumentFixtures::structuredPdf(extraObjects: 30_000, extraObjectsInObjectStream: 19_998));
        // 2 khung + 30.000 + 1 ObjStm + 19.997 = 50.000 → được phép
        $this->assertSame(50_000, $this->inspect(
            DocumentFixtures::structuredPdf(extraObjects: 30_000, extraObjectsInObjectStream: 19_997),
        )['objects']);
    }

    // =====================================================================================
    // H-C – phần tử cấu trúc
    // =====================================================================================

    public function test_small_array_and_dictionary_are_counted_exactly(): void
    {
        // /A [1 2 3] → 1 cặp + 3 phần tử; /B << /C 4 >> → 1 cặp + 1 cặp lồng → 6
        $report = $this->inspect(self::pdf([3 => '<< /A [1 2 3] /B << /C 4 >> >>']));

        $this->assertSame(self::FRAME_ELEMENTS + 6, $report['elements']);
    }

    public function test_nested_arrays_and_dictionaries_are_counted(): void
    {
        // [[1 2] [3 [4 5]] << /K [6] >>] → 3 + (2) + (2 + 2) + (1 + 1) = 11
        $report = $this->inspect(self::pdf([3 => '[[1 2] [3 [4 5]] << /K [6] >>]']));

        $this->assertSame(self::FRAME_ELEMENTS + 11, $report['elements']);
    }

    public function test_exactly_100000_elements_is_allowed_and_100001_is_rejected(): void
    {
        $allowed = 100_000 - self::FRAME_ELEMENTS;
        $report = $this->inspect(self::pdf([3 => '['.str_repeat('0 ', $allowed).']']));
        $this->assertSame(100_000, $report['elements']);

        $this->assertRejected(self::pdf([3 => '['.str_repeat('0 ', $allowed + 1).']']), '100.001');
    }

    public function test_many_small_objects_accumulate_over_budget(): void
    {
        $objects = [];
        for ($id = 3; $id < 25_003; $id++) {
            $objects[$id] = '<< /A 1 /B 2 /C 3 /D 4 >>'; // 4 phần tử × 25.000 = 100.000 (+ 5 khung)
        }

        $this->assertRejected(self::pdf($objects));
    }

    public function test_large_array_and_dictionary_outside_streams_are_rejected(): void
    {
        // Ca tái hiện trong review: 1 object chứa 1.000.000 số (tệp 1,9 MB, smalot +326 MB)
        $this->assertRejected(self::pdf([3 => '<< /Arr ['.str_repeat('0 ', 1_000_000).'] >>']), 'mảng 1.000.000');

        $entries = '';
        for ($i = 0; $i < 150_000; $i++) {
            $entries .= "/K{$i} 1 ";
        }
        $this->assertRejected(self::pdf([3 => "<< {$entries}>>"]), 'từ điển 150.000 khóa');
    }

    public function test_large_structures_inside_object_stream_are_rejected(): void
    {
        $this->assertRejected(self::pdf([3 => self::objectStream('10 0 ['.str_repeat('0 ', 120_000).']', '/N 1 /First 5')]), 'mảng trong ObjStm');

        // Ngân sách dùng chung: 60.000 ngoài stream + 60.000 trong ObjStm
        $this->assertRejected(self::pdf([
            3 => '['.str_repeat('0 ', 60_000).']',
            4 => self::objectStream('10 0 ['.str_repeat('0 ', 60_000).']', '/N 1 /First 5'),
        ]), 'cộng dồn ngoài + trong ObjStm');
    }

    public function test_nesting_depth_limit(): void
    {
        $this->assertSame(self::FRAME_ELEMENTS + 29, $this->inspect(self::pdf([3 => str_repeat('[', 30).str_repeat(']', 30)]))['elements']);

        $this->assertRejected(self::pdf([3 => str_repeat('[', 70).str_repeat(']', 70)]), 'mảng lồng 70 cấp');
        $this->assertRejected(self::pdf([3 => str_repeat('<< /A ', 70).'1'.str_repeat(' >>', 70)]), 'từ điển lồng 70 cấp');
    }

    public function test_overlong_tokens_are_rejected(): void
    {
        $this->assertRejected(self::pdf([3 => '<< /'.str_repeat('N', 300).' 1 >>']), 'tên 300 byte');
        $this->assertRejected(self::pdf([3 => '<< /A '.str_repeat('9', 300).' >>']), 'số 300 chữ số');
        $this->assertRejected(self::pdf([3 => '<< /A ('.str_repeat('x', 1024 * 1024 + 10).') >>']), 'chuỗi > 1 MB');
        $this->assertRejected(self::pdf([3 => '<< /A <'.str_repeat('AB', 600_000).'> >>']), 'chuỗi hex > 1 MB');

        // Kích thước bình thường vẫn được chấp nhận
        $this->inspect(self::pdf([3 => '<< /'.str_repeat('N', 100).' ('.str_repeat('x', 10_000).') >>']));
    }

    public function test_integer_boundaries_do_not_overflow(): void
    {
        $this->assertRejected("%PDF-1.4\n99999999999999999999 0 obj << /A 1 >> endobj\n", 'số object 20 chữ số');
        $this->assertRejected(self::pdf([3 => self::objectStream('10 0 <<>>', '/N 99999999999999999999 /First 5')]), '/N 20 chữ số');

        // /Length khổng lồ: smalot không tìm thấy endstream → stream rỗng; không lỗi, không tràn số
        $report = $this->inspect(self::pdf([3 => "<< /Length 999999999999 >>\nstream\nabc\nendstream"]));
        $this->assertSame(0, $report['decoded_bytes']);
    }
}
