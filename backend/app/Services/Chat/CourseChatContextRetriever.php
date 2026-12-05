<?php

namespace App\Services\Chat;

use App\Enums\DocumentScope;
use App\Enums\MaterialType;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Lấy ngữ cảnh học liệu cho trợ lý AI (CHATBOT-MVP) – KHÔNG dùng embeddings/vector database.
 *
 * 1. Học liệu được phép: liên kết của CHÍNH khóa học, cùng điều kiện với API học liệu của sinh viên
 *    (CourseDocument::visibleToEnrollment, tài liệu scope course chưa xóa mềm) và kiểm tra lại bằng
 *    CourseDocumentPolicy::view cho từng liên kết. Không nhận document_id từ client.
 * 2. Chỉ tài liệu không phải video, đã trích xuất văn bản (contentState = text, tức content khác NULL và khác rỗng).
 * 3. Chia văn bản thành đoạn ≤ CHUNK_CHARS ký tự (theo đoạn văn, cắt cứng khi quá dài).
 * 4. Chấm điểm bằng từ khóa, không phân biệt hoa thường; bỏ từ dừng; cụm hai từ liền nhau được cộng thêm (tiếng Việt
 *    nhiều từ ghép); tiêu đề học liệu khớp cũng được cộng. Câu hỏi CÓ DẤU → so khớp nguyên dấu (tránh "động" khớp nhầm
 *    "dòng"); câu hỏi gõ không dấu, hoặc văn bản ở dạng dấu tách rời (NFD – máy chủ không có ext-intl để chuẩn hóa)
 *    → so khớp không dấu. Câu hỏi trước trong hội thoại được tính với trọng số thấp hơn (hỗ trợ câu hỏi nối tiếp).
 * 5. Lấy các đoạn điểm > 0, điểm cao trước, tổng ≤ MAX_CONTEXT_CHARS ký tự (kể cả tiêu đề nguồn); trình bày theo thứ tự
 *    học liệu trong khóa học.
 */
class CourseChatContextRetriever
{
    public const MAX_CONTEXT_CHARS = 12000;

    public const CHUNK_CHARS = 1200;

    /** Chỉ đọc tối đa ngần này ký tự đầu của mỗi tài liệu (văn bản trích xuất có thể vài MB) */
    public const MAX_DOCUMENT_CHARS = 200000;

    public const MAX_DOCUMENTS = 50;

    private const PREVIOUS_QUESTION_WEIGHT = 0.5;

    /** Tiêu đề chỉ tự đưa học liệu vào ngữ cảnh khi khớp đủ mạnh (≥ một cụm hai từ), không chỉ một từ chung chung */
    private const MIN_TITLE_ONLY_SCORE = 1.0;

    /**
     * Cụm từ chung chung của câu hỏi (so khớp CÒN DẤU, trước khi tách từ) – không mang nghĩa tra cứu.
     */
    private const STOP_PHRASES = [
        'tài liệu', 'học liệu', 'khóa học', 'khoá học', 'bài học', 'nội dung', 'câu hỏi', 'trả lời', 'giải thích',
        'cho biết', 'là gì', 'như thế nào', 'thế nào', 'vui lòng', 'bao nhiêu', 'tại sao', 'vì sao',
    ];

    /**
     * Từ dừng tiếng Việt (CÒN DẤU – lọc trước khi bỏ dấu để không xóa nhầm "cơ", "rời", "mã", "đa", "dạng"...) và
     * tiếng Anh.
     */
    private const STOPWORDS = [
        'là', 'gì', 'của', 'và', 'các', 'những', 'một', 'có', 'không', 'được', 'cho', 'với', 'trong', 'này', 'đó', 'thì',
        'mà', 'để', 'khi', 'nào', 'sao', 'thế', 'như', 'tại', 'về', 'từ', 'đến', 'ở', 'hay', 'hoặc', 'nhé', 'ạ', 'ơi',
        'bạn', 'mình', 'tôi', 'em', 'giúp', 'hãy', 'xin', 'biết', 'nếu', 'rõ', 'hơn', 'thêm', 'nữa', 'vậy', 'rồi', 'đã',
        'sẽ', 'đang', 'cần', 'phải', 'nên', 'rất', 'quá', 'làm', 'gồm', 'nói', 'ra', 'lại', 'đi', 'thử', 'nhỉ', 'chứ',
        'chỉ', 'mấy', 'ai', 'đâu', 'bị', 'vào', 'trên', 'dưới', 'sau', 'trước', 'còn', 'cũng', 'nhưng', 'vì',
        'what', 'is', 'are', 'the', 'of', 'and', 'or', 'to', 'in', 'on', 'for', 'how', 'why', 'does', 'do', 'an',
        'with', 'about', 'please', 'explain',
    ];

