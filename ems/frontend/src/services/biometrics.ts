/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/services/biometrics.ts
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: ems_users, attendance_logs
 * - Dịch vụ / Thư viện tích hợp: Face-API (FaceNet 128-D + EAR 68 điểm mốc)
 */
/**
 * REAL BIOMETRIC & NETWORK VERIFICATION SERVICE
 * Nhận diện khuôn mặt THẬT bằng mô hình học máy (face-api: TinyFaceDetector + Landmarks 68 + FaceRecognition 128-d)
 * chạy hoàn toàn trên trình duyệt, kèm kiểm tra mạng Wi-Fi nội bộ qua IP rạp.
 */
import * as faceapi from '@vladmandic/face-api'; // Nạp thư viện AI nhận diện khuôn mặt (TensorFlow.js chạy trên trình duyệt)
import { EMS_ORIGIN, emsAsset } from './apiClient'; // Lấy địa chỉ Backend EMS và đường dẫn thư mục chứa model AI

export interface FaceFeatures { // Kiểu dữ liệu lưu đặc trưng khuôn mặt nhân viên
  /** Vector đặc trưng khuôn mặt 128 chiều (face descriptor) */
  descriptor?: number[]; // Mảng 128 số thực đặc trưng khuôn mặt (từ mạng FaceNet)
  capturedImage: string; // Ảnh khuôn mặt cắt nhỏ dạng Base64 để hiển thị/đối chiếu
  timestamp: number; // Thời điểm chụp mẫu khuôn mặt (milliseconds)
  hasValidFeatures?: boolean; // Cờ báo mẫu khuôn mặt có hợp lệ hay không
}

export interface NetworkConfig { // Kiểu dữ liệu cấu hình mạng Wi-Fi nội bộ rạp
  authorizedIp: string; // Danh sách IP Wi-Fi được phép chấm công (ngăn cách bằng dấu phẩy/chấm phẩy)
  wifiSsidName: string; // Tên mạng Wi-Fi hiển thị cho nhân viên (VD: AURORA-CINEMA-STAFF-5G)
  updatedAt: string; // Thời gian cập nhật cấu hình gần nhất
}

export interface DetectedFaceBox { // Kết quả phát hiện khuôn mặt trên mỗi khung hình camera thời gian thực
  hasFace: boolean; // Có phát hiện thấy khuôn mặt trong camera không
  box?: { x: number; y: number; width: number; height: number }; // Tọa độ khung hình chữ nhật bao quanh khuôn mặt
  confidence: number; // Độ tin cậy phát hiện mặt (0 - 100%)
  isOccluded?: boolean; // Cờ báo khuôn mặt có bị che (tay/khẩu trang/nghiêng) hay không
  occlusionReason?: string; // Lý do cụ thể hiển thị cảnh báo cho nhân viên
  /** Descriptor của khung hình hiện tại (nếu bắt được mặt) */
  descriptor?: number[]; // Vector 128 chiều trích xuất từ khung hình hiện tại
  /** Tỉ lệ độ mở mắt trung bình (EAR - Eye Aspect Ratio) phục vụ xác thực chớp mắt Liveness */
  eyeAspectRatio?: number; // Chỉ số độ mở mắt EAR (mở ~0.25-0.32, nhắm/chớp < 0.20)
}

const STORAGE_KEYS = { // Các khóa lưu tạm trên localStorage trình duyệt (đồng bộ với CSDL qua API)
  FACE_PREFIX: 'aurora_enrolled_face_v2_', // Tiền tố lưu mẫu Face ID theo từng userId
  WIFI_CONFIG: 'aurora_authorized_wifi_config_v3', // Khóa lưu cấu hình IP Wi-Fi nội bộ rạp
};

// =========================================================================
// [BẢO VỆ] NGƯỠNG SO KHỚP KHUÔN MẶT EUCLIDEAN (FACENET 128 CHIỀU)
// - Lý thuyết FaceNet tham khảo: 0.55. Nhóm tinh chỉnh thực tế tại rạp xuống 0.42
//   để giảm nhận diện nhầm (FAR). Khoảng cách d(u,v) <= 0.42 => ĐÚNG NGƯỜI.
// - Không truy vấn CSDL ở dòng này (hằng số cấu hình phía trình duyệt).
// =========================================================================
const MATCH_DISTANCE_THRESHOLD = 0.42;

