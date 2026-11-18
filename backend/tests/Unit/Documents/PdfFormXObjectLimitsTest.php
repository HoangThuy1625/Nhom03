<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\PdfTextExtractor;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

/**
 * Giới hạn content mỗi trang tính cả Form XObject (trực tiếp, nhiều Form, lồng nhau, gọi lặp, vòng lặp).
 *
 * smalot/pdfparser 2.13.1: mỗi lệnh "Do" phân tích lại content của Form; Form lồng nhau tra tên theo Resources của
 * chính Form; vòng lặp giữa các Form gây đệ quy vô hạn (hết bộ nhớ – lỗi fatal, không bắt được). Vì vậy các ca vòng
 * lặp bên dưới chỉ có thể PASS nếu PDF bị từ chối TRƯỚC khi getText() được gọi.
 *
 * Phần lớn test đặt giới hạn 64 KB để fixture nhỏ; giá trị mặc định 2 MB được kiểm riêng.
 */
class PdfFormXObjectLimitsTest extends TestCase
{
    use WritesFixtureFiles;

    private const LIMIT = 64 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        config(['documents.extraction.pdf_max_page_content_bytes' => self::LIMIT]);
    }

    /**
     * PDF có các trang và Form XObject (object 100+). Content và tên Form do test chỉ định.
     *
     * @param  list<array{content: string, xobjects?: array<string, int|string>}>  $pages
     * @param  array<int, array{content: string, xobjects?: array<string, int|string>, dict?: string}>  $forms
     * @param  array<int, string>  $extra  object bổ sung tùy ý
     */
    private static function pdf(array $pages, array $forms = [], array $extra = []): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            9 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ] + $extra;

        $kids = [];
        foreach ($pages as $index => $page) {
            $pageId = 10 + 2 * $index;
            $contentId = $pageId + 1;
            $kids[] = "{$pageId} 0 R";
            $objects[$contentId] = DocumentFixtures::streamObject('', $page['content']);
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 9 0 R >>'
                .self::xobjectDict($page['xobjects'] ?? [])." >> /Contents {$contentId} 0 R >>";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';

        foreach ($forms as $id => $form) {
            $dict = $form['dict'] ?? '/Type /XObject /Subtype /Form /BBox [0 0 10 10]';
            $objects[$id] = DocumentFixtures::streamObject(
                $dict.' /Resources << /Font << /F1 9 0 R >>'.self::xobjectDict($form['xobjects'] ?? []).' >>',
                $form['content'],
            );
        }

        return DocumentFixtures::rawPdf($objects);
    }

    /** @param  array<string, int|string>  $names */
    private static function xobjectDict(array $names): string
    {
        if ($names === []) {
            return '';
        }

        $entries = '';
        foreach ($names as $name => $ref) {
            $entries .= " /{$name} ".(is_int($ref) ? "{$ref} 0 R" : $ref);
        }

        return " /XObject <<{$entries} >>";
    }

    /** Content có chữ $label, đệm khoảng trắng cho đủ $bytes byte. */
    private static function text(string $label, int $bytes = 0): string
    {
        return str_pad("BT /F1 12 Tf 10 10 Td ({$label}) Tj ET\n", $bytes, ' ');
    }

    private function extract(string $pdf): string
    {
        return (new PdfTextExtractor)->extract($this->fixtureFile('form.pdf', $pdf), 1_000_000)->text;
    }

    private function assertRejected(string $pdf, string $label = ''): void
    {
        try {
            $this->extract($pdf);
            $this->fail("{$label}: đáng lẽ phải từ chối");
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::PDF_TOO_COMPLEX, $exception->errorCode, $label);
            $this->assertStringNotContainsString('form.pdf', $exception->getMessage());
        }
    }

    // ---------- PDF hợp lệ ----------

    public function test_pdf_without_form_xobject_is_extracted(): void
    {
        $this->assertStringContainsString('Khong co Form', $this->extract(self::pdf([['content' => self::text('Khong co Form', 60 * 1024)]])));
    }

    public function test_form_in_resources_but_never_invoked_is_not_counted(): void
    {
        // smalot chỉ phân tích Form khi content gọi "Do"
        $pdf = self::pdf(
            [['content' => self::text('Trang'), 'xobjects' => ['Fa' => 100]]],
            [100 => ['content' => self::text('Form lon', 200 * 1024)]],
        );

        $this->assertStringContainsString('Trang', $this->extract($pdf));
    }

    public function test_image_xobject_invocation_is_not_counted(): void
    {
        $pdf = self::pdf(
            [['content' => "q /Im1 Do Q\n".self::text('Co anh'), 'xobjects' => ['Im1' => 100]]],
            [100 => ['content' => str_repeat("\x00", 100 * 1024), 'dict' => '/Type /XObject /Subtype /Image /Width 10 /Height 10 /BitsPerComponent 8 /ColorSpace /DeviceGray']],
        );

        $this->assertStringContainsString('Co anh', $this->extract($pdf));
    }

    // ---------- Một Form / nhiều Form ----------

    public function test_page_with_one_form_xobject(): void
    {
        $page = ['content' => "/Fa Do\n".self::text('Trang'), 'xobjects' => ['Fa' => 100]];

        $text = $this->extract(self::pdf([$page], [100 => ['content' => self::text('Noi dung Form', 40 * 1024)]]));
        $this->assertStringContainsString('Noi dung Form', $text);

        $this->assertRejected(self::pdf([$page], [100 => ['content' => self::text('Form qua lon', 70 * 1024)]]), 'mot-form');
    }

    public function test_page_with_many_form_xobjects_is_summed(): void
    {
        $page = ['content' => "/Fa Do /Fb Do /Fc Do\n".self::text('Trang'), 'xobjects' => ['Fa' => 100, 'Fb' => 101, 'Fc' => 102]];

        $small = [100 => ['content' => self::text('A', 15 * 1024)], 101 => ['content' => self::text('B', 15 * 1024)], 102 => ['content' => self::text('C', 15 * 1024)]];
        $text = $this->extract(self::pdf([$page], $small));
        foreach (['A', 'B', 'C'] as $label) {
            $this->assertStringContainsString($label, $text);
        }

        // Từng Form đều dưới giới hạn, tổng 75 KB thì vượt
        $large = [100 => ['content' => self::text('A', 25 * 1024)], 101 => ['content' => self::text('B', 25 * 1024)], 102 => ['content' => self::text('C', 25 * 1024)]];
        $this->assertRejected(self::pdf([$page], $large), 'nhieu-form');
    }

    public function test_repeated_invocation_of_same_form_is_counted_each_time(): void
    {
        // smalot phân tích lại Form ở MỖI lần gọi: 3 × 25 KB = 75 KB
        $forms = [100 => ['content' => self::text('Lap', 25 * 1024)]];

        $this->assertStringContainsString('Lap', $this->extract(self::pdf([['content' => "/Fa Do /Fa Do\n", 'xobjects' => ['Fa' => 100]]], $forms)));
        $this->assertRejected(self::pdf([['content' => "/Fa Do /Fa Do /Fa Do\n", 'xobjects' => ['Fa' => 100]]], $forms), 'goi-lap');
    }

    // ---------- Lồng nhau ----------

    public function test_nested_form_one_level_uses_the_forms_own_resources(): void
    {
        // Trang và Form đều có tên /Fa nhưng trỏ tới object khác nhau: Form lồng được tra theo Resources của Form
        $page = ['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100]];

        $ok = [100 => ['content' => "/Fa Do\n".self::text('Ngoai'), 'xobjects' => ['Fa' => 101]], 101 => ['content' => self::text('Ben trong', 30 * 1024)]];
        $text = $this->extract(self::pdf([$page], $ok));
        $this->assertStringContainsString('Ngoai', $text);
        $this->assertStringContainsString('Ben trong', $text);

        $tooLarge = [100 => ['content' => "/Fa Do\n".self::text('Ngoai'), 'xobjects' => ['Fa' => 101]], 101 => ['content' => self::text('Ben trong', 70 * 1024)]];
        $this->assertRejected(self::pdf([$page], $tooLarge), 'long-mot-cap');
    }

    public function test_nested_forms_multiple_levels_are_summed(): void
    {
        $chain = static function (int $levels, int $bytes): array {
            $forms = [];
            for ($level = 0; $level < $levels; $level++) {
                $id = 100 + $level;
                $isLast = $level === $levels - 1;
                $forms[$id] = [
                    'content' => ($isLast ? '' : "/Fx Do\n").self::text("Cap{$level}", $bytes),
                    'xobjects' => $isLast ? [] : ['Fx' => $id + 1],
                ];
            }

            return $forms;
        };
        $page = ['content' => "/Fx Do\n", 'xobjects' => ['Fx' => 100]];

        $text = $this->extract(self::pdf([$page], $chain(5, 10 * 1024)));
        $this->assertStringContainsString('Cap4', $text);

        // Mỗi cấp 15 KB (dưới giới hạn) nhưng 5 cấp cộng lại 75 KB
        $this->assertRejected(self::pdf([$page], $chain(5, 15 * 1024)), 'long-nhieu-cap');
    }

    public function test_nesting_amplification_is_rejected(): void
    {
        // Mỗi cấp gọi cấp dưới 10 lần: content nhỏ nhưng smalot phân tích 10^4 lần Form cuối
        $forms = [];
        for ($level = 0; $level < 4; $level++) {
            $id = 100 + $level;
            $forms[$id] = $level === 3
                ? ['content' => self::text('Day', 100)]
                : ['content' => str_repeat("/Fx Do\n", 10), 'xobjects' => ['Fx' => $id + 1]];
        }

        $this->assertRejected(self::pdf([['content' => "/Fx Do\n", 'xobjects' => ['Fx' => 100]]], $forms), 'khuech-dai');
    }

    public function test_nesting_depth_limit(): void
    {
        config(['documents.extraction.pdf_max_form_xobject_depth' => 4]);

        $chain = static function (int $levels): array {
            $forms = [];
            for ($level = 0; $level < $levels; $level++) {
                $id = 100 + $level;
                $isLast = $level === $levels - 1;
                $forms[$id] = ['content' => ($isLast ? self::text('Day') : "/Fx Do\n"), 'xobjects' => $isLast ? [] : ['Fx' => $id + 1]];
            }

            return $forms;
        };
        $page = ['content' => "/Fx Do\n", 'xobjects' => ['Fx' => 100]];

        $this->assertStringContainsString('Day', $this->extract(self::pdf([$page], $chain(4))));
        $this->assertRejected(self::pdf([$page], $chain(5)), 'qua-sau');
    }

    // ---------- Vòng lặp (smalot sẽ hết bộ nhớ nếu được gọi) ----------

    public function test_self_referencing_form_is_rejected_before_get_text(): void
    {
        $pdf = self::pdf(
            [['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100]]],
            [100 => ['content' => self::text('A').'/Fa Do', 'xobjects' => ['Fa' => 100]]],
        );

        $this->assertRejected($pdf, 'tu-tham-chieu');
    }

    public function test_mutually_referencing_forms_are_rejected_before_get_text(): void
    {
        $pdf = self::pdf(
            [['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100]]],
            [
                100 => ['content' => self::text('A').'/Fb Do', 'xobjects' => ['Fb' => 101]],
                101 => ['content' => self::text('B').'/Fc Do', 'xobjects' => ['Fc' => 102]],
                102 => ['content' => self::text('C').'/Fa Do', 'xobjects' => ['Fa' => 100]],
            ],
        );

        $this->assertRejected($pdf, 'vong-lap-3-form');
    }

    // ---------- Nhiều trang dùng chung Form ----------

    public function test_two_pages_sharing_one_form_are_measured_per_page(): void
    {
        // Mỗi trang 40 KB (dưới giới hạn); không cộng dồn giữa các trang
        $page = ['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100]];
        $text = $this->extract(self::pdf([$page, $page], [100 => ['content' => self::text('Dung chung', 40 * 1024)]]));

        $this->assertSame(2, substr_count($text, 'Dung chung'));
    }

    // ---------- Giá trị mặc định 2 MB ----------

    public function test_default_limit_counts_form_content(): void
    {
        config(['documents.extraction.pdf_max_page_content_bytes' => 2 * 1024 * 1024]);
        $page = ['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100]];

        // Form vượt 2 MB
        $this->assertRejected(self::pdf([$page], [100 => ['content' => self::text('Lon', 2 * 1024 * 1024 + 1)]]), 'form-qua-2mb');
    }

    public function test_direct_content_under_limit_but_total_with_forms_over_limit(): void
    {
        config(['documents.extraction.pdf_max_page_content_bytes' => 2 * 1024 * 1024]);

        // Content trực tiếp 1,5 MB (< 2 MB) + Form 600 KB
        $pdf = self::pdf(
            [['content' => "/Fa Do\n".self::text('Truc tiep', 1536 * 1024), 'xobjects' => ['Fa' => 100]]],
            [100 => ['content' => self::text('Form', 600 * 1024)]],
        );
        $this->assertRejected($pdf, 'tong-qua-2mb');

        // Form 30 KB nhưng được gọi 100 lần (3 MB)
        $pdf = self::pdf(
            [['content' => str_repeat("/Fa Do\n", 100), 'xobjects' => ['Fa' => 100]]],
            [100 => ['content' => self::text('Nho', 30 * 1024)]],
        );
        $this->assertRejected($pdf, 'goi-100-lan');
    }

    // ---------- Tham chiếu thiếu / sai ----------

    public function test_unknown_xobject_name_is_skipped_like_smalot(): void
    {
        // /Fz không có trong bảng: smalot bỏ qua lệnh Do; /Fa trỏ tới object thiếu nhưng không được gọi
        $text = $this->extract(self::pdf([[
            'content' => "/Fz Do\n".self::text('Van doc duoc'),
            'xobjects' => ['Fa' => 999],
        ]]));

        $this->assertStringContainsString('Van doc duoc', $text);
    }

    public function test_invoking_missing_object_fails_safely(): void
    {
        // smalot 2.13.1 ném TypeError trong getText() khi Do trỏ tới object không tồn tại → trang lỗi → file_corrupted.
        // Bộ đo không được sập hay tính sai: lỗi là lỗi đọc tệp, không phải pdf_too_complex.
        try {
            $this->extract(self::pdf([['content' => "/Fa Do\n".self::text('Trang'), 'xobjects' => ['Fa' => 999]]]));
            $this->fail('Đáng lẽ phải ném DocumentExtractionException');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::FILE_CORRUPTED, $exception->errorCode);
        }
    }

    public function test_page_object_used_as_xobject_is_rejected(): void
    {
        // smalot gọi Page::getText() cho XObject này và xóa recursionStack → không an toàn
        $this->assertRejected(self::pdf([['content' => "/P Do\n".self::text('Trang'), 'xobjects' => ['P' => 10]]]), 'page-lam-xobject');
    }

    public function test_unresolvable_name_is_charged_as_worst_case(): void
    {
        // Tên ngay trước Do không ở dạng đơn giản → không chắc smalot tra tên nào → tính theo Form lớn nhất của bảng
        $forms = [100 => ['content' => self::text('Nho')], 101 => ['content' => self::text('Lon', 40 * 1024)]];
        $xobjects = ['Fa' => 100, 'Fb' => 101];

        $this->assertStringContainsString('Nho', $this->extract(self::pdf([['content' => "/Fa Do /Fa Do\n", 'xobjects' => $xobjects]], $forms)));
        $this->assertRejected(self::pdf([['content' => "[1]/Fa Do [1]/Fa Do\n", 'xobjects' => $xobjects]], $forms), 'ten-khong-ro');
    }

    public function test_generic_xobject_without_form_subtype_is_counted_with_callers_resources(): void
    {
        // XObject không có /Type /XObject /Subtype /Form: smalot phân tích như PDFObject thường, tra tên bằng bảng
        // của nơi gọi → /Fb trong content của nó trỏ tới Form 101 của TRANG
        $page = ['content' => "/Fa Do\n", 'xobjects' => ['Fa' => 100, 'Fb' => 101]];
        $forms = [
            100 => ['content' => '/Fb Do', 'dict' => '/BBox [0 0 10 10]'],
            101 => ['content' => self::text('Form trang', 70 * 1024)],
        ];

        $this->assertRejected(self::pdf([$page], $forms), 'xobject-chung');
    }

    // ---------- Giới hạn số object được duyệt / số lệnh Do ----------

    public function test_distinct_xobjects_per_page_limit(): void
    {
        // Tính cả stream Contents của trang: 1 + 3 Form = 4 nút
        config(['documents.extraction.pdf_max_form_xobjects_per_page' => 4]);
        $forms = [];
        $names = [];
        foreach (range(0, 3) as $index) {
            $forms[100 + $index] = ['content' => self::text("F{$index}")];
            $names["F{$index}"] = 100 + $index;
        }

        $this->assertStringContainsString('F2', $this->extract(self::pdf([['content' => "/F0 Do /F1 Do /F2 Do\n", 'xobjects' => $names]], $forms)));
        $this->assertRejected(self::pdf([['content' => "/F0 Do /F1 Do /F2 Do /F3 Do\n", 'xobjects' => $names]], $forms), 'qua-nhieu-xobject');
    }

    public function test_invocations_per_page_limit(): void
    {
        config(['documents.extraction.pdf_max_xobject_invocations_per_page' => 100]);
        $forms = [100 => ['content' => '']];

        $this->assertStringContainsString('Du', $this->extract(self::pdf([['content' => str_repeat("/Fa Do\n", 100).self::text('Du'), 'xobjects' => ['Fa' => 100]]], $forms)));
        $this->assertRejected(self::pdf([['content' => str_repeat("/Fa Do\n", 101), 'xobjects' => ['Fa' => 100]]], $forms), 'qua-nhieu-do');

        // Lệnh Do tới ảnh hoặc tên không tồn tại: smalot bỏ qua → không tính
        $image = [101 => ['content' => "\x00", 'dict' => '/Type /XObject /Subtype /Image /Width 1 /Height 1 /BitsPerComponent 8 /ColorSpace /DeviceGray']];
        $content = str_repeat("/Im Do /Khong Do\n", 150).self::text('Anh');
        $this->assertStringContainsString('Anh', $this->extract(self::pdf([['content' => $content, 'xobjects' => ['Im' => 101]]], $image)));
    }

    public function test_default_form_limits(): void
    {
        $this->assertSame(12, config('documents.extraction.pdf_max_form_xobject_depth'));
        $this->assertSame(1000, config('documents.extraction.pdf_max_form_xobjects_per_page'));
        $this->assertSame(10000, config('documents.extraction.pdf_max_xobject_invocations_per_page'));
    }

    // ---------- Ngưỡng mặc định đã duyệt: đúng ngưỡng được phép, vượt 1 bị từ chối ----------

    public function test_default_depth_12_allowed_13_rejected(): void
    {
        $chain = static function (int $levels): array {
            $forms = [];
            for ($level = 0; $level < $levels; $level++) {
                $id = 100 + $level;
                $isLast = $level === $levels - 1;
                $forms[$id] = ['content' => $isLast ? self::text('Day') : "/Fx Do\n", 'xobjects' => $isLast ? [] : ['Fx' => $id + 1]];
            }

            return $forms;
        };
        $page = ['content' => "/Fx Do\n", 'xobjects' => ['Fx' => 100]];

        $this->assertStringContainsString('Day', $this->extract(self::pdf([$page], $chain(12))));
        $this->assertRejected(self::pdf([$page], $chain(13)), 'do-sau-13');
    }

    public function test_default_1000_nodes_allowed_1001_rejected(): void
    {
        // Nút = stream Contents của trang + mỗi XObject khác nhau được gọi
        $build = static function (int $forms): string {
            $objects = [];
            $names = [];
            for ($index = 0; $index < $forms; $index++) {
                $objects[100 + $index] = ['content' => ''];
                $names["F{$index}"] = 100 + $index;
            }
            $content = '';
            foreach (array_keys($names) as $name) {
                $content .= "/{$name} Do\n";
            }

            return self::pdf([['content' => $content.self::text('Du nut'), 'xobjects' => $names]], $objects);
        };

        $this->assertStringContainsString('Du nut', $this->extract($build(999)));
        $this->assertRejected($build(1000), 'nut-1001');
    }

    public function test_default_10000_invocations_allowed_10001_rejected(): void
    {
        // 10.000 lệnh "/Fa Do\n" = 70 KB content → dùng giới hạn content mặc định 2 MB
        config(['documents.extraction.pdf_max_page_content_bytes' => 2 * 1024 * 1024]);
        $forms = [100 => ['content' => '']];

        $this->assertStringContainsString('Du lenh', $this->extract(self::pdf([['content' => str_repeat("/Fa Do\n", 10_000).self::text('Du lenh'), 'xobjects' => ['Fa' => 100]]], $forms)));
        $this->assertRejected(self::pdf([['content' => str_repeat("/Fa Do\n", 10_001), 'xobjects' => ['Fa' => 100]]], $forms), 'lenh-10001');
    }
}
