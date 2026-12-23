/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/BookingPage.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: bookings, showtimes, cinemas, seats, promotions, products
 * - Dịch vụ / Thư viện tích hợp: VietQR – SePay, Cổng thanh toán VNPAY (HMAC)
 */
/**
 * BookingPage.tsx – Trang đặt vé hoàn chỉnh (không phải modal)
 * Aurora Cinema Customer Frontend
 *
 * Luồng 4 bước:
 *   1. Chọn suất chiếu (ngày + rạp + giờ chiếu)
 *   2. Chọn ghế (sơ đồ phòng chiếu)
 *   3. Thanh toán (voucher + phương thức thanh toán)
 *   4. Thành công (ticket card + QR code)
 */

import {
  AlertCircle, ArrowLeft, Calendar, Check, ChevronLeft, ChevronRight,
  Clock, CreditCard, Film, Gift, Info, MapPin, QrCode,
  RefreshCw, ShieldCheck, Smartphone, Sparkles, Tag, Ticket, User, X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import AutoPaymentTicketStep, { type ActiveOnlinePayment } from './AutoPaymentTicketStep'; // Nạp module/thành phần từ ./AutoPaymentTicketStep
import { CUSTOMER_API_URL } from '../../lib/apiConfig'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP

const API = CUSTOMER_API_URL;
const HOLD_SECONDS = 600; // 10 phút giữ ghế

/* ─────────────────────────────── Types ─────────────────────────────── */
type Lang = 'vi' | 'en';
type Step = 1 | 2 | 3 | 4;
type Seat = { id: number; seat_row: string; seat_number: number; seat_type: 'STANDARD' | 'VIP' | 'COUPLE' | 'DOUBLE'; price?: number; is_available: number; held_by_you?: number };
type SeatLayout = { version:number; columns:number; aisle_after:number; rows:Array<{row:string;seat_count:number;seat_type:string}> };
type Showtime = {
  id: number; screen_id: number; screen_name: string; total_seats: number; seats_left: number;
  theater_id: number; theater_name: string; theater_address: string; city: string;
  starts_at: string; ends_at: string; ticket_price: number; status: string; show_date: string;
};
type PayMethod = 'vietqr' | 'qr_vnpay' | 'momo';
type Combo = { id: string; name: string; price: number; description: string; imageUrl?: string };
type VoucherSuggestion = { id: number; code: string; name: string; discountType?: string; discountValue?: number };

type Props = {
  movie: any;
  showtime?: any;      // nếu truyền vào sẵn → bỏ qua bước 1
  aiPrefill?: {
    seatLabels?: string[];
    combos?: Array<{ id: string; name: string; price: number; quantity: number }>;
    comboId?: string;
    comboName?: string;
    comboQty?: number;
    autoProceedToPayment?: boolean;
  };
  theater?: string;
  user: any;
  language: Lang;
  onClose: () => void;
  onRequireLogin: () => void;
};

/* ─────────────────────────────── Helpers ─────────────────────────────── */
function t(vi: string, en: string, lang: Lang) { return lang === 'en' ? en : vi; }

function fmtTime(dt: string) { // Hàm xử lý nghiệp vụ: fmtTime
  try { return new Date(dt.replace(' ', 'T')).toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' }); }
  catch { return dt.slice(11, 16); }
}
function fmtDateFull(dt: string, lang: Lang) { // Hàm xử lý nghiệp vụ: fmtDateFull
  try {
    const d = new Date(dt.replace(' ', 'T'));
    return d.toLocaleString(lang === 'vi' ? 'vi-VN' : 'en-GB', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  } catch { return dt; }
}
function fmtMoney(n: number) { return Number(n || 0).toLocaleString('vi-VN') + 'đ'; }
function fmtTimer(s: number) { return `${String(Math.floor(s / 60)).padStart(2,'0')}:${String(s % 60).padStart(2,'0')}`; }
function ratingColor(r: string) { // Hàm xử lý nghiệp vụ: ratingColor
  const m: Record<string,string> = { P:'#16a34a', K:'#d97706', T13:'#ea580c', T16:'#dc2626', T18:'#7f1d1d' };
  return m[r] || '#64748b';
}
function getSeatPrice(seat: Seat, basePrice: number): number { // Hàm xử lý nghiệp vụ: getSeatPrice
  if (seat.price !== undefined && Number.isFinite(Number(seat.price))) return Number(seat.price);
  return Number(basePrice || 0);
}
/* ─────────────────────────────── Sub-Components ─────────────────────────────── */

/** Progress bar bước */
function StepBar({ step, lang, onGoStep }: { step: Step; lang: Lang; onGoStep?: (s: Step) => void }) { // Hàm xử lý nghiệp vụ: StepBar
  const steps = [
    { n: 1 as Step, label: t('Suất chiếu', 'Showtime', lang) },
    { n: 2 as Step, label: t('Chọn ghế', 'Seats', lang) },
    { n: 3 as Step, label: t('Thanh toán', 'Payment', lang) },
    { n: 4 as Step, label: t('Hoàn tất', 'Done', lang) },
  ];

  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 0, padding: '4px 8px' }}>
      {steps.map(({ n, label }, i) => {
        const done = step > n;
        const active = step === n;
        const clickable = done && onGoStep;

        return (
          <div key={n} style={{ display: 'flex', alignItems: 'center', flex: i < 3 ? 1 : 0 }}>
            <div
              onClick={() => clickable && onGoStep(n)}
              title={clickable ? t(`Nhấp để quay lại: ${label}`, `Click to return to: ${label}`, lang) : undefined}
              style={{
                display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 6,
                cursor: clickable ? 'pointer' : 'default',
                userSelect: 'none',
                position: 'relative',
              }}
            >
              <div style={{
                width: 34, height: 34, borderRadius: '50%',
                background: done
                  ? 'linear-gradient(135deg, #16a34a, #22c55e)'
                  : active
                  ? 'linear-gradient(135deg, #0d1b2e, #0d1b2e)'
                  : '#f8fafc',
                color: done || active ? '#ffffff' : '#94a3b8',
                display: 'flex', alignItems: 'center', justifyContent: 'center',
                fontSize: 13, fontWeight: 800,
                border: active
                  ? '2px solid #f4c04a'
                  : done
                  ? '2px solid #22c55e'
                  : '1.5px solid #cbd5e1',
                boxShadow: active
                  ? '0 0 0 4px rgba(244,192,74,0.25), 0 4px 14px rgba(13,27,46,0.25)'
                  : done
                  ? '0 2px 8px rgba(34,197,94,0.25)'
                  : 'none',
                transition: 'all 0.25s cubic-bezier(0.16, 1, 0.3, 1)',
                transform: active ? 'scale(1.06)' : 'scale(1)',
              }}>
                {done ? <Check size={16} strokeWidth={3} /> : n}
              </div>
              <span style={{
                fontSize: 11.5,
                fontWeight: active ? 800 : done ? 700 : 500,
                color: active ? '#0d1b2e' : done ? '#15803d' : '#94a3b8',
                whiteSpace: 'nowrap',
                transition: 'color 0.2s',
                display: 'flex', alignItems: 'center', gap: 3
              }}>
                {label}
                {clickable && <span style={{ fontSize: 9, opacity: 0.6 }}>↩</span>}
              </span>
            </div>
            {i < 3 && (
              <div style={{
                flex: 1, height: 3,
                background: done
                  ? 'linear-gradient(90deg, #22c55e, #16a34a)'
                  : '#e2e8f0',
                margin: '0 10px', marginBottom: 22,
                borderRadius: 99,
                transition: 'background 0.3s ease',
              }} />
            )}
          </div>
        );
      })}
    </div>
  );
}

