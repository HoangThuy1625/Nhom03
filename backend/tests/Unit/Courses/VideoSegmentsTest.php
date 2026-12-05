<?php

namespace Tests\Unit\Courses;

use App\Models\VideoWatchHeartbeat;
use App\Services\Courses\VideoSegments;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * P0.5c V-3B-1 – toán đoạn đã xem và hạn mức cộng giây (hàm thuần, không database, không đồng hồ hệ thống).
 */
class VideoSegmentsTest extends TestCase
{
    private const DURATION = 600;

    /** Phiên đủ dài để trần tổng phiên không ảnh hưởng (floor(2 × 3600) + 2 = 7202) */
    private const LONG_SESSION_MS = 3_600_000;

    /**
     * @param  list<array{0: int, 1: int}>  $watched
     */
    private function credit(
        array $watched,
        int|float|null $from,
        int|float|null $to,
        int $elapsedMs = 15_000,
        int $sessionElapsedMs = self::LONG_SESSION_MS,
        int $sessionCredited = 0,
        int $duration = self::DURATION,
    ): array {
        return VideoSegments::calculateCredit($watched, $from, $to, $duration, $elapsedMs, $sessionElapsedMs, $sessionCredited);
    }

    // ---------------------------------------------------------------- merge

    public static function mergeCases(): array
    {
        return [
            'rỗng' => [[], []],
            'một đoạn' => [[[3, 9]], [[3, 9]]],
            'rời nhau' => [[[0, 5], [10, 15]], [[0, 5], [10, 15]]],
            'chồng lấn' => [[[0, 10], [5, 20]], [[0, 20]]],
            'trùng nhau' => [[[4, 8], [4, 8]], [[4, 8]]],
            'chứa nhau' => [[[0, 100], [10, 20]], [[0, 100]]],
            'liền kề' => [[[0, 10], [10, 20]], [[0, 20]]],
            'chưa sắp xếp' => [[[50, 60], [0, 5], [20, 30], [4, 10]], [[0, 10], [20, 30], [50, 60]]],
            'bỏ đoạn độ dài 0' => [[[5, 5], [7, 7], [1, 2]], [[1, 2]]],
            'chỉ đoạn độ dài 0' => [[[5, 5]], []],
            'chuỗi gộp nhiều bước' => [[[0, 2], [2, 4], [3, 9], [9, 10], [12, 13]], [[0, 10], [12, 13]]],
        ];
    }

    #[DataProvider('mergeCases')]
    public function test_merge(array $input, array $expected): void
    {
        $this->assertSame($expected, VideoSegments::merge($input));
    }

    public static function invalidSegments(): array
    {
        return [
            'end < start' => [[[5, 3]]],
            'start âm' => [[[-1, 2]]],
            'số thực' => [[[1.5, 3]]],
            'chuỗi số' => [[[0, '5']]],
            'thiếu phần tử' => [[[1]]],
            'thừa phần tử' => [[[1, 2, 3]]],
            'khóa không phải 0/1' => [[['start' => 1, 'end' => 2]]],
            'không phải mảng' => [['a']],
            'null' => [[null]],
        ];
    }

    #[DataProvider('invalidSegments')]
    public function test_merge_rejects_malformed_segments(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        VideoSegments::merge($input);
    }

    // ---------------------------------------------------------------- subtract

    public static function subtractCases(): array
    {
        return [
            'chưa xem gì' => [[10, 40], [], [[10, 40]]],
            'đã xem toàn bộ' => [[10, 40], [[0, 50]], []],
            'đã xem đúng bằng đoạn' => [[10, 40], [[10, 40]], []],
            'đã xem phần đầu' => [[10, 40], [[0, 25]], [[25, 40]]],
            'đã xem phần cuối' => [[10, 40], [[30, 60]], [[10, 30]]],
            'ví dụ đề bài – nhiều đoạn' => [[10, 40], [[0, 15], [20, 25]], [[15, 20], [25, 40]]],
            'đoạn đã xem chồng lấn nhau' => [[10, 40], [[12, 18], [15, 22], [30, 35], [34, 36]], [[10, 12], [22, 30], [36, 40]]],
            'đã xem nằm ngoài đoạn' => [[10, 40], [[0, 10], [40, 50]], [[10, 40]]],
            'đã xem chưa sắp xếp' => [[0, 30], [[20, 25], [5, 10]], [[0, 5], [10, 20], [25, 30]]],
            'đầu vào rỗng' => [[10, 10], [[0, 5]], []],
        ];
    }

