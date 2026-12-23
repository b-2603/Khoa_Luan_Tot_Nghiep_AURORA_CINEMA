/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AccountingReconciliation.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: payments
 * - Dịch vụ / Thư viện tích hợp: VietQR – SePay, Cổng thanh toán VNPAY (HMAC)
 */
import { Fragment, type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Building2, ChevronLeft, ChevronRight, ClipboardCheck, Landmark, Loader2, RefreshCw, Search, WalletCards, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AccountingReconciliation.css';

export type ReconciliationView = 'transactions' | 'payments';
type TransactionResult = 'matched' | 'missing' | 'mismatch' | 'adjusted' | 'unconfirmed';
type Transaction = {
  id: string; order_code: string; status: string; payment_method: string; channel: string;
  total_amount: string; created_at: string; payment_count: string; payment_amount: string;
  difference: string; result: TransactionResult;
};
type Payment = { id: string; method?: string; order_code?: string; status?: string; amount: string; reference_code: string; created_at: string };
type PaymentEntry = Payment & {
  channel: string; order_created_at: string; order_method: string; subtotal: string; discount_amount: string;
  total_amount: string; amount_received: string; change_amount: string; customer_name: string | null;
  cashier_name: string | null; counter: string | null; pos_shift_id: string | null;
  booking_code: string | null; screen_name: string | null; starts_at: string | null; movie_title: string | null;
  payment_totals: { payment_count: string; payment_amount: string };
  items: { id: string; item_type: string; item_code: string; item_name: string; quantity: string; unit_price: string; line_amount: string; seat_label: string | null }[];
  provider: { provider: string; provider_transaction_no: string | null; bank_code: string | null; paid_at: string | null } | null;
};
type Revision = {
  id: string; revision: string; system_amount: string; actual_amount: string; difference: string | number;
  system_count: string; reference_code: string; note: string; recorder_name: string; recorded_at: string;
};
type PaymentSummary = { method: string; system_count: string | number; system_amount: string; latest: Revision | null; stale: boolean };
type PaymentDay = { activity_day: string; payment_count: string; system_amount: string };
type Paging = { total: number; page: number; pages: number };
type TransactionMeta = Paging & { order_amount: string; payment_amount: string; issues: string; theater_name: string };
type Props = { apiBase: string; view: ReconciliationView; canRecord: boolean; onViewChange: (view: ReconciliationView) => void; initialPaymentDate?: string };

const money = (amount: string | number) => `${Number(amount).toLocaleString('vi-VN', { maximumFractionDigits: 2 })} ₫`;
function cents(amount: string) { // Hàm xử lý nghiệp vụ: cents
  const [whole, fraction = ''] = amount.replace(/^-/, '').split('.');
  const value = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
  return amount.startsWith('-') ? -value : value;
}
function moneyCents(amount: bigint) { // Hàm xử lý nghiệp vụ: moneyCents
  const absolute = amount < 0n ? -amount : amount;
  const fraction = (absolute % 100n).toString().padStart(2, '0').replace(/0$/, '');
  return `${amount < 0n ? '-' : ''}${(absolute / 100n).toLocaleString('vi-VN')}${fraction === '0' ? '' : `,${fraction}`} ₫`;
}
const dateTime = (value: string) => value.replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}).*$/, '$3/$2/$1 · $4');
const today = () => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const methods: Record<string, string> = { CASH: 'Tiền mặt', CARD: 'Thẻ ngân hàng', TRANSFER: 'Chuyển khoản', QR_VNPAY: 'VNPay / VietQR', VNPAY: 'VNPay' };
const states: Record<string, string> = {
  matched: 'Khớp', missing: 'Thiếu thanh toán', mismatch: 'Chênh lệch', adjusted: 'Đã hủy / hoàn', unconfirmed: 'Đơn chưa xác nhận',
  PAID: 'Đã thanh toán', CANCELLED: 'Đã hủy', REFUNDED: 'Đã hoàn tiền', PENDING: 'Chờ thanh toán', EXPIRED: 'Hết hạn',
};
const methodName = (key: string) => methods[key] ?? (key || 'Chưa xác định');
const displayDay = (value: string) => value.split('-').reverse().join('/');
const hasActivity = (row: PaymentSummary) => Number(row.system_count) > 0 || row.latest !== null;

