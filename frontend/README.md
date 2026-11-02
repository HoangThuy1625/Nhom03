# EduAI LMS – Frontend

Vue 3 + Vite + Vue Router + Pinia + Tailwind CSS v4. Giao diện theo thiết kế Google Stitch trong `../design-stitch/`.

## Yêu cầu

- Node.js `^22.18.0` hoặc `>=24.12.0`

## Cài đặt & chạy

```sh
npm install
cp .env.example .env.local   # chỉnh VITE_API_BASE_URL nếu cần
npm run dev                  # http://localhost:5173
```

| Lệnh                   | Mục đích                       |
| ---------------------- | ------------------------------ |
| `npm run dev`          | Chạy dev server                |
| `npm run build`        | Build production vào `dist/`   |
| `npm run preview`      | Xem thử bản build              |
| `npm run lint`         | Kiểm tra ESLint                |
| `npm run format`       | Định dạng `src/` bằng Prettier |
| `npm run format:check` | Kiểm tra định dạng (không sửa) |

Trang `/dev/ui-kit` (chỉ có khi chạy `npm run dev`) hiển thị toàn bộ component dùng chung.

## Cấu trúc

```
src/
├─ assets/styles/main.css   # Tailwind + design tokens (@theme) từ Stitch
├─ config/navigation.js     # menu sidebar & menu trang công khai
├─ router/                  # định nghĩa route, meta.layout / requiresAuth / title
├─ stores/                  # Pinia
├─ services/http.js         # Axios – chỉ gọi Laravel API
├─ composables/             # logic dùng lại (useOverlay…)
├─ mocks/                   # dữ liệu mẫu – bắt buộc gắn nhãn "Dữ liệu mẫu"
├─ layouts/                 # PublicLayout (Layout B), AppLayout (Layout A – sidebar)
├─ components/base/         # BaseButton, BaseInput, BaseCard, StatusChip…
├─ components/layout/       # header, sidebar, drawer mobile, footer
└─ pages/                   # mỗi route một trang, nhóm theo chức năng
```

## Bảo mật

Frontend không gọi OpenAI và không chứa API key/secret. Mọi xử lý AI đi qua Laravel backend.
Chỉ đặt biến công khai có tiền tố `VITE_` trong `.env.local`.