    #[DataProvider('subtractCases')]
    public function test_subtract(array $range, array $watched, array $expected): void
    {
        $this->assertSame($expected, VideoSegments::subtract($range, $watched));
    }

    public function test_subtract_rejects_malformed_range(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VideoSegments::subtract([40, 10], []);
    }

    // ---------------------------------------------------------------- takeFromStart

    public static function takeCases(): array
    {
        $segments = [[0, 10], [20, 30]];

        return [
            'N = 0' => [$segments, 0, []],
            'N âm' => [$segments, -5, []],
            'N nhỏ hơn tổng, gọn trong đoạn đầu' => [$segments, 10, [[0, 10]]],
            'cắt giữa một đoạn' => [$segments, 15, [[0, 10], [20, 25]]],
            'cắt giữa đoạn đầu' => [$segments, 4, [[0, 4]]],
            'N đúng bằng tổng' => [$segments, 20, [[0, 10], [20, 30]]],
            'N lớn hơn tổng' => [$segments, 999, [[0, 10], [20, 30]]],
            'danh sách rỗng' => [[], 10, []],
            'đầu vào chưa sắp xếp' => [[[20, 30], [0, 10]], 12, [[0, 10], [20, 22]]],
        ];
    }

    #[DataProvider('takeCases')]
    public function test_take_from_start(array $segments, int $limit, array $expected): void
    {
        $taken = VideoSegments::takeFromStart($segments, $limit);

        $this->assertSame($expected, $taken);
        $this->assertLessThanOrEqual(max($limit, 0), VideoSegments::totalSeconds($taken));
    }

    // ---------------------------------------------------------------- totalSeconds

    public static function totalCases(): array
    {
        return [
            'rỗng' => [[], 0],
            'đoạn đơn' => [[[5, 20]], 15],
            'nhiều đoạn rời nhau' => [[[0, 10], [20, 25], [100, 101]], 16],
            'chồng lấn không đếm trùng' => [[[0, 10], [5, 15], [5, 15]], 15],
            'chứa nhau' => [[[0, 100], [10, 20]], 100],
        ];
    }

    #[DataProvider('totalCases')]
    public function test_total_seconds(array $segments, int $expected): void
    {
        $this->assertSame($expected, VideoSegments::totalSeconds($segments));
    }

    // ---------------------------------------------------------------- hạn mức

    public static function heartbeatAllowanceCases(): array
    {
        return [
            'elapsed 0 → chỉ dung sai' => [0, 2],
            'elapsed âm coi như 0' => [-5_000, 2],
            '15 s' => [15_000, 32],
            '15,499 s làm tròn xuống' => [15_499, 32],
            '15,5 s' => [15_500, 33],
            'đúng 30 s' => [30_000, 62],
            'vượt 30 s bị chặn' => [120_000, 62],
            'rất lớn không tràn số' => [PHP_INT_MAX, 62],
        ];
    }

    #[DataProvider('heartbeatAllowanceCases')]
    public function test_heartbeat_allowance(int $elapsedMs, int $expected): void
    {
        $this->assertSame($expected, VideoSegments::heartbeatAllowance($elapsedMs));
    }

    public static function sessionAllowanceCases(): array
    {
        return [
            'mới mở phiên' => [0, 0, 2],
            'elapsed âm coi như 0' => [-10_000, 0, 2],
            'còn hạn mức' => [10_000, 5, 17],
            'vừa hết hạn mức' => [10_000, 22, 0],
            'đã cộng vượt trần → 0, không âm' => [10_000, 100, 0],
            'làm tròn xuống' => [10_400, 0, 22],
        ];
    }

    #[DataProvider('sessionAllowanceCases')]
    public function test_session_allowance(int $sessionElapsedMs, int $credited, int $expected): void
    {
        $this->assertSame($expected, VideoSegments::sessionAllowance($sessionElapsedMs, $credited));
    }

    public function test_session_allowance_rejects_negative_credited(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VideoSegments::sessionAllowance(10_000, -1);
    }

    // ---------------------------------------------------------------- calculateCredit

    public function test_normal_viewing(): void
    {
        $out = $this->credit([], 0, 15.4);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertNull($out['reject_reason']);
        $this->assertSame(15, $out['credited_seconds']);
        $this->assertSame([[0, 15]], $out['credited_segments']);
        $this->assertSame(15, $out['novel_seconds']);
        $this->assertSame(0, $out['rejected_seconds']);
        $this->assertSame(32, $out['allowance_seconds']);
        $this->assertSame([[0, 15]], $out['watched_segments']);
    }

