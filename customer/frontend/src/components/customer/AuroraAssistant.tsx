/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/AuroraAssistant.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: bookings, showtimes, movies, theaters, vouchers
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { FormEvent, type MouseEvent as ReactMouseEvent, type PointerEvent as ReactPointerEvent, useEffect, useMemo, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { ArrowRight, Bot, Clock3, Film, MapPin, Minimize2, RotateCcw, Send, Sparkles, Tag, ThumbsDown, ThumbsUp } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AuroraAssistant.css';
import AuroraMascot3D, { Mascot3DPose, Mascot3DExpression, Mascot3DConfig } from './AuroraMascot3D'; // Nạp module/thành phần từ ./AuroraMascot3D
// Compatibility aliases so existing code keeps working
type AuroraExpression = Mascot3DExpression;
type AuroraBehavior   = Mascot3DPose;

type Language = 'vi' | 'en';
type CustomerUser = { id?: number; fullName: string; email: string } | null;
type MascotPose = 'wave' | 'advisor' | 'thinking' | 'intro' | 'notify' | 'thanks';
type MascotPosition = { x: number; y: number };

const MASCOT_POSITION_KEY = 'aurora-assistant-position';

type MovieRecommendation = {
  id: number;
  title: string;
  genre?: string;
  ageRating?: string;
  format?: string;
  posterUrl?: string;
  upcomingShowtimeCount?: number;
  minTicketPrice?: number | null;
  nextShowtimes?: Array<{ id: number; startsAt: string; price: number; screenName: string; theaterId: number; theaterName: string }>;
};

type AiComboPrefill = { id: string; name: string; price: number; quantity: number };
type AiBookingPrefill = {
  seatLabels?: string[];
  combos?: AiComboPrefill[];
  comboId?: string;
  comboName?: string;
  comboQty?: number;
  autoProceedToPayment?: boolean;
};
type AssistantAction = {
  type: string;
  label: string;
  prompt?: string;
  payload?: {
    movie: MovieRecommendation;
    showtime: NonNullable<MovieRecommendation['nextShowtimes']>[number];
    seatLabels?: string[];
    combos?: AiComboPrefill[];
    comboId?: string;
    comboName?: string;
    comboQty?: number;
    autoProceedToPayment?: boolean;
  };
};
type ChatSeatItem = {
  i?: number;
  r: string;
  n: number;
  t: 'S' | 'V' | 'C';
  a: 0 | 1;
  p: number;
};
type ChatSeatMap = {
  showtimeId: number;
  screenName: string;
  theaterName: string;
  maxCol: number;
  seats: ChatSeatItem[];
};
type RetryMessage = { text: string; clientMessageId: string };
type ChatMessage = {
  id: number | string;
  sender: 'USER' | 'ASSISTANT';
  text: string;
  intent?: string;
  pose?: MascotPose;
  motion?: string;
  recommendations?: MovieRecommendation[];
  actions?: AssistantAction[];
  autoExecuteAction?: boolean;
  seatMap?: ChatSeatMap | null;
};

type Props = {
  apiUrl: string;
  language: Language;
  user: CustomerUser;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onNavigate: (destination: string) => void;
  onMovieSelect: (movie: MovieRecommendation) => void;
  onShowtimeSelect: (movie: MovieRecommendation, showtime: NonNullable<MovieRecommendation['nextShowtimes']>[number], prefill?: AiBookingPrefill) => void;
  page: string;
};

const TOUR_STEPS = {
  vi: [
    { key: 'search', title: 'Tìm phim trong vài giây', body: 'Nhấn kính lúp để tìm theo tên phim, thể loại hoặc nội dung bạn yêu thích.' },
    { key: 'movies', title: 'Khám phá phim đang chiếu', body: 'Xem trailer, độ tuổi, định dạng và chọn ngay phim phù hợp với bạn.' },
    { key: 'schedule', title: 'Chọn lịch chiếu thuận tiện', body: 'Lọc theo rạp và ngày để tìm suất chiếu gần bạn nhất.' },
    { key: 'offers', title: 'Đừng bỏ lỡ ưu đãi', body: 'Kiểm tra voucher đang hiệu lực trước khi thanh toán để có mức giá tốt hơn.' },
    { key: 'account', title: 'Mọi thứ nằm trong tài khoản', body: 'Quản lý vé, điểm thưởng, hạng thành viên và thông tin cá nhân tại đây.' },
  ],
  en: [
    { key: 'search', title: 'Find a movie in seconds', body: 'Use search to find a title, genre or story you love.' },
    { key: 'movies', title: 'Explore movies', body: 'Watch trailers, check ratings and formats, then choose your movie.' },
    { key: 'schedule', title: 'Pick a convenient showtime', body: 'Filter by cinema and date to find the best session near you.' },
    { key: 'offers', title: 'Never miss an offer', body: 'Check active vouchers before checkout for a better price.' },
    { key: 'account', title: 'Everything in your account', body: 'Manage tickets, points, membership and personal information here.' },
  ],
};

const WELCOME: Record<Language, string> = {
  vi: 'Xin chào! Mình là Aurora ✦ Mình có thể gợi ý phim từ lịch chiếu thật, kiểm tra giá vé và hướng dẫn bạn đặt chỗ.',
  en: 'Hi! I’m Aurora ✦ I can recommend movies from live showtimes, check ticket prices and guide your booking.',
};

const POSE_MOTIONS: Record<MascotPose, AuroraBehavior> = { wave: 'wave', advisor: 'point', thinking: 'think', intro: 'clap', notify: 'announce', thanks: 'heart' };
const POSE_EXPRESSIONS: Record<MascotPose, AuroraExpression> = { wave: 'happy', advisor: 'focused', thinking: 'thinking', intro: 'excited', notify: 'surprised', thanks: 'love' };
const MASCOT_3D_SIZE_CHAT   = 50;
const MASCOT_3D_SIZE_BUTTON = 82;
const MASCOT_3D_SIZE_TOUR   = 130;
const IDLE_POSES: MascotPose[] = ['wave', 'thinking', 'intro', 'notify', 'thanks'];

const PAGE_EXPRESSIONS: Record<string, AuroraExpression[]> = {
  home: ['happy', 'focused'], schedule: ['curious', 'focused'], movies: ['excited', 'love'], theaters: ['curious', 'surprised'],
  'ticket-prices': ['focused', 'curious'], offers: ['love', 'excited'], membership: ['happy', 'love'], support: ['focused', 'happy'], booking: ['surprised', 'focused'],
  account: ['happy', 'focused'], 'movie-detail': ['excited', 'surprised'], 'auth-login': ['curious', 'happy'], 'auth-register': ['happy', 'excited'],
  'footer-faq': ['curious', 'focused'], 'footer-booking-guide': ['focused', 'happy'], 'footer-privacy': ['focused', 'curious'], 'footer-terms': ['focused', 'surprised'],
};
const PAGE_POSES: Record<string, MascotPose> = { home: 'wave', schedule: 'advisor', movies: 'intro', theaters: 'thinking', 'ticket-prices': 'thinking', offers: 'notify', membership: 'thanks', support: 'advisor', booking: 'advisor', account: 'thanks', 'movie-detail': 'intro', 'auth-login': 'wave', 'auth-register': 'thanks', 'footer-faq': 'thinking', 'footer-booking-guide': 'advisor', 'footer-privacy': 'thinking', 'footer-terms': 'advisor' };

function createClientMessageId() { // Hàm xử lý nghiệp vụ: createClientMessageId
  const cryptoWithUuid = globalThis.crypto as Crypto & { randomUUID?: () => string };
  const randomPart = cryptoWithUuid?.randomUUID?.() || Math.random().toString(36).slice(2);
  return `aurora-${Date.now()}-${randomPart}`;
}

function ChatSeatMapWidget({ seatMap, apiUrl, language, disabled, onConfirm }: {
  seatMap: ChatSeatMap;
  apiUrl: string;
  language: Language;
  disabled?: boolean;
  onConfirm: (labels: string[]) => void;
}) {
  const [liveSeats, setLiveSeats] = useState<ChatSeatItem[]>(seatMap.seats);
  const [selected, setSelected] = useState<string[]>([]);
  const [submitted, setSubmitted] = useState(false);
  const [holding, setHolding] = useState(false);
  const [holdError, setHoldError] = useState('');
  const [holdLocked, setHoldLocked] = useState(false);

  useEffect(() => {
    setLiveSeats(seatMap.seats);
  }, [seatMap.showtimeId, seatMap.seats]);

  const rows = useMemo(() => {
    const grouped = new Map<string, ChatSeatItem[]>();
    for (const s of liveSeats) {
      const list = grouped.get(s.r) || [];
      list.push(s);
      grouped.set(s.r, list);
    }
    return Array.from(grouped.entries())
      .sort(([a], [b]) => a.localeCompare(b))
      .map(([rowLabel, items]) => ({
        rowLabel,
        items: [...items].sort((x, y) => x.n - y.n),
      }));
  }, [liveSeats]);

  const seatLookup = useMemo(() => {
    const map = new Map<string, ChatSeatItem>();
    for (const s of liveSeats) map.set(`${s.r}${s.n}`, s);
    return map;
  }, [liveSeats]);

  const availableCount = useMemo(() => liveSeats.filter(s => s.a === 1).length, [liveSeats]);
  const selectedTotal = useMemo(() => selected.reduce((sum, lbl) => sum + (seatLookup.get(lbl)?.p || 0), 0), [selected, seatLookup]);
  const isLocked = Boolean(disabled || submitted);

  async function refreshLiveSeats() {
    try {
      const res = await fetch(`${apiUrl}?action=showtime_seats&showtime_id=${seatMap.showtimeId}`, { credentials: 'include', cache: 'no-store' });
      const data = await res.json();
      if (!res.ok || !Array.isArray(data.seats)) return;
      const refreshed: ChatSeatItem[] = data.seats.map((s: any) => {
        const sType = String(s.seat_type || 'STANDARD').toUpperCase();
        return {
          i: Number(s.id),
          r: String(s.seat_row || '').toUpperCase(),
          n: Number(s.seat_number || 0),
          t: sType === 'VIP' ? 'V' : (sType === 'COUPLE' || sType === 'DOUBLE' ? 'C' : 'S'),
          a: s.is_available ? 1 : 0,
          p: Math.round(Number(s.price || 0)),
        };
      });
      setLiveSeats(refreshed);
      const availSet = new Set(refreshed.filter(x => x.a === 1).map(x => `${x.r}${x.n}`));
      setSelected(prev => prev.filter(lbl => availSet.has(lbl)));
    } catch { /* ignore */ }
  }

  async function toggleSeat(seat: ChatSeatItem) {
    if (isLocked || holding || seat.a !== 1) return;
    const label = `${seat.r}${seat.n}`;
    const already = selected.includes(label);
    if (!already && selected.length >= 8) {
      setHoldError(language === 'vi' ? 'Chỉ chọn tối đa 8 ghế mỗi lần đặt.' : 'Maximum 8 seats per booking.');
      return;
    }
    const nextLabels = already ? selected.filter(item => item !== label) : [...selected, label];
    const nextSeatIds = nextLabels.map(lbl => seatLookup.get(lbl)?.i).filter((id): id is number => typeof id === 'number' && id > 0);
    setSelected(nextLabels);
    setHoldError('');

    if (nextSeatIds.length === nextLabels.length && seatMap.showtimeId > 0) {
      setHolding(true);
      try {
        const response = await fetch(`${apiUrl}?action=seat_hold`, {
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ showtimeId: seatMap.showtimeId, seatIds: nextSeatIds }),
        });
        const result = await response.json().catch(() => ({}));
        if (response.ok) {
          setHoldLocked(nextLabels.length > 0);
        } else if (response.status === 401) {
          setHoldLocked(false);
        } else {
          setSelected(selected);
          setHoldError(result.message || (language === 'vi' ? 'Ghế này vừa có khách khác giữ/đặt. Vui lòng chọn ghế khác.' : 'This seat was just taken. Please pick another.'));
          await refreshLiveSeats();
        }
      } catch {
        setSelected(selected);
        setHoldError(language === 'vi' ? 'Không thể kiểm tra giữ ghế lúc này.' : 'Unable to lock seat right now.');
      } finally {
        setHolding(false);
      }
    }
  }

  function handleConfirm() {
    if (isLocked || holding || selected.length === 0) return;
    setSubmitted(true);
    onConfirm(selected);
  }

  const fmtVnd = (n: number) => `${new Intl.NumberFormat('vi-VN').format(n)}đ`;

  return (
    <div className={`aurora-chat-seatmap ${isLocked ? 'is-locked' : ''}`}>
      <div className="aurora-seatmap-head">
        <div>
          <strong>{seatMap.screenName}</strong>
          <span>{seatMap.theaterName}</span>
        </div>
        <em>{availableCount}/{liveSeats.length} {language === 'vi' ? 'trống' : 'free'}</em>
      </div>

      <div className="aurora-seatmap-screen">
        <div className="aurora-seatmap-screen-arc" />
        <span>{language === 'vi' ? 'MÀN HÌNH CHIẾU' : 'CINEMA SCREEN'}</span>
        <small>{language === 'vi' ? 'Tất cả ghế đều hướng về màn hình' : 'All seats face the screen'}</small>
      </div>

      <div className="aurora-seatmap-scroll">
        <div className="aurora-seatmap-grid">
          {rows.map(({ rowLabel, items }) => (
            <div key={rowLabel} className="aurora-seatmap-row">
              <span className="aurora-seatmap-row-label is-left">{rowLabel}</span>
              <div className="aurora-seatmap-cells">
                {items.map(seat => {
                  const label = `${seat.r}${seat.n}`;
                  const isSelected = selected.includes(label);
                  const typeLabel = seat.t === 'V' ? 'VIP' : seat.t === 'C' ? (language === 'vi' ? 'Ghế đôi' : 'Couple') : (language === 'vi' ? 'Ghế thường' : 'Standard');
                  return (
                    <button
                      key={label}
                      type="button"
                      disabled={isLocked || seat.a !== 1}
                      onClick={() => toggleSeat(seat)}
                      className={`aurora-seat-btn type-${seat.t} ${seat.a !== 1 ? 'is-taken' : ''} ${isSelected ? 'is-selected' : ''}`}
                      title={`${label} · ${typeLabel} · ${fmtVnd(seat.p)}`}
                      aria-label={`${label} ${typeLabel} ${seat.a === 1 ? fmtVnd(seat.p) : (language === 'vi' ? 'Đã bán' : 'Taken')}`}
                      aria-pressed={isSelected}
                    >
                      {label}
                    </button>
                  );
                })}
              </div>
              <span className="aurora-seatmap-row-label is-right">{rowLabel}</span>
            </div>
          ))}
        </div>
      </div>

      <div className="aurora-seatmap-legend">
        <span><i className="swatch type-S" />{language === 'vi' ? 'Ghế thường' : 'Standard'}</span>
        <span><i className="swatch type-V" />{language === 'vi' ? 'Ghế VIP' : 'VIP'}</span>
        <span><i className="swatch type-C" />{language === 'vi' ? 'Ghế đôi' : 'Couple'}</span>
        <span><i className="swatch is-selected" />{language === 'vi' ? 'Đang chọn' : 'Selected'}</span>
        <span><i className="swatch is-taken" />{language === 'vi' ? 'Đã bán' : 'Sold'}</span>
      </div>

      {holdError && <div className="aurora-seatmap-error">{holdError}</div>}

      <div className="aurora-seatmap-foot">
        <div className="aurora-seatmap-summary">
          {selected.length > 0 ? (
            <>
              <b>{language === 'vi' ? 'Đã chọn:' : 'Selected:'} {selected.join(', ')}{holdLocked ? (language === 'vi' ? ' · Đã giữ ghế' : ' · Held') : ''}</b>
              <span>{fmtVnd(selectedTotal)}</span>
            </>
          ) : (
            <small>{language === 'vi' ? 'Chạm vào ghế trên sơ đồ để chọn và giữ chỗ (tối đa 8 ghế)' : 'Tap seats to select & hold (max 8)'}</small>
          )}
        </div>
        <button
          type="button"
          className="aurora-seatmap-confirm"
          disabled={isLocked || holding || selected.length === 0}
          onClick={handleConfirm}
        >
          {submitted
            ? (language === 'vi' ? 'Đã xác nhận ghế ✓' : 'Seats confirmed ✓')
            : holding
              ? (language === 'vi' ? 'Đang khóa ghế…' : 'Locking seats…')
              : (language === 'vi' ? 'Xác nhận ghế & Chọn Combo' : 'Confirm seats & Combo')}
          {!submitted && !holding && <ArrowRight size={13} />}
        </button>
      </div>
    </div>
  );
}

