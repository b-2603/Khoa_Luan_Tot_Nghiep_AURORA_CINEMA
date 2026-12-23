/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/TrailerModal.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { PlayCircle, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

type Props = { movie: any; onClose: () => void };

export default function TrailerModal({ movie, onClose }: Props) { // Hàm xử lý nghiệp vụ: TrailerModal
  // Media URLs are normalized once when loaded from aurora_db. Encoding them
  // again turns "%20" in the project path into "%2520", producing a 404.
  const trailerUrl = movie.trailerUrl ? String(movie.trailerUrl).trim() : '';
  const match = trailerUrl && (trailerUrl.match(/[?&]v=([^&]+)/) || trailerUrl.match(/youtu\.be\/([^?]+)/));
  const isDirectVideo = /\.(mp4|webm|mov)(?:[?#].*)?$/i.test(trailerUrl);

  return <div style={overlay} onClick={onClose}>
    <section style={modal} onClick={event => event.stopPropagation()}>
      <button onClick={onClose} style={close} aria-label="Đóng trailer"><X size={19} /></button>
      <div style={{ display: 'flex', alignItems: 'center', gap: 8, color: '#f4c04a', fontSize: 12, fontWeight: 900, letterSpacing: .8, marginBottom: 14 }}><PlayCircle size={17} /> TRAILER · AURORA CINEMA</div>
      <h2 style={{ color: '#fff', fontSize: 22, margin: '0 0 16px' }}>{movie.title}</h2>
      {match ? <div style={frame}><iframe title={`Trailer ${movie.title}`} src={`https://www.youtube.com/embed/${match[1]}?autoplay=1`} style={video} allow="autoplay; encrypted-media; picture-in-picture" allowFullScreen /></div> : isDirectVideo ? <div style={frame}><video src={trailerUrl} style={video} controls autoPlay preload="metadata">Trình duyệt không hỗ trợ phát video này.</video></div> : <div style={empty}>Trailer của phim này chưa được cập nhật trong hệ thống.</div>}
    </section>
  </div>;
}

const overlay: React.CSSProperties = { position: 'fixed', inset: 0, zIndex: 220, background: 'rgba(13,27,46,.86)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 18 };
const modal: React.CSSProperties = { width: 'min(850px,100%)', background: '#0d1b2e', border: '1px solid rgba(244,192,74,.35)', borderRadius: 16, padding: 24, position: 'relative', boxShadow: '0 25px 80px rgba(0,0,0,.5)' };
const close: React.CSSProperties = { position: 'absolute', top: 14, right: 14, width: 34, height: 34, border: 0, borderRadius: '50%', background: 'rgba(255,255,255,.1)', color: '#fff', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center' };
const frame: React.CSSProperties = { aspectRatio: '16 / 9', overflow: 'hidden', borderRadius: 10, background: '#000' };
const video: React.CSSProperties = { display: 'block', width: '100%', height: '100%', border: 0 };
const empty: React.CSSProperties = { padding: '70px 20px', textAlign: 'center', color: '#cbd5e1', background: '#0d1b2e', borderRadius: 10 };
