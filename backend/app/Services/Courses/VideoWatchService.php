<?php

namespace App\Services\Courses;

use App\Enums\EnrollmentStatus;
use App\Exceptions\CourseRuleException;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Models\VideoWatchHeartbeat;
use App\Models\VideoWatchSession;
use App\Services\Certificates\CertificateIssuer;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Theo dõi thời gian xem video theo phiên do máy chủ ghi nhận (P0.5c V-3B-2; thiết kế V-3A mục 4–7, Q1–Q7).
 *
 * Tầng gọi (controller) đã xác minh khóa học/enrollment/liên kết theo CourseDocumentPolicy; service vẫn kiểm tra lại các
 * điều kiện nghiệp vụ: enrollment của CHÍNH sinh viên, liên kết thuộc khóa học của enrollment (sai → 404, không tiết lộ),
 * học liệu là video YouTube hợp lệ (422), liên kết chưa ngừng sử dụng (409), khóa học có điều kiện hoàn thành (409),
 * enrollment chưa hoàn thành (409 – chỉ chặn ghi nhận, không chặn phát video).
 *
 * Thứ tự khóa (cùng hướng với nộp bài, xác nhận học liệu, CertificateIssuer): enrollments → video_watch_sessions →
 * enrollment_document_progress. Mọi ghi (nhịp báo, phiên, tiến độ) nằm trong MỘT transaction; lỗi → rollback toàn bộ.
 *
 *  - open: thay (superseded) mọi phiên active của cặp enrollment–học liệu rồi tạo phiên mới (UUID) – tối đa một phiên
 *    active (UNIQUE active_key).
 *  - heartbeat: phiên không active → 409 (superseded/expired/ended), không ghi; phiên quá SESSION_EXPIRY_SECONDS không
 *    có tín hiệu → chuyển expired, COMMIT, rồi mới ném 409 (exception ném NGOÀI transaction nên không rollback);
 *    sequence_no ≤ last_sequence_no → `duplicate`, không ghi gì; còn lại → VideoSegments::calculateCredit với elapsed
 *    tính bằng đồng hồ máy chủ, ghi nhịp báo + cập nhật phiên + tiến độ.
 *  - close: idempotent; có thể kèm đoạn cuối (xử lý như nhịp báo, cùng quy tắc sequence) rồi chuyển ended. Phiên đã
 *    kết thúc → trả trạng thái hiện tại, không cộng, không làm sống lại.
 *
 * Tiến độ: watched_segments chỉ tăng (hợp các đoạn), progress_percent = min(100, floor(watched × 100 / duration));
 * đạt video_watch_threshold_percent → is_completed false → true đúng một lần (watch_time, completed_at = giờ máy chủ);
 * không bao giờ đặt lại false. Vừa hoàn thành → sau commit gọi CertificateIssuer::issueSafely qua DB::afterCommit (cùng
 * quy ước MaterialCompletionService); rollback → không đăng ký, lỗi cấp chứng chỉ chỉ ghi log.
 *
 * UNIQUE (active_key, session_id+sequence_no, enrollment_id+document_id) chỉ bị vi phạm khi có request song song vượt
 * qua khóa dòng enrollment: bắt NGOÀI transaction (đã rollback), thử lại MỘT lần với trạng thái mới; vẫn xung đột →
 * 409 video_watch_conflict. Lỗi UNIQUE của bảng khác và mọi lỗi database khác ném lại nguyên trạng.
 * Lưu ý: SQLite không có khóa dòng (lockForUpdate bỏ qua) – hành vi tranh chấp thật chỉ kiểm chứng được trên MySQL.
 */
class VideoWatchService
{
    public const NOT_FOUND = 'Không tìm thấy học liệu.';

    public const SESSION_NOT_FOUND = 'Không tìm thấy phiên xem video.';

    public const TRANSACTION_ATTEMPTS = 3;

    /** Số lần chạy transaction khi gặp UNIQUE của các bảng theo dõi (lần đầu + một lần thử lại) */
    public const UNIQUE_ATTEMPTS = 2;

    /** Giới hạn của cột unsigned INT */
    private const MAX_SEQUENCE_NO = 4294967295;

    private const WATCH_TABLES = ['video_watch_sessions', 'video_watch_heartbeats', 'enrollment_document_progress'];

    public function __construct(
        private readonly CertificateIssuer $certificates,
    ) {}

