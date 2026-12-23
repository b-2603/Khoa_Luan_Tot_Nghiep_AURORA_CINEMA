/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/main.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import ReactDOM from 'react-dom/client'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import App from './App'; // Nạp module/thành phần từ ./App
import './index.css';

const baseUrl = ((import.meta as ImportMeta & { env?: Record<string, string | undefined> }).env?.BASE_URL) || '/';
document.documentElement.style.setProperty('--tms-cinema-bg', `url('${baseUrl}cinema-bg.jpg')`);
document.documentElement.style.setProperty('--tms-aurora-logo', `url('${baseUrl}aurora-logo.svg')`);

ReactDOM.createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
);
