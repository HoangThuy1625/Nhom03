<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\Chat\SendChatMessageRequest;
use App\Http\Requests\Student\Chat\StoreChatConversationRequest;
use App\Http\Resources\Student\Chat\ChatConversationResource;
use App\Http\Resources\Student\Chat\ChatMessageResource;
use App\Models\AiConversation;
use App\Services\Chat\CourseChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Trợ lý AI hỏi đáp học liệu (CHATBOT-MVP; route: auth:sanctum + role:student – admin nhận 403, không có API đọc hội
 * thoại của sinh viên).
 *
 * Quyền: hội thoại chỉ được tìm trong phạm vi user_id của người gọi (của người khác → 404 như không tồn tại); khóa học
 * phải là khóa sinh viên được thấy (CoursePolicy::view) và có enrollment của CHÍNH sinh viên (không → 403
 * chat_enrollment_required). Ngữ cảnh học liệu do máy chủ chọn – client không gửi document_id.
 */
class StudentChatController extends Controller
{
    use ResolvesStudentCourse;

    private const NOT_FOUND = 'Không tìm thấy cuộc trò chuyện.';

    /** Số hội thoại tối đa trả về (mới cập nhật trước) */
    public const LIST_LIMIT = 50;

    public function __construct(
        private readonly CourseChatService $chat,
    ) {}

    /**
     * GET /api/student/chat/conversations
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $conversations = AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->with('course:id,title')
            ->withCount('messages')
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return ChatConversationResource::collection($conversations);
    }

    /**
     * POST /api/student/chat/conversations – { course_id, title? } → 201
     */
    public function store(StoreChatConversationRequest $request): JsonResponse
    {
        $course = $this->findVisibleCourse((string) $request->validated('course_id'));
        $conversation = $this->chat->startConversation($request->user(), $course, $request->validated('title'));
        $conversation->setRelation('course', $course)->loadCount('messages');

        return (new ChatConversationResource($conversation))->response()->setStatusCode(201);
    }

    /**
     * GET /api/student/chat/conversations/{conversation} – hội thoại kèm toàn bộ tin nhắn (cũ trước).
     */
    public function show(Request $request, string $conversation): ChatConversationResource
    {
        $found = $this->ownConversation($request, $conversation);
        $found->load(['course:id,title', 'messages'])->loadCount('messages');

        return new ChatConversationResource($found);
    }

    /**
     * POST /api/student/chat/conversations/{conversation}/messages – { content } → 201 { data: { user_message,
     * assistant_message, context_found } }. AI lỗi → mã lỗi ai_*, không lưu tin nhắn nào.
     */
    public function storeMessage(SendChatMessageRequest $request, string $conversation): JsonResponse
    {
        $found = $this->ownConversation($request, $conversation);
        $course = $this->findVisibleCourse((string) $found->course_id);

        $result = $this->chat->ask($request->user(), $found, $course, (string) $request->validated('content'));

        return response()->json(['data' => [
            'user_message' => new ChatMessageResource($result['user']),
            'assistant_message' => new ChatMessageResource($result['assistant']),
            'context_found' => $result['context_found'],
        ]], 201);
    }

    private function ownConversation(Request $request, string $conversationId): AiConversation
    {
        $id = filter_var(ltrim($conversationId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $conversation = $id === false ? null : AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->whereKey($id)
            ->first();

        return $conversation ?? abort(404, self::NOT_FOUND);
    }
}