/** Panel thông tin bên phải */
function SummaryPanel({ // Hàm xử lý nghiệp vụ: SummaryPanel
  movie, showtime, theater, selectedSeats, seatPricing,
  discount, comboItems, comboTotal, totalAfterDiscount, timeLeft, step, lang, onContinue, continueLabel, continueDisabled,
}: {
  movie: any; showtime: any; theater: string; selectedSeats: Seat[];
  seatPricing: Record<string, number>; discount: number; comboItems: { combo: Combo; quantity: number }[]; comboTotal: number; totalAfterDiscount: number;
  timeLeft: number; step: Step; lang: Lang;
  onContinue: () => void; continueLabel: string; continueDisabled: boolean;
}) {
  const ticketPrice = Number(showtime?.ticket_price || 0);
  const subtotal = selectedSeats.reduce((s, seat) => s + getSeatPrice(seat, ticketPrice), 0);
  const isDanger = timeLeft < 60;
  const isWarn = timeLeft < 180 && !isDanger;

  return (
    <aside className="booking-summary-panel" style={{
      width: 320, flexShrink: 0,
      background: '#ffffff',
      borderLeft: '1px solid #e2e8f0',
      display: 'flex', flexDirection: 'column',
      position: 'relative',
      height: '100%', minHeight: 0,
      overflowY: 'auto', overscrollBehavior: 'contain',
      boxShadow: '-4px 0 20px rgba(13,27,46,0.03)',
      zIndex: 10,
    }}>
      {/* Poster header */}
      <div style={{ position: 'relative', background: '#0d1b2e', minHeight: 140, flexShrink: 0 }}>
        {movie.poster || movie.posterUrl ? (
          <img
            src={movie.poster || movie.posterUrl}
            alt={movie.title}
            style={{ width: '100%', height: 140, objectFit: 'cover', opacity: 0.55 }}
            onError={e => { (e.target as HTMLImageElement).style.display = 'none'; }}
          />
        ) : (
          <div style={{ width: '100%', height: 140, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
            <Film size={44} color="#475569" />
          </div>
        )}
        <div style={{ position: 'absolute', inset: 0, background: 'linear-gradient(to bottom, rgba(13,27,46,0.2) 0%, rgba(13,27,46,0.95) 100%)' }} />

        <div style={{ position: 'absolute', bottom: 12, left: 16, right: 16 }}>
          <div style={{ fontSize: 10, color: '#f4c04a', fontWeight: 800, textTransform: 'uppercase', letterSpacing: 1, marginBottom: 2, display: 'flex', alignItems: 'center', gap: 4 }}>
            <Sparkles size={11} /> AURORA CINEMA
          </div>
          <div style={{ fontSize: 15, fontWeight: 900, color: '#ffffff', lineHeight: 1.3, marginBottom: 6 }}>
            {movie.title}
          </div>
          <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
            {(movie.format || 'Dolby Atmos 4K') && (
              <span style={{ fontSize: 10, fontWeight: 700, background: 'rgba(255,255,255,0.18)', color: '#dce8f5', padding: '2px 8px', borderRadius: 4, backdropFilter: 'blur(4px)' }}>
                {movie.format || 'Dolby Atmos 4K'}
              </span>
            )}
            {(movie.ageRating || movie.rating) && (
              <span style={{ fontSize: 10, fontWeight: 800, background: ratingColor(movie.ageRating || movie.rating), color: '#ffffff', padding: '2px 8px', borderRadius: 4 }}>
                {movie.ageRating || movie.rating}
              </span>
            )}
            {(movie.duration || movie.durationMinutes) && (
              <span style={{ fontSize: 10, color: '#cbd5e1', fontWeight: 600 }}>
                {movie.duration || movie.durationMinutes} {t('phút', 'min', lang)}
              </span>
            )}
          </div>
        </div>
      </div>

      <div style={{ flex: 1, padding: '16px 18px', display: 'flex', flexDirection: 'column', gap: 14 }}>
        {/* Timer (bước 2 & 3) */}
        {step >= 2 && step < 4 && (
          <div
            className={isDanger ? 'timer-warning' : undefined}
            style={{
              background: isDanger
                ? 'linear-gradient(135deg, #fef2f2, #fee2e2)'
                : isWarn
                ? 'linear-gradient(135deg, #fffbeb, #fef3c7)'
                : 'linear-gradient(135deg, #f8fafc, #f1f5f9)',
              borderRadius: 12,
              padding: '12px 14px',
              border: `1.5px solid ${isDanger ? '#f87171' : isWarn ? '#fcd34d' : '#e2e8f0'}`,
              boxShadow: isDanger ? '0 4px 14px rgba(239, 68, 68, 0.18)' : '0 1px 3px rgba(0,0,0,0.04)',
              transition: 'all 0.3s ease',
            }}
          >
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                <Clock size={14} color={isDanger ? '#dc2626' : isWarn ? '#d97706' : '#0d1b2e'} />
                <span style={{ fontSize: 11, color: isDanger ? '#b91c1c' : '#475569', fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.3 }}>
                  {t('Thời gian giữ ghế', 'Hold time remaining', lang)}
                </span>
              </div>
              <span style={{
                fontSize: 20, fontWeight: 900,
                color: isDanger ? '#dc2626' : isWarn ? '#b45309' : '#0d1b2e',
                fontVariantNumeric: 'tabular-nums',
                letterSpacing: 0.5,
              }}>
                {fmtTimer(timeLeft)}
              </span>
            </div>
            <div style={{ height: 6, background: 'rgba(0,0,0,0.06)', borderRadius: 99, overflow: 'hidden' }}>
              <div style={{
                height: '100%', borderRadius: 99,
                transition: 'width 1s linear, background 0.5s',
                width: `${Math.max(0, Math.min(100, (timeLeft / HOLD_SECONDS) * 100))}%`,
                background: isDanger
                  ? 'linear-gradient(90deg, #ef4444, #dc2626)'
                  : isWarn
                  ? 'linear-gradient(90deg, #f59e0b, #d97706)'
                  : 'linear-gradient(90deg, #22c55e, #16a34a)',
              }} />
            </div>
            {isDanger && (
              <div style={{ marginTop: 6, fontSize: 10.5, color: '#dc2626', fontWeight: 700, textAlign: 'center' }}>
                ⚠️ {t('Ghế sắp được giải phóng, vui lòng hoàn tất!', 'Seats about to release, please complete!', lang)}
              </div>
            )}
          </div>
        )}

        {/* Showtime info */}
        {showtime && (
          <div style={{ background: '#f8fafc', borderRadius: 12, padding: '12px 14px', border: '1px solid #e2e8f0', display: 'flex', flexDirection: 'column', gap: 8 }}>
            {[
              { icon: <MapPin size={13} color="#f4c04a" />, val: theater || showtime.theater_name, bold: true },
              { icon: <Film size={13} color="#f4c04a" />, val: showtime.screen_name, bold: false },
              { icon: <Calendar size={13} color="#f4c04a" />, val: fmtDateFull(showtime.starts_at, lang), bold: false },
              { icon: <Clock size={13} color="#f4c04a" />, val: `${fmtTime(showtime.starts_at)} – ${fmtTime(showtime.ends_at || showtime.starts_at)}`, bold: false },
            ].map((r, i) => (
              <div key={i} style={{ display: 'flex', alignItems: 'flex-start', gap: 9, fontSize: 12, color: '#0d1b2e' }}>
                <span style={{ flexShrink: 0, marginTop: 1 }}>{r.icon}</span>
                <span style={{ lineHeight: 1.35, fontWeight: r.bold ? 700 : 500 }}>{r.val}</span>
              </div>
            ))}
          </div>
        )}

        {/* Ghế đã chọn */}
        {selectedSeats.length > 0 && (
          <div style={{ background: '#f8fafc', borderRadius: 12, padding: '12px 14px', border: '1px solid #e2e8f0' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 }}>
              <span style={{ fontSize: 11, color: '#64748b', fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.5 }}>
                {t('Ghế đã chọn', 'Selected seats', lang)}
              </span>
              <span style={{
                background: '#0d1b2e', color: '#f4c04a',
                padding: '1px 7px', borderRadius: 99,
                fontSize: 10.5, fontWeight: 800
              }}>
                {selectedSeats.length} {t('ghế', 'seats', lang)}
              </span>
            </div>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 5 }}>
              {selectedSeats.map(seat => {
                const isCpl = seat.seat_type === 'COUPLE' || seat.seat_type === 'DOUBLE';
                const isVip = seat.seat_type === 'VIP';
                return (
                  <span key={seat.id} style={{
                    display: 'inline-flex', alignItems: 'center', gap: 4,
                    padding: '3px 8px', borderRadius: 6, fontSize: 11, fontWeight: 800,
                    background: isVip ? '#fef3c7' : isCpl ? '#fce7f3' : '#e0e7ff',
                    color: isVip ? '#92400e' : isCpl ? '#9d174d' : '#3730a3',
                    border: `1px solid ${isVip ? '#f59e0b' : isCpl ? '#f472b6' : '#818cf8'}`,
                  }}>
                    {seat.seat_row}{seat.seat_number}
                    <small style={{ fontSize: 8.5, opacity: 0.85, fontWeight: 700 }}>
                      {isVip ? 'VIP' : isCpl ? 'ĐÔI' : 'STD'}
                    </small>
                  </span>
                );
              })}
            </div>
          </div>
        )}

        {/* Bảng giá chi tiết */}
        {showtime && selectedSeats.length > 0 && (
          <div style={{ background: '#ffffff', borderRadius: 12, padding: '14px', border: '1px solid #e2e8f0', display: 'flex', flexDirection: 'column', gap: 8 }}>
            <div style={{ fontSize: 11, color: '#64748b', fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.5 }}>
              {t('Bảng giá chi tiết', 'Pricing breakdown', lang)}
            </div>
            {selectedSeats.map(seat => {
              const price = getSeatPrice(seat, ticketPrice);
              const isCpl = seat.seat_type === 'COUPLE' || seat.seat_type === 'DOUBLE';
              const isVip = seat.seat_type === 'VIP';
              const typeLabel = isVip ? 'VIP' : isCpl ? t('Đôi', 'Couple', lang) : t('Thường', 'Std', lang);
              return (
                <div key={seat.id} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12 }}>
                  <span style={{ color: '#475569' }}>
                    {t('Vé', 'Ticket', lang)} {seat.seat_row}{seat.seat_number} ({typeLabel})
                  </span>
                  <span style={{ fontWeight: 600, color: '#0d1b2e' }}>{fmtMoney(price)}</span>
                </div>
              );
            })}
            {comboItems.map(({ combo, quantity }) => (
              <div key={combo.id} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12 }}>
                <span style={{ color: '#475569' }}>{combo.name} × {quantity}</span>
                <span style={{ fontWeight: 600, color: '#0d1b2e' }}>{fmtMoney(combo.price * quantity)}</span>
              </div>
            ))}

            <div style={{ height: 1, background: '#e2e8f0', margin: '4px 0' }} />

            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12 }}>
              <span style={{ color: '#64748b' }}>{t('Tạm tính', 'Subtotal', lang)}</span>
              <span style={{ fontWeight: 600, color: '#0d1b2e' }}>{fmtMoney(subtotal)}</span>
            </div>
            {comboTotal > 0 && (
              <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12 }}>
                <span style={{ color: '#64748b' }}>{t('Combo bắp nước', 'Food & drinks', lang)}</span>
                <span style={{ fontWeight: 600, color: '#0d1b2e' }}>{fmtMoney(comboTotal)}</span>
              </div>
            )}
            {discount > 0 && (
              <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 12 }}>
                <span style={{ color: '#16a34a', fontWeight: 600 }}>🏷 {t('Giảm giá voucher', 'Voucher discount', lang)}</span>
                <span style={{ fontWeight: 700, color: '#16a34a' }}>-{fmtMoney(discount)}</span>
              </div>
            )}

            <div style={{
              display: 'flex', justifyContent: 'space-between',
              fontSize: 16, fontWeight: 900,
              color: '#0d1b2e',
              marginTop: 4,
              paddingTop: 8,
              borderTop: '2px dashed #e2e8f0'
            }}>
              <span>{t('Tổng cộng', 'Total', lang)}</span>
              <span style={{ color: '#b45309', fontSize: 18 }}>{fmtMoney(totalAfterDiscount)}</span>
            </div>
          </div>
        )}

        {/* Giá đặt nếu chưa chọn ghế */}
        {showtime && selectedSeats.length === 0 && (
          <div style={{ background: '#fffbeb', borderRadius: 12, padding: '12px 14px', border: '1px solid #fde68a', fontSize: 12 }}>
            <div style={{ color: '#92400e', fontWeight: 700, marginBottom: 8, display: 'flex', alignItems: 'center', gap: 5 }}>
              <Info size={14} color="#d97706" /> {t('Bảng giá vé tham khảo', 'Reference ticket prices', lang)}
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
              <span style={{ color: '#64748b' }}>{t('Ghế thường', 'Standard', lang)}</span>
                <strong>{fmtMoney(Number(seatPricing.STANDARD ?? ticketPrice))}</strong>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span style={{ color: '#64748b' }}>Ghế VIP</span>
                <strong style={{ color: '#92400e' }}>{fmtMoney(Number(seatPricing.VIP ?? ticketPrice))}</strong>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <span style={{ color: '#64748b' }}>{t('Ghế đôi (Couple)', 'Couple seat', lang)}</span>
                <strong style={{ color: '#9d174d' }}>{fmtMoney(Number(seatPricing.COUPLE ?? ticketPrice))}</strong>
            </div>
          </div>
        )}

        {/* CTA */}
        {step < 4 && (
          <div style={{ marginTop: 'auto', display: 'flex', flexDirection: 'column', gap: 8 }}>
            <button
              onClick={onContinue}
              disabled={continueDisabled}
              style={{
                width: '100%',
                border: 0, borderRadius: 12, padding: '14px 18px',
                background: continueDisabled
                  ? '#e2e8f0'
                  : 'linear-gradient(135deg, #0d1b2e 0%, #0d1b2e 100%)',
                color: continueDisabled ? '#94a3b8' : '#f4c04a',
                fontWeight: 900, fontSize: 14,
                cursor: continueDisabled ? 'not-allowed' : 'pointer',
                display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 8,
                boxShadow: continueDisabled ? 'none' : '0 6px 20px rgba(13,27,46,0.3)',
                transition: 'all 0.25s cubic-bezier(0.16, 1, 0.3, 1)',
                letterSpacing: 0.5,
              }}
            >
              <Ticket size={17} /> {continueLabel}
            </button>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 6, fontSize: 11, color: '#94a3b8' }}>
              <ShieldCheck size={13} color="#16a34a" /> {t('Bảo mật thanh toán 100% · Nhận vé tức thì', '100% Secure Payment · Instant E-Ticket', lang)}
            </div>
          </div>
        )}
      </div>
    </aside>
  );
}

