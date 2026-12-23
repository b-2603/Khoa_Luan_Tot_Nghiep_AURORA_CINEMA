/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AccountingRefunds.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: refunds
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useCallback, useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { CheckCircle2, ChevronLeft, ChevronRight, Clock3, Loader2, RefreshCw, RotateCcw, Search, WalletCards } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AccountingRefunds.css';

type RefundRow = {
  id: number;
  transaction_code: string;
  customer_name: string;
  customer_phone?: string;
  theater_name: string;
  requester_name: string;
  reason: string;
  amount: number;
  order_amount: number;
  status: 'approved' | 'completed';
  created_at: string;
  completed_at?: string | null;
  review_note?: string | null;
};

type Props = {
  apiBase: string;
  notify: (message: string) => void;
  requestConfirm: (message: string, onConfirm: () => void | Promise<void>, title?: string, confirmLabel?: string) => void;
};

type Meta = { page: number; total: number; total_pages: number; capabilities: { can_complete: boolean } };
const money = (value: unknown) => Number(value || 0).toLocaleString('vi-VN') + ' đ';
const dateTime = (value?: string) => { // Hàm xử lý sự kiện / nghiệp vụ: dateTime
  if (!value) return '—';
  const match = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
  return match ? match[4] + ':' + match[5] + ' · ' + match[3] + '/' + match[2] + '/' + match[1] : value;
};
const today = () => { // Hàm xử lý sự kiện / nghiệp vụ: today
  const date = new Date();
  return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
};

