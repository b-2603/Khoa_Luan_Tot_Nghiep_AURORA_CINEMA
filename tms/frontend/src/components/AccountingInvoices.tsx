/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AccountingInvoices.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Cổng thanh toán VNPAY (HMAC)
 */
import { type FormEvent, useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { ChevronLeft, ChevronRight, FileCheck2, FilePlus2, FileText, Loader2, Printer, RefreshCw, Search, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { createPortal } from 'react-dom'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AccountingInvoices.css';

type View = 'pending' | 'issued';
type Invoice = {
  id?: string;
  invoice_number?: string;
  order_id: string;
  order_code: string;
  theater_name: string;
  customer_name: string;
  channel: string;
  payment_method: string;
  order_created_at: string;
  issued_at?: string;
  issuer_name?: string;
  subtotal: string;
  discount_amount: string;
  total_amount: string;
};
type Detail = Invoice & { items: {
  id: string; item_type: string; item_code: string; item_name: string; quantity: string; unit_price: string;
}[] };
type Meta = { total: number; amount: string; page: number; pages: number; theater_name: string };
type Filters = { q: string; from: string; to: string };
type Props = { apiBase: string; canCreate: boolean; canPrint: boolean };
const emptyFilters = { q: '', from: '', to: '' };
const money = (amount: string | number) => `${Number(amount).toLocaleString('vi-VN')} ₫`;
const dateTime = (value?: string) => { // Hàm xử lý sự kiện / nghiệp vụ: dateTime
  const date = value?.match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/);
  return date ? `${date[3]}/${date[2]}/${date[1]} · ${date[4]}` : '—';
};
const payment: Record<string, string> = { CASH: 'Tiền mặt', CARD: 'Thẻ', TRANSFER: 'Chuyển khoản', VNPAY: 'VNPay' };
const itemType: Record<string, string> = { TICKET: 'Vé phim', COMBO: 'Combo', MERCHANDISE: 'Hàng hóa' };

async function request<T>(url: string, options?: RequestInit): Promise<T> {
  const response = await fetch(url, { credentials: 'include', cache: 'no-store', ...options }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
  const data = await response.json();
  if (!response.ok || !data.success) throw new Error(data.message || 'Không thể xử lý yêu cầu hóa đơn.');
  return data;
}

export default function AccountingInvoices({ apiBase, canCreate, canPrint }: Props) { // Hàm xử lý nghiệp vụ: AccountingInvoices
  const endpoint = `${apiBase}?action=accounting-invoices`;
  const [view, setView] = useState<View>('pending');
  const [draft, setDraft] = useState<Filters>(emptyFilters);
  const [filters, setFilters] = useState<Filters>(emptyFilters);
  const [page, setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [version, setVersion] = useState(0); // State lưu trạng thái "version" hiển thị và cập nhật trên giao diện
  const [rows, setRows] = useState<Invoice[]>([]); // State lưu trạng thái "rows" hiển thị và cập nhật trên giao diện
  const [meta, setMeta] = useState<Meta>();
  const [loading, setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [notice, setNotice] = useState(''); // State lưu trạng thái "notice" hiển thị và cập nhật trên giao diện
  const [selection, setSelection] = useState<{ view: View; id: string }>(); // State lưu trạng thái "selection" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    const query = new URLSearchParams({ ...filters, view, page: String(page) });
    setLoading(true);
    setError('');
    request<{ data: Invoice[]; meta: Meta }>(`${endpoint}&${query}`, { signal: controller.signal })
      .then(result => { if (!controller.signal.aborted) { setRows(result.data); setMeta(result.meta); } })
      .catch(reason => { if (!controller.signal.aborted) { setRows([]); setMeta(undefined); setError(reason.message); } })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [endpoint, filters, page, view, version]);

  function applyFilters(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFilters({ ...draft, q: draft.q.trim() });
    setPage(1);
  }

  function showIssued(id: string, number: string) { // Hàm xử lý nghiệp vụ: showIssued
    setNotice(`Hóa đơn ${number} đã được ghi nhận.`);
    setDraft(emptyFilters);
    setFilters(emptyFilters);
    setView('issued');
    setPage(1);
    setVersion(value => value + 1);
    setSelection({ view: 'issued', id });
  }

  return <section className="invoice-workspace" aria-label="Hóa đơn kế toán">
    {notice && <div className="invoice-flash" role="status"><FileCheck2 size={18} />{notice}<button type="button" aria-label="Đóng thông báo" onClick={() => setNotice('')}><X size={16} /></button></div>}

    <div className="invoice-panel">
      <div className="invoice-toolbar">
        <div className="invoice-views" aria-label="Loại danh sách">
          <button type="button" aria-pressed={view === 'pending'} onClick={() => { setView('pending'); setPage(1); }}><FilePlus2 size={17} />Chờ lập</button>
          <button type="button" aria-pressed={view === 'issued'} onClick={() => { setView('issued'); setPage(1); }}><FileCheck2 size={17} />Đã lập</button>
        </div>
        <button type="button" className="invoice-button" onClick={() => setVersion(value => value + 1)} disabled={loading}><RefreshCw size={16} />Tải lại</button>
      </div>
      <form className="invoice-filters" onSubmit={applyFilters}>
        <label>{view === 'issued' ? 'Tìm hóa đơn' : 'Tìm giao dịch'}
          <span className="invoice-search"><Search size={16} /><input value={draft.q} maxLength={120} onChange={event => setDraft({ ...draft, q: event.target.value })} placeholder={view === 'issued' ? 'Số hóa đơn, mã giao dịch, khách hàng' : 'Mã giao dịch hoặc khách hàng'} /></span>
        </label>
        <label>Từ ngày<input type="date" value={draft.from} max={draft.to || undefined} onChange={event => setDraft({ ...draft, from: event.target.value })} /></label>
        <label>Đến ngày<input type="date" value={draft.to} min={draft.from || undefined} onChange={event => setDraft({ ...draft, to: event.target.value })} /></label>
        <button className="invoice-button invoice-primary">Áp dụng</button>
        <button type="button" className="invoice-button" onClick={() => { setDraft(emptyFilters); setFilters(emptyFilters); setPage(1); }}>Xóa lọc</button>
      </form>

      {!loading && meta && <div className="invoice-summary"><span><strong>{meta.total.toLocaleString('vi-VN')}</strong> {view === 'issued' ? 'hóa đơn' : 'giao dịch chờ lập'}</span><span>Tổng theo bộ lọc <strong>{money(meta.amount)}</strong></span></div>}
      {loading ? <p className="invoice-empty" role="status"><Loader2 className="invoice-spin" size={21} /> Đang tải dữ liệu…</p>
        : error ? <p className="invoice-empty invoice-error" role="alert">{error}</p>
        : rows.length === 0 ? <div className="invoice-empty"><FileText size={30} /><strong>{view === 'issued' ? 'Chưa có hóa đơn phù hợp' : 'Không có giao dịch chờ lập'}</strong><span>{view === 'issued' ? 'Xem mục Chờ lập để chọn giao dịch.' : 'Thử thay đổi bộ lọc để tra cứu.'}</span></div>
        : <div className="invoice-table-wrap">
          <table className="invoice-table"><thead><tr>
            <th scope="col">{view === 'issued' ? 'Hóa đơn / Giao dịch' : 'Giao dịch'}</th>
            <th scope="col">{view === 'issued' ? 'Thời điểm lập' : 'Thời điểm giao dịch'}</th>
            <th scope="col">Khách hàng</th><th scope="col">Thanh toán</th>
            <th scope="col" className="invoice-numeric">Tổng tiền</th><th scope="col"><span className="invoice-sr">Thao tác</span></th>
          </tr></thead><tbody>{rows.map(row => <tr key={row.order_id}>
            <td><strong className="invoice-code">{row.invoice_number ?? row.order_code}</strong>{row.invoice_number && <small>{row.order_code}</small>}</td>
            <td>{dateTime(row.issued_at ?? row.order_created_at)}</td>
            <td>{row.customer_name}</td>
            <td><span className="invoice-channel">{row.channel}</span><small>{payment[row.payment_method] ?? row.payment_method}</small></td>
            <td className="invoice-numeric"><strong>{money(row.total_amount)}</strong></td>
            <td className="invoice-numeric"><button type="button" className="invoice-button" onClick={() => setSelection({ view, id: row.id ?? row.order_id })} aria-label={`Xem ${row.invoice_number ?? row.order_code}`}>{view === 'pending' && canCreate ? 'Xem để lập' : 'Chi tiết'}</button></td>
          </tr>)}</tbody></table>
        </div>}
      {!loading && meta && meta.total > 0 && <footer className="invoice-pager">
        <span>Trang {meta.page} / {meta.pages}</span>
        <div><button type="button" className="invoice-button" disabled={meta.page === 1} onClick={() => setPage(meta.page - 1)}><ChevronLeft size={16} />Trước</button>
          <button type="button" className="invoice-button" disabled={meta.page >= meta.pages} onClick={() => setPage(meta.page + 1)}>Sau<ChevronRight size={16} /></button></div>
      </footer>}
    </div>

    {selection && <InvoiceDialog key={`${selection.view}:${selection.id}`} endpoint={endpoint} {...selection} canCreate={canCreate} canPrint={canPrint}
      onClose={() => setSelection(undefined)} onIssued={showIssued} />}
  </section>;
}

function InvoiceDialog({ endpoint, view, id, canCreate, canPrint, onClose, onIssued }: { // Hàm xử lý nghiệp vụ: InvoiceDialog
  endpoint: string; view: View; id: string; canCreate: boolean; canPrint: boolean;
  onClose: () => void; onIssued: (id: string, number: string) => void;
}) {
  const dialog = useRef<HTMLDialogElement>(null);
  const inFlight = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "inFlight" không gây render lại
  const [detail, setDetail] = useState<Detail>();
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [retry, setRetry] = useState(0); // State lưu trạng thái "retry" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const element = dialog.current;
    element?.showModal();
    return () => element?.close();
  }, []);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    setError('');
    request<{ data: Detail }>(`${endpoint}&view=${view}&id=${encodeURIComponent(id)}`, { signal: controller.signal })
      .then(result => { if (!controller.signal.aborted) setDetail(result.data); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason.message); });
    return () => controller.abort();
  }, [endpoint, view, id, retry]);

  async function issue() { // Hàm xử lý nghiệp vụ: issue
    if (!detail || !canCreate || inFlight.current) return;
    inFlight.current = true;
    setSaving(true);
    setError('');
    try {
      const result = await request<{ data: { id: string | number; invoice_number: string } }>(endpoint, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ order_id: detail.order_id }),
      });
      onIssued(String(result.data.id), result.data.invoice_number);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Không thể lập hóa đơn.');
    } finally {
      inFlight.current = false;
      setSaving(false);
    }
  }

  return <dialog ref={dialog} className="invoice-dialog" aria-labelledby="invoice-dialog-title"
    onCancel={event => { event.preventDefault(); if (!inFlight.current) onClose(); }}>
    <header><div><h2 id="invoice-dialog-title">{view === 'issued' ? 'Chi tiết hóa đơn' : 'Kiểm tra trước khi lập hóa đơn'}</h2><p>{detail?.invoice_number ?? detail?.order_code}</p></div>
      <button type="button" aria-label="Đóng" className="invoice-button" disabled={saving} onClick={onClose}><X size={19} /></button></header>
    <div className="invoice-dialog-body">
      {!detail && !error && <p className="invoice-empty" role="status"><Loader2 className="invoice-spin" size={20} />Đang đọc chi tiết…</p>}
      {detail && <InvoiceSheet detail={detail} />}
      {error && <div className="invoice-error invoice-dialog-error" role="alert">{error}{!detail && <button type="button" className="invoice-button" onClick={() => setRetry(value => value + 1)}>Thử lại</button>}</div>}
    </div>
    <footer><button type="button" className="invoice-button" disabled={saving} onClick={onClose}>Đóng</button>
      {view === 'pending' && canCreate && <button type="button" className="invoice-button invoice-primary" disabled={!detail || saving} onClick={() => void issue()}>
        {saving ? <Loader2 className="invoice-spin" size={17} /> : <FilePlus2 size={17} />}{saving ? 'Đang lập…' : 'Xác nhận lập hóa đơn'}</button>}
      {view === 'issued' && canPrint && <button type="button" className="invoice-button invoice-primary" disabled={!detail} onClick={() => window.print()}><Printer size={17} />In hóa đơn</button>}
    </footer>
    {view === 'issued' && canPrint && detail && createPortal(
      <div className="invoice-print"><InvoiceSheet detail={detail} /></div>, document.body,
    )}
  </dialog>;
}