    public function test_continued_viewing_merges_adjacent_segment(): void
    {
        $out = $this->credit([[0, 15]], 15.4, 30.7);

        $this->assertSame(15, $out['credited_seconds']);
        $this->assertSame([[15, 30]], $out['credited_segments']);
        $this->assertSame([[0, 30]], $out['watched_segments']);
    }

    public function test_rewatching_old_part_credits_nothing(): void
    {
        $out = $this->credit([[0, 30]], 10, 25);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertSame(0, $out['credited_seconds']);
        $this->assertSame(0, $out['novel_seconds']);
        $this->assertSame(0, $out['rejected_seconds']);
        $this->assertSame([[0, 30]], $out['watched_segments']);
    }

    public function test_seeking_forward_to_new_part(): void
    {
        $out = $this->credit([[0, 30]], 300, 315);

        $this->assertSame(15, $out['credited_seconds']);
        $this->assertSame([[300, 315]], $out['credited_segments']);
        $this->assertSame([[0, 30], [300, 315]], $out['watched_segments']);
    }

    public function test_partial_overlap_credits_only_new_part(): void
    {
        $out = $this->credit([[0, 30]], 20, 45);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertSame(15, $out['credited_seconds']);
        $this->assertSame([[30, 45]], $out['credited_segments']);
        $this->assertSame([[0, 45]], $out['watched_segments']);
    }

    public function test_keepalive(): void
    {
        $out = $this->credit([[0, 30]], null, null);

        $this->assertSame(VideoSegments::RESULT_KEEPALIVE, $out['result']);
        $this->assertNull($out['reject_reason']);
        $this->assertSame(0, $out['credited_seconds']);
        $this->assertSame([], $out['credited_segments']);
        $this->assertSame(0, $out['rejected_seconds']);
        $this->assertSame([[0, 30]], $out['watched_segments']);
    }

    public static function invalidPositions(): array
    {
        return [
            'chỉ có from' => [10, null],
            'chỉ có to' => [null, 10],
            'from NaN' => [NAN, 10],
            'to vô cực' => [0, INF],
        ];
    }

