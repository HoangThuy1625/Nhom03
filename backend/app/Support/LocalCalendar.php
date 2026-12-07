<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Lịch theo giờ Việt Nam cho dữ liệu học tập hiển thị theo ngày (thống kê 7 ngày, hạn mục tiêu). Ứng dụng và database
 * lưu UTC (config app.timezone) – chỉ quy đổi khi cần xác định "ngày" của người học.
 */
final class LocalCalendar
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Ngày (Y-m-d) theo giờ Việt Nam của một thời điểm lưu ở UTC.
     */
    public static function dateOf(DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->toDateString();
    }
}