function paymentStatus(row: PaymentSummary) { // Hàm xử lý nghiệp vụ: paymentStatus
  if (row.stale) return { label: 'Cần đối soát lại', tone: 'unconfirmed' };
  if (!row.latest) return hasActivity(row)
    ? { label: 'Chưa đối soát', tone: 'missing' }
    : { label: 'Không phát sinh', tone: 'adjusted' };
  return Number(row.latest.difference) === 0
    ? { label: 'Khớp', tone: 'matched' }
    : { label: 'Chênh lệch', tone: 'mismatch' };
}

async function api<T>(endpoint: string, params?: Record<string, string>, options?: RequestInit): Promise<T> {
  const response = await fetch(params ? `${endpoint}&${new URLSearchParams(params)}` : endpoint, {
    credentials: 'include', cache: 'no-store', ...options,
  });
  const json = await response.json();
  if (!response.ok || !json.success) throw new Error(json.message || 'Không thể tải dữ liệu đối soát.');
  return json;
}

function useRequest<T>(endpoint: string, params: Record<string, string>, version = 0) {
  const query = new URLSearchParams(params).toString();
  const [state, setState] = useState<{ data?: T; error?: string; loading: boolean }>({ loading: true }); // State lưu trạng thái "state" hiển thị và cập nhật trên giao diện
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    setState({ loading: true });
    api<T>(`${endpoint}&${query}`, undefined, { signal: controller.signal })
      .then(data => { if (!controller.signal.aborted) setState({ data, loading: false }); })
      .catch(error => { if (!controller.signal.aborted) setState({ error: error.message, loading: false }); });
    return () => controller.abort();
  }, [endpoint, query, version]);
  return state;
}

export default function AccountingReconciliation({ apiBase, view, canRecord, onViewChange, initialPaymentDate }: Props) { // Hàm xử lý nghiệp vụ: AccountingReconciliation
  const endpoint = `${apiBase}?action=accounting-reconciliation`;
  return <section className="recon-workspace" aria-label="Đối soát kế toán">
    <div className="recon-tabs" role="group" aria-label="Chế độ đối soát">
      <button type="button" aria-pressed={view === 'transactions'} onClick={() => onViewChange('transactions')}><ClipboardCheck size={18} />Đối soát giao dịch</button>
      <button type="button" aria-pressed={view === 'payments'} onClick={() => onViewChange('payments')}><Landmark size={18} />Đối soát thanh toán</button>
    </div>
    {view === 'transactions' ? <Transactions endpoint={endpoint} /> : <PaymentReconciliation endpoint={endpoint} canRecord={canRecord} initialDate={initialPaymentDate} />}
  </section>;
}

