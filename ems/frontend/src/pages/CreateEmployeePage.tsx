/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/pages/CreateEmployeePage.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { UserPlus, CheckCircle, Shield, Mail, Lock, User as UserIcon, Phone, Building } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { createEmployee } from '../services/apiClient'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import { Department, Role } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ

export const CreateEmployeePage: React.FC = () => {
  const [name, setName] = useState(''); // State lưu trạng thái "name" hiển thị và cập nhật trên giao diện
  const [email, setEmail] = useState(''); // State lưu trạng thái "email" hiển thị và cập nhật trên giao diện
  const [phone, setPhone] = useState(''); // State lưu trạng thái "phone" hiển thị và cập nhật trên giao diện
  const [department, setDepartment] = useState<Department>('Box ticket');
  const [role, setRole] = useState<Role>('staff');
  const [password, setPassword] = useState('8888'); // State lưu trạng thái "password" hiển thị và cập nhật trên giao diện
  const [submitted, setSubmitted] = useState(false); // State lưu trạng thái "submitted" hiển thị và cập nhật trên giao diện
  const [createdCode, setCreatedCode] = useState(''); // State lưu trạng thái "createdCode" hiển thị và cập nhật trên giao diện

  const handleSubmit = async (e: React.FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleSubmit
    e.preventDefault();
    if (!name || !email || !phone) return;

    const staffCode = phone.trim();

    await createEmployee({
      staffCode,
      name,
      email,
      role,
      department,
      avatar: role === 'manager'
        ? 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'
        : 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80',
      phone: phone || '0901234567',
      joinDate: new Date().toISOString().split('T')[0],
      status: 'active',
      performanceScore: 90,
    }, password);

    setCreatedCode(staffCode);
    setSubmitted(true);
  };

  const handleReset = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleReset
    setName('');
    setEmail('');
    setPhone('');
    setSubmitted(false);
  };

  return (
    <div className="max-w-2xl mx-auto space-y-6">
      {/* Header */}
      <div className="border-b border-slate-200 pb-4">
        <h2 className="text-xl font-bold text-slate-900">Tạo Tài Khoản Nhân Viên Mới</h2>
        <p className="text-xs text-slate-500 mt-1">Cấp tài khoản nhân viên mới và thiết lập phòng ban làm việc.</p>
      </div>

      {submitted ? (
        <div className="bg-white border border-emerald-300 rounded-2xl p-8 text-center space-y-4 shadow-sm">
          <div className="w-16 h-16 bg-emerald-50 border border-emerald-200 rounded-2xl flex items-center justify-center mx-auto text-emerald-600">
            <CheckCircle className="w-8 h-8" />
          </div>
          <h3 className="font-extrabold text-lg text-slate-900">Tạo Tài Khoản Thành Công!</h3>
          <p className="text-xs text-slate-600">
            Tài khoản đã được tạo và kích hoạt trên hệ thống EMS Aurora Cinema.
          </p>
          <div className="p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs font-mono text-left space-y-1.5 max-w-sm mx-auto">
            <div><span className="text-slate-500">Mã Đăng Nhập (SĐT):</span> <span className="text-amber-700 font-bold">{createdCode}</span></div>
            <div><span className="text-slate-500">Họ Tên:</span> <span className="text-slate-900 font-semibold">{name}</span></div>
            <div><span className="text-slate-500">Email:</span> <span className="text-slate-900 font-semibold">{email}</span></div>
            <div><span className="text-slate-500">Mật khẩu khởi tạo:</span> <span className="text-emerald-700 font-bold">{password}</span></div>
          </div>
          <button
            onClick={handleReset}
            className="px-6 py-2.5 bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold text-xs rounded-xl shadow-sm transition"
          >
            Tạo Thêm Nhân Viên Mới
          </button>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="bg-white border border-slate-200 rounded-2xl p-6 md:p-8 space-y-5 shadow-sm">
          <div>
            <label className="block text-xs font-semibold text-slate-700 mb-1.5 flex items-center gap-1.5">
              <UserIcon className="w-3.5 h-3.5 text-amber-600" />
              <span>Họ và Tên Nhân Viên *</span>
            </label>
            <input
              type="text"
              required
              placeholder="Ví dụ: Nguyễn Hoàng Anh"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:border-amber-500 focus:bg-white transition"
            />
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1.5 flex items-center gap-1.5">
                <Mail className="w-3.5 h-3.5 text-cyan-600" />
                <span>Email Công Việc *</span>
              </label>
              <input
                type="email"
                required
                placeholder="hoanganh@auroracinema.vn"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:border-amber-500 focus:bg-white transition"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1.5 flex items-center gap-1.5">
                <Phone className="w-3.5 h-3.5 text-emerald-600" />
                <span>Số Điện Thoại (Mã Đăng Nhập) *</span>
              </label>
              <input
                type="text"
                required
                placeholder="0901234567"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:border-amber-500 focus:bg-white transition"
              />
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-slate-700 mb-1.5 flex items-center gap-1.5">
              <Building className="w-3.5 h-3.5 text-amber-600" />
              <span>Nghiệp Vụ Chi Nhánh *</span>
            </label>
            <select
              value={department}
              onChange={(e) => setDepartment(e.target.value as Department)}
              className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 font-semibold focus:outline-none focus:border-amber-500 focus:bg-white transition"
            >
              <option value="Box ticket">1. Quầy vé: Nhân viên bán vé</option>
              <option value="Concession">2. Quầy bắp nước: Nhân viên bán bắp nước</option>
              <option value="Usher">3. Soát vé và hướng dẫn khách</option>
              <option value="Processing">4. Chế biến: Nhân viên chế biến</option>
            </select>
          </div>

          <div>
            <label className="block text-xs font-semibold text-slate-700 mb-1.5 flex items-center gap-1.5">
              <Lock className="w-3.5 h-3.5 text-rose-600" />
              <span>Mật Khẩu Ban Đầu (Mặc định: 8888)</span>
            </label>
            <input
              type="text"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 font-mono focus:outline-none focus:border-amber-500 focus:bg-white transition"
            />
          </div>

          <div className="pt-3">
            <button
              type="submit"
              className="w-full py-3 bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 text-slate-950 font-extrabold text-xs rounded-xl shadow-md flex items-center justify-center gap-2 transition"
            >
              <UserPlus className="w-4 h-4" />
              <span>Kích Hoạt Tài Khoản Nhân Viên</span>
            </button>
          </div>
        </form>
      )}
    </div>
  );
};