// [BẢO VỆ] Kiểm tra IP mạng hiện tại của nhân viên có nằm trong danh sách IP Wi-Fi nội bộ rạp hay không.
// Kết nối dữ liệu: nhận clientIp từ detectCurrentNetwork() và authorizedIp từ cấu hình Wi-Fi rạp.
export function isIpInSameWifi(clientIp: string, authorizedIp: string): boolean { // Hàm xử lý nghiệp vụ: isIpInSameWifi
  if (!clientIp || !authorizedIp) return false; // Thiếu IP máy khách hoặc IP rạp => không hợp lệ
  const c = clientIp.trim().toLowerCase(); // Chuẩn hóa chuỗi IP hiện tại
  if (c === 'Đang dò mạng...' || c === 'Chưa xác định') return false; // Chưa dò xong IP => chưa cho chấm công
  const allowedIps = authorizedIp.split(/[;,\n]+/).map(ip => ip.trim().toLowerCase()).filter(Boolean); // Tách danh sách nhiều IP rạp được phép
  return allowedIps.includes(c); // Trả true nếu IP nhân viên khớp với IP Wi-Fi nội bộ rạp
}

async function getLocalIpViaWebRTC(): Promise<string | null> { // Hàm xử lý nghiệp vụ: getLocalIpViaWebRTC
  if (typeof window === 'undefined' || !(window as any).RTCPeerConnection) return null;
  return new Promise((resolve) => {
    try {
      const pc = new RTCPeerConnection({ iceServers: [] });
      pc.createDataChannel('');
      pc.createOffer().then(offer => pc.setLocalDescription(offer)).catch(() => resolve(null));
      const timer = setTimeout(() => {
        try { pc.close(); } catch { }
        resolve(null);
      }, 1200);

      pc.onicecandidate = (event) => {
        if (!event || !event.candidate || !event.candidate.candidate) return;
        const cand = event.candidate.candidate;
        const match = cand.match(/([0-9]{1,3}(\.[0-9]{1,3}){3})/);
        if (match && match[1] && !match[1].startsWith('127.')) {
          clearTimeout(timer);
          try { pc.close(); } catch { }
          resolve(match[1]);
        }
      };
    } catch {
      resolve(null);
    }
  });
}

// =========================================================================
// [BẢO VỆ] DÒ ĐỊA CHỈ IP MẠNG HIỆN TẠI ĐỂ CHỐNG CHẤM CÔNG TỪ XA (Ở NHÀ)
// - Gọi song song 3 nguồn:
//   (1) WebRTC lấy IP nội bộ LAN
//   (2) Gọi Backend PHP: GET ${EMS_ORIGIN}/network-info (file ems/backend/server.php dòng ~155)
//   (3) Gọi dịch vụ ngoài ipify.org để lấy Public IP dự phòng
// - Không ghi CSDL; chỉ trả IP về cho AttendancePage.tsx kiểm tra trước khi cho Check-in/Check-out.
// =========================================================================
export async function detectCurrentNetwork(): Promise<{ ip: string; isOnline: boolean; localIp?: string }> { // Hàm xử lý nghiệp vụ: detectCurrentNetwork
  const [rtcRes, localApiRes, publicIpRes] = await Promise.allSettled([ // Chạy song song 3 cách lấy IP (lỗi 1 cái vẫn không chết)
    getLocalIpViaWebRTC(), // Cách 1: Lấy IP mạng LAN qua WebRTC trình duyệt
    fetch(`${EMS_ORIGIN}/network-info`, { signal: AbortSignal.timeout(1200) }).then(r => (r.ok ? r.json() : null)), // Cách 2: Gọi API Backend (ems/backend/server.php) lấy IP thật server nhìn thấy
    fetch('https://api.ipify.org?format=json', { signal: AbortSignal.timeout(1500) }).then(r => (r.ok ? r.json() : null)), // Cách 3: Gọi ipify.org lấy Public IP dự phòng
  ]);

  const localIp = rtcRes.status === 'fulfilled' && rtcRes.value && rtcRes.value !== '127.0.0.1' ? rtcRes.value : null; // Lọc bỏ IP loopback 127.0.0.1
  const serverIpRaw =
    localApiRes.status === 'fulfilled' &&
      localApiRes.value?.ip &&
      localApiRes.value.ip !== '127.0.0.1' &&
      localApiRes.value.ip !== '::1'
      ? localApiRes.value.ip // Lấy IP do Backend PHP trả về
      : null;
  const serverIp = serverIpRaw?.split(',')[0].trim() || null; // Nếu qua proxy có nhiều IP thì lấy IP đầu tiên
  const publicIp = publicIpRes.status === 'fulfilled' && publicIpRes.value?.ip ? publicIpRes.value.ip : null; // Public IP dự phòng

  // Wi-Fi authorization must compare the public address seen by the server;
  // private WebRTC LAN addresses vary between devices on the same network.
  const resolvedIp = serverIp || publicIp || localIp || 'Chưa xác định'; // Ưu tiên: IP từ server -> Public IP -> LAN IP
  return {
    ip: resolvedIp, // IP chính dùng để so khớp với Wi-Fi rạp
    isOnline: typeof navigator !== 'undefined' ? navigator.onLine : true, // Kiểm tra trình duyệt có đang kết nối Internet không
    localIp: localIp || serverIp || undefined, // Trả thêm IP cục bộ để hiển thị tham khảo
  };
}

