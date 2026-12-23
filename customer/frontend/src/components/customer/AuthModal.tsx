/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/frontend/src/components/customer/AuthModal.tsx
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: OAuth 2.0 (Google/Facebook)
 */
import { FormEvent, useState, useEffect } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { CUSTOMER_API_URL } from '../../lib/apiConfig'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import {
  Ticket, Percent, Crown, ShieldCheck,
  User, Mail, Phone, Lock, Eye, EyeOff, RotateCw, Facebook, X,
  FileText, CheckCircle2, KeyRound, ArrowLeft
} from 'lucide-react';

type AuthMode = 'login' | 'register';

type AuthenticatedAccount = {
  fullName: string;
  email: string;
  membershipLevel?: string;
  points?: number;
};

type OAuthProvider = 'google' | 'facebook';
type OAuthStatus = Record<OAuthProvider, { configured: boolean }>;
type ForgotStep = 'request' | 'verify' | 'reset' | 'success';

type AuthModalProps = {
  mode: AuthMode;
  onClose: () => void;
  onAuthenticated: (account: AuthenticatedAccount) => void;
  onSwitchMode?: (mode: AuthMode) => void;
  initialError?: string;
  notice?: string;
};

const API_URL = CUSTOMER_API_URL;

export default function AuthModal({ // Hàm xử lý nghiệp vụ: AuthModal
  mode: initialMode,
  onClose,
  onAuthenticated,
  onSwitchMode,
  initialError = '',
  notice = ''
}: AuthModalProps) {
  const [mode, setMode] = useState<AuthMode>(initialMode);
  const [fullName, setFullName] = useState(''); // State lưu trạng thái "fullName" hiển thị và cập nhật trên giao diện
  const [email, setEmail] = useState(''); // State lưu trạng thái "email" hiển thị và cập nhật trên giao diện
  const [phone, setPhone] = useState(''); // State lưu trạng thái "phone" hiển thị và cập nhật trên giao diện
  const [password, setPassword] = useState(''); // State lưu trạng thái "password" hiển thị và cập nhật trên giao diện
  const [confirmPassword, setConfirmPassword] = useState(''); // State lưu trạng thái "confirmPassword" hiển thị và cập nhật trên giao diện
  const [showPassword, setShowPassword] = useState(false); // State lưu trạng thái "showPassword" hiển thị và cập nhật trên giao diện
  const [showConfirmPassword, setShowConfirmPassword] = useState(false); // State lưu trạng thái "showConfirmPassword" hiển thị và cập nhật trên giao diện
  const [agreeTerms, setAgreeTerms] = useState(true); // State lưu trạng thái "agreeTerms" hiển thị và cập nhật trên giao diện
  const [showTermsModal, setShowTermsModal] = useState(false); // State lưu trạng thái "showTermsModal" hiển thị và cập nhật trên giao diện
  const [rememberMe, setRememberMe] = useState(false); // State lưu trạng thái "rememberMe" hiển thị và cập nhật trên giao diện
  const [captchaCode, setCaptchaCode] = useState('41132'); // State lưu trạng thái "captchaCode" hiển thị và cập nhật trên giao diện
  const [captchaInput, setCaptchaInput] = useState(''); // State lưu trạng thái "captchaInput" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [isSubmitting, setIsSubmitting] = useState(false); // State lưu trạng thái "isSubmitting" hiển thị và cập nhật trên giao diện
  const [socialProvider, setSocialProvider] = useState<OAuthProvider | null>(null);
  const [oauthStatus, setOauthStatus] = useState<OAuthStatus | null>(null);
  const [showForgotModal, setShowForgotModal] = useState(false); // State lưu trạng thái "showForgotModal" hiển thị và cập nhật trên giao diện
  const [forgotStep, setForgotStep] = useState<ForgotStep>('request');
  const [forgotIdentifier, setForgotIdentifier] = useState(''); // State lưu trạng thái "forgotIdentifier" hiển thị và cập nhật trên giao diện
  const [forgotRequestId, setForgotRequestId] = useState(''); // State lưu trạng thái "forgotRequestId" hiển thị và cập nhật trên giao diện
  const [forgotCode, setForgotCode] = useState(''); // State lưu trạng thái "forgotCode" hiển thị và cập nhật trên giao diện
  const [forgotResetToken, setForgotResetToken] = useState(''); // State lưu trạng thái "forgotResetToken" hiển thị và cập nhật trên giao diện
  const [forgotPassword, setForgotPassword] = useState(''); // State lưu trạng thái "forgotPassword" hiển thị và cập nhật trên giao diện
  const [forgotConfirmPassword, setForgotConfirmPassword] = useState(''); // State lưu trạng thái "forgotConfirmPassword" hiển thị và cập nhật trên giao diện
  const [showForgotPassword, setShowForgotPassword] = useState(false); // State lưu trạng thái "showForgotPassword" hiển thị và cập nhật trên giao diện
  const [forgotError, setForgotError] = useState(''); // State lưu trạng thái "forgotError" hiển thị và cập nhật trên giao diện
  const [forgotMessage, setForgotMessage] = useState(''); // State lưu trạng thái "forgotMessage" hiển thị và cập nhật trên giao diện
  const [forgotLoading, setForgotLoading] = useState(false); // State lưu trạng thái "forgotLoading" hiển thị và cập nhật trên giao diện
  const [forgotSeconds, setForgotSeconds] = useState(0); // State lưu trạng thái "forgotSeconds" hiển thị và cập nhật trên giao diện
  const [developmentCode, setDevelopmentCode] = useState(''); // State lưu trạng thái "developmentCode" hiển thị và cập nhật trên giao diện

  // Sync mode when prop changes
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    setMode(initialMode);
    setError(initialError);
  }, [initialMode, initialError]);

  // Generate random captcha
  function generateCaptcha() { // Hàm xử lý nghiệp vụ: generateCaptcha
    const randomCode = Math.floor(10000 + Math.random() * 90000).toString();
    setCaptchaCode(randomCode);
    setCaptchaInput('');
  }

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    generateCaptcha();
  }, [mode]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    fetch(`${API_URL}?action=oauth_status`, { credentials: 'include', cache: 'no-store', signal: controller.signal })
      .then(response => response.ok ? response.json() : Promise.reject(new Error('OAuth status unavailable')))
      .then(result => setOauthStatus(result.providers || null))
      .catch(fetchError => {
        if (fetchError.name !== 'AbortError') setOauthStatus(null);
      });
    return () => controller.abort();
  }, []);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!showForgotModal || forgotSeconds <= 0 || forgotStep === 'success') return;
    const timer = window.setInterval(() => setForgotSeconds(value => Math.max(0, value - 1)), 1000);
    return () => window.clearInterval(timer);
  }, [showForgotModal, forgotSeconds, forgotStep]);

  function openForgotPassword() { // Hàm xử lý nghiệp vụ: openForgotPassword
    setShowForgotModal(true);
    setForgotStep('request');
    setForgotIdentifier(email.trim());
    setForgotRequestId('');
    setForgotCode('');
    setForgotResetToken('');
    setForgotPassword('');
    setForgotConfirmPassword('');
    setForgotError('');
    setForgotMessage('');
    setDevelopmentCode('');
    setForgotSeconds(0);
  }

  function closeForgotPassword() { // Hàm xử lý nghiệp vụ: closeForgotPassword
    if (forgotLoading) return;
    setShowForgotModal(false);
  }

  async function requestPasswordReset() { // Hàm xử lý nghiệp vụ: requestPasswordReset
    const identifier = forgotIdentifier.trim().toLowerCase();
    if (!identifier || (!/^\S+@\S+\.\S+$/.test(identifier) && !/^[+0-9 .()\-]{9,20}$/.test(identifier))) {
      setForgotError('Vui lòng nhập email hoặc số điện thoại hợp lệ.');
      return;
    }
    setForgotLoading(true);
    setForgotError('');
    setForgotMessage('');
    try {
      const response = await fetch(`${API_URL}?action=password_reset_request`, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ identifier })
      });
      const result = await response.json();
      if (!response.ok) {
        setForgotError(result.message || 'Không thể gửi mã xác minh.');
        return;
      }
      setForgotRequestId(result.requestId || '');
      setDevelopmentCode(result.developmentCode || '');
      setForgotSeconds(Number(result.expiresIn) || 600);
      setForgotMessage(result.message || 'Mã xác minh đã được gửi.');
      setForgotStep('verify');
      setForgotCode('');
    } catch {
      setForgotError('Không thể kết nối máy chủ khôi phục mật khẩu.');
    } finally {
      setForgotLoading(false);
    }
  }

  async function verifyPasswordResetCode() { // Hàm xử lý nghiệp vụ: verifyPasswordResetCode
    if (!/^\d{6}$/.test(forgotCode)) {
      setForgotError('Mã xác minh phải gồm đúng 6 chữ số.');
      return;
    }
    setForgotLoading(true);
    setForgotError('');
    try {
      const response = await fetch(`${API_URL}?action=password_reset_verify`, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ requestId: forgotRequestId, code: forgotCode })
      });
      const result = await response.json();
      if (!response.ok) {
        setForgotError(result.message || 'Mã xác minh không hợp lệ.');
        return;
      }
      setForgotResetToken(result.resetToken || '');
      setForgotSeconds(Number(result.expiresIn) || 600);
      setForgotMessage(result.message || 'Xác minh thành công.');
      setForgotStep('reset');
    } catch {
      setForgotError('Không thể xác minh mã. Vui lòng thử lại.');
    } finally {
      setForgotLoading(false);
    }
  }

  async function completePasswordReset() { // Hàm xử lý nghiệp vụ: completePasswordReset
    if (forgotPassword.length < 8 || forgotPassword.length > 72 || !/[A-Z]/.test(forgotPassword) || !/[a-z]/.test(forgotPassword) || !/\d/.test(forgotPassword)) {
      setForgotError('Mật khẩu cần 8–72 ký tự, gồm chữ hoa, chữ thường và số.');
      return;
    }
    if (forgotPassword !== forgotConfirmPassword) {
      setForgotError('Mật khẩu xác nhận không khớp.');
      return;
    }
    setForgotLoading(true);
    setForgotError('');
    try {
      const response = await fetch(`${API_URL}?action=password_reset_complete`, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          requestId: forgotRequestId,
          resetToken: forgotResetToken,
          password: forgotPassword,
          confirmPassword: forgotConfirmPassword
        })
      });
      const result = await response.json();
      if (!response.ok) {
        setForgotError(result.message || 'Không thể cập nhật mật khẩu.');
        return;
      }
      setForgotMessage(result.message || 'Mật khẩu đã được cập nhật.');
      setForgotStep('success');
      setPassword('');
      setConfirmPassword('');
      setForgotSeconds(0);
    } catch {
      setForgotError('Không thể kết nối máy chủ để cập nhật mật khẩu.');
    } finally {
      setForgotLoading(false);
    }
  }

  function submitForgotPassword(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (forgotStep === 'request') requestPasswordReset();
    else if (forgotStep === 'verify') verifyPasswordResetCode();
    else if (forgotStep === 'reset') completePasswordReset();
  }

  const forgotTimeLabel = `${String(Math.floor(forgotSeconds / 60)).padStart(2, '0')}:${String(forgotSeconds % 60).padStart(2, '0')}`;

  function handleSwitch(nextMode: AuthMode) { // Hàm xử lý nghiệp vụ: handleSwitch
    setMode(nextMode);
    setError('');
    if (onSwitchMode) {
      onSwitchMode(nextMode);
    }
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const normalizedEmail = email.trim().toLowerCase();

    if (mode === 'register') {
      if (!fullName.trim() || !normalizedEmail || !password) {
        setError('Vui lòng nhập đầy đủ thông tin bắt buộc.');
        return;
      }
      if (!/^\S+@\S+\.\S+$/.test(normalizedEmail)) {
        setError('Email không đúng định dạng.');
        return;
      }
      if (password.length < 8 || password.length > 72 || !/[A-Z]/.test(password) || !/[a-z]/.test(password) || !/\d/.test(password)) {
        setError('Mật khẩu cần 8–72 ký tự, gồm chữ hoa, chữ thường và số.');
        return;
      }
      if (password !== confirmPassword) {
        setError('Mật khẩu xác nhận không khớp.');
        return;
      }
      if (captchaInput.trim() !== '' && captchaInput.trim() !== captchaCode) {
        setError('Mã xác thực không chính xác.');
        return;
      }
      if (!agreeTerms) {
        setError('Vui lòng đồng ý với Điều khoản và điều kiện.');
        return;
      }
    } else {
      if (!normalizedEmail || !password) {
        setError('Vui lòng nhập email và mật khẩu.');
        return;
      }
    }

    setIsSubmitting(true);
    setError('');
    try {
      const response = await fetch(`${API_URL}?action=${mode}`, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          fullName: fullName.trim(),
          email: normalizedEmail,
          phone: phone.trim(),
          password,
        }),
      });
      const result = await response.json();
      if (!response.ok) {
        setError(result.message || 'Không thể xử lý yêu cầu.');
        return;
      }
      onAuthenticated(result.user);
    } catch {
      setError('Không thể kết nối máy chủ. Vui lòng thử lại sau.');
    } finally {
      setIsSubmitting(false);
    }
  }

  async function handleSocialLogin(provider: OAuthProvider) { // Hàm xử lý nghiệp vụ: handleSocialLogin
    if (oauthStatus && !oauthStatus[provider]?.configured) {
      setError(provider === 'facebook'
        ? 'Facebook Login chưa có Meta App ID và App Secret thật. Hãy cấu hình Meta App trước khi đăng ký.'
        : 'Đăng nhập Google chưa được cấu hình trên máy chủ.');
      return;
    }
    setSocialProvider(provider);
    setError('');
    try {
      const response = await fetch(`${API_URL}?action=oauth_start&provider=${provider}&intent=${mode}`, { credentials: 'include' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const result = await response.json();
      if (!response.ok) {
        setError(result.message || 'Đăng nhập mạng xã hội chưa được cấu hình.');
        return;
      }
      if (!result.authorizationUrl) {
        setError('Máy chủ không trả về địa chỉ xác thực.');
        return;
      }
      const authorizationUrl = new URL(result.authorizationUrl);
      const isLocalHost = authorizationUrl.hostname === 'localhost' || authorizationUrl.hostname === '127.0.0.1' || authorizationUrl.hostname === window.location.hostname;
      const allowedHosts = provider === 'google'
        ? ['accounts.google.com']
        : ['www.facebook.com', 'facebook.com'];
      if (!isLocalHost && (authorizationUrl.protocol !== 'https:' || !allowedHosts.includes(authorizationUrl.hostname))) {
        setError('Địa chỉ xác thực từ máy chủ không hợp lệ.');
        return;
      }
      window.location.assign(authorizationUrl.toString());
    } catch {
      setError('Không thể kết nối máy chủ xác thực.');
    } finally {
      setSocialProvider(null);
    }
  }

  return (
    <section
      style={{
        position: 'relative',
        minHeight: 'calc(100vh - 96px)',
        background: 'linear-gradient(135deg, rgba(13,27,46,0.94) 0%, rgba(13,27,46,0.9) 60%, rgba(13,27,46,0.97) 100%), url("https://images.unsplash.com/photo-1489599849927-2ee91cede3ba?auto=format&fit=crop&w=1920&q=80") center/cover no-repeat',
        padding: '36px 20px 54px',
        display: 'flex',
        alignItems: 'flex-start'
      }}
    >
      {/* Ambient glow */}
      <div
        style={{
          position: 'absolute',
          top: '20%',
          left: '10%',
          width: 320,
          height: 320,
          background: 'radial-gradient(circle, rgba(244,192,74,0.12) 0%, transparent 70%)',
          pointerEvents: 'none'
        }}
      />

      <div
        className="aurora-auth-layout"
        style={{
          maxWidth: 1320,
          margin: '0 auto',
          width: '100%',
          display: 'grid',
          gridTemplateColumns: '1fr 480px',
          gap: 48,
          alignItems: 'start',
          position: 'relative',
          zIndex: 2
        }}
      >
        {/* LEFT COLUMN: HERO INFORMATION & PERKS */}
        <div className="aurora-auth-hero" style={{ color: '#ffffff', paddingRight: 20 }}>
          <h1
            style={{
              fontSize: 32,
              fontWeight: 900,
              color: '#ffffff',
              textTransform: 'uppercase',
              margin: '0 0 2px 0',
              letterSpacing: 1
            }}
          >
            TRẢI NGHIỆM ĐIỆN ẢNH
          </h1>
          <div
            style={{
              fontSize: 42,
              fontWeight: 900,
              color: '#f4c04a',
              textTransform: 'uppercase',
              letterSpacing: 2,
              marginBottom: 12
            }}
          >
            ĐỈNH CAO
          </div>
          <p
            style={{
              fontSize: 14,
              color: '#cbd5e1',
              lineHeight: 1.7,
              margin: '0 0 30px 0'
            }}
          >
            Đặt vé nhanh chóng - Thanh toán tiện lợi
            <br />
            Ưu đãi hấp dẫn dành riêng cho bạn
          </p>

          {/* 4 Feature Badges */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: 13, maxWidth: 440 }}>
            {/* Perk 1 */}
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 16,
                background: 'rgba(13,27,46,0.65)',
                backdropFilter: 'blur(8px)',
                border: '1px solid rgba(255, 255, 255, 0.12)',
                borderRadius: 12,
                padding: '11px 18px'
              }}
            >
              <div
                style={{
                  width: 42,
                  height: 42,
                  borderRadius: 10,
                  border: '1.5px solid rgba(244,192,74,0.45)',
                  background: 'rgba(244,192,74,0.1)',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  flexShrink: 0
                }}
              >
                <Ticket size={21} color="#f4c04a" />
              </div>
              <div>
                <div style={{ fontSize: 14, fontWeight: 700, color: '#ffffff', marginBottom: 2 }}>
                  Đặt vé dễ dàng
                </div>
                <div style={{ fontSize: 12, color: '#94a3b8' }}>
                  Chọn phim - Chọn ghế - Thanh toán nhanh
                </div>
              </div>
            </div>

            {/* Perk 2 */}
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 16,
                background: 'rgba(13,27,46,0.65)',
                backdropFilter: 'blur(8px)',
                border: '1px solid rgba(255, 255, 255, 0.12)',
                borderRadius: 12,
                padding: '11px 18px'
              }}
            >
              <div
                style={{
                  width: 42,
                  height: 42,
                  borderRadius: 10,
                  border: '1.5px solid rgba(244,192,74,0.45)',
                  background: 'rgba(244,192,74,0.1)',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  flexShrink: 0
                }}
              >
                <Percent size={21} color="#f4c04a" />
              </div>
              <div>
                <div style={{ fontSize: 14, fontWeight: 700, color: '#ffffff', marginBottom: 2 }}>
                  Ưu đãi hấp dẫn
                </div>
                <div style={{ fontSize: 12, color: '#94a3b8' }}>
                  Nhiều chương trình khuyến mãi đặc biệt
                </div>
              </div>
            </div>

            {/* Perk 3 */}
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 16,
                background: 'rgba(13,27,46,0.65)',
                backdropFilter: 'blur(8px)',
                border: '1px solid rgba(255, 255, 255, 0.12)',
                borderRadius: 12,
                padding: '11px 18px'
              }}
            >
              <div
                style={{
                  width: 42,
                  height: 42,
                  borderRadius: 10,
                  border: '1.5px solid rgba(244,192,74,0.45)',
                  background: 'rgba(244,192,74,0.1)',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  flexShrink: 0
                }}
              >
                <Crown size={21} color="#f4c04a" />
              </div>
              <div>
                <div style={{ fontSize: 14, fontWeight: 700, color: '#ffffff', marginBottom: 2 }}>
                  Thành viên Aurora
                </div>
                <div style={{ fontSize: 12, color: '#94a3b8' }}>
                  Tích điểm đổi quà - Nâng hạng thành viên
                </div>
              </div>
            </div>

            {/* Perk 4 */}
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 16,
                background: 'rgba(13,27,46,0.65)',
                backdropFilter: 'blur(8px)',
                border: '1px solid rgba(255, 255, 255, 0.12)',
                borderRadius: 12,
                padding: '11px 18px'
              }}
            >
              <div
                style={{
                  width: 42,
                  height: 42,
                  borderRadius: 10,
                  border: '1.5px solid rgba(244,192,74,0.45)',
                  background: 'rgba(244,192,74,0.1)',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  flexShrink: 0
                }}
              >
                <ShieldCheck size={21} color="#f4c04a" />
              </div>
              <div>
                <div style={{ fontSize: 14, fontWeight: 700, color: '#ffffff', marginBottom: 2 }}>
                  An toàn & bảo mật
                </div>
                <div style={{ fontSize: 12, color: '#94a3b8' }}>
                  Thông tin của bạn luôn được bảo vệ
                </div>
              </div>
            </div>
          </div>
        </div>

        {/* RIGHT COLUMN: THE AUTH CARD (FIXED DIMENSIONS & STABLE POSITION) */}
        <div
          className="aurora-auth-card"
          style={{
            position: 'relative',
            background: '#ffffff',
            borderRadius: 18,
            boxShadow: '0 20px 50px rgba(0,0,0,0.45)',
            padding: '26px 30px 22px',
            width: '100%',
            maxWidth: 480,
            height: 615,
            boxSizing: 'border-box',
            display: 'flex',
            flexDirection: 'column',
            justifyContent: 'space-between'
          }}
        >
          {/* Close button inside card */}
          <button
            type="button"
            onClick={onClose}
            title="Quay lại trang chủ"
            style={{
              position: 'absolute',
              top: 18,
              right: 18,
              border: 'none',
              background: '#f1f5f9',
              borderRadius: '50%',
              width: 30,
              height: 30,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              color: '#64748b',
              cursor: 'pointer'
            }}
          >
            <X size={16} />
          </button>

          {/* TOP HEADER OF CARD */}
          <div style={{ display: 'flex', alignItems: 'center', gap: 14, marginBottom: 12 }}>
            <div
              style={{
                width: 46,
                height: 46,
                borderRadius: '50%',
                background: '#fef9ee',
                border: '2px solid #f4c04a',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                color: '#f4c04a',
                flexShrink: 0
              }}
            >
              <User size={23} />
            </div>
            <div>
              <h2
                style={{
                  margin: 0,
                  fontSize: 20,
                  fontWeight: 900,
                  color: '#0d1b2e',
                  textTransform: 'uppercase',
                  letterSpacing: 0.5
                }}
              >
                {mode === 'register' ? 'ĐĂNG KÝ TÀI KHOẢN' : 'ĐĂNG NHẬP'}
              </h2>
              <div style={{ width: 44, height: 3, background: '#f4c04a', borderRadius: 2, marginTop: 4 }} />
            </div>
          </div>

          {/* FORM AREA */}
          <form
            onSubmit={handleSubmit}
            style={{
              flex: 1,
              display: 'flex',
              flexDirection: 'column',
              justifyContent: 'space-between'
            }}
          >
            {notice && (
              <div role="status" style={{
                marginBottom: 10,
                padding: '9px 11px',
                borderRadius: 8,
                border: '1px solid #bfdbfe',
                background: '#eff6ff',
                color: '#1e5d9b',
                fontSize: 11.5,
                lineHeight: 1.45,
                fontWeight: 650
              }}>
                {notice}
              </div>
            )}
            {/* FIELDS CONTAINER (STABLE HEIGHT ACROSS MODES) */}
            <div
              style={{
                minHeight: 275,
                display: 'flex',
                flexDirection: 'column',
                justifyContent: mode === 'login' ? 'center' : 'flex-start',
                gap: mode === 'login' ? 14 : 0
              }}
            >
              {mode === 'register' ? (
                <>
                  {/* Họ và tên */}
                  <div style={{ marginBottom: 10 }}>
                    <label style={{ display: 'block', fontSize: 11.5, fontWeight: 700, color: '#334155', marginBottom: 4 }}>
                      Họ và tên
                    </label>
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        border: '1px solid #cbd5e1',
                        borderRadius: 8,
                        padding: '8px 12px',
                        background: '#ffffff'
                      }}
                    >
                      <User size={15} color="#94a3b8" />
                      <input
                        value={fullName}
                        onChange={e => setFullName(e.target.value)}
                        placeholder="Họ và tên"
                        style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                      />
                    </div>
                  </div>

                  {/* Email & Số điện thoại (2 Columns) */}
                  <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 10, marginBottom: 10 }}>
                    <div>
                      <label style={{ display: 'block', fontSize: 11.5, fontWeight: 700, color: '#334155', marginBottom: 4 }}>
                        Email
                      </label>
                      <div
                        style={{
                          display: 'flex',
                          alignItems: 'center',
                          gap: 8,
                          border: '1px solid #cbd5e1',
                          borderRadius: 8,
                          padding: '8px 11px',
                          background: '#ffffff'
                        }}
                      >
                        <Mail size={15} color="#94a3b8" />
                        <input
                          type="email"
                          value={email}
                          onChange={e => setEmail(e.target.value)}
                          placeholder="Email"
                          style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                        />
                      </div>
                    </div>

                    <div>
                      <label style={{ display: 'block', fontSize: 11.5, fontWeight: 700, color: '#334155', marginBottom: 4 }}>
                        Số điện thoại
                      </label>
                      <div
                        style={{
                          display: 'flex',
                          alignItems: 'center',
                          gap: 8,
                          border: '1px solid #cbd5e1',
                          borderRadius: 8,
                          padding: '8px 11px',
                          background: '#ffffff'
                        }}
                      >
                        <Phone size={15} color="#94a3b8" />
                        <input
                          type="tel"
                          value={phone}
                          onChange={e => setPhone(e.target.value)}
                          placeholder="Số điện thoại"
                          style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                        />
                      </div>
                    </div>
                  </div>

                  {/* Mật khẩu & Nhập lại mật khẩu (2 Columns) */}
                  <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 10, marginBottom: 10 }}>
                    <div>
                      <label style={{ display: 'block', fontSize: 11.5, fontWeight: 700, color: '#334155', marginBottom: 4 }}>
                        Mật khẩu
                      </label>
                      <div
                        style={{
                          display: 'flex',
                          alignItems: 'center',
                          gap: 8,
                          border: '1px solid #cbd5e1',
                          borderRadius: 8,
                          padding: '8px 10px',
                          background: '#ffffff'
                        }}
                      >
                        <Lock size={15} color="#94a3b8" />
                        <input
                          type={showPassword ? 'text' : 'password'}
                          value={password}
                          onChange={e => setPassword(e.target.value)}
                          placeholder="Mật khẩu"
                          style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                        />
                        <button
                          type="button"
                          onClick={() => setShowPassword(!showPassword)}
                          style={{ border: 'none', background: 'none', padding: 0, color: '#94a3b8', cursor: 'pointer', display: 'flex' }}
                        >
                          {showPassword ? <EyeOff size={15} /> : <Eye size={15} />}
                        </button>
                      </div>
                    </div>

                    <div>
                      <label style={{ display: 'block', fontSize: 11.5, fontWeight: 700, color: '#334155', marginBottom: 4 }}>
                        Nhập lại mật khẩu
                      </label>
                      <div
                        style={{
                          display: 'flex',
                          alignItems: 'center',
                          gap: 8,
                          border: '1px solid #cbd5e1',
                          borderRadius: 8,
                          padding: '8px 10px',
                          background: '#ffffff'
                        }}
                      >
                        <Lock size={15} color="#94a3b8" />
                        <input
                          type={showConfirmPassword ? 'text' : 'password'}
                          value={confirmPassword}
                          onChange={e => setConfirmPassword(e.target.value)}
                          placeholder="Nhập lại mật khẩu"
                          style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                        />
                        <button
                          type="button"
                          onClick={() => setShowConfirmPassword(!showConfirmPassword)}
                          style={{ border: 'none', background: 'none', padding: 0, color: '#94a3b8', cursor: 'pointer', display: 'flex' }}
                        >
                          {showConfirmPassword ? <EyeOff size={15} /> : <Eye size={15} />}
                        </button>
                      </div>
                    </div>
                  </div>

                  {/* CAPTCHA ROW */}
                  <div style={{ display: 'grid', gridTemplateColumns: '140px 1fr', gap: 10, marginBottom: 10, alignItems: 'center' }}>
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        background: '#f0fdf4',
                        border: '1px dashed #86efac',
                        borderRadius: 8,
                        padding: '6px 10px'
                      }}
                    >
                      <span
                        style={{
                          fontFamily: "'Courier New', monospace",
                          fontSize: 18,
                          fontWeight: 900,
                          letterSpacing: 4,
                          color: '#15803d',
                          userSelect: 'none'
                        }}
                      >
                        {captchaCode}
                      </span>
                      <button
                        type="button"
                        onClick={generateCaptcha}
                        title="Đổi mã xác thực"
                        style={{ border: 'none', background: 'none', cursor: 'pointer', color: '#16a34a', display: 'flex', padding: 2 }}
                      >
                        <RotateCw size={15} />
                      </button>
                    </div>

                    <div>
                      <input
                        value={captchaInput}
                        onChange={e => setCaptchaInput(e.target.value)}
                        placeholder="Nhập mã xác thực"
                        style={{
                          width: '100%',
                          border: '1px solid #cbd5e1',
                          borderRadius: 8,
                          padding: '8px 12px',
                          fontSize: 13,
                          outline: 'none',
                          color: '#0d1b2e'
                        }}
                      />
                    </div>
                  </div>

                  {/* Checkbox agreement */}
                  <div style={{ display: 'flex', alignItems: 'flex-start', gap: 8, marginTop: 2 }}>
                    <input
                      type="checkbox"
                      id="agreeTerms"
                      checked={agreeTerms}
                      onChange={e => setAgreeTerms(e.target.checked)}
                      style={{ marginTop: 2, cursor: 'pointer' }}
                    />
                    <label htmlFor="agreeTerms" style={{ fontSize: 11.5, color: '#475569', lineHeight: 1.4, cursor: 'pointer' }}>
                      Đăng ký để nhận thông tin khuyến mãi từ chúng tôi và đồng ý{' '}
                      <button
                        type="button"
                        onClick={(e) => {
                          e.preventDefault();
                          e.stopPropagation();
                          setShowTermsModal(true);
                        }}
                        style={{
                          background: 'none',
                          border: 'none',
                          padding: 0,
                          color: '#2563eb',
                          textDecoration: 'underline',
                          cursor: 'pointer',
                          fontSize: 11.5,
                          fontWeight: 700
                        }}
                      >
                        Điều khoản và điều kiện
                      </button>
                    </label>
                  </div>
                </>
              ) : (
                <>
                  {/* LOGIN MODE FIELDS */}
                  <div>
                    <label style={{ display: 'block', fontSize: 12, fontWeight: 700, color: '#334155', marginBottom: 6 }}>
                      Email hoặc số điện thoại
                    </label>
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        border: '1px solid #cbd5e1',
                        borderRadius: 8,
                        padding: '10px 12px',
                        background: '#ffffff'
                      }}
                    >
                      <Mail size={16} color="#94a3b8" />
                      <input
                        type="email"
                        value={email}
                        onChange={e => setEmail(e.target.value)}
                        placeholder="Nhập email của bạn"
                        style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                      />
                    </div>
                  </div>

                  <div>
                    <label style={{ display: 'block', fontSize: 12, fontWeight: 700, color: '#334155', marginBottom: 6 }}>
                      Mật khẩu
                    </label>
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        border: '1px solid #cbd5e1',
                        borderRadius: 8,
                        padding: '10px 12px',
                        background: '#ffffff'
                      }}
                    >
                      <Lock size={16} color="#94a3b8" />
                      <input
                        type={showPassword ? 'text' : 'password'}
                        value={password}
                        onChange={e => setPassword(e.target.value)}
                        placeholder="Nhập mật khẩu"
                        style={{ width: '100%', border: 'none', outline: 'none', fontSize: 13, color: '#0d1b2e' }}
                      />
                      <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        style={{ border: 'none', background: 'none', padding: 0, color: '#94a3b8', cursor: 'pointer', display: 'flex' }}
                      >
                        {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                      </button>
                    </div>
                  </div>

                  <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginTop: 2 }}>
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: 12, color: '#475569', cursor: 'pointer' }}>
                      <input
                        type="checkbox"
                        checked={rememberMe}
                        onChange={e => setRememberMe(e.target.checked)}
                      />
                      Ghi nhớ tài khoản
                    </label>
                    <button
                      type="button"
                      onClick={openForgotPassword}
                      style={{ border: 'none', background: 'none', padding: 0, fontSize: 12, color: '#2563eb', fontWeight: 700, cursor: 'pointer' }}
                    >
                      Quên mật khẩu?
                    </button>
                  </div>
                </>
              )}
            </div>

            {/* BOTTOM ACTIONS (ANCHORED IN SAME POSITION) */}
            <div style={{ marginTop: 10 }}>
              {/* Error Display */}
              {error && (
                <div
                  style={{
                    background: '#fef2f2',
                    border: '1px solid #fecaca',
                    color: '#dc2626',
                    borderRadius: 8,
                    padding: '7px 10px',
                    fontSize: 11.5,
                    marginBottom: 8
                  }}
                >
                  {error}
                </div>
              )}

              {/* Submit Button */}
              <button
                type="submit"
                disabled={isSubmitting}
                style={{
                  width: '100%',
                  padding: '11px 0',
                  background: isSubmitting ? '#475569' : '#0d1b2e',
                  color: '#ffffff',
                  border: 'none',
                  borderRadius: 8,
                  fontWeight: 800,
                  fontSize: 13,
                  cursor: isSubmitting ? 'wait' : 'pointer',
                  textTransform: 'uppercase',
                  letterSpacing: 0.5,
                  transition: 'background 0.2s',
                  boxShadow: '0 4px 12px rgba(13,27,46,0.25)'
                }}
              >
                {isSubmitting
                  ? 'ĐANG XỬ LÝ...'
                  : mode === 'register'
                  ? 'ĐĂNG KÝ TÀI KHOẢN NGAY'
                  : 'ĐĂNG NHẬP NGAY'}
              </button>

              {/* DIVIDER: HOẶC */}
              <div
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  gap: 12,
                  margin: '12px 0 10px'
                }}
              >
                <div style={{ flex: 1, height: 1, background: '#e2e8f0' }} />
                <span style={{ fontSize: 11, color: '#94a3b8', fontWeight: 700, letterSpacing: 1 }}>
                  HOẶC
                </span>
                <div style={{ flex: 1, height: 1, background: '#e2e8f0' }} />
              </div>

              {/* SOCIAL BUTTONS */}
              <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                {/* Google Button */}
                <button
                  type="button"
                  disabled={isSubmitting || socialProvider !== null || oauthStatus?.google?.configured === false}
                  onClick={() => handleSocialLogin('google')}
                  style={{
                    width: '100%',
                    padding: '8px 14px',
                    background: '#ffffff',
                    border: '1px solid #cbd5e1',
                    borderRadius: 8,
                    fontSize: 12.5,
                    fontWeight: 600,
                    color: '#334155',
                    cursor: socialProvider === 'google' ? 'wait' : oauthStatus?.google?.configured === false ? 'not-allowed' : 'pointer',
                    opacity: oauthStatus?.google?.configured === false ? 0.58 : 1,
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    gap: 10
                  }}
                >
                  <svg width="16" height="16" viewBox="0 0 24 24">
                    <path
                      fill="#4285F4"
                      d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"
                    />
                    <path
                      fill="#34A853"
                      d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"
                    />
                    <path
                      fill="#f4c04a"
                      d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"
                    />
                    <path
                      fill="#EA4335"
                      d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"
                    />
                  </svg>
                  <span>{socialProvider === 'google' ? 'Đang chuyển đến Google...' : oauthStatus?.google?.configured === false ? 'Google chưa được cấu hình' : mode === 'register' ? 'Đăng ký với Google' : 'Đăng nhập với Google'}</span>
                </button>

                {/* Facebook Button */}
                <button
                  type="button"
                  disabled={isSubmitting || socialProvider !== null}
                  onClick={() => handleSocialLogin('facebook')}
                  style={{
                    width: '100%',
                    padding: '8px 14px',
                    background: '#1877f2',
                    border: 'none',
                    borderRadius: 8,
                    fontSize: 12.5,
                    fontWeight: 600,
                    color: '#ffffff',
                    cursor: socialProvider === 'facebook' ? 'wait' : 'pointer',
                    opacity: socialProvider !== null && socialProvider !== 'facebook' ? 0.65 : 1,
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    gap: 10
                  }}
                >
                  {socialProvider === 'facebook'
                    ? <RotateCw size={16} color="#ffffff" className="animate-spin" />
                    : <Facebook size={16} fill="#ffffff" color="#ffffff" />}
                  <span>{socialProvider === 'facebook' ? 'Đang kết nối Facebook...' : mode === 'register' ? 'Đăng ký với Facebook' : 'Đăng nhập với Facebook'}</span>
                </button>
              </div>

              {/* Bottom Switch Mode Link */}
              <div style={{ textAlign: 'center', marginTop: 12, fontSize: 12, color: '#64748b' }}>
                {mode === 'register' ? 'Đã có tài khoản? ' : 'Chưa có tài khoản? '}
                <button
                  type="button"
                  onClick={() => handleSwitch(mode === 'register' ? 'login' : 'register')}
                  style={{
                    border: 'none',
                    background: 'none',
                    color: '#2563eb',
                    fontWeight: 700,
                    cursor: 'pointer',
                    padding: 0
                  }}
                >
                  {mode === 'register' ? 'Đăng nhập ngay' : 'Đăng ký ngay'}
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>

      {/* ─── FORGOT PASSWORD MODAL ─────────────────────────── */}
      {showForgotModal && (
        <div
          style={{
            position: 'fixed', inset: 0, zIndex: 120,
            background: 'rgba(13,27,46,0.82)', backdropFilter: 'blur(8px)',
            display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 18
          }}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="forgot-password-title"
            onClick={event => event.stopPropagation()}
            style={{
              position: 'relative', width: '100%', maxWidth: 500, background: '#ffffff',
              borderRadius: 20, overflow: 'hidden',
              boxShadow: '0 28px 80px rgba(0,0,0,0.48)', border: '1px solid rgba(255,255,255,0.65)'
            }}
          >
            <div style={{ height: 5, background: 'linear-gradient(90deg, #f4c04a 0%, #f4c04a 45%, #1d68b2 100%)' }} />
            <button
              type="button"
              onClick={closeForgotPassword}
              disabled={forgotLoading}
              aria-label="Đóng khôi phục mật khẩu"
              style={{
                position: 'absolute', top: 20, right: 20, width: 32, height: 32,
                borderRadius: '50%', border: 'none', background: '#eef2f7', color: '#52647a',
                display: 'flex', alignItems: 'center', justifyContent: 'center', cursor: forgotLoading ? 'wait' : 'pointer'
              }}
            >
              <X size={17} />
            </button>

            <div style={{ padding: '28px 32px 30px' }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: 14, paddingRight: 38 }}>
                <div style={{
                  width: 48, height: 48, borderRadius: 14, flexShrink: 0,
                  background: 'linear-gradient(145deg, #fff8e7, #f4c04a)', border: '1px solid #f4c04a',
                  color: '#f4c04a', display: 'flex', alignItems: 'center', justifyContent: 'center'
                }}>
                  {forgotStep === 'success' ? <CheckCircle2 size={25} /> : <KeyRound size={24} />}
                </div>
                <div>
                  <h2 id="forgot-password-title" style={{ margin: 0, color: '#0d1b2e', fontSize: 21, fontWeight: 900 }}>
                    {forgotStep === 'success' ? 'Đổi mật khẩu thành công' : 'Khôi phục mật khẩu'}
                  </h2>
                  <p style={{ margin: '4px 0 0', color: '#64748b', fontSize: 12.5, lineHeight: 1.45 }}>
                    {forgotStep === 'request' && 'Nhập thông tin đã đăng ký với tài khoản Aurora.'}
                    {forgotStep === 'verify' && 'Nhập mã xác minh gồm 6 chữ số để tiếp tục.'}
                    {forgotStep === 'reset' && 'Tạo mật khẩu mới an toàn cho tài khoản của bạn.'}
                    {forgotStep === 'success' && 'Tài khoản của bạn đã được bảo vệ bằng mật khẩu mới.'}
                  </p>
                </div>
              </div>

              {forgotStep !== 'success' && (
                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr 1fr', gap: 8, margin: '24px 0 22px' }}>
                  {[
                    { key: 'request', number: 1, label: 'Tài khoản' },
                    { key: 'verify', number: 2, label: 'Xác minh' },
                    { key: 'reset', number: 3, label: 'Mật khẩu mới' }
                  ].map((item, index) => {
                    const order = ['request', 'verify', 'reset'];
                    const activeIndex = order.indexOf(forgotStep);
                    const completed = index < activeIndex;
                    const active = index === activeIndex;
                    return (
                      <div key={item.key} style={{ textAlign: 'center' }}>
                        <div style={{ height: 3, borderRadius: 3, marginBottom: 8, background: completed || active ? '#f4c04a' : '#e2e8f0' }} />
                        <div style={{ fontSize: 11, fontWeight: active ? 800 : 650, color: active ? '#f4c04a' : completed ? '#15803d' : '#94a3b8' }}>
                          {completed ? '✓' : item.number}. {item.label}
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}

              {forgotStep === 'success' ? (
                <div style={{ marginTop: 24 }}>
                  <div style={{
                    padding: '18px 20px', borderRadius: 14, background: '#f0fdf4', border: '1px solid #bbf7d0',
                    color: '#166534', fontSize: 13, lineHeight: 1.6, textAlign: 'center'
                  }}>
                    <CheckCircle2 size={30} style={{ marginBottom: 7 }} />
                    <div style={{ fontWeight: 800, marginBottom: 3 }}>{forgotMessage}</div>
                    <div>Bạn có thể sử dụng mật khẩu mới để đăng nhập ngay.</div>
                  </div>
                  <button
                    type="button"
                    onClick={() => { setShowForgotModal(false); setMode('login'); setEmail(forgotIdentifier.includes('@') ? forgotIdentifier : ''); }}
                    style={{
                      width: '100%', marginTop: 18, padding: '12px 16px', border: 'none', borderRadius: 10,
                      background: '#0d1b2e', color: '#fff', fontSize: 13, fontWeight: 800, cursor: 'pointer'
                    }}
                  >
                    QUAY LẠI ĐĂNG NHẬP
                  </button>
                </div>
              ) : (
                <form onSubmit={submitForgotPassword}>
                  {forgotStep === 'request' && (
                    <div>
                      <label style={{ display: 'block', color: '#334155', fontSize: 12.5, fontWeight: 750, marginBottom: 7 }}>
                        Email hoặc số điện thoại
                      </label>
                      <div style={{ display: 'flex', alignItems: 'center', gap: 10, border: '1px solid #cbd5e1', borderRadius: 10, padding: '11px 13px' }}>
                        <Mail size={17} color="#8ca0b7" />
                        <input
                          autoFocus
                          value={forgotIdentifier}
                          onChange={event => setForgotIdentifier(event.target.value)}
                          placeholder="Nhập email hoặc số điện thoại đã đăng ký"
                          autoComplete="username"
                          style={{ flex: 1, minWidth: 0, border: 'none', outline: 'none', color: '#0d1b2e', fontSize: 13 }}
                        />
                      </div>
                      <div style={{ display: 'flex', gap: 9, marginTop: 12, padding: '11px 12px', borderRadius: 10, background: '#f8fafc', color: '#64748b', fontSize: 11.5, lineHeight: 1.5 }}>
                        <ShieldCheck size={17} color="#1d68b2" style={{ flexShrink: 0 }} />
                        Aurora không tiết lộ tài khoản có tồn tại hay không. Mã xác minh chỉ có hiệu lực 10 phút.
                      </div>
                    </div>
                  )}

                  {forgotStep === 'verify' && (
                    <div>
                      <div style={{ textAlign: 'center', color: '#52647a', fontSize: 12.5, marginBottom: 13 }}>
                        Mã đã được gửi theo thông tin <strong style={{ color: '#0d1b2e' }}>{forgotIdentifier}</strong>
                      </div>
                      <input
                        autoFocus
                        inputMode="numeric"
                        maxLength={6}
                        value={forgotCode}
                        onChange={event => setForgotCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
                        placeholder="000000"
                        aria-label="Mã xác minh 6 chữ số"
                        style={{
                          width: '100%', boxSizing: 'border-box', border: '1.5px solid #b8c7d9', borderRadius: 12,
                          padding: '13px 16px', outline: 'none', textAlign: 'center', color: '#0d1b2e',
                          fontSize: 25, fontWeight: 850, letterSpacing: 11, fontFamily: 'monospace'
                        }}
                      />
                      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginTop: 10, fontSize: 11.5 }}>
                        <span style={{ color: forgotSeconds > 0 ? '#64748b' : '#dc2626' }}>
                          {forgotSeconds > 0 ? `Mã hết hạn sau ${forgotTimeLabel}` : 'Mã đã hết hạn'}
                        </span>
                        <button
                          type="button"
                          disabled={forgotLoading || forgotSeconds > 540}
                          onClick={requestPasswordReset}
                          style={{ border: 'none', background: 'none', padding: 0, color: forgotSeconds > 540 ? '#94a3b8' : '#1d68b2', fontSize: 11.5, fontWeight: 800, cursor: forgotSeconds > 540 ? 'not-allowed' : 'pointer' }}
                        >
                          Gửi lại mã
                        </button>
                      </div>
                      {developmentCode && (
                        <div style={{ marginTop: 12, padding: '10px 12px', borderRadius: 10, background: '#fff8e7', border: '1px dashed #f4c04a', color: '#f4c04a', fontSize: 11.5, textAlign: 'center' }}>
                          Môi trường WAMP local — mã kiểm thử: <strong style={{ fontSize: 15, letterSpacing: 2 }}>{developmentCode}</strong>
                        </div>
                      )}
                    </div>
                  )}

                  {forgotStep === 'reset' && (
                    <div style={{ display: 'grid', gap: 13 }}>
                      <div>
                        <label style={{ display: 'block', color: '#334155', fontSize: 12.5, fontWeight: 750, marginBottom: 7 }}>Mật khẩu mới</label>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10, border: '1px solid #cbd5e1', borderRadius: 10, padding: '11px 13px' }}>
                          <Lock size={17} color="#8ca0b7" />
                          <input
                            autoFocus
                            type={showForgotPassword ? 'text' : 'password'}
                            value={forgotPassword}
                            onChange={event => setForgotPassword(event.target.value)}
                            autoComplete="new-password"
                            placeholder="Nhập mật khẩu mới"
                            style={{ flex: 1, minWidth: 0, border: 'none', outline: 'none', fontSize: 13 }}
                          />
                          <button type="button" onClick={() => setShowForgotPassword(value => !value)} style={{ border: 'none', background: 'none', color: '#8ca0b7', padding: 0, display: 'flex', cursor: 'pointer' }}>
                            {showForgotPassword ? <EyeOff size={17} /> : <Eye size={17} />}
                          </button>
                        </div>
                      </div>
                      <div>
                        <label style={{ display: 'block', color: '#334155', fontSize: 12.5, fontWeight: 750, marginBottom: 7 }}>Xác nhận mật khẩu mới</label>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10, border: '1px solid #cbd5e1', borderRadius: 10, padding: '11px 13px' }}>
                          <Lock size={17} color="#8ca0b7" />
                          <input
                            type={showForgotPassword ? 'text' : 'password'}
                            value={forgotConfirmPassword}
                            onChange={event => setForgotConfirmPassword(event.target.value)}
                            autoComplete="new-password"
                            placeholder="Nhập lại mật khẩu mới"
                            style={{ flex: 1, minWidth: 0, border: 'none', outline: 'none', fontSize: 13 }}
                          />
                        </div>
                      </div>
                      <div style={{ padding: '10px 12px', borderRadius: 10, background: '#f8fafc', color: '#64748b', fontSize: 11.5 }}>
                        Dùng 8–72 ký tự, có ít nhất một chữ hoa, một chữ thường và một chữ số.
                      </div>
                    </div>
                  )}

                  {forgotMessage && forgotStep !== 'request' && (
                    <div style={{ marginTop: 13, padding: '9px 11px', borderRadius: 9, background: '#eff6ff', border: '1px solid #bfdbfe', color: '#1e5d9b', fontSize: 11.5 }}>
                      {forgotMessage}
                    </div>
                  )}
                  {forgotError && (
                    <div role="alert" style={{ marginTop: 13, padding: '9px 11px', borderRadius: 9, background: '#fef2f2', border: '1px solid #fecaca', color: '#c62828', fontSize: 11.5 }}>
                      {forgotError}
                    </div>
                  )}

                  <button
                    type="submit"
                    disabled={forgotLoading || (forgotStep === 'verify' && forgotSeconds <= 0)}
                    style={{
                      width: '100%', marginTop: 18, padding: '12px 16px', border: 'none', borderRadius: 10,
                      background: forgotLoading ? '#52647a' : '#0d1b2e', color: '#fff', fontSize: 13,
                      fontWeight: 850, cursor: forgotLoading ? 'wait' : 'pointer', boxShadow: '0 8px 18px rgba(13,27,46,0.2)'
                    }}
                  >
                    {forgotLoading ? 'ĐANG XỬ LÝ...' : forgotStep === 'request' ? 'GỬI MÃ XÁC MINH' : forgotStep === 'verify' ? 'XÁC MINH MÃ' : 'CẬP NHẬT MẬT KHẨU'}
                  </button>
                  {forgotStep === 'request' && (
                    <button type="button" onClick={closeForgotPassword} style={{ width: '100%', marginTop: 11, border: 'none', background: 'none', color: '#52647a', fontSize: 12, fontWeight: 700, cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 6 }}>
                      <ArrowLeft size={15} /> Quay lại đăng nhập
                    </button>
                  )}
                </form>
              )}
            </div>
          </div>
        </div>
      )}

      {/* ─── TERMS & CONDITIONS MODAL ───────────────────────── */}
      {showTermsModal && (
        <div
          onClick={() => setShowTermsModal(false)}
          style={{
            position: 'fixed',
            inset: 0,
            zIndex: 100,
            background: 'rgba(13,27,46,0.78)',
            backdropFilter: 'blur(6px)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: 16
          }}
        >
          <div
            onClick={e => e.stopPropagation()}
            style={{
              background: '#ffffff',
              borderRadius: 16,
              maxWidth: 660,
              width: '100%',
              maxHeight: '88vh',
              display: 'flex',
              flexDirection: 'column',
              boxShadow: '0 25px 60px rgba(0,0,0,0.5)',
              overflow: 'hidden'
            }}
          >
            {/* Modal Header */}
            <div
              style={{
                padding: '18px 24px',
                borderBottom: '1px solid #e2e8f0',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                background: '#f8fafc'
              }}
            >
              <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
                <div
                  style={{
                    width: 38,
                    height: 38,
                    borderRadius: 10,
                    background: 'rgba(244,192,74,0.18)',
                    border: '1px solid #f4c04a',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    color: '#f4c04a'
                  }}
                >
                  <FileText size={20} />
                </div>
                <div>
                  <h3 style={{ margin: 0, fontSize: 16, fontWeight: 800, color: '#0d1b2e' }}>
                    ĐIỀU KHOẢN VÀ ĐIỀU KIỆN SỬ DỤNG
                  </h3>
                  <p style={{ margin: 0, fontSize: 11.5, color: '#64748b' }}>
                    Áp dụng cho khách hàng & thành viên hệ thống Aurora Cinema
                  </p>
                </div>
              </div>

              <button
                type="button"
                onClick={() => setShowTermsModal(false)}
                style={{
                  border: 'none',
                  background: '#e2e8f0',
                  borderRadius: '50%',
                  width: 30,
                  height: 30,
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  color: '#475569',
                  cursor: 'pointer'
                }}
              >
                <X size={16} />
              </button>
            </div>

            {/* Modal Scrollable Body */}
            <div
              style={{
                padding: '22px 26px',
                overflowY: 'auto',
                fontSize: 13,
                lineHeight: 1.65,
                color: '#334155'
              }}
            >
              {/* Section 1 */}
              <div style={{ marginBottom: 18 }}>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  1. Giới thiệu chung
                </h4>
                <p style={{ margin: 0, color: '#475569' }}>
                  Chào mừng quý khách đến với hệ thống rạp chiếu phim <strong>Aurora Cinema</strong>. Khi đăng ký tài khoản thành viên hoặc sử dụng dịch vụ trực tuyến của chúng tôi, quý khách xác nhận đã đọc, hiểu và đồng ý tuân thủ toàn bộ các điều khoản và điều kiện được quy định dưới đây.
                </p>
              </div>

              {/* Section 2 */}
              <div style={{ marginBottom: 18 }}>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  2. Đăng ký & Bảo mật tài khoản
                </h4>
                <ul style={{ margin: '0', paddingLeft: 18, color: '#475569' }}>
                  <li>Khách hàng cam kết cung cấp thông tin đăng ký (Họ tên, Email, Số điện thoại) chính xác, trung thực và thuộc quyền sở hữu của chính mình.</li>
                  <li>Khách hàng có trách nhiệm tự bảo mật thông tin tài khoản và mật khẩu. Aurora Cinema không chịu trách nhiệm đối với các tổn thất phát sinh do khách hàng làm lộ thông tin đăng nhập cho bên thứ ba.</li>
                  <li>Mỗi số điện thoại và email chỉ được liên kết với một tài khoản thành viên Aurora Cinema duy nhất.</li>
                </ul>
              </div>

              {/* Section 3 */}
              <div style={{ marginBottom: 18 }}>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  3. Quy định đặt vé & Thanh toán trực tuyến
                </h4>
                <ul style={{ margin: '0', paddingLeft: 18, color: '#475569' }}>
                  <li>Sau khi hoàn tất thanh toán vé xem phim, mã vé điện tử (Mã QR / Barcode) sẽ được gửi đến email đăng ký và lưu trữ trong mục vé của quý khách.</li>
                  <li>Quý khách vui lòng đến rạp trước giờ chiếu tối thiểu 10 - 15 phút để làm thủ tục vào phòng chiếu hoặc quét vé tự động.</li>
                  <li>Vé xem phim đã thanh toán thành công tuân thủ theo chính sách đổi/trả vé của cụm rạp trước giờ chiếu tối thiểu 60 phút theo quy định hiện hành.</li>
                </ul>
              </div>

              {/* Section 4 */}
              <div style={{ marginBottom: 18 }}>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  4. Quyền lợi thành viên & Tích điểm Aurora
                </h4>
                <ul style={{ margin: '0', paddingLeft: 18, color: '#475569' }}>
                  <li>Thành viên được tích điểm thưởng với mỗi giao dịch mua vé xem phim và combo bắp nước trực tuyến hoặc tại quầy.</li>
                  <li>Điểm thưởng có thể dùng để đổi vé xem phim, combo bắp nước hoặc các quà tặng ưu đãi độc quyền theo từng hạng thành viên (Standard, Silver, Gold, Platinum).</li>
                  <li>Điểm thưởng thành viên có thời hạn sử dụng theo niên độ quy định của chương trình khách hàng thân thiết.</li>
                </ul>
              </div>

              {/* Section 5 */}
              <div style={{ marginBottom: 18 }}>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  5. Quy định văn hóa phòng chiếu & Bản quyền
                </h4>
                <ul style={{ margin: '0', paddingLeft: 18, color: '#475569' }}>
                  <li><strong>Tuyệt đối nghiêm cấm:</strong> Mọi hành vi quay phim, chụp ảnh, ghi âm hoặc phát trực tiếp (livestream) nội dung phim trong phòng chiếu. Mọi hành vi vi phạm sẽ bị xử lý theo Luật Sở hữu trí tuệ của Việt Nam.</li>
                  <li>Giữ trật tự, chuyển điện thoại sang chế độ rung, không gây ảnh hưởng đến trải nghiệm của khán giả xung quanh.</li>
                  <li>Không mang đồ ăn, thức uống có mùi từ bên ngoài vào phòng chiếu của rạp.</li>
                </ul>
              </div>

              {/* Section 6 */}
              <div>
                <h4 style={{ margin: '0 0 6px', fontSize: 13.5, fontWeight: 800, color: '#0d1b2e' }}>
                  6. Bảo vệ quyền riêng tư & Dữ liệu cá nhân
                </h4>
                <p style={{ margin: 0, color: '#475569' }}>
                  Aurora Cinema cam kết bảo mật tuyệt đối các thông tin cá nhân của quý khách theo các tiêu chuẩn bảo vệ dữ liệu. Thông tin cá nhân chỉ được sử dụng để quản lý tài khoản, gửi thông tin giao dịch vé, chăm sóc khách hàng và gửi ưu đãi khi được quý khách đồng ý.
                </p>
              </div>
            </div>

            {/* Modal Footer */}
            <div
              style={{
                padding: '14px 24px',
                borderTop: '1px solid #e2e8f0',
                background: '#f8fafc',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'flex-end',
                gap: 12
              }}
            >
              <button
                type="button"
                onClick={() => setShowTermsModal(false)}
                style={{
                  padding: '9px 18px',
                  background: '#ffffff',
                  border: '1px solid #cbd5e1',
                  borderRadius: 8,
                  fontSize: 13,
                  fontWeight: 600,
                  color: '#475569',
                  cursor: 'pointer'
                }}
              >
                Đóng
              </button>
              <button
                type="button"
                onClick={() => {
                  setAgreeTerms(true);
                  setShowTermsModal(false);
                }}
                style={{
                  padding: '9px 22px',
                  background: '#0d1b2e',
                  border: 'none',
                  borderRadius: 8,
                  fontSize: 13,
                  fontWeight: 700,
                  color: '#f4c04a',
                  cursor: 'pointer',
                  display: 'flex',
                  alignItems: 'center',
                  gap: 8,
                  boxShadow: '0 4px 12px rgba(13,27,46,0.25)'
                }}
              >
                <CheckCircle2 size={16} />
                <span>Tôi đã hiểu và đồng ý</span>
              </button>
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