function Transactions({ endpoint }: { endpoint: string }) { // Hàm xử lý nghiệp vụ: Transactions
  const [draft, setDraft] = useState(() => ({ q: '', from: `${today().slice(0, 7)}-01`, to: today(), result: 'all' })); // State lưu trạng thái "draft" hiển thị và cập nhật trên giao diện
  const [filters, setFilters] = useState(draft); // State lưu trạng thái "filters" hiển thị và cập nhật trên giao diện
  const [page, setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const [selected, setSelected] = useState<Transaction>();
  const { data, error, loading } = useRequest<{ data: Transaction[]; meta: TransactionMeta }>(endpoint, { view: 'transactions', ...filters, page: String(page) }, version);
  function filter(event: FormEvent) { // Hàm xử lý nghiệp vụ: filter
    event.preventDefault();
    setFilters({ ...draft, q: draft.q.trim() });
    setPage(1);
  }
  return <>
    <section className="recon-panel">
      <div className="recon-panel-title"><h3>Kiểm tra giao dịch</h3><Theater name={data?.meta.theater_name} /></div>
      <form className="recon-filters" onSubmit={filter}>
        <label>Tìm giao dịch<span className="recon-search"><Search size={16} /><input value={draft.q} maxLength={120} onChange={e => setDraft({ ...draft, q: e.target.value })} placeholder="Mã đơn hoặc mã tham chiếu" /></span></label>
        <label>Từ ngày<input type="date" required value={draft.from} max={draft.to} onChange={e => setDraft({ ...draft, from: e.target.value })} /></label>
        <label>Đến ngày<input type="date" required value={draft.to} min={draft.from} onChange={e => setDraft({ ...draft, to: e.target.value })} /></label>
        <label>Kết quả<select value={draft.result} onChange={e => setDraft({ ...draft, result: e.target.value })}><option value="all">Tất cả</option>{(['matched', 'missing', 'mismatch', 'unconfirmed', 'adjusted'] as const).map(key => <option key={key} value={key}>{states[key]}</option>)}</select></label>
        <button className="recon-button primary">Áp dụng</button>
      </form>
      {data && <div className="recon-stats">
        <div><span>Giao dịch</span><strong>{data.meta.total}</strong></div>
        <div><span>Giá trị đơn</span><strong>{money(data.meta.order_amount)}</strong></div>
        <div><span>Thanh toán ghi nhận</span><strong>{money(data.meta.payment_amount)}</strong></div>
        <div><span>Cần kiểm tra</span><strong>{data.meta.issues}</strong></div>
      </div>}
      <LoadState loading={loading} error={error} onRetry={() => setVersion(v => v + 1)} />
      {data && (data.data.length ? <div className="recon-table-wrap"><table className="recon-table">
        <thead><tr><th scope="col">Giao dịch</th><th scope="col">Kênh / Phương thức</th><th scope="col" className="num">Giá trị đơn</th><th scope="col" className="num">Đã ghi nhận</th><th scope="col" className="num">Chênh lệch</th><th scope="col">Kết quả</th></tr></thead>
        <tbody>{data.data.map(row => <tr key={row.id}>
          <td><button className="recon-link" type="button" onClick={() => setSelected(row)}>{row.order_code}</button><small>{dateTime(row.created_at)}</small></td>
          <td>{row.channel}<small>{methodName(row.payment_method)}</small></td>
          <td className="num">{money(row.total_amount)}</td><td className="num">{money(row.payment_amount)}</td>
          <td className={`num ${Number(row.difference) !== 0 ? 'recon-diff' : ''}`}>{money(row.difference)}</td>
          <td><span className={`recon-badge ${row.result}`}>{states[row.result]}</span></td>
        </tr>)}</tbody>
      </table></div> : <p className="recon-empty">Không tìm thấy giao dịch phù hợp trong kỳ đã chọn.</p>)}
      {data && <Pager meta={data.meta} onPage={setPage} />}
    </section>
    {selected && <TransactionDetail endpoint={endpoint} row={selected} onClose={() => setSelected(undefined)} />}
  </>;
}

function TransactionDetail({ endpoint, row, onClose }: { endpoint: string; row: Transaction; onClose: () => void }) { // Hàm xử lý nghiệp vụ: TransactionDetail
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const { data, loading, error } = useRequest<{ data: Transaction & { payments: Payment[] } }>(endpoint, { view: 'transactions', order_id: row.id }, version);
  return <Dialog title={row.order_code} subtitle="Chi tiết giao dịch và các khoản thanh toán" onClose={onClose}>
    <LoadState loading={loading} error={error} onRetry={() => setVersion(v => v + 1)} />
    {data && <>
      <div className="recon-stats compact">
        <div><span>Trạng thái đơn</span><strong>{states[data.data.status] ?? data.data.status}</strong></div>
        <div><span>Giá trị đơn</span><strong>{money(data.data.total_amount)}</strong></div>
        <div><span>Phương thức trên đơn</span><strong>{methodName(data.data.payment_method)}</strong></div>
      </div>
      <PaymentTable rows={data.data.payments} />
    </>}
  </Dialog>;
}

function PaymentReconciliation({ endpoint, canRecord, initialDate }: { endpoint: string; canRecord: boolean; initialDate?: string }) { // Hàm xử lý nghiệp vụ: PaymentReconciliation
  const [date, setDate] = useState(() => initialDate ?? today()); // State lưu trạng thái "date" hiển thị và cập nhật trên giao diện
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const [selected, setSelected] = useState<PaymentSummary>();
  const [notice, setNotice] = useState(''); // State lưu trạng thái "notice" hiển thị và cập nhật trên giao diện
  const [showInactive, setShowInactive] = useState(false); // State lưu trạng thái "showInactive" hiển thị và cập nhật trên giao diện
  const { data, error, loading } = useRequest<{ data: PaymentSummary[]; meta: { theater_name: string; date: string; recent_days: PaymentDay[] } }>(endpoint, { view: 'payments', date }, version);
  const active = data?.data.filter(hasActivity) ?? [];
  const inactive = data?.data.filter(row => !hasActivity(row)) ?? [];
  const rows = showInactive ? [...active, ...inactive] : active;
  const days = data?.meta.recent_days ?? [];
  const latest = days[0]?.activity_day;
  const systemCount = active.reduce((sum, row) => sum + Number(row.system_count), 0);
  const systemTotal = active.reduce((sum, row) => sum + cents(row.system_amount), 0n);
  const needsReview = active.filter(row => !row.latest || row.stale || Number(row.latest.difference) !== 0).length;
  function selectDate(value: string) { // Hàm xử lý nghiệp vụ: selectDate
    if (!value || value > today()) return;
    setDate(value);
    setNotice('');
    setShowInactive(false);
  }
  return <>
    <div className="recon-panel">
      <div className="recon-panel-title"><h3>Kỳ đối soát</h3><Theater name={data?.meta.theater_name} /></div>
      <div className="recon-day">
        <label>Ngày đối soát<input type="date" value={date} max={today()} onChange={e => selectDate(e.target.value)} /></label>
        {days.length > 0 && <label>Ngày có dữ liệu<select value={days.some(day => day.activity_day === date) ? date : ''} onChange={e => selectDate(e.target.value)}>
          <option value="" disabled>Chọn ngày gần đây</option>
          {days.map(day => <option key={day.activity_day} value={day.activity_day}>{displayDay(day.activity_day)} · {Number(day.payment_count) > 0 ? `${day.payment_count} khoản thu` : 'Đã ghi đối soát'}</option>)}
        </select></label>}
        <button type="button" className="recon-button" disabled={loading} onClick={() => setVersion(v => v + 1)}><RefreshCw size={16} />Tải lại</button>
      </div>
    </div>
    {notice && <p className="recon-flash" role="status">{notice}</p>}
    <LoadState loading={loading} error={error} onRetry={() => setVersion(v => v + 1)} />
    {data && <section className="recon-panel recon-ledger">
      <div className="recon-panel-title"><h3>Thanh toán ngày {displayDay(date)}</h3>
        {inactive.length > 0 && (active.length > 0 || showInactive) &&
          <button type="button" className="recon-button" aria-expanded={showInactive} onClick={() => setShowInactive(value => !value)}>
            {showInactive ? 'Ẩn phương thức không phát sinh' : `Hiện ${inactive.length} phương thức không phát sinh`}
          </button>}
      </div>
      <div className="recon-stats recon-payment-stats">
        <div><span>Khoản thu hệ thống</span><strong>{systemCount}</strong></div>
        <div><span>Tổng thu hệ thống</span><strong>{moneyCents(systemTotal)}</strong></div>
        <div><span>Phương thức cần kiểm tra</span><strong>{needsReview}</strong></div>
      </div>
      {rows.length > 0 ? <div className="recon-table-wrap"><table className="recon-table">
        <thead><tr><th scope="col">Phương thức</th><th scope="col" className="num">Hệ thống</th><th scope="col" className="num">Thực nhận đã ghi</th>
          <th scope="col" className="num">Chênh lệch</th><th scope="col">Kết quả</th><th scope="col">Thao tác</th></tr></thead>
        <tbody>{rows.map(row => {
          const status = paymentStatus(row);
          return <tr key={row.method}>
            <td><strong className="recon-method-name"><WalletCards size={17} />{methodName(row.method)}</strong><small>{row.system_count} khoản thu</small></td>
            <td className="num">{money(row.system_amount)}</td>
            <td className="num">{row.latest ? money(row.latest.actual_amount) : '—'}</td>
            <td className={`num ${row.latest && Number(row.latest.difference) !== 0 ? 'recon-diff' : ''}`}>{row.latest ? money(row.latest.difference) : '—'}{row.stale && <small>Ở lần lưu trước</small>}</td>
            <td><span className={`recon-badge ${status.tone}`}>{status.label}</span></td>
            <td><button type="button" className="recon-button" onClick={() => setSelected(row)}>{canRecord && !row.latest ? 'Đối soát' : 'Xem chi tiết'}</button></td>
          </tr>;
        })}</tbody>
      </table></div> : <div className="recon-ledger-empty">
        <Landmark size={27} /><strong>Ngày này chưa có khoản thu hoặc bản đối soát</strong>
        <div>{latest && latest !== date && <button type="button" className="recon-button primary" onClick={() => selectDate(latest)}>Mở ngày gần nhất · {displayDay(latest)}</button>}
          {canRecord && inactive.length > 0 && <button type="button" className="recon-button" onClick={() => setShowInactive(true)}>Ghi nhận khoản thu ngoài hệ thống</button>}</div>
      </div>}
    </section>}
    {selected && <SettlementDialog endpoint={endpoint} date={date} summary={selected} canRecord={canRecord}
      onClose={() => setSelected(undefined)}
      onSaved={message => { setSelected(undefined); setNotice(message); setVersion(v => v + 1); }} />}
  </>;
}

function SettlementDialog({ endpoint, date, summary, canRecord, onClose, onSaved }: { // Hàm xử lý nghiệp vụ: SettlementDialog
  endpoint: string; date: string; summary: PaymentSummary; canRecord: boolean; onClose: () => void; onSaved: (message: string) => void;
}) {
  const [page, setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [historyPage, setHistoryPage] = useState(1); // State lưu trạng thái "historyPage" hiển thị và cập nhật trên giao diện
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const { data, error, loading } = useRequest<{ data: { payments: Payment[]; history: Revision[]; summary: PaymentSummary }; meta: Paging & { theater_name: string }; history_meta: Paging }>(
    endpoint, { view: 'payment-detail', date, method: summary.method, page: String(page), history_page: String(historyPage) }, version,
  );
  const [amount, setAmount] = useState(summary.latest?.actual_amount ?? ''); // State lưu trạng thái "amount" hiển thị và cập nhật trên giao diện
  const [reference, setReference] = useState(summary.latest?.reference_code ?? ''); // State lưu trạng thái "reference" hiển thị và cập nhật trên giao diện
  const [note, setNote] = useState(summary.latest?.note ?? ''); // State lưu trạng thái "note" hiển thị và cập nhật trên giao diện
  const [saveError, setSaveError] = useState(''); // State lưu trạng thái "saveError" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện
  const inFlight = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "inFlight" không gây render lại
  const current = data?.data.summary ?? summary;
  const status = paymentStatus(current);
  const normalizedAmount = amount.trim().replace(',', '.');
  const validAmount = /^\d{1,14}(\.\d{1,2})?$/.test(normalizedAmount);
  const difference = validAmount ? cents(normalizedAmount) - cents(current.system_amount) : 0n;
  const hasDifference = difference !== 0n;

  async function submit(event: FormEvent) { // Hàm xử lý nghiệp vụ: submit
    event.preventDefault();
    if (!canRecord || !data || inFlight.current || !validAmount || !reference.trim() || (hasDifference && !note.trim())) return;
    setSaving(true);
    setSaveError('');
    inFlight.current = true;
    try {
      const result = await api<{ message: string }>(endpoint, undefined, {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ date, method: current.method, system_amount: current.system_amount, system_count: current.system_count,
          actual_amount: normalizedAmount, reference_code: reference.trim(), note: note.trim(), revision: Number(current.latest?.revision ?? 0) }),
      });
      onSaved(result.message);
    } catch (error) {
      setSaveError(error instanceof Error ? error.message : 'Không thể lưu đối soát.');
    } finally {
      inFlight.current = false;
      setSaving(false);
    }
  }

  return <Dialog title={`Đối soát · ${methodName(summary.method)}`} subtitle={[displayDay(date), data?.meta.theater_name].filter(Boolean).join(' · ')}
    onClose={onClose} busy={saving} action={canRecord && <button form="recon-record" type="submit" className="recon-button primary"
      disabled={saving || !data || !validAmount || !reference.trim() || (hasDifference && !note.trim())}>{saving ? 'Đang lưu…' : 'Lưu đối soát'}</button>}>
    <section className="recon-settlement-overview" aria-label="Tổng hợp đối soát">
    <div className="recon-detail-heading"><h3>Tổng hợp trong ngày</h3><span className={`recon-badge ${status.tone}`}>{status.label}</span></div>
    <div className="recon-stats compact recon-settlement-stats">
      <div><span>Thanh toán hệ thống</span><strong>{money(current.system_amount)}</strong></div>
      <div><span>Số khoản ghi nhận</span><strong>{current.system_count}</strong></div>
      <div><span>Thực nhận lần lưu trước</span><strong>{current.latest ? money(current.latest.actual_amount) : '—'}</strong></div>
      <div><span>Chênh lệch lần lưu trước</span><strong>{current.latest ? money(current.latest.difference) : '—'}</strong></div>
    </div>
    {current.latest && <p className="recon-last-saved">Lần {current.latest.revision} · {current.latest.recorder_name} · {dateTime(current.latest.recorded_at)}</p>}
    </section>
    {current.stale && <p className="recon-warning">Số liệu hệ thống đã thay đổi kể từ lần đối soát gần nhất.</p>}
    {canRecord && <form id="recon-record" onSubmit={submit} className="recon-entry">
      <div className="recon-detail-heading recon-wide"><h3>{current.latest ? 'Ghi lần đối soát mới' : 'Ghi nhận thực thu'}</h3>
        <span className={`recon-badge ${validAmount ? (hasDifference ? 'mismatch' : 'matched') : 'adjusted'}`}>{validAmount ? `Chênh lệch dự kiến ${moneyCents(difference)}` : 'Chưa nhập thực thu'}</span></div>
      <label>Số tiền thực nhận (₫)<input inputMode="decimal" required maxLength={17} placeholder="Nhập số tiền theo chứng từ" disabled={saving} value={amount} onChange={e => setAmount(e.target.value)} /></label>
      <label>Mã chứng từ / sao kê<input required maxLength={120} placeholder="Nhập mã để tra cứu" disabled={saving} value={reference} onChange={e => setReference(e.target.value)} /></label>
      <label className="recon-wide">{hasDifference ? 'Nguyên nhân chênh lệch (bắt buộc)' : 'Ghi chú'}
        <textarea rows={2} maxLength={500} disabled={saving} required={hasDifference} value={note} onChange={e => setNote(e.target.value)} /></label>
      {saveError && <div className="recon-warning recon-wide" role="alert">{saveError}<button type="button" className="recon-button" onClick={() => { setSaveError(''); setVersion(v => v + 1); }}>Tải số liệu mới</button></div>}
    </form>}
    <LoadState loading={loading} error={error} onRetry={() => setVersion(v => v + 1)} />
    {data && <>
      <h3 className="recon-section-title">Khoản thanh toán trong ngày</h3>
      <PaymentTable rows={data.data.payments} detailContext={{ endpoint, date, method: summary.method }} />
      {data.meta.pages > 1 && <Pager meta={data.meta} onPage={setPage} />}
      <h3 className="recon-section-title">Lịch sử đối soát</h3>
      {data.data.history.length ? <div className="recon-history">{data.data.history.map(row => <article key={row.id}>
        <div><b>Lần {row.revision} · {row.recorder_name}</b><small>{dateTime(row.recorded_at)}</small></div>
        <div><b>{money(row.actual_amount)}</b><small>Hệ thống {money(row.system_amount)} · {row.system_count} khoản · Lệch {money(row.difference)}</small></div>
        <p>Chứng từ <strong>{row.reference_code}</strong>{row.note && <span>{row.note}</span>}</p>
      </article>)}</div> : <p className="recon-empty small">Chưa có lần đối soát nào.</p>}
      {data.history_meta.pages > 1 && <Pager meta={data.history_meta} onPage={setHistoryPage} />}
    </>}
  </Dialog>;
}