export default function AccountingRefunds({ apiBase, notify, requestConfirm }: Props) { // Hàm xử lý nghiệp vụ: AccountingRefunds
  const [status, setStatus] = useState<'approved' | 'completed'>('approved'); // State lưu trạng thái "status" hiển thị và cập nhật trên giao diện
  const [rows, setRows] = useState<RefundRow[]>([]); // State lưu trạng thái "rows" hiển thị và cập nhật trên giao diện
  const [meta, setMeta] = useState<Meta>({ page: 1, total: 0, total_pages: 1, capabilities: { can_complete: false } });
  const [query, setQuery] = useState(''); // State lưu trạng thái "query" hiển thị và cập nhật trên giao diện
  const [from, setFrom] = useState(''); // State lưu trạng thái "from" hiển thị và cập nhật trên giao diện
  const [to, setTo] = useState(today()); // State lưu trạng thái "to" hiển thị và cập nhật trên giao diện
  const [page, setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [loading, setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [processingId, setProcessingId] = useState<number | null>(null); // State lưu trạng thái "processingId" hiển thị và cập nhật trên giao diện

  const load = useCallback(async () => { // Khai báo hàm xử lý "load" có cache tham chiếu
    setLoading(true);
    try {
      const params = new URLSearchParams({
        action: 'accounting-refunds',
        view: 'refund',
        status,
        page: String(page),
        per_page: '30',
        to,
      });
      if (from) params.set('from', from);
      if (query.trim()) params.set('q', query.trim());
      const response = await fetch(apiBase + '?' + params, { credentials: 'include', cache: 'no-store' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải danh sách hoàn tiền.');
      setRows(Array.isArray(result.data) ? result.data : []);
      setMeta({
        page: Number(result.meta?.page || 1),
        total: Number(result.meta?.total || 0),
        total_pages: Number(result.meta?.total_pages || 1),
        capabilities: { can_complete: Boolean(result.meta?.capabilities?.can_complete) },
      });
    } catch (error) {
      setRows([]);
      notify(error instanceof Error ? error.message : 'Không thể đọc dữ liệu hoàn tiền.');
    } finally {
      setLoading(false);
    }
  }, [apiBase, status, page, from, to, query, notify]);

  useEffect(() => { void load(); }, [load]); // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi

  const switchStatus = (next: 'approved' | 'completed') => { // Hàm xử lý sự kiện / nghiệp vụ: switchStatus
    setStatus(next);
    setPage(1);
  };

  const completeRefund = (row: RefundRow) => { // Hàm xử lý sự kiện / nghiệp vụ: completeRefund
    requestConfirm(
      'Xác nhận đã hoàn ' + money(row.amount) + ' cho giao dịch ' + row.transaction_code + '? Chỉ xác nhận sau khi khoản tiền đã được hoàn thực tế.',
      async () => {
        setProcessingId(row.id);
        try {
          const response = await fetch(apiBase + '?action=accounting-refunds', {
            method: 'PUT',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: row.id, decision: 'completed', note: 'Kế toán đã thực hiện hoàn tiền.' }),
          });
          const result = await response.json();
          if (!response.ok || !result.success) throw new Error(result.message || 'Không thể ghi nhận hoàn tiền.');
          notify('Đã ghi nhận hoàn ' + money(row.amount) + ' cho giao dịch ' + row.transaction_code + '.');
          await load();
        } catch (error) {
          notify(error instanceof Error ? error.message : 'Không thể ghi nhận hoàn tiền.');
        } finally {
          setProcessingId(null);
        }
      },
      'Ghi nhận hoàn tiền',
      'Xác nhận đã hoàn tiền',
    );
  };

  return (
    <div className="accounting-refunds">
      <header className="accounting-refunds-heading">
        <div className="accounting-refunds-mark"><RotateCcw /></div>
        <div>
          <span>THỰC HIỆN HOÀN TIỀN</span>
          <h1>Hoàn tiền</h1>
          <p>Thực hiện khoản hoàn đã được duyệt và theo dõi lịch sử hoàn tiền.</p>
        </div>
        <button type="button" className="accounting-refunds-reload" onClick={() => void load()} disabled={loading}>
          <RefreshCw className={loading ? 'spin' : ''} /> Tải lại
        </button>
      </header>

      <section className="accounting-refunds-card">
        <nav className="accounting-refunds-tabs">
          <button type="button" className={status === 'approved' ? 'active' : ''} onClick={() => switchStatus('approved')}>
            <Clock3 /> Chờ thực hiện <b>{status === 'approved' ? meta.total : ''}</b>
          </button>
          <button type="button" className={status === 'completed' ? 'active' : ''} onClick={() => switchStatus('completed')}>
            <CheckCircle2 /> Đã hoàn tiền <b>{status === 'completed' ? meta.total : ''}</b>
          </button>
        </nav>

        <div className="accounting-refunds-filters">
          <label className="accounting-refunds-search"><Search /><input value={query} onChange={event => { setQuery(event.target.value); setPage(1); }} onKeyDown={event => { if (event.key === 'Enter') void load(); }} placeholder="Mã giao dịch, khách hàng, người yêu cầu…" /></label>
          <label><span>Từ ngày gửi hồ sơ</span><input type="date" value={from} onChange={event => { setFrom(event.target.value); setPage(1); }} /></label>
          <label><span>Đến ngày</span><input type="date" value={to} onChange={event => { setTo(event.target.value); setPage(1); }} /></label>
        </div>

        <div className="accounting-refunds-list-heading">
          <div><b>{status === 'approved' ? 'Khoản hoàn đã được duyệt' : 'Lịch sử đã hoàn tiền'}</b><span>{status === 'approved' ? 'Chỉ hồ sơ đã được duyệt mới xuất hiện tại đây.' : 'Các khoản hoàn đã được Kế toán ghi nhận hoàn tất.'}</span></div>
          <em>{meta.total} hồ sơ</em>
        </div>

        {loading ? <div className="accounting-refunds-state"><Loader2 className="spin" /><b>Đang tải dữ liệu hoàn tiền…</b></div>
          : rows.length ? <div className="accounting-refunds-table-wrap"><table>
            <thead><tr><th>Giao dịch</th><th>Rạp / Khách hàng</th><th>Hồ sơ</th><th>Số tiền hoàn</th><th>Ngày gửi / hoàn</th><th>Thao tác</th></tr></thead>
            <tbody>{rows.map(row => <tr key={row.id}>
              <td><b>{row.transaction_code}</b><small>Hồ sơ #{row.id}</small></td>
              <td><b>{row.theater_name}</b><small>{row.customer_name}{row.customer_phone ? ' · ' + row.customer_phone : ''}</small></td>
              <td><b>{row.requester_name}</b><small>{row.reason}</small>{row.review_note && <small className="accounting-refunds-note">Kế toán: {row.review_note}</small>}</td>
              <td><strong>{money(row.amount)}</strong><small>Giá trị đơn {money(row.order_amount)}</small></td>
              <td><b>{dateTime(row.completed_at || row.created_at)}</b><small>{row.completed_at ? 'Đã hoàn tiền' : 'Đã được duyệt'}</small></td>
              <td>{status === 'approved' && meta.capabilities.can_complete
                ? <button type="button" className="accounting-refunds-action" onClick={() => completeRefund(row)} disabled={processingId === row.id}>
                    <WalletCards /> {processingId === row.id ? 'Đang ghi nhận…' : 'Xác nhận đã hoàn tiền'}
                  </button>
                : status === 'completed'
                  ? <span className="accounting-refunds-complete"><CheckCircle2 /> Đã hoàn tiền</span>
                  : <span>Không được cấp quyền thực hiện hoàn tiền</span>}
              </td>
            </tr>)}</tbody>
          </table></div>
          : <div className="accounting-refunds-state empty"><RotateCcw /><b>{status === 'approved' ? 'Không có khoản hoàn chờ thực hiện' : 'Chưa có lịch sử hoàn tiền'}</b><span>{status === 'approved' ? 'Các yêu cầu mới cần được duyệt tại Giao dịch & Phê duyệt trước.' : 'Khoản hoàn đã xử lý sẽ được lưu tại đây.'}</span></div>}

        <footer className="accounting-refunds-pagination">
          <span>Trang {meta.page}/{meta.total_pages}</span>
          <div><button type="button" disabled={page <= 1 || loading} onClick={() => setPage(value => value - 1)}><ChevronLeft /> Trước</button><button type="button" disabled={page >= meta.total_pages || loading} onClick={() => setPage(value => value + 1)}>Sau <ChevronRight /></button></div>
        </footer>
      </section>
    </div>
  );
}