export function getAuthorizedWifiConfig(): NetworkConfig { // Hàm xử lý nghiệp vụ: getAuthorizedWifiConfig
  try {
    const stored = localStorage.getItem(STORAGE_KEYS.WIFI_CONFIG); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
    if (stored) {
      const parsed = JSON.parse(stored);
      if (parsed && parsed.authorizedIp) {
        return parsed;
      }
    }
  } catch (e) { }

  return {
    authorizedIp: '',
    updatedAt: new Date().toISOString(),
    wifiSsidName: 'AURORA-CINEMA-STAFF-5G',
  };
}

export function setAuthorizedWifiConfig(ip: string, wifiSsidName: string): NetworkConfig { // Hàm xử lý nghiệp vụ: setAuthorizedWifiConfig
  const config: NetworkConfig = {
    authorizedIp: ip,
    wifiSsidName: wifiSsidName || 'AURORA-CINEMA-STAFF-5G',
    updatedAt: new Date().toISOString(),
  };
  localStorage.setItem(STORAGE_KEYS.WIFI_CONFIG, JSON.stringify(config)); // Lưu dữ liệu tạm vào localStorage trình duyệt
  return config;
}

export async function getAvailableCameras(): Promise<MediaDeviceInfo[]> { // Hàm xử lý nghiệp vụ: getAvailableCameras
  try {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return [];
    const devices = await navigator.mediaDevices.enumerateDevices();
    return devices.filter(d => d.kind === 'videoinput');
  } catch {
    return [];
  }
}

// 2. KHỞI ĐỘNG WEBCAM TRỰC TIẾP CỦA THIẾT BỊ HIỆN TẠI (ƯU TIÊN WEBCAM MÁY TÍNH/LAPTOP THAY VÌ LINK ĐIỆN THOẠI)
export async function startWebcamStream(
  videoElement: HTMLVideoElement,
  deviceId?: string
): Promise<{ stream: MediaStream | null; activeCameraName?: string; error?: string }> {
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    return { stream: null, error: 'Trình duyệt không hỗ trợ WebRTC Camera.' };
  }

  // Tự động tìm kiếm và ưu tiên Camera tích hợp của Laptop / PC
  let targetDeviceId = deviceId;
  const isPhoneOrVirtual = (label: string) => { // Hàm xử lý sự kiện / nghiệp vụ: isPhoneOrVirtual
    const l = (label || '').toLowerCase();
    return l.includes('phone') || l.includes('droid') || l.includes('camo') ||
      l.includes('virtual') || l.includes('iriun') || l.includes('link to windows') ||
      l.includes('windows phone') || l.includes('connected device');
  };

  if (!targetDeviceId) {
    try {
      const devices = await getAvailableCameras();
      const hasVisibleLabels = devices.some(d => Boolean(d.label && d.label.trim()));
      if (devices.length > 0 && hasVisibleLabels) {
        const builtIn = devices.find(d => {
          const name = (d.label || '').toLowerCase();
          return (name.includes('integrated') || name.includes('hd') || name.includes('webcam') || name.includes('built-in') || name.includes('camera')) && !isPhoneOrVirtual(name);
        }) || devices.find(d => !isPhoneOrVirtual(d.label));

        if (builtIn && builtIn.deviceId) {
          targetDeviceId = builtIn.deviceId;
        }
      }
    } catch { }
  }

  // Chú ý: Tránh dùng { facingMode: 'user' } trước vì trên Windows 11 sẽ kích hoạt prompt liên kết điện thoại
  const candidateConstraints: MediaStreamConstraints[] = targetDeviceId
    ? [
      { video: { deviceId: { exact: targetDeviceId } } },
      { video: { deviceId: targetDeviceId } },
      { video: true }
    ]
    : [
      { video: true }, // Mở camera mặc định của phần cứng máy tính
      { video: { width: { ideal: 1280 }, height: { ideal: 720 } } },
      { video: { facingMode: 'user' } },
    ];

  let lastErr = '';
  for (const constraints of candidateConstraints) {
    try {
      let stream = await navigator.mediaDevices.getUserMedia(constraints);

      // Kiểm tra sau khi cấp quyền: nếu camera đang nhận là Phone Link mà trên máy có Webcam tích hợp, tự động chuyển
      if (!deviceId) {
        try {
          const currentTrack = stream.getVideoTracks()[0];
          const currentLabel = currentTrack?.label || '';
          if (isPhoneOrVirtual(currentLabel)) {
            const allCams = await getAvailableCameras();
            const realLaptopCam = allCams.find(c => !isPhoneOrVirtual(c.label));
            if (realLaptopCam && realLaptopCam.deviceId && realLaptopCam.deviceId !== currentTrack.getSettings().deviceId) {
              currentTrack.stop();
              stream = await navigator.mediaDevices.getUserMedia({
                video: { deviceId: { exact: realLaptopCam.deviceId } }
              });
            }
          }
        } catch { }
      }

      videoElement.srcObject = stream;
      videoElement.muted = true;
      videoElement.setAttribute('playsinline', 'true');
      videoElement.setAttribute('autoplay', 'true');

      try {
        await videoElement.play();
      } catch (playErr) {
        setTimeout(() => videoElement.play().catch(() => { }), 100);
      }

      const tracks = stream.getVideoTracks();
      const rawLabel = tracks[0]?.label || '';
      const activeCameraName = rawLabel
        ? rawLabel
        : targetDeviceId
          ? 'Webcam tích hợp máy tính'
          : 'Camera của thiết bị này';

      return { stream, activeCameraName };
    } catch (err: any) {
      lastErr = err?.name || err?.message || 'Unknown error';
      if (err?.name === 'NotAllowedError' || err?.name === 'PermissionDeniedError') {
        return {
          stream: null,
          error: 'Trình duyệt chưa được cấp quyền Camera! Vui lòng bấm biểu tượng ổ khóa hoặc camera trên thanh địa chỉ và chọn "Cho phép".'
        };
      }
      if (err?.name === 'NotReadableError') {
        return {
          stream: null,
          error: 'Camera đang bị ứng dụng khác (Zoom, Zalo, Teams...) chiếm dụng. Vui lòng tắt ứng dụng đó và thử lại.'
        };
      }
    }
  }

  return {
    stream: null,
    error: `Không thể kết nối thiết bị Webcam (${lastErr}). Bạn hãy kiểm tra lại kết nối webcam hoặc cấp quyền camera cho trình duyệt.`
  };
}