    public function open(User $student, Enrollment $enrollment, CourseDocument $link): VideoWatchOutcome
    {
        $document = $this->assertTrackable($student, $enrollment, $link);
        if ($link->isRetired()) {
            throw CourseRuleException::materialRetired();
        }

        return $this->retryOnUniqueViolation(fn (): VideoWatchOutcome => DB::transaction(function () use ($student, $enrollment, $link, $document): VideoWatchOutcome {
            $locked = $this->lockEnrollment($student, $enrollment);
            if ($locked->status === EnrollmentStatus::Completed) {
                throw CourseRuleException::enrollmentCompleted();
            }
            $this->assertLinkActive($link);
            $threshold = $this->threshold($locked);
            $now = now();

            $active = VideoWatchSession::query()
                ->where('enrollment_id', $locked->id)
                ->where('document_id', $document->id)
                ->where('status', VideoWatchSession::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get();
            foreach ($active as $previous) {
                $previous->forceFill([
                    'status' => VideoWatchSession::STATUS_SUPERSEDED,
                    'active_key' => null,
                    'ended_at' => $now,
                ])->save();
            }

            $progress = $this->lockProgress($locked, $document);

            $session = (new VideoWatchSession)->forceFill([
                'enrollment_id' => $locked->id,
                'document_id' => $document->id,
                'session_token' => (string) Str::uuid(),
                'active_key' => VideoWatchSession::activeKeyFor((int) $locked->id, (int) $document->id),
                'status' => VideoWatchSession::STATUS_ACTIVE,
                'started_at' => $now,
            ]);
            $session->save();

            return $this->outcome($session, $progress, null, 0, false, $locked, $link, $document, $threshold);
        }, self::TRANSACTION_ATTEMPTS));
    }

    public function heartbeat(
        User $student,
        Enrollment $enrollment,
        CourseDocument $link,
        string $sessionToken,
        int $sequenceNo,
        string $playerState,
        int|float|null $fromSeconds,
        int|float|null $toSeconds,
    ): VideoWatchOutcome {
        $document = $this->assertTrackable($student, $enrollment, $link);
        $report = self::normalizeReport($sequenceNo, $playerState, $fromSeconds, $toSeconds);

        /** @var array{0: VideoWatchOutcome|null, 1: CourseRuleException|null} $result */
        $result = $this->retryOnUniqueViolation(fn (): array => DB::transaction(function () use ($student, $enrollment, $link, $document, $sessionToken, $report): array {
            $locked = $this->lockEnrollment($student, $enrollment);
            if ($locked->status === EnrollmentStatus::Completed) {
                throw CourseRuleException::enrollmentCompleted();
            }
            $session = $this->lockSession($locked, $document, $sessionToken);
            if (! $session->isActive()) {
                return [null, self::inactiveError($session)];
            }
            $now = now();
            if ($this->isStale($session, $now)) {
                $this->finish($session, VideoWatchSession::STATUS_EXPIRED, $now);

                // Trả lỗi để ném SAU khi commit – trạng thái expired phải được lưu
                return [null, CourseRuleException::videoWatchSessionExpired()];
            }
            $this->assertLinkActive($link);
            $threshold = $this->threshold($locked);
            $progress = $this->lockProgress($locked, $document);

            if ($report['sequence_no'] <= $session->last_sequence_no) {
                return [$this->outcome($session, $progress, VideoWatchOutcome::RESULT_DUPLICATE, 0, false, $locked, $link, $document, $threshold), null];
            }

            return [$this->apply($locked, $link, $document, $session, $progress, $threshold, $report, $now), null];
        }, self::TRANSACTION_ATTEMPTS));

        [$outcome, $error] = $result;
        if ($error !== null) {
            throw $error;
        }
        $this->scheduleCertificate($outcome, $enrollment);

        return $outcome;
    }

    /**
     * Đóng phiên – idempotent. Đoạn cuối (khi có sequence_no) chỉ được cộng khi phiên còn active, chưa hết hạn, sequence
     * mới, enrollment đang học, liên kết chưa ngừng sử dụng và khóa học có điều kiện hoàn thành; nếu không, phiên vẫn
     * được đóng nhưng không cộng gì.
     */
    public function close(
        User $student,
        Enrollment $enrollment,
        CourseDocument $link,
        string $sessionToken,
        ?int $sequenceNo = null,
        ?string $playerState = null,
        int|float|null $fromSeconds = null,
        int|float|null $toSeconds = null,
    ): VideoWatchOutcome {
        $document = $this->assertTrackable($student, $enrollment, $link);
        if ($sequenceNo === null && ($fromSeconds !== null || $toSeconds !== null)) {
            throw new InvalidArgumentException('Đoạn cuối phải kèm sequence_no.');
        }
        $report = $sequenceNo === null ? null : self::normalizeReport($sequenceNo, $playerState ?? 'paused', $fromSeconds, $toSeconds);

        $outcome = $this->retryOnUniqueViolation(fn (): VideoWatchOutcome => DB::transaction(function () use ($student, $enrollment, $link, $document, $sessionToken, $report): VideoWatchOutcome {
            $locked = $this->lockEnrollment($student, $enrollment);
            $session = $this->lockSession($locked, $document, $sessionToken);
            $threshold = $this->thresholdOrNull($locked);
            $progress = $this->lockProgress($locked, $document);

            if (! $session->isActive()) {
                return $this->outcome($session, $progress, null, 0, false, $locked, $link, $document, $threshold);
            }
            $now = now();
            if ($this->isStale($session, $now)) {
                $this->finish($session, VideoWatchSession::STATUS_EXPIRED, $now);

                return $this->outcome($session, $progress, null, 0, false, $locked, $link, $document, $threshold);
            }

            $outcome = null;
            $canCredit = $report !== null
                && $report['sequence_no'] > $session->last_sequence_no
                && $locked->status === EnrollmentStatus::InProgress
                && $threshold !== null
                && $this->linkIsActive($link);
            if ($canCredit) {
                $outcome = $this->apply($locked, $link, $document, $session, $progress, $threshold, $report, $now);
            }
            // Cùng đối tượng phiên mà $outcome đang giữ – kết quả phản ánh trạng thái ended
            $this->finish($session, VideoWatchSession::STATUS_ENDED, $now);

            return $outcome ?? $this->outcome($session, $progress, null, 0, false, $locked, $link, $document, $threshold);
        }, self::TRANSACTION_ATTEMPTS));

        $this->scheduleCertificate($outcome, $enrollment);

        return $outcome;
    }

    /**
     * Ghi một nhịp báo mới (sequence đã kiểm tra lớn hơn last_sequence_no) – trong transaction, đã khóa đủ 3 bảng.
     *
     * @param  array{sequence_no: int, player_state: string, from: float|null, to: float|null}  $report
     */
    private function apply(
        Enrollment $enrollment,
        CourseDocument $link,
        Document $document,
        VideoWatchSession $session,
        ?EnrollmentDocumentProgress $progress,
        int $threshold,
        array $report,
        CarbonInterface $now,
    ): VideoWatchOutcome {
        $duration = (int) $document->duration_seconds;
        $elapsedMs = self::elapsedMs($session->last_heartbeat_at ?? $session->started_at, $now);
        $credit = VideoSegments::calculateCredit(
            $progress?->watched_segments ?? [],
            $report['from'],
            $report['to'],
            $duration,
            $elapsedMs,
            self::elapsedMs($session->started_at, $now),
            (int) $session->credited_seconds,
        );
        $credited = $credit['credited_seconds'];

        (new VideoWatchHeartbeat)->forceFill([
            'session_id' => $session->id,
            'sequence_no' => $report['sequence_no'],
            'player_state' => $report['player_state'],
            'reported_from_seconds' => self::decimal($report['from']),
            'reported_to_seconds' => self::decimal($report['to']),
            'server_elapsed_ms' => $elapsedMs,
            'credited_seconds' => $credited,
            'result' => $credit['result'],
            'reject_reason' => $credit['reject_reason'],
            'received_at' => $now,
        ])->save();

        $counted = in_array($credit['result'], [VideoSegments::RESULT_ACCEPTED, VideoSegments::RESULT_CLAMPED], true);
        $position = $counted ? (int) floor(min(max((float) $report['to'], 0.0), (float) $duration)) : null;

        $session->forceFill([
            'last_sequence_no' => $report['sequence_no'],
            'last_heartbeat_at' => $now,
            'last_position_seconds' => $position ?? $session->last_position_seconds,
            'credited_seconds' => (int) $session->credited_seconds + $credited,
            'rejected_seconds' => (int) $session->rejected_seconds + $credit['rejected_seconds'],
        ])->save();

        $completedNow = false;
        if ($progress !== null || $credited > 0 || $position !== null) {
            $progress ??= (new EnrollmentDocumentProgress)->forceFill([
                'enrollment_id' => $enrollment->id,
                'document_id' => $document->id,
            ]);
            $watchedSeconds = VideoSegments::totalSeconds($credit['watched_segments']);
            $percent = min(100, intdiv($watchedSeconds * 100, $duration));
            $attributes = [
                'watched_segments' => $credit['watched_segments'],
                'watched_seconds' => $watchedSeconds,
                'progress_percent' => $percent,
            ];
            if ($position !== null) {
                $attributes['last_position_seconds'] = $position;
            }
            if (! $progress->is_completed && $percent >= $threshold) {
                $completedNow = true;
                $attributes += [
                    'is_completed' => true,
                    'completion_method' => 'watch_time',
                    'completed_at' => $now,
                ];
            }
            $progress->forceFill($attributes)->save();
        }

        return $this->outcome($session, $progress, $credit['result'], $credited, $completedNow, $enrollment, $link, $document, $threshold);
    }

    /**
     * Quyền sở hữu và loại học liệu – trước transaction (không ghi gì). Trả học liệu (chỉ cột nhẹ, kể cả đã xóa mềm để
     * phân biệt 404).
     */
    private function assertTrackable(User $student, Enrollment $enrollment, CourseDocument $link): Document
    {
        if ((int) $enrollment->user_id !== (int) $student->id || (int) $link->course_id !== (int) $enrollment->course_id) {
            abort(404, self::NOT_FOUND);
        }
        $document = Document::withTrashed()->select(Document::LIGHT_COLUMNS)->find($link->document_id);
        if ($document === null || $document->trashed()) {
            abort(404, self::NOT_FOUND);
        }
        $duration = (int) $document->duration_seconds;
        if (! $document->isVideo() || $document->youtubeVideoId() === null
            || $duration < 1 || $duration > VideoSegments::MAX_DURATION_SECONDS) {
            throw CourseRuleException::materialNotVideo();
        }

        return $document;
    }

    private function lockEnrollment(User $student, Enrollment $enrollment): Enrollment
    {
        $locked = Enrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
        if ($locked === null || (int) $locked->user_id !== (int) $student->id) {
            abort(404, self::NOT_FOUND);
        }

        return $locked;
    }

    /**
     * Phiên theo token của ĐÚNG enrollment–học liệu; không khớp → 404 giống mọi trường hợp không tìm thấy.
     */
    private function lockSession(Enrollment $enrollment, Document $document, string $sessionToken): VideoWatchSession
    {
        if (! Str::isUuid($sessionToken)) {
            abort(404, self::SESSION_NOT_FOUND);
        }

        return VideoWatchSession::query()
            ->where('session_token', strtolower($sessionToken))
            ->where('enrollment_id', $enrollment->id)
            ->where('document_id', $document->id)
            ->lockForUpdate()
            ->first() ?? abort(404, self::SESSION_NOT_FOUND);
    }

    private function lockProgress(Enrollment $enrollment, Document $document): ?EnrollmentDocumentProgress
    {
        return EnrollmentDocumentProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('document_id', $document->id)
            ->lockForUpdate()
            ->first();
    }

    private function threshold(Enrollment $enrollment): int
    {
        return $this->thresholdOrNull($enrollment) ?? throw CourseRuleException::completionRequirementsMissing();
    }

    private function thresholdOrNull(Enrollment $enrollment): ?int
    {
        $value = CourseCompletionRequirement::query()
            ->where('course_id', $enrollment->course_id)
            ->value('video_watch_threshold_percent');

        return $value === null ? null : (int) $value;
    }

    /**
     * Đọc lại liên kết trong transaction (admin có thể vừa ngừng sử dụng).
     */
    private function linkIsActive(CourseDocument $link): bool
    {
        $fresh = CourseDocument::query()->whereKey($link->id)->first(['id', 'retired_at']);
        if ($fresh === null) {
            abort(404, self::NOT_FOUND);
        }

        return ! $fresh->isRetired();
    }

    private function assertLinkActive(CourseDocument $link): void
    {
        if (! $this->linkIsActive($link)) {
            throw CourseRuleException::materialRetired();
        }
    }

    private function isStale(VideoWatchSession $session, CarbonInterface $now): bool
    {
        $since = self::elapsedMs($session->last_heartbeat_at ?? $session->started_at, $now);

        return $since > VideoSegments::SESSION_EXPIRY_SECONDS * 1000;
    }

    private function finish(VideoWatchSession $session, string $status, CarbonInterface $now): void
    {
        $session->forceFill(['status' => $status, 'active_key' => null, 'ended_at' => $now])->save();
    }

    private function outcome(
        VideoWatchSession $session,
        ?EnrollmentDocumentProgress $progress,
        ?string $result,
        int $creditedSeconds,
        bool $completedNow,
        Enrollment $enrollment,
        CourseDocument $link,
        Document $document,
        ?int $threshold,
    ): VideoWatchOutcome {
        return new VideoWatchOutcome(
            $session,
            $progress,
            $result,
            $creditedSeconds,
            $completedNow,
            (int) $link->id <= (int) $enrollment->progress_scope_link_id,
            (string) $document->youtubeVideoId(),
            (int) $document->duration_seconds,
            $threshold,
        );
    }

    /**
     * Đăng ký xét cấp chứng chỉ chỉ khi học liệu VỪA hoàn thành – gọi sau khi transaction đã commit (chạy ngay nếu không
     * còn transaction mở; hoãn tới khi commit nếu có transaction bao ngoài).
     */
    private function scheduleCertificate(VideoWatchOutcome $outcome, Enrollment $enrollment): void
    {
        if (! $outcome->completedNow) {
            return;
        }
        $enrollmentId = (int) $enrollment->id;
        DB::afterCommit(fn () => $this->certificates->issueSafely($enrollmentId));
    }

    private static function inactiveError(VideoWatchSession $session): CourseRuleException
    {
        return match ($session->status) {
            VideoWatchSession::STATUS_SUPERSEDED => CourseRuleException::videoWatchSessionSuperseded(),
            VideoWatchSession::STATUS_EXPIRED => CourseRuleException::videoWatchSessionExpired(),
            default => CourseRuleException::videoWatchSessionEnded(),
        };
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function retryOnUniqueViolation(callable $callback): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (UniqueConstraintViolationException $exception) {
                if (! self::isWatchTableViolation($exception)) {
                    throw $exception;
                }
                if ($attempt >= self::UNIQUE_ATTEMPTS) {
                    throw CourseRuleException::videoWatchConflict();
                }
            }
        }
    }

