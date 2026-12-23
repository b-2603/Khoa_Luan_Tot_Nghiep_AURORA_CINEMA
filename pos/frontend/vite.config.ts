/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/frontend/vite.config.ts
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { defineConfig } from 'vite'; // Nạp module/thành phần từ vite
import react from '@vitejs/plugin-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

export default defineConfig(({ command }) => ({
  base: process.env.VITE_BASE_PATH || (command === 'build' ? '/pos/' : '/'),
  plugins: [react()],
  server: {
    port: 3003,
    host: '0.0.0.0'
  }
}));