/* ─────────────────────────────── Main Component ─────────────────────────────── */
export default function BookingPage({ movie, showtime: initShowtime, aiPrefill, theater: initTheater, user, language: lang, onClose, onRequireLogin }: Props) { // Hàm xử lý nghiệp vụ: BookingPage
  /* ── State ── */
  const [step, setStep] = useState<Step>(initShowtime ? 2 : 1);
  const [availableDates, setAvailableDates] = useState<string[]>([]); // State lưu trạng thái "availableDates" hiển thị và cập nhật trên giao diện
  const [selectedDate, setSelectedDate] = useState(''); // State lưu trạng thái "selectedDate" hiển thị và cập nhật trên giao diện
  const [allShowtimes, setAllShowtimes] = useState<Showtime[]>([]); // State lưu trạng thái "allShowtimes" hiển thị và cập nhật trên giao diện
  const [selectedShowtime, setSelectedShowtime] = useState<Showtime | null>(initShowtime || null);
  const [selectedTheater, setSelectedTheater] = useState(initTheater || initShowtime?.theater_name || ''); // State lưu trạng thái "selectedTheater" hiển thị và cập nhật trên giao diện
  const [selectedTheaterId, setSelectedTheaterId] = useState<number>(Number(initShowtime?.theater_id || 0)); // State lưu trạng thái "selectedTheaterId" hiển thị và cập nhật trên giao diện
  const [showtimesLoading, setShowtimesLoading] = useState(true); // State lưu trạng thái "showtimesLoading" hiển thị và cập nhật trên giao diện
  const [showtimesError, setShowtimesError] = useState(''); // State lưu trạng thái "showtimesError" hiển thị và cập nhật trên giao diện
  const [showtimesReloadKey, setShowtimesReloadKey] = useState(0); // State lưu trạng thái "showtimesReloadKey" hiển thị và cập nhật trên giao diện
  const [seats, setSeats] = useState<Seat[]>([]); // State lưu trạng thái "seats" hiển thị và cập nhật trên giao diện
  const [seatLayout,setSeatLayout]=useState<SeatLayout>({version:1,columns:12,aisle_after:6,rows:[]});
  const [seatPricing, setSeatPricing] = useState<Record<string, number>>({}); // State lưu trạng thái "seatPricing" hiển thị và cập nhật trên giao diện
  const [selectedSeatIds, setSelectedSeatIds] = useState<number[]>([]); // State lưu trạng thái "selectedSeatIds" hiển thị và cập nhật trên giao diện
  const [seatsLoading, setSeatsLoading] = useState(false); // State lưu trạng thái "seatsLoading" hiển thị và cập nhật trên giao diện
  const [voucherCode, setVoucherCode] = useState(''); // State lưu trạng thái "voucherCode" hiển thị và cập nhật trên giao diện
  const [voucherInfo, setVoucherInfo] = useState<{ desc: string; discount: number } | null>(null); // State lưu trạng thái "voucherInfo" hiển thị và cập nhật trên giao diện
  const [voucherError, setVoucherError] = useState(''); // State lưu trạng thái "voucherError" hiển thị và cập nhật trên giao diện
  const [voucherLoading, setVoucherLoading] = useState(false); // State lưu trạng thái "voucherLoading" hiển thị và cập nhật trên giao diện
  const [comboQuantities, setComboQuantities] = useState<Record<string, number>>({}); // State lưu trạng thái "comboQuantities" hiển thị và cập nhật trên giao diện
  const [combos, setCombos] = useState<Combo[]>([]); // State lưu trạng thái "combos" hiển thị và cập nhật trên giao diện
  const [voucherSuggestions, setVoucherSuggestions] = useState<VoucherSuggestion[]>([]); // State lưu trạng thái "voucherSuggestions" hiển thị và cập nhật trên giao diện
  const [payMethod, setPayMethod] = useState<PayMethod>('vietqr');
  const [vnpayConfig,setVnpayConfig]=useState<{ // State lưu trạng thái "vnpayConfig" hiển thị và cập nhật trên giao diện
    enabled:boolean; mode:string; credentialsConfigured:boolean; httpsReady:boolean;
    simulationEnabled?: boolean;
    gateways?: {
      vietqr?: { enabled: boolean; autoBankSync: boolean; bankId: string; accountNo: string; accountName: string; mode: string };
      vnpay?: { enabled: boolean; redirectGateway: boolean; mode: string };
      momo?: { enabled: boolean; redirectGateway: boolean; mode: string };
    };
  }|null>(null);
  const [activePayment, setActivePayment] = useState<ActiveOnlinePayment | null>(null);
  const [activeBooking, setActiveBooking] = useState<{ id: number; code: string } | null>(null); // State lưu trạng thái "activeBooking" hiển thị và cập nhật trên giao diện
  const [submitting, setSubmitting] = useState(false); // State lưu trạng thái "submitting" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [timeLeft, setTimeLeft] = useState(HOLD_SECONDS); // State lưu trạng thái "timeLeft" hiển thị và cập nhật trên giao diện
  const timerRef = useRef<ReturnType<typeof setInterval> | null>(null); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "timerRef" không gây render lại
  const loadedShowtimeIdRef = useRef<number | null>(null); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "loadedShowtimeIdRef" không gây render lại
  const autoProceedAppliedRef = useRef<boolean>(false); // Đảm bảo chỉ tự động chuyển sang bước thanh toán 1 lần khi đi từ xác nhận Aurora AI
  const [aiAutoCheckoutBanner, setAiAutoCheckoutBanner] = useState(''); // Thông báo trạng thái Aurora AI đã giữ ghế tự động
  const bookingBodyRef = useRef<HTMLDivElement | null>(null);
  const bookingMainRef = useRef<HTMLElement | null>(null);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    window.scrollTo({ top: 0, behavior: 'auto' });
    if (bookingBodyRef.current) bookingBodyRef.current.scrollTop = 0;
    if (bookingMainRef.current) bookingMainRef.current.scrollTop = 0;
    const raf = requestAnimationFrame(() => {
      if (bookingBodyRef.current) bookingBodyRef.current.scrollTop = 0;
      if (bookingMainRef.current) bookingMainRef.current.scrollTop = 0;
    });
    return () => cancelAnimationFrame(raf);
  }, [step]);

  const selectedSeats = seats.filter(s => selectedSeatIds.includes(s.id));
  const ticketPrice = Number(selectedShowtime?.ticket_price || 0);
  const subtotal = selectedSeats.reduce((s, seat) => s + getSeatPrice(seat, ticketPrice), 0);
  const comboItems = combos.flatMap(combo => comboQuantities[combo.id] ? [{ combo, quantity: comboQuantities[combo.id] }] : []);
  const comboTotal = comboItems.reduce((sum, item) => sum + item.combo.price * item.quantity, 0);
  const discount = voucherInfo?.discount || 0;
  const totalFinal = Math.max(0, subtotal + comboTotal - discount);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    fetch(`${API}?action=concessions`).then(r => r.json()).then(res => {
      const list: Combo[] = Array.isArray(res.concessions) ? res.concessions : [];
      setCombos(list);
      if (aiPrefill?.combos?.length) {
        const nextMap: Record<string, number> = {};
        for (const reqCombo of aiPrefill.combos) {
          const matched = list.find(c => String(c.id) === String(reqCombo.id || ''))
            || list.find(c => reqCombo.name && c.name.toLowerCase().includes(reqCombo.name.toLowerCase()));
          if (matched) nextMap[matched.id] = Math.max(1, Number(reqCombo.quantity || 1));
        }
        if (Object.keys(nextMap).length) setComboQuantities(prev => ({ ...prev, ...nextMap }));
      } else if (aiPrefill && (aiPrefill.comboId || aiPrefill.comboName)) {
        const matched = list.find(c => String(c.id) === String(aiPrefill.comboId || ''))
          || list.find(c => aiPrefill.comboName && c.name.toLowerCase().includes(aiPrefill.comboName.toLowerCase()));
        if (matched) {
          setComboQuantities(prev => ({ ...prev, [matched.id]: Math.max(1, Number(aiPrefill.comboQty || 1)) }));
        }
      }
    }).catch(() => setCombos([])); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    fetch(`${API}?action=promotions`, { credentials:'include', cache:'no-store' }).then(r => r.json()).then(res => setVoucherSuggestions(Array.isArray(res.promotions) ? res.promotions : [])).catch(() => setVoucherSuggestions([])); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    fetch(`${API}?action=payment_config`,{credentials:'include',cache:'no-store'})
      .then(r=>r.json())
      .then(result=>setVnpayConfig({
        enabled:Boolean(result.enabled), mode:String(result.mode||'sandbox'),
        credentialsConfigured:Boolean(result.credentialsConfigured), httpsReady:Boolean(result.httpsReady),
        simulationEnabled:Boolean(result.simulationEnabled),
        gateways: result.gateways || undefined,
      }))
      .catch(()=>setVnpayConfig({enabled:true,mode:'sandbox_inline',credentialsConfigured:false,httpsReady:true,simulationEnabled:true}));
  }, []);

  /* ── Load suất chiếu theo phim ── */
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    let cancelled=false;
    setShowtimesLoading(true);
    setShowtimesError('');
    fetch(`${API}?action=movie_showtimes&movie_id=${Number(movie.id)}${initShowtime?.id?`&selected_showtime_id=${Number(initShowtime.id)}`:''}`,{credentials:'include',cache:'no-store'})
      .then(async r => {
        const result=await r.json();
        if(!r.ok)throw new Error(result.message||t('Không thể tải lịch chiếu.','Unable to load showtimes.',lang));
        return result;
      })
      .then(res => {
        if(cancelled)return;
        const liveShowtimes:Array<Showtime>=Array.isArray(res.showtimes)?res.showtimes:[];
        const liveDates:Array<string>=Array.isArray(res.available_dates)?res.available_dates:[];
        setAvailableDates(liveDates);
        setAllShowtimes(liveShowtimes);
        const initialId=Number(initShowtime?.id||0);
        const liveInitial=initialId?liveShowtimes.find(item=>Number(item.id)===initialId):undefined;
        if(initialId&&liveInitial){
          setSelectedShowtime(liveInitial);
          setSelectedDate(liveInitial.show_date||liveInitial.starts_at.slice(0,10));
          setSelectedTheater(liveInitial.theater_name);
          setSelectedTheaterId(Number(liveInitial.theater_id));
        }else{
          const nextDate=selectedDate&&liveDates.includes(selectedDate)?selectedDate:(liveDates[0]||liveShowtimes[0]?.show_date||'');
          setSelectedDate(nextDate);
          if(initialId&&!liveInitial){
            setSelectedShowtime(null);
            setSelectedTheater('');
            setSelectedTheaterId(0);
            setStep(1);
            setError(t('Suất chiếu đã chọn không còn mở bán. Vui lòng chọn suất khác.','The selected showtime is no longer available. Please choose another.',lang));
          }
        }
      })
      .catch(error=>{if(!cancelled){setAvailableDates([]);setAllShowtimes([]);setShowtimesError(error instanceof Error?error.message:t('Không thể tải lịch chiếu.','Unable to load showtimes.',lang));}})
      .finally(()=>{if(!cancelled)setShowtimesLoading(false);});
    return()=>{cancelled=true;};
  }, [movie.id, initShowtime?.id, showtimesReloadKey]);

  /* ── Load ghế khi vào bước 2 (bảo toàn ghế đã chọn khi quay lại từ bước 3) ── */
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (step !== 2 || !selectedShowtime) return;
    // Nếu sơ đồ ghế của suất chiếu này đã được nạp và người dùng quay lại từ bước 3, giữ nguyên ghế đã chọn
    if (loadedShowtimeIdRef.current === selectedShowtime.id && seats.length > 0) {
      return;
    }
    loadedShowtimeIdRef.current = selectedShowtime.id;
    setSeatsLoading(true);
    fetch(`${API}?action=showtime_seats&showtime_id=${selectedShowtime.id}`, { credentials:'include' })
      .then(async r => {
        const result = await r.json();
        if (r.status === 401) {
          onRequireLogin();
          throw new Error(result.message || t('Vui lòng đăng nhập để xem sơ đồ ghế.','Please sign in to view the seat map.',lang));
        }
        if (!r.ok) throw new Error(result.message || t('Không thể tải sơ đồ ghế.','Failed to load seat map.',lang));
        return result;
      })
      .then(res => {
        const liveSeats = res.seats || [];
        setSeats(liveSeats);
        setSeatLayout(res.layout||{version:1,columns:12,aisle_after:6,rows:[]});
        setSeatPricing(res.pricing || {});
        const heldIds = liveSeats.filter((seat: Seat) => seat.held_by_you).map((seat: Seat) => seat.id);
        let autoHoldIds: number[] = [];
        if (heldIds.length) {
          setSelectedSeatIds(heldIds);
          autoHoldIds = heldIds;
        } else if (aiPrefill?.seatLabels?.length) {
          const wanted = new Set(aiPrefill.seatLabels.map(s => String(s).toUpperCase().trim()));
          const preIds = liveSeats
            .filter((seat: Seat) => Number(seat.is_available) === 1 && wanted.has(`${String(seat.seat_row).toUpperCase()}${Number(seat.seat_number)}`))
            .map((seat: Seat) => seat.id);
          if (preIds.length) {
            setSelectedSeatIds(preIds);
            autoHoldIds = preIds;
          }
        }
        if (res.hold_seconds) setTimeLeft(Number(res.hold_seconds));

        // Nếu khách đã xác nhận chốt đơn qua Aurora AI -> tự động khóa giữ ghế ACID và chuyển thẳng sang Bước 3 (Thanh toán)!
        if (aiPrefill?.autoProceedToPayment && autoHoldIds.length > 0 && !autoProceedAppliedRef.current) {
          autoProceedAppliedRef.current = true;
          fetch(`${API}?action=seat_hold`, {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ showtimeId: selectedShowtime.id, seatIds: autoHoldIds }),
          })
            .then(async holdRes => {
              const holdJson = await holdRes.json();
              if (!holdRes.ok) throw new Error(holdJson.message || t('Không thể tự động giữ ghế.', 'Unable to auto-hold seats.', lang));
              if (holdJson.hold_seconds) setTimeLeft(Number(holdJson.hold_seconds));
              const labelsText = (aiPrefill.seatLabels || []).join(', ');
              setAiAutoCheckoutBanner(
                t(
                  `Aurora AI đã tự động giữ ghế (${labelsText}) và áp dụng đầy đủ yêu cầu của bạn. Chọn phương thức thanh toán bên dưới để nhận vé điện tử ngay!`,
                  `Aurora AI automatically held your seats (${labelsText}) and applied your order. Choose a payment method below to receive your e-ticket!`,
                  lang
                )
              );
              setStep(3);
            })
            .catch(holdErr => {
              setError(holdErr instanceof Error ? holdErr.message : t('Ghế vừa có người đặt, vui lòng chọn lại trên sơ đồ.', 'Seats were just taken, please pick again.', lang));
            });
        }
      })
      .catch(loadError => setError(loadError instanceof Error ? loadError.message : t('Không thể tải sơ đồ ghế.','Failed to load seat map.',lang)))
      .finally(() => setSeatsLoading(false));
  }, [step, selectedShowtime]);

  /* ── Countdown khi vào bước 2 & 3 (liên tục, không bị reset về 600s khi đổi bước) ── */
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (step < 2 || step === 4) {
      if (timerRef.current) {
        clearInterval(timerRef.current);
        timerRef.current = null;
      }
      return;
    }
    if (!timerRef.current) {
      timerRef.current = setInterval(() => {
        setTimeLeft(prev => {
          if (prev <= 1) {
            if (timerRef.current) {
              clearInterval(timerRef.current);
              timerRef.current = null;
            }
            onClose();
            return 0;
          }
          return prev - 1;
        });
      }, 1000);
    }
  }, [step]);

  /* ── Helpers ── */
  const showtimesForDate = allShowtimes.filter(s => s.show_date === selectedDate);
  const theatersForDate = [...new Map(showtimesForDate.map(s => [s.theater_id, s])).values()];
  const showtimesForTheater = showtimesForDate.filter(s =>
    !selectedTheaterId || Number(s.theater_id) === selectedTheaterId
  );

  function pickShowtime(st: Showtime) { // Hàm xử lý nghiệp vụ: pickShowtime
    if (!user) {
      onRequireLogin();
      return;
    }
    if (selectedShowtime?.id !== st.id) {
      setSelectedSeatIds([]);
      setSeats([]);
      loadedShowtimeIdRef.current = null;
      setTimeLeft(HOLD_SECONDS);
    }
    setSelectedShowtime(st);
    setSelectedTheater(st.theater_name);
    setSelectedTheaterId(Number(st.theater_id));
    setError('');
    fetch(`${API}?action=theater_schedule_event`,{method:'POST',credentials:'include',headers:{'Content-Type':'application/json'},body:JSON.stringify({eventType:'SELECT_SHOWTIME',theaterId:Number(st.theater_id),showtimeId:Number(st.id),selectedDate:st.show_date})}).catch(()=>{}); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    setStep(2);
    window.scrollTo({ top: 0, behavior:'smooth' });
  }

  async function toggleSeat(seat: Seat) { // Hàm xử lý nghiệp vụ: toggleSeat
    if (!seat.is_available) return;
    const nextSeatIds = selectedSeatIds.includes(seat.id) ? selectedSeatIds.filter(id => id !== seat.id) : [...selectedSeatIds, seat.id];
    setSelectedSeatIds(nextSeatIds);
    setError('');
    try {
      const response = await fetch(`${API}?action=seat_hold`, { method:'POST', credentials:'include', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ showtimeId:selectedShowtime?.id, seatIds:nextSeatIds }) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const result = await response.json();
      if (response.status === 401) {
        onRequireLogin();
        return;
      }
      if (!response.ok) throw new Error(result.message || t('Không thể giữ ghế đã chọn.','Unable to hold selected seats.',lang));
      setSelectedSeatIds(result.seat_ids || nextSeatIds);
      if (result.hold_seconds !== undefined) setTimeLeft(current => Math.min(current, Math.max(0, Number(result.hold_seconds))));
    } catch (holdError) {
      setSelectedSeatIds(selectedSeatIds);
      setError(holdError instanceof Error ? holdError.message : t('Không thể giữ ghế đã chọn.','Unable to hold selected seats.',lang));
      if (selectedShowtime) fetch(`${API}?action=showtime_seats&showtime_id=${selectedShowtime.id}`, { credentials:'include' }).then(r => r.json()).then(result => { setSeats(result.seats || []); setSeatLayout(result.layout||{version:1,columns:12,aisle_after:6,rows:[]}); setSeatPricing(result.pricing || {}); }).catch(() => {}); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    }
  }

  async function applyVoucher() { // Hàm xử lý nghiệp vụ: applyVoucher
    if (!voucherCode.trim()) return;
    setVoucherLoading(true); setVoucherError(''); setVoucherInfo(null);
    try {
      const res = await fetch(`${API}?action=apply_voucher`, {
        method:'POST', credentials:'include',
        headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ code: voucherCode.trim(), total: subtotal + comboTotal }),
      });
      const data = await res.json();
      if (!res.ok) { setVoucherError(data.message || 'Mã không hợp lệ.'); return; }
      setVoucherInfo({ desc: data.desc, discount: data.discount });
    } catch { setVoucherError('Không thể kết nối máy chủ.'); }
    finally { setVoucherLoading(false); }
  }

  async function submitBooking() { // Hàm xử lý nghiệp vụ: submitBooking
    if (!user) { clearInterval(timerRef.current!); onRequireLogin(); return; }
    if (!selectedShowtime || selectedSeatIds.length === 0) { setError(t('Vui lòng chọn ghế trước.','Please select seats first.',lang)); return; }
    setSubmitting(true); setError('');
    try {
      const res = await fetch(`${API}?action=bookings`, {
        method:'POST', credentials:'include',
        headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ showtimeId: selectedShowtime.id, seatIds: selectedSeatIds, combos: comboItems.map(item => ({ id: item.combo.id, quantity: item.quantity })), voucherCode: voucherInfo ? voucherCode.trim().toUpperCase() : undefined, paymentMethod: payMethod }),
      });
      const data = await res.json();
      if (!res.ok) { setError(data.message || t('Đặt vé thất bại.','Booking failed.',lang)); return; }
      if (data.payment?.mode === 'redirect' && data.payment?.paymentUrl) {
        sessionStorage.setItem('aurora-vnpay-pending',JSON.stringify({txnRef:data.payment.txnRef,bookingCode:data.booking?.code,amount:data.payment.amount,expiresAt:data.payment.expiresAt}));
        window.location.assign(data.payment.paymentUrl);
        return;
      }
      if (!data.payment?.txnRef || !data.booking?.id) {
        throw new Error(t('Không nhận được thông tin giao dịch thanh toán hợp lệ.','Invalid payment transaction response.',lang));
      }
      if (timerRef.current) clearInterval(timerRef.current);
      setActiveBooking({ id: Number(data.booking.id), code: String(data.booking.code || '') });
      setActivePayment(data.payment as ActiveOnlinePayment);
      setStep(4);
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch(submitError) { setError(submitError instanceof Error?submitError.message:t('Không thể khởi tạo thanh toán.','Unable to start payment.',lang)); }
    finally { setSubmitting(false); }
  }

  function handleGoBack() { // Hàm xử lý nghiệp vụ: handleGoBack
    if (step === 3) {
      setStep(2);
      setError('');
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } else if (step === 2) {
      if (initShowtime) {
        onClose();
      } else {
        setStep(1);
        setError('');
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }
    } else {
      onClose();
    }
  }

  function goStep(s: Step) { // Hàm xử lý nghiệp vụ: goStep
    if (s < step) {
      setStep(s);
      setError('');
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  }

  /* ── CTA label & disabled ── */
  const payMethodLabel = payMethod === 'vietqr' ? 'VIETQR' : payMethod === 'momo' ? 'MOMO' : 'VNPAY';
  const selectedGatewayEnabled = payMethod === 'vietqr'
    ? (vnpayConfig?.gateways?.vietqr?.enabled ?? true)
    : payMethod === 'momo'
    ? (vnpayConfig?.gateways?.momo?.enabled ?? Boolean(vnpayConfig?.simulationEnabled))
    : (vnpayConfig?.gateways?.vnpay?.enabled ?? Boolean(vnpayConfig?.enabled));
  const ctaLabel = step === 1
    ? t('Chọn suất chiếu','Select Showtime',lang)
    : step === 2
    ? t('TIẾP TỤC →','CONTINUE →',lang)
    : step === 3
    ? (submitting ? t(`ĐANG TẠO MÃ ${payMethodLabel}...`,`CREATING ${payMethodLabel}...`,lang) : t(`THANH TOÁN QUA ${payMethodLabel}`,`PAY WITH ${payMethodLabel}`,lang))
    : '';
  const ctaDisabled = step === 1
    ? !selectedShowtime
    : step === 2
    ? selectedSeatIds.length === 0
    : step === 3
    ? submitting || !selectedGatewayEnabled
    : false;

  function handleCTA() { // Hàm xử lý nghiệp vụ: handleCTA
    if (step === 1 && selectedShowtime) { setStep(2); window.scrollTo({top:0,behavior:'smooth'}); }
    else if (step === 2) {
      if (!selectedSeatIds.length) { setError(t('Vui lòng chọn ít nhất 1 ghế.','Select at least 1 seat.',lang)); return; }
      setError(''); setStep(3); window.scrollTo({top:0,behavior:'smooth'});
    }
    else if (step === 3) submitBooking();
  }

  /* ── Grouped seat rows ── */
  const seatRows = seats.reduce<Record<string, Seat[]>>((acc, s) => {
    (acc[s.seat_row] ||= []).push(s);
    return acc;
  }, {});
  const sortedRows = Object.keys(seatRows).sort();

  /* ═══════════════════════════════════════════════════════ RENDER ═══ */
  return (
    <div style={{ height:'100vh', minHeight:'100vh', maxHeight:'100dvh', overflow:'hidden', background:'#f8fafc', fontFamily:"'Inter','Segoe UI',Arial,sans-serif", display:'flex', flexDirection:'column' }}>

      {/* ── TOP HEADER ── */}
      <div className="aurora-booking-topbar" style={{ position:'relative', zIndex:102, background:'linear-gradient(90deg, #0d1b2e, #0d1b2e 50%, #0d1b2e)', color:'#dce8f5', padding:'0 24px', height:56, display:'flex', alignItems:'center', justifyContent:'space-between', flexShrink:0, borderBottom:'1px solid rgba(244,192,74,0.2)', boxShadow:'0 2px 10px rgba(0,0,0,0.15)' }}>
        <button
          className="aurora-booking-back-btn"
          onClick={handleGoBack}
          style={{
            display:'flex', alignItems:'center', gap:8,
            border:'1px solid rgba(255,255,255,0.15)',
            background:'rgba(255,255,255,0.06)',
            color:'#dce8f5', cursor:'pointer',
            fontSize:13, fontWeight:600,
            padding:'6px 14px', borderRadius:8,
            transition:'all 0.2s',
          }}
          onMouseEnter={e => {
            (e.currentTarget as HTMLElement).style.background = 'rgba(255,255,255,0.15)';
            (e.currentTarget as HTMLElement).style.color = '#f4c04a';
          }}
          onMouseLeave={e => {
            (e.currentTarget as HTMLElement).style.background = 'rgba(255,255,255,0.06)';
            (e.currentTarget as HTMLElement).style.color = '#dce8f5';
          }}
        >
          <ArrowLeft size={16} />
          {step === 3
            ? t('Quay lại chọn ghế', 'Back to seats', lang)
            : step === 2 && !initShowtime
            ? t('Chọn suất chiếu', 'Change showtime', lang)
            : t('Quay lại', 'Back', lang)}
        </button>

        <div className="aurora-booking-brand" style={{ display:'flex', alignItems:'center', gap:10 }}>
          <img className="aurora-booking-brand-logo" src="/aurora-logo.svg" alt="Aurora Cinema" style={{ height:32, objectFit:'contain' }} onError={e => { (e.target as HTMLImageElement).style.display='none'; }} />
          <span style={{ fontSize:14, fontWeight:800, color:'#f4c04a', display:'flex', alignItems:'center', gap:6, letterSpacing:0.5 }}>
            <Ticket size={16} /> {t('ĐẶT VÉ XEM PHIM','MOVIE BOOKING',lang)}
          </span>
        </div>

        <div className="aurora-booking-user" style={{ fontSize:12.5, color:'#94a3b8' }}>
          {user ? (
            <span style={{ color:'#f4c04a', fontWeight:600, display:'flex', alignItems:'center', gap:5, background:'rgba(244,192,74,0.12)', padding:'4px 10px', borderRadius:99, border:'1px solid rgba(244,192,74,0.25)' }}>
              👤 {user.fullName}
            </span>
          ) : (
            <span>{t('Chưa đăng nhập','Not signed in',lang)}</span>
          )}
        </div>
      </div>

      {/* ── BREADCRUMB + STEP BAR ── */}
      <div className="aurora-booking-stepbar-wrap" style={{ position:'relative', zIndex:101, flexShrink:0, background:'#ffffff', borderBottom:'1px solid #e2e8f0', padding:'12px 24px', boxShadow:'0 4px 12px rgba(15,23,42,0.06)' }}>
        {/* Breadcrumb */}
        <div className="aurora-booking-breadcrumb" style={{ display:'flex', alignItems:'center', gap:6, fontSize:12, color:'#94a3b8', marginBottom:12, flexWrap:'wrap' }}>
          <span onClick={onClose} style={{ cursor:'pointer', color:'#64748b', fontWeight:500 }}>{t('Trang chủ','Home',lang)}</span>
          <ChevronRight size={13} />
          <span onClick={() => goStep(1)} style={{ cursor: step > 1 ? 'pointer' : 'default', color: step === 1 ? '#0d1b2e' : '#64748b', fontWeight: step === 1 ? 700 : 500 }}>
            {t('Đặt vé','Booking',lang)}
          </span>
          <ChevronRight size={13} />
          <span style={{ color:'#475569', fontWeight:600 }}>{movie.title}</span>
          {step >= 2 && (
            <>
              <ChevronRight size={13} />
              <span onClick={() => goStep(2)} style={{ cursor: step > 2 ? 'pointer' : 'default', color: step === 2 ? '#0d1b2e' : '#15803d', fontWeight: step === 2 ? 800 : 600 }}>
                {t('Chọn ghế','Seats',lang)} {selectedSeats.length > 0 ? `(${selectedSeats.length})` : ''}
              </span>
            </>
          )}
          {step >= 3 && (
            <>
              <ChevronRight size={13} />
              <span style={{ color: step === 3 ? '#0d1b2e' : '#64748b', fontWeight: step === 3 ? 800 : 500 }}>
                {t('Thanh toán','Payment',lang)}
              </span>
            </>
          )}
          {step === 4 && (
            <>
              <ChevronRight size={13} />
              <span style={{ color:'#15803d', fontWeight:800 }}>{t('Hoàn tất','Done',lang)}</span>
            </>
          )}
        </div>
        {/* Step bar */}
        <div style={{ maxWidth:600, margin:'0 auto' }}>
          <StepBar step={step} lang={lang} onGoStep={goStep} />
        </div>
      </div>

      {/* ── MAIN CONTENT ── */}
      <div ref={bookingBodyRef} className="aurora-booking-body" style={{ flex:1, minHeight:0, display:'flex', overflow:'hidden', maxWidth:'100%' }}>

        {/* LEFT: nội dung theo bước */}
        <main ref={bookingMainRef} className="aurora-booking-main" style={{ flex:1, minWidth:0, minHeight:0, overflowY:'auto', overscrollBehavior:'contain', padding:'24px 28px' }}>

          {/* ─── BƯỚC 4: THANH TOÁN QR TỰ ĐỘNG & VÉ ĐIỆN TỬ ─── */}
          {step === 4 && activePayment && activeBooking && (
            <AutoPaymentTicketStep
              apiBase={API}
              lang={lang}
              initialPayment={activePayment}
              bookingId={activeBooking.id}
              bookingCode={activeBooking.code}
              movieTitle={movie.title}
              theaterName={selectedTheater || selectedShowtime?.theater_name || 'Aurora Cinema'}
              screenName={selectedShowtime?.screen_name || 'Phòng chiếu'}
              startsAt={selectedShowtime?.starts_at || ''}
              seatsDisplay={selectedSeats.map((s) => `${s.seat_row}${s.seat_number}`)}
              onDone={onClose}
            />
          )}

          {/* ─── BƯỚC 3: THANH TOÁN ─── */}
          {step === 3 && aiAutoCheckoutBanner && (
            <div style={{
              marginBottom: 14,
              padding: '12px 16px',
              borderRadius: 12,
              background: 'linear-gradient(135deg, #0d1b2e 0%, #163056 100%)',
              border: '1px solid rgba(244, 192, 74, 0.6)',
              color: '#f8fafc',
              display: 'flex',
              alignItems: 'center',
              gap: 10,
              fontSize: 13,
              fontWeight: 600,
              boxShadow: '0 4px 14px rgba(13, 27, 46, 0.16)',
            }}>
              <Sparkles size={18} color="#f4c04a" style={{ flexShrink: 0 }} />
              <span>{aiAutoCheckoutBanner}</span>
            </div>
          )}

          {step === 3 && (
            <PaymentStep
              lang={lang} movie={movie} showtime={selectedShowtime!} theater={selectedTheater}
              selectedSeats={selectedSeats} discount={discount} totalFinal={totalFinal}
              comboItems={comboItems} comboTotal={comboTotal} comboQuantities={comboQuantities}
              combos={combos}
              onChangeCombo={(id: string, delta: number) => setComboQuantities(current => ({ ...current, [id]: Math.max(0, Math.min(10, (current[id] || 0) + delta)) }))}
              voucherCode={voucherCode} setVoucherCode={setVoucherCode}
              voucherSuggestions={voucherSuggestions}
              voucherInfo={voucherInfo} voucherError={voucherError} voucherLoading={voucherLoading}
              onApplyVoucher={applyVoucher} onRemoveVoucher={() => { setVoucherInfo(null); setVoucherCode(''); }}
              payMethod={payMethod} setPayMethod={setPayMethod}
              user={user} error={error} onBack={() => goStep(2)} vnpayConfig={vnpayConfig}
            />
          )}

          {/* ─── BƯỚC 2: CHỌN GHẾ ─── */}
          {step === 2 && (
            <SeatStep
              lang={lang} movie={movie} showtime={selectedShowtime!} theater={selectedTheater}
              seats={seats} seatsLoading={seatsLoading}
              seatRows={seatRows} sortedRows={sortedRows}
              selectedSeatIds={selectedSeatIds} onToggleSeat={toggleSeat}
              error={error} onBack={() => goStep(1)} seatPricing={seatPricing} seatLayout={seatLayout}
            />
          )}

          {/* ─── BƯỚC 1: CHỌN SUẤT CHIẾU ─── */}
          {step === 1 && (
            <ShowtimeStep
              lang={lang} movie={movie}
              availableDates={availableDates}
              selectedDate={selectedDate} setSelectedDate={setSelectedDate}
              allShowtimes={allShowtimes}
              theatersForDate={theatersForDate}
              setSelectedTheater={setSelectedTheater}
              selectedTheaterId={selectedTheaterId} setSelectedTheaterId={setSelectedTheaterId}
              showtimesForTheater={showtimesForTheater}
              selectedShowtime={selectedShowtime} onPickShowtime={pickShowtime}
              error={error} showtimesLoading={showtimesLoading} showtimesError={showtimesError}
              onReload={()=>setShowtimesReloadKey(key=>key+1)}
            />
          )}
        </main>

        {/* RIGHT: Summary panel */}
        {step < 4 && (
          <SummaryPanel
            movie={movie} showtime={selectedShowtime} theater={selectedTheater}
            selectedSeats={selectedSeats}
            seatPricing={seatPricing} discount={discount} comboItems={comboItems} comboTotal={comboTotal} totalAfterDiscount={totalFinal}
            timeLeft={timeLeft} step={step} lang={lang}
            onContinue={handleCTA} continueLabel={ctaLabel} continueDisabled={ctaDisabled}
          />
        )}
      </div>
    </div>
  );
}

