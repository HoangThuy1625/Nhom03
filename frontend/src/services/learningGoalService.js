import { InvalidResponseError } from './apiError'
import http from './http'

/**
 * Mục tiêu học tập cá nhân (backend ANALYTICS-GOALS-A: auth:sanctum + role:student; mục tiêu của người khác → 404).
 *
 *   GET    /student/learning-goals            → 200 { data: Goal[] }
 *   POST   /student/learning-goals            { goal, start_date, end_date }           → 201 { data: Goal }
 *   PATCH  /student/learning-goals/{id}       { goal?, start_date?, end_date?, status? } → 200 { data: Goal }
 *   DELETE /student/learning-goals/{id}       → 204
 *
 * Goal: { id, goal, start_date, end_date, status: in_progress|done|cancelled, is_overdue, days_left|null }
 */
export const LEARNING_GOALS_ENDPOINT = '/student/learning-goals'
export const LEARNING_GOAL_STATUSES = Object.freeze(['in_progress', 'done', 'cancelled'])
export const GOAL_MAX_LENGTH = 255

/** Tên field API → field giao diện (dùng cho normalizeApiError) */
export const GOAL_FIELD_MAP = Object.freeze({
  goal: 'goal',
  start_date: 'startDate',
  end_date: 'endDate',
  status: 'status',
})

const isDateString = (value) => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)

function toGoal(raw) {
  if (
    !raw ||
    typeof raw !== 'object' ||
    !Number.isInteger(raw.id) ||
    typeof raw.goal !== 'string' ||
    !isDateString(raw.start_date) ||
    !isDateString(raw.end_date) ||
    !LEARNING_GOAL_STATUSES.includes(raw.status)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    goal: raw.goal,
    startDate: raw.start_date,
    endDate: raw.end_date,
    status: raw.status,
    isOverdue: raw.is_overdue === true,
    daysLeft: Number.isInteger(raw.days_left) ? raw.days_left : null,
  }
}

function unwrapGoal(body) {
  return toGoal(body?.data)
}

export async function listMyGoals() {
  const { data: body } = await http.get(LEARNING_GOALS_ENDPOINT)
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toGoal)
}

/** @param {{ goal: string, startDate: string, endDate: string }} input */
export async function createGoal({ goal, startDate, endDate }) {
  const { data: body } = await http.post(LEARNING_GOALS_ENDPOINT, {
    goal,
    start_date: startDate,
    end_date: endDate,
  })
  return unwrapGoal(body)
}

/** @param {number} id @param {{ goal?: string, startDate?: string, endDate?: string, status?: string }} changes */
export async function updateGoal(id, changes) {
  const payload = {}
  if (changes.goal !== undefined) payload.goal = changes.goal
  if (changes.startDate !== undefined) payload.start_date = changes.startDate
  if (changes.endDate !== undefined) payload.end_date = changes.endDate
  if (changes.status !== undefined) payload.status = changes.status
  const { data: body } = await http.patch(`${LEARNING_GOALS_ENDPOINT}/${id}`, payload)
  return unwrapGoal(body)
}

export async function deleteGoal(id) {
  await http.delete(`${LEARNING_GOALS_ENDPOINT}/${id}`)
}
