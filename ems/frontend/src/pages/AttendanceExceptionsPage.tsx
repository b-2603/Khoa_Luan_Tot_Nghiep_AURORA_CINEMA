/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/pages/AttendanceExceptionsPage.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Google Gemini AI (RAG)
 */
import React, { useState, useEffect } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { AttendanceException, User, Attendance } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import { 
  getAttendanceExceptions, updateAttendanceExceptionStatus, 
  saveAttendanceException, getUsers, getAttendances, saveAttendance,
  removeSingleWorkSchedule
} from '../services/storage';
import { 
  fetchAttendanceExceptions, handleExceptionActionApi, 
  submitAttendanceExceptionApi, saveAttendanceApi, aiAdviceExceptionApi
} from '../services/apiClient';
import { getTodayDateString, formatDateDMY, formatDateTimeDMY } from '../utils/dateUtils'; // Nạp module/thành phần từ ../utils/dateUtils
import { ProofPhotoCapture } from '../components/ProofPhotoCapture'; // Nạp module/thành phần từ ../components/ProofPhotoCapture
import { 
  AlertCircle, CheckCircle2, XCircle, Clock, FileText, 
  UserCheck, Plus, X, Send, Filter, Check, ArrowRight,
  Camera, Eye, Sparkles
} from 'lucide-react';

export const SUGGESTED_LATE_REASONS = [
  'Hỏng xe / Sự cố phương tiện',
  'Ùn tắc giao thông nghiêm trọng',
  'Thời tiết mưa bão / Ngập lụt',
  'Sức khỏe đột xuất / Y tế',
  'Hỗ trợ sự cố khẩn cấp tại rạp',
  'Lỗi máy chấm công Face ID',
  'Việc gia đình khẩn cấp',
];

interface AttendanceExceptionsPageProps {
  currentUser?: User | null;
  onNavigateTab?: (tab: any) => void;
}

