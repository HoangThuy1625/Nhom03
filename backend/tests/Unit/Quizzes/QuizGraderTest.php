<?php

namespace Tests\Unit\Quizzes;

use App\Services\Quizzes\QuizGrader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * P0.3-1 – chấm điểm bằng số nguyên, half-up 2 chữ số (ERD mục 4.7).
 */
class QuizGraderTest extends TestCase
{
    /**
     * @return array<string, array{int, int, string}>
     */
    public static function scores(): array
    {
        return [
            '0/5' => [0, 5, '0.00'],
            '5/5' => [5, 5, '100.00'],
            '4/5' => [4, 5, '80.00'],
            '1/3' => [1, 3, '33.33'],
            '2/3' => [2, 3, '66.67'],
            '1/6 = 16.666…' => [1, 6, '16.67'],
            '1/7 = 14.2857…' => [1, 7, '14.29'],
            '2/7 = 28.5714…' => [2, 7, '28.57'],
            '7/9 = 77.777…' => [7, 9, '77.78'],
            '1/8 = 12.5 (chính xác)' => [1, 8, '12.50'],
            '1/16 = 6.25' => [1, 16, '6.25'],
            '2/9 = 22.222…' => [2, 9, '22.22'],
            '13/20' => [13, 20, '65.00'],
            '19/20' => [19, 20, '95.00'],
            '0/20' => [0, 20, '0.00'],
            '20/20' => [20, 20, '100.00'],
        ];
    }

    #[DataProvider('scores')]
    public function test_score_is_rounded_half_up_to_two_decimals(int $correct, int $total, string $expected): void
    {
        $this->assertSame($expected, (new QuizGrader)->score($correct, $total));
    }

    public function test_score_matches_exact_rational_rounding_for_every_quiz_size(): void
    {
        $grader = new QuizGrader;
        for ($total = 5; $total <= 20; $total++) {
            for ($correct = 0; $correct <= $total; $correct++) {
                // Tham chiếu độc lập: thương và phần dư của (correct × 10000) / total; làm tròn lên khi 2 × dư ≥ total
                $quotient = intdiv(10000 * $correct, $total);
                $remainder = (10000 * $correct) % $total;
                $hundredths = $quotient + (2 * $remainder >= $total ? 1 : 0);
                $this->assertSame(sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100), $grader->score($correct, $total), "{$correct}/{$total}");
            }
        }
    }

    public function test_is_correct_requires_exact_uppercase_match_and_null_is_wrong(): void
    {
        $grader = new QuizGrader;

        $this->assertTrue($grader->isCorrect('A', 'A'));
        $this->assertFalse($grader->isCorrect('B', 'A'));
        $this->assertFalse($grader->isCorrect('a', 'A'));
        $this->assertFalse($grader->isCorrect(null, 'A'));
    }

    public function test_invalid_counts_are_rejected(): void
    {
        foreach ([[1, 0], [-1, 5], [6, 5]] as [$correct, $total]) {
            try {
                (new QuizGrader)->score($correct, $total);
                $this->fail("{$correct}/{$total} phải bị từ chối");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