function Theater({ name }: { name?: string }) { // Hàm xử lý nghiệp vụ: Theater
  return name ? <span className="recon-theater"><Building2 size={16} />{name}</span> : null;
}

function LoadState({ loading, error, onRetry }: { loading: boolean; error?: string; onRetry: () => void }) { // Hàm xử lý nghiệp vụ: LoadState
  if (loading) return <p className="recon-empty small" role="status"><Loader2 size={19} className="recon-spin" />Đang tải dữ liệu…</p>;
  if (error) return <div className="recon-warning" role="alert">{error}<button type="button" className="recon-button" onClick={onRetry}>Thử lại</button></div>;
  return null;
}

function Pager({ meta, onPage }: { meta: Paging; onPage: (page: number) => void }) { // Hàm xử lý nghiệp vụ: Pager
  if (meta.total === 0) return null;
  return <div className="recon-pager"><span>{meta.total} bản ghi · Trang {meta.page}/{meta.pages}</span>
    <div><button type="button" aria-label="Trang trước" className="recon-button" disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}><ChevronLeft size={17} /></button>
      <button type="button" aria-label="Trang sau" className="recon-button" disabled={meta.page >= meta.pages} onClick={() => onPage(meta.page + 1)}><ChevronRight size={17} /></button></div>
  </div>;
}

