/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/frontend/src/lib/apiConfig.ts
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

export const POS_API_URL =
  viteEnv?.VITE_POS_API_URL?.trim() ||
  (isProd
    ? '/pos/backend/public/api.php'
    : 'http://localhost/AURORA%20CINEMA/pos/backend/public/api.php');

