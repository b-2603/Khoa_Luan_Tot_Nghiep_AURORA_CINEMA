/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/PayrollAccountingWorkspace.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: payrolls
 * - Dịch vụ / Thư viện tích hợp: VietQR – SePay
 */
import { useEffect, useMemo, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {
  AlertTriangle,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  Copy,
  Download,
  FileSpreadsheet,
  Landmark,
  QrCode,
  RefreshCw,
  Search,
  WalletCards,
  X,
} from 'lucide-react';
import './PayrollAccountingWorkspace.css';

interface EmsPayrollItem {
  id: number;
  monthKey: string;
  employeeId: string;
  staffCode?: string;
  employeeName: string;
  department: string;
  bankName?: string;
  bankAccountNo?: string;
  bankAccountName?: string;
  hourlyRate: number;
  totalShifts: number;
  totalHours: number;
  nightHours: number;
  grossWage: number;
  nightAllowance: number;
  perfectBonus: number;
  manualBonus: number;
  latePenalty: number;
  manualDeduction: number;
  netPay: number;
  status: 'draft' | 'approved' | 'paid';
  submittedBy: string | null;
  submittedAt: string | null;
  paidBy: string | null;
  paidAt: string | null;
  paymentNote: string | null;
  paymentReference?: string | null;
  paymentTransferDate?: string | null;
  paymentEvidenceAvailable?: boolean;
}

interface EmsPayrollSummary {
  totalEmployees: number;
  totalFund: number;
  totalHours: number;
  approvedPendingPay: number;
  paidTotal: number;
  draftCount: number;
  approvedCount: number;
  paidCount: number;
  missingBankCount?: number;
}

interface PayrollAccountingWorkspaceProps {
  apiBase: string;
  canPay: boolean;
  notify: (message: string, tone?: 'success' | 'error' | 'info') => void;
}

const formatVnd = (n: number) => `${Math.round(n).toLocaleString('vi-VN')} đ`;
const todayInputDate = () => { // Hàm xử lý sự kiện / nghiệp vụ: todayInputDate
  const date = new Date();
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};

const getInitials = (name: string) => { // Hàm xử lý sự kiện / nghiệp vụ: getInitials
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return 'NV';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase();
};

const STATUS_LABEL: Record<EmsPayrollItem['status'], string> = {
  draft: 'Bản nháp EMS',
  approved: 'Đã chốt • Chờ chi',
  paid: 'Đã chi trả',
};

export default function PayrollAccountingWorkspace({ // Hàm xử lý nghiệp vụ: PayrollAccountingWorkspace
  apiBase,
  canPay,
  notify,
}: PayrollAccountingWorkspaceProps) {
  const now = new Date();
  const [month, setMonth] = useState( // State lưu trạng thái "month" hiển thị và cập nhật trên giao diện
    `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`
  );
  const [loading, setLoading] = useState(false); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [payingKey, setPayingKey] = useState<string | null>(null); // State lưu trạng thái "payingKey" hiển thị và cập nhật trên giao diện
  const [items, setItems] = useState<EmsPayrollItem[]>([]); // State lưu trạng thái "items" hiển thị và cập nhật trên giao diện
  const [summary, setSummary] = useState<EmsPayrollSummary>({
    totalEmployees: 0,
    totalFund: 0,
    totalHours: 0,
    approvedPendingPay: 0,
    paidTotal: 0,
    draftCount: 0,
    approvedCount: 0,
    paidCount: 0,
    missingBankCount: 0,
  });
  const [search, setSearch] = useState(''); // State lưu trạng thái "search" hiển thị và cập nhật trên giao diện
  const [statusFilter, setStatusFilter] = useState<'all' | 'approved' | 'paid' | 'draft' | 'missing_bank'>('all'); // State lưu trạng thái "statusFilter" hiển thị và cập nhật trên giao diện
  const [availableMonths, setAvailableMonths] = useState<string[]>([]); // State lưu trạng thái "availableMonths" hiển thị và cập nhật trên giao diện
  const [qrTarget, setQrTarget] = useState<EmsPayrollItem | null>(null);
  const [batchOpen, setBatchOpen] = useState(false); // State lưu trạng thái "batchOpen" hiển thị và cập nhật trên giao diện
  const [batchExported, setBatchExported] = useState(false); // State lưu trạng thái "batchExported" hiển thị và cập nhật trên giao diện
  const [paymentReference, setPaymentReference] = useState(''); // State lưu trạng thái "paymentReference" hiển thị và cập nhật trên giao diện
  const [paymentTransferDate, setPaymentTransferDate] = useState(todayInputDate); // State lưu trạng thái "paymentTransferDate" hiển thị và cập nhật trên giao diện
  const [paymentEvidenceFile, setPaymentEvidenceFile] = useState<File | null>(null);
  const [batchPaymentReference, setBatchPaymentReference] = useState(''); // State lưu trạng thái "batchPaymentReference" hiển thị và cập nhật trên giao diện
  const [batchTransferDate, setBatchTransferDate] = useState(todayInputDate); // State lưu trạng thái "batchTransferDate" hiển thị và cập nhật trên giao diện
  const [batchEvidenceFile, setBatchEvidenceFile] = useState<File | null>(null);
  const [batchManifest, setBatchManifest] = useState<Array<{ payrollId: number; employeeId: string; bankAccountNo: string; amount: number }>>([]); // State lưu trạng thái "batchManifest" hiển thị và cập nhật trên giao diện
  const autoSwitchedRef = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "autoSwitchedRef" không gây render lại

  const loadPayrolls = async (targetMonth = month) => { // Hàm xử lý sự kiện / nghiệp vụ: loadPayrolls
    setLoading(true);
    try {
      const res = await fetch(
        `${apiBase}?action=ems-payrolls&month=${encodeURIComponent(targetMonth)}`,
        { credentials: 'include', cache: 'no-store' }
      );
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Không thể tải quỹ lương EMS.');
      }
      const fetchedItems: EmsPayrollItem[] = Array.isArray(data.items) ? data.items : [];
      const avail: string[] = Array.isArray(data.availableMonths) ? data.availableMonths : [];
      setAvailableMonths(avail);

      // Lần đầu vào trang: nếu kỳ hiện tại rỗng nhưng DB đã có kỳ gần nhất từ EMS -> tự mở kỳ đó
      if (!autoSwitchedRef.current && fetchedItems.length === 0 && avail.length > 0 && avail[0] !== targetMonth) {
        autoSwitchedRef.current = true;
        setMonth(avail[0]);
        return;
      }
      autoSwitchedRef.current = true;
      setItems(fetchedItems);
      if (data.summary) setSummary(data.summary);
    } catch (err: any) {
      notify(err?.message || 'Không thể tải bảng lương từ EMS.', 'error');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    loadPayrolls(month);
  }, [month]);

  const changeMonth = (delta: number) => { // Hàm xử lý sự kiện / nghiệp vụ: changeMonth
    const [y, m] = month.split('-').map(Number);
    const d = new Date(y, m - 1 + delta, 1);
    setMonth(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`);
  };

  const handlePaySingle = async (item: EmsPayrollItem) => { // Hàm xử lý sự kiện / nghiệp vụ: handlePaySingle
    if (!canPay || item.status !== 'approved' || item.netPay <= 0) return;
    if (!item.bankAccountNo || !item.bankAccountNo.trim()) {
      notify(
        `Nhân sự ${item.employeeName} chưa cập nhật Số tài khoản MB Bank bắt buộc trong hồ sơ EMS. Không thể chi trả lương.`,
        'error'
      );
      return;
    }
    if (!paymentReference.trim() || !paymentTransferDate || !paymentEvidenceFile) {
      notify('Nhập mã giao dịch, ngày chuyển khoản và đính kèm biên lai ngân hàng trước khi xác nhận.', 'error');
      return;
    }
    setPayingKey(item.employeeId);
    try {
      const formData = new FormData();
      formData.append('month', month);
      formData.append('payrollId', String(item.id));
      formData.append('employeeId', item.employeeId);
      formData.append('paymentReference', paymentReference.trim());
      formData.append('transferDate', paymentTransferDate);
      formData.append('expectedAmount', String(Math.round(item.netPay)));
      formData.append('bankAccountNo', item.bankAccountNo.trim());
      formData.append('paymentNote', `Chi trả kỳ ${month} qua MB Bank (${item.bankAccountNo})`);
      formData.append('paymentEvidence', paymentEvidenceFile);
      const res = await fetch(`${apiBase}?action=ems-payroll-pay`, {
        method: 'POST',
        credentials: 'include',
        body: formData,
      });
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Xác nhận chi trả thất bại.');
      }
      notify(`Đã xác nhận chi trả lương cho ${item.employeeName} (MB Bank • ${item.bankAccountNo}).`, 'success');
      if (qrTarget?.employeeId === item.employeeId) setQrTarget(null);
      setPaymentReference('');
      setPaymentEvidenceFile(null);
      await loadPayrolls(month);
    } catch (err: any) {
      notify(err?.message || 'Không thể xác nhận chi trả.', 'error');
    } finally {
      setPayingKey(null);
    }
  };

  const handlePayAllApproved = async () => { // Hàm xử lý sự kiện / nghiệp vụ: handlePayAllApproved
    if (!canPay || summary.approvedCount === 0) return;
    if (!batchExported || batchManifest.length === 0 || !batchPaymentReference.trim() || !batchTransferDate || !batchEvidenceFile) {
      notify('Hãy xuất file chuyển khoản, nhập mã giao dịch/ngày chuyển và đính kèm biên lai ngân hàng.', 'error');
      return;
    }
    setPayingKey('ALL');
    try {
      const formData = new FormData();
      formData.append('month', month);
      formData.append('payAllApproved', '1');
      formData.append('paymentReference', batchPaymentReference.trim());
      formData.append('transferDate', batchTransferDate);
      formData.append('batchManifest', JSON.stringify(batchManifest));
      formData.append('paymentNote', `Chi trả hàng loạt kỳ ${month} qua MB Bank`);
      formData.append('paymentEvidence', batchEvidenceFile);
      const res = await fetch(`${apiBase}?action=ems-payroll-pay`, {
        method: 'POST',
        credentials: 'include',
        body: formData,
      });
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Chi trả hàng loạt thất bại.');
      }
      notify(data.message || 'Đã chi trả tất cả nhân sự đủ điều kiện.', 'success');
      setBatchOpen(false);
      setBatchPaymentReference('');
      setBatchEvidenceFile(null);
      setBatchManifest([]);
      await loadPayrolls(month);
    } catch (err: any) {
      notify(err?.message || 'Không thể chi trả hàng loạt.', 'error');
    } finally {
      setPayingKey(null);
    }
  };

  const missingBankCount = useMemo( // Tính toán và ghi nhớ (cache) dữ liệu "missingBankCount" để tối ưu tốc độ render
    () => items.filter((r) => !r.bankAccountNo?.trim()).length,
    [items]
  );

  const readyBankCount = items.length - missingBankCount;

  // Danh sách đủ điều kiện chi theo lô: đã chốt, có STK MB Bank, thực lãnh > 0
  const batchEligible = useMemo( // Tính toán và ghi nhớ (cache) dữ liệu "batchEligible" để tối ưu tốc độ render
    () => items.filter((r) => r.status === 'approved' && r.bankAccountNo?.trim() && r.netPay > 0),
    [items]
  );
  const batchMissingBank = useMemo( // Tính toán và ghi nhớ (cache) dữ liệu "batchMissingBank" để tối ưu tốc độ render
    () => items.filter((r) => r.status === 'approved' && !r.bankAccountNo?.trim()),
    [items]
  );
  const batchZeroPay = useMemo( // Tính toán và ghi nhớ (cache) dữ liệu "batchZeroPay" để tối ưu tốc độ render
    () => items.filter((r) => r.status === 'approved' && r.bankAccountNo?.trim() && r.netPay <= 0),
    [items]
  );
  const batchTotal = batchEligible.reduce((s, r) => s + r.netPay, 0);

  const stripVN = (s: string) =>
    s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').replace(/Đ/g, 'D');

  const exportBatchFile = () => { // Hàm xử lý sự kiện / nghiệp vụ: exportBatchFile
    if (batchEligible.length === 0) {
      notify('Không có nhân sự nào đủ điều kiện chi theo lô (đã chốt, có STK MB Bank, thực lãnh > 0).', 'error');
      return;
    }
    const esc = (v: string | number) => { // Hàm xử lý sự kiện / nghiệp vụ: esc
      const s = String(v ?? '');
      return /[",;\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    const header = ['STT', 'So tai khoan', 'Ten nguoi huong', 'Ngan hang', 'So tien', 'Noi dung chuyen khoan'];
    const lines = batchEligible.map((r, i) => [
      i + 1,
      `="${(r.bankAccountNo || '').trim()}"`,
      stripVN(r.bankAccountName || r.employeeName).toUpperCase(),
      'MB Bank',
      Math.round(r.netPay),
      stripVN(`AURORA CINEMA CHI LUONG ${r.monthKey} ${r.employeeName}`).toUpperCase(),
    ].map(esc).join(','));
    const csv = '\ufeff' + [header.join(','), ...lines].join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `Chi_luong_theo_lo_MBBank_${month}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
    setBatchManifest(batchEligible.map((r) => ({
      payrollId: r.id,
      employeeId: r.employeeId,
      bankAccountNo: (r.bankAccountNo || '').trim(),
      amount: Math.round(r.netPay),
    })));
    setBatchExported(true);
    notify(`Đã xuất file chi lương theo lô: ${batchEligible.length} nhân sự • ${formatVnd(batchTotal)}.`, 'success');
  };

  const filteredItems = useMemo(() => {
    const q = search.trim().toLowerCase();
    return items.filter((item) => {
      if (statusFilter === 'missing_bank') {
        if (item.bankAccountNo?.trim()) return false;
      } else if (statusFilter !== 'all' && item.status !== statusFilter) {
        return false;
      }
      if (!q) return true;
      return (
        item.employeeName.toLowerCase().includes(q) ||
        item.department.toLowerCase().includes(q) ||
        item.employeeId.toLowerCase().includes(q) ||
        (item.bankAccountNo || '').toLowerCase().includes(q)
      );
    });
  }, [items, search, statusFilter]);

  const copyText = (text: string, label: string) => {
    navigator.clipboard?.writeText(text).then(() => {
      notify(`Đã sao chép ${label}: ${text}`, 'info');
    });
  };

  return (
    <div className="tms-payroll">
      {/* 1. HERO HEADER */}
      <section className="tms-payroll-hero">
        <div className="tms-payroll-hero-left">
          <div className="tms-payroll-hero-icon">
            <WalletCards size={24} />
          </div>
          <div>
            <span className="tms-payroll-hero-eyebrow">QUỸ LƯƠNG NHÂN SỰ • ĐỒNG BỘ EMS</span>
            <h1>Quỹ lương nhân sự • Kỳ {month}</h1>
            <p>
              Tiếp nhận bảng công đã chốt từ Quản lý EMS, đối chiếu STK <strong>MB Bank</strong> bắt buộc và tất toán lương.
            </p>
            {availableMonths.length > 0 && (
              <div className="tms-payroll-months">
                <span className="tms-payroll-months-label">Kỳ đã đồng bộ:</span>
                {availableMonths.map((mk) => (
                  <button
                    key={mk}
                    type="button"
                    onClick={() => setMonth(mk)}
                    className={`tms-payroll-month-chip ${mk === month ? 'active' : ''}`}
                  >
                    {mk}
                  </button>
                ))}
              </div>
            )}
          </div>
        </div>

        <div className="tms-payroll-hero-actions">
          <div className="tms-payroll-switcher">
            <button type="button" onClick={() => changeMonth(-1)} title="Tháng trước">
              <ChevronLeft size={16} />
            </button>
            <span>{month}</span>
            <button type="button" onClick={() => changeMonth(1)} title="Tháng sau">
              <ChevronRight size={16} />
            </button>
          </div>

          <button
            type="button"
            className="tms-payroll-btn tms-payroll-btn-outline"
            onClick={() => loadPayrolls(month)}
            disabled={loading}
          >
            <RefreshCw size={15} className={loading ? 'is-spinning' : ''} />
            Đồng bộ EMS
          </button>

          {canPay && summary.approvedCount > 0 && (
            <button
              type="button"
              className="tms-payroll-btn tms-payroll-btn-payall"
              onClick={() => {
                setBatchExported(false);
                setBatchPaymentReference('');
                setBatchTransferDate(todayInputDate());
                setBatchEvidenceFile(null);
                setBatchManifest([]);
                setBatchOpen(true);
              }}
              disabled={payingKey === 'ALL'}
            >
              <FileSpreadsheet size={15} />
              {payingKey === 'ALL'
                ? 'Đang tất toán...'
                : `Chi lương theo lô (${summary.approvedCount})`}
            </button>
          )}
        </div>
      </section>

      {/* 2. KPI SUMMARY CARDS */}
      <section className="tms-payroll-stats">
        <article className="tms-payroll-stat">
          <div className="tms-payroll-stat-icon is-navy">
            <WalletCards size={20} />
          </div>
          <div className="tms-payroll-stat-body">
            <small>Tổng quỹ lương kỳ {month}</small>
            <strong>{formatVnd(summary.totalFund)}</strong>
            <em>{summary.totalEmployees} nhân sự • {summary.totalHours} giờ công</em>
          </div>
        </article>

        <article className="tms-payroll-stat">
          <div className="tms-payroll-stat-icon is-amber">
            <Clock size={20} />
          </div>
          <div className="tms-payroll-stat-body">
            <small>Đã chốt • Chờ giải ngân</small>
            <strong style={{ color: '#b45309' }}>{formatVnd(summary.approvedPendingPay)}</strong>
            <em>{summary.approvedCount} nhân sự chờ Kế toán chi</em>
          </div>
        </article>

        <article className="tms-payroll-stat">
          <div className="tms-payroll-stat-icon is-green">
            <CheckCircle2 size={20} />
          </div>
          <div className="tms-payroll-stat-body">
            <small>Đã chi trả thành công</small>
            <strong style={{ color: '#059669' }}>{formatVnd(summary.paidTotal)}</strong>
            <em>{summary.paidCount}/{summary.totalEmployees} nhân sự đã nhận lương</em>
          </div>
        </article>

        <article className="tms-payroll-stat">
          <div className={`tms-payroll-stat-icon ${missingBankCount > 0 ? 'is-rose' : 'is-indigo'}`}>
            <Landmark size={20} />
          </div>
          <div className="tms-payroll-stat-body">
            <small>Tài khoản MB Bank</small>
            <strong style={{ color: missingBankCount > 0 ? '#be123c' : '#3730a3' }}>
              {readyBankCount}/{items.length}
            </strong>
            <em>
              {missingBankCount > 0
                ? `${missingBankCount} nhân sự chưa cập nhật STK`
                : '100% nhân sự đã xác thực STK'}
            </em>
          </div>
        </article>
      </section>

      {/* 3. BANNER CẢNH BÁO THIẾU STK */}
      {missingBankCount > 0 && (
        <div className="tms-payroll-bank-alert">
          <div className="tms-payroll-bank-alert-left">
            <AlertTriangle size={17} style={{ flexShrink: 0, color: '#d97706' }} />
            <span>
              Có <strong>{missingBankCount} nhân sự</strong> chưa cập nhật{' '}
              <strong>Số tài khoản MB Bank</strong> bắt buộc trong mục <em>Hồ sơ cá nhân</em> bên EMS. Hệ thống tạm khóa chi trả cho đến khi nhân sự bổ sung STK.
            </span>
          </div>
          <button
            type="button"
            onClick={() => setStatusFilter(statusFilter === 'missing_bank' ? 'all' : 'missing_bank')}
          >
            {statusFilter === 'missing_bank' ? 'Hiện tất cả nhân sự' : `Lọc ${missingBankCount} người thiếu STK`}
          </button>
        </div>
      )}

      {/* 4. BẢNG CHI TIẾT QUỸ LƯƠNG */}
      <section className="tms-payroll-panel">
        <div className="tms-payroll-toolbar">
          <div className="tms-payroll-search">
            <Search size={15} />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Tìm tên nhân sự, bộ phận, số tài khoản..."
            />
          </div>

          <div className="tms-payroll-tabs">
            {(['all', 'approved', 'paid', 'draft'] as const).map((st) => (
              <button
                key={st}
                type="button"
                onClick={() => setStatusFilter(st)}
                className={`tms-payroll-tab ${statusFilter === st ? 'active' : ''}`}
              >
                {st === 'all'
                  ? `Tất cả (${items.length})`
                  : st === 'approved'
                    ? `Chờ chi (${summary.approvedCount})`
                    : st === 'paid'
                      ? `Đã chi (${summary.paidCount})`
                      : `Nháp (${summary.draftCount})`}
              </button>
            ))}
            {missingBankCount > 0 && (
              <button
                type="button"
                onClick={() => setStatusFilter('missing_bank')}
                className={`tms-payroll-tab is-warn ${statusFilter === 'missing_bank' ? 'active' : ''}`}
              >
                Thiếu STK ({missingBankCount})
              </button>
            )}
          </div>
        </div>

        {loading ? (
          <div className="tms-payroll-empty">
            <RefreshCw size={26} className="is-spinning" style={{ color: '#2563eb' }} />
            <strong>Đang đồng bộ bảng lương từ Aurora DB...</strong>
          </div>
        ) : filteredItems.length === 0 ? (
          <div className="tms-payroll-empty">
            <Clock size={30} style={{ opacity: 0.45 }} />
            <strong>
              {items.length === 0
                ? `Chưa có bảng lương kỳ ${month} từ EMS`
                : 'Không có nhân sự phù hợp bộ lọc'}
            </strong>
            <span>
              {items.length === 0
                ? 'Quản lý EMS vào mục Chấm công → Bảng lương, bấm "Chốt Lương Toàn Rạp" hoặc "Gửi Kế Toán TMS" để đẩy dữ liệu sang đây.'
                : 'Hãy thử đổi từ khóa tìm kiếm hoặc chọn lại trạng thái lọc.'}
            </span>
          </div>
        ) : (
          <div className="tms-payroll-table-wrap">
            <table className="tms-payroll-table">
              <thead>
                <tr>
                  <th>Nhân sự</th>
                  <th>Tài khoản nhận lương (MB Bank)</th>
                  <th>Giờ công</th>
                  <th className="is-num">Lương giờ</th>
                  <th className="is-num">Phụ cấp & Thưởng</th>
                  <th className="is-num">Khấu trừ</th>
                  <th className="is-num">Thực lãnh</th>
                  <th>Trạng thái</th>
                  <th>Tất toán</th>
                </tr>
              </thead>
              <tbody>
                {filteredItems.map((row) => {
                  const bonusTotal = row.nightAllowance + row.perfectBonus + row.manualBonus;
                  const deductTotal = row.latePenalty + row.manualDeduction;
                  const hasBank = Boolean(row.bankAccountNo && row.bankAccountNo.trim());
                  return (
                    <tr key={row.employeeId}>
                      <td>
                        <div className="tms-payroll-emp">
                          <div className="tms-payroll-avatar">{getInitials(row.employeeName)}</div>
                          <div>
                            <div className="tms-payroll-emp-name">{row.employeeName}</div>
                            <div className="tms-payroll-emp-sub">
                              {row.department} • {formatVnd(row.hourlyRate)}/h
                            </div>
                          </div>
                        </div>
                      </td>
                      <td>
                        {hasBank ? (
                          <div className="tms-payroll-bank-box">
                            <div className="tms-payroll-bank-top">
                              <span className="tms-payroll-bank-tag">
                                <Landmark size={11} />
                                {row.bankName || 'MB Bank'}
                              </span>
                              <span className="tms-payroll-bank-no">{row.bankAccountNo}</span>
                            </div>
                            <div className="tms-payroll-bank-holder">
                              {row.bankAccountName || row.employeeName}
                            </div>
                          </div>
                        ) : (
                          <div className="tms-payroll-bank-box">
                            <span className="tms-payroll-bank-missing">
                              <AlertTriangle size={12} />
                              Chưa có STK MB Bank
                            </span>
                            <span className="tms-payroll-bank-hint">Cập nhật ở Hồ sơ EMS</span>
                          </div>
                        )}
                      </td>
                      <td>
                        <div style={{ fontWeight: 800, fontFamily: 'monospace' }}>{row.totalHours}h</div>
                        <div style={{ fontSize: 11, color: '#64748b' }}>
                          {row.totalShifts} ca{row.nightHours > 0 ? ` • ${row.nightHours}h đêm` : ''}
                        </div>
                      </td>
                      <td className="is-num" style={{ fontWeight: 600 }}>
                        {formatVnd(row.grossWage)}
                      </td>
                      <td className="is-num" style={{ fontWeight: 700, color: bonusTotal > 0 ? '#059669' : '#94a3b8' }}>
                        {bonusTotal > 0 ? `+${formatVnd(bonusTotal)}` : '—'}
                      </td>
                      <td className="is-num" style={{ fontWeight: 700, color: deductTotal > 0 ? '#dc2626' : '#94a3b8' }}>
                        {deductTotal > 0 ? `-${formatVnd(deductTotal)}` : '—'}
                      </td>
                      <td className="is-num">
                        <span className="tms-payroll-net">{formatVnd(row.netPay)}</span>
                      </td>
                      <td>
                        <span className={`tms-payroll-status is-${row.status}`}>
                          <i />
                          {STATUS_LABEL[row.status]}
                        </span>
                        {row.paidAt && (
                          <div className="tms-payroll-paid-meta">
                            {row.paidAt.slice(0, 16)} {row.paidBy ? `• ${row.paidBy}` : ''}
                            {row.paymentTransferDate && <span> · Chuyển ngày {row.paymentTransferDate}</span>}
                            {row.paymentReference && <span> · Mã GD {row.paymentReference}</span>}
                            {row.paymentEvidenceAvailable && (
                              <a
                                href={`${apiBase}?action=ems-payroll-payment-evidence&month=${encodeURIComponent(row.monthKey)}&payrollId=${row.id}`}
                                target="_blank"
                                rel="noreferrer"
                                className="tms-payroll-evidence-link"
                              >
                                Xem biên lai
                              </a>
                            )}
                          </div>
                        )}
                      </td>
                      <td>
                        {row.status === 'paid' ? (
                          <span style={{ fontSize: 12, fontWeight: 800, color: '#059669' }}>
                            ✓ Hoàn tất
                          </span>
                        ) : canPay ? (
                          row.status === 'approved' && row.netPay > 0 && hasBank ? (
                            <div className="tms-payroll-actions-cell">
                              <button
                                type="button"
                                className="tms-payroll-qr-btn"
                                onClick={() => {
                                  setPaymentReference('');
                                  setPaymentTransferDate(todayInputDate());
                                  setPaymentEvidenceFile(null);
                                  setQrTarget(row);
                                }}
                                title="Mở VietQR và nhập thông tin đối soát sau khi chuyển thành công"
                              >
                                <QrCode size={13} />
                                Thanh toán
                              </button>
                            </div>
                          ) : row.status !== 'approved' ? (
                            <span style={{ fontSize: 11, color: '#94a3b8' }}>Chờ EMS chốt lương</span>
                          ) : row.netPay <= 0 ? (
                            <span style={{ fontSize: 11, color: '#94a3b8' }}>Không có khoản chi</span>
                          ) : (
                            <button
                              type="button"
                              disabled
                              className="tms-payroll-pay-btn"
                              title="Nhân sự chưa cập nhật Số tài khoản MB Bank bắt buộc bên hồ sơ EMS"
                            >
                              Thiếu STK
                            </button>
                          )
                        ) : (
                          <span style={{ fontSize: 12, color: '#94a3b8' }}>Chỉ xem</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* 5. MODAL VIETQR TẤT TOÁN LƯƠNG */}
      {qrTarget && qrTarget.bankAccountNo && (
        <div className="tms-payroll-modal-backdrop" onClick={() => setQrTarget(null)}>
          <div className="tms-payroll-modal" onClick={(e) => e.stopPropagation()}>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 14 }}>
              <div>
                <div style={{ fontSize: 15, fontWeight: 800, color: '#0f172a' }}>
                  VietQR Tất Toán Lương • MB Bank
                </div>
                <div style={{ fontSize: 12, color: '#64748b', marginTop: 2 }}>
                  Kỳ lương {qrTarget.monthKey} • {qrTarget.employeeName}
                </div>
              </div>
              <button
                type="button"
                onClick={() => setQrTarget(null)}
                style={{
                  width: 32,
                  height: 32,
                  borderRadius: 999,
                  border: '1px solid #e2e8f0',
                  background: '#f8fafc',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  cursor: 'pointer',
                  color: '#475569',
                }}
              >
                <X size={16} />
              </button>
            </div>

            <div
              style={{
                background: '#f8fafc',
                border: '1px solid #e2e8f0',
                borderRadius: 16,
                padding: 12,
                textAlign: 'center',
              }}
            >
              <img
                src={`https://img.vietqr.io/image/MB-${encodeURIComponent(qrTarget.bankAccountNo.trim())}-compact2.png?amount=${Math.max(0, Math.round(qrTarget.netPay))}&addInfo=${encodeURIComponent(`LUONG ${qrTarget.monthKey} ${qrTarget.employeeName}`)}&accountName=${encodeURIComponent(qrTarget.bankAccountName || qrTarget.employeeName)}`}
                alt="VietQR MB Bank"
                style={{ width: '100%', maxWidth: 270, borderRadius: 12, margin: '0 auto', display: 'block' }}
              />
            </div>

            <div
              style={{
                marginTop: 14,
                padding: 12,
                borderRadius: 12,
                background: '#f8fafc',
                border: '1px solid #e2e8f0',
                fontSize: 12.5,
                display: 'flex',
                flexDirection: 'column',
                gap: 7,
              }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <span style={{ color: '#64748b' }}>Ngân hàng:</span>
                <strong style={{ color: '#3730a3' }}>MB Bank (Ngân hàng Quân Đội)</strong>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <span style={{ color: '#64748b' }}>Số tài khoản:</span>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                  <strong style={{ fontFamily: 'monospace', color: '#0f172a' }}>{qrTarget.bankAccountNo}</strong>
                  <button
                    type="button"
                    onClick={() => copyText(qrTarget.bankAccountNo || '', 'STK MB Bank')}
                    style={{ border: 0, background: 'transparent', color: '#2563eb', cursor: 'pointer', padding: 2 }}
                    title="Sao chép STK"
                  >
                    <Copy size={13} />
                  </button>
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <span style={{ color: '#64748b' }}>Chủ tài khoản:</span>
                <strong style={{ textTransform: 'uppercase', color: '#0f172a' }}>
                  {qrTarget.bankAccountName || qrTarget.employeeName}
                </strong>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', borderTop: '1px dashed #cbd5e1', paddingTop: 7 }}>
                <span style={{ color: '#64748b' }}>Số tiền thực lãnh:</span>
                <strong style={{ fontFamily: 'monospace', color: '#059669', fontSize: 15 }}>
                  {formatVnd(qrTarget.netPay)}
                </strong>
              </div>
            </div>

            <div className="tms-payroll-payment-proof">
              <label htmlFor="payroll-payment-reference">Mã giao dịch ngân hàng <strong>*</strong></label>
              <input
                id="payroll-payment-reference"
                value={paymentReference}
                onChange={(event) => setPaymentReference(event.target.value)}
                maxLength={120}
                placeholder="Nhập mã giao dịch báo thành công từ MB Bank"
                autoComplete="off"
              />
              <label htmlFor="payroll-transfer-date">Ngày chuyển khoản <strong>*</strong></label>
              <input
                id="payroll-transfer-date"
                type="date"
                value={paymentTransferDate}
                onChange={(event) => setPaymentTransferDate(event.target.value)}
                max={todayInputDate()}
              />
              <label htmlFor="payroll-payment-evidence">Biên lai / xác nhận thành công của ngân hàng <strong>*</strong></label>
              <input
                id="payroll-payment-evidence"
                type="file"
                accept=".pdf,.png,.jpg,.jpeg,.webp,application/pdf,image/png,image/jpeg,image/webp"
                onChange={(event) => {
                  const file = event.target.files?.[0] || null;
                  if (file && file.size > 10 * 1024 * 1024) {
                    notify('Biên lai tối đa 10 MB.', 'error');
                    event.target.value = '';
                    setPaymentEvidenceFile(null);
                    return;
                  }
                  setPaymentEvidenceFile(file);
                }}
              />
              <small>Chỉ xác nhận sau khi MB Bank báo giao dịch thành công. Chấp nhận PDF, PNG, JPG hoặc WEBP tối đa 10 MB.</small>
            </div>

            <div style={{ display: 'flex', gap: 10, marginTop: 16 }}>
              <button
                type="button"
                onClick={() => setQrTarget(null)}
                style={{
                  flex: 1,
                  padding: '9px 12px',
                  borderRadius: 10,
                  border: '1px solid #cbd5e1',
                  background: '#ffffff',
                  color: '#334155',
                  fontWeight: 700,
                  fontSize: 13,
                  cursor: 'pointer',
                }}
              >
                Đóng
              </button>
              <button
                type="button"
                disabled={payingKey === qrTarget.employeeId || paymentReference.trim().length < 4 || !paymentTransferDate || !paymentEvidenceFile}
                onClick={() => handlePaySingle(qrTarget)}
                style={{
                  flex: 2,
                  padding: '9px 12px',
                  borderRadius: 10,
                  border: 0,
                  background: paymentReference.trim().length < 4 || !paymentTransferDate || !paymentEvidenceFile ? '#94a3b8' : '#059669',
                  color: '#ffffff',
                  fontWeight: 700,
                  fontSize: 13,
                  cursor: 'pointer',
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  gap: 6,
                }}
              >
                <CheckCircle2 size={15} />
                {payingKey === qrTarget.employeeId ? 'Đang lưu đối soát...' : 'Xác nhận chuyển khoản thành công'}
              </button>
            </div>
          </div>
        </div>
      )}
      {/* 6. MODAL CHI LƯƠNG THEO LÔ (MB BANK) */}
      {batchOpen && (
        <div className="tms-payroll-modal-backdrop" onClick={() => setBatchOpen(false)}>
          <div className="tms-payroll-modal" style={{ maxWidth: 560 }} onClick={(e) => e.stopPropagation()}>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 12 }}>
              <div>
                <div style={{ fontSize: 15, fontWeight: 800, color: '#0f172a' }}>Chi lương theo lô • MB Bank</div>
                <div style={{ fontSize: 12, color: '#64748b', marginTop: 2 }}>
                  Kỳ lương {month} • Chuyển 1 lần cho toàn bộ nhân sự qua Internet Banking doanh nghiệp
                </div>
              </div>
              <button
                type="button"
                onClick={() => setBatchOpen(false)}
                style={{ width: 32, height: 32, borderRadius: 999, border: '1px solid #e2e8f0', background: '#f8fafc', display: 'flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer', color: '#475569' }}
              >
                <X size={16} />
              </button>
            </div>

            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: 10, marginBottom: 14 }}>
              <div style={{ padding: 12, borderRadius: 12, background: '#ecfdf5', border: '1px solid #a7f3d0' }}>
                <div style={{ fontSize: 11, color: '#065f46', fontWeight: 700 }}>Đủ điều kiện chi</div>
                <div style={{ fontSize: 20, fontWeight: 900, color: '#059669' }}>{batchEligible.length}</div>
                <div style={{ fontSize: 11, color: '#047857', fontFamily: 'monospace', fontWeight: 700 }}>{formatVnd(batchTotal)}</div>
              </div>
              <div style={{ padding: 12, borderRadius: 12, background: '#fef2f2', border: '1px solid #fecaca' }}>
                <div style={{ fontSize: 11, color: '#991b1b', fontWeight: 700 }}>Thiếu STK MB Bank</div>
                <div style={{ fontSize: 20, fontWeight: 900, color: '#b91c1c' }}>{batchMissingBank.length}</div>
                <div style={{ fontSize: 11, color: '#b91c1c' }}>Tạm giữ lại kỳ sau</div>
              </div>
              <div style={{ padding: 12, borderRadius: 12, background: '#f8fafc', border: '1px solid #e2e8f0' }}>
                <div style={{ fontSize: 11, color: '#475569', fontWeight: 700 }}>Thực lãnh 0 đ</div>
                <div style={{ fontSize: 20, fontWeight: 900, color: '#334155' }}>{batchZeroPay.length}</div>
                <div style={{ fontSize: 11, color: '#64748b' }}>Không đưa vào file</div>
              </div>
            </div>

            <ol style={{ margin: '0 0 14px', paddingLeft: 18, fontSize: 12.5, color: '#334155', lineHeight: 1.65 }}>
              <li><strong>Tải file chi lương theo lô</strong> (STK, tên người hưởng, số tiền, nội dung) do hệ thống tự lập.</li>
              <li>Đăng nhập <strong>MB BIZ</strong> (Internet Banking doanh nghiệp) → <em>Chuyển tiền theo lô / Chi lương</em> → tải file lên và duyệt <strong>1 lần</strong> cho tất cả.</li>
              <li>Sau khi ngân hàng báo thành công, bấm <strong>Xác nhận đã chi theo lô</strong> để TMS ghi nhận đã chi trả.</li>
            </ol>

            <div className="tms-payroll-payment-proof">
              <label htmlFor="payroll-batch-reference">Mã giao dịch lô từ MB BIZ <strong>*</strong></label>
              <input
                id="payroll-batch-reference"
                value={batchPaymentReference}
                onChange={(event) => setBatchPaymentReference(event.target.value)}
                maxLength={120}
                placeholder="Nhập mã giao dịch / mã lô báo thành công"
                autoComplete="off"
              />
              <label htmlFor="payroll-batch-date">Ngày chuyển khoản <strong>*</strong></label>
              <input
                id="payroll-batch-date"
                type="date"
                value={batchTransferDate}
                onChange={(event) => setBatchTransferDate(event.target.value)}
                max={todayInputDate()}
              />
              <label htmlFor="payroll-batch-evidence">Biên lai / kết quả giao dịch lô <strong>*</strong></label>
              <input
                id="payroll-batch-evidence"
                type="file"
                accept=".pdf,.png,.jpg,.jpeg,.webp,application/pdf,image/png,image/jpeg,image/webp"
                onChange={(event) => {
                  const file = event.target.files?.[0] || null;
                  if (file && file.size > 10 * 1024 * 1024) {
                    notify('Biên lai tối đa 10 MB.', 'error');
                    event.target.value = '';
                    setBatchEvidenceFile(null);
                    return;
                  }
                  setBatchEvidenceFile(file);
                }}
              />
              <small>Đính kèm chứng từ ngân hàng thể hiện lô đã chuyển thành công (PDF, PNG, JPG hoặc WEBP, tối đa 10 MB).</small>
              {!batchExported && <small className="tms-payroll-proof-warning">Cần tải file chi lương theo lô trước khi xác nhận.</small>}
            </div>

            {batchMissingBank.length > 0 && (
              <div style={{ marginBottom: 14, padding: '9px 12px', borderRadius: 10, background: '#fffbeb', border: '1px solid #fcd34d', fontSize: 12, color: '#92400e' }}>
                Chưa có STK: {batchMissingBank.slice(0, 5).map((r) => r.employeeName).join(', ')}
                {batchMissingBank.length > 5 ? ` và ${batchMissingBank.length - 5} người khác` : ''}.
              </div>
            )}

            <div style={{ display: 'flex', gap: 10 }}>
              <button
                type="button"
                onClick={exportBatchFile}
                disabled={batchEligible.length === 0}
                style={{ flex: 1, padding: '10px 12px', borderRadius: 10, border: '1px solid #c7d2fe', background: '#eef2ff', color: '#3730a3', fontWeight: 700, fontSize: 13, cursor: batchEligible.length === 0 ? 'not-allowed' : 'pointer', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: 6, opacity: batchEligible.length === 0 ? 0.55 : 1 }}
              >
                <Download size={15} />
                Tải file chi theo lô
              </button>
              <button
                type="button"
                disabled={!batchExported || batchManifest.length === 0 || batchPaymentReference.trim().length < 4 || !batchTransferDate || !batchEvidenceFile || payingKey === 'ALL' || batchEligible.length === 0}
                title={!batchExported ? 'Hãy tải file và chuyển khoản trên MB BIZ trước' : ''}
                onClick={() => { void handlePayAllApproved(); }}
                style={{ flex: 1, padding: '10px 12px', borderRadius: 10, border: 0, background: !batchExported || batchManifest.length === 0 || batchPaymentReference.trim().length < 4 || !batchEvidenceFile ? '#94a3b8' : '#059669', color: '#fff', fontWeight: 700, fontSize: 13, cursor: !batchExported || batchManifest.length === 0 || batchPaymentReference.trim().length < 4 || !batchEvidenceFile ? 'not-allowed' : 'pointer', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: 6 }}
              >
                <CheckCircle2 size={15} />
                {payingKey === 'ALL' ? 'Đang ghi nhận...' : 'Xác nhận đã chi theo lô'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
