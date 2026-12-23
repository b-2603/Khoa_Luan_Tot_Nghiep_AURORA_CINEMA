/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/components/ThemeToggle.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useState, useEffect } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Sun, Moon } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

export const ThemeToggle: React.FC = () => {
  const [isDark, setIsDark] = useState<boolean>(() => { // State lưu trạng thái "isDark" hiển thị và cập nhật trên giao diện
    return localStorage.getItem('aurora_ems_theme') === 'dark'; // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
  });

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const root = document.documentElement;
    if (isDark) {
      root.classList.add('dark');
      localStorage.setItem('aurora_ems_theme', 'dark'); // Lưu dữ liệu tạm vào localStorage trình duyệt
    } else {
      root.classList.remove('dark');
      localStorage.setItem('aurora_ems_theme', 'light'); // Lưu dữ liệu tạm vào localStorage trình duyệt
    }
  }, [isDark]);

  return (
    <button
      onClick={() => setIsDark(!isDark)}
      className="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-700 transition"
      title="Chuyển chế độ Giao diện Sáng / Tối"
    >
      {isDark ? (
        <>
          <Sun className="w-3.5 h-3.5 text-amber-400" />
          <span className="hidden sm:inline">Chế Độ Sáng</span>
        </>
      ) : (
        <>
          <Moon className="w-3.5 h-3.5 text-purple-600" />
          <span className="hidden sm:inline">Giao Diện Sáng Sủa</span>
        </>
      )}
    </button>
  );
};
