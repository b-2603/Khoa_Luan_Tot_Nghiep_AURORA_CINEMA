/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/vite.config.ts
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { defineConfig } from 'vite'; // Nạp module/thành phần từ vite
import react from '@vitejs/plugin-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

export default defineConfig(({ command }) => ({
  base: process.env.VITE_BASE_PATH || (command === 'build' ? '/tms/' : '/'),
  plugins: [react()],
  server: {
    port: 3002,
    host: '0.0.0.0'
  }
}));
