/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/EmsAttendanceWorkspace.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { FormEvent, useCallback, useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {
  AlertCircle, CalendarDays, CheckCircle2, ChevronLeft, ChevronRight,
  Clock3, LoaderCircle, RefreshCw, Search, Timer, UserCheck, UsersRound
} from 'lucide-react';
import './EmsAttendanceWorkspace.css';

type AttendanceStatus = 'on_time' | 'late' | 'early_leave' | 'absent';

type AttendanceRecord = {
  id: number;
  employee_name: string;
  staff_code: string;
  department: string;
  employee_role: 'staff' | 'manager';
  employee_status: string;
  date: string;
  check_in: string | null;
  check_out: string | null;
  status: AttendanceStatus;
  hours_worked: number;
  note: string | null;
  location: string | null;
  shift_name: string | null;
  shift_start: string | null;
  shift_end: string | null;
};

type AttendanceSummary = {
  total: number;
  on_time: number;
  late: number;
  early_leave: number;
  absent: number;
  working: number;
  completed: number;
  hours_worked: number;
};

type AttendanceResponse = {
  success: boolean;
  message?: string;
  data: AttendanceRecord[];
  summary: AttendanceSummary;
  pagination: { page: number; per_page: number; total: number; total_pages: number };
};

type Props = {
  apiBase: string;
  theaterName?: string;
};

const EMPTY_SUMMARY: AttendanceSummary = {
  total: 0, on_time: 0, late: 0, early_leave: 0, absent: 0, working: 0, completed: 0, hours_worked: 0
};

const isoDate = (date: Date) => { // Hàm xử lý sự kiện / nghiệp vụ: isoDate
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
};

const formatDate = (value: string) => { // Hàm xử lý sự kiện / nghiệp vụ: formatDate
  const [year, month, day] = value.split('-');
  return `${day}/${month}/${year}`;
};

const STATUS_META: Record<AttendanceStatus, { label: string; className: string }> = {
  on_time: { label: 'Đúng giờ', className: 'is-on-time' },
  late: { label: 'Đi muộn', className: 'is-late' },
  early_leave: { label: 'Về sớm', className: 'is-early' },
  absent: { label: 'Vắng mặt', className: 'is-absent' },
};

export default function EmsAttendanceWorkspace({ apiBase, theaterName }: Props) { // Hàm xử lý nghiệp vụ: EmsAttendanceWorkspace
  const today = new Date();
  const ninetyDaysAgo = new Date(today);
  ninetyDaysAgo.setDate(today.getDate() - 90);

  const [from, setFrom] = useState(isoDate(ninetyDaysAgo)); // State lưu trạng thái "from" hiển thị và cập nhật trên giao diện
  const [to, setTo] = useState(isoDate(today)); // State lưu trạng thái "to" hiển thị và cập nhật trên giao diện
  const [searchDraft, setSearchDraft] = useState(''); // State lưu trạng thái "searchDraft" hiển thị và cập nhật trên giao diện
  const [search, setSearch] = useState(''); // State lưu trạng thái "search" hiển thị và cập nhật trên giao diện
  const [status, setStatus] = useState('all'); // State lưu trạng thái "status" hiển thị và cập nhật trên giao diện
  const [page, setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [records, setRecords] = useState<AttendanceRecord[]>([]); // State lưu trạng thái "records" hiển thị và cập nhật trên giao diện
  const [summary, setSummary] = useState<AttendanceSummary>(EMPTY_SUMMARY);
  const [pagination, setPagination] = useState({ page: 1, per_page: 25, total: 0, total_pages: 1 }); // State lưu trạng thái "pagination" hiển thị và cập nhật trên giao diện
  const [loading, setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện

  const load = useCallback(async (signal?: AbortSignal) => { // Khai báo hàm xử lý "load" có cache tham chiếu
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams({ action: 'ems-attendance', from, to, status, search, page: String(page), per_page: '25' });
      const response = await fetch(`${apiBase}?${params.toString()}`, { credentials: 'include', signal }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const payload = await response.json() as AttendanceResponse;
      if (!response.ok || !payload.success) throw new Error(payload.message || 'Không thể tải dữ liệu chấm công.');
      setRecords(Array.isArray(payload.data) ? payload.data : []);
      setSummary(payload.summary || EMPTY_SUMMARY);
      setPagination(payload.pagination || { page: 1, per_page: 25, total: 0, total_pages: 1 });
    } catch (reason) {
      if ((reason as Error).name !== 'AbortError') {
        setRecords([]);
        setSummary(EMPTY_SUMMARY);
        setError(reason instanceof Error ? reason.message : 'Không thể kết nối máy chủ TMS.');
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }, [apiBase, from, page, search, status, to]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  }, [load]);

  const submitFilters = (event: FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: submitFilters
    event.preventDefault();
    setPage(1);
    setSearch(searchDraft.trim());
  };

  const setStatusFilter = (value: string) => { // Hàm xử lý sự kiện / nghiệp vụ: setStatusFilter
    setStatus(value);
    setPage(1);
  };

  return (
    <section className="ems-attendance" aria-label="Danh sách chấm công nhân viên EMS">
      <header className="ems-attendance-hero">
        <div className="ems-attendance-hero-icon"><UserCheck size={27} /></div>
        <div>
          <span>ĐỒNG BỘ EMS · CHỈ ĐỌC</span>
          <h1>Quản lý Chấm Công</h1>
          <p>Theo dõi check-in, check-out và thời gian làm việc của nhân viên trực tiếp từ Aurora DB.</p>
        </div>
        <div className="ems-attendance-source">
          <i />
          <div><b>Nguồn: EMS / Aurora DB</b><span>Tài khoản TMS · {theaterName || 'Aurora Cinema'}</span></div>
        </div>
      </header>

      <div className="ems-attendance-stats">
        <article><span className="stat-icon stat-blue"><UsersRound size={20} /></span><div><small>Bản ghi</small><strong>{summary.total}</strong><em>Trong khoảng đã chọn</em></div></article>
        <article><span className="stat-icon stat-green"><CheckCircle2 size={20} /></span><div><small>Đúng giờ</small><strong>{summary.on_time}</strong><em>{summary.completed} ca đã hoàn tất</em></div></article>
        <article><span className="stat-icon stat-amber"><Clock3 size={20} /></span><div><small>Cần lưu ý</small><strong>{summary.late + summary.early_leave}</strong><em>{summary.late} muộn · {summary.early_leave} về sớm</em></div></article>
        <article><span className="stat-icon stat-violet"><Timer size={20} /></span><div><small>Tổng giờ làm</small><strong>{summary.hours_worked.toLocaleString('vi-VN', { maximumFractionDigits: 1 })}h</strong><em>{summary.working} nhân viên đang trong ca</em></div></article>
      </div>

      <div className="ems-attendance-panel">
        <form className="ems-attendance-filters" onSubmit={submitFilters}>
          <label><span>Từ ngày</span><input type="date" value={from} max={to} onChange={event => { setFrom(event.target.value); setPage(1); }} /></label>
          <label><span>Đến ngày</span><input type="date" value={to} min={from} onChange={event => { setTo(event.target.value); setPage(1); }} /></label>
          <label><span>Trạng thái</span><select value={status} onChange={event => setStatusFilter(event.target.value)}><option value="all">Tất cả trạng thái</option><option value="on_time">Đúng giờ</option><option value="late">Đi muộn</option><option value="early_leave">Về sớm</option><option value="absent">Vắng mặt</option><option value="working">Đang trong ca</option><option value="completed">Đã check-out</option></select></label>
          <label className="attendance-search"><span>Tìm nhân viên</span><div><Search size={16} /><input value={searchDraft} onChange={event => setSearchDraft(event.target.value)} placeholder="Tên, mã NV hoặc bộ phận" /><button type="submit">Tìm</button></div></label>
          <button className="attendance-refresh" type="button" onClick={() => void load()} disabled={loading} title="Làm mới dữ liệu"><RefreshCw size={18} className={loading ? 'is-spinning' : ''} /></button>
        </form>

        <div className="ems-attendance-table-head"><div><b>Nhật ký vào / ra ca</b><span>{pagination.total} kết quả từ hệ thống EMS</span></div><span className="read-only-pill">Không cho phép chỉnh sửa tại TMS</span></div>

        {error ? (
          <div className="attendance-state attendance-error"><AlertCircle size={30} /><b>Không tải được danh sách chấm công</b><span>{error}</span><button type="button" onClick={() => void load()}>Thử lại</button></div>
        ) : loading ? (
          <div className="attendance-state"><LoaderCircle className="is-spinning" size={30} /><b>Đang đồng bộ dữ liệu EMS…</b><span>Vui lòng chờ trong giây lát.</span></div>
        ) : records.length === 0 ? (
          <div className="attendance-state"><CalendarDays size={31} /><b>Chưa có dữ liệu phù hợp</b><span>Hãy thay đổi khoảng ngày, trạng thái hoặc từ khóa tìm kiếm.</span></div>
        ) : (
          <div className="ems-attendance-table-wrap">
            <table>
              <thead><tr><th>Nhân viên</th><th>Ngày làm việc</th><th>Ca / vị trí</th><th>Check-in</th><th>Check-out</th><th>Giờ làm</th><th>Trạng thái</th><th>Ghi chú</th></tr></thead>
              <tbody>{records.map(record => {
                const meta = STATUS_META[record.status] || STATUS_META.on_time;
                return <tr key={record.id}>
                  <td><div className="employee-cell"><span>{record.employee_name.split(/\s+/).slice(-2).map(part => part[0]).join('').toUpperCase()}</span><div><b>{record.employee_name}</b><small>{record.staff_code} · {record.department}</small></div></div></td>
                  <td><b className="date-cell">{formatDate(record.date)}</b><small>{record.employee_role === 'manager' ? 'Quản lý EMS' : 'Nhân viên EMS'}</small></td>
                  <td><b>{record.shift_name || 'Chưa gắn ca'}</b><small>{record.shift_start && record.shift_end ? `${record.shift_start} – ${record.shift_end}` : record.location || 'Không có thông tin vị trí'}</small>{record.shift_start && record.location && <small>{record.location}</small>}</td>
                  <td><span className={`time-chip ${record.check_in ? 'has-value' : ''}`}>{record.check_in || '--:--'}</span></td>
                  <td><span className={`time-chip ${record.check_out ? 'has-value' : 'is-open'}`}>{record.check_out || (record.check_in ? 'Đang trong ca' : '--:--')}</span></td>
                  <td><b>{record.hours_worked.toLocaleString('vi-VN', { maximumFractionDigits: 1 })} giờ</b></td>
                  <td><span className={`attendance-status ${meta.className}`}><i />{meta.label}</span></td>
                  <td><p className="attendance-note" title={record.note || ''}>{record.note || '—'}</p></td>
                </tr>;
              })}</tbody>
            </table>
          </div>
        )}

        <footer className="ems-attendance-pagination">
          <span>Trang {pagination.page}/{pagination.total_pages} · {pagination.total} bản ghi</span>
          <div><button type="button" disabled={page <= 1 || loading} onClick={() => setPage(value => Math.max(1, value - 1))}><ChevronLeft size={17} />Trước</button><button type="button" disabled={page >= pagination.total_pages || loading} onClick={() => setPage(value => value + 1)}>Sau<ChevronRight size={17} /></button></div>
        </footer>
      </div>
    </section>
  );
}