type PaymentContext = { endpoint: string; date: string; method: string };

function PaymentTable({ rows, detailContext }: { rows: Payment[]; detailContext?: PaymentContext }) { // Hàm xử lý nghiệp vụ: PaymentTable
  const [expanded, setExpanded] = useState<string>(); // State lưu trạng thái "expanded" hiển thị và cập nhật trên giao diện
  if (!rows.length) return <p className="recon-empty small">Không có bản ghi thanh toán.</p>;
  return <div className="recon-table-wrap"><table className="recon-table"><thead><tr>
    <th scope="col">Tham chiếu</th><th scope="col">Thời điểm</th><th scope="col">Giao dịch / Phương thức</th><th scope="col" className="num">Số tiền</th>
    {detailContext && <th scope="col">Chi tiết</th>}
  </tr></thead><tbody>{rows.map(row => <Fragment key={row.id}><tr>
    <td>{row.reference_code || '—'}</td><td>{dateTime(row.created_at)}</td><td>{row.order_code ?? methodName(row.method ?? '')}{row.status && <small>{states[row.status] ?? row.status}</small>}</td>
    <td className="num">{money(row.amount)}</td>
    {detailContext && <td><button type="button" className="recon-button" aria-expanded={expanded === row.id}
      aria-label={`${expanded === row.id ? 'Thu gọn' : 'Xem chi tiết'} khoản ${row.reference_code || row.id}`}
      onClick={() => setExpanded(expanded === row.id ? undefined : row.id)}>{expanded === row.id ? 'Thu gọn' : 'Xem đơn'}</button></td>}
  </tr>
  {detailContext && expanded === row.id && <tr><td colSpan={5} className="recon-expanded-cell">
    <PaymentEntryDetails {...detailContext} paymentId={row.id} />
  </td></tr>}</Fragment>)}</tbody></table></div>;
}

