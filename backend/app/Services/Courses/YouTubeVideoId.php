<?php

namespace App\Services\Courses;

use InvalidArgumentException;

/**
 * Nhận diện ID video YouTube từ URL do admin nhập và dựng URL chuẩn để lưu (P0.5 V-2; quyết định D1, D11).
 *
 * Chỉ phân tích chuỗi – không gọi YouTube hay dịch vụ ngoài. ID hợp lệ: đúng 11 ký tự [A-Za-z0-9_-].
 * Dạng được chấp nhận (chỉ HTTPS, không có thông tin đăng nhập, không có cổng, host trong danh sách cho phép):
 *  - https://www.youtube.com/watch?v=ID (cũng youtube.com, m.youtube.com; có thể kèm tham số khác như &t=, &list=)
 *  - https://youtu.be/ID (có thể kèm ?si=, ?t=)
 *  - https://www.youtube.com/embed/ID, https://www.youtube.com/shorts/ID (cũng youtube.com, m.youtube.com)
 * Mọi dạng khác (http, tên miền giả, đường dẫn thừa, ID sai độ dài/ký tự, nhiều tham số v, khoảng trắng/ký tự điều
 * khiển) → null. URL lưu trong database luôn ở dạng chuẩn https://www.youtube.com/watch?v={ID} (43 ký tự – khớp CHECK
 * chk_documents_video_url của migration V1).
 */
final class YouTubeVideoId
{
    public const CANONICAL_PREFIX = 'https://www.youtube.com/watch?v=';

    /** Độ dài tối đa của URL đầu vào (chặn chuỗi bất thường trước khi phân tích) */
    public const MAX_INPUT_LENGTH = 2048;

    private const ID_PATTERN = '/\A[A-Za-z0-9_-]{11}\z/';

    private const WATCH_HOSTS = ['www.youtube.com', 'youtube.com', 'm.youtube.com'];

    private const SHORT_HOST = 'youtu.be';

    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * ID video từ một URL YouTube được hỗ trợ; null nếu URL không thuộc các dạng ở trên.
     */
    public static function fromUrl(string $url): ?string
    {
        if ($url === '' || strlen($url) > self::MAX_INPUT_LENGTH || preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! isset($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';

        if ($host === self::SHORT_HOST) {
            return self::matchPath($path, '#\A/([^/]+)\z#');
        }
        if (! in_array($host, self::WATCH_HOSTS, true)) {
            return null;
        }
        if ($path === '/watch') {
            return self::idFromWatchQuery($query);
        }

        return self::matchPath($path, '#\A/(?:embed|shorts)/([^/]+)\z#');
    }

    public static function canonicalUrl(string $id): string
    {
        if (! self::isValidId($id)) {
            throw new InvalidArgumentException('ID video YouTube không hợp lệ.');
        }

        return self::CANONICAL_PREFIX.$id;
    }

    /**
     * ID từ URL đã lưu ở dạng chuẩn; null nếu URL không đúng dạng chuẩn (không suy đoán).
     */
    public static function fromCanonicalUrl(?string $url): ?string
    {
        if ($url === null || ! str_starts_with($url, self::CANONICAL_PREFIX)) {
            return null;
        }
        $id = substr($url, strlen(self::CANONICAL_PREFIX));

        return self::isValidId($id) ? $id : null;
    }

    private static function matchPath(string $path, string $pattern): ?string
    {
        if (preg_match($pattern, $path, $matches) !== 1) {
            return null;
        }

        return self::isValidId($matches[1]) ? $matches[1] : null;
    }

    /**
     * Đúng MỘT tham số `v` hợp lệ; tham số khác được bỏ qua.
     */
    private static function idFromWatchQuery(string $query): ?string
    {
        $values = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
            if ($name === 'v') {
                $values[] = $value;
            }
        }

        return count($values) === 1 && is_string($values[0]) && self::isValidId($values[0]) ? $values[0] : null;
    }
}