/* ═══════════════════════════════ STEP 1 ═══════════════════════════════ */
function ShowtimeStep({ lang, movie, availableDates, selectedDate, setSelectedDate, allShowtimes, theatersForDate, setSelectedTheater, selectedTheaterId, setSelectedTheaterId, showtimesForTheater, selectedShowtime, onPickShowtime, error, showtimesLoading, showtimesError, onReload }: any) { // Hàm xử lý nghiệp vụ: ShowtimeStep
  const noShowtimes = !showtimesLoading&&!showtimesError&&availableDates.length === 0 && allShowtimes.length === 0;

  return (
    <div style={{ maxWidth:860 }}>
      <h1 style={{ fontSize:22, fontWeight:900, color:'#0d1b2e', margin:'0 0 6px' }}>{movie.title}</h1>
      <div style={{ display:'flex', gap:8, alignItems:'center', marginBottom:24, flexWrap:'wrap' }}>
        {movie.genre && <span style={{ fontSize:12, color:'#64748b' }}>{movie.genre}</span>}
        {(movie.duration||movie.durationMinutes) && <span style={{ fontSize:12, color:'#94a3b8' }}>· {movie.duration||movie.durationMinutes} {t('phút','min',lang)}</span>}
        {(movie.ageRating||movie.rating) && (
          <span style={{ fontSize:11, fontWeight:800, background: ratingColor(movie.ageRating||movie.rating), color:'#fff', padding:'2px 8px', borderRadius:4 }}>
            {movie.ageRating||movie.rating}
          </span>
        )}
      </div>

      {showtimesLoading ? (
        <div style={{padding:'28px',background:'#fff',border:'1px solid #e2e8f0',borderRadius:14,display:'grid',gap:12}}>
          <div style={{display:'flex',alignItems:'center',gap:9,color:'#47627f',fontSize:13,fontWeight:700}}><RefreshCw size={17} style={{animation:'spin 1s linear infinite'}}/>{t('Đang đồng bộ lịch chiếu từ Aurora DB…','Syncing showtimes from Aurora DB…',lang)}</div>
          {[1,2,3].map(item=><div key={item} style={{height:48,borderRadius:9,background:'linear-gradient(90deg,#f1f5f9,#f8fafc,#f1f5f9)'}}/>)}
        </div>
      ) : showtimesError ? (
        <div style={{textAlign:'center',padding:'48px 20px',background:'#fff',border:'1px solid #fecaca',borderRadius:14}}>
          <AlertCircle size={36} color="#dc2626" style={{margin:'0 auto 10px'}}/><b style={{display:'block',color:'#7f1d1d',fontSize:14}}>{t('Chưa thể tải lịch chiếu','Unable to load showtimes',lang)}</b><p style={{margin:'6px 0 16px',color:'#64748b',fontSize:12}}>{showtimesError}</p><button type="button" onClick={onReload} style={{display:'inline-flex',alignItems:'center',gap:6,padding:'9px 15px',border:0,borderRadius:8,color:'#fff',background:'#0d1b2e',fontWeight:800,cursor:'pointer'}}><RefreshCw size={14}/>{t('Thử tải lại','Try again',lang)}</button>
        </div>
      ) : noShowtimes ? (
        <div style={{ textAlign:'center', padding:'60px 20px', background:'#fff', borderRadius:14 }}>
          <Film size={40} color="#cbd5e1" style={{ margin:'0 auto 12px' }} />
          <p style={{ color:'#94a3b8', fontSize:14 }}>{t('Hiện chưa có suất chiếu nào.','No showtimes available.',lang)}</p>
        </div>
      ) : (
        <>
          {/* Chọn ngày */}
          <section style={{ marginBottom:20 }}>
            <h2 style={{ fontSize:13, fontWeight:800, color:'#0d1b2e', textTransform:'uppercase', letterSpacing:0.5, marginBottom:12, display:'flex', alignItems:'center', gap:7 }}>
              <Calendar size={15} color="#f4c04a" /> {t('Chọn ngày chiếu','Select date',lang)}
            </h2>
            <div style={{ display:'flex', gap:8, overflowX:'auto', paddingBottom:4 }}>
              {availableDates.length === 0 ? (
                /* Fallback: nếu không có available_dates, dùng ngày từ showtimes */
                ([...new Set(allShowtimes.map((s: Showtime) => s.show_date))] as string[]).map((d: string) => (
                  <DateCard key={d} date={d} active={selectedDate === d} lang={lang} onClick={() => setSelectedDate(d)} />
                ))
              ) : (
                availableDates.map((d: string) => (
                  <DateCard key={d} date={d} active={selectedDate === d} lang={lang} onClick={() => setSelectedDate(d)} />
                ))
              )}
            </div>
          </section>

          {/* Chọn rạp */}
          {theatersForDate.length > 1 && (
            <section style={{ marginBottom:20 }}>
              <h2 style={{ fontSize:13, fontWeight:800, color:'#0d1b2e', textTransform:'uppercase', letterSpacing:0.5, marginBottom:12, display:'flex', alignItems:'center', gap:7 }}>
                <MapPin size={15} color="#f4c04a" /> {t('Chọn rạp','Select cinema',lang)}
              </h2>
              <div style={{ display:'flex', gap:8, flexWrap:'wrap' }}>
                <button
                  onClick={() => {setSelectedTheater('');setSelectedTheaterId(0);}}
                  style={{ padding:'7px 16px', borderRadius:20, border: !selectedTheaterId ? 'none' : '1px solid #e2e8f0', background: !selectedTheaterId ? '#0d1b2e' : '#fff', color: !selectedTheaterId ? '#f4c04a' : '#475569', fontSize:12, fontWeight:700, cursor:'pointer' }}
                >
                  {t('Tất cả rạp','All cinemas',lang)}
                </button>
                {theatersForDate.map((t: Showtime) => (
                  <button
                    key={t.theater_id}
                    onClick={() => {setSelectedTheater(t.theater_name);setSelectedTheaterId(Number(t.theater_id));}}
                    style={{ padding:'7px 16px', borderRadius:20, border: selectedTheaterId===Number(t.theater_id) ? 'none' : '1px solid #e2e8f0', background: selectedTheaterId===Number(t.theater_id) ? '#0d1b2e' : '#fff', color: selectedTheaterId===Number(t.theater_id) ? '#f4c04a' : '#475569', fontSize:12, fontWeight:700, cursor:'pointer' }}
                  >
                    {t.theater_name}
                  </button>
                ))}
              </div>
            </section>
          )}

          {/* Danh sách suất chiếu */}
          <section>
            <h2 style={{ fontSize:13, fontWeight:800, color:'#0d1b2e', textTransform:'uppercase', letterSpacing:0.5, marginBottom:12, display:'flex', alignItems:'center', gap:7 }}>
              <Clock size={15} color="#f4c04a" /> {t('Suất chiếu','Showtimes',lang)}
              <span style={{ fontSize:11, fontWeight:600, color:'#94a3b8', textTransform:'none' }}>({showtimesForTheater.length} {t('suất','showtimes',lang)})</span>
            </h2>

            {/* Nhóm theo rạp */}
            {([...new Map(showtimesForTheater.map((s: Showtime) => [s.theater_id, s])).values()] as Showtime[]).map((theater: Showtime) => (
              <div key={theater.theater_id} style={{ marginBottom:20 }}>
                <div style={{ display:'flex', alignItems:'center', gap:8, marginBottom:10, padding:'10px 14px', background:'#f8fafc', borderRadius:10, border:'1px solid #e2e8f0' }}>
                  <MapPin size={14} color="#f4c04a" />
                  <div>
                    <div style={{ fontSize:13, fontWeight:800, color:'#0d1b2e' }}>{theater.theater_name}</div>
                    <div style={{ fontSize:11, color:'#64748b' }}>{theater.theater_address}, {theater.city}</div>
                  </div>
                </div>
                <div style={{ display:'flex', flexWrap:'wrap', gap:10 }}>
                  {showtimesForTheater.filter((s: Showtime) => s.theater_id === theater.theater_id).map((st: Showtime) => (
                    <ShowtimeCard key={st.id} st={st} selected={selectedShowtime?.id === st.id} lang={lang} onClick={() => onPickShowtime(st)} />
                  ))}
                </div>
              </div>
            ))}

            {showtimesForTheater.length === 0 && selectedDate && (
              <div style={{ textAlign:'center', padding:'40px', color:'#94a3b8' }}>
                {t('Không có suất chiếu nào vào ngày này.','No showtimes on this date.',lang)}
              </div>
            )}
          </section>
        </>
      )}
      {error && <div style={errStyle}>{error}</div>}
    </div>
  );
}

