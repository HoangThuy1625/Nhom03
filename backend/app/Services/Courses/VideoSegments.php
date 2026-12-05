<?php

namespace App\Services\Courses;

use InvalidArgumentException;

/**
 * Toán đoạn đã xem và hạn mức cộng giây cho nhịp báo video (P0.5c V-3B-1; thiết kế V-3A mục 4).
 *
 * Hàm thuần, tất định: không dùng container, database, request, đồng hồ hệ thống, cache hay filesystem – mọi thời
 * gian (elapsed) do nơi gọi tính từ đồng hồ máy chủ rồi truyền vào; không bao giờ dùng thời gian client gửi lên.
 *
 * Đoạn là cặp giây nguyên nửa mở [start, end) dạng `[int, int]`, 0 ≤ start ≤ end. Danh sách "chuẩn hóa" là danh sách
 * tăng dần, không chồng lấn, không liền kề, không có đoạn độ dài 0 (kết quả của merge()).
 *
 * Hạn mức (V-3A, đã duyệt): mỗi nhịp báo được cộng tối đa floor(min(elapsed, 30 s) × 2) + 2 giây (2× tốc độ phát,
 * dung sai 2 giây); tổng cả phiên không vượt floor(2 × thời gian phiên) + 2. Giây cộng luôn ≤ FLOOR(to) − FLOOR(from)
 * nên luôn thỏa CHECK `chk_video_watch_heartbeats_credited_span` của migration V1.
 */
final class VideoSegments
{
    public const HEARTBEAT_INTERVAL_SECONDS = 15;

    public const TOLERANCE_SECONDS = 2;

    public const MAX_PLAYBACK_RATE = 2;

    /** Phiên không có nhịp báo quá thời gian này thì hết hạn (xử lý ở V-3B-2, không dùng trong class này) */
    public const SESSION_EXPIRY_SECONDS = 45;

    /** Elapsed tối đa được tính cho một nhịp báo – thời gian nhàn rỗi dài hơn không được dồn thành hạn mức */
    public const MAX_ELAPSED_SECONDS = 30;

    /** Khớp MAX_DURATION_SECONDS của migration V1 và CHECK `reported_range` (MAX_POSITION_SECONDS) */
    public const MAX_DURATION_SECONDS = 14400;

    /** Giá trị result – trùng VideoWatchHeartbeat::RESULT_* (không tham chiếu model để class giữ thuần) */
    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_CLAMPED = 'clamped';

    public const RESULT_REJECTED = 'rejected';

    public const RESULT_KEEPALIVE = 'keepalive';

    public const REASON_NEGATIVE_SPAN = 'negative_span';

    /**
     * Sắp xếp theo start, gộp đoạn chồng lấn và liền kề, bỏ đoạn độ dài 0.
     *
     * @param  iterable<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    public static function merge(iterable $segments): array
    {
        $valid = [];
        foreach ($segments as $segment) {
            [$start, $end] = self::assertSegment($segment);
            if ($end > $start) {
                $valid[] = [$start, $end];
            }
        }
        usort($valid, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $merged = [];
        foreach ($valid as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * Phần của $range chưa nằm trong hợp các đoạn $watched (tăng dần, chuẩn hóa).
     *
     * @param  array{0: int, 1: int}  $range
     * @param  iterable<array{0: int, 1: int}>  $watched
     * @return list<array{0: int, 1: int}>
     */
    public static function subtract(array $range, iterable $watched): array
    {
        [$start, $end] = self::assertSegment($range);
        if ($end <= $start) {
            return [];
        }

        $result = [];
        $cursor = $start;
        foreach (self::merge($watched) as [$a, $b]) {
            if ($b <= $cursor) {
                continue;
            }
            if ($a >= $end) {
                break;
            }
            if ($a > $cursor) {
                $result[] = [$cursor, $a];
            }
            $cursor = max($cursor, $b);
            if ($cursor >= $end) {
                break;
            }
        }
        if ($cursor < $end) {
            $result[] = [$cursor, $end];
        }

        return $result;
    }

    /**
     * Lấy tối đa $limit giây từ đầu danh sách (sau khi chuẩn hóa); có thể cắt một phần đoạn cuối. $limit ≤ 0 → rỗng.
     *
     * @param  iterable<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    public static function takeFromStart(iterable $segments, int $limit): array
    {
        $taken = [];
        $remaining = $limit;
        foreach (self::merge($segments) as [$start, $end]) {
            if ($remaining <= 0) {
                break;
            }
            $length = min($end - $start, $remaining);
            $taken[] = [$start, $start + $length];
            $remaining -= $length;
        }

        return $taken;
    }

    /**
     * Tổng độ dài hợp các đoạn – phần chồng lấn chỉ đếm một lần.
     *
     * @param  iterable<array{0: int, 1: int}>  $segments
     */
    public static function totalSeconds(iterable $segments): int
    {
        $total = 0;
        foreach (self::merge($segments) as [$start, $end]) {
            $total += $end - $start;
        }

        return $total;
    }

    /**
     * Hạn mức của một nhịp báo: floor(min(max(elapsedMs, 0) / 1000, 30) × 2) + 2 (tính bằng số nguyên, không sai số).
     */
    public static function heartbeatAllowance(int $elapsedMs): int
    {
        $ms = min(max($elapsedMs, 0), self::MAX_ELAPSED_SECONDS * 1000);

        return intdiv($ms * self::MAX_PLAYBACK_RATE, 1000) + self::TOLERANCE_SECONDS;
    }

