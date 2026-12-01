<?php

namespace App\Http\Resources\Student;

use App\Models\EnrollmentDocumentProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Trạng thái hoàn thành một học liệu của CHÍNH sinh viên (P2-3). Không có enrollment_id, user_id hay cột video.
 *
 * @mixin EnrollmentDocumentProgress
 */
class MaterialCompletionResource extends JsonResource
{
    public function __construct(EnrollmentDocumentProgress $resource, private readonly bool $countsTowardProgress)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'document_id' => $this->document_id,
            'is_completed' => $this->is_completed,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'completion_method' => $this->completion_method,
            'counts_toward_progress' => $this->countsTowardProgress,
        ];
    }
}
