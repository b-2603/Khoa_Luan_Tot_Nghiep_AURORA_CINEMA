import { useEffect, useState } from 'react';
import { Download, MoreVertical, PlusSquare, Share, X } from 'lucide-react';

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

const DISMISS_KEY = 'aurora_pwa_install_dismissed_session_v1';

export default function PwaInstallBanner() {
  const [deferredPrompt, setDeferredPrompt] = useState<BeforeInstallPromptEvent | null>(null);
  const [isIos, setIsIos] = useState(false);
  const [isStandalone, setIsStandalone] = useState(false);
  const [dismissed, setDismissed] = useState(() => {
    try {
      return sessionStorage.getItem(DISMISS_KEY) === '1';
    } catch {
      return false;
    }
  });
  const [showGuideModal, setShowGuideModal] = useState(false);

  useEffect(() => {
    // Clear legacy permanent localStorage dismissal so install banner can appear again cleanly
    try {
      localStorage.removeItem('aurora_pwa_install_dismissed_v1');
    } catch {}

    const standalone =
      window.matchMedia('(display-mode: standalone)').matches ||
      Boolean((window.navigator as Navigator & { standalone?: boolean }).standalone);
    setIsStandalone(standalone);

    const ua = window.navigator.userAgent.toLowerCase();
    setIsIos(/iphone|ipad|ipod/.test(ua));

    const handleBeforeInstall = (e: Event) => {
      e.preventDefault();
      setDeferredPrompt(e as BeforeInstallPromptEvent);
    };
    const handleInstalled = () => {
      setIsStandalone(true);
      setDeferredPrompt(null);
      setShowGuideModal(false);
    };
    const handleOpenInstall = async () => {
      setDismissed(false);
      try {
        sessionStorage.removeItem(DISMISS_KEY);
      } catch {}
      if (deferredPrompt) {
        await deferredPrompt.prompt();
        const choice = await deferredPrompt.userChoice;
        if (choice.outcome === 'accepted') setIsStandalone(true);
        setDeferredPrompt(null);
      } else {
        setShowGuideModal(true);
      }
    };

    window.addEventListener('beforeinstallprompt', handleBeforeInstall);
    window.addEventListener('appinstalled', handleInstalled);
    window.addEventListener('aurora:open-install-app', handleOpenInstall);
    return () => {
      window.removeEventListener('beforeinstallprompt', handleBeforeInstall);
      window.removeEventListener('appinstalled', handleInstalled);
      window.removeEventListener('aurora:open-install-app', handleOpenInstall);
    };
  }, [deferredPrompt]);

  if (isStandalone) return null;

  const handleDismiss = () => {
    setDismissed(true);
    try {
      sessionStorage.setItem(DISMISS_KEY, '1');
    } catch {}
  };

  const handleInstallClick = async () => {
    if (deferredPrompt) {
      await deferredPrompt.prompt();
      const choice = await deferredPrompt.userChoice;
      if (choice.outcome === 'accepted') {
        setIsStandalone(true);
      }
      setDeferredPrompt(null);
      return;
    }
    setShowGuideModal(true);
  };

  return (
    <>
      {!dismissed && (deferredPrompt || isIos) && (
        <div className="aurora-pwa-install-banner" role="region" aria-label="Cài ứng dụng Aurora Cinema">
          <img src="/icons/icon-192.png?v=5star2" alt="Aurora Cinema App" className="aurora-pwa-icon" />
          <div className="aurora-pwa-copy">
            <strong>Ứng dụng Aurora Cinema</strong>
            <span>Cài ra màn hình chính để đặt vé nhanh hơn</span>
          </div>
          <button type="button" className="aurora-pwa-btn" onClick={handleInstallClick}>
            <Download size={14} />
            <span>Cài app</span>
          </button>
          <button type="button" className="aurora-pwa-close" onClick={handleDismiss} aria-label="Ẩn thông báo cài app">
            <X size={15} />
          </button>
        </div>
      )}

      {showGuideModal && (
        <div className="aurora-pwa-guide-backdrop" onClick={() => setShowGuideModal(false)}>
          <div className="aurora-pwa-guide-modal" onClick={(e) => e.stopPropagation()}>
            <div className="aurora-pwa-guide-head">
              <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                <img src="/icons/icon-192.png?v=5star2" alt="Aurora Cinema" style={{ width: 40, height: 40, borderRadius: 10 }} />
                <div>
                  <strong>{isIos ? 'Cài App Aurora Cinema trên iPhone' : 'Cài App Aurora Cinema ra màn hình chính'}</strong>
                  <small>Mở toàn màn hình mượt như ứng dụng gốc</small>
                </div>
              </div>
              <button type="button" onClick={() => setShowGuideModal(false)} aria-label="Đóng">
                <X size={18} />
              </button>
            </div>
            {isIos ? (
              <ol className="aurora-pwa-guide-steps">
                <li>
                  <span className="step-icon"><Share size={16} /></span>
                  <span>Bấm nút <strong>Chia sẻ</strong> ở thanh dưới cùng trình duyệt Safari.</span>
                </li>
                <li>
                  <span className="step-icon"><PlusSquare size={16} /></span>
                  <span>Chọn <strong>Thêm vào MH chính (Add to Home Screen)</strong> → bấm <strong>Thêm</strong>.</span>
                </li>
              </ol>
            ) : (
              <ol className="aurora-pwa-guide-steps">
                <li>
                  <span className="step-icon"><MoreVertical size={16} /></span>
                  <span>Bấm biểu tượng <strong>⋮ (3 chấm)</strong> ở góc trên cùng bên phải trình duyệt Chrome.</span>
                </li>
                <li>
                  <span className="step-icon"><PlusSquare size={16} /></span>
                  <span>Chọn <strong>Thêm vào màn hình chính</strong> (hoặc <strong>Cài đặt ứng dụng</strong>) → bấm <strong>Cài đặt</strong>.</span>
                </li>
              </ol>
            )}
            <button type="button" className="aurora-pwa-guide-ok" onClick={() => setShowGuideModal(false)}>
              Đã hiểu
            </button>
          </div>
        </div>
      )}
    </>
  );
}
