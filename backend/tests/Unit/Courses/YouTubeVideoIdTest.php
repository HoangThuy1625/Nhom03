<?php

namespace Tests\Unit\Courses;

use App\Services\Courses\YouTubeVideoId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * P0.5 V-2 – nhận diện ID video YouTube từ URL do admin nhập (hàm thuần, không gọi mạng).
 */
class YouTubeVideoIdTest extends TestCase
{
    private const ID = 'dQw4w9WgXcQ';

    /**
     * @return array<string, array{string, string}>
     */
    public static function supportedUrls(): array
    {
        return [
            'watch www' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', self::ID],
            'watch không www' => ['https://youtube.com/watch?v=dQw4w9WgXcQ', self::ID],
            'watch mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', self::ID],
            'watch kèm tham số trước/sau' => ['https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=42s&list=PL123', self::ID],
            'watch kèm fragment' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ#t=10', self::ID],
            'host viết hoa' => ['https://WWW.YouTube.COM/watch?v=dQw4w9WgXcQ', self::ID],
            'scheme viết hoa' => ['HTTPS://www.youtube.com/watch?v=dQw4w9WgXcQ', self::ID],
            'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ', self::ID],
            'youtu.be kèm si, t' => ['https://youtu.be/dQw4w9WgXcQ?si=abc123&t=5', self::ID],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ', self::ID],
            'embed kèm tham số' => ['https://www.youtube.com/embed/dQw4w9WgXcQ?start=30', self::ID],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', self::ID],
            'shorts mobile' => ['https://m.youtube.com/shorts/dQw4w9WgXcQ', self::ID],
            'ID có _ và -' => ['https://www.youtube.com/watch?v=a_b-C_d-E_f', 'a_b-C_d-E_f'],
        ];
    }

    #[DataProvider('supportedUrls')]
    public function test_extracts_id_from_supported_urls(string $url, string $expected): void
    {
        $this->assertSame($expected, YouTubeVideoId::fromUrl($url));
        $this->assertSame('https://www.youtube.com/watch?v='.$expected, YouTubeVideoId::canonicalUrl(YouTubeVideoId::fromUrl($url)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedUrls(): array
    {
        return [
            'rỗng' => [''],
            'chỉ ID' => ['dQw4w9WgXcQ'],
            'không scheme' => ['www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'không scheme youtu.be' => ['youtu.be/dQw4w9WgXcQ'],
            'http' => ['http://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'ftp' => ['ftp://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'javascript' => ['javascript:alert(1)//www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'giao thức tương đối' => ['//www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'thông tin đăng nhập' => ['https://user:pass@www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'host giả qua @' => ['https://www.youtube.com@evil.example/watch?v=dQw4w9WgXcQ'],
            'cổng' => ['https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ'],
            'tên miền giả hậu tố' => ['https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'tên miền giả tiền tố' => ['https://evilyoutube.com/watch?v=dQw4w9WgXcQ'],
            'tên miền con lạ' => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ'],
            'youtu.be giả' => ['https://youtu.be.evil.example/dQw4w9WgXcQ'],
            'nocookie (chưa hỗ trợ)' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'ID 10 ký tự' => ['https://www.youtube.com/watch?v=dQw4w9WgXc'],
            'ID 12 ký tự' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQQ'],
            'ID ký tự lạ' => ['https://www.youtube.com/watch?v=dQw4w9WgX!Q'],
            'ID mã hóa %' => ['https://www.youtube.com/watch?v=dQw4w9WgXc%51'],
            'ID unicode' => ['https://www.youtube.com/watch?v=dQw4w9WgXcĐ'],
            'thiếu v' => ['https://www.youtube.com/watch?list=PL123'],
            'v rỗng' => ['https://www.youtube.com/watch?v='],
            'nhiều tham số v' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&v=aaaaaaaaaaa'],
            'v dạng mảng' => ['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ'],
            'đường dẫn watch thừa' => ['https://www.youtube.com/watch/dQw4w9WgXcQ'],
            'đường dẫn embed thừa' => ['https://www.youtube.com/embed/dQw4w9WgXcQ/extra'],
            'youtu.be thừa đường dẫn' => ['https://youtu.be/dQw4w9WgXcQ/extra'],
            'youtu.be không ID' => ['https://youtu.be/'],
            'kênh' => ['https://www.youtube.com/@someone'],
            'playlist' => ['https://www.youtube.com/playlist?list=PL123'],
            'khoảng trắng giữa' => ['https://www.youtube.com/watch?v=dQw4w 9WgXcQ'],
            'xuống dòng cuối' => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\n"],
            'tab' => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\t"],
            'ký tự null' => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\0"],
            'dấu \\' => ['https://www.youtube.com\\@evil.example/watch?v=dQw4w9WgXcQ'],
            'quá dài' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&x='.str_repeat('a', 2100)],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function test_rejects_unsupported_or_unsafe_urls(string $url): void
    {
        $this->assertNull(YouTubeVideoId::fromUrl($url));
    }

    public function test_canonical_url_and_round_trip(): void
    {
        $canonical = YouTubeVideoId::canonicalUrl(self::ID);

        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $canonical);
        $this->assertSame(43, strlen($canonical), 'Khớp CHECK chk_documents_video_url (43 ký tự)');
        $this->assertSame(self::ID, YouTubeVideoId::fromCanonicalUrl($canonical));
        $this->assertNull(YouTubeVideoId::fromCanonicalUrl(null));
        $this->assertNull(YouTubeVideoId::fromCanonicalUrl('https://youtu.be/dQw4w9WgXcQ'), 'Không suy đoán từ URL chưa chuẩn hóa');
        $this->assertNull(YouTubeVideoId::fromCanonicalUrl('https://www.youtube.com/watch?v=dQw4w9WgXc'));

        $this->expectException(InvalidArgumentException::class);
        YouTubeVideoId::canonicalUrl('short');
    }
}
