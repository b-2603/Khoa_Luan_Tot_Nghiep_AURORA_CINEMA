/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/PromotionReviewDialog.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { type ReactNode, useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { AlertTriangle, Check, ClipboardCheck, History, RefreshCw, Send, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { formatVietnameseDate } from './VietnameseDateInput'; // Nạp module/thành phần từ ./VietnameseDateInput
import './PromotionReviewDialog.css';

export type Decision = 'approved' | 'revision_requested';
type Status = { id: string; status: string };
export type ReviewDetail = {
  id: number; name: string; promotion_code: string; updated_at: string | null; approval_status: string;
  publication_status: string; source_type: string; category: string; audience: string; application_scope: string;
  description: string | null; details: string | null; terms_text: string | null; benefit_title: string | null;
  benefit_description: string | null; redemption_instructions: string | null; admin_objective: string | null;
  coordination_note: string | null; benefit_type: string; discount_type: string; gift_product_name: string | null;
  gift_product_sku: string | null; gift_quantity: string; buy_quantity: string; get_quantity: string;
  min_order_amount: string; max_discount: string; usage_limit: string; voucher_used_count: string | null;
  voucher_id: string | null; voucher_status: string | null; is_featured: string;
  start_date: string | null; end_date: string | null; created_at: string; creator_name: string | null;
  submitted_by: string | null; submitted_at: string | null; reviewed_by: string | null; reviewed_at: string | null;
  published_by: string | null; published_at: string | null; review_note: string | null;
  review_issues: string[];
  assignments: (Status & { recipient_label: string; theater_name: string | null; responsibility: string; due_date: string | null })[];
  deployments: (Status & { theater_name: string; pos_enabled: string; applies_to: string; redemption_count: string })[];
  history: { id: string; action_name: string; actor_name: string; actor_role: string; note: string; created_at: string }[];
};
type Props = {
  detail?: ReviewDetail; title: string; loading: boolean; error: string; canReview: boolean;
  offer?: string; badges?: ReactNode; preview?: ReactNode; onRetry: () => void; onClose: () => void;
  onReview: (decision: Decision, note: string) => Promise<void>;
};
const translations: Record<string,string> = {
  ticket:'Vé xem phim',combo:'Combo và F&B',member:'Thành viên',event:'Sự kiện',order:'Toàn đơn',
  product:'Sản phẩm',membership:'Hội viên',all:'Mọi khách hàng',vip:'VIP',new_customer:'Khách mới',
  assigned:'Đã phân công',pending:'Chờ tiếp nhận',accepted:'Đã tiếp nhận',completed:'Hoàn tất',active:'Đang áp dụng',
  paused:'Tạm dừng',expired:'Hết hạn',created:'Tạo hồ sơ',updated:'Chỉnh sửa',submitted:'Gửi duyệt',
  approved:'Phê duyệt',revision_requested:'Yêu cầu chỉnh sửa',withdrawn:'Thu hồi',published:'Phát hành',
  super_admin:'Quản lý tổng',marketing_manager:'Marketing',admin_created:'Quản lý tổng lập kế hoạch',admin_updated:'Quản lý tổng cập nhật',
};
const label = (value: string) => translations[value] ?? (value || '—');
const date = (value?: string | null) => value && !value.startsWith('0000-') ? formatVietnameseDate(value.slice(0,10),'—') : '—';
const time = (value?: string | null) => value && !value.startsWith('0000-') ? `${date(value)} · ${value.slice(11,16)}` : '—';
const money = (value: string) => `${Number(value).toLocaleString('vi-VN')} ₫`;

export default function PromotionReviewDialog({ detail, title, loading, error, canReview, offer, badges, preview, onRetry, onClose, onReview }: Props) { // Hàm xử lý nghiệp vụ: PromotionReviewDialog
  const dialog = useRef<HTMLDialogElement>(null);
  const busy = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "busy" không gây render lại
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện
  const [decision, setDecision] = useState<Decision>();
  const [note, setNote] = useState(''); // State lưu trạng thái "note" hiển thị và cập nhật trên giao diện
  const [saveError, setSaveError] = useState(''); // State lưu trạng thái "saveError" hiển thị và cập nhật trên giao diện
  const [mustReload, setMustReload] = useState(false); // State lưu trạng thái "mustReload" hiển thị và cập nhật trên giao diện
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const element = dialog.current;
    element?.showModal();
    return () => element?.close();
  }, []);
  const issues = detail?.review_issues ?? [];
  const reviewing = canReview && detail?.approval_status === 'pending_approval';
  const canSubmit = reviewing && !mustReload && !!decision && (decision === 'approved' ? !issues.length : !!note.trim());

  async function submit() { // Hàm xử lý nghiệp vụ: submit
    if (!canSubmit || !decision || busy.current) return;
    busy.current = true;
    setSaving(true);
    setSaveError('');
    try { await onReview(decision, note.trim()); }
    catch (reason) {
      setSaveError(reason instanceof Error ? reason.message : 'Không thể lưu quyết định.');
      setMustReload(true);
    } finally { busy.current = false; setSaving(false); }
  }

  return <dialog ref={dialog} className="promo-review-dialog" aria-labelledby="promo-review-title"
    onCancel={event => { event.preventDefault(); if (!busy.current) onClose(); }}>
    <header className="promo-review-head"><ClipboardCheck size={24} /><div>
      <div className="promo-review-code">{detail?.promotion_code ?? 'Hồ sơ khuyến mãi'}</div><h2 id="promo-review-title">{detail?.name ?? title}</h2>
      {badges && <div className="promo-review-badges">{badges}</div>}
    </div><button type="button" className="promo-review-button" aria-label="Đóng hồ sơ" disabled={saving} onClick={onClose}><X size={19} /></button></header>
    <div className="promo-review-body">
      {loading && <p role="status" className="promo-review-empty"><RefreshCw size={18} className="spin" /> Đang tải hồ sơ…</p>}
      {error && <div role="alert" className="promo-review-notice"><span>{error}</span><button type="button" className="promo-review-button" onClick={onRetry}>Thử lại</button></div>}
      {detail && !loading && <>
        {reviewing && issues.length > 0 && <section className="promo-review-notice"><div><h3><AlertTriangle size={17} /> Cần bổ sung trước khi duyệt</h3>
          <ul>{issues.map(issue => <li key={issue}>{issue}</li>)}</ul></div></section>}
        <div className="promo-review-columns">
          <section className="promo-review-card"><h3>Quyền lợi và điều kiện</h3>
            <Facts values={[
              ['Quyền lợi', offer ?? '—'], ['Danh mục', label(detail.category)], ['Đối tượng', label(detail.audience)],
              ['Phạm vi áp dụng', label(detail.application_scope)], ['Hiệu lực', `${date(detail.start_date)} – ${date(detail.end_date)}`],
              ['Hạn mức', Number(detail.usage_limit) ? `${Number(detail.usage_limit).toLocaleString('vi-VN')} lượt` : 'Không giới hạn'],
              ['Đơn tối thiểu', Number(detail.min_order_amount) ? money(detail.min_order_amount) : 'Không đặt ngưỡng'],
              ['Trần giảm mỗi lượt', Number(detail.max_discount) ? money(detail.max_discount) : 'Không đặt trần'],
              ...(detail.gift_product_name ? [['Quà tặng', `${detail.gift_quantity} × ${detail.gift_product_name}${detail.gift_product_sku ? ` · ${detail.gift_product_sku}` : ''}`]] as [string,string][] : []),
              ...(detail.benefit_type === 'buy_x_get_y' ? [['Mua / tặng', `Mua ${detail.buy_quantity}, tặng ${detail.get_quantity}`]] as [string,string][] : []),
            ]} />
          </section>
          <section className="promo-review-card"><h3>Thông tin xử lý</h3>
            <Facts values={[
              ['Người lập', detail.creator_name || '—'], ['Ngày lập',time(detail.created_at)],
              ['Người gửi duyệt',detail.submitted_by || '—'], ['Thời điểm gửi',time(detail.submitted_at)],
              ['Người duyệt',detail.reviewed_by || '—'], ['Thời điểm duyệt',time(detail.reviewed_at)],
              ['Người phát hành',detail.published_by || '—'], ['Thời điểm phát hành',time(detail.published_at)],
              ['Hiển thị nổi bật', Number(detail.is_featured) ? 'Có' : 'Không'],
              ['Voucher liên kết',Number(detail.voucher_id) ? `#${detail.voucher_id} · ${Number(detail.voucher_used_count ?? 0)} lượt đã dùng` : 'Chưa liên kết'],
            ]} />
          </section>
        </div>
        <section className="promo-review-card"><h3>Nội dung dành cho khách hàng</h3>
          <Copy title="Mô tả" value={detail.description} />
          {detail.details && detail.details !== detail.description && <Copy title="Nội dung chi tiết" value={detail.details} />}
          {(detail.benefit_title || detail.benefit_description) && <Copy title={detail.benefit_title || 'Chi tiết quyền lợi'} value={detail.benefit_description} />}
          <Copy title="Điều kiện áp dụng" value={detail.terms_text} />
          {detail.redemption_instructions && <Copy title="Hướng dẫn nhận ưu đãi" value={detail.redemption_instructions} />}
          {preview && <details className="promo-review-preview"><summary>Xem trước trên website</summary>{preview}</details>}
        </section>
        <section className="promo-review-card"><h3>Phối hợp và triển khai</h3>
          {detail.admin_objective && <Copy title="Mục tiêu nội bộ" value={detail.admin_objective} />}
          {detail.coordination_note && <Copy title="Ghi chú phối hợp" value={detail.coordination_note} />}
          <h4>Phân công</h4>
          {detail.assignments.length ? <ul className="promo-review-list">{detail.assignments.map(row => <li key={row.id}><b>{row.recipient_label}{row.theater_name ? ` · ${row.theater_name}` : ''}</b><span>{label(row.status)} · Hạn {date(row.due_date)}</span><p>{row.responsibility}</p></li>)}</ul>
            : <p className="promo-review-muted">Chưa có phân công.</p>}
          <h4>Triển khai tại rạp</h4>
          {detail.deployments.length ? <ul className="promo-review-list">{detail.deployments.map(row => <li key={row.id}><b>{row.theater_name}</b><span>{label(row.status)} · POS {Number(row.pos_enabled) ? 'đã bật' : 'chưa bật'} · {row.redemption_count} lượt</span></li>)}</ul>
            : <p className="promo-review-muted">Chưa có rạp triển khai.</p>}
        </section>
        <details className="promo-review-card promo-review-history" open={detail.history.length > 0}>
          <summary><History size={17} /> Lịch sử xử lý ({detail.history.length})</summary>
          {detail.history.length ? <ul className="promo-review-list">{detail.history.map(row => <li key={row.id}>
            <b>{label(row.action_name)} · {row.actor_name}</b><span>{label(row.actor_role)} · {time(row.created_at)}</span>{row.note && <p>{row.note}</p>}
          </li>)}</ul> : <p className="promo-review-muted">Chưa có lịch sử được ghi nhận.</p>}
          {detail.review_note && <Copy title="Ý kiến phê duyệt gần nhất" value={detail.review_note} />}
        </details>
        {reviewing && <section className="promo-review-card promo-review-decision">
          <h3>Quyết định của Quản lý tổng</h3>
          <div className="promo-review-options" role="group" aria-label="Chọn quyết định">
            <button type="button" className="promo-review-button" disabled={saving || !!issues.length} aria-pressed={decision==='approved'} onClick={() => setDecision('approved')}><Check size={17} />Phê duyệt kế hoạch</button>
            <button type="button" className="promo-review-button" disabled={saving} aria-pressed={decision==='revision_requested'} onClick={() => setDecision('revision_requested')}><Send size={17} />Yêu cầu chỉnh sửa</button>
          </div>
          <label>{decision === 'revision_requested' ? 'Nội dung cần chỉnh sửa (bắt buộc)' : 'Ý kiến phê duyệt'}
            <textarea rows={3} maxLength={1000} disabled={saving} value={note} onChange={event => setNote(event.target.value)} />
            <small>{note.length}/1.000 ký tự</small>
          </label>
          {saveError && <div role="alert" className="promo-review-notice">{saveError}<button type="button" className="promo-review-button" onClick={() => { setSaveError(''); setMustReload(false); onRetry(); }}>Tải lại hồ sơ</button></div>}
        </section>}
      </>}
    </div>
    <footer className="promo-review-footer"><button type="button" className="promo-review-button" disabled={saving} onClick={onClose}>Đóng</button>
      {reviewing && <button type="button" className="promo-review-button primary" disabled={!canSubmit || saving || loading} onClick={() => void submit()}>
        {saving ? 'Đang lưu…' : decision === 'approved' ? 'Xác nhận phê duyệt' : decision === 'revision_requested' ? 'Gửi yêu cầu chỉnh sửa' : 'Chọn quyết định'}
      </button>}
    </footer>
  </dialog>;
}

function Facts({ values }: { values: [string,string][] }) { // Hàm xử lý nghiệp vụ: Facts
  return <dl className="promo-review-facts">{values.map(([key,value]) => <div key={key}><dt>{key}</dt><dd>{value}</dd></div>)}</dl>;
}
function Copy({ title, value }: { title: string; value: string | null }) { // Hàm xử lý nghiệp vụ: Copy
  return <div className="promo-review-copy"><h4>{title}</h4><p className={value?.trim() ? '' : 'promo-review-muted'}>{value?.trim() || 'Chưa được bổ sung.'}</p></div>;
}
