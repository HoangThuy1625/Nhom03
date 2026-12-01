import { InvalidResponseError } from './apiError'
import http from './http'

/**
 * API chứng chỉ của sinh viên (backend P0.3-3C: auth:sanctum + role:student + CertificatePolicy). Chỉ đọc – không có
 * API sửa/xóa/thu hồi/khôi phục, không tải file (sinh viên in trang chứng chỉ bằng trình duyệt).
 *
 *   GET /student/certificates       → 200 { data: Certificate[] }  (chỉ chứng chỉ đang hiệu lực – issued – của CHÍNH
 *                                      người gọi, mới cấp trước; không phân trang)
 *   GET /student/certificates/{id}  → 200 { data: Certificate } | 404 (không tồn tại hoặc của người khác – như nhau)
 *
 * Certificate: { id, course_id, certificate_code, status: issued|revoked, course_title, student_name, final_score,
 *   learning_material_percent, issued_at, revoked_at }. Chứng chỉ revoked: student_name/final_score/percent = null –
 *   KHÔNG được hiển thị như chứng chỉ còn hiệu lực.
 * Tóm tắt trong enrollment (StudentEnrollmentResource.certificate): { id, status, issued_at, revoked_at } | null.
 */
export const STUDENT_CERTIFICATES_ENDPOINT = '/student/certificates'
export const CERTIFICATE_STATUSES = Object.freeze(['issued', 'revoked'])

const isPositiveInteger = (value) => Number.isInteger(value) && value > 0
const isText = (value) => typeof value === 'string' && value.trim() !== ''

/**
 * Tóm tắt chứng chỉ kèm enrollment. undefined = phản hồi không kèm thông tin (giữ nguyên để nơi dùng phân biệt);
 * null = chưa có chứng chỉ; dữ liệu không hợp lệ → null (không hiển thị nút xem, không đoán).
 */
export function toCertificateSummary(raw) {
  if (raw === undefined) return undefined
  if (!raw || !isPositiveInteger(raw.id) || !CERTIFICATE_STATUSES.includes(raw.status)) return null
  return {
    id: raw.id,
    status: raw.status,
    issuedAt: raw.issued_at ?? null,
    revokedAt: raw.revoked_at ?? null,
  }
}

/** Chỉ chứng chỉ đang hiệu lực mới có nút/liên kết "Xem chứng chỉ". */
export function isViewableCertificate(summary) {
  return Boolean(summary) && summary.status === 'issued' && isPositiveInteger(summary.id)
}

function toCertificate(raw) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    !CERTIFICATE_STATUSES.includes(raw.status) ||
    !isText(raw.certificate_code) ||
    typeof raw.course_title !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  const issued = raw.status === 'issued'
  if (
    issued &&
    (!isText(raw.student_name) ||
      typeof raw.final_score !== 'string' ||
      !Number.isInteger(raw.learning_material_percent))
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    courseId: raw.course_id ?? null,
    code: raw.certificate_code,
    status: raw.status,
    courseTitle: raw.course_title,
    // Nội dung in được chỉ có khi chứng chỉ còn hiệu lực
    studentName: issued ? raw.student_name : null,
    finalScore: issued ? raw.final_score : null,
    learningMaterialPercent: issued ? raw.learning_material_percent : null,
    issuedAt: raw.issued_at ?? null,
    revokedAt: raw.revoked_at ?? null,
  }
}

export async function listMyCertificates() {
  const { data: body } = await http.get(STUDENT_CERTIFICATES_ENDPOINT)
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  // Phòng thủ: dù backend chỉ trả issued, danh sách "đang hiệu lực" không bao giờ hiển thị chứng chỉ đã thu hồi
  return body.data.map(toCertificate).filter((certificate) => certificate.status === 'issued')
}

export async function getMyCertificate(id) {
  const { data: body } = await http.get(
    `${STUDENT_CERTIFICATES_ENDPOINT}/${encodeURIComponent(id)}`,
  )
  const certificate = toCertificate(body?.data)
  if (String(certificate.id) !== String(id)) throw new InvalidResponseError()
  return certificate
}

/** Điểm cuối "86.67" → "86,67"; "80.00" → "80" (hiển thị, không làm tròn lại) */
export function formatFinalScore(value) {
  if (typeof value !== 'string' || !/^\d{1,3}(\.\d{1,2})?$/.test(value)) return '—'
  const [whole, fraction = ''] = value.split('.')
  const trimmed = fraction.replace(/0+$/, '')
  return trimmed ? `${whole},${trimmed}` : whole
}
