/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/PromotionsPage.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: showtimes, promotions, vouchers
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useMemo, useState, type CSSProperties } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { CUSTOMER_API_URL } from '../../lib/apiConfig'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import {
  ArrowRight, CalendarDays, Check, ChevronRight, Clock3,
  Copy, Gift, Search, ShieldCheck, Sparkles, Ticket, Users, X,
} from 'lucide-react';

const API_URL = CUSTOMER_API_URL;

type Language = 'vi' | 'en';

type Promotion = {
  id: number;
  name: string;
  code: string;
  description?: string;
  details?: string;
  terms?: string;
  category?: string;
  audience?: string;
  badge?: string;
  themeColor?: string;
  imageUrl?: string;
  discountType?: 'percent' | 'amount';
  discountValue?: number;
  benefitType?: 'percent'|'amount'|'gift_product'|'buy_x_get_y'|'free_ticket'|'membership_bonus'|'other';
  benefitTitle?: string;
  benefitDescription?: string;
  giftProductName?: string;
  giftQuantity?: number;
  buyQuantity?: number;
  getQuantity?: number;
  applicationScope?: string;
  redemptionInstructions?: string;
  minOrderAmount?: number;
  maxDiscount?: number;
  startsAt?: string;
  endsAt?: string;
  remainingUses?: number | null;
  isFeatured?: boolean;
  isPromotion?: boolean;
};

function isPosOnlyPromotion(p: Promotion) { // Hàm xử lý nghiệp vụ: isPosOnlyPromotion
  return Boolean(p.isPromotion || (p.code && p.code.toUpperCase().startsWith('CTKM-')));
}

type PromotionsPageProps = {
  language: Language;
  promotions: Promotion[];
  loading: boolean;
  error: string;
  onRetry: () => void;
  onBook: () => void;
};

const CATEGORY_LABELS: Record<string, { vi: string; en: string }> = {
  all: { vi: 'Tất cả ưu đãi', en: 'All offers' },
  ticket: { vi: 'Vé xem phim', en: 'Movie tickets' },
  combo: { vi: 'Bắp nước & Combo', en: 'Food & combos' },
  member: { vi: 'Thành viên', en: 'Members' },
  experience: { vi: 'Trải nghiệm đặc biệt', en: 'Premium experiences' },
};

function money(value: unknown) { // Hàm xử lý nghiệp vụ: money
  return `${Number(value || 0).toLocaleString('vi-VN')}đ`;
}

function dateLabel(value: string | undefined, language: Language) { // Hàm xử lý nghiệp vụ: dateLabel
  if (!value) return '—';
  return new Intl.DateTimeFormat(language === 'vi' ? 'vi-VN' : 'en-GB', {
    day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'Asia/Ho_Chi_Minh',
  }).format(new Date(value.replace(' ', 'T') + '+07:00'));
}

function offerValue(promotion: Promotion, language: Language) { // Hàm xử lý nghiệp vụ: offerValue
  const val = Number(promotion.discountValue || 0);
  const rawType = promotion.benefitType || promotion.discountType;
  const type = (promotion.discountType === 'amount' || (rawType === 'percent' && val > 100)) ? 'amount' : rawType;
  if (type === 'percent') return `${val}%`;
  if (type === 'amount') return language === 'vi' ? `-${money(val)}` : `${money(val)} off`;
  if (type === 'gift_product') return language === 'vi' ? `Tặng ${Number(promotion.giftQuantity || 1)} ${promotion.giftProductName || 'quà tặng'}` : `Free ${promotion.giftProductName || 'gift'}`;
  if (type === 'buy_x_get_y') return promotion.benefitTitle || `${language === 'vi' ? 'Mua' : 'Buy'} ${promotion.buyQuantity || 1} ${language === 'vi' ? 'tặng' : 'get'} ${promotion.getQuantity || 1}`;
  return promotion.benefitTitle || (language === 'vi' ? 'Quyền lợi đặc biệt' : 'Special benefit');
}

function categoryIcon(category: string | undefined) { // Hàm xử lý nghiệp vụ: categoryIcon
  if (category === 'member') return Users;
  if (category === 'combo') return Gift;
  if (category === 'experience') return Sparkles;
  return Ticket;
}

