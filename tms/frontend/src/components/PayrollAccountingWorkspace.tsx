import { useEffect, useMemo, useState } from 'react';
import {
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  RefreshCw,
  Search,
  WalletCards,
} from 'lucide-react';

interface EmsPayrollItem {
  id: number;
  monthKey: string;
  employeeId: string;
  employeeName: string;
  department: string;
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
}

interface PayrollAccountingWorkspaceProps {
  apiBase: string;
  role: string;
  notify: (message: string, tone?: 'success' | 'error' | 'info') => void;
}

const formatVnd = (n: number) => `${Math.round(n).toLocaleString('vi-VN')} đ`;

const STATUS_STYLE: Record<EmsPayrollItem['status'], { label: string; bg: string; color: string; border: string }> = {
  draft: { label: 'Bản nháp EMS', bg: '#f1f5f9', color: '#475569', border: '#cbd5e1' },
  approved: { label: 'Đã chốt • Chờ chi', bg: '#fef3c7', color: '#92400e', border: '#fcd34d' },
  paid: { label: 'Đã chi trả', bg: '#ecfdf5', color: '#065f46', border: '#a7f3d0' },
};

export default function PayrollAccountingWorkspace({
  apiBase,
  role,
  notify,
}: PayrollAccountingWorkspaceProps) {
  const now = new Date();
  const [month, setMonth] = useState(
    `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`
  );
  const [loading, setLoading] = useState(false);
  const [payingKey, setPayingKey] = useState<string | null>(null);
  const [items, setItems] = useState<EmsPayrollItem[]>([]);
  const [summary, setSummary] = useState<EmsPayrollSummary>({
    totalEmployees: 0,
    totalFund: 0,
    totalHours: 0,
    approvedPendingPay: 0,
    paidTotal: 0,
    draftCount: 0,
    approvedCount: 0,
    paidCount: 0,
  });
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState<'all' | 'draft' | 'approved' | 'paid'>('all');
  const [availableMonths, setAvailableMonths] = useState<string[]>([]);

  const canPay = role === 'accounting' || role === 'super_admin' || role === 'cinema_admin';

  const loadPayrolls = async (targetMonth = month) => {
    setLoading(true);
    try {
      const res = await fetch(
        `${apiBase}?action=ems-payrolls&month=${encodeURIComponent(targetMonth)}`,
        { credentials: 'include' }
      );
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Không thể tải quỹ lương EMS.');
      }
      setItems(Array.isArray(data.items) ? data.items : []);
      if (Array.isArray(data.availableMonths)) setAvailableMonths(data.availableMonths);
      if (data.summary) setSummary(data.summary);
    } catch (err: any) {
      notify(err?.message || 'Không thể tải bảng lương từ EMS.', 'error');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadPayrolls(month);
  }, [month]);

  const changeMonth = (delta: number) => {
    const [y, m] = month.split('-').map(Number);
    const d = new Date(y, m - 1 + delta, 1);
    setMonth(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`);
  };

  const handlePaySingle = async (item: EmsPayrollItem) => {
    if (!canPay || item.status === 'paid') return;
    setPayingKey(item.employeeId);
    try {
      const res = await fetch(`${apiBase}?action=ems-payroll-pay`, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          month,
          employeeId: item.employeeId,
          paymentNote: `Chi trả kỳ ${month}`,
        }),
      });
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Xác nhận chi trả thất bại.');
      }
      notify(`Đã xác nhận chi trả lương cho ${item.employeeName}.`, 'success');
      await loadPayrolls(month);
    } catch (err: any) {
      notify(err?.message || 'Không thể xác nhận chi trả.', 'error');
    } finally {
      setPayingKey(null);
    }
  };

  const handlePayAllApproved = async () => {
    if (!canPay || summary.approvedCount === 0) return;
    setPayingKey('ALL');
    try {
      const res = await fetch(`${apiBase}?action=ems-payroll-pay`, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          month,
          payAllApproved: true,
          paymentNote: `Chi trả hàng loạt kỳ ${month}`,
        }),
      });
      const data = await res.json();
      if (!res.ok || !data?.success) {
        throw new Error(data?.message || 'Chi trả hàng loạt thất bại.');
      }
      notify(data.message || 'Đã chi trả tất cả nhân sự đã chốt lương.', 'success');
      await loadPayrolls(month);
    } catch (err: any) {
      notify(err?.message || 'Không thể chi trả hàng loạt.', 'error');
    } finally {
      setPayingKey(null);
    }
  };

  const filteredItems = useMemo(() => {
    const q = search.trim().toLowerCase();
    return items.filter((item) => {
      if (statusFilter !== 'all' && item.status !== statusFilter) return false;
      if (!q) return true;
      return (
        item.employeeName.toLowerCase().includes(q) ||
        item.department.toLowerCase().includes(q) ||
        item.employeeId.toLowerCase().includes(q)
      );
    });
  }, [items, search, statusFilter]);

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 18 }}>
      {/* Header */}
      <div
        style={{
          background: '#fff',
          border: '1px solid #e2e8f0',
          borderRadius: 14,
          padding: '16px 20px',
          display: 'flex',
          flexWrap: 'wrap',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 12,
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
          <div
            style={{
              width: 42,
              height: 42,
              borderRadius: 12,
              background: '#0f172a',
              color: '#fbbf24',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
            }}
          >
            <WalletCards size={20} />
          </div>
          <div>
            <div style={{ fontSize: '1.05rem', fontWeight: 800, color: '#0f172a' }}>
              Quỹ lương nhân sự (EMS) • Kỳ {month}
            </div>
            <div style={{ fontSize: '0.8rem', color: '#64748b', marginTop: 2 }}>
              Tiếp nhận bảng công đã chốt từ Quản lý EMS và xác nhận chi trả
            </div>
            {availableMonths.length > 0 && (
              <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap', marginTop: 6 }}>
                <span style={{ fontSize: '0.72rem', color: '#64748b', fontWeight: 600 }}>Kỳ đã đồng bộ:</span>
                {availableMonths.map((mk) => (
                  <button
                    key={mk}
                    type="button"
                    onClick={() => setMonth(mk)}
                    style={{
                      border: mk === month ? '1px solid #0f172a' : '1px solid #cbd5e1',
                      background: mk === month ? '#0f172a' : '#f8fafc',
                      color: mk === month ? '#fbbf24' : '#334155',
                      fontSize: '0.72rem',
                      fontWeight: 700,
                      fontFamily: 'monospace',
                      padding: '2px 8px',
                      borderRadius: 999,
                      cursor: 'pointer',
                    }}
                  >
                    {mk}
                  </button>
                ))}
              </div>
            )}
          </div>
        </div>

        <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
          <div
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              background: '#f8fafc',
              border: '1px solid #e2e8f0',
              borderRadius: 10,
              padding: 3,
            }}
          >
            <button
              type="button"
              onClick={() => changeMonth(-1)}
              style={{
                border: 'none',
                background: 'transparent',
                padding: '6px 8px',
                cursor: 'pointer',
                color: '#334155',
                borderRadius: 8,
              }}
            >
              <ChevronLeft size={16} />
            </button>
            <span style={{ padding: '0 10px', fontWeight: 800, fontFamily: 'monospace', fontSize: '0.88rem' }}>
              {month}
            </span>
            <button
              type="button"
              onClick={() => changeMonth(1)}
              style={{
                border: 'none',
                background: 'transparent',
                padding: '6px 8px',
                cursor: 'pointer',
                color: '#334155',
                borderRadius: 8,
              }}
            >
              <ChevronRight size={16} />
            </button>
          </div>

          <button
            type="button"
            className="tms-btn tms-btn-outline"
            onClick={() => loadPayrolls(month)}
            disabled={loading}
          >
            <RefreshCw size={15} /> Đồng bộ EMS
          </button>

          {canPay && summary.approvedCount > 0 && (
            <button
              type="button"
              className="tms-btn tms-btn-primary"
              onClick={handlePayAllApproved}
              disabled={payingKey === 'ALL'}
              style={{ background: '#059669', borderColor: '#059669' }}
            >
              <CheckCircle2 size={15} />
              {payingKey === 'ALL'
                ? 'Đang chi trả...'
                : `Chi trả tất cả đã chốt (${summary.approvedCount})`}
            </button>
          )}
        </div>
      </div>

      {/* KPI Cards */}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))', gap: 14 }}>
        <div style={{ background: '#0f172a', color: '#fff', borderRadius: 14, padding: 16 }}>
          <div style={{ fontSize: '0.75rem', color: '#94a3b8', fontWeight: 700, textTransform: 'uppercase' }}>
            Tổng quỹ lương kỳ {month}
          </div>
          <div style={{ fontSize: '1.45rem', fontWeight: 900, marginTop: 6, color: '#fbbf24' }}>
            {formatVnd(summary.totalFund)}
          </div>
          <div style={{ fontSize: '0.76rem', color: '#cbd5e1', marginTop: 4 }}>
            {summary.totalEmployees} nhân sự • {summary.totalHours} giờ công
          </div>
        </div>

        <div style={{ background: '#fff', border: '1px solid #fde68a', borderRadius: 14, padding: 16 }}>
          <div style={{ fontSize: '0.75rem', color: '#92400e', fontWeight: 700, textTransform: 'uppercase' }}>
            Đã chốt • Chờ Kế toán chi
          </div>
          <div style={{ fontSize: '1.4rem', fontWeight: 900, marginTop: 6, color: '#b45309' }}>
            {formatVnd(summary.approvedPendingPay)}
          </div>
          <div style={{ fontSize: '0.76rem', color: '#64748b', marginTop: 4 }}>
            {summary.approvedCount} nhân sự chờ giải ngân
          </div>
        </div>

        <div style={{ background: '#fff', border: '1px solid #a7f3d0', borderRadius: 14, padding: 16 }}>
          <div style={{ fontSize: '0.75rem', color: '#065f46', fontWeight: 700, textTransform: 'uppercase' }}>
            Đã chi trả
          </div>
          <div style={{ fontSize: '1.4rem', fontWeight: 900, marginTop: 6, color: '#059669' }}>
            {formatVnd(summary.paidTotal)}
          </div>
          <div style={{ fontSize: '0.76rem', color: '#64748b', marginTop: 4 }}>
            {summary.paidCount}/{summary.totalEmployees} nhân sự đã nhận lương
          </div>
        </div>

        <div style={{ background: '#fff', border: '1px solid #e2e8f0', borderRadius: 14, padding: 16 }}>
          <div style={{ fontSize: '0.75rem', color: '#475569', fontWeight: 700, textTransform: 'uppercase' }}>
            Bản nháp từ EMS
          </div>
          <div style={{ fontSize: '1.4rem', fontWeight: 900, marginTop: 6, color: '#334155' }}>
            {summary.draftCount}
          </div>
          <div style={{ fontSize: '0.76rem', color: '#64748b', marginTop: 4 }}>
            Chưa được Quản lý EMS chốt
          </div>
        </div>
      </div>

      {/* Table */}
      <div className="tms-card-table">
        <div
          className="tms-table-toolbar"
          style={{ display: 'flex', flexWrap: 'wrap', gap: 10, justifyContent: 'space-between', alignItems: 'center' }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
            <div style={{ position: 'relative' }}>
              <Search
                size={15}
                style={{ position: 'absolute', left: 10, top: '50%', transform: 'translateY(-50%)', color: '#94a3b8' }}
              />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Tìm nhân viên, bộ phận..."
                style={{
                  padding: '7px 12px 7px 32px',
                  borderRadius: 8,
                  border: '1px solid #cbd5e1',
                  fontSize: '0.82rem',
                  minWidth: 230,
                }}
              />
            </div>

            {(['all', 'approved', 'paid', 'draft'] as const).map((st) => (
              <button
                key={st}
                type="button"
                onClick={() => setStatusFilter(st)}
                style={{
                  padding: '6px 12px',
                  borderRadius: 8,
                  border: '1px solid',
                  borderColor: statusFilter === st ? '#0f172a' : '#e2e8f0',
                  background: statusFilter === st ? '#0f172a' : '#fff',
                  color: statusFilter === st ? '#fff' : '#475569',
                  fontSize: '0.78rem',
                  fontWeight: 700,
                  cursor: 'pointer',
                }}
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
          </div>
        </div>

        {loading ? (
          <div style={{ padding: 36, textAlign: 'center', color: '#64748b', fontSize: '0.88rem' }}>
            Đang đồng bộ bảng lương từ Aurora DB...
          </div>
        ) : filteredItems.length === 0 ? (
          <div style={{ padding: 40, textAlign: 'center', color: '#64748b' }}>
            <Clock size={28} style={{ margin: '0 auto 8px', opacity: 0.4 }} />
            <div style={{ fontWeight: 700, color: '#334155', fontSize: '0.92rem' }}>
              Chưa có bảng lương kỳ {month} từ EMS
            </div>
            <div style={{ fontSize: '0.8rem', marginTop: 4 }}>
              Quản lý EMS chốt công và bấm &quot;Gửi Kế Toán TMS&quot; để đẩy dữ liệu sang đây.
            </div>
          </div>
        ) : (
          <div style={{ overflowX: 'auto' }}>
            <table className="tms-data-table">
              <thead>
                <tr>
                  <th>Nhân sự</th>
                  <th>Giờ công</th>
                  <th>Lương giờ</th>
                  <th>Phụ cấp & Thưởng</th>
                  <th>Khấu trừ</th>
                  <th>Thực lãnh</th>
                  <th>Trạng thái</th>
                  <th>Chi trả</th>
                </tr>
              </thead>
              <tbody>
                {filteredItems.map((row) => {
                  const st = STATUS_STYLE[row.status];
                  const bonusTotal = row.nightAllowance + row.perfectBonus + row.manualBonus;
                  const deductTotal = row.latePenalty + row.manualDeduction;
                  return (
                    <tr key={row.employeeId}>
                      <td>
                        <div style={{ fontWeight: 700, color: '#0f172a' }}>{row.employeeName}</div>
                        <div style={{ fontSize: '0.75rem', color: '#64748b' }}>
                          {row.department} • {formatVnd(row.hourlyRate)}/h
                        </div>
                      </td>
                      <td>
                        <div style={{ fontWeight: 700, fontFamily: 'monospace' }}>{row.totalHours}h</div>
                        <div style={{ fontSize: '0.73rem', color: '#64748b' }}>
                          {row.totalShifts} ca{row.nightHours > 0 ? ` • ${row.nightHours}h đêm` : ''}
                        </div>
                      </td>
                      <td style={{ fontFamily: 'monospace', fontWeight: 600 }}>{formatVnd(row.grossWage)}</td>
                      <td style={{ fontFamily: 'monospace', color: bonusTotal > 0 ? '#059669' : '#94a3b8', fontWeight: 600 }}>
                        {bonusTotal > 0 ? `+${formatVnd(bonusTotal)}` : '—'}
                      </td>
                      <td style={{ fontFamily: 'monospace', color: deductTotal > 0 ? '#dc2626' : '#94a3b8', fontWeight: 600 }}>
                        {deductTotal > 0 ? `-${formatVnd(deductTotal)}` : '—'}
                      </td>
                      <td style={{ fontFamily: 'monospace', fontWeight: 800, color: '#0f172a' }}>
                        {formatVnd(row.netPay)}
                      </td>
                      <td>
                        <span
                          style={{
                            display: 'inline-block',
                            padding: '3px 9px',
                            borderRadius: 999,
                            fontSize: '0.74rem',
                            fontWeight: 700,
                            background: st.bg,
                            color: st.color,
                            border: `1px solid ${st.border}`,
                          }}
                        >
                          {st.label}
                        </span>
                        {row.paidAt && (
                          <div style={{ fontSize: '0.7rem', color: '#059669', marginTop: 3 }}>
                            {row.paidAt.slice(0, 16)} {row.paidBy ? `• ${row.paidBy}` : ''}
                          </div>
                        )}
                      </td>
                      <td>
                        {row.status === 'paid' ? (
                          <span style={{ fontSize: '0.78rem', fontWeight: 700, color: '#059669' }}>
                            Hoàn tất
                          </span>
                        ) : canPay ? (
                          <button
                            type="button"
                            disabled={payingKey === row.employeeId}
                            onClick={() => handlePaySingle(row)}
                            style={{
                              padding: '6px 11px',
                              borderRadius: 8,
                              border: 'none',
                              background: row.status === 'approved' ? '#059669' : '#334155',
                              color: '#fff',
                              fontSize: '0.76rem',
                              fontWeight: 700,
                              cursor: 'pointer',
                            }}
                          >
                            {payingKey === row.employeeId ? 'Đang lưu...' : 'Xác nhận chi trả'}
                          </button>
                        ) : (
                          <span style={{ fontSize: '0.75rem', color: '#94a3b8' }}>Chỉ xem</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}
