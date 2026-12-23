/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/components/MascotAssistantWidget.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Google Gemini AI (RAG)
 */
import React, { useState, useRef, useEffect, useCallback } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {
  X, Maximize2, Send, Sparkles, User, RefreshCw,
  ChevronRight, Volume2, VolumeX, Copy, Check
} from 'lucide-react';
import { useCinemaAiChat } from '../hooks/useCinemaAiChat'; // Nạp module/thành phần từ ../hooks/useCinemaAiChat
import { AiMessageRenderer } from './AiMessageRenderer'; // Nạp module/thành phần từ ./AiMessageRenderer
import { AiAssistantModal } from './AiAssistantModal'; // Nạp module/thành phần từ ./AiAssistantModal
import AuroraMascot3D, { Mascot3DExpression, Mascot3DPose } from './AuroraMascot3D'; // Nạp module/thành phần từ ./AuroraMascot3D
import { emsAsset } from '../services/apiClient'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP

interface MascotAssistantWidgetProps {
  userRole: string;
  userId?: string | number;
  userName?: string;
  onNavigateTab?: (tab: string) => void;
  isFullModalOpen: boolean;
  onToggleFullModal: (open: boolean) => void;
  onOpenKeyModal?: () => void;
}

type MascotPoseKey = 'idle' | 'walk' | 'wave' | 'heart' | 'cute' | 'dance' | 'think' | 'celebrate';

const REAL_3D_POSES: Record<
  MascotPoseKey,
  { src: string; anim: string; label: string; badge?: string }
> = {
  idle: {
    src: emsAsset('assets/aurora-assistant/rig/aurora-master-v3.png'),
    anim: 'animate-mascot-float',
    label: 'Aurora AI',
  },
  walk: {
    src: emsAsset('assets/aurora-assistant/aurora-intro.png'),
    anim: 'animate-mascot-dance',
    label: 'Đang đi dạo',
  },
  wave: {
    src: emsAsset('assets/aurora-assistant/aurora-wave.png'),
    anim: 'animate-mascot-float',
    label: 'Chào bạn 👋',
  },
  heart: {
    src: emsAsset('assets/aurora-assistant/aurora-thanks.png'),
    anim: 'animate-mascot-dance',
    label: 'Bắn tim 💖',
    badge: '💖',
  },
  cute: {
    src: emsAsset('assets/aurora-assistant/aurora-notify.png'),
    anim: 'animate-mascot-think',
    label: 'Làm duyên ✨',
    badge: '💋',
  },
  dance: {
    src: emsAsset('assets/aurora-assistant/aurora-intro.png'),
    anim: 'animate-mascot-dance',
    label: 'Nhảy múa 🎵',
    badge: '🎵',
  },
  think: {
    src: emsAsset('assets/aurora-assistant/aurora-thinking.png'),
    anim: 'animate-mascot-think',
    label: 'Đang suy nghĩ...',
    badge: '💭',
  },
  celebrate: {
    src: emsAsset('assets/aurora-assistant/aurora-advisor.png'),
    anim: 'animate-mascot-celebrate',
    label: 'Xong rồi 🥳',
    badge: '🎉',
  },
};