// =========================================================================
// [BẢO VỆ] TẢI 3 MÔ HÌNH AI NHẬN DIỆN KHUÔN MẶT CHẠY NGAY TRÊN TRÌNH DUYỆT
// - Thư viện: @vladmandic/face-api (nền TensorFlow.js), tải trọng số từ thư mục ems/public/models/
// - Gồm 3 mạng học sâu:
//   1. tinyFaceDetector: Phát hiện vị trí khung khuôn mặt (Input: ảnh camera -> Output: tọa độ box)
//   2. faceLandmark68TinyNet: Xác định 68 điểm mốc ngũ quan (mắt, mũi, miệng) phục vụ chống che mặt & tính EAR
//   3. faceRecognitionNet (FaceNet): Mã hóa khuôn mặt thành vector 128 số thực (Float32Array[128])
// - Chỉ tải 1 lần duy nhất (Singleton Promise) để không bị giật lag, không gọi CSDL.
// =========================================================================
let modelsPromise: Promise<void> | null = null; // Lưu cache Promise để chỉ tải bộ model AI 1 lần duy nhất
export function loadFaceModels(): Promise<void> { // Hàm xử lý nghiệp vụ: loadFaceModels
  if (!modelsPromise) { // Nếu chưa tải model lần nào
    modelsPromise = (async () => {
      const base = emsAsset('models').replace(/\/+$/, ''); // Trỏ tới thư mục chứa file trọng số: ems/public/models
      await Promise.all([ // Tải song song cả 3 mạng học sâu cùng lúc cho nhanh
        faceapi.nets.tinyFaceDetector.loadFromUri(base), // Model 1: Phát hiện khung khuôn mặt (nhẹ, chạy nhanh real-time)
        faceapi.nets.faceLandmark68TinyNet.loadFromUri(base), // Model 2: Tìm 68 điểm mốc ngũ quan (mắt, mũi, miệng)
        faceapi.nets.faceRecognitionNet.loadFromUri(base), // Model 3: Mạng FaceNet mã hóa khuôn mặt thành vector 128 chiều
      ]);
    })().catch((err) => {
      modelsPromise = null; // Nếu tải lỗi mạng thì reset để lần sau bấm thử lại được
      throw err;
    });
  }
  return modelsPromise; // Trả về Promise (nếu đã tải xong thì resolve ngay lập tức)
}

type MediaSource = HTMLVideoElement | HTMLImageElement | HTMLCanvasElement;

const detectorOptions = (inputSize = 320, scoreThreshold = 0.25) =>
  new faceapi.TinyFaceDetectorOptions({ inputSize, scoreThreshold });

// Cắt vùng khuôn mặt (có chừa lề) thành ảnh vuông 120x120
function cropFaceToDataUrl(source: MediaSource, box: { x: number; y: number; width: number; height: number }): string { // Hàm xử lý nghiệp vụ: cropFaceToDataUrl
  const canvas = document.createElement('canvas');
  canvas.width = 120;
  canvas.height = 120;
  const ctx = canvas.getContext('2d');
  if (!ctx) return '';
  const size = Math.max(box.width, box.height) * 1.35;
  const cx = box.x + box.width / 2;
  const cy = box.y + box.height / 2;
  try {
    ctx.drawImage(source, cx - size / 2, cy - size / 2, size, size, 0, 0, 120, 120);
    return canvas.toDataURL('image/jpeg', 0.88);
  } catch {
    return '';
  }
}

