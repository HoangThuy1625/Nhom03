<?php

namespace Tests\Feature\Student;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Chat\CourseChatContextRetriever;
use App\Services\Chat\CourseChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CHATBOT-MVP-2 – trợ lý AI hỏi đáp học liệu (StudentChatController, CourseChatService, CourseChatContextRetriever,
 * OpenAiChatClient). Provider được giả lập bằng Http::fake – KHÔNG gọi mạng, KHÔNG dùng API key thật.
 */
class StudentChatApiTest extends TestCase
{
    use RefreshDatabase;

    private const OPENAI_URL = 'https://api.openai.test/v1/chat/completions';

    private const BASE = '/api/student/chat/conversations';

    private User $student;

    private Course $course;

    private CourseDocument $material;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.api_key' => 'test-key-not-real',
            'services.openai.model' => 'gemini-test',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.openai.timeout' => 30,
        ]);
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/chat']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create(['title' => 'Cơ sở dữ liệu']);
        $this->material = $this->material('Chương 1 – Khóa chính', "Khóa chính xác định duy nhất mỗi dòng trong bảng.\n\nMột bảng chỉ có một khóa chính.");
        $this->enroll($this->student, $this->course);
    }

    // ---------- Trợ giúp ----------

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function material(string $title, ?string $content, ?Course $course = null, array $attributes = []): CourseDocument
    {
        $link = CourseDocument::factory()->for($course ?? $this->course)->create($attributes);
        Document::query()->whereKey($link->document_id)->update(['title' => $title, 'content' => $content]);

        return $link;
    }

    private function enroll(User $user, Course $course, mixed $at = null): Enrollment
    {
        return Enrollment::factory()->for($user)->for($course)->create(['enrolled_at' => $at ?? now()]);
    }

    private function conversation(?User $user = null, ?Course $course = null): AiConversation
    {
        $response = $this->as($user ?? $this->student)->postJson(self::BASE, ['course_id' => ($course ?? $this->course)->id])->assertCreated();

        return AiConversation::query()->findOrFail($response->json('data.id'));
    }

    private function ask(AiConversation $conversation, string $content, ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson(self::BASE."/{$conversation->id}/messages", ['content' => $content]);
    }

    private function fakeAnswer(string $answer = 'Khóa chính xác định duy nhất mỗi dòng [Tài liệu 1].'): void
    {
        Http::fake([self::OPENAI_URL => Http::response([
            'model' => 'gemini-test-001',
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $answer]]],
        ])]);
    }

    /** Nội dung tin nhắn user cuối cùng gửi tới provider (prompt chứa học liệu) */
    private function sentPrompt(): string
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded, 'Gọi provider đúng một lần (không retry)');
        $messages = $recorded[0][0]->data()['messages'];

        return (string) end($messages)['content'];
    }

    // ---------- Tạo / liệt kê / xem ----------

    public function test_student_creates_conversation_for_enrolled_course(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 03:00:00'));

        $response = $this->as($this->student)->postJson(self::BASE, ['course_id' => $this->course->id])->assertCreated();

        $response->assertJsonPath('data.title', 'Hỏi đáp: Cơ sở dữ liệu')
            ->assertJsonPath('data.course.id', $this->course->id)
            ->assertJsonPath('data.course.title', 'Cơ sở dữ liệu')
            ->assertJsonPath('data.messages_count', 0);
        $conversation = AiConversation::query()->sole();
        $this->assertSame($this->student->id, $conversation->user_id);
        $this->assertSame($this->course->id, $conversation->course_id);
        $this->assertSame('2026-12-05 03:00:00', $conversation->created_at->format('Y-m-d H:i:s'), 'created_at do PHP ghi');
        $this->assertSame('2026-12-05 03:00:00', $conversation->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 03:00:00', $conversation->started_at->format('Y-m-d H:i:s'));
    }

    public function test_custom_title_is_kept(): void
    {
        $this->as($this->student)->postJson(self::BASE, ['course_id' => $this->course->id, 'title' => '  Ôn tập chương 1  '])
            ->assertCreated()->assertJsonPath('data.title', 'Ôn tập chương 1');
    }

    public function test_cannot_create_conversation_without_enrollment(): void
    {
        $other = Course::factory()->published()->create();

        $this->as($this->student)->postJson(self::BASE, ['course_id' => $other->id])
            ->assertForbidden()->assertJsonPath('code', 'chat_enrollment_required');
        $this->assertSame(0, AiConversation::query()->count());
    }

    public function test_cannot_create_conversation_for_hidden_or_missing_course(): void
    {
        $draft = Course::factory()->create();

        $this->as($this->student)->postJson(self::BASE, ['course_id' => $draft->id])->assertNotFound();
        $this->as($this->student)->postJson(self::BASE, ['course_id' => 999999])->assertNotFound();
        $this->assertSame(0, AiConversation::query()->count());
    }

    public function test_create_validates_input(): void
    {
        $this->as($this->student)->postJson(self::BASE, [])->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->as($this->student)->postJson(self::BASE, ['course_id' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->as($this->student)->postJson(self::BASE, ['course_id' => $this->course->id, 'title' => str_repeat('a', 121)])
            ->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_list_returns_only_own_conversations_newest_first(): void
    {
        $other = User::factory()->create();
        $this->enroll($other, $this->course);
        $this->travelTo(Carbon::parse('2026-12-05 01:00:00'));
        $older = $this->conversation();
        $this->travelTo(Carbon::parse('2026-12-05 02:00:00'));
        $newer = $this->conversation();
        $this->conversation($other);

        $data = $this->as($this->student)->getJson(self::BASE)->assertOk()->json('data');

        $this->assertSame([$newer->id, $older->id], array_column($data, 'id'));
        $this->assertSame('Cơ sở dữ liệu', $data[0]['course']['title']);
        $this->assertSame(0, $data[0]['messages_count']);
        $this->assertArrayNotHasKey('messages', $data[0]);
    }

    public function test_show_returns_history_and_hides_other_users_conversations(): void
    {
        $this->fakeAnswer();
        $conversation = $this->conversation();
        $this->ask($conversation, 'Khóa chính là gì?')->assertCreated();

        $this->as($this->student)->getJson(self::BASE."/{$conversation->id}")->assertOk()
            ->assertJsonPath('data.messages.0.role', 'user')
            ->assertJsonPath('data.messages.0.content', 'Khóa chính là gì?')
            ->assertJsonPath('data.messages.1.role', 'assistant')
            ->assertJsonPath('data.messages.1.sources.0.document_id', $this->material->document_id)
            ->assertJsonPath('data.messages_count', 2);

        $intruder = User::factory()->create();
        $this->enroll($intruder, $this->course);
        foreach ([$conversation->id, 999999] as $id) {
            $this->as($intruder)->getJson(self::BASE."/{$id}")->assertNotFound()
                ->assertJsonPath('message', 'Không tìm thấy cuộc trò chuyện.');
        }
        $this->as($this->student)->getJson(self::BASE.'/abc')->assertNotFound();
    }

    public function test_admin_cannot_access_student_chat_api(): void
    {
        $conversation = $this->conversation();
        $admin = User::factory()->admin()->create();

        $this->as($admin)->getJson(self::BASE)->assertForbidden();
        $this->as($admin)->getJson(self::BASE."/{$conversation->id}")->assertForbidden();
        $this->as($admin)->postJson(self::BASE, ['course_id' => $this->course->id])->assertForbidden();
        $this->as($admin)->postJson(self::BASE."/{$conversation->id}/messages", ['content' => 'Khóa chính?'])->assertForbidden();
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->postJson(self::BASE, ['course_id' => $this->course->id])->assertUnauthorized();
    }

    // ---------- Gửi câu hỏi ----------

    public function test_ask_saves_user_and_assistant_pair_with_sources(): void
    {
        $this->fakeAnswer();
        $this->travelTo(Carbon::parse('2026-12-05 03:00:00'));
        $conversation = $this->conversation();
        $this->travelTo(Carbon::parse('2026-12-05 03:05:00'));

        $response = $this->ask($conversation, '  Khóa chính là gì?  ')->assertCreated();

        $response->assertJsonPath('data.context_found', true)
            ->assertJsonPath('data.user_message.role', 'user')
            ->assertJsonPath('data.user_message.content', 'Khóa chính là gì?')
            ->assertJsonPath('data.assistant_message.role', 'assistant')
            ->assertJsonPath('data.assistant_message.content', 'Khóa chính xác định duy nhất mỗi dòng [Tài liệu 1].')
            ->assertJsonPath('data.assistant_message.sources', [['document_id' => $this->material->document_id, 'title' => 'Chương 1 – Khóa chính']]);
        $this->assertSame([], $response->json('data.user_message.sources'), 'Tin nhắn user không có nguồn');

        [$user, $assistant] = AiMessage::query()->orderBy('id')->get()->all();
        $this->assertNull($user->sources);
        $this->assertSame([['document_id' => $this->material->document_id, 'title' => 'Chương 1 – Khóa chính']], $assistant->sources);
        $this->assertSame('2026-12-05 03:05:00', $user->created_at->format('Y-m-d H:i:s'), 'created_at do PHP ghi tường minh');
        $this->assertSame('2026-12-05 03:05:00', $assistant->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 03:05:00', $conversation->fresh()->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 03:00:00', $conversation->fresh()->created_at->format('Y-m-d H:i:s'));

        // JSON thô trong DB đúng dạng {document_id, title}
        $raw = json_decode((string) \DB::table('ai_messages')->where('id', $assistant->id)->value('sources'), true);
        $this->assertSame([['document_id' => $this->material->document_id, 'title' => 'Chương 1 – Khóa chính']], $raw);

        $prompt = $this->sentPrompt();
        $this->assertStringContainsString('[Tài liệu 1] Chương 1 – Khóa chính', $prompt);
        $this->assertStringContainsString('Khóa chính xác định duy nhất mỗi dòng trong bảng.', $prompt);
        $this->assertStringContainsString('Khóa chính là gì?', $prompt);
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer test-key-not-real')
            && $request['model'] === 'gemini-test' && $request['messages'][0]['role'] === 'system');
    }

    public function test_history_of_same_conversation_is_sent_but_not_other_conversations(): void
    {
        $this->fakeAnswer('Trả lời một.');
        $conversation = $this->conversation();
        $this->ask($conversation, 'Khóa chính là gì?')->assertCreated();
        $otherConversation = $this->conversation();
        $this->ask($otherConversation, 'Một bảng có mấy khóa chính?')->assertCreated();

        $this->fakeAnswer('Trả lời hai.');
        $this->ask($conversation, 'Khóa chính dùng để làm gì?')->assertCreated();

        $messages = Http::recorded()->last()[0]->data()['messages'];
        $roles = array_column($messages, 'role');
        $this->assertSame(['system', 'user', 'assistant', 'user'], $roles);
        $this->assertSame('Khóa chính là gì?', $messages[1]['content']);
        $this->assertSame('Trả lời một.', $messages[2]['content']);
        $this->assertStringNotContainsString('Một bảng có mấy khóa chính?', json_encode($messages, JSON_UNESCAPED_UNICODE));
    }

    public function test_no_relevant_context_returns_honest_answer_without_calling_ai(): void
    {
        Http::fake();
        $conversation = $this->conversation();

        $response = $this->ask($conversation, 'Thuật toán Dijkstra hoạt động ra sao?')->assertCreated();

        $response->assertJsonPath('data.context_found', false)
            ->assertJsonPath('data.assistant_message.content', CourseChatService::NOT_FOUND_ANSWER)
            ->assertJsonPath('data.assistant_message.sources', []);
        Http::assertNothingSent();
        $this->assertSame(2, AiMessage::query()->count());
        $this->assertSame([], AiMessage::query()->where('role', 'assistant')->sole()->sources);
    }

    public function test_course_without_extracted_text_returns_no_material_answer(): void
    {
        Http::fake();
        $empty = Course::factory()->published()->create();
        $this->material('Chưa trích xuất', null, $empty);
        $this->material('Chuỗi rỗng', '', $empty);
        $this->enroll($this->student, $empty);
        $conversation = $this->conversation(course: $empty);

        $this->ask($conversation, 'Khóa chính là gì?')->assertCreated()
            ->assertJsonPath('data.context_found', false)
            ->assertJsonPath('data.assistant_message.content', CourseChatService::NO_MATERIAL_ANSWER);
        Http::assertNothingSent();
    }

    public function test_context_excludes_other_courses_retired_video_and_deleted_materials(): void
    {
        $this->fakeAnswer();
        // Học liệu của khóa khác (sinh viên cũng ghi danh) – không được lẫn vào
        $otherCourse = Course::factory()->published()->create();
        $this->material('Khóa chính – khóa khác', 'BÍ MẬT KHÓA KHÁC: khóa chính của khóa học khác.', $otherCourse);
        $this->enroll($this->student, $otherCourse);
        // Tạo hội thoại trước khi thêm học liệu bị loại (enrolled_at cố định ở setUp)
        $conversation = $this->conversation();

        // Thu hồi trước khi ghi danh → bị ẩn với enrollment này
        $this->material('Khóa chính – đã thu hồi', 'NỘI DUNG THU HỒI: khóa chính cũ.', attributes: [
            'retired_at' => now()->subDay(), 'retired_by' => User::factory()->admin()->create()->id, 'retired_reason' => 'Lỗi',
        ]);
        // Video có content – không phải học liệu văn bản
        $video = $this->material('Khóa chính – video', 'NỘI DUNG VIDEO: khóa chính.');
        Document::query()->whereKey($video->document_id)->update(['material_type' => 'video']);
        // Tài liệu đã xóa mềm
        $deleted = $this->material('Khóa chính – đã xóa', 'NỘI DUNG ĐÃ XÓA: khóa chính.');
        Document::query()->whereKey($deleted->document_id)->update(['deleted_at' => now()]);
        // Tài liệu cá nhân của chính sinh viên – không thuộc khóa học
        Document::factory()->for($this->student)->create(['title' => 'Khóa chính cá nhân', 'content' => 'NỘI DUNG CÁ NHÂN: khóa chính.']);

        $this->ask($conversation, 'Khóa chính là gì?')->assertCreated()
            ->assertJsonPath('data.assistant_message.sources', [['document_id' => $this->material->document_id, 'title' => 'Chương 1 – Khóa chính']]);

        $prompt = $this->sentPrompt();
        foreach (['BÍ MẬT KHÓA KHÁC', 'NỘI DUNG THU HỒI', 'NỘI DUNG VIDEO', 'NỘI DUNG ĐÃ XÓA', 'NỘI DUNG CÁ NHÂN'] as $leak) {
            $this->assertStringNotContainsString($leak, $prompt);
        }
    }

    public function test_material_retired_after_enrollment_stays_available(): void
    {
        $this->fakeAnswer();
        $late = $this->material('Chỉ mục', 'Chỉ mục giúp truy vấn nhanh hơn.', attributes: [
            'retired_at' => now()->addDay(), 'retired_by' => User::factory()->admin()->create()->id, 'retired_reason' => 'Cập nhật',
        ]);
        $conversation = $this->conversation();

        $this->ask($conversation, 'Chỉ mục giúp gì?')->assertCreated()
            ->assertJsonPath('data.assistant_message.sources', [['document_id' => $late->document_id, 'title' => 'Chỉ mục']]);
    }

    public function test_cannot_ask_in_other_users_conversation(): void
    {
        Http::fake();
        $conversation = $this->conversation();
        $intruder = User::factory()->create();
        $this->enroll($intruder, $this->course);

        $this->ask($conversation, 'Khóa chính là gì?', $intruder)->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy cuộc trò chuyện.');
        Http::assertNothingSent();
        $this->assertSame(0, AiMessage::query()->count());
    }

    public function test_cannot_ask_after_enrollment_is_gone(): void
    {
        Http::fake();
        $conversation = $this->conversation();
        Enrollment::query()->where('user_id', $this->student->id)->delete();

        $this->ask($conversation, 'Khóa chính là gì?')->assertForbidden()->assertJsonPath('code', 'chat_enrollment_required');
        Http::assertNothingSent();
        $this->assertSame(0, AiMessage::query()->count());
    }

    public function test_message_validation(): void
    {
        Http::fake();
        $conversation = $this->conversation();

        $this->ask($conversation, '')->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->ask($conversation, str_repeat('a', CourseChatService::MAX_QUESTION_CHARS + 1))->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->as($this->student)->postJson(self::BASE."/{$conversation->id}/messages", ['content' => ['x']])
            ->assertUnprocessable()->assertJsonValidationErrors('content');
        Http::assertNothingSent();
        $this->assertSame(0, AiMessage::query()->count());
    }

    public function test_whitespace_only_question_is_rejected(): void
    {
        Http::fake();
        $conversation = $this->conversation();

        $this->ask($conversation, "   \n  ")->assertUnprocessable();
        $this->assertSame(0, AiMessage::query()->count());
    }

    public function test_ask_is_throttled(): void
    {
        Http::fake();
        $conversation = $this->conversation();
        for ($i = 0; $i < 10; $i++) {
            $this->ask($conversation, 'Thuật toán Dijkstra?')->assertCreated();
        }

        $this->ask($conversation, 'Thuật toán Dijkstra?')->assertTooManyRequests();
        $this->assertSame(20, AiMessage::query()->count());
    }

    // ---------- Lỗi AI: không lưu tin nhắn nào ----------

    /** @return array<string, array{0: \Closure, 1: int, 2: string}> */
    public static function aiFailures(): array
    {
        $completion = fn (mixed $message) => Http::response(['choices' => [['index' => 0, 'message' => $message]]]);

        return [
            'timeout' => [fn () => throw new ConnectionException('timed out'), 504, 'ai_timeout'],
            'provider 401' => [fn () => Http::response(['error' => ['message' => 'bad key sk-xxx']], 401), 502, 'ai_provider_error'],
            'provider 404' => [fn () => Http::response(['error' => 'model not found'], 404), 502, 'ai_provider_error'],
            'provider 429' => [fn () => Http::response(['error' => 'quota'], 429), 503, 'ai_provider_busy'],
            'provider 500' => [fn () => Http::response('oops', 500), 502, 'ai_provider_error'],
            'empty content' => [fn () => $completion(['role' => 'assistant', 'content' => '   ']), 502, 'ai_invalid_output'],
            'refusal' => [fn () => $completion(['role' => 'assistant', 'content' => null, 'refusal' => 'no']), 502, 'ai_invalid_output'],
            'no choices' => [fn () => Http::response(['choices' => []]), 502, 'ai_invalid_output'],
        ];
    }

    #[DataProvider('aiFailures')]
    public function test_ai_failure_saves_nothing(\Closure $response, int $status, string $code): void
    {
        $conversation = $this->conversation();
        $before = $conversation->fresh()->updated_at;
        Http::fake([self::OPENAI_URL => $response]);

        $this->travel(5)->minutes();
        $result = $this->ask($conversation, 'Khóa chính là gì?')->assertStatus($status)->assertJsonPath('code', $code);

        $this->assertStringNotContainsString('sk-xxx', $result->getContent());
        $this->assertStringNotContainsString('test-key-not-real', $result->getContent());
        $this->assertSame(0, AiMessage::query()->count(), 'Không lưu tin nhắn user lẫn assistant khi AI lỗi');
        $this->assertEquals($before, $conversation->fresh()->updated_at);
        if ($code !== 'ai_timeout') { // lỗi kết nối không được ghi nhận là request đã gửi
            Http::assertSentCount(1);
        }
    }

    public function test_ai_not_configured_saves_nothing(): void
    {
        config(['services.openai.api_key' => '']);
        Http::fake();
        $conversation = $this->conversation();

        $this->ask($conversation, 'Khóa chính là gì?')->assertStatus(503)->assertJsonPath('code', 'ai_not_configured');
        Http::assertNothingSent();
        $this->assertSame(0, AiMessage::query()->count());
    }

    public function test_long_answer_is_truncated(): void
    {
        $this->fakeAnswer(str_repeat('a', 13000));
        $conversation = $this->conversation();

        $content = $this->ask($conversation, 'Khóa chính là gì?')->assertCreated()->json('data.assistant_message.content');
        $this->assertSame(12001, mb_strlen($content));
    }

    // ---------- Retriever ----------

    public function test_retriever_limits_context_and_prefers_matching_chunks(): void
    {
        $course = Course::factory()->published()->create();
        $paragraph = fn (string $topic, int $i) => "Đoạn {$i}: ".str_repeat("{$topic} ", 150);
        $body = implode("\n\n", array_map(fn (int $i) => $paragraph($i % 3 === 0 ? 'chuẩn hóa' : 'giao dịch', $i), range(1, 60)));
        $first = $this->material('Tài liệu dài', $body, $course);
        $this->material('Tài liệu không liên quan', 'Mạng máy tính dùng giao thức TCP.', $course);
        $enrollment = $this->enroll($this->student, $course);

        $context = app(CourseChatContextRetriever::class)->retrieve($this->student, $course, $enrollment, 'Chuẩn hóa dữ liệu là gì?');

        $this->assertFalse($context->isEmpty());
        $this->assertLessThanOrEqual(CourseChatContextRetriever::MAX_CONTEXT_CHARS, mb_strlen($context->text));
        $this->assertSame([['document_id' => $first->document_id, 'title' => 'Tài liệu dài']], $context->sources);
        $this->assertStringContainsString('chuẩn hóa', $context->text);
        $this->assertStringNotContainsString('giao dịch giao dịch giao dịch giao dịch giao dịch', $context->text, 'Đoạn không khớp không được chọn');
        $this->assertSame(2, $context->readyDocumentCount);
    }

    public function test_retriever_matches_without_accents_and_keeps_meaningful_short_words(): void
    {
        $course = Course::factory()->published()->create();
        $doc = $this->material('Toán rời rạc', 'Toán rời rạc nghiên cứu các cấu trúc đếm được.', $course);
        $enrollment = $this->enroll($this->student, $course);
        $retriever = app(CourseChatContextRetriever::class);

        $this->assertSame($doc->document_id, $retriever->retrieve($this->student, $course, $enrollment, 'toan roi rac la gi')->sources[0]['document_id'] ?? null);
        $this->assertTrue($retriever->retrieve($this->student, $course, $enrollment, 'Tài liệu là gì?')->isEmpty(), 'Chỉ có từ chung chung → không khớp');
        // Có dấu → so khớp nguyên dấu: "rác" không khớp "rạc", "đếm" khớp "đếm"
        $this->assertTrue($retriever->retrieve($this->student, $course, $enrollment, 'Thu gom rác thải?')->isEmpty());
        $this->assertFalse($retriever->retrieve($this->student, $course, $enrollment, 'Cấu trúc đếm được?')->isEmpty());
    }
}
