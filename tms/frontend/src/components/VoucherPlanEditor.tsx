/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/VoucherPlanEditor.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { type FormEvent, useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { CalendarRange, Check, Gift, RefreshCw, TicketPercent, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { VietnameseDateInput, formatVietnameseDate } from './VietnameseDateInput'; // Nạp module/thành phần từ ./VietnameseDateInput
import './VoucherPlanEditor.css';

export type VoucherForm = {
  id: number; voucher_code: string; name: string; description: string; plan_objective: string | null;
  terms_text: string; discount_type: 'percent' | 'amount'; discount_value: string | number;
  quantity: string | number; audience: string; min_order_amount: string | number;
  max_discount: string | number; start_date: string; end_date: string;
};
export const voucherAudiences: Record<string, { label: string; rule: string }> = {
  all: { label: 'Tất cả khách hàng', rule: 'Áp dụng cho tài khoản khách hàng đang hoạt động.' },
  member: { label: 'Thành viên Aurora', rule: 'Cần thẻ thành viên Aurora còn hiệu lực.' },
  vip: { label: 'VIP / Platinum', rule: 'Áp dụng cho tài khoản hạng VIP hoặc Platinum.' },
  new_customer: { label: 'Khách hàng mới', rule: 'Áp dụng cho khách chưa có đơn đã thanh toán hoặc đã hoàn tiền.' },
};

type Props = {
  form: VoucherForm; setForm: (form: VoucherForm) => void;
  saving: boolean; error: string; onClose: () => void; onSubmit: (event: FormEvent) => void;
};

const money = (value: number) => `${value.toLocaleString('vi-VN', { maximumFractionDigits: 2 })} ₫`;
const date = (value: string) => formatVietnameseDate(value, 'Chưa chọn');
const numeric = (value: string | number) => Number(value) || 0;
const amountMax = 9999999999.99;

export default function VoucherPlanEditor({ form, setForm, saving, error, onClose, onSubmit }: Props) { // Hàm xử lý nghiệp vụ: VoucherPlanEditor
  const dialog = useRef<HTMLDialogElement>(null);
  const [example, setExample] = useState(''); // State lưu trạng thái "example" hiển thị và cập nhật trên giao diện
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const element = dialog.current;
    element?.showModal();
    return () => element?.close();
  }, []);

  function change<K extends keyof VoucherForm>(key: K, value: VoucherForm[K]) {
    setForm({ ...form, [key]: value });
  }
  const isPercent = form.discount_type === 'percent';
  const value = numeric(form.discount_value);
  const minimum = numeric(form.min_order_amount);
  const cap = numeric(form.max_discount);
  const quantity = numeric(form.quantity);
  const audience = voucherAudiences[form.audience];
  const exampleSubtotal = Number(example);
  const exampleValid = example !== '' && Number.isFinite(exampleSubtotal) && exampleSubtotal > 0 && exampleSubtotal <= amountMax;
  const exampleEligible = exampleValid && exampleSubtotal >= minimum;
  const discount = exampleEligible ? Math.round(Math.min(exampleSubtotal, isPercent ? exampleSubtotal * value / 100 : value, cap || Infinity)) : 0;
  const estimatedMaximum = isPercent ? (cap || null) : Math.min(value, cap || Infinity);
  const badDates = !!(form.start_date && form.end_date && form.end_date < form.start_date);

  return <dialog ref={dialog} className="voucher-plan-dialog" aria-labelledby="voucher-plan-dialog-title"
    onCancel={event => { event.preventDefault(); if (!saving) onClose(); }}>
    <form className="voucher-plan-dialog-layout" onSubmit={event => { if (badDates) event.preventDefault(); else onSubmit(event); }}>
      <header className="voucher-plan-dialog-header">
        <span className="voucher-plan-icon"><Gift size={23} /></span>
        <div><h2 id="voucher-plan-dialog-title">{form.id ? 'Chỉnh sửa kế hoạch voucher' : 'Lập kế hoạch voucher'}</h2>
          <p>{form.id && form.voucher_code ? form.voucher_code : 'Bản nháp mới'}</p></div>
        <button type="button" className="voucher-plan-close" onClick={onClose} disabled={saving} aria-label="Đóng hộp thoại"><X size={20} /></button>
      </header>
      <div className="voucher-plan-dialog-body">
        <div className="voucher-plan-fields">
          <fieldset disabled={saving}>
            <legend><TicketPercent size={18} /> Nội dung và ưu đãi</legend>
            <div className="voucher-plan-grid">
              <label>Mã voucher<input value={form.voucher_code} maxLength={40} pattern="[A-Z0-9_\-]{4,40}" onChange={e => change('voucher_code', e.target.value.toUpperCase())} placeholder="Tự sinh khi lưu" /><small>4–40 ký tự, gồm chữ in hoa, số, dấu gạch ngang hoặc gạch dưới.</small></label>
              <label>Tên kế hoạch *<input required maxLength={150} value={form.name} onChange={e => change('name', e.target.value)} placeholder="Tên hiển thị với khách hàng" /></label>
              <label className="wide">Mô tả hiển thị *<textarea required rows={2} maxLength={255} value={form.description} onChange={e => change('description', e.target.value)} /><small>{form.description.length}/255 ký tự</small></label>
              <label>Loại ưu đãi<select value={form.discount_type} onChange={e => setForm({ ...form, discount_type: e.target.value as VoucherForm['discount_type'], discount_value: '' })}>
                <option value="percent">Giảm theo phần trăm</option><option value="amount">Giảm số tiền cố định</option>
              </select></label>
              <label>Giá trị ưu đãi *<input type="number" required min="0.01" max={isPercent ? 100 : amountMax} step="0.01" value={form.discount_value} onChange={e => change('discount_value', e.target.value)} /><small>{isPercent ? 'Đơn vị %' : 'Đơn vị ₫'}</small></label>
              <label>Đơn tối thiểu (₫)<input type="number" min="0" max={amountMax} step="0.01" value={form.min_order_amount} onChange={e => change('min_order_amount', e.target.value)} /><small>0 nếu không đặt ngưỡng.</small></label>
              <label>Trần giảm mỗi lượt (₫)<input type="number" min="0" max={amountMax} step="0.01" value={form.max_discount} onChange={e => change('max_discount', e.target.value)} /><small>0 nếu không đặt trần riêng.</small></label>
            </div>
          </fieldset>
          <fieldset disabled={saving}>
            <legend><CalendarRange size={18} /> Phạm vi và hiệu lực</legend>
            <div className="voucher-plan-grid">
              <label>Đối tượng<select value={form.audience} onChange={e => change('audience', e.target.value)}>
                {Object.entries(voucherAudiences).map(([key, item]) => <option key={key} value={key}>{item.label}</option>)}
              </select><small>{audience?.rule}</small></label>
              <label>Tổng lượt sử dụng *<input type="number" required min="1" max="2147483647" step="1" value={form.quantity} onChange={e => change('quantity', e.target.value)} /><small>Hạn mức chung của một mã voucher.</small></label>
              <label>Hiệu lực từ *<VietnameseDateInput required value={form.start_date} onChange={value => change('start_date', value)} ariaLabel="Ngày bắt đầu" /></label>
              <label>Hết hạn *<VietnameseDateInput required value={form.end_date} onChange={value => change('end_date', value)} ariaLabel="Ngày kết thúc" /></label>
              {badDates && <p className="voucher-plan-error wide" role="alert">Ngày hết hạn không được trước ngày bắt đầu.</p>}
              <label className="wide">Điều kiện sử dụng *<textarea required rows={2} maxLength={2000} value={form.terms_text} onChange={e => change('terms_text', e.target.value)} placeholder="Điều khoản công bố cho khách hàng" /><small>{form.terms_text.length}/2.000 ký tự · Điều khoản văn bản dùng để công bố.</small></label>
              <label className="wide">Mục tiêu nội bộ<textarea rows={2} maxLength={500} value={form.plan_objective ?? ''} onChange={e => change('plan_objective', e.target.value)} placeholder="Mục tiêu, căn cứ và kết quả kỳ vọng để Quản lý tổng xem xét" /><small>Chỉ xuất hiện trong hồ sơ nội bộ.</small></label>
            </div>
          </fieldset>
        </div>
        <aside className="voucher-plan-side" aria-label="Xem trước và ước tính">
          <section className="voucher-plan-preview">
            <small>{form.voucher_code || 'Mã tự sinh'}</small>
            <h3>{form.name || 'Tên voucher'}</h3>
            <strong>{isPercent ? `${value.toLocaleString('vi-VN')}%` : money(value)}</strong>
            {form.description && <p>{form.description}</p>}
            <dl><div><dt>Hiệu lực</dt><dd>{date(form.start_date)} – {date(form.end_date)}</dd></div>
              <div><dt>Đối tượng</dt><dd>{audience?.label ?? form.audience}</dd></div>
              <div><dt>Hạn mức</dt><dd>{quantity.toLocaleString('vi-VN')} lượt</dd></div>
              <div><dt>Đơn tối thiểu</dt><dd>{minimum > 0 ? money(minimum) : 'Không giới hạn'}</dd></div>
              <div><dt>Trần giảm / lượt</dt><dd>{cap > 0 ? money(cap) : 'Không đặt trần'}</dd></div></dl>
          </section>
          <section className="voucher-plan-estimate">
            <h3>Ước tính giảm giá</h3>
            <p>Tổng mức giảm tối đa theo hạn mức <b>{estimatedMaximum === null ? 'Chưa xác định' : money(Math.round(estimatedMaximum) * quantity)}</b></p>
            <label>Giá trị đơn thử (₫)<input inputMode="decimal" maxLength={13} value={example} onChange={e => setExample(e.target.value.replace(',', '.'))} placeholder="Nhập số tiền để tính thử" /></label>
            {exampleValid && <div aria-live="polite">
              {exampleEligible ? <dl><div><dt>Giảm dự kiến</dt><dd>{money(discount)}</dd></div><div><dt>Còn phải trả</dt><dd>{money(Math.max(0,exampleSubtotal-discount))}</dd></div></dl>
                : <p>Đơn thử chưa đạt giá trị tối thiểu.</p>}
            </div>}
          </section>
        </aside>
      </div>
      {error && <p className="voucher-plan-error footer-error" role="alert">{error}</p>}
      <footer className="voucher-plan-dialog-footer">
        <button type="button" onClick={onClose} disabled={saving}>Đóng</button>
        <button type="submit" className="primary" disabled={saving || badDates}>{saving ? <RefreshCw size={16} className="spin" /> : <Check size={16} />}{saving ? 'Đang lưu…' : 'Lưu kế hoạch'}</button>
      </footer>
    </form>
  </dialog>;
}