    public function retrieve(User $student, Course $course, Enrollment $enrollment, string $question, ?string $previousQuestion = null): ChatContext
    {
        $documents = $this->readyDocuments($student, $course, $enrollment);
        if ($documents === []) {
            return new ChatContext('', [], 0);
        }

        $terms = $this->terms($question, 1.0);
        if ($previousQuestion !== null && trim($previousQuestion) !== '') {
            foreach ($this->terms($previousQuestion, self::PREVIOUS_QUESTION_WEIGHT) as $key => $term) {
                $terms[$key] ??= $term;
            }
        }
        if ($terms === []) {
            return new ChatContext('', [], count($documents));
        }
        $questionAccented = collect($terms)->contains(fn (array $term) => $term['exact'] !== $term['folded']);

        // Chấm điểm mọi đoạn
        $candidates = [];
        foreach ($documents as $order => $document) {
            $exact = $questionAccented && ! preg_match('/\p{Mn}/u', $document['title'].$document['body']);
            $titleScore = $this->score($document['title'], $terms, $exact) * 0.5;
            foreach ($this->chunks($document['body']) as $index => $chunk) {
                $score = $this->score($chunk, $terms, $exact);
                if ($score > 0 || $titleScore >= self::MIN_TITLE_ONLY_SCORE) {
                    $candidates[] = ['order' => $order, 'index' => $index, 'text' => $chunk, 'score' => $score + $titleScore];
                }
            }
        }
        if ($candidates === []) {
            return new ChatContext('', [], count($documents));
        }

        // Điểm cao trước (hòa: theo thứ tự học liệu và vị trí đoạn); dừng khi vượt giới hạn ký tự
        usort($candidates, fn (array $a, array $b) => [$b['score'], $a['order'], $a['index']] <=> [$a['score'], $b['order'], $b['index']]);
        $selected = [];
        $used = 0;
        foreach ($candidates as $candidate) {
            // Chi phí ước lượng ≥ thực tế: mỗi đoạn + 2 (dấu ngăn), mỗi học liệu mới + tiêu đề + 3 (xuống dòng, ngăn)
            $header = isset($selected[$candidate['order']]) ? 0 : mb_strlen($this->header(99, $documents[$candidate['order']]['title'])) + 3;
            $cost = mb_strlen($candidate['text']) + 2 + $header;
            if ($used + $cost > self::MAX_CONTEXT_CHARS) {
                continue;
            }
            $selected[$candidate['order']][$candidate['index']] = $candidate['text'];
            $used += $cost;
        }
        if ($selected === []) {
            return new ChatContext('', [], count($documents));
        }

        ksort($selected);
        $parts = [];
        $sources = [];
        foreach ($selected as $order => $chunks) {
            ksort($chunks);
            $sources[] = ['document_id' => $documents[$order]['id'], 'title' => $documents[$order]['title']];
            $parts[] = $this->header(count($sources), $documents[$order]['title'])."\n".implode("\n\n", $chunks);
        }

        return new ChatContext(implode("\n\n", $parts), $sources, count($documents));
    }

    /**
     * Học liệu được phép và đã có văn bản, theo thứ tự trong khóa học.
     *
     * @return list<array{id: int, title: string, body: string}>
     */
    private function readyDocuments(User $student, Course $course, Enrollment $enrollment): array
    {
        $links = CourseDocument::query()
            ->where('course_id', $course->id)
            ->visibleToEnrollment($enrollment)
            ->whereHas('document', fn (Builder $q) => $q
                ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
                ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value)
                ->where($q->getModel()->qualifyColumn('material_type'), '<>', MaterialType::Video->value))
            ->with(['document' => fn ($q) => $q->select(Document::LIGHT_COLUMNS)])
            ->orderBy('sort_order')->orderBy('id')
            ->limit(self::MAX_DOCUMENTS)
            ->get()
            ->filter(fn (CourseDocument $link) => Gate::forUser($student)->allows('view', $link));
        if ($links->isEmpty()) {
            return [];
        }

