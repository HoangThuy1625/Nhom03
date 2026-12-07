<?php

namespace Tests\Feature\Student;

use App\Enums\LearningGoalStatus;
use App\Models\LearningGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ANALYTICS-GOALS-A – /api/student/learning-goals (CRUD mục tiêu học tập của chính sinh viên).
 */
class StudentLearningGoalApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/student/learning-goals';

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        // 10:00 giờ Việt Nam ngày 07/12/2026
        Carbon::setTestNow(Carbon::parse('2026-12-07 03:00:00', 'UTC'));
        $this->student = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(['goal' => 'Hoàn thành khóa Cơ sở dữ liệu', 'start_date' => '2026-12-07', 'end_date' => '2026-12-31'], $overrides);
    }

    public function test_guest_and_admin_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, $this->payload())->assertUnauthorized();

        $this->as(User::factory()->admin()->create());
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, $this->payload())->assertForbidden();
        $this->assertSame(0, LearningGoal::query()->count());
    }

    public function test_student_creates_goal_owned_by_self_ignoring_extra_fields(): void
    {
        $other = User::factory()->create();

        $response = $this->as($this->student)->postJson(self::URL, $this->payload([
            'goal' => '  Hoàn thành khóa Cơ sở dữ liệu  ',
            'user_id' => $other->id,
            'status' => 'done',
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.goal', 'Hoàn thành khóa Cơ sở dữ liệu')
            ->assertJsonPath('data.start_date', '2026-12-07')
            ->assertJsonPath('data.end_date', '2026-12-31')
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.is_overdue', false)
            ->assertJsonPath('data.days_left', 24)
            ->assertJsonMissingPath('data.user_id');

        $goal = LearningGoal::query()->sole();
        $this->assertSame($this->student->id, $goal->user_id);
        $this->assertSame(LearningGoalStatus::InProgress, $goal->status);
    }

    public function test_store_validation(): void
    {
        $this->as($this->student);

        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors(['goal', 'start_date', 'end_date']);
        $this->postJson(self::URL, $this->payload(['goal' => 'ab']))->assertUnprocessable()->assertJsonValidationErrors('goal');
        $this->postJson(self::URL, $this->payload(['goal' => str_repeat('a', 256)]))->assertUnprocessable()->assertJsonValidationErrors('goal');
        $this->postJson(self::URL, $this->payload(['start_date' => '07/12/2026']))->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->postJson(self::URL, $this->payload(['end_date' => '2026-12-06']))->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date' => 'Ngày kết thúc phải từ ngày bắt đầu trở đi.']);
        $this->postJson(self::URL, $this->payload(['end_date' => '2029-12-31']))->assertUnprocessable()->assertJsonValidationErrors('end_date');

        $this->assertSame(0, LearningGoal::query()->count());
    }

    public function test_store_limit_per_user(): void
    {
        LearningGoal::factory()->count(LearningGoal::MAX_PER_USER)->for($this->student)->create();

        $this->as($this->student)->postJson(self::URL, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('goal');
        $this->assertSame(LearningGoal::MAX_PER_USER, LearningGoal::query()->count());
    }

    public function test_index_lists_only_own_goals_in_progress_first_with_overdue_flag(): void
    {
        $done = LearningGoal::factory()->for($this->student)->status(LearningGoalStatus::Done)
            ->create(['goal' => 'Đã xong', 'end_date' => '2026-12-01', 'start_date' => '2026-11-01']);
        $overdue = LearningGoal::factory()->for($this->student)
            ->create(['goal' => 'Quá hạn', 'start_date' => '2026-11-01', 'end_date' => '2026-12-06']);
        $dueToday = LearningGoal::factory()->for($this->student)
            ->create(['goal' => 'Hạn hôm nay', 'start_date' => '2026-11-01', 'end_date' => '2026-12-07']);
        LearningGoal::factory()->for(User::factory()->create())->create(['goal' => 'Của người khác']);

        $response = $this->as($this->student)->getJson(self::URL)->assertOk();

        $this->assertSame([$overdue->id, $dueToday->id, $done->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.0.is_overdue', true)
            ->assertJsonPath('data.0.days_left', -1)
            ->assertJsonPath('data.1.is_overdue', false)
            ->assertJsonPath('data.1.days_left', 0)
            ->assertJsonPath('data.2.is_overdue', false)
            ->assertJsonPath('data.2.days_left', null);
    }

    public function test_update_partial_fields_and_status(): void
    {
        $goal = LearningGoal::factory()->for($this->student)->create(['start_date' => '2026-12-01', 'end_date' => '2026-12-20']);

        $this->as($this->student)->patchJson(self::URL."/{$goal->id}", ['status' => 'done', 'user_id' => 999])
            ->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.days_left', null);
        $this->patchJson(self::URL."/{$goal->id}", ['goal' => ' Mục tiêu mới ', 'end_date' => '2026-12-25'])
            ->assertOk()->assertJsonPath('data.goal', 'Mục tiêu mới')->assertJsonPath('data.end_date', '2026-12-25');

        $this->assertSame($this->student->id, $goal->refresh()->user_id);
    }

    public function test_update_checks_dates_against_existing_values(): void
    {
        $goal = LearningGoal::factory()->for($this->student)->create(['start_date' => '2026-12-10', 'end_date' => '2026-12-20']);
        $this->as($this->student);

        $this->patchJson(self::URL."/{$goal->id}", ['end_date' => '2026-12-09'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->patchJson(self::URL."/{$goal->id}", ['start_date' => '2026-12-21'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->patchJson(self::URL."/{$goal->id}", ['status' => 'archived'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson(self::URL."/{$goal->id}", ['goal' => null])->assertUnprocessable()->assertJsonValidationErrors('goal');

        $goal->refresh();
        $this->assertSame('2026-12-10', $goal->start_date->toDateString());
        $this->assertSame('2026-12-20', $goal->end_date->toDateString());
    }

    public function test_other_students_goal_is_not_found_for_update_and_delete(): void
    {
        $foreign = LearningGoal::factory()->for(User::factory()->create())->create(['goal' => 'Bí mật']);
        $this->as($this->student);

        $this->patchJson(self::URL."/{$foreign->id}", ['status' => 'done'])->assertNotFound()->assertJsonMissing(['goal' => 'Bí mật']);
        $this->deleteJson(self::URL."/{$foreign->id}")->assertNotFound();
        $this->deleteJson(self::URL.'/999999')->assertNotFound();

        $this->assertSame(LearningGoalStatus::InProgress, $foreign->refresh()->status);
    }

    public function test_delete_own_goal(): void
    {
        $goal = LearningGoal::factory()->for($this->student)->create();

        $this->as($this->student)->deleteJson(self::URL."/{$goal->id}")->assertNoContent();
        $this->assertModelMissing($goal);
    }
}
