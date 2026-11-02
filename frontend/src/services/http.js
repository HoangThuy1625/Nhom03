import axios from 'axios'

/**
 * HTTP client dùng chung, chỉ gọi tới Laravel REST API.
 * Frontend KHÔNG gọi OpenAI và KHÔNG chứa API key/secret – mọi xử lý AI nằm ở backend.
 * Cơ chế xác thực (Sanctum token hay cookie) và interceptor xử lý 401/422 được thêm ở Sprint 1.
 */
const http = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  timeout: 30000,
  headers: {
    Accept: 'application/json',
  },
})

export default http