function PaymentEntryDetails({ endpoint, date, method, paymentId }: PaymentContext & { paymentId: string }) { // Hàm xử lý nghiệp vụ: PaymentEntryDetails
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const { data, error, loading } = useRequest<{ data: PaymentEntry }>(endpoint, { view: 'payment-entry', date, method, payment_id: paymentId }, version);
  const entry = data?.data;
  if (!entry) return <LoadState loading={loading} error={error} onRetry={() => setVersion(value => value + 1)} />;
  const fields = [
    ['Kênh bán', entry.channel], ['Thời điểm tạo đơn', dateTime(entry.order_created_at)],
    ['Khách hàng', entry.customer_name || 'Khách vãng lai'], ['Thu ngân', entry.cashier_name],
    ['Quầy POS', entry.counter], ['Ca bán', Number(entry.pos_shift_id) > 0 ? `#${entry.pos_shift_id}` : null],
    ['Mã đặt vé', entry.booking_code], ['Phim', entry.movie_title], ['Phòng chiếu', entry.screen_name],
    ['Suất chiếu', entry.starts_at ? dateTime(entry.starts_at) : null],
    ['Phương thức trên đơn', methodName(entry.order_method)],
    ['Cổng thanh toán', entry.provider?.provider], ['Mã giao dịch tại cổng', entry.provider?.provider_transaction_no],
    ['Mã ngân hàng', entry.provider?.bank_code],
    ['Cổng xác nhận lúc', entry.provider?.paid_at ? dateTime(entry.provider.paid_at) : null],
  ];
  const types: Record<string, string> = { TICKET: 'Vé', COMBO: 'Combo', MERCHANDISE: 'Hàng hóa' };
  return <section className="recon-payment-entry" aria-label={`Chi tiết đơn ${entry.order_code}`}>
    <div className="recon-detail-heading"><h4>Đơn {entry.order_code}</h4><span className="recon-badge">{states[entry.status ?? ''] ?? entry.status}</span></div>
    <dl className="recon-entry-facts">{fields.filter(([, value]) => value).map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
    <h4 className="recon-section-title">Hạng mục trên đơn</h4>
    {entry.items.length > 0 ? <div className="recon-table-wrap"><table className="recon-table recon-items">
      <thead><tr><th scope="col">Tên hạng mục</th><th scope="col" className="num">SL</th><th scope="col" className="num">Đơn giá</th><th scope="col" className="num">Thành tiền</th></tr></thead>
      <tbody>{entry.items.map(item => <tr key={item.id}>
        <td>{item.item_name}<small>{[types[item.item_type] ?? item.item_type, item.item_code, item.seat_label && `Ghế ${item.seat_label}`].filter(Boolean).join(' · ')}</small></td>
        <td className="num">{item.quantity}</td><td className="num">{money(item.unit_price)}</td><td className="num">{money(item.line_amount)}</td>
      </tr>)}</tbody>
    </table></div> : <p className="recon-empty small">Đơn này chưa có dòng hàng được ghi nhận.</p>}
    <dl className="recon-entry-facts recon-entry-money">
      <div><dt>Tạm tính</dt><dd>{money(entry.subtotal)}</dd></div>
      <div><dt>Giảm giá</dt><dd>{money(entry.discount_amount)}</dd></div>
      <div><dt>Tổng giá trị đơn</dt><dd>{money(entry.total_amount)}</dd></div>
      <div><dt>Tổng các khoản thanh toán của đơn</dt><dd>{money(entry.payment_totals.payment_amount)} · {entry.payment_totals.payment_count} khoản</dd></div>
      {entry.order_method.toUpperCase() === 'CASH' && <>
        <div><dt>Tiền khách đưa</dt><dd>{money(entry.amount_received)}</dd></div>
        <div><dt>Tiền thối lại</dt><dd>{money(entry.change_amount)}</dd></div>
      </>}
    </dl>
  </section>;
}

function Dialog({ title, subtitle, children, onClose, busy = false, action }: { // Hàm xử lý nghiệp vụ: Dialog
  title: string; subtitle: string; children: ReactNode; onClose: () => void; busy?: boolean; action?: ReactNode;
}) {
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const element = dialog.current;
    element?.showModal();
    return () => element?.close();
  }, []);
  return <dialog ref={dialog} className="recon-dialog" aria-labelledby="recon-dialog-title"
    onCancel={e => { e.preventDefault(); if (!busy) onClose(); }}>
    <header><div><h2 id="recon-dialog-title">{title}</h2><p>{subtitle}</p></div>
      <button type="button" className="recon-button" aria-label="Đóng hộp thoại" disabled={busy} onClick={onClose}><X size={19} /></button></header>
    <div className="recon-dialog-body">{children}</div>
    <footer><button type="button" className="recon-button" disabled={busy} onClick={onClose}>Đóng</button>{action}</footer>
  </dialog>;
}