export default function PromotionsPage({ language, promotions, loading, error, onRetry, onBook }: PromotionsPageProps) { // Hàm xử lý nghiệp vụ: PromotionsPage
  const t = (vi: string, en: string) => language === 'en' ? en : vi;
  const [category, setCategory] = useState('all'); // State lưu trạng thái "category" hiển thị và cập nhật trên giao diện
  const [query, setQuery] = useState(''); // State lưu trạng thái "query" hiển thị và cập nhật trên giao diện
  const [selected, setSelected] = useState<Promotion | null>(null);
  const [detailLoading, setDetailLoading] = useState(false); // State lưu trạng thái "detailLoading" hiển thị và cập nhật trên giao diện
  const [copiedCode, setCopiedCode] = useState(''); // State lưu trạng thái "copiedCode" hiển thị và cập nhật trên giao diện

  const featured = promotions.find(item => item.isFeatured) || promotions[0];
  const categories = useMemo(() => ['all', ...Array.from(new Set(promotions.map(item => item.category || 'ticket')))], [promotions]); // Tính toán và ghi nhớ (cache) dữ liệu "categories" để tối ưu tốc độ render
  const visible = useMemo(() => { // Tính toán và ghi nhớ (cache) dữ liệu "visible" để tối ưu tốc độ render
    const keyword = query.trim().toLocaleLowerCase(language === 'vi' ? 'vi' : 'en');
    return promotions.filter(item => {
      const categoryMatches = category === 'all' || (item.category || 'ticket') === category;
      const searchMatches = !keyword || `${item.name} ${item.description || ''} ${item.code}`.toLocaleLowerCase(language === 'vi' ? 'vi' : 'en').includes(keyword);
      return categoryMatches && searchMatches;
    });
  }, [promotions, category, query, language]);

  async function openPromotion(promotion: Promotion) { // Hàm xử lý nghiệp vụ: openPromotion
    setSelected(promotion);
    setDetailLoading(true);
    fetch(`${API_URL}?action=promotion_detail&id=${promotion.id}`, { credentials: 'include', cache: 'no-store' })
      .then(response => response.ok ? response.json() : Promise.reject(new Error('detail failed')))
      .then(result => { if (result.promotion) setSelected(result.promotion); })
      .catch(() => {})
      .finally(() => setDetailLoading(false));
    fetch(`${API_URL}?action=home_event`, {
      method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ eventType: 'VIEW_PROMOTION', entityType: 'promotion', entityId: promotion.id, metadata: { source: 'offers_page' } }),
    }).catch(() => {});
  }

  async function copyCode(code: string) { // Hàm xử lý nghiệp vụ: copyCode
    try {
      await navigator.clipboard.writeText(code);
      setCopiedCode(code);
      window.setTimeout(() => setCopiedCode(current => current === code ? '' : current), 1800);
    } catch {
      setCopiedCode('');
    }
  }

  function renderArtwork(promotion: Promotion, featuredCard = false) { // Hàm xử lý nghiệp vụ: renderArtwork
    const Icon = categoryIcon(promotion.category);
    return <div className={`offers-artwork ${featuredCard ? 'featured' : ''}`} style={{ '--offer-color': promotion.themeColor || '#f4c04a' } as CSSProperties}>
      {promotion.imageUrl ? <img src={encodeURI(promotion.imageUrl)} alt="" /> : <>
        <div className="offers-artwork-orbit" />
        <Icon size={featuredCard ? 42 : 28} />
        <strong>{offerValue(promotion, language)}</strong>
        <span>{promotion.badge || t('ƯU ĐÃI AURORA', 'AURORA OFFER')}</span>
      </>}
    </div>;
  }

  return <main className="offers-page">
    <div className="offers-shell">
      <header className="offers-heading">
        <div><span><Sparkles size={14}/>{t('Đặc quyền điện ảnh', 'Cinema privileges')}</span><h1>{t('Ưu đãi dành cho bạn', 'Offers made for you')}</h1><p>{t('Khám phá voucher mới nhất từ Aurora Cinema, sao chép mã và áp dụng trực tiếp khi thanh toán.', 'Discover the latest Aurora Cinema vouchers, copy a code and apply it directly at checkout.')}</p></div>
      </header>

      {loading ? <section className="offers-loading" aria-label={t('Đang tải ưu đãi', 'Loading offers')}><i/><i/><i/></section> : error ? <section className="offers-state"><Gift size={30}/><h2>{t('Chưa thể tải ưu đãi', 'Offers are unavailable')}</h2><p>{error}</p><button onClick={onRetry}>{t('Thử lại', 'Try again')}</button></section> : promotions.length === 0 ? <section className="offers-state"><Gift size={30}/><h2>{t('Chưa có ưu đãi đang hoạt động', 'No active offers')}</h2><p>{t('Các chương trình mới sẽ xuất hiện tại đây ngay khi được phát hành.', 'New campaigns will appear here as soon as they launch.')}</p></section> : <>
        {featured && <section className="offers-featured" style={{ '--offer-color': featured.themeColor || '#f4c04a' } as CSSProperties}>
          <div className="offers-featured-copy"><span>{isPosOnlyPromotion(featured) ? t('CHƯƠNG TRÌNH KHUYẾN MÃI TẠI QUẦY', 'IN-CINEMA PROMOTION') : (featured.badge || t('ƯU ĐÃI NỔI BẬT', 'FEATURED OFFER'))}</span><h2>{featured.name}</h2><p>{featured.description}</p><div className="offers-featured-facts"><b>{offerValue(featured, language)}</b><small><CalendarDays size={14}/>{t('Đến', 'Until')} {dateLabel(featured.endsAt, language)}</small>{featured.minOrderAmount ? <small><Ticket size={14}/>{t('Đơn từ', 'Orders from')} {money(featured.minOrderAmount)}</small> : null}</div><div className="offers-featured-actions"><button onClick={() => openPromotion(featured)}>{t('Xem chi tiết', 'View details')}<ArrowRight size={15}/></button>{isPosOnlyPromotion(featured) ? <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6, padding: '10px 14px', borderRadius: 12, background: 'rgba(244,192,74,0.16)', color: '#f4c04a', fontWeight: 700, fontSize: 13 }}><Gift size={15}/>{t('Áp dụng trực tiếp tại quầy (POS)', 'Available at cinema counter (POS)')}</span> : <button onClick={() => copyCode(featured.code)}>{copiedCode === featured.code ? <Check size={15}/> : <Copy size={15}/>} {copiedCode === featured.code ? t('Đã sao chép', 'Copied') : featured.code}</button>}</div></div>
          {renderArtwork(featured, true)}
        </section>}

        <section className="offers-toolbar">
          <div className="offers-tabs">{categories.map(key => <button key={key} className={category === key ? 'active' : ''} onClick={() => setCategory(key)}>{CATEGORY_LABELS[key]?.[language] || key}</button>)}</div>
          <label><Search size={16}/><input value={query} onChange={event => setQuery(event.target.value)} placeholder={t('Tìm tên hoặc mã ưu đãi...', 'Search offers or codes...')} /></label>
        </section>

        <div className="offers-section-title"><div><span>{t('ĐANG DIỄN RA', 'AVAILABLE NOW')}</span><h2>{t('Chọn ưu đãi phù hợp', 'Choose your offer')}</h2></div><small>{visible.length} {t('ưu đãi', 'offers')}</small></div>
        {visible.length ? <section className="offers-grid">{visible.map(promotion => { const posOnly = isPosOnlyPromotion(promotion); return <article className="offer-card" key={promotion.id}>
          {renderArtwork(promotion)}
          <div className="offer-card-body"><div className="offer-card-meta"><span>{posOnly ? t('CTKM tại quầy', 'In-cinema promo') : (CATEGORY_LABELS[promotion.category || 'ticket']?.[language] || promotion.category)}</span>{!posOnly && promotion.remainingUses !== null && promotion.remainingUses !== undefined && promotion.remainingUses < 100 ? <em>{t('Sắp hết lượt', 'Almost gone')}</em> : null}</div><h3>{promotion.name}</h3><p>{promotion.description}</p><div className="offer-card-valid"><Clock3 size={14}/>{t('Hiệu lực đến', 'Valid until')} <b>{dateLabel(promotion.endsAt, language)}</b></div>{posOnly ? <div className="offer-code" style={{ borderStyle: 'solid', background: 'rgba(244,192,74,0.08)' }}><span><small>{t('HÌNH THỨC ÁP DỤNG', 'REDEMPTION CHANNEL')}</small><b style={{ fontSize: 13 }}>{t('Áp dụng trực tiếp tại quầy rạp (POS)', 'Available at cinema counter (POS)')}</b></span><Gift size={18} style={{ color: '#f4c04a', flexShrink: 0 }}/></div> : <div className="offer-code"><span><small>{t('MÃ VOUCHER ONLINE', 'ONLINE VOUCHER CODE')}</small><b>{promotion.code}</b></span><button aria-label={t('Sao chép mã', 'Copy code')} onClick={() => copyCode(promotion.code)}>{copiedCode === promotion.code ? <Check size={16}/> : <Copy size={16}/>}</button></div>}<button className="offer-detail-button" onClick={() => openPromotion(promotion)}>{t('Xem chi tiết chương trình', 'View details')}<ChevronRight size={15}/></button></div>
        </article>; })}</section> : <section className="offers-state compact"><Search size={26}/><h2>{t('Không tìm thấy ưu đãi phù hợp', 'No matching offers')}</h2><p>{t('Thử thay đổi từ khóa hoặc danh mục.', 'Try another keyword or category.')}</p></section>}
      </>}

      <section className="offers-how"><div><span>01</span><b>{t('Chọn ưu đãi', 'Choose an offer')}</b><p>{t('Xem kỹ thời hạn và điều kiện.', 'Review the validity and terms.')}</p></div><ChevronRight/><div><span>02</span><b>{t('Sao chép mã', 'Copy the code')}</b><p>{t('Lưu mã bạn muốn sử dụng.', 'Save the code you want to use.')}</p></div><ChevronRight/><div><span>03</span><b>{t('Đặt vé & áp dụng', 'Book and apply')}</b><p>{t('Nhập mã tại bước thanh toán.', 'Enter it during checkout.')}</p></div></section>
    </div>

    {selected && <div className="offer-modal-backdrop" role="presentation" onMouseDown={event => { if (event.currentTarget === event.target) setSelected(null); }}><section className="offer-modal" role="dialog" aria-modal="true" aria-labelledby="offer-modal-title">
      <button className="offer-modal-close" onClick={() => setSelected(null)} aria-label={t('Đóng', 'Close')}><X size={18}/></button>
      {renderArtwork(selected, true)}
      <div className="offer-modal-content">{detailLoading && <div className="offer-modal-loading">{t('Đang đồng bộ chi tiết...', 'Loading details...')}</div>}<span>{isPosOnlyPromotion(selected) ? t('CHƯƠNG TRÌNH KHUYẾN MÃI TẠI QUẦY', 'IN-CINEMA PROMOTION') : (selected.badge || t('ƯU ĐÃI AURORA', 'AURORA OFFER'))}</span><h2 id="offer-modal-title">{selected.name}</h2><p>{selected.details || selected.description}</p><dl><div><dt>{t('Quyền lợi', 'Benefit')}</dt><dd>{offerValue(selected, language)}</dd></div><div><dt>{t('Đơn tối thiểu', 'Minimum order')}</dt><dd>{selected.minOrderAmount ? money(selected.minOrderAmount) : t('Không giới hạn', 'No minimum')}</dd></div>{['percent','amount'].includes(selected.benefitType||selected.discountType||'')&&<div><dt>{t('Giảm tối đa', 'Maximum discount')}</dt><dd>{selected.maxDiscount ? money(selected.maxDiscount) : t('Không giới hạn', 'No cap')}</dd></div>}<div><dt>{t('Thời hạn', 'Validity')}</dt><dd>{dateLabel(selected.startsAt, language)} — {dateLabel(selected.endsAt, language)}</dd></div></dl>{selected.benefitDescription&&<div className="offer-modal-terms"><b><Gift size={16}/>{t('Chi tiết quyền lợi', 'Benefit details')}</b><p>{selected.benefitDescription}</p></div>}<div className="offer-modal-terms"><b><ShieldCheck size={16}/>{t('Điều kiện áp dụng', 'Terms and conditions')}</b><p>{selected.terms || t('Áp dụng theo điều kiện của chương trình.', 'Campaign terms apply.')}</p>{selected.redemptionInstructions&&<p><strong>{t('Cách nhận:', 'How to redeem:')}</strong> {selected.redemptionInstructions}</p>}</div>{isPosOnlyPromotion(selected) ? <div className="offer-modal-code" style={{ background: 'rgba(244,192,74,0.10)', borderColor: 'rgba(244,192,74,0.35)' }}><span><small>{t('KÊNH ÁP DỤNG', 'REDEMPTION CHANNEL')}</small><b>{t('Chỉ áp dụng khi mua vé / bắp nước trực tiếp tại quầy rạp (POS)', 'Only valid for direct purchases at cinema counter (POS)')}</b></span></div> : <div className="offer-modal-code"><span><small>{t('MÃ VOUCHER ONLINE', 'ONLINE VOUCHER CODE')}</small><b>{selected.code}</b></span><button onClick={() => copyCode(selected.code)}>{copiedCode === selected.code ? <Check size={16}/> : <Copy size={16}/>} {copiedCode === selected.code ? t('Đã sao chép', 'Copied') : t('Sao chép mã', 'Copy code')}</button></div>}<button className="offer-modal-book" onClick={() => { setSelected(null); onBook(); }}><Ticket size={17}/>{isPosOnlyPromotion(selected) ? t('Xem lịch chiếu tại rạp', 'View showtimes') : t('Đặt vé online ngay', 'Book online now')}</button></div>
    </section></div>}
  </main>;
}