function DateCard({ date, active, lang, onClick }: { date:string; active:boolean; lang:Lang; onClick:()=>void }) { // Hàm xử lý nghiệp vụ: DateCard
  const d = new Date(date);
  const days = ['CN','T2','T3','T4','T5','T6','T7'];
  const dayEn = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
  return (
    <button onClick={onClick} style={{
      minWidth:68, padding:'10px 8px', borderRadius:10, border: active ? 'none' : '1px solid #e2e8f0',
      background: active ? '#0d1b2e' : '#fff', cursor:'pointer', textAlign:'center',
      boxShadow: active ? '0 4px 12px rgba(13,27,46,0.2)' : 'none', transition:'all 0.2s', flexShrink:0,
    }}>
      <div style={{ fontSize:10, fontWeight:600, color: active ? '#f4c04a' : '#94a3b8', marginBottom:4 }}>
        {lang === 'vi' ? days[d.getDay()] : dayEn[d.getDay()]}
      </div>
      <div style={{ fontSize:20, fontWeight:900, color: active ? '#fff' : '#0d1b2e', lineHeight:1 }}>
        {String(d.getDate()).padStart(2,'0')}
      </div>
      <div style={{ fontSize:10, color: active ? '#9ab5cc' : '#94a3b8', marginTop:3 }}>
        {String(d.getMonth()+1).padStart(2,'0')}/{d.getFullYear()}
      </div>
    </button>
  );
}

