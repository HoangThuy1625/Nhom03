<?php

namespace App\Http\Requests\Admin\Courses\Materials;

use App\Services\Courses\YouTubeVideoId;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/materials/videos – thêm học liệu video YouTube (P0.5 V-2; D1, D2, D11).
 *
 * Chỉ nhận title, youtube_url, duration_seconds, sort_order. Mọi trường hệ thống (scope, material_type, video_source,
 * video_url dạng chuẩn, user_id, subject, cột file) do server đặt – trường khác trong payload bị bỏ qua (validated()).
 * Thời lượng do admin nhập (không gọi YouTube); số nguyên thật trong JSON (integer:strict – không nhận 600.0 hay "600").
 */
class StoreCourseVideoRequest extends FormRequest
{
    public const MAX_DURATION_SECONDS = 14400;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'youtube_url' => ['required', 'string', 'max:'.YouTubeVideoId::MAX_INPUT_LENGTH,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || YouTubeVideoId::fromUrl($value) === null) {
                        $fail('Liên kết YouTube không hợp lệ. Hãy dùng liên kết dạng https://www.youtube.com/watch?v=…, https://youtu.be/…, /embed/… hoặc /shorts/… với mã video 11 ký tự.');
                    }
                },
            ],
            'duration_seconds' => ['required', 'integer:strict', 'min:1', 'max:'.self::MAX_DURATION_SECONDS],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.StoreCourseMaterialRequest::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Vui lòng nhập tên video.',
            'title.string' => 'Tên video không hợp lệ.',
            'title.max' => 'Tên video không được vượt quá 255 ký tự.',
            'youtube_url.required' => 'Vui lòng nhập liên kết YouTube.',
            'youtube_url.string' => 'Liên kết YouTube không hợp lệ.',
            'youtube_url.max' => 'Liên kết YouTube quá dài.',
            'duration_seconds.required' => 'Vui lòng nhập thời lượng video (giây).',
            'duration_seconds.integer' => 'Thời lượng video phải là số nguyên (giây).',
            'duration_seconds.min' => 'Thời lượng video phải từ 1 giây.',
            'duration_seconds.max' => 'Thời lượng video không được vượt quá 4 giờ (14400 giây).',
        ] + SortOrderMessages::all();
    }

    /**
     * ID video đã được xác thực bởi rules() – chỉ gọi sau khi validation thành công.
     */
    public function videoId(): string
    {
        return (string) YouTubeVideoId::fromUrl((string) $this->validated('youtube_url'));
    }
}
