/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/lib/apiConfig.ts
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

const localBackendOrigin =
  typeof window !== 'undefined'
    ? `${window.location.protocol}//${window.location.hostname}`
    : 'http://localhost';

export const CUSTOMER_BACKEND_ORIGIN =
  viteEnv?.VITE_BACKEND_ORIGIN?.trim() ||
  (isProd && typeof window !== 'undefined' ? window.location.origin : localBackendOrigin);

export const CUSTOMER_API_URL =
  viteEnv?.VITE_CUSTOMER_API_URL?.trim() ||
  (isProd
    ? '/customer/backend/public/api.php'
    : `${localBackendOrigin}/AURORA%20CINEMA/customer/backend/public/api.php`);

