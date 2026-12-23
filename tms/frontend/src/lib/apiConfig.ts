/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/lib/apiConfig.ts
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

export const TMS_API_BASE =
  viteEnv?.VITE_TMS_API_URL?.trim() ||
  (isProd
    ? '/tms/backend/public/api.php'
    : 'http://localhost/AURORA%20CINEMA/tms/backend/public/api.php');

export const CUSTOMER_WEB_URL =
  viteEnv?.VITE_CUSTOMER_WEB_URL?.trim() ||
  (isProd ? '/' : 'http://localhost:3000');

