/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/TransactionCaseModal.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Cổng thanh toán VNPAY (HMAC)
 */
import { type FormEvent, useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { AlertCircle, FilePlus2, Loader2, Receipt, ShieldCheck, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './TransactionCaseModal.css';

export type CaseType = 'cancel' | 'refund' | 'exception';

type OrderItem = {
  id: string;
  item_name: string;
  item_type: string;
  item_code: string;
  quantity: string;
  unit_price: string;
};

type OrderDetail = {
  order_code: string;
  total_amount: string;
  subtotal: string;
  discount_amount: string;
  voucher_code: string | null;
  status: string;
  channel: string;
  payment_method: string;
  created_at: string;
  booking_id: string;
  pos_shift_id: string | null;
  theater_name: string;
  customer_name: string;
  customer_phone: string | null;
  cashier_name: string | null;
  items: OrderItem[];
  availability: {
    refunded: number;
    remaining: number;
    financial_open: boolean;
    allowed: Record<CaseType, boolean>;
  };
};

type Props = {
  apiBase: string;
  orderId: number;
  orderCode: string;
  onClose: () => void;
  onCreated: (type: CaseType, message: string) => void;
};

const types = {
  cancel: { label: 'Hủy giao dịch', description: 'Gửi yêu cầu hủy toàn bộ giao dịch.' },
  refund: { label: 'Hoàn tiền', description: 'Nhập số tiền đề nghị hoàn trong hạn mức còn lại.' },
  exception: { label: 'Ngoại lệ', description: 'Ghi nhận sự cố để xem xét, không phát sinh khoản hoàn.' },
};
const caseTypes = Object.keys(types) as CaseType[];
const statusLabels: Record<string, string> = {
  PAID: 'Đã thanh toán', CANCELLED: 'Đã hủy', REFUNDED: 'Đã hoàn tiền',
  PENDING: 'Chờ thanh toán', EXPIRED: 'Hết hạn', FAILED: 'Thất bại',
};
const paymentLabels: Record<string, string> = {
  CASH: 'Tiền mặt', CARD: 'Thẻ', TRANSFER: 'Chuyển khoản', VNPAY: 'VNPay', MOMO: 'MoMo',
};
const itemLabels: Record<string, string> = { TICKET: 'Vé', COMBO: 'Combo', MERCHANDISE: 'Hàng hóa' };
const formatMoney = (value: number | string) => `${Number(value).toLocaleString('vi-VN')} ₫`;

async function readResponse(response: Response) { // Hàm xử lý nghiệp vụ: readResponse
  const result = await response.json();
  if (!response.ok || !result.success) {
    throw new Error(result.message || 'Máy chủ không thể xử lý yêu cầu.');
  }
  return result;
}

export default function TransactionCaseModal({ apiBase, orderId, orderCode, onClose, onCreated }: Props) { // Hàm xử lý nghiệp vụ: TransactionCaseModal
  const dialog = useRef<HTMLDialogElement>(null);
  const requestInFlight = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "requestInFlight" không gây render lại
  const [detail, setDetail] = useState<OrderDetail>();
  const [type, setType] = useState<CaseType>('refund');
  const [amount, setAmount] = useState(''); // State lưu trạng thái "amount" hiển thị và cập nhật trên giao diện
  const [reason, setReason] = useState(''); // State lưu trạng thái "reason" hiển thị và cập nhật trên giao diện
  const [loadError, setLoadError] = useState(''); // State lưu trạng thái "loadError" hiển thị và cập nhật trên giao diện
  const [saveError, setSaveError] = useState(''); // State lưu trạng thái "saveError" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện
  const [reload, setReload] = useState(0); // State lưu trạng thái "reload" hiển thị và cập nhật trên giao diện
  const endpoint = `${apiBase}?action=transaction-center`;

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const element = dialog.current;
    element?.showModal();
    return () => element?.close();
  }, []);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    setLoadError('');
    setDetail(undefined);
    async function load() { // Hàm xử lý nghiệp vụ: load
      try {
        const response = await fetch(`${endpoint}&order_id=${orderId}`, {
          credentials: 'include', cache: 'no-store', signal: controller.signal,
        });
        const result = await readResponse(response);
        if (controller.signal.aborted) return;
        const order: OrderDetail = result.data;
        setDetail(order);
        setType(current => order.availability.allowed[current]
          ? current
          : caseTypes.find(candidate => order.availability.allowed[candidate]) ?? 'cancel');
        setAmount(String(order.availability.remaining));
      } catch (error) {
        if (!controller.signal.aborted) {
          setLoadError(error instanceof Error ? error.message : 'Không thể tải chi tiết giao dịch.');
        }
      }
    }
    void load();
    return () => controller.abort();
  }, [endpoint, orderId, reload]);

  const reasonLength = Array.from(reason.trim()).length;
  const allowed = detail?.availability.allowed[type];
  const validAmount = type !== 'refund' || (
    /^\d{1,10}(\.\d{1,2})?$/.test(amount) && Number(amount) > 0 &&
    Number(amount) <= (detail?.availability.remaining ?? 0)
  );
  const canSubmit = allowed && validAmount && reasonLength >= 5 && reasonLength <= 500;

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!canSubmit || requestInFlight.current) return;
    requestInFlight.current = true;
    setSaving(true);
    setSaveError('');
    try {
      const response = await fetch(endpoint, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order_id: orderId, case_type: type, reason: reason.trim(),
          ...(type === 'refund' ? { amount } : {}) }),
      });
      const result = await readResponse(response);
      onCreated(type, result.message);
    } catch (error) {
      setSaveError(error instanceof Error ? error.message : 'Không thể tạo hồ sơ nghiệp vụ.');
    } finally {
      requestInFlight.current = false;
      setSaving(false);
    }
  }

  return (
    <dialog ref={dialog} className="txn-case-dialog" aria-labelledby="txn-create-title"
      onCancel={event => { event.preventDefault(); if (!requestInFlight.current) onClose(); }}>
      <form className="txn-case-layout" onSubmit={submit}>
        <header className="txn-case-header">
          <span className="txn-case-mark"><FilePlus2 size={23} /></span>
          <div>
            <h2 id="txn-create-title">Tạo hồ sơ nghiệp vụ</h2>
            <p>{detail?.order_code ?? orderCode}{detail ? ` · ${detail.theater_name}` : ''}</p>
          </div>
          <button type="button" className="txn-case-close" aria-label="Đóng hộp thoại" onClick={onClose} disabled={saving}><X size={20} /></button>
        </header>

        <div className="txn-case-content" aria-busy={!detail && !loadError}>
          {!detail && (loadError ? (
            <div className="txn-case-feedback" role="alert">
              <AlertCircle size={19} /> <span>{loadError}</span>
              <button type="button" onClick={() => setReload(value => value + 1)}>Thử lại</button>
            </div>
          ) : <p className="txn-case-loading" role="status"><Loader2 className="spin" size={19} /> Đang tải chi tiết giao dịch…</p>)}

          {detail && <>
            <section className="txn-case-order" aria-labelledby="txn-order-title">
              <div className="txn-case-order-head">
                <h3 id="txn-order-title"><Receipt size={17} /> Giao dịch gốc</h3>
                <span>{statusLabels[detail.status.toUpperCase()] ?? detail.status}</span>
              </div>
              <dl>
                <div><dt>Thời điểm</dt><dd>{detail.created_at}</dd></div>
                <div><dt>Kênh bán · Thanh toán</dt><dd>{detail.channel} · {paymentLabels[detail.payment_method] ?? detail.payment_method}</dd></div>
                <div><dt>Khách hàng</dt><dd>{detail.customer_name}{detail.customer_phone && <small>{detail.customer_phone}</small>}</dd></div>
                <div><dt>Thu ngân</dt><dd>{detail.cashier_name || '—'}{Number(detail.pos_shift_id) > 0 && <small>Ca #{detail.pos_shift_id}</small>}</dd></div>
                {Number(detail.booking_id) > 0 && <div><dt>Mã đặt chỗ</dt><dd>#{detail.booking_id}</dd></div>}
                {detail.voucher_code && <div><dt>Mã ưu đãi</dt><dd>{detail.voucher_code}</dd></div>}
              </dl>
              <details className="txn-case-items">
                <summary>Chi tiết đơn hàng ({detail.items.length} dòng)</summary>
                {detail.items.length ? <div className="txn-case-table">
                  <table>
                    <thead><tr><th scope="col">Hạng mục</th><th scope="col">SL</th><th scope="col">Đơn giá</th><th scope="col">Thành tiền</th></tr></thead>
                    <tbody>{detail.items.map(item => <tr key={item.id}>
                      <td>{item.item_name}<small>{itemLabels[item.item_type] ?? item.item_type}{item.item_code ? ` · ${item.item_code}` : ''}</small></td>
                      <td>{item.quantity}</td><td>{formatMoney(item.unit_price)}</td>
                      <td>{formatMoney(Number(item.quantity) * Number(item.unit_price))}</td>
                    </tr>)}</tbody>
                  </table>
                </div> : <p>Giao dịch chưa có dòng hàng ghi nhận.</p>}
              </details>
              <div className="txn-case-totals">
                <div><span>Tạm tính</span><b>{formatMoney(detail.subtotal)}</b></div>
                <div><span>Giảm giá</span><b>{formatMoney(detail.discount_amount)}</b></div>
                <div><span>Đã thanh toán</span><strong>{formatMoney(detail.total_amount)}</strong></div>
              </div>
            </section>

            <fieldset className="txn-case-fields" disabled={saving}>
              <legend>Nội dung yêu cầu</legend>
              <div className="txn-case-inputs">
                <label>Loại nghiệp vụ
                  <select value={type} onChange={event => { setType(event.target.value as CaseType); setSaveError(''); }}>
                    {caseTypes.map(value => <option key={value} value={value} disabled={!detail.availability.allowed[value]}>{types[value].label}{detail.availability.allowed[value] ? '' : ' · Không khả dụng'}</option>)}
                  </select>
                  <small>{allowed ? types[type].description : 'Giao dịch chưa có nghiệp vụ khả dụng.'}</small>
                </label>
                {type === 'refund' && <label>Số tiền đề nghị hoàn
                  <div className="txn-case-amount"><input type="number" inputMode="decimal" min="0.01" max={detail.availability.remaining} step="0.01" required
                    value={amount} onChange={event => setAmount(event.target.value)} /><span>₫</span></div>
                  <small>Có thể hoàn tối đa {formatMoney(detail.availability.remaining)}.</small>
                </label>}
                {type === 'cancel' && <div className="txn-case-amount-summary"><span>Giá trị giao dịch hủy</span><b>{formatMoney(detail.total_amount)}</b></div>}
              </div>
              {detail.availability.financial_open && <p className="txn-case-hint">Giao dịch đang có hồ sơ hủy hoặc hoàn tiền chờ xử lý.</p>}
              {detail.availability.refunded > 0 && <p className="txn-case-hint">Đã hoàn {formatMoney(detail.availability.refunded)} · Còn lại {formatMoney(detail.availability.remaining)}.</p>}
              <label className="txn-case-reason">Lý do và căn cứ xử lý
                <textarea rows={3} required maxLength={500} value={reason} onChange={event => setReason(event.target.value)}
                  placeholder="Mô tả tình huống và căn cứ để người duyệt đối chiếu." aria-describedby="txn-reason-hint" />
                <small id="txn-reason-hint"><span>Tối thiểu 5 ký tự</span><span>{Array.from(reason).length}/500</span></small>
              </label>
            </fieldset>
            <p className="txn-case-audit"><ShieldCheck size={18} /> Hồ sơ được gửi chờ duyệt. Người tạo và thời điểm gửi được ghi vào nhật ký nghiệp vụ.</p>
            {saveError && <div className="txn-case-feedback" role="alert"><AlertCircle size={19} /><span>{saveError}</span><button type="button" onClick={() => { setSaveError(''); setReload(value => value + 1); }}>Tải lại</button></div>}
          </>}
        </div>

        <footer className="txn-case-footer">
          <button type="button" onClick={onClose} disabled={saving}>Đóng</button>
          <button type="submit" disabled={!canSubmit || saving}>
            {saving ? <Loader2 size={17} className="spin" /> : <FilePlus2 size={17} />}
            {saving ? 'Đang gửi…' : 'Gửi hồ sơ'}
          </button>
        </footer>
      </form>
    </dialog>
  );
}