export const MascotAssistantWidget: React.FC<MascotAssistantWidgetProps> = ({
  userRole,
  userId,
  userName,
  onNavigateTab,
  isFullModalOpen,
  onToggleFullModal,
  onOpenKeyModal,
}) => {
  const chat = useCinemaAiChat({ userRole, userId, userName });
  const {
    query,
    setQuery,
    loading,
    messages,
    sendMessage,
    copiedId,
    handleCopy,
    isSpeakingId,
    handleSpeak,
    handleResetChat,
  } = chat;

  const isManager = userRole === 'manager';

  const quickPrompts = isManager
    ? [
        'Rạp hiện có bao nhiêu nhân viên?',
        'Xem top KPI nhân viên',
        'Kiểm tra chấm công hôm nay',
        'Quỹ lương tháng này',
      ]
    : [
        'Tháng này tôi làm được bao nhiêu công?',
        'Lịch làm việc tuần này của tôi',
        'Những bài test nào tôi chưa làm?',
        'CTKM đang chạy có gì?',
      ];

  // Preload cả 7 dáng 3D thật để chuyển dáng tức thì không giật
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    Object.values(REAL_3D_POSES).forEach(p => {
      const img = new Image();
      img.src = p.src;
    });
  }, []);

  const [isMobile, setIsMobile] = useState<boolean>(() =>
    typeof window !== 'undefined' ? window.innerWidth < 640 : false
  );
  const mascotSize = isMobile ? 60 : 86;

  const [position, setPosition] = useState<{ x: number; y: number }>(() => { // State lưu trạng thái "position" hiển thị và cập nhật trên giao diện
    const mobile = typeof window !== 'undefined' && window.innerWidth < 640;
    const size = mobile ? 60 : 86;
    if (!mobile) {
      try {
        const saved = localStorage.getItem('aurora_mascot_pos'); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
        if (saved) {
          const parsed = JSON.parse(saved);
          if (typeof parsed.x === 'number' && typeof parsed.y === 'number') {
            return {
              x: Math.max(12, Math.min(window.innerWidth - size - 16, parsed.x)),
              y: Math.max(12, Math.min(window.innerHeight - size - 24, parsed.y)),
            };
          }
        }
      } catch {}
    }
    return {
      x: typeof window !== 'undefined' ? window.innerWidth - size - (mobile ? 14 : 16) : 800,
      y: typeof window !== 'undefined' ? window.innerHeight - size - (mobile ? 74 : 30) : 600,
    };
  });

  const [isDragging, setIsDragging] = useState(false); // State lưu trạng thái "isDragging" hiển thị và cập nhật trên giao diện
  const [isHovered, setIsHovered] = useState(false); // State lưu trạng thái "isHovered" hiển thị và cập nhật trên giao diện
  const [isMiniChatOpen, setIsMiniChatOpen] = useState(false); // State lưu trạng thái "isMiniChatOpen" hiển thị và cập nhật trên giao diện
  const [isWalking, setIsWalking] = useState(false); // State lưu trạng thái "isWalking" hiển thị và cập nhật trên giao diện
  const [facingLeft, setFacingLeft] = useState(false); // State lưu trạng thái "facingLeft" hiển thị và cập nhật trên giao diện
  const [justReplied, setJustReplied] = useState(false); // State lưu trạng thái "justReplied" hiển thị và cập nhật trên giao diện
  const [idlePose, setIdlePose] = useState<MascotPoseKey>('wave');
  const [showGreeting, setShowGreeting] = useState<boolean>(() => { // State lưu trạng thái "showGreeting" hiển thị và cập nhật trên giao diện
    try {
      return sessionStorage.getItem('aurora_greeting_closed') !== '1';
    } catch {
      return true;
    }
  });

  const prevMsgCountRef = useRef(messages.length); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "prevMsgCountRef" không gây render lại
  const posRef = useRef(position); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "posRef" không gây render lại
  posRef.current = position;
  const dragStartOffset = useRef<{ x: number; y: number }>({ x: 0, y: 0 }); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "dragStartOffset" không gây render lại
  const dragStartClient = useRef<{ x: number; y: number }>({ x: 0, y: 0 }); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "dragStartClient" không gây render lại
  const hasDraggedRef = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "hasDraggedRef" không gây render lại
  const messagesEndRef = useRef<HTMLDivElement | null>(null);

  // Cố định linh vật đứng yên tại góc dưới phải (không tự đi lung tung gây rối trên mobile/PC)
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    setIsWalking(false);
    setFacingLeft(false);
  }, []);

  // Luân phiên dáng 3D thật (vẫy tay -> bắn tim -> làm duyên -> nhảy múa -> chính diện)
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const cycle: MascotPoseKey[] = ['wave', 'heart', 'cute', 'dance', 'idle'];
    let idx = 0;
    const timer = window.setInterval(() => {
      idx = (idx + 1) % cycle.length;
      setIdlePose(cycle[idx]);
    }, 3800);
    return () => window.clearInterval(timer);
  }, []);

  // Ăn mừng khi AI vừa trả lời xong
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (messages.length > prevMsgCountRef.current) {
      const last = messages[messages.length - 1];
      if (last && last.sender !== 'user') {
        setJustReplied(true);
        const t = setTimeout(() => setJustReplied(false), 2800);
        prevMsgCountRef.current = messages.length;
        return () => clearTimeout(t);
      }
    }
    prevMsgCountRef.current = messages.length;
  }, [messages]);

  const activePoseKey: MascotPoseKey = loading
    ? 'think'
    : justReplied
    ? 'celebrate'
    : isDragging
    ? 'dance'
    : isHovered
    ? 'heart'
    : isWalking
    ? 'walk'
    : idlePose;

  const pose = REAL_3D_POSES[activePoseKey];

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const handleResize = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleResize
      const mobile = window.innerWidth < 640;
      const size = mobile ? 60 : 86;
      setIsMobile(mobile);
      setPosition((prev) =>
        mobile
          ? { x: window.innerWidth - size - 14, y: window.innerHeight - size - 74 }
          : {
              x: Math.max(12, Math.min(window.innerWidth - size - 16, prev.x)),
              y: Math.max(12, Math.min(window.innerHeight - size - 24, prev.y)),
            }
      );
    };
    window.addEventListener('resize', handleResize);
    return () => window.removeEventListener('resize', handleResize);
  }, []);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (isMiniChatOpen) {
      setTimeout(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
      }, 80);
    }
  }, [isMiniChatOpen, messages, loading]);

  const handlePointerDown = (clientX: number, clientY: number) => { // Hàm xử lý sự kiện / nghiệp vụ: handlePointerDown
    setIsDragging(true);
    hasDraggedRef.current = false;
    dragStartClient.current = { x: clientX, y: clientY };
    dragStartOffset.current = {
      x: clientX - position.x,
      y: clientY - position.y,
    };
  };

  const handlePointerMove = useCallback( // Khai báo hàm xử lý "handlePointerMove" có cache tham chiếu
    (clientX: number, clientY: number) => {
      if (!isDragging) return;
      const dx = clientX - dragStartClient.current.x;
      const dy = clientY - dragStartClient.current.y;
      if (Math.hypot(dx, dy) > 10) hasDraggedRef.current = true;

      const clampedX = Math.max(10, Math.min(window.innerWidth - mascotSize - 10, clientX - dragStartOffset.current.x));
      const clampedY = Math.max(10, Math.min(window.innerHeight - mascotSize - 16, clientY - dragStartOffset.current.y));
      setPosition({ x: clampedX, y: clampedY });
    },
    [isDragging, mascotSize]
  );

  const handlePointerUp = useCallback(() => { // Khai báo hàm xử lý "handlePointerUp" có cache tham chiếu
    if (!isDragging) return;
    setIsDragging(false);

    if (!hasDraggedRef.current) {
      setIsMiniChatOpen((prev) => !prev);
      setShowGreeting(false);
    } else {
      localStorage.setItem('aurora_mascot_pos', JSON.stringify(posRef.current)); // Lưu dữ liệu tạm vào localStorage trình duyệt
    }
  }, [isDragging]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!isDragging) return;
    const onPointerMove = (e: PointerEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: onPointerMove
      e.preventDefault();
      handlePointerMove(e.clientX, e.clientY);
    };
    const onPointerUp = () => handlePointerUp();

    window.addEventListener('pointermove', onPointerMove, { passive: false });
    window.addEventListener('pointerup', onPointerUp);
    window.addEventListener('pointercancel', onPointerUp);
    return () => {
      window.removeEventListener('pointermove', onPointerMove);
      window.removeEventListener('pointerup', onPointerUp);
      window.removeEventListener('pointercancel', onPointerUp);
    };
  }, [isDragging, handlePointerMove, handlePointerUp]);

  const handleMiniSubmit = (e: React.FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleMiniSubmit
    e.preventDefault();
    if (query.trim() && !loading) {
      sendMessage(query.trim());
    }
  };

  const computeMiniChatPosition = (): React.CSSProperties => { // Hàm xử lý sự kiện / nghiệp vụ: computeMiniChatPosition
    if (isMobile) {
      return {
        right: '10px',
        bottom: '134px',
        width: 'min(355px, calc(100vw - 20px))',
        height: 'min(420px, 58vh)',
      };
    }
    return {
      right: '20px',
      bottom: '116px',
      width: '376px',
      height: `${Math.min(510, Math.max(380, window.innerHeight - 140))}px`,
    };
  };

  return (
    <>
      {/* 1. LINH VẬT 3D CHÍNH CHỦ AURORA — CỐ ĐỊNH GỌN TẠI GÓC DƯỚI PHẢI */}
      <div
        className="fixed right-3 bottom-[68px] sm:right-5 sm:bottom-5 z-[60] select-none group"
        onMouseEnter={() => setIsHovered(true)}
        onMouseLeave={() => setIsHovered(false)}
      >
        <button
          type="button"
          aria-label="Mở trợ lý Aurora AI"
          onClick={() => {
            setIsMiniChatOpen((prev) => !prev);
            setShowGreeting(false);
          }}
          className="relative cursor-pointer transition-transform duration-200 hover:scale-105 active:scale-95 bg-transparent border-0 p-0"
          title="Nhấp để trò chuyện với Aurora AI"
        >
          {/* Hào quang vàng Aurora */}
          <div className="absolute -inset-2 bg-amber-400/30 rounded-full blur-lg -z-10 animate-pulse pointer-events-none" />

          {/* Hiệu ứng tim / nụ hôn / nốt nhạc bay quanh linh vật 3D */}
          {pose.badge && (
            <>
              <span className="absolute -top-2 right-0 text-base pointer-events-none animate-mascot-sparkle">
                {pose.badge}
              </span>
              <span className="absolute -top-1 -left-1 text-xs pointer-events-none animate-mascot-sparkle [animation-delay:0.45s]">
                ✨
              </span>
            </>
          )}

          {/* Linh vật 3D chính chủ AuroraMascot3D gọn đẹp trên mọi thiết bị */}
          <div
            className="flex items-center justify-center transition-transform duration-300"
            style={{
              width: `${mascotSize}px`,
              height: `${mascotSize}px`,
              transform: facingLeft ? 'scaleX(-1)' : 'scaleX(1)',
            }}
          >
            <AuroraMascot3D
              size={mascotSize}
              pose={
                (activePoseKey === 'think'
                  ? 'think'
                  : activePoseKey === 'celebrate'
                  ? 'point'
                  : activePoseKey === 'heart'
                  ? 'heart'
                  : activePoseKey === 'cute'
                  ? 'announce'
                  : activePoseKey === 'dance' || activePoseKey === 'walk'
                  ? 'clap'
                  : activePoseKey === 'wave'
                  ? 'wave'
                  : 'idle') as Mascot3DPose
              }
              expression={
                (activePoseKey === 'think'
                  ? 'thinking'
                  : activePoseKey === 'celebrate'
                  ? 'excited'
                  : activePoseKey === 'heart'
                  ? 'love'
                  : activePoseKey === 'cute'
                  ? 'wink'
                  : activePoseKey === 'dance'
                  ? 'excited'
                  : 'happy') as Mascot3DExpression
              }
              talking={loading || justReplied}
              interactive={!isDragging}
            />
          </div>

          {/* Bóng chân */}
          <div className="w-10 sm:w-12 h-1.5 bg-slate-950/20 rounded-full blur-xs mx-auto -mt-1 pointer-events-none" />

          {/* Nhãn trạng thái: chỉ hiện trên tablet/desktop để mobile gọn thoáng */}
          <div className="hidden sm:flex absolute -bottom-1.5 left-1/2 -translate-x-1/2 whitespace-nowrap px-2.5 py-0.5 bg-white/95 backdrop-blur-md border border-slate-200/90 rounded-full items-center gap-1 shadow-[0_4px_14px_rgba(15,23,42,0.12)] pointer-events-none">
            <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
            <span className="text-[10px] font-bold text-slate-800 tracking-tight">
              {isDragging ? 'Bay nào! 🚀' : pose.label}
            </span>
          </div>

          {/* Bong bóng lời chào sáng sạch (ẩn trên mobile để không che nội dung) */}
          {!isMobile && showGreeting && !isMiniChatOpen && !isFullModalOpen && (
            <div
              onMouseDown={(e) => e.stopPropagation()}
              onTouchStart={(e) => e.stopPropagation()}
              onClick={(e) => e.stopPropagation()}
              style={{
                position: 'absolute',
                bottom: '100%',
                right: '0',
                left: 'auto',
                width: '264px',
                maxWidth: 'calc(100vw - 32px)',
                marginBottom: '12px',
              }}
              className="bg-white/98 backdrop-blur-xl text-slate-700 text-xs p-4 rounded-3xl shadow-[0_18px_45px_rgba(15,23,42,0.16)] border border-slate-200/90 pointer-events-auto cursor-default text-left"
            >
              <div className="flex items-start justify-between gap-1.5">
                <div className="flex items-center gap-1.5">
                  <span className="w-2 h-2 rounded-full bg-emerald-500 animate-ping" />
                  <span className="text-[10px] font-extrabold uppercase tracking-wider text-amber-600">
                    Aurora AI • Sẵn sàng hỗ trợ
                  </span>
                </div>
                <button
                  type="button"
                  onClick={(e) => {
                    e.stopPropagation();
                    setShowGreeting(false);
                    try {
                      sessionStorage.setItem('aurora_greeting_closed', '1');
                    } catch {}
                  }}
                  className="text-slate-400 hover:text-slate-700 p-0.5 rounded-lg hover:bg-slate-100 transition cursor-pointer"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              </div>

              <p className="mt-1.5 leading-relaxed text-slate-600">
                Chào{' '}
                <strong className="text-slate-900">
                  {userName && !/^nhân\s*viên\s*\(/i.test(userName.trim()) ? userName.trim() : 'bạn'}
                </strong>
                ! Hỏi mình chấm công, số công tháng, lịch trực hay bài test nhé ✨
              </p>

              <div className="mt-3 flex items-center justify-end">
                <span
                  role="button"
                  tabIndex={0}
                  onClick={(e) => {
                    e.stopPropagation();
                    setIsMiniChatOpen(true);
                    setShowGreeting(false);
                  }}
                  className="px-3.5 py-1.5 bg-amber-500 hover:bg-amber-600 text-white font-bold rounded-xl text-[11px] transition cursor-pointer shadow-sm flex items-center gap-1"
                >
                  <span>Trò chuyện ngay</span>
                  <ChevronRight className="w-3 h-3" />
                </span>
              </div>
            </div>
          )}
        </button>
      </div>

      {/* 2. Ô CHAT MINI SÁNG SẠCH HIỆN ĐẠI ĐỒNG BỘ EMS */}
      {isMiniChatOpen && !isFullModalOpen && (
        <div
          style={computeMiniChatPosition()}
          className="fixed z-[70] bg-white border border-slate-200/90 rounded-2xl sm:rounded-[24px] shadow-[0_20px_55px_-12px_rgba(15,23,42,0.24),0_0_0_1px_rgba(245,158,11,0.12)] flex flex-col overflow-hidden text-slate-800"
        >
          {/* Header trắng kem - vàng gold thanh lịch */}
          <div className="px-3 sm:px-4 py-2.5 sm:py-3 bg-gradient-to-r from-amber-50/90 via-white to-amber-50/60 border-b border-slate-200/80 flex items-center justify-between gap-2 shrink-0">
            <div className="flex items-center gap-2.5 min-w-0">
              <div className="relative w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-white border border-amber-200/90 flex items-center justify-center shadow-xs overflow-hidden shrink-0">
                <AuroraMascot3D
                  size={38}
                  pose={(loading ? 'think' : justReplied ? 'clap' : 'wave') as Mascot3DPose}
                  expression={(loading ? 'thinking' : justReplied ? 'excited' : 'happy') as Mascot3DExpression}
                  talking={loading || justReplied}
                  interactive={false}
                />
                <span className="absolute bottom-0.5 right-0.5 w-2 h-2 rounded-full bg-emerald-500 ring-2 ring-white" />
              </div>
              <div className="min-w-0">
                <div className="flex items-center gap-1.5">
                  <h4 className="font-extrabold text-xs sm:text-sm text-slate-900 tracking-tight whitespace-nowrap">Aurora AI</h4>
                  <span className="text-[9px] font-extrabold px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-200 shrink-0">
                    Gemini
                  </span>
                </div>
                <p className="text-[10.5px] text-slate-500 truncate">
                  {loading ? 'Đang tra cứu dữ liệu...' : 'Trợ lý nghiệp vụ Aurora Cinema'}
                </p>
              </div>
            </div>

            <div className="flex items-center gap-0.5 shrink-0">
              <button
                type="button"
                onClick={handleResetChat}
                className="p-2 text-slate-400 hover:text-amber-600 hover:bg-amber-50 rounded-xl transition cursor-pointer"
                title="Cuộc trò chuyện mới"
              >
                <RefreshCw className="w-3.5 h-3.5" />
              </button>
              <button
                type="button"
                onClick={() => {
                  setIsMiniChatOpen(false);
                  onToggleFullModal(true);
                }}
                className="p-2 text-slate-400 hover:text-amber-600 hover:bg-amber-50 rounded-xl transition cursor-pointer"
                title="Phóng to"
              >
                <Maximize2 className="w-3.5 h-3.5" />
              </button>
              <button
                type="button"
                onClick={() => setIsMiniChatOpen(false)}
                className="p-2 text-slate-400 hover:text-rose-500 hover:bg-rose-50 rounded-xl transition cursor-pointer"
                title="Thu gọn"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
          </div>

          {/* Khu vực tin nhắn nền xám sáng tinh tế */}
          <div className="flex-1 px-3 sm:px-4 py-3 overflow-y-auto space-y-3 bg-slate-50/80 text-xs">
            {messages.map((m) => {
              const isUser = m.sender === 'user';
              return (
                <div
                  key={m.id}
                  className={`flex gap-2.5 group/msg ${isUser ? 'flex-row-reverse' : 'flex-row'}`}
                >
                  <div
                    className={`w-7 h-7 rounded-full flex items-center justify-center shrink-0 shadow-2xs mt-0.5 ${
                      isUser
                        ? 'bg-slate-900 text-amber-400'
                        : 'bg-white border border-amber-200 overflow-hidden'
                    }`}
                  >
                    {isUser ? (
                      <User className="w-3.5 h-3.5" />
                    ) : (
                      <img src={emsAsset('assets/aurora-assistant/rig/aurora-master-v3.png')} alt="Aurora" className="w-6 h-6 object-contain" />
                    )}
                  </div>

                  <div className="max-w-[84%] space-y-1">
                    <div
                      className={`rounded-2xl px-3.5 py-2.5 text-[12.5px] leading-relaxed ${
                        isUser
                          ? 'bg-gradient-to-br from-amber-500 to-amber-600 text-white font-semibold rounded-tr-sm shadow-sm shadow-amber-500/20'
                          : 'bg-white border border-slate-200/90 text-slate-700 rounded-tl-sm shadow-[0_2px_10px_rgba(15,23,42,0.04)]'
                      }`}
                    >
                      <AiMessageRenderer content={m.text} isUser={isUser} theme="light" />

                      {!isUser && m.followUps && m.followUps.length > 0 && (
                        <div className="mt-2.5 pt-2 border-t border-slate-100 flex flex-wrap gap-1.5">
                          {m.followUps.map((f, fIdx) => (
                            <button
                              key={fIdx}
                              type="button"
                              onClick={() => sendMessage(f)}
                              className="px-2.5 py-1 bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200/90 rounded-full text-[10.5px] font-semibold transition text-left cursor-pointer flex items-center gap-1"
                            >
                              <Sparkles className="w-2.5 h-2.5 text-amber-500 shrink-0" />
                              <span>{f}</span>
                            </button>
                          ))}
                        </div>
                      )}
                    </div>

                    {!isUser && (
                      <div className="flex items-center gap-1 px-1 opacity-0 group-hover/msg:opacity-100 transition-opacity">
                        <button
                          type="button"
                          onClick={() => handleCopy(m.id, m.text)}
                          className="p-1 text-slate-400 hover:text-amber-600 rounded-lg hover:bg-slate-200/60 cursor-pointer"
                          title="Sao chép"
                        >
                          {copiedId === m.id ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                        </button>
                        <button
                          type="button"
                          onClick={() => handleSpeak(m.id, m.text)}
                          className="p-1 text-slate-400 hover:text-amber-600 rounded-lg hover:bg-slate-200/60 cursor-pointer"
                          title="Đọc to"
                        >
                          {isSpeakingId === m.id ? <VolumeX className="w-3 h-3 text-amber-600" /> : <Volume2 className="w-3 h-3" />}
                        </button>
                      </div>
                    )}
                  </div>
                </div>
              );
            })}

            {loading && (
              <div className="flex gap-2.5 items-center">
                <div className="w-7 h-7 rounded-full bg-white border border-amber-200 flex items-center justify-center shrink-0 overflow-hidden shadow-2xs">
                  <img src={emsAsset('assets/aurora-assistant/aurora-thinking.png')} alt="Thinking" className="w-6 h-6 object-contain animate-mascot-think" />
                </div>
                <div className="bg-white border border-slate-200 rounded-2xl rounded-tl-sm px-3.5 py-2.5 flex items-center gap-2 text-xs text-slate-600 shadow-2xs">
                  <span>Aurora đang trả lời</span>
                  <span className="flex gap-1">
                    <span className="w-1.5 h-1.5 bg-amber-500 rounded-full animate-bounce" />
                    <span className="w-1.5 h-1.5 bg-amber-400 rounded-full animate-bounce [animation-delay:0.18s]" />
                    <span className="w-1.5 h-1.5 bg-amber-300 rounded-full animate-bounce [animation-delay:0.36s]" />
                  </span>
                </div>
              </div>
            )}
            <div ref={messagesEndRef} />
          </div>

          {/* Gợi ý hỏi nhanh 1 hàng gọn gàng cuộn ngang trên mobile */}
          <div className="px-3 py-1.5 bg-white border-t border-slate-100 flex flex-nowrap sm:flex-wrap gap-1.5 overflow-x-auto shrink-0">
            {quickPrompts.slice(0, 3).map((p, i) => (
              <button
                key={i}
                type="button"
                disabled={loading}
                onClick={() => sendMessage(p)}
                className="shrink-0 whitespace-nowrap px-2.5 py-1 rounded-full bg-slate-100 hover:bg-amber-50 border border-slate-200/80 hover:border-amber-300 text-[10.5px] font-semibold text-slate-700 hover:text-amber-800 transition cursor-pointer disabled:opacity-40"
              >
                {p}
              </button>
            ))}
          </div>

          {/* Thanh nhập tin nhắn sáng sạch hiện đại */}
          <form onSubmit={handleMiniSubmit} className="p-2.5 sm:p-3 bg-white border-t border-slate-100 flex items-center gap-2 shrink-0">
            <input
              type="text"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder="Hỏi Aurora bất cứ điều gì..."
              className="flex-1 min-w-0 bg-slate-100/90 border border-slate-200 focus:bg-white focus:border-amber-400 focus:ring-2 focus:ring-amber-400/20 rounded-full px-3.5 py-2 text-xs text-slate-900 placeholder-slate-400 focus:outline-none transition"
            />
            <button
              type="submit"
              disabled={!query.trim() || loading}
              className="w-9 h-9 bg-amber-500 hover:bg-amber-600 disabled:bg-slate-200 disabled:text-slate-400 text-white font-bold rounded-full transition cursor-pointer flex items-center justify-center shadow-sm shrink-0"
              title="Gửi câu hỏi"
            >
              <Send className="w-4 h-4" />
            </button>
          </form>
        </div>
      )}

      {/* 3. MÀN HÌNH CHAT ĐẦY ĐỦ */}
      <AiAssistantModal
        isOpen={isFullModalOpen}
        onClose={() => onToggleFullModal(false)}
        onMinimizeToMini={() => {
          onToggleFullModal(false);
          setIsMiniChatOpen(true);
        }}
        onOpenKeyModal={onOpenKeyModal}
        userRole={userRole}
        userId={userId}
        userName={userName}
        onNavigateTab={onNavigateTab}
      />
    </>
  );
};