function InvoiceSheet({ detail }: { detail: Detail }) { // Hàm xử lý nghiệp vụ: InvoiceSheet
  return <article className="invoice-sheet">
        <div className="invoice-sheet-head"><div><span>Aurora Cinema</span><h3>Hóa đơn nội bộ</h3></div>
          <div><strong>{detail.invoice_number ?? 'Chờ lập'}</strong><small>{detail.theater_name}</small></div></div>
        <dl><div><dt>Khách hàng</dt><dd>{detail.customer_name}</dd></div>
          <div><dt>Giao dịch gốc</dt><dd>{detail.order_code}</dd></div>
          <div><dt>Thời điểm giao dịch</dt><dd>{dateTime(detail.order_created_at)}</dd></div>
          <div><dt>Kênh và thanh toán</dt><dd>{detail.channel} · {payment[detail.payment_method] ?? detail.payment_method}</dd></div>
          {detail.issued_at && <div><dt>Thời điểm lập</dt><dd>{dateTime(detail.issued_at)}</dd></div>}
          {detail.issuer_name && <div><dt>Người lập</dt><dd>{detail.issuer_name}</dd></div>}
        </dl>
        <div className="invoice-table-wrap"><table className="invoice-table invoice-items"><thead><tr>
          <th scope="col">Hạng mục</th><th scope="col" className="invoice-numeric">SL</th>
          <th scope="col" className="invoice-numeric">Đơn giá</th><th scope="col" className="invoice-numeric">Thành tiền</th>
        </tr></thead><tbody>{detail.items.map(item => <tr key={item.id}>
          <td><strong>{item.item_name}</strong><small>{itemType[item.item_type] ?? item.item_type}{item.item_code && ` · ${item.item_code}`}</small></td>
          <td className="invoice-numeric">{item.quantity}</td><td className="invoice-numeric">{money(item.unit_price)}</td>
          <td className="invoice-numeric">{money(Number(item.unit_price) * Number(item.quantity))}</td>
        </tr>)}</tbody></table></div>
        <div className="invoice-totals"><div><span>Tạm tính</span><b>{money(detail.subtotal)}</b></div>
          <div><span>Giảm giá</span><b>{money(detail.discount_amount)}</b></div>
          <div><span>Tổng thanh toán</span><strong>{money(detail.total_amount)}</strong></div></div>
      </article>;
}
