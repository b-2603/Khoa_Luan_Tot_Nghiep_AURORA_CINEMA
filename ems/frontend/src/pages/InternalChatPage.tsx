/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/pages/InternalChatPage.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useCallback, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { User } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import { API_BASE_URL } from '../services/apiClient'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import CommunicationWorkspace from '../components/CommunicationWorkspace'; // Nạp module/thành phần từ ../components/CommunicationWorkspace

export const InternalChatPage: React.FC<{ currentUser: User }> = ({ currentUser }) => {
  const [toast, setToast] = useState(''); // State lưu trạng thái "toast" hiển thị và cập nhật trên giao diện

  const notify = useCallback((message: string) => { // Khai báo hàm xử lý "notify" có cache tham chiếu
    setToast(message);
    window.setTimeout(() => setToast((cur) => (cur === message ? '' : cur)), 3200);
  }, []);

  return (
    <div className="relative sm:pr-24">
      {toast && (
        <div className="fixed bottom-5 right-5 z-[120] rounded-xl border border-slate-700 bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xl">
          {toast}
        </div>
      )}
      <CommunicationWorkspace apiBase={API_BASE_URL} userId={currentUser.id} notify={notify} />
    </div>
  );
};
