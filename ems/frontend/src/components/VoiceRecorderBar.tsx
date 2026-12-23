/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/components/VoiceRecorderBar.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useEffect, useRef, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { LoaderCircle, Pause, Play, RotateCcw, Send, Square, Trash2 } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

type VoiceRecorderBarProps = {
  sending?: boolean;
  onCancel: () => void;
  onSendFile: (file: File) => Promise<void> | void;
  onError: (message: string) => void;
};

const BAR_COUNT = 30;

function formatDuration(sec: number) { // Hàm xử lý nghiệp vụ: formatDuration
  const s = Math.max(0, Math.floor(sec));
  const m = Math.floor(s / 60);
  const r = s % 60;
  return `${m}:${String(r).padStart(2, '0')}`;
}

export default function VoiceRecorderBar({ sending, onCancel, onSendFile, onError }: VoiceRecorderBarProps) { // Hàm xử lý nghiệp vụ: VoiceRecorderBar
  const [phase, setPhase] = useState<'recording' | 'preview'>('recording'); // State lưu trạng thái "phase" hiển thị và cập nhật trên giao diện
  const [elapsed, setElapsed] = useState(0); // State lưu trạng thái "elapsed" hiển thị và cập nhật trên giao diện
  const [bars, setBars] = useState<number[]>(() => Array(BAR_COUNT).fill(18)); // State lưu trạng thái "bars" hiển thị và cập nhật trên giao diện
  const [recordedFile, setRecordedFile] = useState<File | null>(null);
  const [previewUrl, setPreviewUrl] = useState(''); // State lưu trạng thái "previewUrl" hiển thị và cập nhật trên giao diện
  const [playing, setPlaying] = useState(false); // State lưu trạng thái "playing" hiển thị và cập nhật trên giao diện
  const [playProgress, setPlayProgress] = useState(0); // State lưu trạng thái "playProgress" hiển thị và cập nhật trên giao diện
  const [playTime, setPlayTime] = useState(0); // State lưu trạng thái "playTime" hiển thị và cập nhật trên giao diện

  const recorderRef = useRef<MediaRecorder | null>(null);
  const mountedRef = useRef(true); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "mountedRef" không gây render lại
  const streamRef = useRef<MediaStream | null>(null);
  const audioCtxRef = useRef<AudioContext | null>(null);
  const rafRef = useRef<number>(0); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "rafRef" không gây render lại
  const timerRef = useRef<number>(0); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "timerRef" không gây render lại
  const chunksRef = useRef<Blob[]>([]); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "chunksRef" không gây render lại
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const sendAfterStopRef = useRef(false); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "sendAfterStopRef" không gây render lại
  const recordedBarsRef = useRef<number[]>([]); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "recordedBarsRef" không gây render lại

  const cleanupMedia = () => { // Hàm xử lý sự kiện / nghiệp vụ: cleanupMedia
    window.cancelAnimationFrame(rafRef.current);
    window.clearInterval(timerRef.current);
    streamRef.current?.getTracks().forEach((t) => t.stop());
    streamRef.current = null;
    if (audioCtxRef.current && audioCtxRef.current.state !== 'closed') {
      void audioCtxRef.current.close().catch(() => {});
    }
    audioCtxRef.current = null;
  };

  const startRecording = async () => { // Hàm xử lý sự kiện / nghiệp vụ: startRecording
    cleanupMedia();
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    setPreviewUrl('');
    setRecordedFile(null);
    setPlaying(false);
    setPlayProgress(0);
    setPlayTime(0);
    setElapsed(0);
    setPhase('recording');
    recordedBarsRef.current = [];
    setBars(Array(BAR_COUNT).fill(16));
    sendAfterStopRef.current = false;

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      if (!mountedRef.current) {
        stream.getTracks().forEach((track) => track.stop());
        return;
      }
      streamRef.current = stream;

      // Pick best supported audio mime type (Chrome webm, Safari mp4)
      const preferred = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'];
      const mimeType = preferred.find((m) => typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported?.(m)) || '';
      const media = mimeType ? new MediaRecorder(stream, { mimeType }) : new MediaRecorder(stream);
      recorderRef.current = media;
      chunksRef.current = [];

      media.ondataavailable = (e) => {
        if (e.data && e.data.size > 0) chunksRef.current.push(e.data);
      };

      media.onstop = () => {
        const finalMime = media.mimeType || mimeType || 'audio/webm';
        const ext = finalMime.includes('mp4') ? 'm4a' : finalMime.includes('ogg') ? 'ogg' : 'webm';
        const blob = new Blob(chunksRef.current, { type: finalMime });
        const file = new File([blob], `ghi-am-${Date.now()}.${ext}`, { type: finalMime });
        cleanupMedia();

        if (sendAfterStopRef.current) {
          sendAfterStopRef.current = false;
          void onSendFile(file);
          return;
        }
        const url = URL.createObjectURL(blob);
        setRecordedFile(file);
        setPreviewUrl(url);
        setPhase('preview');
        if (recordedBarsRef.current.length >= 6) {
          // Resample captured volume peaks across BAR_COUNT bars
          const src = recordedBarsRef.current;
          const sampled = Array.from({ length: BAR_COUNT }, (_, idx) => {
            const pos = Math.floor((idx / BAR_COUNT) * src.length);
            return Math.max(16, Math.min(96, src[pos] || 22));
          });
          setBars(sampled);
        }
      };

      // Live Web Audio API waveform analyser
      try {
        const AudioCtx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
        const ctx = new AudioCtx();
        audioCtxRef.current = ctx;
        const source = ctx.createMediaStreamSource(stream);
        const analyser = ctx.createAnalyser();
        analyser.fftSize = 64;
        source.connect(analyser);
        const data = new Uint8Array(analyser.frequencyBinCount);
        let lastPush = 0;

        const tick = (now: number) => { // Hàm xử lý sự kiện / nghiệp vụ: tick
          analyser.getByteFrequencyData(data);
          let sum = 0;
          for (let i = 0; i < data.length; i++) sum += data[i];
          const avg = sum / data.length;
          const level = Math.max(16, Math.min(98, Math.round((avg / 140) * 100)));
          if (now - lastPush > 75) {
            lastPush = now;
            recordedBarsRef.current.push(level);
            setBars((prev) => [...prev.slice(1), level]);
          }
          rafRef.current = window.requestAnimationFrame(tick);
        };
        rafRef.current = window.requestAnimationFrame(tick);
      } catch {
        // Fallback gentle pulse if AudioContext is unavailable
        timerRef.current = window.setInterval(() => {
          setBars((prev) => [...prev.slice(1), 24 + Math.round(Math.random() * 55)]);
        }, 120);
      }

      const startedAt = Date.now();
      const clock = window.setInterval(() => {
        setElapsed((Date.now() - startedAt) / 1000);
      }, 200);
      const prevTimer = timerRef.current;
      timerRef.current = clock;
      if (prevTimer) window.clearInterval(prevTimer);

      media.start(200);
    } catch {
      onError('Không thể truy cập micro. Hãy cấp quyền ghi âm cho trình duyệt.');
      onCancel();
    }
  };

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    mountedRef.current = true;
    void startRecording();
    return () => {
      mountedRef.current = false;
      try {
        if (recorderRef.current && recorderRef.current.state !== 'inactive') {
          recorderRef.current.onstop = null;
          recorderRef.current.stop();
        }
      } catch {
        // ignore
      }
      cleanupMedia();
    };
  }, []);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    return () => {
      if (previewUrl) URL.revokeObjectURL(previewUrl);
    };
  }, [previewUrl]);

  const stopToPreview = () => { // Hàm xử lý sự kiện / nghiệp vụ: stopToPreview
    if (recorderRef.current && recorderRef.current.state !== 'inactive') {
      sendAfterStopRef.current = false;
      recorderRef.current.stop();
    }
  };

  const handleDiscard = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleDiscard
    try {
      if (recorderRef.current && recorderRef.current.state !== 'inactive') {
        recorderRef.current.onstop = null;
        recorderRef.current.stop();
      }
    } catch {
      // ignore
    }
    cleanupMedia();
    onCancel();
  };

  const handleSend = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleSend
    if (sending) return;
    if (phase === 'recording' && recorderRef.current && recorderRef.current.state !== 'inactive') {
      sendAfterStopRef.current = true;
      recorderRef.current.stop();
      return;
    }
    if (recordedFile) {
      void onSendFile(recordedFile);
    }
  };

  const togglePlay = () => { // Hàm xử lý sự kiện / nghiệp vụ: togglePlay
    const audio = audioRef.current;
    if (!audio) return;
    if (playing) {
      audio.pause();
      setPlaying(false);
    } else {
      void audio.play().then(() => setPlaying(true)).catch(() => {});
    }
  };

  const seekAt = (ratio: number) => { // Hàm xử lý sự kiện / nghiệp vụ: seekAt
    const audio = audioRef.current;
    if (!audio || !Number.isFinite(audio.duration) || audio.duration <= 0) return;
    audio.currentTime = Math.max(0, Math.min(audio.duration, ratio * audio.duration));
    setPlayProgress(ratio);
    setPlayTime(audio.currentTime);
  };

  return (
    <div
      style={{
        display: 'flex',
        alignItems: 'center',
        gap: 8,
        padding: '6px 4px',
        width: '100%',
      }}
    >
      <button
        type="button"
        onClick={handleDiscard}
        disabled={sending}
        title="Hủy bản ghi âm"
        style={{
          width: 40,
          height: 40,
          borderRadius: 12,
          border: 'none',
          background: '#fee2e2',
          color: '#dc2626',
          display: 'grid',
          placeItems: 'center',
          cursor: 'pointer',
          flexShrink: 0,
        }}
      >
        <Trash2 size={18} />
      </button>

      {phase === 'preview' && (
        <button
          type="button"
          onClick={() => void startRecording()}
          disabled={sending}
          title="Thu âm lại"
          style={{
            width: 38,
            height: 38,
            borderRadius: 12,
            border: '1px solid #cbd5e1',
            background: '#ffffff',
            color: '#2368d8',
            display: 'grid',
            placeItems: 'center',
            cursor: 'pointer',
            flexShrink: 0,
          }}
        >
          <RotateCcw size={16} />
        </button>
      )}

      <div
        style={{
          flex: 1,
          minWidth: 0,
          height: 44,
          borderRadius: 999,
          padding: '0 14px 0 8px',
          display: 'flex',
          alignItems: 'center',
          gap: 10,
          background: phase === 'recording' ? 'linear-gradient(90deg, #e11d48, #db2777)' : '#f1f5f9',
          color: phase === 'recording' ? '#ffffff' : '#0f172a',
          border: phase === 'recording' ? 'none' : '1px solid #cbd5e1',
        }}
      >
        {phase === 'recording' ? (
          <button
            type="button"
            onClick={stopToPreview}
            title="Dừng để nghe lại"
            style={{
              width: 30,
              height: 30,
              borderRadius: '50%',
              border: 'none',
              background: '#ffffff',
              color: '#e11d48',
              display: 'grid',
              placeItems: 'center',
              cursor: 'pointer',
              flexShrink: 0,
            }}
          >
            <Square size={12} fill="currentColor" />
          </button>
        ) : (
          <button
            type="button"
            onClick={togglePlay}
            title={playing ? 'Tạm dừng' : 'Nghe thử bản ghi âm'}
            style={{
              width: 30,
              height: 30,
              borderRadius: '50%',
              border: 'none',
              background: '#2368d8',
              color: '#ffffff',
              display: 'grid',
              placeItems: 'center',
              cursor: 'pointer',
              flexShrink: 0,
            }}
          >
            {playing ? <Pause size={13} fill="currentColor" /> : <Play size={13} fill="currentColor" />}
          </button>
        )}

        <div
          onClick={(e) => {
            if (phase !== 'preview') return;
            const rect = e.currentTarget.getBoundingClientRect();
            seekAt((e.clientX - rect.left) / rect.width);
          }}
          style={{
            flex: 1,
            height: 28,
            display: 'flex',
            alignItems: 'center',
            gap: 2.5,
            cursor: phase === 'preview' ? 'pointer' : 'default',
            overflow: 'hidden',
          }}
        >
          {bars.map((h, i) => {
            const activeBar = phase === 'recording' || i / BAR_COUNT <= playProgress;
            return (
              <span
                key={i}
                style={{
                  flex: 1,
                  height: `${Math.max(18, h)}%`,
                  borderRadius: 99,
                  background:
                    phase === 'recording'
                      ? 'rgba(255,255,255,0.92)'
                      : activeBar
                        ? '#2368d8'
                        : '#94a3b8',
                  transition: 'height 80ms ease',
                }}
              />
            );
          })}
        </div>

        <span
          style={{
            fontSize: 12,
            fontWeight: 700,
            fontVariantNumeric: 'tabular-nums',
            whiteSpace: 'nowrap',
            minWidth: 36,
            textAlign: 'right',
          }}
        >
          {formatDuration(phase === 'preview' && playing ? playTime : elapsed)}
        </span>

        {previewUrl && (
          <audio
            ref={audioRef}
            src={previewUrl}
            onTimeUpdate={(e) => {
              const a = e.currentTarget;
              setPlayTime(a.currentTime);
              if (Number.isFinite(a.duration) && a.duration > 0) {
                setPlayProgress(a.currentTime / a.duration);
              }
            }}
            onEnded={() => {
              setPlaying(false);
              setPlayProgress(0);
              setPlayTime(0);
            }}
            style={{ display: 'none' }}
          />
        )}
      </div>

      <button
        type="button"
        onClick={handleSend}
        disabled={sending}
        title="Gửi ghi âm"
        style={{
          width: 42,
          height: 42,
          borderRadius: 12,
          border: 'none',
          background: '#2368d8',
          color: '#ffffff',
          display: 'grid',
          placeItems: 'center',
          cursor: 'pointer',
          flexShrink: 0,
          opacity: sending ? 0.6 : 1,
        }}
      >
        {sending ? <LoaderCircle size={18} /> : <Send size={18} />}
      </button>
    </div>
  );
}