// =========================================================================
// [BẢO VỆ] KIỂM TRA CHE MẶT / ĐEO KHẨU TRANG / NGHIÊNG ĐẦU BẰNG 68 ĐIỂM MỐC NGŨ QUAN
// - Đầu vào: khung video, khung mặt (box), 68 điểm landmarks và độ tin cậy (score >= 0.62)
// - Lấy trung bình 6 điểm mắt trái [36..41], 6 điểm mắt phải [42..47], đầu mũi [30], miệng [60..67]
// - Kiểm tra tỷ lệ hình học (nghiêng đầu, quay ngang) + độ tương phản độ sáng pixel vùng mắt/miệng
//   => Nếu lấy tay che mắt hoặc đeo khẩu trang (độ tương phản thấp) sẽ lập tức báo isOccluded = true!
// - Xử lý 100% ở trình duyệt, không gọi CSDL.
// =========================================================================
function checkFaceOcclusionAndQuality(
  video: HTMLVideoElement,
  box: { x: number; y: number; width: number; height: number },
  landmarks: faceapi.FaceLandmarks68,
  score: number
): { isOccluded: boolean; reason?: string } {
  if (score < 0.62) {
    return {
      isOccluded: true,
      reason: 'Khuôn mặt bị che khuất hoặc chưa rõ! Vui lòng bỏ tay/vật che mặt ra.'
    };
  }

  const pts = landmarks.positions;
  if (!pts || pts.length < 68) {
    return {
      isOccluded: true,
      reason: 'Không nhận diện đủ ngũ quan khuôn mặt!'
    };
  }

  const avgPoint = (indices: number[]) => { // Hàm xử lý sự kiện / nghiệp vụ: avgPoint
    let sx = 0;
    let sy = 0;
    for (const idx of indices) {
      sx += pts[idx].x;
      sy += pts[idx].y;
    }
    return { x: sx / indices.length, y: sy / indices.length };
  };

  const leftEye = avgPoint([36, 37, 38, 39, 40, 41]); // Tâm mắt trái (trung bình 6 điểm mốc 36–41)
  const rightEye = avgPoint([42, 43, 44, 45, 46, 47]); // Tâm mắt phải (trung bình 6 điểm mốc 42–47)
  const noseTip = pts[30]; // Tọa độ đầu chóp mũi (điểm mốc số 30)
  const mouthCenter = avgPoint([60, 61, 62, 63, 64, 65, 66, 67]); // Tâm miệng (trung bình 8 điểm mốc viền trong môi)

  const eyeDist = Math.hypot(rightEye.x - leftEye.x, rightEye.y - leftEye.y); // Khoảng cách giữa 2 mắt (px)
  const eyeDistRatio = eyeDist / Math.max(1, box.width); // Tỷ lệ khoảng cách 2 mắt so với bề rộng khuôn mặt
  if (eyeDistRatio < 0.24 || eyeDistRatio > 0.56) { // Quá nhỏ (quay nghiêng) hoặc quá lớn (lỗi phát hiện) => báo che mặt
    return {
      isOccluded: true,
      reason: 'Vui lòng nhìn thẳng chính diện và không che mặt!'
    };
  }

  const eyeTilt = Math.abs(rightEye.y - leftEye.y) / Math.max(1, eyeDist); // Độ nghiêng đầu theo trục 2 mắt
  if (eyeTilt > 0.28) { // Nghiêng đầu quá mức => yêu cầu giữ thẳng đầu
    return {
      isOccluded: true,
      reason: 'Vui lòng giữ thẳng đầu và nhìn trực diện vào camera!'
    };
  }

  const noseRatioX = (noseTip.x - leftEye.x) / Math.max(1, rightEye.x - leftEye.x); // Vị trí mũi có nằm giữa 2 mắt không
  if (noseRatioX < 0.28 || noseRatioX > 0.72) { // Mũi lệch hẳn sang trái/phải => đang quay ngang
    return {
      isOccluded: true,
      reason: 'Khuôn mặt bị lệch hoặc bị che khuất! Vui lòng bỏ tay ra và nhìn thẳng.'
    };
  }

  const eyeMidY = (leftEye.y + rightEye.y) / 2;
  const noseToEye = (noseTip.y - eyeMidY) / Math.max(1, box.height);
  const mouthToNose = (mouthCenter.y - noseTip.y) / Math.max(1, box.height);
  if (noseToEye < 0.11 || noseToEye > 0.40 || mouthToNose < 0.11 || mouthToNose > 0.40) {
    return {
      isOccluded: true,
      reason: 'Phát hiện vật che mặt! Vui lòng để lộ rõ mắt, mũi, miệng.'
    };
  }

  try {
    const canvas = document.createElement('canvas');
    const cSize = 96;
    canvas.width = cSize;
    canvas.height = cSize;
    const ctx = canvas.getContext('2d');
    if (ctx) {
      ctx.drawImage(video, box.x, box.y, box.width, box.height, 0, 0, cSize, cSize);
      const imgData = ctx.getImageData(0, 0, cSize, cSize).data;

      const regionStats = (cx: number, cy: number, rx: number, ry: number) => { // Hàm xử lý sự kiện / nghiệp vụ: regionStats
        const x0 = Math.max(0, Math.floor(((cx - box.x) / box.width) * cSize - rx));
        const x1 = Math.min(cSize - 1, Math.ceil(((cx - box.x) / box.width) * cSize + rx));
        const y0 = Math.max(0, Math.floor(((cy - box.y) / box.height) * cSize - ry));
        const y1 = Math.min(cSize - 1, Math.ceil(((cy - box.y) / box.height) * cSize + ry));

        let sum = 0;
        let sumSq = 0;
        let min = 255;
        let max = 0;
        let n = 0;
        for (let y = y0; y <= y1; y++) {
          for (let x = x0; x <= x1; x++) {
            const i = (y * cSize + x) * 4;
            const lum = 0.299 * imgData[i] + 0.587 * imgData[i + 1] + 0.114 * imgData[i + 2];
            sum += lum;
            sumSq += lum * lum;
            if (lum < min) min = lum;
            if (lum > max) max = lum;
            n++;
          }
        }
        if (n === 0) return { mean: 0, std: 0, range: 0 };
        const mean = sum / n;
        const std = Math.sqrt(Math.max(0, sumSq / n - mean * mean));
        return { mean, std, range: max - min };
      };

      const lEyeStat = regionStats(leftEye.x, leftEye.y, 9, 6);
      const rEyeStat = regionStats(rightEye.x, rightEye.y, 9, 6);
      const mouthStat = regionStats(mouthCenter.x, mouthCenter.y, 12, 7);

      if (lEyeStat.range < 24 || rEyeStat.range < 24 || lEyeStat.std < 6.5 || rEyeStat.std < 6.5) {
        return {
          isOccluded: true,
          reason: 'Phát hiện tay hoặc vật che vùng mắt! Vui lòng bỏ tay ra.'
        };
      }

      if (mouthStat.range < 20 || mouthStat.std < 5.5) {
        return {
          isOccluded: true,
          reason: 'Phát hiện vật che vùng mũi/miệng! Vui lòng bỏ tay hoặc khẩu trang ra.'
        };
      }
    }
  } catch { }

  return { isOccluded: false };
}

