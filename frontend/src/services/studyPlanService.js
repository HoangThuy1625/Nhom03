import { InvalidResponseError } from './apiError'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * Lộ trình học cá nhân hóa do AI tạo (backend ROADMAP-B: auth:sanctum + role:student; lộ trình của người khác → 404).
 *
 *   GET    /student/study-plans                       → 200 { data: PlanSummary[], meta }
 *   GET    /student/study-plans/{id}                  → 200 { data: Plan }
 *   POST   /student/study-plans                       { subject, course_id?, level, duration_weeks, hours_per_week, focus? }
 *                                                     → 201 { data: Plan }  (gọi AI một lần ở backend)
 *   PATCH  /student/study-plans/{id}/tasks/{taskId}   { done }  → 200 { data: Plan }
 *   DELETE /student/study-plans/{id}                  → 204
 *
 * Lỗi tạo: 422 (dữ liệu / khóa học chưa ghi danh / đủ số lộ trình), 409 (đang tạo), 429 (hết lượt trong 24 giờ hoặc
 * gửi quá nhanh), 503 ai_not_configured / ai_provider_busy, 504 ai_timeout, 502 ai_provider_error / ai_invalid_output.
 */
export const STUDY_PLANS_ENDPOINT = '/student/study-plans'
export const STUDY_PLAN_LEVELS = Object.freeze(['beginner', 'intermediate', 'advanced'])
export const STUDY_PLAN_TASK_TYPES = Object.freeze([
  'study',
  'practice',
  'review',
  'quiz',
  'project',
])
export const STUDY_PLAN_LIMITS = Object.freeze({
  subjectMax: 150,
  focusMax: 500,
  minWeeks: 1,
  maxWeeks: 16,
  minHours: 1,
  maxHours: 40,
})

/** AI có thể mất vài chục giây (backend timeout tối đa 90 giây) – vượt timeout chung 30 giây của http.js */
export const STUDY_PLAN_GENERATION_TIMEOUT_MS = 120 * 1000

/** Tên field API → field giao diện (dùng cho normalizeApiError) */
export const STUDY_PLAN_FIELD_MAP = Object.freeze({
  subject: 'subject',
  course_id: 'courseId',
  level: 'level',
  duration_weeks: 'durationWeeks',
  hours_per_week: 'hoursPerWeek',
  focus: 'focus',
})

const isNonNegativeInt = (value) => Number.isInteger(value) && value >= 0
const isPositiveInt = (value) => Number.isInteger(value) && value > 0
const optionalString = (value) => (typeof value === 'string' ? value : null)

function toProgress(raw) {
  if (
    !raw ||
    !isNonNegativeInt(raw.done) ||
    !isNonNegativeInt(raw.total) ||
    raw.done > raw.total ||
    !isNonNegativeInt(raw.percent) ||
    raw.percent > 100
  ) {
    throw new InvalidResponseError()
  }
  return { done: raw.done, total: raw.total, percent: raw.percent }
}

function toRef(raw) {
  if (raw == null) return null
  if (
    typeof raw !== 'object' ||
    !['material', 'quiz'].includes(raw.kind) ||
    !isPositiveInt(raw.id) ||
    !isPositiveInt(raw.course_id)
  ) {
    throw new InvalidResponseError()
  }
  return {
    kind: raw.kind,
    id: raw.id,
    courseId: raw.course_id,
    title: optionalString(raw.title) ?? '',
  }
}

function toTask(raw) {
  if (
    !raw ||
    typeof raw.id !== 'string' ||
    typeof raw.title !== 'string' ||
    !STUDY_PLAN_TASK_TYPES.includes(raw.type) ||
    !isPositiveInt(raw.minutes)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    title: raw.title,
    description: optionalString(raw.description) ?? '',
    type: raw.type,
    minutes: raw.minutes,
    ref: toRef(raw.ref),
    done: raw.done === true,
    doneAt: optionalString(raw.done_at),
  }
}

function toStage(raw) {
  if (
    !raw ||
    typeof raw.id !== 'string' ||
    typeof raw.title !== 'string' ||
    !isPositiveInt(raw.week_start) ||
    !isPositiveInt(raw.week_end) ||
    raw.week_start > raw.week_end ||
    !Array.isArray(raw.tasks)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    title: raw.title,
    weekStart: raw.week_start,
    weekEnd: raw.week_end,
    objective: optionalString(raw.objective) ?? '',
    tasks: raw.tasks.map(toTask),
  }
}

