/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/frontend/src/components/CustomerSeatDisplay.tsx
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: seats
 * - Dịch vụ / Thư viện tích hợp: VietQR – SePay
 */
import { useEffect, useMemo, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Armchair, Maximize2, Minimize2, Sparkles } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

export const CUSTOMER_DISPLAY_CHANNEL = 'aurora-pos-customer-display';
export const CUSTOMER_DISPLAY_STORAGE_KEY = 'aurora_pos_customer_display_state';

export type CustomerDisplaySeat = {
  id: number;
  row: string;
  number: number;
  type: string;
  available: boolean;
};

export type CustomerDisplayCheckout = {
  paymentMethod: 'CASH' | 'CARD' | 'TRANSFER';
  movieTitle?: string;
  screenName?: string;
  startsAt?: string;
  seatLabels: string[];
  ticketTotal: number;
  items: Array<{ name: string; quantity: number; subtotal: number }>;
  comboSubtotal: number;
  memberDiscount: number;
  promotionLabel?: string;
  promotionDiscount: number;
  loyaltyDiscount: number;
  total: number;
  memberName?: string;
  memberLevel?: string;
  qr?: {
    vietqr_url: string;
    bank_id: string;
    account_no: string;
    account_name: string;
    txn_ref: string;
    amount: number;
  } | null;
};

export type CustomerDisplayPayload = {
  mode: 'welcome' | 'seats' | 'checkout';
  cinemaName: string;
  counter: string;
  loadingSeats?: boolean;
  showtime?: {
    id: number;
    movie_title: string;
    screen_name: string;
    format: string;
    age_rating: string;
    starts_at: string;
  } | null;
  seatLayout?: {
    columns: number;
    aisle_after?: number;
  };
  seats?: CustomerDisplaySeat[];
  selectedSeats?: number[];
  selectedLabels?: string[];
  ticketTotal?: number;
  checkout?: CustomerDisplayCheckout;
  updatedAt: number;
};

const defaultState: CustomerDisplayPayload = {
  mode: 'welcome',
  cinemaName: 'AURORA CINEMA',
  counter: '',
  updatedAt: Date.now(),
};

function readStoredState(): CustomerDisplayPayload { // Hàm xử lý nghiệp vụ: readStoredState
  try {
    const raw = localStorage.getItem(CUSTOMER_DISPLAY_STORAGE_KEY); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
    if (!raw) return defaultState;
    const parsed = JSON.parse(raw);
    if (parsed && (parsed.mode === 'welcome' || parsed.mode === 'seats' || parsed.mode === 'checkout')) {
      return parsed as CustomerDisplayPayload;
    }
  } catch {
    // ignore storage parse error
  }
  return defaultState;
}

const formatMoney = (value: number) => `${Math.round(value || 0).toLocaleString('vi-VN')} đ`;
const formatTime = (value?: string) => { // Hàm xử lý sự kiện / nghiệp vụ: formatTime
  if (!value) return '';
  try {
    return new Date(value.replace(' ', 'T')).toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' });
  } catch {
    return value;
  }
};