function ShowtimeCard({ st, selected, lang, onClick }: { st:Showtime; selected:boolean; lang:Lang; onClick:()=>void }) { // Hàm xử lý nghiệp vụ: ShowtimeCard
  const pct = st.total_seats > 0 ? (st.seats_left / st.total_seats) : 1;
  const almostFull = pct < 0.2 && st.seats_left > 0;
  const soldOut = st.seats_left === 0;

  return (
    <button
      onClick={onClick}
      disabled={soldOut}
      style={{
        width:160, padding:'12px 14px', borderRadius:12, textAlign:'left',
        border: selected ? '2px solid #0d1b2e' : '1px solid #e2e8f0',
        background: selected ? '#0d1b2e' : soldOut ? '#f8fafc' : '#fff',
        cursor: soldOut ? 'not-allowed' : 'pointer',
        boxShadow: selected ? '0 4px 16px rgba(13,27,46,0.2)' : '0 1px 4px rgba(0,0,0,0.05)',
        transition:'all 0.2s', opacity: soldOut ? 0.55 : 1,
      }}
    >
      <div style={{ display:'flex', justifyContent:'space-between', alignItems:'flex-start', marginBottom:6 }}>
        <span style={{ fontSize:20, fontWeight:900, color: selected ? '#f4c04a' : '#0d1b2e' }}>{fmtTime(st.starts_at)}</span>
        {almostFull && !soldOut && <span style={{ fontSize:9, fontWeight:800, background:'#fef2f2', color:'#dc2626', padding:'2px 5px', borderRadius:4, whiteSpace:'nowrap' }}>GẦN ĐẦY</span>}
        {soldOut && <span style={{ fontSize:9, fontWeight:800, background:'#f1f5f9', color:'#94a3b8', padding:'2px 5px', borderRadius:4 }}>HẾT VÉ</span>}
      </div>
      <div style={{ fontSize:11, color: selected ? '#9ab5cc' : '#64748b', marginBottom:4 }}>{st.screen_name}</div>
      <div style={{ display:'flex', justifyContent:'space-between', alignItems:'center' }}>
        <span style={{ fontSize:11, fontWeight:700, color: selected ? '#f4c04a' : '#0d1b2e' }}>{fmtMoney(st.ticket_price)}</span>
        <span style={{ fontSize:10, color: selected ? '#9ab5cc' : '#94a3b8' }}>{st.seats_left} {t('ghế','left',lang)}</span>
      </div>
      {/* Thanh ghế còn */}
      <div style={{ height:3, background: selected ? 'rgba(255,255,255,0.2)' : '#f1f5f9', borderRadius:99, marginTop:8, overflow:'hidden' }}>
        <div style={{ height:'100%', borderRadius:99, background: pct < 0.2 ? '#ef4444' : pct < 0.5 ? '#f59e0b' : '#22c55e', width:`${pct*100}%` }} />
      </div>
    </button>
  );
}

/* ═══════════════════════════════ STEP 2 ═══════════════════════════════ */
function SeatStep({ lang, movie, showtime, theater, seats, seatsLoading, seatRows, sortedRows, selectedSeatIds, onToggleSeat, error, onBack, seatPricing, seatLayout }: any) { // Hàm xử lý nghiệp vụ: SeatStep
  const availableSeatCount = seats.filter((seat: Seat) => seat.is_available).length;
  const selectedSeatCount = selectedSeatIds.length;
  return (
    <div style={{ maxWidth: 960, margin: '0 auto' }}>
      {/* Back button */}
      <button
        onClick={onBack}
        className="booking-btn-back"
        style={{ marginBottom: 18 }}
      >
        <ChevronLeft size={16} /> {t('Chọn suất chiếu khác', 'Change showtime', lang)}
      </button>

      {/* Movie + showtime summary */}
      <div className="aurora-booking-card" style={{ padding: '16px 20px', marginBottom: 20, display: 'flex', gap: 16, alignItems: 'center' }}>
        {(movie.poster || movie.posterUrl) && (
          <img
            src={movie.poster || movie.posterUrl}
            alt=""
            style={{ width: 52, height: 74, objectFit: 'cover', borderRadius: 8, flexShrink: 0, boxShadow: '0 2px 8px rgba(0,0,0,0.1)' }}
            onError={e => { (e.target as HTMLImageElement).style.display = 'none'; }}
          />
        )}
        <div style={{ flex: 1 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 4, flexWrap: 'wrap' }}>
            <span style={{ fontSize: 16, fontWeight: 900, color: '#0d1b2e' }}>{movie.title}</span>
            {(movie.format || 'Dolby Atmos 4K') && (
              <span style={{ fontSize: 10, fontWeight: 700, background: '#0d1b2e', color: '#f4c04a', padding: '2px 7px', borderRadius: 4 }}>
                {movie.format || 'Dolby Atmos 4K'}
              </span>
            )}
            {(movie.ageRating || movie.rating) && (
              <span style={{ fontSize: 10, fontWeight: 800, background: ratingColor(movie.ageRating || movie.rating), color: '#ffffff', padding: '2px 6px', borderRadius: 4 }}>
                {movie.ageRating || movie.rating}
              </span>
            )}
          </div>
          <div style={{ display: 'flex', gap: 14, fontSize: 12.5, color: '#64748b', flexWrap: 'wrap' }}>
            <span style={{ display: 'flex', alignItems: 'center', gap: 4, fontWeight: 600, color: '#334155' }}>
              <MapPin size={13} color="#f4c04a" />{theater || showtime.theater_name}
            </span>
            <span style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
              <Film size={13} color="#f4c04a" />{showtime.screen_name}
            </span>
            <span style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
              <Calendar size={13} color="#f4c04a" />{fmtDateFull(showtime.starts_at, lang)}
            </span>
          </div>
        </div>
      </div>

      {/* Live availability strip — values come from aurora_db.showtime_seats */}
      <div className="aurora-seat-live-strip" style={{ display:'grid', gridTemplateColumns:'minmax(0,1fr) auto', gap:12, alignItems:'center', marginBottom:16, padding:'13px 16px', borderRadius:14, background:'linear-gradient(135deg,#0d1b2e,#142742)', boxShadow:'0 9px 24px rgba(13,27,46,.13)' }}>
        <div style={{ minWidth:0 }}>
          <div style={{ display:'flex', alignItems:'center', gap:7, color:'#f4c04a', fontSize:11, fontWeight:900, letterSpacing:.7 }}><span style={{ width:8, height:8, borderRadius:'50%', background:'#2dd47b', boxShadow:'0 0 0 4px rgba(45,212,123,.16)' }} /> {t('SƠ ĐỒ GHẾ TRỰC TUYẾN', 'LIVE SEAT MAP', lang)}</div>
          <div style={{ color:'#c7d6e8', fontSize:11.5, marginTop:5 }}>{t('Ghế được đồng bộ và giữ tạm thời trên hệ thống Aurora.', 'Seats sync and are temporarily held by Aurora.', lang)}</div>
        </div>
        <div className="aurora-seat-live-stats" style={{ display:'flex', alignItems:'center', gap:14 }}>
          <div style={{ borderLeft:'1px solid rgba(255,255,255,.15)', paddingLeft:14, textAlign:'right' }}><b style={{ display:'block', color:'#fff', fontSize:17 }}>{availableSeatCount}</b><span style={{ color:'#a8c0d9', fontSize:10 }}>{t('ghế còn trống','available',lang)}</span></div>
          <div style={{ borderLeft:'1px solid rgba(255,255,255,.15)', paddingLeft:14, textAlign:'right' }}><b style={{ display:'block', color:'#f4c04a', fontSize:17 }}>{selectedSeatCount}</b><span style={{ color:'#a8c0d9', fontSize:10 }}>{t('đang giữ','held',lang)}</span></div>
        </div>
      </div>

      <section className="aurora-seat-map" aria-label={t('Sơ đồ ghế phòng chiếu','Cinema seating map',lang)}>
        <div className="aurora-cinema-screen"><span>{t('MÀN HÌNH CHIẾU','SCREEN',lang)}</span><small>{t('Tất cả ghế đều hướng về màn hình','All seats face the screen',lang)}</small></div>
        {seatsLoading?<div className="aurora-seat-loading"><div/><p>{t('Đang tải sơ đồ ghế...','Loading seats...',lang)}</p></div>:<div className="aurora-seat-rows">{sortedRows.map((row:string)=>{const rowSeats=(seatRows[row] as Seat[]).sort((a,b)=>a.seat_number-b.seat_number);const isCoupleRow=rowSeats.every(seat=>seat.seat_type==='COUPLE'||seat.seat_type==='DOUBLE');const columns=Math.max(1,Number(seatLayout?.columns||12));const coupleOffset=isCoupleRow?Math.floor((columns-rowSeats.length*2)/2)+1:1;const template=`repeat(${columns},minmax(34px,1fr))`;return <div className={`aurora-seat-row ${isCoupleRow?'couple-row':''}`} key={row}><b className="aurora-row-label">{row}</b><div className="aurora-seat-row-grid" style={{gridTemplateColumns:template}}>{rowSeats.map(seat=>{const isCouple=seat.seat_type==='COUPLE'||seat.seat_type==='DOUBLE';const columnStart=isCouple?coupleOffset+(seat.seat_number-1)*2:seat.seat_number;const selected=selectedSeatIds.includes(seat.id);const typeName=seat.seat_type==='VIP'?'VIP':isCouple?t('Ghế đôi','Couple',lang):t('Ghế thường','Standard',lang);return <button key={seat.id} type="button" style={{gridColumn:`${columnStart} / span ${isCouple?2:1}`}} disabled={!seat.is_available} onClick={()=>onToggleSeat(seat)} className={`aurora-seat aurora-seat-${isCouple?'couple':seat.seat_type.toLowerCase()} ${selected?'selected':''}`} title={`${seat.seat_row}${seat.seat_number} · ${typeName} · ${fmtMoney(getSeatPrice(seat,Number(showtime.ticket_price)))}`}><span>{seat.seat_row}{seat.seat_number}</span></button>})}</div><b className="aurora-row-label">{row}</b></div>})}</div>}
        <div className="aurora-seat-legend"><span><i className="standard"/>{t('Ghế thường','Standard',lang)}</span><span><i className="vip"/>{t('Ghế VIP','VIP',lang)}</span><span><i className="couple"/>{t('Ghế đôi','Couple',lang)}</span><span><i className="selected"/>{t('Đang chọn','Selected',lang)}</span><span><i className="occupied"/>{t('Đã bán','Taken',lang)}</span></div>
      </section>

      {/* Bottom info bar */}
      <div className="aurora-booking-card" style={{ marginTop: 24, padding: '14px 20px', display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 12 }}>
        <div style={{ fontSize: 13, color: '#475569' }}>
          {selectedSeatIds.length > 0 ? (
            <>
              {t('Đã chọn', 'Selected', lang)}:{' '}
              <strong style={{ color: '#0d1b2e' }}>
                {(seats as Seat[]).filter((s: Seat) => selectedSeatIds.includes(s.id)).map((s: Seat) => `${s.seat_row}${s.seat_number}`).join(', ')}
              </strong>{' '}
              <span style={{ background: '#0d1b2e', color: '#f4c04a', padding: '2px 8px', borderRadius: 99, fontSize: 11, fontWeight: 800, marginLeft: 4 }}>
                {selectedSeatIds.length} {t('ghế', 'seats', lang)}
              </span>
            </>
          ) : (
            <span style={{ color: '#94a3b8' }}>{t('Vui lòng nhấp vào ghế để chọn chỗ ngồi của bạn', 'Please click on seats to select your spots', lang)}</span>
          )}
        </div>
        <div style={{ fontSize: 12, color: '#64748b' }}>
          {t('Thường:', 'Standard:', lang)} <strong style={{ color: '#0d1b2e' }}>{fmtMoney(Number(seatPricing?.STANDARD ?? showtime.ticket_price))}</strong>
          {' · '}VIP: <strong style={{ color: '#92400e' }}>{fmtMoney(Number(seatPricing?.VIP ?? showtime.ticket_price))}</strong>
          {' · '}{t('Đôi:', 'Couple:', lang)} <strong style={{ color: '#9d174d' }}>{fmtMoney(Number(seatPricing?.COUPLE ?? showtime.ticket_price))}</strong>
        </div>
      </div>

      {error && <div style={errStyle}>{error}</div>}
    </div>
  );
}

