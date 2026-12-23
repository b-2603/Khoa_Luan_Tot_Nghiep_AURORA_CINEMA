/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/MarketingSupportWorkspace.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { FormEvent, useCallback, useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {
  CheckCircle2, Clock3, Headphones, Mail, MessageSquare, Phone, RefreshCw, Search, Send, User, X
} from 'lucide-react';

type SupportTicketRow = {
  id: number;
  ticket_code: string;
  user_id: number | null;
  full_name: string;
  email: string;
  phone: string;
  category_code: string;
  category_name: string;
  subject: string;
  message_text: string;
  reply_text: string | null;
  replied_by: string | null;
  replied_at: string | null;
  status: string;
  priority: string;
  created_at: string;
  updated_at: string;
};

type Summary = {
  total: number;
  new: number;
  in_progress: number;
  replied: number;
  resolved: number;
};

const STATUS_META: Record<string, { label: string; bg: string; color: string; border: string }> = {
  NEW: { label: 'Mới tiếp nhận', bg: '#fef2f2', color: '#dc2626', border: '#fecaca' },
  IN_PROGRESS: { label: 'Đang xử lý', bg: '#fffbeb', color: '#d97706', border: '#fde68a' },
  REPLIED: { label: 'Đã phản hồi', bg: '#eff6ff', color: '#2563eb', border: '#bfdbfe' },
  RESOLVED: { label: 'Đã giải quyết', bg: '#ecfdf5', color: '#059669', border: '#a7f3d0' },
  CLOSED: { label: 'Đã đóng', bg: '#f1f5f9', color: '#475569', border: '#cbd5e1' },
};

function formatDateTime(value?: string | null) { // Hàm xử lý nghiệp vụ: formatDateTime
  if (!value) return '—';
  const d = new Date(value.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return value;
  return d.toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export default function MarketingSupportWorkspace({ // Hàm xử lý nghiệp vụ: MarketingSupportWorkspace
  apiBase,
  notify,
}: {
  apiBase: string;
  notify: (message: string) => void;
}) {
  const [tickets, setTickets] = useState<SupportTicketRow[]>([]); // State lưu trạng thái "tickets" hiển thị và cập nhật trên giao diện
  const [summary, setSummary] = useState<Summary>({ total: 0, new: 0, in_progress: 0, replied: 0, resolved: 0 });
  const [loading, setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [statusFilter, setStatusFilter] = useState('ALL'); // State lưu trạng thái "statusFilter" hiển thị và cập nhật trên giao diện
  const [query, setQuery] = useState(''); // State lưu trạng thái "query" hiển thị và cập nhật trên giao diện
  const [activeTicket, setActiveTicket] = useState<SupportTicketRow | null>(null);
  const [replyText, setReplyText] = useState(''); // State lưu trạng thái "replyText" hiển thị và cập nhật trên giao diện
  const [nextStatus, setNextStatus] = useState('REPLIED'); // State lưu trạng thái "nextStatus" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện

  const load = useCallback(async () => { // Khai báo hàm xử lý "load" có cache tham chiếu
    setLoading(true);
    try {
      const params = new URLSearchParams();
      params.set('action', 'marketing-support-tickets');
      if (statusFilter !== 'ALL') params.set('status', statusFilter);
      if (query.trim()) params.set('q', query.trim());
      const res = await fetch(`${apiBase}?${params.toString()}&_=${Date.now()}`, {
        credentials: 'include',
        cache: 'no-store',
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        throw new Error(json.message || 'Không thể tải danh sách yêu cầu hỗ trợ khách hàng.');
      }
      setTickets(Array.isArray(json.data) ? json.data : []);
      if (json.summary) setSummary(json.summary);
    } catch (err) {
      notify(err instanceof Error ? err.message : 'Không thể tải danh sách hỗ trợ khách hàng.');
    } finally {
      setLoading(false);
    }
  }, [apiBase, statusFilter, query, notify]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const timer = setTimeout(() => void load(), query ? 250 : 0);
    return () => clearTimeout(timer);
  }, [load, query]);

  function openTicket(row: SupportTicketRow) { // Hàm xử lý nghiệp vụ: openTicket
    setActiveTicket(row);
    setReplyText(row.reply_text || '');
    setNextStatus(row.status === 'NEW' || row.status === 'IN_PROGRESS' ? 'REPLIED' : row.status);
  }

  async function submitReply(e: FormEvent) { // Hàm xử lý nghiệp vụ: submitReply
    e.preventDefault();
    if (!activeTicket) return;
    if (!replyText.trim() && (nextStatus === 'REPLIED' || nextStatus === 'RESOLVED')) {
      notify('Vui lòng nhập nội dung phản hồi gửi khách hàng.');
      return;
    }
    setSaving(true);
    try {
      const res = await fetch(`${apiBase}?action=marketing-support-tickets`, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          id: activeTicket.id,
          reply_text: replyText.trim(),
          status: nextStatus,
        }),
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        throw new Error(json.message || 'Không thể gửi phản hồi hỗ trợ.');
      }
      notify(json.message || 'Đã gửi phản hồi đến khách hàng.');
      setActiveTicket(null);
      void load();
    } catch (err) {
      notify(err instanceof Error ? err.message : 'Không thể gửi phản hồi hỗ trợ.');
    } finally {
      setSaving(false);
    }
  }

  const filterTabs: Array<[string, string, number]> = [
    ['ALL', 'Tất cả', summary.total],
    ['NEW', 'Mới tiếp nhận', summary.new],
    ['IN_PROGRESS', 'Đang xử lý', summary.in_progress],
    ['REPLIED', 'Đã phản hồi', summary.replied],
    ['RESOLVED', 'Đã giải quyết', summary.resolved],
  ];

  return (
    <div className="mkt-page">
      <section className="mkt-stat-grid">
        <article>
          <i><Headphones size={21} /></i>
          <div>
            <small>Tổng yêu cầu hỗ trợ</small>
            <b>{summary.total}</b>
            <span>Từ cổng Customer Website / App</span>
          </div>
        </article>
        <article>
          <i><MessageSquare size={21} /></i>
          <div>
            <small>Chờ Marketing tiếp nhận</small>
            <b style={{ color: summary.new > 0 ? '#dc2626' : undefined }}>{summary.new}</b>
            <span>Cần phản hồi sớm</span>
          </div>
        </article>
        <article>
          <i><Clock3 size={21} /></i>
          <div>
            <small>Đang xử lý</small>
            <b>{summary.in_progress}</b>
            <span>Đang kiểm tra thông tin</span>
          </div>
        </article>
        <article>
          <i><CheckCircle2 size={21} /></i>
          <div>
            <small>Đã phản hồi / Hoàn tất</small>
            <b style={{ color: '#059669' }}>{summary.replied + summary.resolved}</b>
            <span>Khách hàng xem trực tiếp trên web</span>
          </div>
        </article>
      </section>

      <section className="mkt-toolbar" style={{ flexWrap: 'wrap', gap: 10 }}>
        <label style={{ flex: '1 1 240px' }}>
          <Search size={17} />
          <input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Tìm theo mã yêu cầu, tên khách, email, SĐT hoặc tiêu đề…"
          />
        </label>
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          {filterTabs.map(([code, label, count]) => (
            <button
              key={code}
              type="button"
              onClick={() => setStatusFilter(code)}
              style={{
                padding: '7px 12px',
                borderRadius: 9,
                border: statusFilter === code ? '1px solid #0d1b2e' : '1px solid #dbe3ec',
                background: statusFilter === code ? '#0d1b2e' : '#fff',
                color: statusFilter === code ? '#f4c04a' : '#475569',
                fontWeight: 700,
                fontSize: 12,
                cursor: 'pointer',
              }}
            >
              {label} ({count})
            </button>
          ))}
        </div>
        <button type="button" onClick={() => void load()}>
          <RefreshCw size={16} />
          Làm mới
        </button>
      </section>

      <section className="mkt-panel mkt-resource-panel">
        {loading ? (
          <div className="mkt-loading">
            <RefreshCw className="spin" />
            Đang tải yêu cầu hỗ trợ khách hàng…
          </div>
        ) : tickets.length ? (
          <div className="mkt-table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Mã yêu cầu</th>
                  <th>Khách hàng</th>
                  <th>Nhóm & Tiêu đề</th>
                  <th>Thời gian gửi</th>
                  <th>Trạng thái</th>
                  <th>Thao tác</th>
                </tr>
              </thead>
              <tbody>
                {tickets.map((row) => {
                  const meta = STATUS_META[row.status] || STATUS_META.NEW;
                  return (
                    <tr key={row.id}>
                      <td>
                        <code>{row.ticket_code}</code>
                      </td>
                      <td>
                        <b>{row.full_name}</b>
                        <small>{row.email}{row.phone ? ` · ${row.phone}` : ''}</small>
                      </td>
                      <td>
                        <small style={{ color: '#b45309', fontWeight: 700 }}>{row.category_name}</small>
                        <b>{row.subject}</b>
                        <small style={{ display: 'block', maxWidth: 340, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                          {row.message_text}
                        </small>
                        {row.reply_text && (
                          <small style={{ color: '#059669', fontWeight: 600 }}>
                            ✓ Đã phản hồi bởi {row.replied_by || 'Marketing'}
                          </small>
                        )}
                      </td>
                      <td>
                        {formatDateTime(row.created_at)}
                        {row.replied_at && <small>Phản hồi: {formatDateTime(row.replied_at)}</small>}
                      </td>
                      <td>
                        <span
                          style={{
                            display: 'inline-flex',
                            padding: '4px 10px',
                            borderRadius: 99,
                            fontSize: 11.5,
                            fontWeight: 700,
                            background: meta.bg,
                            color: meta.color,
                            border: `1px solid ${meta.border}`,
                            whiteSpace: 'nowrap',
                          }}
                        >
                          {meta.label}
                        </span>
                      </td>
                      <td>
                        <button
                          type="button"
                          onClick={() => openTicket(row)}
                          style={{
                            display: 'inline-flex',
                            alignItems: 'center',
                            gap: 6,
                            padding: '7px 12px',
                            borderRadius: 8,
                            border: 0,
                            background: row.reply_text ? '#eef2f6' : '#0d1b2e',
                            color: row.reply_text ? '#0d1b2e' : '#f4c04a',
                            fontWeight: 700,
                            fontSize: 12,
                            cursor: 'pointer',
                            whiteSpace: 'nowrap',
                          }}
                        >
                          <Send size={13} />
                          {row.reply_text ? 'Xem / Sửa' : 'Phản hồi'}
                        </button>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        ) : (
          <div className="mkt-empty">
            <Headphones />
            <b>Chưa có yêu cầu hỗ trợ nào</b>
            <span>Khi khách hàng gửi yêu cầu từ mục Hỗ trợ trên website/app, yêu cầu sẽ tự động xuất hiện tại đây để bộ phận Marketing phản hồi.</span>
          </div>
        )}
      </section>

      {activeTicket && (
        <div
          className="mkt-modal-backdrop"
          onMouseDown={(e) => {
            if (e.currentTarget === e.target && !saving) setActiveTicket(null);
          }}
        >
          <form className="mkt-modal" onSubmit={submitReply} style={{ maxWidth: 680 }}>
            <header>
              <div>
                <span>PHẢN HỒI HỖ TRỢ KHÁCH HÀNG · {activeTicket.ticket_code}</span>
                <h3>{activeTicket.subject}</h3>
              </div>
              <button type="button" onClick={() => !saving && setActiveTicket(null)}>
                <X />
              </button>
            </header>

            <div style={{ padding: '16px 22px', display: 'grid', gap: 14 }}>
              <div
                style={{
                  display: 'grid',
                  gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))',
                  gap: 10,
                  padding: 12,
                  borderRadius: 12,
                  background: '#f8fafc',
                  border: '1px solid #e2e8f0',
                  fontSize: 12.5,
                }}
              >
                <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                  <User size={14} color="#64748b" />
                  <strong>{activeTicket.full_name}</strong>
                </div>
                <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                  <Mail size={14} color="#64748b" />
                  <span>{activeTicket.email}</span>
                </div>
                {activeTicket.phone && (
                  <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                    <Phone size={14} color="#64748b" />
                    <span>{activeTicket.phone}</span>
                  </div>
                )}
                <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                  <Clock3 size={14} color="#64748b" />
                  <span>{formatDateTime(activeTicket.created_at)}</span>
                </div>
              </div>

              <div
                style={{
                  padding: '12px 14px',
                  borderRadius: 12,
                  background: '#fffaf0',
                  border: '1px solid #fde68a',
                }}
              >
                <div style={{ fontSize: 11, fontWeight: 800, color: '#92400e', marginBottom: 6, textTransform: 'uppercase' }}>
                  Nội dung khách hàng gửi ({activeTicket.category_name})
                </div>
                <p style={{ margin: 0, fontSize: 13.5, lineHeight: 1.6, color: '#0d1b2e', whiteSpace: 'pre-wrap' }}>
                  {activeTicket.message_text}
                </p>
              </div>

              <label style={{ display: 'grid', gap: 6 }}>
                <span style={{ fontSize: 12, fontWeight: 700, color: '#334155' }}>Trạng thái xử lý</span>
                <select
                  value={nextStatus}
                  onChange={(e) => setNextStatus(e.target.value)}
                  style={{ height: 38, borderRadius: 9, border: '1px solid #cbd5e1', padding: '0 10px', fontSize: 13 }}
                >
                  <option value="IN_PROGRESS">Đang xử lý</option>
                  <option value="REPLIED">Đã phản hồi khách hàng</option>
                  <option value="RESOLVED">Đã giải quyết xong</option>
                  <option value="CLOSED">Đóng yêu cầu</option>
                </select>
              </label>

              <label style={{ display: 'grid', gap: 6 }}>
                <span style={{ fontSize: 12, fontWeight: 700, color: '#334155' }}>Nội dung phản hồi từ Bộ phận Marketing</span>
                <textarea
                  rows={5}
                  required={nextStatus === 'REPLIED' || nextStatus === 'RESOLVED'}
                  value={replyText}
                  onChange={(e) => setReplyText(e.target.value)}
                  placeholder="Nhập câu trả lời chi tiết gửi đến khách hàng (sẽ hiển thị ngay tại mục Theo dõi hỗ trợ của khách hàng)…"
                  style={{
                    borderRadius: 10,
                    border: '1px solid #cbd5e1',
                    padding: '10px 12px',
                    fontSize: 13.5,
                    lineHeight: 1.55,
                    resize: 'vertical',
                  }}
                />
              </label>
            </div>

            <footer>
              <button type="button" onClick={() => !saving && setActiveTicket(null)} disabled={saving}>
                Đóng
              </button>
              <button type="submit" className="primary" disabled={saving}>
                <Send size={15} />
                {saving ? 'Đang gửi…' : 'Gửi phản hồi cho khách hàng'}
              </button>
            </footer>
          </form>
        </div>
      )}
    </div>
  );
}

