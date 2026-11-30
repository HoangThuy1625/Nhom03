<?php

namespace App\Services\Quizzes;

use InvalidArgumentException;

/**
 * Chấm điểm quiz (ERD mục 4.7 – kiểm tra liên dòng 3): score = correct / total × 100, làm tròn half-up 2 chữ số.
 * Tính hoàn toàn bằng số nguyên (không dùng float): phần trăm × 100 = intdiv(20000·c + n, 2n).
 */
class QuizGrader
{
    public function isCorrect(?string $selected, string $correctAnswer): bool
    {
        return $selected !== null && $selected === $correctAnswer;
    }

    /**
     * Điểm dạng chuỗi DECIMAL(5,2), ví dụ "66.67", "100.00", "0.00".
     */
    public function score(int $correctCount, int $questionCount): string
    {
        if ($questionCount < 1 || $correctCount < 0 || $correctCount > $questionCount) {
            throw new InvalidArgumentException('Số câu đúng hoặc tổng số câu không hợp lệ.');
        }

        $hundredths = intdiv(20000 * $correctCount + $questionCount, 2 * $questionCount);

        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