/* ═══════════════════════════════ STEP 3: THANH TOÁN ═══════════════════════════════ */
function PaymentStep({ // Hàm xử lý nghiệp vụ: PaymentStep
  lang, movie, showtime, theater, selectedSeats, discount, totalFinal,
  comboItems, comboTotal, comboQuantities, combos, onChangeCombo,
  voucherCode, setVoucherCode, voucherSuggestions, voucherInfo, voucherError, voucherLoading,
  onApplyVoucher, onRemoveVoucher, payMethod, setPayMethod, user, error, onBack, vnpayConfig
}: any) {
  const ticketPrice = showtime.ticket_price;
  const PAY_METHODS: Array<{ id: PayMethod; title: string; desc: string; accent: string; bg: string; icon: JSX.Element }> = [
    {
      id: 'vietqr',
      title: 'VietQR · Chuyển khoản 24/7',
      desc: t('Quét mã bằng mọi app ngân hàng', 'Scan with any banking app', lang),
      accent: '#0d1b2e',
      bg: '#f1f5f9',
      icon: <QrCode size={19} color="#0d1b2e" />,
    },
    {
      id: 'momo',
      title: 'Ví MoMo',
      desc: t('Mở app MoMo quét mã QR thanh toán', 'Scan QR using MoMo app', lang),
      accent: '#a50064',
      bg: '#fdf2f8',
      icon: <Smartphone size={19} color="#a50064" />,
    },
    {
      id: 'qr_vnpay',
      title: 'VNPAY-QR',
      desc: t('Quét mã VNPAY-QR / ứng dụng ngân hàng', 'Pay via VNPAY-QR / banking app', lang),
      accent: '#005baa',
      bg: '#eff6ff',
      icon: <CreditCard size={19} color="#005baa" />,
    },
  ];

  return (
    <div className="payment-step checkout-shell">
      {/* Top Navigation & Seats Status */}
      <div className="checkout-toolbar">
        <button
          type="button"
          onClick={onBack}
          className="booking-btn-back"
          title={t('Quay lại sơ đồ chọn ghế', 'Back to seat selection', lang)}
        >
          <ChevronLeft size={18} />
          <span>{t('Quay lại chọn ghế', 'Back to seat selection', lang)}</span>
          {selectedSeats.length > 0 && (
            <span style={{
              marginLeft: 4, padding: '2px 9px', borderRadius: 99,
              fontSize: 11.5, fontWeight: 800,
              background: 'linear-gradient(135deg, #fef3c7, #fde68a)', color: '#92400e', border: '1px solid #f59e0b',
            }}>
              Đang giữ {selectedSeats.length} ghế
            </span>
          )}
        </button>

        <div style={{
          fontSize: 12, color: '#15803d',
          display: 'flex', alignItems: 'center', gap: 6,
          background: '#f0fdf4', padding: '6px 14px', borderRadius: 99,
          border: '1px solid #bbf7d0', fontWeight: 600,
          boxShadow: '0 1px 2px rgba(0,0,0,0.03)'
        }}>
          <Check size={14} strokeWidth={2.5} />
          <span>{t('Ghế bạn đã chọn được giữ cố định trong phiên này', 'Selected seats are reserved for your session', lang)}</span>
        </div>
      </div>

      {/* TOP 2-COLUMN GRID */}
      <div className="payment-top-grid checkout-primary-column">
        {/* CARD 1: THÔNG TIN ĐẶT VÉ */}
        <div className="aurora-booking-card checkout-booking-card" style={{ padding: '22px 24px', display: 'flex', flexDirection: 'column', gap: 16 }}>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
            <h2 style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', margin: 0, display: 'flex', alignItems: 'center', gap: 7 }}>
              <Ticket size={16} color="#f4c04a" /> {t('Thông tin đặt vé', 'Booking summary', lang)}
            </h2>
            <span style={{ fontSize: 11, fontWeight: 700, color: '#475569', background: '#f1f5f9', padding: '3px 9px', borderRadius: 99 }}>
              {selectedSeats.length} {t('ghế đã chọn', 'seats chosen', lang)}
            </span>
          </div>

          <div style={{ display: 'flex', gap: 16, alignItems: 'flex-start' }}>
            {(movie.poster || movie.posterUrl) && (
              <img
                src={movie.poster || movie.posterUrl}
                alt=""
                style={{ width: 68, height: 96, objectFit: 'cover', borderRadius: 10, flexShrink: 0, boxShadow: '0 4px 12px rgba(0,0,0,0.12)' }}
                onError={e => { (e.target as HTMLImageElement).style.display = 'none'; }}
              />
            )}
            <div style={{ flex: 1 }}>
              <div style={{ fontSize: 17, fontWeight: 900, color: '#0d1b2e', marginBottom: 6, lineHeight: 1.3 }}>
                {movie.title}
              </div>
              <div style={{ display: 'flex', gap: 6, marginBottom: 8, flexWrap: 'wrap' }}>
                {(movie.format || 'Dolby Atmos 4K') && (
                  <span style={{ fontSize: 10, fontWeight: 700, background: '#0d1b2e', color: '#f4c04a', padding: '2px 7px', borderRadius: 4 }}>
                    {movie.format || 'Dolby Atmos 4K'}
                  </span>
                )}
                {(movie.ageRating || movie.rating) && (
                  <span style={{ fontSize: 10, fontWeight: 800, background: ratingColor(movie.ageRating || movie.rating), color: '#ffffff', padding: '2px 6px', borderRadius: 4 }}>
                    {movie.ageRating || movie.rating}
                  </span>
                )}
              </div>
              {[
                { icon: <MapPin size={13} color="#f4c04a" />, v: theater || showtime.theater_name, bold: true },
                { icon: <Film size={13} color="#f4c04a" />, v: showtime.screen_name, bold: false },
                { icon: <Calendar size={13} color="#f4c04a" />, v: fmtDateFull(showtime.starts_at, lang), bold: false },
              ].map((r, i) => (
                <div key={i} style={{ display: 'flex', gap: 8, fontSize: 12.5, color: '#334155', marginBottom: 4, alignItems: 'center' }}>
                  <span style={{ flexShrink: 0 }}>{r.icon}</span>
                  <span style={{ fontWeight: r.bold ? 700 : 500 }}>{r.v}</span>
                </div>
              ))}
            </div>
          </div>

          {/* Seats chips */}
          <div style={{ background: '#f8fafc', borderRadius: 12, padding: '14px 16px', border: '1px solid #e2e8f0' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 }}>
              <div style={{ fontSize: 11, color: '#64748b', fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.5 }}>
                {t('Vị trí ghế đã chọn', 'Selected seats', lang)}
              </div>
              <span style={{ fontSize: 11, color: '#94a3b8' }}>
                {t('Bấm "Quay lại" để đổi vị trí', 'Click "Back" to adjust seats', lang)}
              </span>
            </div>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 7 }}>
              {selectedSeats.map((s: Seat) => {
                const isCpl = s.seat_type === 'COUPLE' || s.seat_type === 'DOUBLE';
                const isVip = s.seat_type === 'VIP';
                const seatPrice = getSeatPrice(s, Number(ticketPrice));
                return (
                  <span key={s.id} style={{
                    display: 'inline-flex', alignItems: 'center', gap: 6,
                    padding: '5px 12px', borderRadius: 8, fontSize: 12.5, fontWeight: 800,
                    background: isVip ? '#fef3c7' : isCpl ? '#fce7f3' : '#e0e7ff',
                    border: '1.5px solid',
                    borderColor: isVip ? '#f59e0b' : isCpl ? '#f472b6' : '#818cf8',
                    color: isVip ? '#92400e' : isCpl ? '#9d174d' : '#3730a3',
                    boxShadow: '0 1px 3px rgba(0,0,0,0.04)',
                  }}>
                    <span>{s.seat_row}{s.seat_number}</span>
                    <span style={{ fontSize: 10, opacity: 0.8, fontWeight: 700 }}>
                      ({isVip ? 'VIP' : isCpl ? t('Đôi', 'Couple', lang) : t('Thường', 'Std', lang)})
                    </span>
                    <span style={{ fontSize: 11, fontWeight: 600, opacity: 0.9 }}>
                      · {fmtMoney(seatPrice)}
                    </span>
                  </span>
                );
              })}
            </div>
          </div>
        </div>

        {/* CARD 2: COMBO BẮP NƯỚC */}
        <div className="aurora-booking-card checkout-combo-card" style={{ padding: '22px 24px', background: 'linear-gradient(180deg, #fffdf8, #ffffff)', border: '1px solid #fde68a' }}>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 4 }}>
            <h2 style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', margin: 0, display: 'flex', alignItems: 'center', gap: 7 }}>
              🍿 {t('Combo bắp nước', 'Popcorn & drinks', lang)}
            </h2>
            <span style={{ fontSize: 11, fontWeight: 800, color: '#b45309', background: '#fef3c7', padding: '2px 9px', borderRadius: 99, border: '1px solid #fde68a' }}>
              {t('Ưu đãi tại quầy', 'Counter special', lang)}
            </span>
          </div>
          <p style={{ fontSize: 12, color: '#64748b', margin: '0 0 16px' }}>
            {t('Thêm món ăn nhẹ để nhận tại quầy bắp nước rạp chiếu phim.', 'Add snacks to pick up at the cinema concession counter.', lang)}
          </p>

          <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
            {combos.map((combo: Combo) => {
              const quantity = comboQuantities[combo.id] || 0;
              const hasQty = quantity > 0;
              return (
                <div
                  key={combo.id}
                  className="combo-option-card"
                  style={{
                    border: hasQty ? '1.5px solid #f59e0b' : '1px solid #e2e8f0',
                    background: hasQty ? '#fffaf0' : '#ffffff',
                    boxShadow: hasQty ? '0 3px 12px rgba(244,192,74,0.12)' : '0 1px 3px rgba(0,0,0,0.02)',
                  }}
                >
                  <div style={{
                    width: 64, height: 64, borderRadius: 12, overflow: 'hidden',
                    background: hasQty ? '#fde68a' : '#f8fafc',
                    display: 'flex', alignItems: 'center', justifyContent: 'center',
                    fontSize: 26, flexShrink: 0, border: '1px solid #e2e8f0',
                  }}>
                    {combo.imageUrl ? (
                      <img
                        src={combo.imageUrl}
                        alt={combo.name}
                        style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }}
                      />
                    ) : (
                      combo.id.includes('cheese') ? '🧀' : combo.id.includes('family') ? '🎉' : '🍿'
                    )}
                  </div>
                  <div style={{ flex: 1 }}>
                    <div style={{ fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>{combo.name}</div>
                    <div style={{ fontSize: 11.5, color: '#64748b', marginTop: 2 }}>{combo.description}</div>
                    <div style={{ fontSize: 13, color: '#b45309', fontWeight: 900, marginTop: 4 }}>{fmtMoney(combo.price)}</div>
                  </div>
                  <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <button
                      type="button"
                      onClick={() => onChangeCombo(combo.id, -1)}
                      disabled={!quantity}
                      style={{
                        width: 30, height: 30, borderRadius: 8,
                        border: '1px solid #cbd5e1',
                        background: '#ffffff',
                        color: quantity ? '#0d1b2e' : '#cbd5e1',
                        cursor: quantity ? 'pointer' : 'not-allowed',
                        fontSize: 16, fontWeight: 700,
                        display: 'flex', alignItems: 'center', justifyContent: 'center',
                        transition: 'all 0.15s',
                      }}
                    >
                      −
                    </button>
                    <strong style={{ minWidth: 20, textAlign: 'center', color: '#0d1b2e', fontSize: 14 }}>
                      {quantity}
                    </strong>
                    <button
                      type="button"
                      onClick={() => onChangeCombo(combo.id, 1)}
                      style={{
                        width: 30, height: 30, borderRadius: 8, border: 0,
                        background: '#0d1b2e', color: '#f4c04a',
                        cursor: 'pointer', fontSize: 16, fontWeight: 700,
                        display: 'flex', alignItems: 'center', justifyContent: 'center',
                        boxShadow: '0 2px 6px rgba(13,27,46,0.2)',
                        transition: 'all 0.15s',
                      }}
                    >
                      +
                    </button>
                  </div>
                </div>
              );
            })}
            {!combos.length && <div className="checkout-empty-products"><span>🍿</span><b>{t('Chưa có combo đang mở bán', 'No combos currently available', lang)}</b><small>{t('Danh mục sẽ hiển thị khi hàng hóa được kích hoạt trong Aurora DB.', 'Items appear when activated in Aurora DB.', lang)}</small></div>}
          </div>

          {comboTotal > 0 && (
            <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: 14, paddingTop: 12, borderTop: '1px solid #fde68a', fontSize: 13 }}>
              <span style={{ color: '#64748b', fontWeight: 600 }}>{t('Tạm tính combo', 'Combo subtotal', lang)}</span>
              <strong style={{ color: '#b45309' }}>{fmtMoney(comboTotal)}</strong>
            </div>
          )}
        </div>
      </div>

      {/* CARD 3: MÃ GIẢM GIÁ */}
      <div className="aurora-booking-card checkout-voucher-card" style={{ padding: '20px 24px' }}>
        <h2 style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', margin: '0 0 14px', display: 'flex', alignItems: 'center', gap: 7 }}>
          <Gift size={16} color="#f4c04a" /> {t('Mã giảm giá', 'Promo code & Vouchers', lang)}
        </h2>

        {voucherInfo ? (
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '12px 16px', background: '#f0fdf4', borderRadius: 10, border: '1.5px solid #86efac' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
              <div style={{ width: 34, height: 34, borderRadius: '50%', background: '#dcfce7', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                <Tag size={16} color="#16a34a" />
              </div>
              <div>
                <div style={{ fontSize: 14, fontWeight: 900, color: '#15803d', letterSpacing: 0.5 }}>
                  {voucherCode.toUpperCase()}
                </div>
                <div style={{ fontSize: 12, color: '#16a34a', fontWeight: 600 }}>
                  {voucherInfo.desc} · Giảm {fmtMoney(voucherInfo.discount)}
                </div>
              </div>
            </div>
            <button
              onClick={onRemoveVoucher}
              title={t('Hủy áp dụng', 'Remove code', lang)}
              style={{ border: 0, background: '#ffffff', borderRadius: '50%', width: 28, height: 28, display: 'flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer', color: '#94a3b8', boxShadow: '0 1px 3px rgba(0,0,0,0.06)' }}
            >
              <X size={15} />
            </button>
          </div>
        ) : (
          <div>
            <div style={{ display: 'flex', gap: 10 }}>
              <div style={{ position: 'relative', flex: 1 }}>
                <input
                  value={voucherCode}
                  onChange={e => setVoucherCode(e.target.value.toUpperCase())}
                  onKeyDown={e => e.key === 'Enter' && onApplyVoucher()}
                  placeholder={t('Nhập mã voucher từ mục Ưu đãi', 'Enter a code from Current Offers', lang)}
                  style={{
                    width: '100%', padding: '11px 16px',
                    border: '1.5px solid #e2e8f0', borderRadius: 10,
                    fontSize: 13.5, outline: 'none', fontFamily: 'inherit',
                    textTransform: 'uppercase', letterSpacing: 0.5,
                    transition: 'border-color 0.2s',
                  }}
                  onFocus={e => (e.target.style.borderColor = '#0d1b2e')}
                  onBlur={e => (e.target.style.borderColor = '#e2e8f0')}
                />
              </div>
              <button
                onClick={onApplyVoucher}
                disabled={voucherLoading || !voucherCode.trim()}
                style={{
                  padding: '0 22px',
                  background: 'linear-gradient(135deg, #0d1b2e, #0d1b2e)',
                  color: '#f4c04a',
                  border: 0, borderRadius: 10,
                  fontWeight: 800, fontSize: 13.5,
                  cursor: voucherLoading || !voucherCode.trim() ? 'not-allowed' : 'pointer',
                  opacity: voucherLoading || !voucherCode.trim() ? 0.6 : 1,
                  boxShadow: '0 2px 8px rgba(13,27,46,0.2)',
                  transition: 'all 0.2s',
                }}
              >
                {voucherLoading ? t('Đang kiểm tra...', 'Checking...', lang) : t('Áp dụng', 'Apply', lang)}
              </button>
            </div>

            {/* Quick coupon tags */}
            <div style={{ marginTop: 12, display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ fontSize: 11.5, color: '#64748b', fontWeight: 600 }}>💡 {t('Thử mã:', 'Try promo codes:', lang)}</span>
              {(voucherSuggestions as VoucherSuggestion[]).slice(0, 4).map(p => (
                <button
                  key={p.code}
                  type="button"
                  onClick={() => setVoucherCode(p.code)}
                  style={{
                    background: '#f8fafc', border: '1px dashed #cbd5e1',
                    padding: '3px 9px', borderRadius: 6,
                    fontSize: 11, fontWeight: 700, color: '#0d1b2e',
                    cursor: 'pointer', display: 'flex', alignItems: 'center', gap: 4,
                    transition: 'all 0.15s',
                  }}
                  onMouseEnter={e => {
                    (e.currentTarget as HTMLElement).style.borderColor = '#f59e0b';
                    (e.currentTarget as HTMLElement).style.background = '#fef3c7';
                    (e.currentTarget as HTMLElement).style.color = '#92400e';
                  }}
                  onMouseLeave={e => {
                    (e.currentTarget as HTMLElement).style.borderColor = '#cbd5e1';
                    (e.currentTarget as HTMLElement).style.background = '#f8fafc';
                    (e.currentTarget as HTMLElement).style.color = '#0d1b2e';
                  }}
                >
                  <span>{p.code}</span>
                  <span style={{ fontSize: 9.5, opacity: 0.75 }}>({p.name})</span>
                </button>
              ))}
            </div>
          </div>
        )}

        {voucherError && (
          <div style={{ marginTop: 10, fontSize: 12.5, color: '#dc2626', display: 'flex', alignItems: 'center', gap: 6 }}>
            <AlertCircle size={14} /> {voucherError}
          </div>
        )}
      </div>

      {/* CARD 4: PHƯƠNG THỨC THANH TOÁN */}
      <div className="aurora-booking-card checkout-payment-card" style={{ padding: '22px 24px' }}>
        <h2 style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', margin: '0 0 16px', display: 'flex', alignItems: 'center', gap: 7 }}>
          <CreditCard size={16} color="#f4c04a" /> {t('Phương thức thanh toán', 'Payment method', lang)}
        </h2>

        <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
          {PAY_METHODS.map(pm => {
            const isChecked = payMethod === pm.id;
            return (
              <label
                key={pm.id}
                className={`checkout-payment-option ${isChecked ? 'active' : ''}`}
                style={{
                  display: 'flex', alignItems: 'center', gap: 12,
                  padding: '13px 16px', borderRadius: 12,
                  border: `1.5px solid ${isChecked ? pm.accent : '#e2e8f0'}`,
                  background: isChecked ? '#f8fafc' : '#ffffff',
                  cursor: 'pointer', transition: 'all 0.15s ease',
                  boxShadow: isChecked ? '0 2px 10px rgba(13,27,46,0.07)' : 'none',
                }}
              >
                <input
                  type="radio"
                  name="payMethod"
                  value={pm.id}
                  checked={isChecked}
                  onChange={() => setPayMethod(pm.id)}
                  style={{ accentColor: pm.accent, width: 17, height: 17, flexShrink: 0 }}
                />
                <div style={{
                  width: 38, height: 38, borderRadius: 10,
                  background: pm.bg,
                  display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0
                }}>
                  {pm.icon}
                </div>
                <div style={{ flex: 1, minWidth: 0 }}>
                  <div style={{ fontSize: 14, fontWeight: 700, color: '#0d1b2e', lineHeight: 1.3 }}>
                    {pm.title}
                  </div>
                  <div style={{ fontSize: 12, color: '#64748b', marginTop: 2, lineHeight: 1.3 }}>
                    {pm.desc}
                  </div>
                </div>
                {isChecked && (
                  <Check size={17} color={pm.accent} style={{ flexShrink: 0 }} />
                )}
              </label>
            );
          })}
        </div>
      </div>

      {/* CARD 5: THÔNG TIN NGƯỜI ĐẶT */}
      {user && (
        <div className="aurora-booking-card checkout-customer-card" style={{ padding: '20px 24px' }}>
          <h2 style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', margin: '0 0 14px', display: 'flex', alignItems: 'center', gap: 7 }}>
            <User size={16} color="#f4c04a" /> {t('Thông tin người đặt vé', 'Customer information', lang)}
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 14 }}>
            {[
              { label: t('Họ và tên', 'Full Name', lang), val: user.fullName || 'Khách hàng Aurora' },
              { label: 'Email', val: user.email },
              { label: t('Số điện thoại', 'Phone', lang), val: user.phone || t('Đã liên kết', 'Linked', lang) },
            ].map(r => (
              <div key={r.label} style={{ background: '#f8fafc', padding: '10px 14px', borderRadius: 8, border: '1px solid #e2e8f0' }}>
                <div style={{ fontSize: 11, color: '#64748b', fontWeight: 600 }}>{r.label}</div>
                <div style={{ fontSize: 13.5, fontWeight: 800, color: '#0d1b2e', marginTop: 2 }}>{r.val}</div>
              </div>
            ))}
          </div>
          <div style={{ marginTop: 10, fontSize: 11.5, color: '#64748b' }}>
            📧 {t('Vé điện tử và mã QR check-in vào phòng chiếu sẽ được gửi tới email trên.', 'E-tickets and QR codes will be sent to the email above.', lang)}
          </div>
        </div>
      )}

      {/* CARD 6: BẢNG TỔNG KẾT THANH TOÁN */}
      <div className="aurora-booking-card checkout-totals-card" style={{ padding: '20px 24px', background: '#f8fafc' }}>
        <div style={{ fontSize: 13.5, fontWeight: 900, textTransform: 'uppercase', letterSpacing: 0.5, color: '#0d1b2e', marginBottom: 14 }}>
          {t('Chi tiết thanh toán đơn hàng', 'Order payment breakdown', lang)}
        </div>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
          {selectedSeats.map((s: Seat) => (
            <div key={s.id} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}>
              <span style={{ color: '#475569' }}>
                {t('Vé ghế', 'Seat ticket', lang)} {s.seat_row}{s.seat_number} ({s.seat_type === 'VIP' ? 'VIP' : s.seat_type === 'DOUBLE' ? t('Đôi', 'Double', lang) : t('Thường', 'Std', lang)})
              </span>
              <span style={{ fontWeight: 700, color: '#0d1b2e' }}>
                {fmtMoney(getSeatPrice(s, Number(ticketPrice)))}
              </span>
            </div>
          ))}
          {comboItems.map(({ combo, quantity }: { combo: Combo; quantity: number }) => (
            <div key={combo.id} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}>
              <span style={{ color: '#475569' }}>{combo.name} × {quantity}</span>
              <span style={{ fontWeight: 700, color: '#0d1b2e' }}>{fmtMoney(combo.price * quantity)}</span>
            </div>
          ))}
          {discount > 0 && (
            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}>
              <span style={{ color: '#16a34a', fontWeight: 700 }}>🏷 {t('Giảm giá voucher', 'Voucher discount', lang)}</span>
              <span style={{ fontWeight: 800, color: '#16a34a' }}>-{fmtMoney(discount)}</span>
            </div>
          )}
          <div style={{ height: 1, background: '#cbd5e1', margin: '6px 0' }} />
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
            <span style={{ fontSize: 15, fontWeight: 900, color: '#0d1b2e' }}>{t('TỔNG CỘNG THANH TOÁN', 'TOTAL AMOUNT', lang)}</span>
            <span style={{ fontSize: 22, fontWeight: 900, color: '#b45309' }}>{fmtMoney(totalFinal)}</span>
          </div>
        </div>
      </div>

      {error && <div style={errStyle}>{error}</div>}
    </div>
  );
}

/* ─── Shared styles ─── */
const errStyle: React.CSSProperties = {
  marginTop:14, padding:'10px 14px',
  background:'#fef2f2', border:'1px solid #fecaca',
  borderRadius:8, fontSize:12.5, color:'#b91c1c',
};