// =========================================================================
// [BẢO VỆ] NHẬN DIỆN KHUÔN MẶT THỜI GIAN THỰC + TÍNH CHỈ SỐ CHỚP MẮT EAR (LIVENESS)
// - Được gọi liên tục từ màn hình điểm danh: ems/frontend/src/pages/AttendancePage.tsx
// - Bước 1: Gọi faceapi phát hiện mặt + 68 điểm ngũ quan + trích xuất vector 128 chiều
// - Bước 2: Ưu tiên chọn khuôn mặt gần tâm camera nhất (nếu có nhiều người đứng phía sau)
// - Bước 3: Kiểm tra che mặt/khẩu trang bằng checkFaceOcclusionAndQuality()
// - Bước 4: Tính chỉ số Tỷ lệ khung mắt EAR = (||p2-p6|| + ||p3-p5||) / (2 * ||p1-p4||)
//           từ mắt trái [36..41] và mắt phải [42..47] để AttendancePage.tsx phát hiện CHỚP MẮT THẬT
//           (chống đưa ảnh tĩnh / ảnh điện thoại vào camera chấm công hộ!)
// =========================================================================
export async function detectFaceInRealtime(video: HTMLVideoElement): Promise<DetectedFaceBox> {
  if (!video || video.readyState < 2 || !video.videoWidth) {
    return { hasFace: false, confidence: 0 };
  }

  try {
    await loadFaceModels(); // Đảm bảo 3 model AI đã tải xong trước khi quét
    const results = await faceapi
      .detectAllFaces(video, detectorOptions(320, 0.35)) // Quét toàn bộ khuôn mặt có trong khung hình video
      .withFaceLandmarks(true) // Kèm trích xuất 68 điểm mốc ngũ quan (bản Tiny cho nhanh)
      .withFaceDescriptors(); // Kèm trích xuất vector đặc trưng 128 chiều (FaceNet)

    if (!results || results.length === 0) { // Không thấy khuôn mặt nào trong camera
      return {
        hasFace: false,
        confidence: 0,
        isOccluded: false,
        occlusionReason: 'Không thấy khuôn mặt! Vui lòng nhìn thẳng vào camera.'
      };
    }

    const vw = video.videoWidth; // Chiều rộng khung hình camera
    const vh = video.videoHeight; // Chiều cao khung hình camera

    const sortedByCenter = [...results].sort((a, b) => { // Sắp xếp chọn khuôn mặt gần tâm khung hình nhất (tránh bắt nhầm người đi phía sau)
      const acx = a.detection.box.x + a.detection.box.width / 2 - vw / 2;
      const acy = a.detection.box.y + a.detection.box.height / 2 - vh / 2;
      const bcx = b.detection.box.x + b.detection.box.width / 2 - vw / 2;
      const bcy = b.detection.box.y + b.detection.box.height / 2 - vh / 2;
      return Math.hypot(acx, acy) - Math.hypot(bcx, bcy);
    });

    const result = sortedByCenter[0]; // Lấy khuôn mặt chính ở giữa màn hình
    const box = result.detection.box; // Khung chữ nhật bao mặt
    const score = result.detection.score; // Điểm tin cậy gốc (0..1)
    const confidence = Math.round(score * 100); // Quy đổi sang phần trăm (0..100%)

    const occlusionCheck = checkFaceOcclusionAndQuality( // Chạy bộ kiểm tra che mắt / khẩu trang / nghiêng đầu
      video,
      { x: box.x, y: box.y, width: box.width, height: box.height },
      result.landmarks,
      score
    );

    if (occlusionCheck.isOccluded) { // Nếu phát hiện bị che mặt => trả về cảnh báo, không cho chấm công
      return {
        hasFace: true,
        box: { x: box.x, y: box.y, width: box.width, height: box.height },
        confidence,
        isOccluded: true,
        occlusionReason: occlusionCheck.reason || 'Khuôn mặt đang bị che khuất! Vui lòng bỏ tay ra.'
      };
    }

    const pts = result.landmarks.positions; // Danh sách 68 tọa độ (x, y) điểm mốc khuôn mặt
    const calcEar = (idx: number[]) => { // Hàm tính tỷ lệ khung mắt EAR theo Soukupová & Čech (2016)
      if (!pts || pts.length < 48) return 0.3; // Dự phòng nếu thiếu điểm mắt
      const dist = (a: number, b: number) => Math.hypot(pts[a].x - pts[b].x, pts[a].y - pts[b].y); // Khoảng cách Euclid 2 điểm
      const horiz = dist(idx[0], idx[3]); // Chiều ngang khóe mắt: ||p1 - p4||
      if (horiz <= 0.001) return 0.3; // Tránh chia cho 0
      return (dist(idx[1], idx[5]) + dist(idx[2], idx[4])) / (2 * horiz); // EAR = (||p2-p6|| + ||p3-p5||) / (2 * ||p1-p4||)
    };
    const ear = Math.round(((calcEar([36, 37, 38, 39, 40, 41]) + calcEar([42, 43, 44, 45, 46, 47])) / 2) * 1000) / 1000; // EAR trung bình 2 mắt (trái 36-41, phải 42-47)

    return {
      hasFace: true, // Đã bắt được khuôn mặt hợp lệ
      box: { x: box.x, y: box.y, width: box.width, height: box.height }, // Tọa độ vẽ khung xanh trên giao diện
      confidence, // Độ tin cậy (%)
      isOccluded: false, // Không bị che khuất
      descriptor: Array.from(result.descriptor), // Chuyển Float32Array(128) sang mảng số thường để so khớp/gửi API
      eyeAspectRatio: ear // Trả về EAR để AttendancePage.tsx phát hiện nhịp chớp mắt thật (Liveness)
    };
  } catch (e) {
    console.error('Face detection error', e);
    return { hasFace: false, confidence: 0 };
  }
}