        $ids = $links->pluck('document_id')->all();
        $bodies = Document::query()->toBase()
            ->whereIn('id', $ids)
            ->whereNotNull('content')
            ->where('content', '<>', '')
            ->selectRaw('id, substr(content, 1, ?) as body', [self::MAX_DOCUMENT_CHARS])
            ->pluck('body', 'id');

        $documents = [];
        foreach ($links as $link) {
            $body = $bodies[$link->document_id] ?? null;
            if (! is_string($body) || trim($body) === '') {
                continue;
            }
            $documents[] = ['id' => (int) $link->document_id, 'title' => (string) $link->document->title, 'body' => $body];
        }

        return $documents;
    }

    /**
     * Từ khóa (một từ và cụm hai từ liền nhau), mỗi từ khóa có dạng nguyên dấu và không dấu.
     *
     * @return array<string, array{exact: string, folded: string, weight: float}> khóa = dạng nguyên dấu
     */
    private function terms(string $text, float $weight): array
    {
        $lower = ' '.mb_strtolower($text).' ';
        foreach (self::STOP_PHRASES as $phrase) {
            $lower = str_replace($phrase, ' ', $lower);
        }
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $lower) ?: [] as $word) {
            if (mb_strlen($word) < 2 || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            $folded = self::normalize($word);
            if ($folded !== '' && ! str_contains($folded, ' ')) {
                $words[] = ['exact' => $word, 'folded' => $folded];
            }
        }
        $terms = [];
        foreach ($words as $i => $word) {
            $terms[$word['exact']] ??= $word + ['weight' => $weight];
            if (isset($words[$i + 1])) {
                // cụm hai từ: khớp chặt hơn
                $next = $words[$i + 1];
                $terms[$word['exact'].' '.$next['exact']] ??= [
                    'exact' => $word['exact'].' '.$next['exact'],
                    'folded' => $word['folded'].' '.$next['folded'],
                    'weight' => $weight * 2,
                ];
            }
        }

        return array_slice($terms, 0, 60, true);
    }

    /**
     * @param  array<string, array{exact: string, folded: string, weight: float}>  $terms
     */
    private function score(string $text, array $terms, bool $exact): float
    {
        $padded = ' '.($exact ? self::normalizeExact($text) : self::normalize($text)).' ';
        $score = 0.0;
        foreach ($terms as $term) {
            $count = substr_count($padded, ' '.($exact ? $term['exact'] : $term['folded']).' ');
            if ($count > 0) {
                $score += min($count, 3) * $term['weight'];
            }
        }

        return $score;
    }

    /**
     * Cắt văn bản thành các đoạn ≤ CHUNK_CHARS, ưu tiên ranh giới đoạn văn.
     *
     * @return list<string>
     */
    private function chunks(string $body): array
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $paragraphs = preg_split('/\n\s*\n/u', $body) ?: [];
        $chunks = [];
        $current = '';
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim(preg_replace('/[ \t]+/u', ' ', $paragraph) ?? '');
            if ($paragraph === '') {
                continue;
            }
            while (mb_strlen($paragraph) > self::CHUNK_CHARS) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                $chunks[] = mb_substr($paragraph, 0, self::CHUNK_CHARS);
                $paragraph = trim(mb_substr($paragraph, self::CHUNK_CHARS));
            }
            if ($current !== '' && mb_strlen($current) + 2 + mb_strlen($paragraph) > self::CHUNK_CHARS) {
                $chunks[] = $current;
                $current = '';
            }
            $current = $current === '' ? $paragraph : $current."\n\n".$paragraph;
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function header(int $number, string $title): string
    {
        return "### [Tài liệu {$number}] {$title}";
    }

    /** Giữ dấu, chữ thường, chỉ giữ chữ/số, khoảng trắng đơn */
    public static function normalizeExact(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    /** Không dấu, chữ thường, chỉ giữ chữ/số, khoảng trắng đơn */
    public static function normalize(string $text): string
    {
        $ascii = Str::lower(Str::ascii($text));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '');
    }
}