function toBasis(raw) {
  if (raw == null || typeof raw !== 'object') return null
  if (raw.mode === 'course') {
    return {
      mode: 'course',
      courseTitle: optionalString(raw.course_title) ?? '',
      materialPercent: Number.isInteger(raw.material_percent) ? raw.material_percent : null,
      materialsCompleted: isNonNegativeInt(raw.materials_completed) ? raw.materials_completed : 0,
      materialsTotal: isNonNegativeInt(raw.materials_total) ? raw.materials_total : 0,
      quizzes: Array.isArray(raw.quizzes)
        ? raw.quizzes.map((quiz) => ({
            title: optionalString(quiz?.title) ?? '',
            bestScore: typeof quiz?.best_score === 'number' ? quiz.best_score : null,
            attempts: isNonNegativeInt(quiz?.attempts) ? quiz.attempts : 0,
          }))
        : [],
      weakQuestionCount: isNonNegativeInt(raw.weak_question_count) ? raw.weak_question_count : 0,
    }
  }
  return {
    mode: 'subject',
    coursesConsidered: isNonNegativeInt(raw.courses_considered) ? raw.courses_considered : 0,
  }
}

function toPlanSummary(raw) {
  if (
    !raw ||
    typeof raw !== 'object' ||
    !isPositiveInt(raw.id) ||
    typeof raw.subject !== 'string' ||
    !STUDY_PLAN_LEVELS.includes(raw.level) ||
    !isPositiveInt(raw.duration_weeks) ||
    typeof raw.created_at !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  const course =
    raw.course && isPositiveInt(raw.course.id)
      ? { id: raw.course.id, title: optionalString(raw.course.title) ?? '' }
      : null
  return {
    id: raw.id,
    subject: raw.subject,
    level: raw.level,
    durationWeeks: raw.duration_weeks,
    hoursPerWeek: isPositiveInt(raw.hours_per_week) ? raw.hours_per_week : null,
    focus: optionalString(raw.focus),
    course,
    overview: optionalString(raw.overview) ?? '',
    progress: toProgress(raw.progress),
    createdAt: raw.created_at,
  }
}

function toPlan(raw) {
  const summary = toPlanSummary(raw)
  if (!Array.isArray(raw.stages) || !Array.isArray(raw.tips)) throw new InvalidResponseError()
  return {
    ...summary,
    basis: toBasis(raw.basis),
    stages: raw.stages.map(toStage),
    tips: raw.tips.filter((tip) => typeof tip === 'string'),
  }
}

export async function listMyStudyPlans() {
  const { data: body } = await http.get(STUDY_PLANS_ENDPOINT)
  if (!Array.isArray(body?.data) || !body.meta || typeof body.meta !== 'object') {
    throw new InvalidResponseError()
  }
  return {
    items: body.data.map(toPlanSummary),
    maxPlans: isPositiveInt(body.meta.max_plans) ? body.meta.max_plans : null,
    dailyLimit: isPositiveInt(body.meta.daily_limit) ? body.meta.daily_limit : null,
    remainingGenerations: isNonNegativeInt(body.meta.remaining_generations)
      ? body.meta.remaining_generations
      : null,
  }
}

export async function getStudyPlan(id) {
  const { data: body } = await http.get(`${STUDY_PLANS_ENDPOINT}/${encodeURIComponent(id)}`)
  return toPlan(body?.data)
}

/**
 * @param {{ subject: string, courseId: number|null, level: string, durationWeeks: number, hoursPerWeek: number, focus: string }} input
 */
export async function generateStudyPlan(input) {
  await ensureCsrf()
  const payload = {
    subject: input.subject,
    level: input.level,
    duration_weeks: input.durationWeeks,
    hours_per_week: input.hoursPerWeek,
  }
  if (input.courseId != null) payload.course_id = input.courseId
  if (input.focus) payload.focus = input.focus
  const { data: body } = await http.post(STUDY_PLANS_ENDPOINT, payload, {
    timeout: STUDY_PLAN_GENERATION_TIMEOUT_MS,
  })
  return toPlan(body?.data)
}

export async function setStudyPlanTaskDone(planId, taskId, done) {
  await ensureCsrf()
  const { data: body } = await http.patch(
    `${STUDY_PLANS_ENDPOINT}/${encodeURIComponent(planId)}/tasks/${encodeURIComponent(taskId)}`,
    { done },
  )
  return toPlan(body?.data)
}

export async function deleteStudyPlan(id) {
  await ensureCsrf()
  await http.delete(`${STUDY_PLANS_ENDPOINT}/${encodeURIComponent(id)}`)
}