// 5. Trích xuất đặc trưng khuôn mặt THẬT từ Video Stream
export async function extractFaceFromVideo(video: HTMLVideoElement, knownTrack?: DetectedFaceBox): Promise<FaceFeatures | null> {
  if (!video) return null;
  const track = knownTrack || (await detectFaceInRealtime(video));
  if (track.hasFace && !track.isOccluded && track.confidence >= 62 && track.descriptor && track.box) {
    return {
      descriptor: track.descriptor,
      capturedImage: cropFaceToDataUrl(video, track.box),
      hasValidFeatures: true,
      timestamp: Date.now()
    };
  }

  return null;
}

// =========================================================================
// [BẢO VỆ] SO KHỚP 2 KHUÔN MẶT BẰNG KHOẢNG CÁCH EUCLIDEAN TRÊN VECTOR 128 CHIỀU
// - Input: currentFace (vector 128-D vừa quét từ camera) và enrolledFace (vector 128-D mẫu đã đăng ký
//   lưu ở localStorage & đồng bộ bảng CSDL ems_users / face_descriptors qua API)
// - Công thức: distance = sqrt( sum_{i=0..127} (u[i] - v[i])^2 )
// - Kết quả: Nếu distance <= MATCH_DISTANCE_THRESHOLD (0.42) => isMatch = true (Đúng chính chủ),
//   trả về AttendancePage.tsx để gửi API POST Check-in / Check-out ghi vào bảng CSDL attendance_logs.
// =========================================================================
export function compareFaces(currentFace: FaceFeatures, enrolledFace: FaceFeatures): { // Hàm xử lý nghiệp vụ: compareFaces
  similarity: number;
  isMatch: boolean;
  reason: string;
} {
  if (!currentFace?.descriptor || currentFace.descriptor.length !== 128) {
    return { similarity: 0, isMatch: false, reason: 'Không đọc được đặc trưng khuôn mặt hiện tại!' };
  }
  if (!enrolledFace?.descriptor || enrolledFace.descriptor.length !== 128) {
    return {
      similarity: 0,
      isMatch: false,
      reason: 'Mẫu Face ID cũ không còn hợp lệ. Vui lòng chụp lại khuôn mặt mẫu!'
    };
  }

  let sum = 0; // Biến cộng dồn tổng bình phương hiệu 128 chiều
  for (let i = 0; i < 128; i++) { // Duyệt lần lượt từng chiều từ 0 đến 127
    const d = currentFace.descriptor[i] - enrolledFace.descriptor[i]; // Hiệu giá trị giữa khuôn mặt đang quét và khuôn mặt mẫu
    sum += d * d; // Cộng bình phương độ lệch
  }
  const distance = Math.sqrt(sum); // Khoảng cách Euclid: càng nhỏ (gần 0) => 2 khuôn mặt càng giống nhau!

  let similarity: number; // Quy đổi khoảng cách sang % độ tương đồng hiển thị lên UI (5% – 99%)
  if (distance <= MATCH_DISTANCE_THRESHOLD) { // Nếu đạt ngưỡng (<= 0.42) => quy về thang 75% – 99%
    similarity = Math.round(99 - (distance / MATCH_DISTANCE_THRESHOLD) * 24); // 75 - 99
  } else { // Nếu vượt ngưỡng (> 0.42) => giảm mạnh độ tương đồng xuống dưới 75%
    similarity = Math.round(75 - ((distance - MATCH_DISTANCE_THRESHOLD) / 0.4) * 70);
  }
  similarity = Math.max(5, Math.min(99, similarity)); // Giới hạn % hiển thị trong đoạn [5, 99]

  const isMatch = distance <= MATCH_DISTANCE_THRESHOLD; // Quyết định cuối: distance <= 0.42 => KHỚP CHÍNH CHỦ!

  return {
    similarity,
    isMatch,
    reason: isMatch
      ? `Khuôn mặt trùng khớp chính chủ (${similarity}%)`
      : `Khuôn mặt không khớp (${similarity}%). Vui lòng nhìn thẳng chính diện, không che mặt!`
  };
}