    /**
     * Hạn mức còn lại của cả phiên: max(0, floor(2 × max(sessionElapsed, 0)) + 2 − đã cộng).
     */
    public static function sessionAllowance(int $sessionElapsedMs, int $sessionCreditedSeconds): int
    {
        if ($sessionCreditedSeconds < 0) {
            throw new InvalidArgumentException('Số giây đã cộng của phiên không được âm.');
        }
        $totalAllowed = intdiv(max($sessionElapsedMs, 0) * self::MAX_PLAYBACK_RATE, 1000) + self::TOLERANCE_SECONDS;

        return max(0, $totalAllowed - $sessionCreditedSeconds);
    }

    /**
     * Tính số giây được cộng cho một nhịp báo.
     *
     *  1. from và to đều null → keepalive, cộng 0. Chỉ một trong hai null → InvalidArgumentException (không suy đoán).
     *  2. to < from → rejected (`negative_span`), cộng 0.
     *  3. Kẹp vị trí vào [0, duration] rồi lấy giây nguyên s = floor(from'), e = floor(to'); e ≤ s → không có gì mới.
     *  4. Phần mới = [s, e) trừ các đoạn đã xem; lấy từ đầu, không vượt min(hạn mức nhịp báo, hạn mức còn lại của phiên).
     *  5. accepted nếu cộng hết phần mới (kể cả khi không có phần mới), clamped nếu bị cắt; rejected_seconds = phần
     *     mới không được cộng. Không bao giờ cộng lại đoạn đã xem, không âm, không vượt duration.
     *
     * @param  iterable<array{0: int, 1: int}>  $watchedSegments  đoạn đã xem trước nhịp báo này
     * @param  int  $elapsedMs  thời gian máy chủ kể từ mốc trước (nhịp báo trước hoặc lúc mở phiên)
     * @param  int  $sessionElapsedMs  thời gian máy chủ kể từ lúc mở phiên
     * @param  int  $sessionCreditedSeconds  số giây phiên đã được cộng trước nhịp báo này
     * @return array{
     *     result: string,
     *     reject_reason: string|null,
     *     credited_seconds: int,
     *     credited_segments: list<array{0: int, 1: int}>,
     *     novel_seconds: int,
     *     rejected_seconds: int,
     *     allowance_seconds: int,
     *     watched_segments: list<array{0: int, 1: int}>,
     * }
     */
    public static function calculateCredit(
        iterable $watchedSegments,
        int|float|null $from,
        int|float|null $to,
        int $durationSeconds,
        int $elapsedMs,
        int $sessionElapsedMs,
        int $sessionCreditedSeconds,
    ): array {
        if ($durationSeconds < 1 || $durationSeconds > self::MAX_DURATION_SECONDS) {
            throw new InvalidArgumentException('Thời lượng video phải trong khoảng 1–'.self::MAX_DURATION_SECONDS.' giây.');
        }
        $watched = self::merge($watchedSegments);
        $allowance = min(
            self::heartbeatAllowance($elapsedMs),
            self::sessionAllowance($sessionElapsedMs, $sessionCreditedSeconds),
        );

        if ($from === null && $to === null) {
            return self::outcome(self::RESULT_KEEPALIVE, null, [], 0, $allowance, $watched);
        }
        if ($from === null || $to === null) {
            throw new InvalidArgumentException('from và to phải cùng có giá trị hoặc cùng null.');
        }
        if (! is_finite((float) $from) || ! is_finite((float) $to)) {
            throw new InvalidArgumentException('Vị trí phát phải là số hữu hạn.');
        }
        if ($to < $from) {
            return self::outcome(self::RESULT_REJECTED, self::REASON_NEGATIVE_SPAN, [], 0, $allowance, $watched);
        }

        $start = self::toSecond($from, $durationSeconds);
        $end = self::toSecond($to, $durationSeconds);
        $novel = self::subtract([$start, max($start, $end)], $watched);
        $novelSeconds = self::totalSeconds($novel);
        $credited = self::takeFromStart($novel, $allowance);
        $creditedSeconds = self::totalSeconds($credited);

        return self::outcome(
            $creditedSeconds < $novelSeconds ? self::RESULT_CLAMPED : self::RESULT_ACCEPTED,
            null,
            $credited,
            $novelSeconds,
            $allowance,
            self::merge([...$watched, ...$credited]),
        );
    }

    /**
     * Giây nguyên của vị trí sau khi kẹp vào [0, duration]: floor(min(max(x, 0), duration)).
     */
    private static function toSecond(int|float $position, int $durationSeconds): int
    {
        return (int) floor(min(max((float) $position, 0.0), (float) $durationSeconds));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $credited
     * @param  list<array{0: int, 1: int}>  $watched
     */
    private static function outcome(
        string $result,
        ?string $reason,
        array $credited,
        int $novelSeconds,
        int $allowance,
        array $watched,
    ): array {
        $creditedSeconds = self::totalSeconds($credited);

        return [
            'result' => $result,
            'reject_reason' => $reason,
            'credited_seconds' => $creditedSeconds,
            'credited_segments' => $credited,
            'novel_seconds' => $novelSeconds,
            'rejected_seconds' => $novelSeconds - $creditedSeconds,
            'allowance_seconds' => $allowance,
            'watched_segments' => $watched,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function assertSegment(mixed $segment): array
    {
        if (! is_array($segment) || count($segment) !== 2 || ! array_key_exists(0, $segment) || ! array_key_exists(1, $segment)
            || ! is_int($segment[0]) || ! is_int($segment[1])) {
            throw new InvalidArgumentException('Đoạn phải có dạng [start, end] gồm hai số nguyên.');
        }
        if ($segment[0] < 0 || $segment[1] < $segment[0]) {
            throw new InvalidArgumentException('Đoạn phải thỏa 0 ≤ start ≤ end.');
        }

        return [$segment[0], $segment[1]];
    }
}