export default function AuroraAssistant({ apiUrl, language, user, open, onOpenChange, onNavigate, onMovieSelect, onShowtimeSelect, page }: Props) { // Hàm xử lý nghiệp vụ: AuroraAssistant
  const [messages, setMessages] = useState<ChatMessage[]>([]); // State lưu trạng thái "messages" hiển thị và cập nhật trên giao diện
  const [suggestions, setSuggestions] = useState<string[]>([]); // State lưu trạng thái "suggestions" hiển thị và cập nhật trên giao diện
  const [input, setInput] = useState(''); // State lưu trạng thái "input" hiển thị và cập nhật trên giao diện
  const [loading, setLoading] = useState(false); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [ready, setReady] = useState(false); // State lưu trạng thái "ready" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [retryMessage, setRetryMessage] = useState<RetryMessage | null>(null);
  const [messageFeedback, setMessageFeedback] = useState<Record<string, 'helpful' | 'unhelpful'>>({}); // State lưu trạng thái "messageFeedback" hiển thị và cập nhật trên giao diện
  const [reloadKey, setReloadKey] = useState(0); // State lưu trạng thái "reloadKey" hiển thị và cập nhật trên giao diện
  const [tourOpen, setTourOpen] = useState(false); // State lưu trạng thái "tourOpen" hiển thị và cập nhật trên giao diện
  const [tourStep, setTourStep] = useState(0); // State lưu trạng thái "tourStep" hiển thị và cập nhật trên giao diện
  const [targetRect, setTargetRect] = useState<DOMRect | null>(null);
  const [showTeaser, setShowTeaser] = useState(() => !localStorage.getItem('aurora-ai-teaser-seen')); // State lưu trạng thái "showTeaser" hiển thị và cập nhật trên giao diện
  const [mascotPose, setMascotPose] = useState<MascotPose>('wave');
  const [expression, setExpression] = useState<AuroraExpression>('happy');
  const [mascotConfig, setMascotConfig] = useState<Mascot3DConfig>({});
  const [mascotPressed, setMascotPressed] = useState(false); // State lưu trạng thái "mascotPressed" hiển thị và cập nhật trên giao diện
  const [mascotDragging, setMascotDragging] = useState(false); // State lưu trạng thái "mascotDragging" hiển thị và cập nhật trên giao diện
  const [mascotPosition, setMascotPosition] = useState<MascotPosition | null>(() => {
    try {
      const stored = JSON.parse(localStorage.getItem(MASCOT_POSITION_KEY) || 'null'); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
      return Number.isFinite(stored?.x) && Number.isFinite(stored?.y) ? stored : null;
    } catch { return null; }
  });
  const mascotButtonRef = useRef<HTMLButtonElement>(null);
  const mascotDrag = useRef({ active: false, moved: false, pointerId: -1, offsetX: 0, offsetY: 0, x: 0, y: 0 }); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "mascotDrag" không gây render lại
  const suppressMascotClick = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "suppressMascotClick" không gây render lại
  const listRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const poseBeforeInteraction = useRef<MascotPose>('wave');
  const expressionBeforeInteraction = useRef<AuroraExpression>('happy');
  const requestVersion = useRef(0); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "requestVersion" không gây render lại
  const steps = TOUR_STEPS[language];
  const currentStep = steps[tourStep];
  const poseStatus = language === 'vi'
    ? { wave: 'Sẵn sàng hỗ trợ', advisor: 'Đang tư vấn', thinking: 'Đang suy nghĩ', intro: 'Đang giới thiệu phim', notify: 'Có thông tin mới', thanks: 'Cảm ơn bạn' }[mascotPose]
    : { wave: 'Ready to help', advisor: 'Advising you', thinking: 'Thinking', intro: 'Presenting a movie', notify: 'New information', thanks: 'Thank you' }[mascotPose];

  const starterMessages = useMemo<ChatMessage[]>(() => [{ id: 'welcome', sender: 'ASSISTANT', text: WELCOME[language] }], [language]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    let cancelled = false;
    fetch(`${apiUrl}?action=mascot_config&_=${Date.now()}`, { credentials: 'include', cache: 'no-store' })
      .then(async response => response.ok ? response.json() : null)
      .then(data => {
        if (cancelled || !data) return;
        const idle = ['float', 'bounce', 'sway'].includes(data.idle_animation) ? data.idle_animation : 'float';
        setMascotConfig({
          bodyColor: data.body_color,
          accentColor: data.accent_color,
          cheekColor: data.cheek_color,
          eyeColor: data.eye_color,
          scarfColor: data.scarf_color,
          idleAnimation: idle,
          enableShadow: data.enable_shadow !== '0',
          enableParticles: data.enable_particles !== '0',
          scaleFactor: Number.parseFloat(data.scale_factor || '1'),
          ambientLight: Number.parseFloat(data.ambient_light || '.6'),
        });
      })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, [apiUrl]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const version = ++requestVersion.current;
    setReady(false);
    setError('');
    fetch(`${apiUrl}?action=ai_assistant&language=${language}&_=${Date.now()}`, { credentials: 'include', cache: 'no-store' })
      .then(async response => {
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'Assistant unavailable');
        if (version !== requestVersion.current) return;
        const loadedMessages: ChatMessage[] = Array.isArray(data.messages) && data.messages.length ? data.messages : starterMessages;
        setMessages(loadedMessages);
        setError('');
        const lastAssistant = [...loadedMessages].reverse().find(message => message.sender === 'ASSISTANT');
        if (lastAssistant?.pose) showPose(lastAssistant.pose);
        setSuggestions(Array.isArray(data.suggestions) ? data.suggestions : []);
        if (user?.id && data.onboardingRequired) {
          const storedStep = Math.max(0, Math.min(steps.length - 1, Number(data.onboardingStep || 0)));
          setTourStep(storedStep);
          window.setTimeout(() => setTourOpen(true), 550);
        } else {
          setTourOpen(false);
        }
      })
      .catch(error => {
        if (version !== requestVersion.current) return;
        setMessages(starterMessages);
        setError(error instanceof Error ? error.message : 'Assistant unavailable');
      })
      .finally(() => { if (version === requestVersion.current) setReady(true); });
  }, [apiUrl, language, user?.id, reloadKey]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (open || tourOpen || loading) return;
    let stopped = false;
    let timer = 0;
    let index = Math.max(0, IDLE_POSES.indexOf(mascotPose));
    const schedule = () => { // Hàm xử lý sự kiện / nghiệp vụ: schedule
      timer = window.setTimeout(() => {
        if (stopped) return;
        index = (index + 1) % IDLE_POSES.length;
        showPose(IDLE_POSES[index]);
        schedule();
      }, 9500 + Math.round(Math.random() * 4500));
    };
    schedule();
    return () => { stopped = true; window.clearTimeout(timer); };
  }, [open, tourOpen, loading]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const options = PAGE_EXPRESSIONS[page] || PAGE_EXPRESSIONS.home;
    const available = options.filter(item => item !== expression);
    const pool = available.length ? available : options;
    const nextExpression = pool[Math.floor(Math.random() * pool.length)];
    setExpression(nextExpression);
    if (!open && !loading) showPose(PAGE_POSES[page] || 'wave', nextExpression);
    logMascotEvent('POSE_VIEW', `page:${page}`, nextExpression);
  }, [page]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!open) return;
    const focusTimer = window.setTimeout(() => {
      listRef.current?.scrollTo({ top: listRef.current.scrollHeight, behavior: 'smooth' });
      inputRef.current?.focus();
    }, 120);
    const closeOnEscape = (event: KeyboardEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: closeOnEscape
      if (event.key === 'Escape') onOpenChange(false);
    };
    window.addEventListener('keydown', closeOnEscape);
    return () => {
      window.clearTimeout(focusTimer);
      window.removeEventListener('keydown', closeOnEscape);
    };
  }, [open, messages, loading, onOpenChange]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!tourOpen || !currentStep) { setTargetRect(null); return; }
    const update = () => { // Hàm xử lý sự kiện / nghiệp vụ: update
      const target = document.querySelector(`[data-aurora-tour="${currentStep.key}"]`);
      setTargetRect(target instanceof HTMLElement ? target.getBoundingClientRect() : null);
    };
    update();
    window.addEventListener('resize', update);
    window.addEventListener('scroll', update, true);
    return () => { window.removeEventListener('resize', update); window.removeEventListener('scroll', update, true); };
  }, [tourOpen, currentStep]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!tourOpen) return;
    const tourPoses: MascotPose[] = ['thinking', 'intro', 'notify', 'notify', 'thanks'];
    showPose(tourPoses[tourStep] || 'advisor');
  }, [tourOpen, tourStep]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!mascotPosition) return;
    const keepMascotVisible = () => setMascotPosition(position => position ? clampMascotPosition(position.x, position.y) : null);
    keepMascotVisible();
    window.addEventListener('resize', keepMascotVisible);
    return () => window.removeEventListener('resize', keepMascotVisible);
  }, []);

  function showPose(pose: MascotPose, nextExpression: AuroraExpression = POSE_EXPRESSIONS[pose]) { // Hàm xử lý nghiệp vụ: showPose
    setMascotPose(pose);
    setExpression(nextExpression);
  }

  function handleMascotEnter() { // Hàm xử lý nghiệp vụ: handleMascotEnter
    poseBeforeInteraction.current = mascotPose;
    expressionBeforeInteraction.current = expression;
    showPose('wave');
  }

  function handleMascotLeave() { // Hàm xử lý nghiệp vụ: handleMascotLeave
    if (mascotDrag.current.active) return;
    setMascotPressed(false);
    showPose(poseBeforeInteraction.current, expressionBeforeInteraction.current);
  }

  function clampMascotPosition(x: number, y: number): MascotPosition { // Hàm xử lý nghiệp vụ: clampMascotPosition
    const width = mascotButtonRef.current?.offsetWidth || 150;
    const height = mascotButtonRef.current?.offsetHeight || 160;
    const edge = 8;
    return {
      x: Math.min(Math.max(edge, x), Math.max(edge, window.innerWidth - width - edge)),
      y: Math.min(Math.max(edge, y), Math.max(edge, window.innerHeight - height - edge)),
    };
  }

  function handleMascotPointerDown(event: ReactPointerEvent<HTMLButtonElement>) {
    if (event.pointerType === 'mouse' && event.button !== 0) return;
    const rect = event.currentTarget.getBoundingClientRect();
    mascotDrag.current = {
      active: true, moved: false, pointerId: event.pointerId,
      offsetX: event.clientX - rect.left, offsetY: event.clientY - rect.top,
      x: rect.left, y: rect.top,
    };
    suppressMascotClick.current = false;
    setMascotPressed(true);
    event.currentTarget.setPointerCapture(event.pointerId);
  }

  function handleMascotPointerMove(event: ReactPointerEvent<HTMLButtonElement>) {
    const drag = mascotDrag.current;
    if (!drag.active || drag.pointerId !== event.pointerId) return;
    const next = clampMascotPosition(event.clientX - drag.offsetX, event.clientY - drag.offsetY);
    if (!drag.moved && Math.hypot(next.x - drag.x, next.y - drag.y) < 5) return;
    event.preventDefault();
    drag.moved = true;
    drag.x = next.x;
    drag.y = next.y;
    setMascotDragging(true);
    setMascotPosition(next);
    if (showTeaser) {
      setShowTeaser(false);
      localStorage.setItem('aurora-ai-teaser-seen', '1'); // Lưu dữ liệu tạm vào localStorage trình duyệt
    }
  }

  function finishMascotDrag(event: ReactPointerEvent<HTMLButtonElement>) {
    const drag = mascotDrag.current;
    if (!drag.active || drag.pointerId !== event.pointerId) return;
    drag.active = false;
    setMascotPressed(false);
    setMascotDragging(false);
    suppressMascotClick.current = drag.moved;
    if (drag.moved) localStorage.setItem(MASCOT_POSITION_KEY, JSON.stringify({ x: drag.x, y: drag.y })); // Lưu dữ liệu tạm vào localStorage trình duyệt
    if (event.currentTarget.hasPointerCapture(event.pointerId)) event.currentTarget.releasePointerCapture(event.pointerId);
  }

  function handleMascotClick(event: ReactMouseEvent<HTMLButtonElement>) {
    if (suppressMascotClick.current) {
      event.preventDefault();
      suppressMascotClick.current = false;
      return;
    }
    openAssistant();
  }

  function logMascotEvent(eventType: string, trigger: string, expressionOverride?: AuroraExpression) { // Hàm xử lý nghiệp vụ: logMascotEvent
    void fetch(`${apiUrl}?action=ai_mascot_event`, { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ eventType, pose: mascotPose, expression: expressionOverride || expression, trigger, engine: 'AURORA_CINEMATIC_RIG_V3' }) }).catch(() => undefined); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
  }

  function rateMessage(messageId: number | string, rating: 'helpful' | 'unhelpful') { // Hàm xử lý nghiệp vụ: rateMessage
    const key=String(messageId); if(messageFeedback[key]) return;
    setMessageFeedback(previous=>({...previous,[key]:rating}));
    void fetch(`${apiUrl}?action=ai_mascot_event`, { method:'POST', credentials:'include', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ eventType:rating==='helpful'?'MESSAGE_HELPFUL':'MESSAGE_UNHELPFUL', pose:mascotPose, expression, trigger:`message:${key}`, engine:'AURORA_CINEMATIC_RIG_V3' }) }).catch(()=>setMessageFeedback(previous=>{const next={...previous};delete next[key];return next;})); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
  }

  function openAssistant() { // Hàm xử lý nghiệp vụ: openAssistant
    setShowTeaser(false);
    localStorage.setItem('aurora-ai-teaser-seen', '1'); // Lưu dữ liệu tạm vào localStorage trình duyệt
    showPose('advisor');
    logMascotEvent('OPEN_CHAT', 'mascot_button');
    onOpenChange(true);
  }

  async function sendMessage(value: string, retry?: RetryMessage) { // Hàm xử lý nghiệp vụ: sendMessage
    const message = value.trim();
    if (!message || loading) return;
    const clientMessageId = retry?.clientMessageId || createClientMessageId();
    if (!retry) {
      const optimistic: ChatMessage = { id: clientMessageId, sender: 'USER', text: message };
      setMessages(previous => [...previous, optimistic]);
    }
    setInput(''); setLoading(true); setError(''); showPose('thinking');
    try {
      const response = await fetch(`${apiUrl}?action=ai_assistant`, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message, language, pageContext: page, clientMessageId }),
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || (language === 'vi' ? 'Aurora chưa thể trả lời.' : 'Aurora cannot reply right now.'));
      setMessages(previous => [...previous, data.message]);
      showPose((data.message.pose || 'advisor') as MascotPose);
      if (data.message?.autoExecuteAction && Array.isArray(data.message?.actions)) {
        const payAction = data.message.actions.find((a: AssistantAction) => a.type === 'CONFIRM_AND_PAY' && a.payload?.movie && a.payload?.showtime);
        if (payAction) {
          window.setTimeout(() => runAction(payAction), 850);
        }
      }
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Assistant unavailable';
      setError(message);
      setRetryMessage({ text: value.trim(), clientMessageId });
      showPose('thinking');
    } finally { setLoading(false); }
  }

  function submit(event: FormEvent) { event.preventDefault(); void sendMessage(input); }

  async function resetConversation() { // Hàm xử lý nghiệp vụ: resetConversation
    if (loading) return;
    setLoading(true); setError('');
    try {
      const response = await fetch(`${apiUrl}?action=ai_assistant`, { method:'POST', credentials:'include', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ operation:'RESET', language }) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const data = await response.json();
      if (!response.ok || !data.success) throw new Error(data.message || (language === 'vi' ? 'Không thể tạo cuộc trò chuyện mới.' : 'Could not start a new conversation.'));
      setMessages(starterMessages); setInput(''); setRetryMessage(null); setSuggestions(language === 'vi' ? ['Giới thiệu phim đang hot','Lịch chiếu sắp tới','Danh sách rạp Aurora','Kiểm tra mã đặt vé'] : ['Popular movies','Upcoming showtimes','Aurora cinema locations','Check booking code']);
      showPose('wave'); inputRef.current?.focus();
    } catch (resetError) { setError(resetError instanceof Error ? resetError.message : 'Reset failed'); }
    finally { setLoading(false); }
  }

  function runAction(action: AssistantAction) { // Hàm xử lý nghiệp vụ: runAction
    logMascotEvent('RUN_ACTION', action.type);
    if (action.type === 'SEND_PROMPT' && action.prompt) {
      void sendMessage(action.prompt);
      return;
    }
    if ((action.type === 'PREFILL_BOOKING' || action.type === 'CONFIRM_AND_PAY') && action.payload?.movie && action.payload?.showtime) {
      showPose('thanks');
      onShowtimeSelect(action.payload.movie, action.payload.showtime, {
        seatLabels: action.payload.seatLabels,
        combos: action.payload.combos,
        comboId: action.payload.comboId,
        comboName: action.payload.comboName,
        comboQty: action.payload.comboQty,
        autoProceedToPayment: action.type === 'CONFIRM_AND_PAY' || Boolean(action.payload.autoProceedToPayment),
      });
      onOpenChange(false);
      return;
    }
    onOpenChange(false);
    const map: Record<string, string> = {
      OPEN_MOVIES: 'movies', OPEN_SCHEDULE: 'schedule', OPEN_PRICES: 'ticket-prices',
      OPEN_OFFERS: 'offers', OPEN_MEMBERSHIP: 'membership', OPEN_SUPPORT: 'support',
      OPEN_THEATERS: 'theaters', OPEN_BOOKINGS: 'bookings',
    };
    if (map[action.type]) onNavigate(map[action.type]);
  }

  async function saveTour(operation: 'STEP' | 'COMPLETE' | 'SKIP', step: number, key: string) { // Hàm xử lý nghiệp vụ: saveTour
    try {
      await fetch(`${apiUrl}?action=ai_onboarding`, { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ operation, step, stepKey: key }) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    } catch { /* Progress can be retried on the next step. */ }
  }

  function nextTourStep() { // Hàm xử lý nghiệp vụ: nextTourStep
    if (tourStep >= steps.length - 1) {
      setTourOpen(false); void saveTour('COMPLETE', steps.length, currentStep.key); return;
    }
    const next = tourStep + 1; setTourStep(next); void saveTour('STEP', next, steps[next].key);
  }

  function skipTour() { setTourOpen(false); void saveTour('SKIP', tourStep, currentStep.key); }

  function selectMovie(movie: MovieRecommendation) { // Hàm xử lý nghiệp vụ: selectMovie
    showPose('thanks'); logMascotEvent('OPEN_MOVIE', String(movie.id)); onMovieSelect(movie); onOpenChange(false);
  }

  function selectShowtime(movie: MovieRecommendation, showtime: NonNullable<MovieRecommendation['nextShowtimes']>[number]) { // Hàm xử lý nghiệp vụ: selectShowtime
    showPose('thanks'); logMascotEvent('RUN_ACTION', `showtime:${showtime.id}`); onShowtimeSelect(movie, showtime); onOpenChange(false);
  }

  const money = (value?: number | null) => value ? `${new Intl.NumberFormat('vi-VN').format(value)}đ` : (language === 'vi' ? 'Xem lịch' : 'View times');

  return <>
    {tourOpen && currentStep && <div className="aurora-tour-layer" role="dialog" aria-modal="true" aria-label={language === 'vi' ? 'Hướng dẫn sử dụng' : 'Product tour'}>
      <div className="aurora-tour-shade" />
      {targetRect && <div className="aurora-tour-focus" style={{ top: targetRect.top - 8, left: targetRect.left - 8, width: targetRect.width + 16, height: targetRect.height + 16 }} />}
      <section className="aurora-tour-card">
        <div className="aurora-tour-mascot"><AuroraMascot3D expression={expression} pose={POSE_MOTIONS[mascotPose]} talking={false} size={MASCOT_3D_SIZE_TOUR} config={mascotConfig} /></div>
        <div className="aurora-tour-copy">
          <div className="aurora-tour-progress"><span>{language === 'vi' ? 'KHÁM PHÁ AURORA' : 'DISCOVER AURORA'}</span><b>{tourStep + 1}/{steps.length}</b></div>
          <div className="aurora-tour-dots">{steps.map((_, index) => <i key={index} className={index <= tourStep ? 'active' : ''} />)}</div>
          <h2>{currentStep.title}</h2><p>{currentStep.body}</p>
          <div className="aurora-tour-actions"><button type="button" onClick={skipTour}>{language === 'vi' ? 'Bỏ qua' : 'Skip'}</button><button type="button" className="primary" onClick={nextTourStep}>{tourStep === steps.length - 1 ? (language === 'vi' ? 'Bắt đầu trải nghiệm' : 'Start exploring') : (language === 'vi' ? 'Tiếp theo' : 'Next')} <ArrowRight size={15} /></button></div>
        </div>
      </section>
    </div>}

    <aside
      className={`aurora-assistant ${open ? 'is-open' : ''} ${mascotDragging ? 'is-dragging' : ''} ${!open && mascotPosition ? 'is-positioned' : ''} ${!open && mascotPosition && mascotPosition.x < window.innerWidth / 2 ? 'is-left-side' : ''}`}
      style={!open && mascotPosition ? { left: mascotPosition.x, top: mascotPosition.y, right: 'auto', bottom: 'auto' } : undefined}
      aria-live="polite"
    >
      {!open && <>
        {showTeaser && <button type="button" className="aurora-assistant-teaser" onClick={openAssistant}><b>{language === 'vi' ? 'Bạn muốn xem phim gì?' : 'What would you like to watch?'}</b><span>{language === 'vi' ? 'Aurora giúp bạn chọn trong vài giây' : 'Aurora can help in seconds'}</span></button>}
        <span className="aurora-assistant-orbit star-one">✦</span><span className="aurora-assistant-orbit star-two">✦</span>
        <button
          ref={mascotButtonRef}
          type="button"
          className={`aurora-mascot-button ${mascotPressed ? 'is-pressed' : ''}`}
          onPointerEnter={handleMascotEnter}
          onPointerLeave={handleMascotLeave}
          onPointerDown={handleMascotPointerDown}
          onPointerMove={handleMascotPointerMove}
          onPointerUp={finishMascotDrag}
          onPointerCancel={finishMascotDrag}
          onClick={handleMascotClick}
          aria-label={language === 'vi' ? 'Mở trợ lý Aurora (kéo để di chuyển)' : 'Open Aurora assistant (drag to move)'}
          aria-expanded={open}
          aria-controls="aurora-ai-panel"
        >
          <span className="aurora-online-dot" />
          <span className="aurora-mascot-stage"><AuroraMascot3D expression={expression} pose={POSE_MOTIONS[mascotPose]} talking={loading} interactive size={MASCOT_3D_SIZE_BUTTON} config={mascotConfig} /></span>
          <span className="aurora-pose-status">{poseStatus}</span>
        </button>
      </>}

      {open && <section id="aurora-ai-panel" className="aurora-chat-panel" role="dialog" aria-label="Aurora AI">
        <header>
          <div className="aurora-chat-avatar"><AuroraMascot3D expression={expression} pose={POSE_MOTIONS[mascotPose]} talking={loading} size={MASCOT_3D_SIZE_CHAT} config={mascotConfig} /></div>
          <div><span><Sparkles size={12} /> AURORA AI</span><h2>{language === 'vi' ? 'Trợ lý điện ảnh của bạn' : 'Your cinema concierge'}</h2><small className={error ? 'offline' : !ready ? 'connecting' : ''}><i /> {error ? (language === 'vi' ? 'Tạm gián đoạn · Có thể thử lại' : 'Temporarily unavailable · Retry') : !ready ? (language === 'vi' ? 'Đang kết nối dữ liệu Aurora' : 'Connecting to Aurora data') : (language === 'vi' ? 'Đang trực tuyến · Dữ liệu từ Aurora' : 'Online · Powered by Aurora data')}</small></div>
          <div className="aurora-chat-header-actions"><button type="button" onClick={() => void resetConversation()} disabled={loading} title={language === 'vi' ? 'Cuộc trò chuyện mới' : 'New conversation'} aria-label={language === 'vi' ? 'Tạo cuộc trò chuyện mới' : 'Start a new conversation'}><RotateCcw size={16} /></button><button type="button" onClick={() => { logMascotEvent('CLOSE_CHAT', 'header'); onOpenChange(false); }} aria-label={language === 'vi' ? 'Thu nhỏ' : 'Minimize'}><Minimize2 size={18} /></button></div>
        </header>
        <div className="aurora-chat-trust"><Bot size={13} /><span>{language === 'vi' ? 'Gợi ý dựa trên phim và suất chiếu đang mở bán' : 'Suggestions use movies and showtimes currently on sale'}</span></div>
        <div className="aurora-chat-messages" ref={listRef} aria-live="polite" aria-busy={loading}>
          {!ready && <div className="aurora-chat-loading-state"><span /><p>{language === 'vi' ? 'Aurora đang kiểm tra lịch chiếu…' : 'Aurora is checking showtimes…'}</p></div>}
          {ready && messages.map((message, messageIndex) => <div key={message.id} className={`aurora-message-row ${message.sender === 'USER' ? 'user' : 'assistant'}`}>
            {message.sender === 'ASSISTANT' && <div className="aurora-message-mark">✦</div>}
            <div className="aurora-message-content"><div className="aurora-message-bubble">{message.text}</div>
              {!!message.seatMap?.seats?.length && (
                <ChatSeatMapWidget
                  seatMap={message.seatMap}
                  apiUrl={apiUrl}
                  language={language}
                  disabled={loading || messageIndex < messages.length - 1}
                  onConfirm={labels => void sendMessage(`${language === 'vi' ? 'Chọn ghế' : 'Select seats'} ${labels.join(', ')}`)}
                />
              )}
              {!!message.recommendations?.length && <div className="aurora-recommendations">{message.recommendations.map(movie => <article key={movie.id}>
                <div className="aurora-rec-poster">{movie.posterUrl ? <img src={movie.posterUrl} alt="" /> : <Film size={20} />}</div>
                <div><h3>{movie.title}</h3><p>{movie.genre || movie.format} {movie.ageRating ? <b>{movie.ageRating}</b> : null}</p><small><Clock3 size={11} /> {movie.upcomingShowtimeCount || 0} {language === 'vi' ? 'suất chiếu' : 'showtimes'} · <strong>{money(movie.minTicketPrice)}</strong></small></div>
                <button type="button" onClick={() => selectMovie(movie)} aria-label={language === 'vi' ? `Xem ${movie.title}` : `View ${movie.title}`}><ArrowRight size={15} /></button>
                {!!movie.nextShowtimes?.length && <div className="aurora-rec-showtimes">{movie.nextShowtimes.slice(0,3).map(showtime => <button type="button" key={showtime.id} onClick={() => selectShowtime(movie, showtime)}><span><MapPin size={10}/>{showtime.theaterName}{showtime.screenName ? ' - ' + showtime.screenName : ''}</span><b>{new Date(showtime.startsAt.replace(' ','T')).toLocaleString(language === 'vi' ? 'vi-VN' : 'en-US',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'})}</b><em>{money(showtime.price)}</em></button>)}</div>}
              </article>)}</div>}
              {!!message.actions?.length && <div className="aurora-message-actions">{message.actions.map((action, idx) => <button type="button" key={`${action.type}-${idx}`} onClick={() => runAction(action)}>{action.label}<ArrowRight size={13} /></button>)}</div>}
              {message.sender==='ASSISTANT' && message.id!=='welcome' && <div className="aurora-message-feedback"><span>{language==='vi'?'Câu trả lời có hữu ích?':'Was this helpful?'}</span><button type="button" className={messageFeedback[String(message.id)]==='helpful'?'active':''} disabled={!!messageFeedback[String(message.id)]} onClick={()=>rateMessage(message.id,'helpful')} aria-label={language==='vi'?'Hữu ích':'Helpful'}><ThumbsUp size={11}/></button><button type="button" className={messageFeedback[String(message.id)]==='unhelpful'?'active negative':''} disabled={!!messageFeedback[String(message.id)]} onClick={()=>rateMessage(message.id,'unhelpful')} aria-label={language==='vi'?'Chưa đúng':'Not helpful'}><ThumbsDown size={11}/></button></div>}
            </div>
          </div>)}
          {loading && <div className="aurora-message-row assistant"><div className="aurora-message-mark">✦</div><div className="aurora-typing"><i /><i /><i /></div></div>}
        </div>
        {!!suggestions.length && !loading && <div className="aurora-quick-prompts">{suggestions.map(prompt => <button type="button" onClick={() => void sendMessage(prompt)} key={prompt}><Tag size={11} />{prompt}</button>)}</div>}
        {error && <div className="aurora-chat-error" role="alert"><span>{retryMessage ? (language === 'vi' ? 'Tin nh\u1eafn ch\u01b0a g\u1eedi \u0111\u01b0\u1ee3c. ' : 'Message was not sent. ') : ''}{error}</span><button type="button" onClick={() => retryMessage ? void sendMessage(retryMessage.text, retryMessage) : setReloadKey(value => value + 1)} disabled={loading}>{retryMessage ? (language === 'vi' ? 'G\u1eedi l\u1ea1i' : 'Resend') : (language === 'vi' ? 'Th\u1eed l\u1ea1i' : 'Retry')}</button></div>}
        <form onSubmit={submit}><input ref={inputRef} value={input} onChange={event => setInput(event.target.value)} maxLength={600} placeholder={language === 'vi' ? 'Hỏi về phim, suất chiếu, đơn vé, hỗ trợ…' : 'Ask about movies, bookings or support…'} aria-label={language === 'vi' ? 'Câu hỏi cho Aurora' : 'Question for Aurora'} /><button type="submit" disabled={!input.trim() || loading} aria-label={language === 'vi' ? 'Gửi' : 'Send'}><Send size={17} /></button></form>
        <footer>{language === 'vi' ? 'Câu trả lời dùng dữ liệu trực tiếp từ aurora_db · Không chia sẻ mã OTP hoặc mật khẩu' : 'Answers use live aurora_db data · Never share OTPs or passwords'}</footer>
      </section>}
    </aside>
  </>;
}
