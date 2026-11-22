<?php

namespace App\Models;

use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Câu hỏi do AI tạo (migration 2026_11_20_000006): 4 lựa chọn A–D trong choices_json, correct_answer là key.
 *
 * Không cột nào được gán hàng loạt (không có chức năng soạn/sửa câu hỏi). correct_answer và explanation bị ẩn
 * khi chuyển model thành mảng/JSON: chỉ API được phép (P0.2c/P0.3) mới đọc tường minh.
 */
#[Hidden(['correct_answer', 'explanation'])]
class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'choices_json' => 'array',
        ];
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class)->withTrashed();
    }
}