export const AttendanceExceptionsPage: React.FC<AttendanceExceptionsPageProps> = ({ 
  currentUser,
  onNavigateTab 
}) => {
  const [exceptions, setExceptions] = useState<AttendanceException[]>(getAttendanceExceptions()); // State lưu trạng thái "exceptions" hiển thị và cập nhật trên giao diện
  const [statusFilter, setStatusFilter] = useState<'all' | 'pending' | 'approved' | 'rejected'>('all'); // State lưu trạng thái "statusFilter" hiển thị và cập nhật trên giao diện
  const [isSubmitModalOpen, setIsSubmitModalOpen] = useState(false); // State lưu trạng thái "isSubmitModalOpen" hiển thị và cập nhật trên giao diện
  
  // Submit modal form states
  const [targetDate, setTargetDate] = useState(getTodayDateString()); // State lưu trạng thái "targetDate" hiển thị và cập nhật trên giao diện
  const [type, setType] = useState<'late_justification' | 'leave_request' | 'shift_swap' | 'overtime_request'>('late_justification'); // State lưu trạng thái "type" hiển thị và cập nhật trên giao diện
  const [otHours, setOtHours] = useState<number>(2); // State lưu trạng thái "otHours" hiển thị và cập nhật trên giao diện
  const [reason, setReason] = useState(''); // State lưu trạng thái "reason" hiển thị và cập nhật trên giao diện
  const [proofImage, setProofImage] = useState<string | undefined>(undefined); // State lưu trạng thái "proofImage" hiển thị và cập nhật trên giao diện
  const [zoomImage, setZoomImage] = useState<string | null>(null); // State lưu trạng thái "zoomImage" hiển thị và cập nhật trên giao diện
  const [submitSuccess, setSubmitSuccess] = useState(false); // State lưu trạng thái "submitSuccess" hiển thị và cập nhật trên giao diện
  const [toastMessage, setToastMessage] = useState<string | null>(null); // State lưu trạng thái "toastMessage" hiển thị và cập nhật trên giao diện
  const [aiAdviceMap, setAiAdviceMap] = useState<Record<string, string>>({}); // State lưu trạng thái "aiAdviceMap" hiển thị và cập nhật trên giao diện
  const [aiLoadingId, setAiLoadingId] = useState<string | null>(null); // State lưu trạng thái "aiLoadingId" hiển thị và cập nhật trên giao diện

  const handleGetAiAdvice = async (exc: AttendanceException) => { // Hàm xử lý sự kiện / nghiệp vụ: handleGetAiAdvice
    setAiLoadingId(exc.id);
    try {
      const advice = await aiAdviceExceptionApi({
        userId: exc.userId,
        userName: exc.userName,
        typeTitle: exc.typeTitle,
        targetDate: exc.targetDate,
        reason: exc.reason,
        hasProof: Boolean(exc.proofImage),
      });
      if (advice) setAiAdviceMap(prev => ({ ...prev, [exc.id]: advice }));
    } finally {
      setAiLoadingId(null);
    }
  };

  const isManager = currentUser?.role === 'manager';

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    fetchAttendanceExceptions().then(data => {
      if (data && data.length > 0) setExceptions(data);
    });
  }, []);

  const showToast = (msg: string) => { // Hàm xử lý sự kiện / nghiệp vụ: showToast
    setToastMessage(msg);
    setTimeout(() => setToastMessage(null), 3500);
  };

  const handleAction = async (id: string, status: 'approved' | 'rejected') => { // Hàm xử lý sự kiện / nghiệp vụ: handleAction
    const reviewerName = currentUser?.name || 'Phạm Thu Hương (Quản lý)';
    const comment = status === 'approved' 
      ? 'Đã kiểm tra minh chứng và phê duyệt miễn trừ vi phạm chấm công.' 
      : 'Từ chối đơn do không đủ căn cứ giải trình.';
      
    updateAttendanceExceptionStatus(id, status, reviewerName, comment);
    await handleExceptionActionApi(id, status, comment);

    // TỰ ĐỘNG ĐỒNG BỘ SANG BẢNG CHẤM CÔNG (ATTENDANCE) VÀ LỊCH LÀM VIỆC
    const exc = exceptions.find(e => e.id === id);
    if (exc && status === 'approved') {
      if (exc.type === 'leave_request' || exc.type === 'shift_swap') {
        removeSingleWorkSchedule(exc.userId, exc.targetDate);
      }
      const allAtts = getAttendances();
      const targetAtt = allAtts.find(a => 
        (a.userId === exc.userId || a.staffCode === exc.staffCode || a.userName === exc.userName) &&
        a.date === exc.targetDate
      );

      if (exc.type === 'overtime_request') {
        const matchOt = exc.reason.match(/\[OT\s*\+?(\d+(?:\.\d+)?)\s*giờ\]/i);
        const approvedOt = Number(exc.otHours || (matchOt ? parseFloat(matchOt[1]) : 2)) || 2;
        if (targetAtt) {
          const baseHrs = Math.max(8, Number(targetAtt.hoursWorked || 8));
          const updatedAtt: Attendance = {
            ...targetAtt,
            hoursWorked: Math.round((baseHrs + approvedOt) * 10) / 10,
            note: `${targetAtt.note || ''} | [OT ĐÃ DUYỆT: +${approvedOt}h bởi ${reviewerName} — ${exc.reason}]`.trim(),
          };
          saveAttendance(updatedAtt);
          saveAttendanceApi(updatedAtt);
        } else {
          const newOtAtt: Attendance = {
            id: `att-ot-${Date.now()}`,
            userId: exc.userId,
            userName: exc.userName,
            staffCode: exc.staffCode,
            date: exc.targetDate,
            checkIn: '08:00',
            checkOut: '18:00',
            status: 'on_time',
            hoursWorked: Math.round((8 + approvedOt) * 10) / 10,
            note: `[OT ĐÃ DUYỆT: +${approvedOt}h bởi ${reviewerName} — ${exc.reason}]`,
          };
          saveAttendance(newOtAtt);
          saveAttendanceApi(newOtAtt);
        }
      } else if (targetAtt) {
        const updatedAtt: Attendance = {
          ...targetAtt,
          note: `${targetAtt.note || ''} | [Quản lý ${reviewerName} đã duyệt ${exc.typeTitle}: ${exc.reason}]`.trim(),
        };
        saveAttendance(updatedAtt);
        saveAttendanceApi(updatedAtt);
      }
    }

    setExceptions(getAttendanceExceptions());
    showToast(status === 'approved' 
      ? (exc?.type === 'overtime_request'
          ? '✓ Đã phê duyệt Tăng Ca (OT) và cộng giờ OT tự động vào Bảng Chấm Công & Tính Lương!'
          : '✓ Đã phê duyệt đơn và đồng bộ miễn trừ sang Bảng Chấm Công!')
      : '✕ Đã từ chối đơn giải trình.'
    );
  };

  const handleSubmitException = async (e: React.FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleSubmitException
    e.preventDefault();

    const user = currentUser || getUsers()[0];
    const typeTitles: Record<string, string> = {
      late_justification: 'Giải trình Đi Muộn',
      leave_request: 'Đơn Xin Nghỉ Phép',
      shift_swap: 'Yêu Cầu Đổi Ca Trực',
      overtime_request: 'Đăng Ký Tăng Ca (OT)',
    };

    if (!reason.trim()) return;

    const formattedReason = type === 'overtime_request'
      ? `[OT +${otHours} giờ] ${reason.trim()}`
      : reason.trim();

    const now = new Date();
    const hh = String(now.getHours()).padStart(2, '0');
    const mm = String(now.getMinutes()).padStart(2, '0');
    const dd = String(now.getDate()).padStart(2, '0');
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const yyyy = now.getFullYear();

    const newExc = {
      userId: user.id,
      userName: user.name,
      staffCode: user.phone || user.staffCode || '0901234567',
      type,
      typeTitle: typeTitles[type] || 'Giải trình Chấm công',
      otHours: type === 'overtime_request' ? otHours : undefined,
      reason: formattedReason,
      targetDate,
      proofImage,
      status: 'pending' as const,
      submittedAt: `${dd}/${month}/${yyyy} ${hh}:${mm}`,
    };

    saveAttendanceException(newExc);
    await submitAttendanceExceptionApi(newExc);

    setExceptions(await fetchAttendanceExceptions());
    setIsSubmitModalOpen(false);
    setReason('');
    setProofImage(undefined);
    setSubmitSuccess(true);
    setTimeout(() => setSubmitSuccess(false), 3500);
  };

  // Scoping dữ liệu:
  // - Nhân viên (Staff): Xem các đơn do chính mình gửi
  // - Quản lý (Manager): Xem toàn bộ đơn của toàn cụm rạp
  const scopedExceptions = isManager
    ? exceptions
    : exceptions.filter(e => 
        (currentUser?.id && e.userId === currentUser.id) ||
        (currentUser?.staffCode && e.staffCode === currentUser.staffCode) ||
        (currentUser?.name && e.userName === currentUser.name)
      );

  const filteredExceptions = scopedExceptions.filter(e => {
    if (statusFilter === 'all') return true;
    return e.status === statusFilter;
  });

  const totalCount = scopedExceptions.length;
  const pendingCount = scopedExceptions.filter(e => e.status === 'pending').length;
  const approvedCount = scopedExceptions.filter(e => e.status === 'approved').length;
  const rejectedCount = scopedExceptions.filter(e => e.status === 'rejected').length;

  return (
    <div className="space-y-6 max-w-5xl mx-auto">
      {/* Toast Notification */}
      {(submitSuccess || toastMessage) && (
        <div className="fixed bottom-6 right-6 z-50 flex items-center gap-2.5 px-4 py-3 bg-emerald-50 text-emerald-800 border border-emerald-300 rounded-xl shadow-lg text-xs font-semibold animate-in slide-in-from-bottom-2">
          <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
          <span>{toastMessage || 'Gửi đơn giải trình thành công! Đơn đã chuyển đến Quản lý phê duyệt.'}</span>
        </div>
      )}

      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-slate-200 pb-4">
        <div>
          <div className="flex items-center gap-2">
            <h2 className="text-xl font-bold text-slate-900">
              {isManager ? 'Xử Lý Ngoại Lệ & Đơn Giải Trình Chấm Công' : 'Danh Sách Đơn Giải Trình Của Bạn'}
            </h2>
            <span className={`text-[10px] px-2 py-0.5 rounded-full font-bold uppercase tracking-wider ${
              isManager ? 'bg-purple-100 text-purple-700' : 'bg-blue-100 text-blue-700'
            }`}>
              {isManager ? 'Quyền Quản Lý' : 'Nhân Viên'}
            </span>
          </div>
          <p className="text-xs text-slate-500 mt-1">
            {isManager 
              ? 'Phê duyệt giải trình đi muộn, đơn xin nghỉ phép và yêu cầu đổi ca.'
              : 'Theo dõi tiến độ duyệt đơn giải trình cá nhân.'
            }
          </p>
        </div>

        <div className="flex items-center gap-2.5 shrink-0">
          {onNavigateTab && (
            <button
              onClick={() => onNavigateTab('attendance')}
              className="flex items-center gap-1.5 px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs rounded-xl border border-slate-200 transition"
            >
              <Clock className="w-3.5 h-3.5" />
              Xem Bảng Chấm Công
            </button>
          )}

          <button
            onClick={() => setIsSubmitModalOpen(true)}
            className="flex items-center gap-1.5 px-4 py-2 bg-amber-500 hover:bg-amber-600 active:bg-amber-700 text-slate-950 font-bold text-xs rounded-xl shadow-xs transition"
          >
            <Plus className="w-4 h-4" />
            + Gửi Đơn Giải Trình Mới
          </button>
        </div>
      </div>

      {isManager && pendingCount > 0 && (
        <div className="p-3.5 bg-amber-500/10 border border-amber-300 rounded-2xl flex items-center justify-between text-xs font-bold text-amber-900 shadow-xs">
          <div className="flex items-center gap-2">
            <AlertCircle className="w-4 h-4 text-amber-600" />
            <span>Có {pendingCount} đơn giải trình đang chờ bạn phê duyệt.</span>
          </div>
        </div>
      )}

      {/* Stats Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <button
          onClick={() => setStatusFilter('all')}
          className={`p-3.5 rounded-xl border text-left transition ${
            statusFilter === 'all' 
              ? 'bg-slate-900 text-white border-slate-900 shadow-sm' 
              : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
          }`}
        >
          <div className="text-[11px] font-semibold text-slate-400">Tất Cả Đơn</div>
          <div className="text-xl font-bold mt-1">{totalCount}</div>
        </button>

        <button
          onClick={() => setStatusFilter('pending')}
          className={`p-3.5 rounded-xl border text-left transition ${
            statusFilter === 'pending' 
              ? 'bg-amber-500 text-slate-950 border-amber-500 font-bold shadow-sm' 
              : 'bg-white text-amber-800 border-amber-200 hover:bg-amber-50/60'
          }`}
        >
          <div className="text-[11px] font-semibold opacity-80 flex items-center gap-1">
            <span>Chờ Duyệt</span>
            {pendingCount > 0 && <span className="w-2 h-2 rounded-full bg-amber-500 inline-block animate-ping"></span>}
          </div>
          <div className="text-xl font-bold mt-1 text-amber-900">{pendingCount}</div>
        </button>

        <button
          onClick={() => setStatusFilter('approved')}
          className={`p-3.5 rounded-xl border text-left transition ${
            statusFilter === 'approved' 
              ? 'bg-emerald-600 text-white border-emerald-600 shadow-sm' 
              : 'bg-white text-emerald-800 border-emerald-200 hover:bg-emerald-50/60'
          }`}
        >
          <div className="text-[11px] font-semibold opacity-80">Đã Phê Duyệt</div>
          <div className="text-xl font-bold mt-1 text-emerald-700">{approvedCount}</div>
        </button>

        <button
          onClick={() => setStatusFilter('rejected')}
          className={`p-3.5 rounded-xl border text-left transition ${
            statusFilter === 'rejected' 
              ? 'bg-rose-600 text-white border-rose-600 shadow-sm' 
              : 'bg-white text-rose-800 border-rose-200 hover:bg-rose-50/60'
          }`}
        >
          <div className="text-[11px] font-semibold opacity-80">Đã Từ Chối</div>
          <div className="text-xl font-bold mt-1 text-rose-700">{rejectedCount}</div>
        </button>
      </div>

      {/* Exceptions List */}
      {filteredExceptions.length === 0 ? (
        <div className="bg-white border border-slate-200 rounded-2xl p-12 text-center space-y-3 shadow-xs">
          <CheckCircle2 className="w-12 h-12 text-slate-300 mx-auto" />
          <h3 className="font-bold text-sm text-slate-800">Không Có Đơn Nào Phù Hợp</h3>
          <p className="text-xs text-slate-500 max-w-sm mx-auto">
            {statusFilter === 'pending'
              ? 'Tất cả các đơn giải trình chấm công đã được Quản lý giải quyết.'
              : 'Hiện chưa có đơn giải trình nào trong danh mục này.'}
          </p>
        </div>
      ) : (
        <div className="space-y-4">
          {filteredExceptions.map((exc) => (
            <div 
              key={exc.id} 
              className={`bg-white border rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs transition ${
                exc.status === 'pending' ? 'border-amber-300 bg-amber-50/20' : 'border-slate-200'
              }`}
            >
              <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-xs font-bold text-amber-900 px-2.5 py-1 rounded-lg bg-amber-100 border border-amber-300">
                      {exc.typeTitle}
                    </span>
                    <span className="text-xs text-slate-500 font-mono">
                      📅 Ngày ca làm: <strong className="text-slate-800">{formatDateDMY(exc.targetDate)}</strong>
                    </span>
                    <span className="text-[11px] text-slate-400">
                      • Nộp lúc: {formatDateTimeDMY(exc.submittedAt)}
                    </span>
                  </div>

                  <h3 className="font-extrabold text-sm text-slate-900 mt-2 flex items-center gap-2">
                    <span>{exc.userName}</span>
                    <span className="text-xs font-mono text-amber-700 font-semibold">({exc.staffCode})</span>
                  </h3>
                </div>

                <span className={`text-[10px] px-3 py-1 rounded-full font-bold uppercase tracking-wider shrink-0 self-start ${
                  exc.status === 'pending'
                    ? 'bg-amber-100 text-amber-800 border border-amber-300'
                    : exc.status === 'approved'
                    ? 'bg-emerald-100 text-emerald-800 border border-emerald-300'
                    : 'bg-rose-100 text-rose-800 border border-rose-300'
                }`}>
                  {exc.status === 'pending' ? '⏳ Chờ Quản Lý Duyệt' : exc.status === 'approved' ? '✓ Đã Phê Duyệt' : '✕ Đã Từ Chối'}
                </span>
              </div>

              {/* Nội dung giải trình */}
              <div className="p-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-700 leading-relaxed space-y-1">
                <div className="font-semibold text-slate-900">Lý do giải trình của nhân sự:</div>
                <p className="text-slate-800 italic font-mono bg-white p-2 rounded-lg border border-slate-200">
                  "{exc.reason}"
                </p>
              </div>

              {/* Ảnh minh chứng nếu có */}
              {exc.proofImage && (
                <div className="p-3 bg-amber-50/50 border border-amber-200 rounded-xl flex items-center justify-between gap-3">
                  <div className="flex items-center gap-3">
                    <div 
                      onClick={() => setZoomImage(exc.proofImage!)}
                      className="relative w-16 h-12 rounded-lg overflow-hidden border border-amber-300 cursor-pointer group shadow-2xs shrink-0"
                      title="Bấm để xem ảnh phóng to"
                    >
                      <img src={exc.proofImage} alt="Minh chứng" className="w-full h-full object-cover group-hover:scale-105 transition" />
                      <div className="absolute inset-0 bg-black/30 opacity-0 group-hover:opacity-100 flex items-center justify-center transition">
                        <Eye className="w-4 h-4 text-white" />
                      </div>
                    </div>
                    <div>
                      <div className="text-xs font-bold text-amber-950 flex items-center gap-1.5">
                        <Camera className="w-3.5 h-3.5 text-amber-600" />
                        <span>Ảnh chụp minh chứng xác thực</span>
                      </div>
                      <p className="text-[11px] text-slate-500">Đã chụp/tải kèm thời điểm gửi đơn.</p>
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={() => setZoomImage(exc.proofImage!)}
                    className="px-3 py-1.5 bg-white hover:bg-amber-100 text-amber-900 border border-amber-300 text-xs font-bold rounded-lg transition flex items-center gap-1 shrink-0 cursor-pointer shadow-2xs"
                  >
                    <Eye className="w-3.5 h-3.5" />
                    <span>Xem Ảnh</span>
                  </button>
                </div>
              )}

              {aiAdviceMap[exc.id] && (
                <div className="p-3 rounded-xl bg-purple-50/70 border border-purple-200 text-xs text-slate-800 space-y-1">
                  <div className="font-bold text-purple-900 flex items-center gap-1.5">
                    <Sparkles className="w-3.5 h-3.5 text-purple-600" />
                    <span>Gợi ý duyệt từ Gemini AI</span>
                  </div>
                  <div className="whitespace-pre-line leading-relaxed">{aiAdviceMap[exc.id]}</div>
                </div>
              )}

              {/* Actions / Review Feedback */}
              {exc.status === 'pending' ? (
                isManager ? (
                  <div className="flex items-center justify-between gap-2 pt-2 border-t border-slate-100 flex-wrap">
                    <button
                      type="button"
                      disabled={aiLoadingId === exc.id}
                      onClick={() => handleGetAiAdvice(exc)}
                      className="px-3 py-1.5 bg-purple-50 hover:bg-purple-100 text-purple-800 font-bold text-xs rounded-xl border border-purple-200 flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
                    >
                      <Sparkles className="w-3.5 h-3.5 text-purple-600" />
                      <span>{aiLoadingId === exc.id ? 'AI đang phân tích...' : 'AI Gợi Ý Duyệt'}</span>
                    </button>
                    <div className="flex items-center gap-2.5">
                      <button
                        onClick={() => handleAction(exc.id, 'rejected')}
                        className="px-3.5 py-1.5 bg-slate-100 hover:bg-rose-50 hover:text-rose-700 text-slate-700 font-semibold text-xs rounded-xl border border-slate-200 transition"
                      >
                        Từ Chối
                      </button>
                      <button
                        onClick={() => handleAction(exc.id, 'approved')}
                        className="px-4 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs rounded-xl shadow-xs flex items-center gap-1.5 transition cursor-pointer"
                      >
                        <Check className="w-4 h-4" />
                        <span>Phê Duyệt Miễn Trừ</span>
                      </button>
                    </div>
                  </div>
                ) : (
                  <div className="text-xs text-amber-800 bg-amber-50 p-2.5 rounded-xl border border-amber-200 flex items-center gap-2">
                    <Clock className="w-4 h-4 text-amber-600 shrink-0" />
                    <span>Đơn đang chờ Quản lý Rạp xem xét và phê duyệt miễn trừ cho ca trực này.</span>
                  </div>
                )
              ) : (
                <div className="text-xs text-slate-600 bg-slate-50 p-3 rounded-xl border border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div>
                    Người duyệt: <strong className="text-slate-800">{exc.reviewedBy || 'Quản lý'}</strong>
                    {exc.reviewComment && <span className="text-slate-500 ml-2">— "{exc.reviewComment}"</span>}
                  </div>
                  {exc.status === 'approved' && onNavigateTab && (
                    <button
                      onClick={() => onNavigateTab('attendance')}
                      className="text-[11px] text-emerald-700 font-bold hover:underline flex items-center gap-1 shrink-0"
                    >
                      Kiểm tra trên Bảng Chấm Công <ArrowRight className="w-3.5 h-3.5" />
                    </button>
                  )}
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      {/* Modal: Gửi đơn giải trình mới */}
      {isSubmitModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
          <div className="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-slate-200 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
              <div className="flex items-center gap-2">
                <div className="p-2 bg-amber-100 text-amber-800 rounded-lg">
                  <FileText className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="font-bold text-slate-900 text-base">Gửi Đơn Giải Trình Ngoại Lệ</h3>
                  <p className="text-xs text-slate-500">Nộp giải trình đi muộn hoặc xin miễn trừ vi phạm chấm công</p>
                </div>
              </div>
              <button
                onClick={() => setIsSubmitModalOpen(false)}
                className="p-1.5 text-slate-400 hover:text-slate-600 rounded-lg hover:bg-slate-100 transition"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleSubmitException} className="space-y-4">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">
                  Loại Yêu Cầu / Ngoại Lệ:
                </label>
                <select
                  value={type}
                  onChange={(e) => setType(e.target.value as any)}
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-none focus:border-amber-500"
                >
                  <option value="overtime_request">⚡ Đăng Ký Tăng Ca (OT) — Được Quản Lý Gọi Hỗ Trợ</option>
                  <option value="late_justification">Giải trình Đi Muộn (Xe hỏng, ngập nước, hỗ trợ khách...)</option>
                  <option value="leave_request">Đơn Xin Nghỉ Phép Đột Xuất</option>
                  <option value="shift_swap">Yêu Cầu Hoán Đổi Ca Trực</option>
                </select>
              </div>

              {type === 'overtime_request' && (
                <div className="p-3 bg-amber-50/80 border border-amber-200 rounded-xl space-y-2">
                  <label className="block text-xs font-bold text-amber-900">
                    Số giờ Tăng Ca (OT) đăng ký:
                  </label>
                  <div className="flex flex-wrap items-center gap-2">
                    {[1, 1.5, 2, 3, 4].map((h) => (
                      <button
                        key={h}
                        type="button"
                        onClick={() => setOtHours(h)}
                        className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition cursor-pointer ${
                          otHours === h
                            ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-xs'
                            : 'bg-white text-slate-700 border-slate-200 hover:border-amber-400'
                        }`}
                      >
                        +{h} giờ
                      </button>
                    ))}
                    <input
                      type="number"
                      min={0.5}
                      max={8}
                      step={0.5}
                      value={otHours}
                      onChange={(e) => setOtHours(Math.max(0.5, Math.min(8, Number(e.target.value) || 1)))}
                      className="w-20 px-2.5 py-1.5 bg-white border border-amber-300 rounded-lg text-xs font-mono font-bold text-slate-900 text-center"
                    />
                  </div>
                  <p className="text-[11px] text-amber-800">
                    Khi Quản lý duyệt, hệ thống tự động cộng <strong>+{otHours} giờ OT</strong> vào bảng chấm công và tính lương hệ số tăng ca (x1.5 ngày thường / x1.8 cuối tuần / x3.0 ngày lễ).
                  </p>
                </div>
              )}

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className="block text-xs font-semibold text-slate-700">
                    Ngày Phát Sinh Ngoại Lệ:
                  </label>
                  <span className="text-[11px] font-mono text-amber-700 font-bold bg-amber-50 px-2 py-0.5 rounded border border-amber-200">
                    {formatDateDMY(targetDate)}
                  </span>
                </div>
                <input
                  type="date"
                  value={targetDate}
                  onChange={(e) => setTargetDate(e.target.value)}
                  required
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-amber-500 shadow-2xs font-mono"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">
                  Lý Do Giải Trình Chi Tiết <span className="text-rose-500">*</span>:
                </label>
                <textarea
                  rows={4}
                  required
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                  placeholder="Nhập lý do giải trình chi tiết..."
                  className="w-full px-3.5 py-2.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-amber-500 resize-none shadow-2xs font-medium"
                />
              </div>

              <ProofPhotoCapture
                proofImage={proofImage}
                onImageChange={setProofImage}
                staffInfo={`${currentUser?.name || 'Nhân sự'} • ${currentUser?.staffCode || ''}`}
              />

              <div className="flex justify-end gap-2.5 pt-3 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setIsSubmitModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 text-slate-600 hover:bg-slate-100 text-xs font-semibold rounded-xl transition cursor-pointer"
                >
                  Hủy Bỏ
                </button>
                <button
                  type="submit"
                  className="px-5 py-2 bg-amber-500 hover:bg-amber-600 active:bg-amber-700 text-slate-950 text-xs font-bold rounded-xl shadow-xs flex items-center gap-1.5 transition cursor-pointer"
                >
                  <Send className="w-4 h-4" />
                  Gửi Đơn Lên Quản Lý
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal xem ảnh minh chứng phóng to */}
      {zoomImage && (
        <div 
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 animate-in fade-in duration-150"
          onClick={() => setZoomImage(null)}
        >
          <div 
            className="relative max-w-3xl w-full bg-slate-900 rounded-2xl overflow-hidden border border-slate-700 shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between p-3.5 bg-slate-800 border-b border-slate-700 text-white">
              <span className="text-xs font-bold text-[#f4c04a] flex items-center gap-2">
                <Camera className="w-4 h-4 text-[#f4c04a]" />
                Ảnh Minh Chứng Đi Muộn
              </span>
              <button
                type="button"
                onClick={() => setZoomImage(null)}
                className="p-1 text-slate-400 hover:text-white rounded-lg hover:bg-slate-700 transition"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="p-4 flex items-center justify-center bg-black/60 max-h-[75vh] overflow-auto">
              <img 
                src={zoomImage} 
                alt="Minh chứng chi tiết" 
                className="max-h-[65vh] max-w-full rounded-xl object-contain border border-slate-800"
              />
            </div>
            <div className="p-3 bg-slate-800/80 text-right">
              <button
                type="button"
                onClick={() => setZoomImage(null)}
                className="px-4 py-1.5 bg-slate-700 hover:bg-slate-600 text-white text-xs font-semibold rounded-xl transition cursor-pointer"
              >
                Đóng
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