    /**
     * UNIQUE của một bảng theo dõi xem video (MySQL: "for key '<bảng>.<chỉ mục>'"; SQLite: "UNIQUE constraint failed:
     * <bảng>.<cột>"). Message chỉ dùng để phân loại, không ghi log.
     */
    private static function isWatchTableViolation(UniqueConstraintViolationException $exception): bool
    {
        $tables = implode('|', self::WATCH_TABLES);

        return preg_match("/(?:for key '|UNIQUE constraint failed: )(?:{$tables})\\./", $exception->getMessage()) === 1;
    }

    /**
     * Kiểm tra dữ liệu nhịp báo (tầng request đã validate; đây là chốt chặn cuối khớp CHECK của migration V1) và làm tròn
     * vị trí về 3 chữ số thập phân TRƯỚC khi tính – giá trị tính giây và giá trị lưu DECIMAL(10,3) là một, nên luôn thỏa
     * CHECK credited ≤ FLOOR(to) − FLOOR(from).
     *
     * @return array{sequence_no: int, player_state: string, from: float|null, to: float|null}
     */
    private static function normalizeReport(int $sequenceNo, string $playerState, int|float|null $from, int|float|null $to): array
    {
        if ($sequenceNo < 1 || $sequenceNo > self::MAX_SEQUENCE_NO) {
            throw new InvalidArgumentException('sequence_no không hợp lệ.');
        }
        if (! in_array($playerState, VideoWatchHeartbeat::PLAYER_STATES, true)) {
            throw new InvalidArgumentException('player_state không hợp lệ.');
        }
        if (($from === null) !== ($to === null)) {
            throw new InvalidArgumentException('from và to phải cùng có giá trị hoặc cùng null.');
        }

        return [
            'sequence_no' => $sequenceNo,
            'player_state' => $playerState,
            'from' => self::position($from),
            'to' => self::position($to),
        ];
    }

    private static function position(int|float|null $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $value = (float) $value;
        if (! is_finite($value) || $value < 0 || $value > VideoSegments::MAX_DURATION_SECONDS) {
            throw new InvalidArgumentException('Vị trí phát phải trong khoảng 0–'.VideoSegments::MAX_DURATION_SECONDS.' giây.');
        }

        return round($value, 3);
    }

    private static function decimal(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 3, '.', '');
    }

    /**
     * Mili giây từ $since tới $now theo đồng hồ máy chủ; không âm.
     */
    private static function elapsedMs(CarbonInterface $since, CarbonInterface $now): int
    {
        return max(0, (int) ($now->getTimestampMs() - $since->getTimestampMs()));
    }
}
