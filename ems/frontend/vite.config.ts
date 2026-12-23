/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/vite.config.ts
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { defineConfig } from 'vite' // Nạp module/thành phần từ vite
import react from '@vitejs/plugin-react' // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import tailwindcss from '@tailwindcss/vite' // Nạp module/thành phần từ @tailwindcss/vite

// https://vite.dev/config/
export default defineConfig(({ command }) => ({
  base: process.env.VITE_BASE_PATH || (command === 'build' ? '/ems/' : '/'),
  plugins: [react(), tailwindcss()],
}))