export default function CustomerSeatDisplay() { // Hàm xử lý nghiệp vụ: CustomerSeatDisplay
  const [state, setState] = useState<CustomerDisplayPayload>(() => readStoredState());
  const [isFullscreen, setIsFullscreen] = useState(false); // State lưu trạng thái "isFullscreen" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    document.title = 'Aurora Cinema — Màn hình khách hàng';

    let channel: BroadcastChannel | null = null;
    if (typeof BroadcastChannel !== 'undefined') {
      channel = new BroadcastChannel(CUSTOMER_DISPLAY_CHANNEL);
      channel.onmessage = (event) => {
        const data = event.data as CustomerDisplayPayload | undefined;
        if (data && (data.mode === 'welcome' || data.mode === 'seats' || data.mode === 'checkout')) {
          setState(data);
        }
      };
      // Request latest state from POS window if already open
      channel.postMessage({ type: 'REQUEST_STATE' });
    }

    const onStorage = (event: StorageEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: onStorage
      if (event.key === CUSTOMER_DISPLAY_STORAGE_KEY && event.newValue) {
        try {
          const parsed = JSON.parse(event.newValue) as CustomerDisplayPayload;
          if (parsed && (parsed.mode === 'welcome' || parsed.mode === 'seats' || parsed.mode === 'checkout')) {
            setState(parsed);
          }
        } catch {
          // ignore
        }
      }
    };

    const onFsChange = () => setIsFullscreen(Boolean(document.fullscreenElement));

    window.addEventListener('storage', onStorage);
    document.addEventListener('fullscreenchange', onFsChange);
    return () => {
      window.removeEventListener('storage', onStorage);
      document.removeEventListener('fullscreenchange', onFsChange);
      if (channel) channel.close();
    };
  }, []);

  const toggleFullscreen = () => { // Hàm xử lý sự kiện / nghiệp vụ: toggleFullscreen
    if (!document.fullscreenElement) {
      document.documentElement.requestFullscreen?.().catch(() => {});
    } else {
      document.exitFullscreen?.().catch(() => {});
    }
  };

  const seatRows = useMemo(() => { // Tính toán và ghi nhớ (cache) dữ liệu "seatRows" để tối ưu tốc độ render
    const map = new Map<string, CustomerDisplaySeat[]>();
    (state.seats || []).forEach((seat) => {
      const list = map.get(seat.row) || [];
      list.push(seat);
      map.set(seat.row, list);
    });
    return Array.from(map.entries()).map(([row, list]) => [
      row,
      list.sort((a, b) => a.number - b.number),
    ] as [string, CustomerDisplaySeat[]]);
  }, [state.seats]);

  const selectedSet = useMemo(() => new Set(state.selectedSeats || []), [state.selectedSeats]); // Tính toán và ghi nhớ (cache) dữ liệu "selectedSet" để tối ưu tốc độ render

  if (state.mode === 'checkout' && state.checkout) {
    const c = state.checkout;
    const isTransfer = c.paymentMethod === 'TRANSFER';
    const methodLabel =
      c.paymentMethod === 'TRANSFER'
        ? 'Chuyển khoản VietQR'
        : c.paymentMethod === 'CARD'
          ? 'Thanh toán bằng thẻ'
          : 'Thanh toán tiền mặt tại quầy';

    return (
      <div
        style={{
          minHeight: '100vh',
          width: '100%',
          display: 'flex',
          flexDirection: 'column',
          padding: '24px 32px',
          background:
            'radial-gradient(circle at 18% 18%, rgba(244,192,74,0.14), transparent 42%), radial-gradient(circle at 82% 82%, rgba(37,99,235,0.2), transparent 48%), linear-gradient(135deg, #071222 0%, #0d1b2e 55%, #091527 100%)',
          color: '#ffffff',
          fontFamily: "'Inter', 'Segoe UI', Arial, sans-serif",
          boxSizing: 'border-box',
        }}
      >
        <header
          style={{
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            marginBottom: 24,
            paddingBottom: 16,
            borderBottom: '1px solid rgba(255,255,255,0.1)',
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: 14 }}>
            <div
              style={{
                width: 44,
                height: 44,
                borderRadius: 12,
                background: 'linear-gradient(135deg, #f4c04a, #e5a928)',
                color: '#071222',
                display: 'grid',
                placeItems: 'center',
                boxShadow: '0 8px 22px rgba(244,192,74,0.32)',
              }}
            >
              <Sparkles size={22} />
            </div>
            <div>
              <div style={{ fontSize: 18, fontWeight: 900, letterSpacing: '0.06em', color: '#f4c04a' }}>
                AURORA CINEMA
              </div>
              <div style={{ fontSize: 13, color: '#94a3b8' }}>
                {state.cinemaName} {state.counter ? `· ${state.counter}` : ''}
              </div>
            </div>
          </div>
          <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
            <span
              style={{
                padding: '7px 14px',
                borderRadius: 999,
                background: isTransfer ? 'rgba(34,197,94,0.18)' : 'rgba(244,192,74,0.16)',
                border: `1px solid ${isTransfer ? 'rgba(34,197,94,0.45)' : 'rgba(244,192,74,0.4)'}`,
                color: isTransfer ? '#86efac' : '#fde68a',
                fontSize: 13,
                fontWeight: 700,
              }}
            >
              {methodLabel}
            </span>
            <button
              type="button"
              onClick={toggleFullscreen}
              style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: 6,
                padding: '8px 14px',
                borderRadius: 10,
                border: '1px solid rgba(255,255,255,0.16)',
                background: 'rgba(255,255,255,0.06)',
                color: '#e2e8f0',
                fontSize: 12.5,
                fontWeight: 600,
                cursor: 'pointer',
              }}
            >
              {isFullscreen ? <Minimize2 size={15} /> : <Maximize2 size={15} />}
              {isFullscreen ? 'Thoát toàn màn hình' : 'Toàn màn hình'}
            </button>
          </div>
        </header>

        <main
          style={{
            flex: 1,
            display: 'grid',
            gridTemplateColumns: isTransfer ? 'minmax(0, 1.15fr) minmax(320px, 0.85fr)' : 'minmax(0, 720px)',
            justifyContent: 'center',
            alignItems: 'center',
            gap: 28,
            maxWidth: 1180,
            width: '100%',
            margin: '0 auto',
          }}
        >
          <section
            style={{
              background: 'rgba(15, 29, 49, 0.82)',
              border: '1px solid rgba(255,255,255,0.12)',
              borderRadius: 22,
              padding: '26px 28px',
              boxShadow: '0 24px 60px rgba(0,0,0,0.35)',
            }}
          >
            <div style={{ fontSize: 12, fontWeight: 800, letterSpacing: '0.1em', color: '#f4c04a', textTransform: 'uppercase' }}>
              Chi tiết đơn hàng
            </div>
            <h2 style={{ margin: '6px 0 18px', fontSize: 24, fontWeight: 800, color: '#ffffff' }}>
              Mời quý khách kiểm tra thông tin thanh toán
            </h2>

            {c.movieTitle && c.seatLabels.length > 0 && (
              <div
                style={{
                  padding: '14px 16px',
                  borderRadius: 14,
                  background: 'rgba(255,255,255,0.05)',
                  border: '1px solid rgba(255,255,255,0.08)',
                  marginBottom: 14,
                }}
              >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', gap: 12 }}>
                  <strong style={{ fontSize: 16, color: '#ffffff' }}>{c.movieTitle}</strong>
                  <strong style={{ fontSize: 16, color: '#f4c04a', whiteSpace: 'nowrap' }}>{formatMoney(c.ticketTotal)}</strong>
                </div>
                <div style={{ marginTop: 6, fontSize: 13.5, color: '#cbd5e1' }}>
                  {c.screenName ? `${c.screenName} · ` : ''}
                  {c.startsAt ? `Suất ${formatTime(c.startsAt)} · ` : ''}
                  Ghế: <strong style={{ color: '#ffffff' }}>{c.seatLabels.join(', ')}</strong> ({c.seatLabels.length} vé)
                </div>
              </div>
            )}

            {c.items.length > 0 && (
              <div
                style={{
                  padding: '14px 16px',
                  borderRadius: 14,
                  background: 'rgba(255,255,255,0.05)',
                  border: '1px solid rgba(255,255,255,0.08)',
                  marginBottom: 14,
                  display: 'flex',
                  flexDirection: 'column',
                  gap: 9,
                }}
              >
                <div style={{ fontSize: 12, fontWeight: 700, color: '#94a3b8', textTransform: 'uppercase' }}>
                  Bắp nước & Hàng hóa
                </div>
                {c.items.map((item, idx) => (
                  <div key={`${item.name}-${idx}`} style={{ display: 'flex', justifyContent: 'space-between', gap: 12, fontSize: 14.5 }}>
                    <span style={{ color: '#e2e8f0' }}>
                      {item.name} <strong style={{ color: '#94a3b8' }}>× {item.quantity}</strong>
                    </span>
                    <strong style={{ color: '#ffffff', whiteSpace: 'nowrap' }}>{formatMoney(item.subtotal)}</strong>
                  </div>
                ))}
              </div>
            )}

            <div
              style={{
                borderTop: '1px dashed rgba(255,255,255,0.16)',
                paddingTop: 14,
                display: 'flex',
                flexDirection: 'column',
                gap: 8,
                fontSize: 14.5,
              }}
            >
              {c.memberDiscount > 0 && (
                <div style={{ display: 'flex', justifyContent: 'space-between', color: '#86efac' }}>
                  <span>Ưu đãi thành viên</span>
                  <strong>-{formatMoney(c.memberDiscount)}</strong>
                </div>
              )}
              {c.promotionLabel && (
                <div style={{ display: 'flex', justifyContent: 'space-between', color: '#86efac' }}>
                  <span>CTKM: {c.promotionLabel}</span>
                  <strong>{c.promotionDiscount > 0 ? `-${formatMoney(c.promotionDiscount)}` : 'Đã áp dụng'}</strong>
                </div>
              )}
              {c.loyaltyDiscount > 0 && (
                <div style={{ display: 'flex', justifyContent: 'space-between', color: '#86efac' }}>
                  <span>Quy đổi điểm thưởng</span>
                  <strong>-{formatMoney(c.loyaltyDiscount)}</strong>
                </div>
              )}
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  alignItems: 'baseline',
                  marginTop: 8,
                  paddingTop: 12,
                  borderTop: '1px solid rgba(255,255,255,0.14)',
                }}
              >
                <span style={{ fontSize: 17, fontWeight: 800, color: '#e2e8f0' }}>TỔNG THANH TOÁN</span>
                <strong style={{ fontSize: 32, fontWeight: 900, color: '#f4c04a' }}>{formatMoney(c.total)}</strong>
              </div>
            </div>

            {c.memberName && (
              <div
                style={{
                  marginTop: 14,
                  padding: '10px 14px',
                  borderRadius: 12,
                  background: 'rgba(34,197,94,0.1)',
                  border: '1px solid rgba(34,197,94,0.28)',
                  fontSize: 13,
                  color: '#bbf7d0',
                }}
              >
                Thành viên: <strong>{c.memberName}</strong> {c.memberLevel ? `(${c.memberLevel})` : ''}
              </div>
            )}
          </section>

          {isTransfer && (
            <section
              style={{
                background: '#ffffff',
                color: '#0f172a',
                borderRadius: 22,
                padding: '26px 24px',
                textAlign: 'center',
                boxShadow: '0 24px 60px rgba(0,0,0,0.42)',
                display: 'flex',
                flexDirection: 'column',
                alignItems: 'center',
                gap: 12,
              }}
            >
              <div style={{ fontSize: 12, fontWeight: 800, letterSpacing: '0.08em', color: '#15803d', textTransform: 'uppercase' }}>
                Quét mã thanh toán VietQR
              </div>
              {c.qr?.vietqr_url ? (
                <img
                  src={c.qr.vietqr_url}
                  alt="VietQR"
                  style={{
                    width: 260,
                    height: 260,
                    objectFit: 'contain',
                    borderRadius: 14,
                    border: '1px solid #e2e8f0',
                    padding: 6,
                    background: '#ffffff',
                  }}
                />
              ) : (
                <div
                  style={{
                    width: 240,
                    height: 240,
                    borderRadius: 14,
                    background: '#f1f5f9',
                    display: 'grid',
                    placeItems: 'center',
                    color: '#64748b',
                    fontSize: 13.5,
                    fontWeight: 600,
                  }}
                >
                  Đang tạo mã VietQR…
                </div>
              )}
              <div style={{ fontSize: 13.5, color: '#334155', lineHeight: 1.65 }}>
                <div>
                  Ngân hàng: <strong>{c.qr?.bank_id || 'MB'}</strong> · STK: <strong>{c.qr?.account_no || '0395852972'}</strong>
                </div>
                <div>
                  Chủ TK: <strong>{c.qr?.account_name || 'TONG HIEU KHIEM'}</strong>
                </div>
                <div>
                  Số tiền: <strong style={{ color: '#b45309', fontSize: 16 }}>{formatMoney(c.total)}</strong>
                </div>
                {c.qr?.txn_ref && (
                  <div>
                    Nội dung: <strong style={{ fontFamily: 'monospace', color: '#0d1b2e' }}>{c.qr.txn_ref}</strong>
                  </div>
                )}
              </div>
            </section>
          )}
        </main>
      </div>
    );
  }

  if (state.mode !== 'seats' || !state.showtime) {
    return (
      <div
        style={{
          minHeight: '100vh',
          width: '100%',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          justifyContent: 'center',
          padding: 32,
          position: 'relative',
          overflow: 'hidden',
          background:
            'radial-gradient(circle at 20% 20%, rgba(244,192,74,0.18), transparent 45%), radial-gradient(circle at 80% 80%, rgba(37,99,235,0.22), transparent 50%), linear-gradient(135deg, #071222 0%, #0d1b2e 55%, #091527 100%)',
          color: '#ffffff',
          textAlign: 'center',
          fontFamily: "'Inter', 'Segoe UI', Arial, sans-serif",
          boxSizing: 'border-box',
        }}
      >
        <button
          type="button"
          onClick={toggleFullscreen}
          title={isFullscreen ? 'Thoát toàn màn hình' : 'Toàn màn hình'}
          style={{
            position: 'fixed',
            top: 18,
            right: 18,
            padding: '8px 12px',
            borderRadius: 10,
            border: '1px solid rgba(255,255,255,0.2)',
            background: 'rgba(15,23,42,0.55)',
            color: '#e2e8f0',
            cursor: 'pointer',
            display: 'inline-flex',
            alignItems: 'center',
            gap: 6,
            fontSize: 12,
            fontWeight: 600,
          }}
        >
          {isFullscreen ? <Minimize2 size={15} /> : <Maximize2 size={15} />}
          {isFullscreen ? 'Thu nhỏ' : 'Toàn màn hình'}
        </button>

        <div
          style={{
            width: 84,
            height: 84,
            borderRadius: 24,
            background: 'linear-gradient(135deg, #f4c04a 0%, #eab308 100%)',
            color: '#0d1b2e',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 18px 50px rgba(244,192,74,0.35)',
            marginBottom: 28,
          }}
        >
          <Sparkles size={42} />
        </div>

        <h1
          style={{
            margin: 0,
            fontSize: 'clamp(2.2rem, 5.5vw, 4.6rem)',
            fontWeight: 900,
            letterSpacing: '0.12em',
            lineHeight: 1.15,
            background: 'linear-gradient(90deg, #ffffff 0%, #fde68a 50%, #f4c04a 100%)',
            WebkitBackgroundClip: 'text',
            WebkitTextFillColor: 'transparent',
            textTransform: 'uppercase',
          }}
        >
          WELCOME TO AURORA CINEMA
        </h1>

        <p
          style={{
            marginTop: 18,
            fontSize: 'clamp(1rem, 1.8vw, 1.35rem)',
            color: '#cbd5e1',
            fontWeight: 500,
            letterSpacing: '0.04em',
          }}
        >
          {state.cinemaName || 'AURORA CINEMA'}
          {state.counter ? ` · ${state.counter}` : ''}
        </p>
      </div>
    );
  }

  const columns = Math.max(1, Number(state.seatLayout?.columns || 12));

  return (
    <div
      style={{
        minHeight: '100vh',
        width: '100%',
        display: 'flex',
        flexDirection: 'column',
        background: '#f8fafc',
        color: '#0f172a',
        fontFamily: "'Inter', 'Segoe UI', Arial, sans-serif",
        boxSizing: 'border-box',
      }}
    >
      {/* Top Movie Info Bar */}
      <header
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 16,
          flexWrap: 'wrap',
          padding: '14px 24px',
          background: 'linear-gradient(90deg, #0d1b2e 0%, #162c4a 100%)',
          color: '#ffffff',
          boxShadow: '0 4px 16px rgba(15,23,42,0.12)',
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', gap: 14 }}>
          <div
            style={{
              width: 42,
              height: 42,
              borderRadius: 12,
              background: '#f4c04a',
              color: '#0d1b2e',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              fontWeight: 900,
              fontSize: 20,
              flexShrink: 0,
            }}
          >
            ✦
          </div>
          <div>
            <div style={{ fontSize: 11, fontWeight: 700, letterSpacing: '0.1em', color: '#f4c04a', textTransform: 'uppercase' }}>
              SƠ ĐỒ GHẾ CHỌN VÉ · {state.cinemaName} {state.counter ? `/ ${state.counter}` : ''}
            </div>
            <h1 style={{ margin: '2px 0 0', fontSize: 'clamp(1.1rem, 2vw, 1.55rem)', fontWeight: 800 }}>
              {state.showtime.movie_title}
            </h1>
          </div>
        </div>

        <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
          <span
            style={{
              padding: '6px 14px',
              borderRadius: 999,
              background: 'rgba(255,255,255,0.12)',
              border: '1px solid rgba(255,255,255,0.2)',
              fontSize: 14,
              fontWeight: 700,
            }}
          >
            {formatTime(state.showtime.starts_at)} · {state.showtime.screen_name} · {state.showtime.format}
          </span>
          <button
            type="button"
            onClick={toggleFullscreen}
            style={{
              padding: '7px 12px',
              borderRadius: 10,
              border: '1px solid rgba(255,255,255,0.24)',
              background: 'rgba(255,255,255,0.08)',
              color: '#fff',
              cursor: 'pointer',
              display: 'inline-flex',
              alignItems: 'center',
              gap: 6,
              fontSize: 12,
              fontWeight: 600,
            }}
          >
            {isFullscreen ? <Minimize2 size={15} /> : <Maximize2 size={15} />}
            {isFullscreen ? 'Thu nhỏ' : 'Toàn màn hình'}
          </button>
        </div>
      </header>

      {/* Seat Map Center Stage */}
      <main
        style={{
          flex: 1,
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          justifyContent: 'center',
          padding: '20px 24px',
          overflow: 'auto',
        }}
      >
        {state.loadingSeats ? (
          <div style={{ textAlign: 'center', color: '#475569', fontSize: 16, fontWeight: 600 }}>
            Đang tải sơ đồ ghế suất chiếu mới...
          </div>
        ) : (
          <div className="seat-stage aurora-seat-map" style={{ width: '100%', maxWidth: 1080, margin: '0 auto' }}>
            <div className="aurora-cinema-screen">
              <span>MÀN HÌNH CHIẾU</span>
              <small>Tất cả ghế đều hướng về màn hình</small>
            </div>

            <div className="aurora-seat-rows">
              {seatRows.map(([row, rowSeats]) => {
                const isCoupleRow = rowSeats.every((seat) => seat.type === 'COUPLE');
                const coupleOffset = isCoupleRow ? Math.floor((columns - rowSeats.length * 2) / 2) + 1 : 1;
                const template = `repeat(${columns}, minmax(36px, 1fr))`;
                return (
                  <div className={`aurora-seat-row ${isCoupleRow ? 'couple-row' : ''}`} key={row}>
                    <b className="aurora-row-label">{row}</b>
                    <div className="aurora-seat-row-grid" style={{ gridTemplateColumns: template }}>
                      {rowSeats.map((seat) => {
                        const columnStart = seat.type === 'COUPLE' ? coupleOffset + (seat.number - 1) * 2 : seat.number;
                        const isSelected = selectedSet.has(seat.id);
                        return (
                          <div
                            key={seat.id}
                            style={{
                              gridColumn: `${columnStart} / span ${seat.type === 'COUPLE' ? 2 : 1}`,
                              pointerEvents: 'none',
                            }}
                            className={`aurora-seat aurora-seat-${seat.type.toLowerCase()} ${isSelected ? 'selected' : ''} ${!seat.available ? 'occupied-display' : ''}`}
                            aria-disabled={!seat.available}
                          >
                            <span>{seat.row}{seat.number}</span>
                          </div>
                        );
                      })}
                    </div>
                    <b className="aurora-row-label">{row}</b>
                  </div>
                );
              })}
            </div>

            <div className="aurora-seat-legend">
              <span><i className="standard" />Ghế thường</span>
              <span><i className="vip" />Ghế VIP</span>
              <span><i className="couple" />Ghế đôi</span>
              <span><i className="selected" />Đang chọn</span>
              <span><i className="occupied" />Đã bán</span>
            </div>
          </div>
        )}
      </main>

      {/* Bottom Selected Seats Summary */}
      <footer
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 16,
          flexWrap: 'wrap',
          padding: '14px 28px',
          background: '#ffffff',
          borderTop: '1px solid #e2e8f0',
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
          <Armchair size={22} color="#0d1b2e" />
          <div>
            <div style={{ fontSize: 12, color: '#64748b', fontWeight: 600 }}>
              Ghế Quý khách đang chọn ({(state.selectedLabels || []).length} ghế)
            </div>
            <div style={{ fontSize: 18, fontWeight: 800, color: '#0d1b2e' }}>
              {(state.selectedLabels || []).length > 0 ? (state.selectedLabels || []).join(', ') : 'Mời Quý khách chọn vị trí ghế với nhân viên'}
            </div>
          </div>
        </div>
        <div style={{ textAlign: 'right' }}>
          <div style={{ fontSize: 12, color: '#64748b', fontWeight: 600 }}>Tạm tính tiền vé</div>
          <div style={{ fontSize: 22, fontWeight: 900, color: '#b45309' }}>
            {formatMoney(state.ticketTotal || 0)}
          </div>
        </div>
      </footer>
    </div>
  );
}

