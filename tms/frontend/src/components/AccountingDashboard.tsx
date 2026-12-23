/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AccountingDashboard.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: refunds
 * - Dịch vụ / Thư viện tích hợp: VietQR – SePay, Cổng thanh toán VNPAY (HMAC)
 */
import { type FormEvent, useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { ArrowRight, Building2, CalendarRange, CircleDollarSign, ClipboardCheck, FileCheck2, Receipt, RefreshCw, RotateCcw, WalletCards } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AccountingDashboard.css';

type Period = { from: string; to: string };
type Trend = { bucket: string; sales_amount: string; receipt_amount: string };
type Dashboard = {
  scope: { id: string; name: string };
  period: Period & { group_by: 'day' | 'month' };
  sales: { order_count: string; amount: string; discounts: string };
  previous_sales: { order_count: string; amount: string };
  receipts: { receipt_count: string; amount: string };
  refunds: { refund_count: string; amount: string } | null;
  cases: { pending_cases: string; approved_refunds: string; approved_amount: string } | null;
  invoices: { issued: string; amount: string; pending: string } | null;
  reconciliation: { total: string; pending: string; last_pending_day: string | null } | null;
  methods: { method: string; receipt_count: string; amount: string }[];
  recent_payments: { id: string; order_code: string; created_at: string; reference_code: string; method: string; amount: string; channel: string; order_status: string }[];
  trend: Trend[];
  last_payment_day: string | null;
  generated_at: string;
};
type Props = {
  apiBase: string;
  onInvoices?: () => void;
  onTransactions?: () => void;
  onRefunds?: () => void;
  onReconciliation?: (date: string) => void;
  onReports?: () => void;
};

const dateFormatter = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit' });
const today = () => dateFormatter.format(new Date());
const month = (): Period => ({ from: `${today().slice(0, 7)}-01`, to: today() });
const money = (value: number | string) => `${Number(value).toLocaleString('vi-VN', { maximumFractionDigits: 2 })} ₫`;
const count = (value: string) => Number(value).toLocaleString('vi-VN');
const displayDate = (date: string) => date.split('-').reverse().join('/');
const displayTime = (date: string) => `${displayDate(date.slice(0, 10))} · ${date.slice(11, 16)}`;
const methods: Record<string, string> = {
  CASH: 'Tiền mặt', CARD: 'Thẻ ngân hàng', TRANSFER: 'Chuyển khoản', BANK_TRANSFER: 'Chuyển khoản',
  QR_VNPAY: 'VNPay / VietQR', VNPAY: 'VNPay', OTHER: 'Khác',
};
const methodName = (method: string) => methods[method.toUpperCase()] || method;
const orderStates: Record<string, string> = { PAID: 'Đã thanh toán', REFUNDED: 'Đã hoàn tiền', CANCELLED: 'Đã hủy', PENDING: 'Chờ thanh toán' };

function chartBuckets(data: Dashboard): Trend[] { // Hàm xử lý nghiệp vụ: chartBuckets
  const grouped = data.period.group_by === 'month';
  const start = grouped ? `${data.period.from.slice(0, 7)}-01` : data.period.from;
  const cursor = new Date(`${start}T12:00:00Z`);
  const points = new Map(data.trend.map(row => [row.bucket, row]));
  const rows: Trend[] = [];
  while (cursor.toISOString().slice(0, 10) <= data.period.to) {
    const bucket = cursor.toISOString().slice(0, grouped ? 7 : 10);
    rows.push(points.get(bucket) ?? { bucket, sales_amount: '0', receipt_amount: '0' });
    if (grouped) cursor.setUTCMonth(cursor.getUTCMonth() + 1);
    else cursor.setUTCDate(cursor.getUTCDate() + 1);
  }
  return rows;
}

export default function AccountingDashboard({ apiBase, onInvoices, onTransactions, onRefunds, onReconciliation, onReports }: Props) { // Hàm xử lý nghiệp vụ: AccountingDashboard
  const [draft, setDraft] = useState(month); // State lưu trạng thái "draft" hiển thị và cập nhật trên giao diện
  const [period, setPeriod] = useState(draft); // State lưu trạng thái "period" hiển thị và cập nhật trên giao diện
  const [data, setData] = useState<Dashboard>();
  const [loading, setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    const params = new URLSearchParams({ action: 'accounting-dashboard', ...period });
    setLoading(true);
    setError('');
    fetch(`${apiBase}?${params}`, { credentials: 'include', cache: 'no-store', signal: controller.signal })
      .then(async response => {
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải tổng quan tài chính.');
        if (!controller.signal.aborted) setData(result.data);
      })
      .catch(reason => { if (!controller.signal.aborted) setError(reason.message); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [apiBase, period, version]);

  function apply(next: Period) { // Hàm xử lý nghiệp vụ: apply
    setDraft(next);
    setPeriod({ ...next });
  }
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    apply(draft);
  }

  const previous = Number(data?.previous_sales.amount);
  const change = previous > 0 ? (Number(data?.sales.amount) - previous) / previous * 100 : null;
  const changeLabel = change === null ? 'Kỳ trước không có doanh số'
    : `${change > 0 ? '+' : ''}${change.toLocaleString('vi-VN', { maximumFractionDigits: 1 })}% so với kỳ trước`;
  return <div className="acct-dashboard">
    <section className="acct-panel acct-toolbar" aria-label="Kỳ tài chính">
      <form onSubmit={submit}>
        <CalendarRange size={20} className="acct-toolbar-icon" />
        <label>Từ ngày<input type="date" required value={draft.from} max={draft.to || today()} onChange={e => setDraft({ ...draft, from: e.target.value })} /></label>
        <label>Đến ngày<input type="date" required value={draft.to} min={draft.from} max={today()} onChange={e => setDraft({ ...draft, to: e.target.value })} /></label>
        <button className="acct-btn primary" disabled={loading}>Áp dụng</button>
      </form>
      <div className="acct-presets">
        <button type="button" className="acct-btn" onClick={() => apply({ from: today(), to: today() })}>Hôm nay</button>
        <button type="button" className="acct-btn" onClick={() => apply(month())}>Tháng này</button>
        {data?.last_payment_day && <button type="button" className="acct-btn" onClick={() => {
          const date = data.last_payment_day!;
          apply({ from: date, to: date });
        }}>Ngày có khoản thu gần nhất</button>}
      </div>
    </section>
    {loading ? <div className="acct-panel acct-state" role="status"><RefreshCw className="acct-spin" size={20} />Đang tổng hợp số liệu tài chính…</div>
      : error ? <div className="acct-panel acct-state" role="alert">{error}<button type="button" className="acct-btn" onClick={() => setVersion(n => n + 1)}>Thử lại</button></div>
      : data && <>
        <div className="acct-context"><span><Building2 size={16} />{data.scope.name}</span><span><CalendarRange size={16} />{displayDate(data.period.from)} – {displayDate(data.period.to)}</span><span>Cập nhật {displayTime(data.generated_at)}</span>
          {onReports && <button type="button" className="acct-link" onClick={onReports}>Báo cáo rạp <ArrowRight size={15} /></button>}
        </div>
        <section className="acct-metrics" aria-label="Chỉ số tài chính">
          <Metric icon={CircleDollarSign} color="blue" label="Doanh số sau giảm giá" value={money(data.sales.amount)} note={changeLabel} />
          <Metric icon={WalletCards} color="green" label="Tiền thu hệ thống" value={money(data.receipts.amount)} note={`${count(data.receipts.receipt_count)} khoản theo ngày thanh toán`} />
          <Metric icon={Receipt} color="violet" label="Đơn đã phát sinh doanh số" value={count(data.sales.order_count)} note={`Giảm giá ${money(data.sales.discounts)}`} />
          <Metric icon={RotateCcw} color="amber" label="Tiền hoàn đã hoàn tất" value={data.refunds ? money(data.refunds.amount) : '—'} note={data.refunds ? `${count(data.refunds.refund_count)} hồ sơ trong kỳ` : 'Chưa có nguồn hồ sơ'} />
        </section>
        <div className="acct-analysis">
          <TrendChart data={data} />
          <section className="acct-panel acct-section">
            <header><h2>Phương thức thanh toán</h2></header>
            {data.methods.length ? <ul className="acct-methods">{data.methods.map(row => {
              const total = Number(data.receipts.amount);
              const share = total > 0 ? Math.max(0, Math.min(100, Number(row.amount) / total * 100)) : 0;
              return <li key={row.method}>
                <div><b>{methodName(row.method)}</b><strong>{money(row.amount)}</strong></div>
                <div className="acct-method-track" aria-hidden="true"><i style={{ width: `${share}%` }} /></div>
                <small>{count(row.receipt_count)} khoản thu · {share.toLocaleString('vi-VN', { maximumFractionDigits: 1 })}%</small>
              </li>;
            })}</ul> : <p className="acct-empty">Chưa có khoản thanh toán trong kỳ.</p>}
          </section>
        </div>
        <div className="acct-detail">
          <section className="acct-panel acct-section">
            <header><h2>Việc cần xử lý</h2></header>
            <ul className="acct-work">
              <Work icon={FileCheck2} label="Hóa đơn chờ lập" value={data.invoices?.pending} note={data.invoices ? `${count(data.invoices.issued)} hóa đơn đã lập trong kỳ` : 'Chưa có nguồn hóa đơn'} onOpen={onInvoices} />
              <Work icon={ClipboardCheck} label="Hồ sơ chờ duyệt" value={data.cases?.pending_cases} note="Hồ sơ nghiệp vụ còn chờ tại rạp" onOpen={onTransactions} />
              <Work icon={RotateCcw} label="Hoàn tiền chờ thực hiện" value={data.cases?.approved_refunds} note={data.cases ? money(data.cases.approved_amount) : 'Chưa có nguồn hồ sơ'} onOpen={onRefunds} />
              <Work icon={WalletCards} label="Nhóm khoản thu cần đối soát" value={data.reconciliation?.pending} note={data.reconciliation ? `Trong ${count(data.reconciliation.total)} nhóm theo ngày và phương thức trong kỳ` : 'Chưa có nguồn đối soát'} onOpen={onReconciliation ? () => onReconciliation(data.reconciliation?.last_pending_day ?? data.period.to) : undefined} />
            </ul>
          </section>
          <section className="acct-panel acct-section">
            <header><h2>Khoản thu mới nhất trong kỳ</h2>{onTransactions && <button type="button" className="acct-link" onClick={onTransactions}>Giao dịch <ArrowRight size={15} /></button>}</header>
            {data.recent_payments.length ? <div className="acct-table-wrap"><table className="acct-table">
              <thead><tr><th scope="col">Đơn / tham chiếu</th><th scope="col">Thời điểm</th><th scope="col">Thanh toán</th><th scope="col">Số tiền</th></tr></thead>
              <tbody>{data.recent_payments.map(row => <tr key={row.id}>
                <td><b>{row.order_code}</b>{row.reference_code && row.reference_code !== row.order_code && <small>{row.reference_code}</small>}</td>
                <td>{displayTime(row.created_at)}</td><td>{methodName(row.method)}<small>{orderStates[row.order_status] ?? row.order_status}</small></td>
                <td><strong>{money(row.amount)}</strong></td>
              </tr>)}</tbody>
            </table></div> : <p className="acct-empty">Không có khoản thu để hiển thị trong kỳ đã chọn.</p>}
          </section>
        </div>
      </>}
  </div>;
}

function Metric({ icon: Icon, color, label, value, note }: { icon: typeof Receipt; color: string; label: string; value: string; note: string }) { // Hàm xử lý nghiệp vụ: Metric
  return <article className="acct-panel acct-metric"><span className={`acct-icon ${color}`}><Icon size={20} /></span>
    <div><span>{label}</span><strong>{value}</strong><small>{note}</small></div></article>;
}

function Work({ icon: Icon, label, value, note, onOpen }: { icon: typeof Receipt; label: string; value?: string; note: string; onOpen?: () => void }) { // Hàm xử lý nghiệp vụ: Work
  const content = <><span className="acct-icon blue"><Icon size={17} /></span><span><b>{label}</b><small>{note}</small></span><strong>{value === undefined ? '—' : count(value)}</strong></>;
  return <li>{onOpen ? <button type="button" onClick={onOpen}>{content}<ArrowRight size={15} /></button> : <div>{content}</div>}</li>;
}

function TrendChart({ data }: { data: Dashboard }) { // Hàm xử lý nghiệp vụ: TrendChart
  const [selected, setSelected] = useState(''); // State lưu trạng thái "selected" hiển thị và cập nhật trên giao diện
  const rows = chartBuckets(data);
  const max = Math.max(0, ...rows.flatMap(row => [Number(row.sales_amount), Number(row.receipt_amount)]));
  const min = Math.min(0, ...rows.flatMap(row => [Number(row.sales_amount), Number(row.receipt_amount)]));
  const span = max - min || 1;
  const position = (-min / span) * 100;
  const focused = rows.find(row => row.bucket === selected) ?? [...rows].reverse().find(row => Number(row.sales_amount) || Number(row.receipt_amount));
  const periodName = (bucket: string) => bucket.length === 7 ? bucket.slice(5) + '/' + bucket.slice(0, 4) : displayDate(bucket);
  return <section className="acct-panel acct-section acct-trend">
    <header><h2>Doanh số và khoản thu</h2><span>{data.period.group_by === 'month' ? 'Theo tháng' : 'Theo ngày'}</span></header>
    {max === 0 && min === 0 ? <p className="acct-empty">Chưa có doanh số hoặc khoản thu trong kỳ.</p> : <>
      <div className="acct-legend"><span><i />Doanh số theo ngày tạo đơn</span><span><i />Khoản thu theo ngày thanh toán</span></div>
      <div className="acct-chart-scroll">
        <div className="acct-chart" style={{ gridTemplateColumns: `repeat(${rows.length}, minmax(21px, 1fr))` }}>
          {rows.map(row => <button key={row.bucket} type="button" onClick={() => setSelected(row.bucket)}
            aria-pressed={focused?.bucket === row.bucket}
            aria-label={`${periodName(row.bucket)}, doanh số ${money(row.sales_amount)}, khoản thu ${money(row.receipt_amount)}`}>
            <span className="acct-bars">
              {[row.sales_amount, row.receipt_amount].map((value, index) => {
                const amount = Number(value);
                return <i key={index} style={{ height: `${Math.abs(amount) / span * 100}%`, bottom: `${amount >= 0 ? position : position + amount / span * 100}%` }} />;
              })}
            </span>
            <small>{row.bucket.length === 7 ? row.bucket.slice(5) : row.bucket.slice(8)}</small>
          </button>)}
        </div>
      </div>
      {focused && <div className="acct-trend-detail" aria-live="polite"><b>{periodName(focused.bucket)}</b><span>Doanh số <strong>{money(focused.sales_amount)}</strong></span><span>Khoản thu <strong>{money(focused.receipt_amount)}</strong></span></div>}
    </>}
  </section>;
}