// 7. Quản lý Khuôn mặt mẫu đã đăng ký theo User ID
export function getEnrolledFace(userId: string): FaceFeatures | null { // Hàm xử lý nghiệp vụ: getEnrolledFace
  try {
    const key = `${STORAGE_KEYS.FACE_PREFIX}${userId}`;
    const data = localStorage.getItem(key); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
    return data ? JSON.parse(data) : null;
  } catch (e) {
    return null;
  }
}

export function saveEnrolledFace(userId: string, face: FaceFeatures): void { // Hàm xử lý nghiệp vụ: saveEnrolledFace
  const key = `${STORAGE_KEYS.FACE_PREFIX}${userId}`;
  localStorage.setItem(key, JSON.stringify(face)); // Lưu dữ liệu tạm vào localStorage trình duyệt
}

export function removeEnrolledFace(userId: string): void { // Hàm xử lý nghiệp vụ: removeEnrolledFace
  const key = `${STORAGE_KEYS.FACE_PREFIX}${userId}`;
  localStorage.removeItem(key); // Xóa dữ liệu tạm khỏi localStorage trình duyệt
}

// 8. Trích xuất đặc trưng khuôn mặt từ file ảnh tải lên (JPG, PNG)
export function extractFaceFromDataUrl(dataUrl: string): Promise<FaceFeatures | null> {
  return new Promise((resolve) => {
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = async () => {
      try {
        await loadFaceModels();
        const result = await faceapi
          .detectSingleFace(img, detectorOptions())
          .withFaceLandmarks(true)
          .withFaceDescriptor();
        if (!result || result.detection.score < 0.4) {
          resolve(null);
          return;
        }
        const b = result.detection.box;
        resolve({
          descriptor: Array.from(result.descriptor),
          capturedImage: cropFaceToDataUrl(img, { x: b.x, y: b.y, width: b.width, height: b.height }),
          hasValidFeatures: true,
          timestamp: Date.now()
        });
      } catch (e) {
        console.error(e);
        resolve(null);
      }
    };
    img.onerror = () => resolve(null);
    img.src = dataUrl;
  });
}
