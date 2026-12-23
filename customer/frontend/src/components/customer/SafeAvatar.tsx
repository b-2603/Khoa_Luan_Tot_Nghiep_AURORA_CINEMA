/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/SafeAvatar.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { CUSTOMER_BACKEND_ORIGIN } from '../../lib/apiConfig'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP

function normalizeAvatarUrl(value?: string | null) { // Hàm xử lý nghiệp vụ: normalizeAvatarUrl
  let url = String(value || '').trim();
  if (!url) return '';
  if (typeof window !== 'undefined' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
    url = url.replace(/^https?:\/\/(?:localhost|127\.0\.0\.1)(?::\d+)?\/AURORA(?:%20| )CINEMA\//i, `${window.location.origin}/`);
  }
  if (/^(https?:|data:|blob:)/i.test(url)) return url;
  try {
    return new URL(url, CUSTOMER_BACKEND_ORIGIN).toString();
  } catch {
    return '';
  }
}

type SafeAvatarProps = {
  url?: string | null;
  name?: string | null;
  imageClassName?: string;
  fallbackClassName?: string;
  fit?: 'cover' | 'contain';
};

export default function SafeAvatar({ url, name, imageClassName, fallbackClassName, fit = 'cover' }: SafeAvatarProps) { // Hàm xử lý nghiệp vụ: SafeAvatar
  const [failedUrl, setFailedUrl] = useState(''); // State lưu trạng thái "failedUrl" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (url !== failedUrl) setFailedUrl('');
  }, [url]);

  const normalizedUrl = normalizeAvatarUrl(url);
  const showImage = normalizedUrl !== '' && failedUrl !== normalizedUrl;
  const initial = String(name || 'A').trim().charAt(0).toUpperCase() || 'A';

  return showImage ? (
    <img
      src={normalizedUrl}
      alt={`Ảnh đại diện của ${name || 'thành viên'}`}
      className={imageClassName}
      onError={() => setFailedUrl(normalizedUrl)}
      style={{ width: '100%', height: '100%', objectFit: fit, display: 'block', borderRadius: 'inherit' }}
    />
  ) : <span className={fallbackClassName}>{initial}</span>;
}
