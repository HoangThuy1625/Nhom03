<?php

namespace Database\Factories;

use App\Models\VideoWatchHeartbeat;
use App\Models\VideoWatchSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Nhịp báo xem video cho kiểm thử. Mặc định: nhịp báo `accepted` 15 giây (0 → 15) của một phiên active; các state tạo
 * nhịp báo giữ phiên và nhịp báo bị từ chối – dữ liệu khớp CHECK của migration V3.
 *
 * @extends Factory<VideoWatchHeartbeat>
 */
class VideoWatchHeartbeatFactory extends Factory
{
    protected $model = VideoWatchHeartbeat::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        return [
            'session_id' => VideoWatchSession::factory(),
            'sequence_no' => ++self::$sequence,
            'player_state' => 'playing',
            'reported_from_seconds' => '0.000',
            'reported_to_seconds' => '15.000',
            'server_elapsed_ms' => 15000,
            'credited_seconds' => 15,
            'result' => VideoWatchHeartbeat::RESULT_ACCEPTED,
            'reject_reason' => null,
            'received_at' => now(),
        ];
    }

    public function keepalive(): static
    {
        return $this->state(fn () => [
            'player_state' => 'paused',
            'reported_from_seconds' => null,
            'reported_to_seconds' => null,
            'credited_seconds' => 0,
            'result' => VideoWatchHeartbeat::RESULT_KEEPALIVE,
        ]);
    }

    public function rejected(string $reason = 'negative_span'): static
    {
        return $this->state(fn () => [
            'reported_from_seconds' => '20.000',
            'reported_to_seconds' => '10.000',
            'credited_seconds' => 0,
            'result' => VideoWatchHeartbeat::RESULT_REJECTED,
            'reject_reason' => $reason,
        ]);
    }
}