    #[DataProvider('invalidPositions')]
    public function test_invalid_positions_throw(int|float|null $from, int|float|null $to): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->credit([], $from, $to);
    }

    public static function invalidDurations(): array
    {
        return ['0' => [0], 'âm' => [-1], 'vượt 14.400' => [14_401]];
    }

    #[DataProvider('invalidDurations')]
    public function test_invalid_duration_throws(int $duration): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->credit([], 0, 10, duration: $duration);
    }

    public function test_negative_span_is_rejected(): void
    {
        $out = $this->credit([[0, 10]], 30, 20);

        $this->assertSame(VideoSegments::RESULT_REJECTED, $out['result']);
        $this->assertSame(VideoSegments::REASON_NEGATIVE_SPAN, $out['reject_reason']);
        $this->assertSame(0, $out['credited_seconds']);
        $this->assertSame(0, $out['rejected_seconds']);
        $this->assertSame([[0, 10]], $out['watched_segments']);
    }

    public static function shortSpans(): array
    {
        return [
            'qua mốc giây' => [14.9, 15.1, 1, [[14, 15]]],
            'trong cùng một giây' => [15.1, 15.9, 0, []],
            'from = to' => [10, 10, 0, []],
        ];
    }

    #[DataProvider('shortSpans')]
    public function test_very_short_span(float|int $from, float|int $to, int $expected, array $segments): void
    {
        $out = $this->credit([], $from, $to);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertSame($expected, $out['credited_seconds']);
        $this->assertSame($segments, $out['credited_segments']);
    }

    public function test_positions_beyond_duration_are_clamped(): void
    {
        $out = $this->credit([], 590, 612);
        $this->assertSame([[590, 600]], $out['credited_segments']);
        $this->assertSame(10, $out['credited_seconds']);

        $beyond = $this->credit([], 605, 610);
        $this->assertSame(0, $beyond['credited_seconds']);
        $this->assertSame([], $beyond['watched_segments']);
    }

    public function test_negative_positions_are_clamped_to_zero(): void
    {
        $out = $this->credit([], -3.5, 5);

        $this->assertSame([[0, 5]], $out['credited_segments']);
    }

    public function test_negative_elapsed_only_allows_tolerance(): void
    {
        $out = $this->credit([], 0, 15, elapsedMs: -5_000);

        $this->assertSame(VideoSegments::RESULT_CLAMPED, $out['result']);
        $this->assertSame(2, $out['allowance_seconds']);
        $this->assertSame([[0, 2]], $out['credited_segments']);
        $this->assertSame(13, $out['rejected_seconds']);
    }

    public function test_elapsed_over_30_seconds_is_capped(): void
    {
        $out = $this->credit([], 0, 100, elapsedMs: 120_000);

        $this->assertSame(VideoSegments::RESULT_CLAMPED, $out['result']);
        $this->assertSame(62, $out['credited_seconds']);
        $this->assertSame([[0, 62]], $out['credited_segments']);
        $this->assertSame(38, $out['rejected_seconds']);
    }

    public function test_tolerance_boundary(): void
    {
        // 15 s × 2 + 2 = 32 giây: đúng 32 giây mới → cộng hết; 33 giây → cắt 1 giây
        $exact = $this->credit([], 0, 32);
        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $exact['result']);
        $this->assertSame(32, $exact['credited_seconds']);

        $over = $this->credit([], 0, 33);
        $this->assertSame(VideoSegments::RESULT_CLAMPED, $over['result']);
        $this->assertSame(32, $over['credited_seconds']);
        $this->assertSame(1, $over['rejected_seconds']);
    }

    public function test_reaching_session_cap_exactly(): void
    {
        // Phiên 20 s → trần 42; đã cộng 10 → còn 32 = hạn mức nhịp báo
        $out = $this->credit([[100, 110]], 0, 32, sessionElapsedMs: 20_000, sessionCredited: 10);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertSame(32, $out['allowance_seconds']);
        $this->assertSame(32, $out['credited_seconds']);
    }

    public function test_exceeding_session_cap_is_clamped(): void
    {
        // Phiên 20 s → trần 42; đã cộng 30 → chỉ còn 12 dù hạn mức nhịp báo là 32
        $out = $this->credit([], 0, 15, sessionElapsedMs: 20_000, sessionCredited: 30);

        $this->assertSame(VideoSegments::RESULT_CLAMPED, $out['result']);
        $this->assertSame(12, $out['allowance_seconds']);
        $this->assertSame([[0, 12]], $out['credited_segments']);
        $this->assertSame(3, $out['rejected_seconds']);
    }

    public function test_zero_allowance_credits_nothing(): void
    {
        foreach ([2, 50] as $alreadyCredited) {
            $out = $this->credit([], 0, 15, sessionElapsedMs: 0, sessionCredited: $alreadyCredited);

            $this->assertSame(VideoSegments::RESULT_CLAMPED, $out['result']);
            $this->assertSame(0, $out['allowance_seconds'], 'Hạn mức không bao giờ âm');
            $this->assertSame(0, $out['credited_seconds']);
            $this->assertSame([], $out['credited_segments']);
            $this->assertSame(15, $out['rejected_seconds']);
        }
    }

    public function test_zero_allowance_without_novel_part_is_accepted(): void
    {
        $out = $this->credit([[0, 30]], 5, 20, sessionElapsedMs: 0, sessionCredited: 50);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $out['result']);
        $this->assertSame(0, $out['credited_seconds']);
        $this->assertSame(0, $out['rejected_seconds']);
    }

    public function test_scenario_from_design_audit(): void
    {
        // V-3A mục 4: xem 2 nhịp → xem lại → tua → client khai 30→600 sau 15 s
        $watched = [];
        $credited = 0;
        $steps = [
            [0, 15.4, 15_200, 15, VideoSegments::RESULT_ACCEPTED],
            [15.4, 30.7, 15_100, 15, VideoSegments::RESULT_ACCEPTED],
            [10, 25, 15_000, 0, VideoSegments::RESULT_ACCEPTED],
            [300, 315, 15_000, 15, VideoSegments::RESULT_ACCEPTED],
            [30, 600, 15_000, 32, VideoSegments::RESULT_CLAMPED],
        ];
        $sessionMs = 0;
        foreach ($steps as [$from, $to, $elapsed, $expected, $result]) {
            $sessionMs += $elapsed;
            $out = $this->credit($watched, $from, $to, $elapsed, $sessionMs, $credited);
            $this->assertSame($expected, $out['credited_seconds']);
            $this->assertSame($result, $out['result']);
            $watched = $out['watched_segments'];
            $credited += $out['credited_seconds'];
        }

        $this->assertSame([[0, 62], [300, 315]], $watched);
        $this->assertSame(77, $credited);
        $this->assertSame(523, $out['rejected_seconds']);
    }

    public function test_watched_segments_are_never_credited_twice(): void
    {
        $first = $this->credit([], 0, 30);
        $again = $this->credit($first['watched_segments'], 0, 30);

        $this->assertSame(30, $first['credited_seconds']);
        $this->assertSame(0, $again['credited_seconds']);
    }

    /**
     * Bất biến trên dữ liệu giả ngẫu nhiên tất định (seed cố định, không phụ thuộc thứ tự chạy test).
     */
    public function test_invariants_hold_for_generated_inputs(): void
    {
        $seed = 20261203;
        $next = function (int $max) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;

            return $seed % ($max + 1);
        };

        for ($i = 0; $i < 3000; $i++) {
            $duration = 1 + $next(899);
            $watched = [];
            for ($k = $next(4); $k > 0; $k--) {
                $a = $next($duration);
                $watched[] = [$a, min($duration, $a + $next(60))];
            }
            $from = ($next(($duration + 40) * 1000) - 20_000) / 1000;
            $to = ($next(($duration + 40) * 1000) - 20_000) / 1000;
            $elapsedMs = $next(70_000) - 5_000;
            $sessionMs = $next(200_000) - 5_000;
            $sessionCredited = $next(300);

            $out = VideoSegments::calculateCredit($watched, $from, $to, $duration, $elapsedMs, $sessionMs, $sessionCredited);
            $context = json_encode(compact('duration', 'watched', 'from', 'to', 'elapsedMs', 'sessionMs', 'sessionCredited'));
            $credit = $out['credited_seconds'];

            $this->assertGreaterThanOrEqual(0, $credit, $context);
            $this->assertGreaterThanOrEqual(0, $out['allowance_seconds'], $context);
            $this->assertLessThanOrEqual($out['allowance_seconds'], $credit, $context);
            $this->assertLessThanOrEqual(VideoSegments::heartbeatAllowance($elapsedMs), $credit, $context);
            $this->assertSame($out['novel_seconds'] - $credit, $out['rejected_seconds'], $context);
            $this->assertGreaterThanOrEqual(0, $out['rejected_seconds'], $context);
            $this->assertSame($credit, VideoSegments::totalSeconds($out['credited_segments']), $context);

            if ($to < $from) {
                $this->assertSame(VideoSegments::RESULT_REJECTED, $out['result'], $context);
                $this->assertSame(0, $credit, $context);

                continue;
            }
            // CHECK chk_video_watch_heartbeats_credited_span: credited ≤ FLOOR(to) − FLOOR(from)
            $this->assertLessThanOrEqual(max(0, (int) floor($to) - (int) floor($from)), $credit, $context);
            $this->assertSame(
                $credit < $out['novel_seconds'] ? VideoSegments::RESULT_CLAMPED : VideoSegments::RESULT_ACCEPTED,
                $out['result'],
                $context,
            );
            // Đoạn được cộng nằm trong [0, duration] và không giao với phần đã xem
            foreach ($out['credited_segments'] as [$s, $e]) {
                $this->assertGreaterThanOrEqual(0, $s, $context);
                $this->assertLessThanOrEqual($duration, $e, $context);
            }
            $this->assertSame(
                VideoSegments::totalSeconds($watched) + $credit,
                VideoSegments::totalSeconds($out['watched_segments']),
                $context,
            );
            $this->assertSame(VideoSegments::merge($out['watched_segments']), $out['watched_segments'], $context);
        }
    }

    public function test_result_values_match_heartbeat_model(): void
    {
        $this->assertSame(VideoWatchHeartbeat::RESULT_ACCEPTED, VideoSegments::RESULT_ACCEPTED);
        $this->assertSame(VideoWatchHeartbeat::RESULT_CLAMPED, VideoSegments::RESULT_CLAMPED);
        $this->assertSame(VideoWatchHeartbeat::RESULT_REJECTED, VideoSegments::RESULT_REJECTED);
        $this->assertSame(VideoWatchHeartbeat::RESULT_KEEPALIVE, VideoSegments::RESULT_KEEPALIVE);
        $this->assertLessThanOrEqual(50, strlen(VideoSegments::REASON_NEGATIVE_SPAN), 'reject_reason là varchar(50)');
    }
}
