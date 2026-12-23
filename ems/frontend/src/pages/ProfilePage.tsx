/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/pages/ProfilePage.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useState, useEffect, useRef } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { User } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import { Mail, Phone, Calendar, Shield, Award, Star, Camera, ShieldCheck, CheckCircle2, AlertTriangle, RefreshCw, Trash2, X, Sparkles, Upload, Image, Link as LinkIcon, Check, Lock, Key, Maximize2, Crop, ZoomIn, Landmark, CreditCard } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { getCertificates, updateUser } from '../services/storage'; // Nạp hàm đọc/lưu bộ nhớ tạm trình duyệt (localStorage)
import { fetchEmployees, updateEmployee } from '../services/apiClient'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import { changePasswordApi } from '../services/authApi'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import { getEnrolledFace, saveEnrolledFace, removeEnrolledFace, startWebcamStream, extractFaceFromVideo, FaceFeatures } from '../services/biometrics'; // Nạp module/thành phần từ ../services/biometrics
import { formatDateDMY } from '../utils/dateUtils'; // Nạp module/thành phần từ ../utils/dateUtils
import { AvatarCropperModal } from '../components/AvatarCropperModal'; // Nạp module/thành phần từ ../components/AvatarCropperModal
import { ImageLightboxModal } from '../components/ImageLightboxModal'; // Nạp module/thành phần từ ../components/ImageLightboxModal

const PRESET_AVATARS = [
  'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=300&auto=format&fit=crop&q=80',
  'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=300&auto=format&fit=crop&q=80',
  'https://images.unsplash.com/photo-1494790108377-be9c29b29330?w=300&auto=format&fit=crop&q=80',
  'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=300&auto=format&fit=crop&q=80',
  'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=300&auto=format&fit=crop&q=80',
  'https://images.unsplash.com/photo-1535713875002-d1d0cf377fde?w=300&auto=format&fit=crop&q=80',
];

interface ProfilePageProps {
  currentUser: User;
  onUpdateUser?: (updatedUser: User) => void;
}

export const ProfilePage: React.FC<ProfilePageProps> = ({ currentUser, onUpdateUser }) => {
  const certs = getCertificates().filter(c => c.userId === currentUser.id);
  const [enrolledFace, setEnrolledFace] = useState<FaceFeatures | null>(null);
  const [avatarUrl, setAvatarUrl] = useState<string>(currentUser.avatar); // State lưu trạng thái "avatarUrl" hiển thị và cập nhật trên giao diện

  // Zoom Lightbox State (Xem ảnh phóng to)
  const [lightboxUrl, setLightboxUrl] = useState<string | null>(null); // State lưu trạng thái "lightboxUrl" hiển thị và cập nhật trên giao diện

  // Circular Avatar Cropper State (Cắt ảnh vừa tròn khung hình)
  const [croppingImage, setCroppingImage] = useState<string | null>(null); // State lưu trạng thái "croppingImage" hiển thị và cập nhật trên giao diện

  // Face Enrollment Camera Modal State (Chỉ phục vụ Face ID hệ thống)
  const [isFaceModalOpen, setIsFaceModalOpen] = useState(false); // State lưu trạng thái "isFaceModalOpen" hiển thị và cập nhật trên giao diện
  const [cameraReady, setCameraReady] = useState(false); // State lưu trạng thái "cameraReady" hiển thị và cập nhật trên giao diện
  const [cameraError, setCameraError] = useState(false); // State lưu trạng thái "cameraError" hiển thị và cập nhật trên giao diện
  const [cameraErrorMessage, setCameraErrorMessage] = useState(''); // State lưu trạng thái "cameraErrorMessage" hiển thị và cập nhật trên giao diện
  const [toast, setToast] = useState<{ message: string; type: 'success' | 'info' | 'error' } | null>(null); // State lưu trạng thái "toast" hiển thị và cập nhật trên giao diện
  const [capturedPreview, setCapturedPreview] = useState<string | null>(null); // State lưu trạng thái "capturedPreview" hiển thị và cập nhật trên giao diện

  // Profile Avatar Modal State (Đổi ảnh hồ sơ theo ý thích)
  const [isAvatarModalOpen, setIsAvatarModalOpen] = useState(false); // State lưu trạng thái "isAvatarModalOpen" hiển thị và cập nhật trên giao diện
  const [isAvatarMenuOpen, setIsAvatarMenuOpen] = useState(false); // State lưu trạng thái "isAvatarMenuOpen" hiển thị và cập nhật trên giao diện
  const [customAvatarUrl, setCustomAvatarUrl] = useState(''); // State lưu trạng thái "customAvatarUrl" hiển thị và cập nhật trên giao diện
  const [avatarPreview, setAvatarPreview] = useState(currentUser.avatar); // State lưu trạng thái "avatarPreview" hiển thị và cập nhật trên giao diện
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const avatarMenuRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const handleClickOutside = (e: MouseEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleClickOutside
      if (avatarMenuRef.current && !avatarMenuRef.current.contains(e.target as Node)) {
        setIsAvatarMenuOpen(false);
      }
    };
    if (isAvatarMenuOpen) {
      document.addEventListener('mousedown', handleClickOutside);
    }
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, [isAvatarMenuOpen]);

  const videoRef = useRef<HTMLVideoElement | null>(null);
  const mediaStreamRef = useRef<MediaStream | null>(null);

  // Change Password State
  const [currentPassword, setCurrentPassword] = useState(''); // State lưu trạng thái "currentPassword" hiển thị và cập nhật trên giao diện
  const [newPassword, setNewPassword] = useState(''); // State lưu trạng thái "newPassword" hiển thị và cập nhật trên giao diện
  const [confirmPassword, setConfirmPassword] = useState(''); // State lưu trạng thái "confirmPassword" hiển thị và cập nhật trên giao diện
  const [passLoading, setPassLoading] = useState(false); // State lưu trạng thái "passLoading" hiển thị và cập nhật trên giao diện
  const [passErrorMsg, setPassErrorMsg] = useState(''); // State lưu trạng thái "passErrorMsg" hiển thị và cập nhật trên giao diện
  const [passSuccessMsg, setPassSuccessMsg] = useState(''); // State lưu trạng thái "passSuccessMsg" hiển thị và cập nhật trên giao diện

  // Mandatory Company Payroll Bank Account (MB Bank)
  const MANDATORY_BANK_NAME = 'MB Bank';
  const [bankAccountNo, setBankAccountNo] = useState<string>(currentUser.bankAccountNo || ''); // State lưu trạng thái "bankAccountNo" hiển thị và cập nhật trên giao diện
  const [bankAccountName, setBankAccountName] = useState<string>( // State lưu trạng thái "bankAccountName" hiển thị và cập nhật trên giao diện
    currentUser.bankAccountName || currentUser.name.toUpperCase()
  );
  const [bankSaving, setBankSaving] = useState(false); // State lưu trạng thái "bankSaving" hiển thị và cập nhật trên giao diện
  const [bankError, setBankError] = useState(''); // State lưu trạng thái "bankError" hiển thị và cập nhật trên giao diện
  const [bankSuccess, setBankSuccess] = useState(''); // State lưu trạng thái "bankSuccess" hiển thị và cập nhật trên giao diện
  const [savedBankAccountNo, setSavedBankAccountNo] = useState<string>(currentUser.bankAccountNo || ''); // State lưu trạng thái "savedBankAccountNo" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    setBankAccountNo(currentUser.bankAccountNo || '');
    setSavedBankAccountNo(currentUser.bankAccountNo || '');
    setBankAccountName(currentUser.bankAccountName || currentUser.name.toUpperCase());
  }, [currentUser.id, currentUser.bankAccountNo, currentUser.bankAccountName, currentUser.name]);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    let active = true;
    fetchEmployees().then(list => {
      if (!active) return;
      const clean = (v?: string) => String(v || '').replace('usr-', '').trim();
      const me = list.find(u => clean(u.id) === clean(currentUser.id) || (u.phone && u.phone === currentUser.phone));
      if (me && me.bankAccountNo !== undefined) {
        setBankAccountNo(me.bankAccountNo || '');
        setSavedBankAccountNo(me.bankAccountNo || '');
        if (me.bankAccountName) setBankAccountName(me.bankAccountName);
        if (me.bankAccountNo !== currentUser.bankAccountNo && onUpdateUser) {
          onUpdateUser({
            ...currentUser,
            bankName: me.bankName || MANDATORY_BANK_NAME,
            bankAccountNo: me.bankAccountNo || '',
            bankAccountName: me.bankAccountName || currentUser.name.toUpperCase(),
          });
        }
      }
    }).catch(() => {});
    return () => { active = false; };
  }, [currentUser.id]);

  const handleSaveBankAccount = async (e: React.FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleSaveBankAccount
    e.preventDefault();
    setBankError('');
    setBankSuccess('');
    const cleanedNo = bankAccountNo.replace(/\s+/g, '').trim();
    if (!cleanedNo) {
      setBankError('Vui lòng nhập Số tài khoản MB Bank để Kế toán chuyển lương.');
      return;
    }
    if (!/^\d{6,20}$/.test(cleanedNo)) {
      setBankError('Số tài khoản MB Bank không hợp lệ (chỉ gồm 6–20 chữ số).');
      return;
    }
    const holderName = (bankAccountName.trim() || currentUser.name).toUpperCase();
    setBankSaving(true);
    try {
      const updated = await updateEmployee(currentUser.id, {
        ...currentUser,
        bankName: MANDATORY_BANK_NAME,
        bankAccountNo: cleanedNo,
        bankAccountName: holderName,
      });
      const nextUser: User = {
        ...currentUser,
        ...(updated || {}),
        bankName: MANDATORY_BANK_NAME,
        bankAccountNo: cleanedNo,
        bankAccountName: holderName,
      };
      updateUser(currentUser.id, nextUser);
      if (onUpdateUser) onUpdateUser(nextUser);
      setBankAccountNo(cleanedNo);
      setSavedBankAccountNo(cleanedNo);
      setBankAccountName(holderName);
      setBankSuccess('Đã lưu tài khoản MB Bank nhận lương thành công! Kế toán có thể tất toán lương về tài khoản này.');
      showNotification('Cập nhật Số tài khoản MB Bank nhận lương thành công!', 'success');
    } catch (err: any) {
      setBankError(err?.message || 'Không thể lưu thông tin tài khoản ngân hàng lên máy chủ. Vui lòng đăng xuất và đăng nhập lại.');
    } finally {
      setBankSaving(false);
    }
  };

  const handleChangePassword = async (e: React.FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: handleChangePassword
    e.preventDefault();
    setPassErrorMsg('');
    setPassSuccessMsg('');

    if (!currentPassword.trim()) {
      setPassErrorMsg('Vui lòng nhập mật khẩu hiện tại (mặc định 8888).');
      return;
    }
    if (!newPassword.trim()) {
      setPassErrorMsg('Vui lòng nhập mật khẩu mới.');
      return;
    }
    if (newPassword.length < 4) {
      setPassErrorMsg('Mật khẩu mới phải có ít nhất 4 ký tự.');
      return;
    }
    if (newPassword !== confirmPassword) {
      setPassErrorMsg('Xác nhận mật khẩu mới không trùng khớp.');
      return;
    }

    setPassLoading(true);
    try {
      const res = await changePasswordApi(currentUser.id, currentPassword.trim(), newPassword.trim());
      if (res.success) {
        setPassSuccessMsg(res.message);
        setCurrentPassword('');
        setNewPassword('');
        setConfirmPassword('');
        showNotification(res.message, 'success');
      } else {
        setPassErrorMsg(res.message);
      }
    } catch (err) {
      setPassErrorMsg('Có lỗi xảy ra khi đổi mật khẩu.');
    } finally {
      setPassLoading(false);
    }
  };

  const showNotification = (message: string, type: 'success' | 'info' | 'error' = 'success') => { // Hàm xử lý sự kiện / nghiệp vụ: showNotification
    setToast({ message, type });
    setTimeout(() => setToast(null), 3500);
  };

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (currentUser?.id) {
      setEnrolledFace(getEnrolledFace(currentUser.id));
      setAvatarUrl(currentUser.avatar);
      setAvatarPreview(currentUser.avatar);
    }
  }, [currentUser.id, currentUser.avatar]);

  const [activeCameraName, setActiveCameraName] = useState<string>(''); // State lưu trạng thái "activeCameraName" hiển thị và cập nhật trên giao diện

  // Handle Camera initialization inside Profile modal
  const initCamera = async () => { // Hàm xử lý sự kiện / nghiệp vụ: initCamera
    setCameraError(false);
    setCameraReady(false);
    setCameraErrorMessage('');

    await new Promise(r => setTimeout(r, 120));
    const video = videoRef.current;
    if (!video) return;

    const res = await startWebcamStream(video);
    if (res.stream) {
      mediaStreamRef.current = res.stream;
      setActiveCameraName(res.activeCameraName || 'Camera thiết bị này');
      setCameraReady(true);
      setCameraError(false);
    } else {
      setCameraError(true);
      setCameraErrorMessage(res.error || 'Không thể kết nối camera.');
    }
  };

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (isFaceModalOpen) {
      setCapturedPreview(null);
      initCamera();
    } else {
      setCapturedPreview(null);
      if (mediaStreamRef.current) {
        mediaStreamRef.current.getTracks().forEach(t => t.stop());
        mediaStreamRef.current = null;
      }
      setCameraReady(false);
    }

    return () => {
      if (mediaStreamRef.current) {
        mediaStreamRef.current.getTracks().forEach(t => t.stop());
      }
    };
  }, [isFaceModalOpen]);

  const handleSaveAvatar = (newAvatar: string) => { // Hàm xử lý sự kiện / nghiệp vụ: handleSaveAvatar
    if (!newAvatar.trim()) return;
    setAvatarUrl(newAvatar);
    setAvatarPreview(newAvatar);
    const updated = updateUser(currentUser.id, { avatar: newAvatar });
    updateEmployee(currentUser.id, { avatar: newAvatar }).catch(console.warn);
    if (onUpdateUser) {
      onUpdateUser(updated || { ...currentUser, avatar: newAvatar });
    }
    setIsAvatarModalOpen(false);
    setIsAvatarMenuOpen(false);
    showNotification('Đã cập nhật ảnh hồ sơ thành công!', 'success');
  };

  const handleAvatarFileUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    if (file.size > 15 * 1024 * 1024) {
      alert('Vui lòng chọn file ảnh dưới 15MB!');
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        const rawDataUrl = reader.result;
        const img = new window.Image();
        img.onload = () => {
          const canvas = document.createElement('canvas');
          const size = 320;
          canvas.width = size;
          canvas.height = size;
          const ctx = canvas.getContext('2d');
          if (ctx) {
            const minSide = Math.min(img.width, img.height);
            const sx = (img.width - minSide) / 2;
            const sy = (img.height - minSide) / 2;
            ctx.drawImage(img, sx, sy, minSide, minSide, 0, 0, size, size);
            const compressedUrl = canvas.toDataURL('image/jpeg', 0.85);
            handleSaveAvatar(compressedUrl);
          } else {
            handleSaveAvatar(rawDataUrl);
          }
        };
        img.onerror = () => {
          handleSaveAvatar(rawDataUrl);
        };
        img.src = rawDataUrl;
      }
    };
    reader.readAsDataURL(file);
    e.target.value = '';
  };

  const handleCroppedAvatarSave = (croppedDataUrl: string) => { // Hàm xử lý sự kiện / nghiệp vụ: handleCroppedAvatarSave
    handleSaveAvatar(croppedDataUrl);
    setCroppingImage(null);
  };

  // Capture and save face to Face ID biometric system (Hiển thị ảnh vừa chụp lên modal)
  const handleCaptureAndSaveFace = async () => { // Hàm xử lý sự kiện / nghiệp vụ: handleCaptureAndSaveFace
    const video = videoRef.current;
    if (!video || !cameraReady) {
      alert('Camera chưa sẵn sàng!');
      return;
    }

    const face = await extractFaceFromVideo(video);
    if (!face) {
      alert('Chưa nhận diện được khuôn mặt thật. Hãy nhìn thẳng vào giữa vòng tròn, bỏ tay/vật che ra và thử lại!');
      return;
    }

    // 1. Lưu vector đặc trưng Face ID và hình ảnh sinh trắc học vào hệ thống
    saveEnrolledFace(currentUser.id, face);
    setEnrolledFace(face);

    // 2. Hiển thị ảnh vừa chụp lên modal để người dùng kiểm tra rõ ràng
    setCapturedPreview(face.capturedImage);
    showNotification(`Đã chụp và lưu thành công Face ID cho ${currentUser.name}!`, 'success');
  };

  // Remove face
  const handleRemoveFace = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleRemoveFace
    if (window.confirm('Bạn có chắc chắn muốn xóa dữ liệu Face ID này?')) {
      removeEnrolledFace(currentUser.id);
      setEnrolledFace(null);
      showNotification('Đã xóa dữ liệu Face ID.', 'info');
    }
  };

  return (
    <div className="space-y-6 max-w-5xl mx-auto">
      {/* Toast Alert */}
      {toast && (
        <div className={`fixed bottom-6 right-6 z-50 flex items-center gap-3 px-4 py-3 rounded-xl shadow-xl border text-sm font-medium transition-all ${
          toast.type === 'success' 
            ? 'bg-emerald-50 text-emerald-800 border-emerald-300' 
            : toast.type === 'error'
            ? 'bg-rose-50 text-rose-800 border-rose-300'
            : 'bg-amber-50 text-amber-800 border-amber-300'
        }`}>
          <CheckCircle2 className="w-5 h-5" />
          <span>{toast.message}</span>
        </div>
      )}

      {/* Page Title */}
      <div className="flex items-center justify-between border-b border-slate-200 pb-4">
        <div>
          <h2 className="text-xl font-bold text-slate-900">Xem Hồ Sơ Nhân Viên</h2>
          <p className="text-xs text-slate-500 mt-1">Thông tin tài khoản và hồ sơ nhân sự</p>
        </div>
      </div>

      {/* Main Profile Card */}
      <div className="bg-white border border-slate-200 rounded-3xl p-6 md:p-8 flex flex-col md:flex-row gap-8 items-start shadow-sm">
        {/* Avatar & Key Status */}
        <div className="flex flex-col items-center shrink-0 w-full md:w-auto">
          <div className="relative group" ref={avatarMenuRef}>
            {/* The Avatar Image */}
            <img
              src={avatarUrl}
              alt={currentUser.name}
              onClick={() => setLightboxUrl(avatarUrl)}
              className="w-32 h-32 rounded-3xl object-cover ring-4 ring-amber-500/20 shadow-lg cursor-pointer hover:ring-amber-500/40 transition"
              title="Nhấn để xem phóng to ảnh đại diện"
            />

            {/* Hover Quick Action Overlay (Desktop) */}
            <div className="absolute inset-0 bg-slate-950/60 rounded-3xl opacity-0 group-hover:opacity-100 transition duration-200 flex items-center justify-center gap-1.5 backdrop-blur-2xs pointer-events-none group-hover:pointer-events-auto">
              <button
                type="button"
                onClick={() => fileInputRef.current?.click()}
                className="p-2 bg-amber-500 hover:bg-amber-400 text-slate-950 rounded-xl transition cursor-pointer shadow-sm hover:scale-110 active:scale-95"
                title="Đổi ảnh mới (Cắt tròn ngay)"
              >
                <Camera className="w-4 h-4 text-slate-950" />
              </button>
              <button
                type="button"
                onClick={() => setCroppingImage(avatarUrl)}
                className="p-2 bg-white/20 hover:bg-white/40 text-white rounded-xl backdrop-blur-sm transition cursor-pointer hover:scale-110 active:scale-95"
                title="Căn chỉnh / Cắt lại góc ảnh này"
              >
                <Crop className="w-4 h-4 text-white" />
              </button>
              <button
                type="button"
                onClick={() => setLightboxUrl(avatarUrl)}
                className="p-2 bg-white/20 hover:bg-white/40 text-white rounded-xl backdrop-blur-sm transition cursor-pointer hover:scale-110 active:scale-95"
                title="Xem ảnh phóng to"
              >
                <Maximize2 className="w-4 h-4 text-white" />
              </button>
              <button
                type="button"
                onClick={() => setIsAvatarModalOpen(true)}
                className="p-2 bg-white/20 hover:bg-white/40 text-white rounded-xl backdrop-blur-sm transition cursor-pointer hover:scale-110 active:scale-95"
                title="Mẫu avatar có sẵn & URL"
              >
                <Image className="w-4 h-4 text-white" />
              </button>
            </div>

            <button
              type="button"
              onClick={() => fileInputRef.current?.click()}
              className="absolute -bottom-1 -right-1 p-2 bg-amber-500 hover:bg-amber-400 text-slate-950 rounded-2xl shadow-md border-2 border-white cursor-pointer transition transform hover:scale-110 active:scale-95 z-10"
              title="Tải ảnh đại diện mới từ thiết bị"
            >
              <Camera className="w-3.5 h-3.5 text-slate-950" />
            </button>

            {/* Status Indicator Dot */}
            <span className="absolute top-2 right-2 w-3.5 h-3.5 bg-emerald-500 border-2 border-white rounded-full shadow-xs pointer-events-none"></span>

            {/* Mobile / Click Popover Menu */}
            {isAvatarMenuOpen && (
              <div className="absolute top-full right-0 mt-2 w-48 bg-white border border-slate-200 rounded-2xl shadow-xl p-1.5 z-30 animate-in fade-in zoom-in-95 duration-150 space-y-0.5">
                <button
                  type="button"
                  onClick={() => {
                    setIsAvatarMenuOpen(false);
                    fileInputRef.current?.click();
                  }}
                  className="w-full flex items-center gap-2.5 px-3 py-2 text-xs font-bold text-slate-800 hover:bg-amber-50 hover:text-amber-900 rounded-xl transition text-left cursor-pointer"
                >
                  <Camera className="w-4 h-4 text-amber-600" />
                  <span>Đổi ảnh mới (Cắt ngay)</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setIsAvatarMenuOpen(false);
                    setCroppingImage(avatarUrl);
                  }}
                  className="w-full flex items-center gap-2.5 px-3 py-2 text-xs font-bold text-slate-800 hover:bg-indigo-50 hover:text-indigo-900 rounded-xl transition text-left cursor-pointer"
                >
                  <Crop className="w-4 h-4 text-indigo-600" />
                  <span>Cắt lại góc ảnh này</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setIsAvatarMenuOpen(false);
                    setLightboxUrl(avatarUrl);
                  }}
                  className="w-full flex items-center gap-2.5 px-3 py-2 text-xs font-bold text-slate-800 hover:bg-slate-100 rounded-xl transition text-left cursor-pointer"
                >
                  <Maximize2 className="w-4 h-4 text-slate-500" />
                  <span>Xem ảnh phóng to</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setIsAvatarMenuOpen(false);
                    setIsAvatarModalOpen(true);
                  }}
                  className="w-full flex items-center gap-2.5 px-3 py-2 text-xs font-bold text-slate-800 hover:bg-slate-100 rounded-xl transition text-left cursor-pointer"
                >
                  <Image className="w-4 h-4 text-slate-500" />
                  <span>Mẫu có sẵn & Link ảnh</span>
                </button>
              </div>
            )}
          </div>

          {/* Hidden File Input for Direct Avatar Upload & Immediate Crop */}
          <input
            type="file"
            ref={fileInputRef}
            accept="image/*"
            onChange={handleAvatarFileUpload}
            className="hidden"
          />

          <h3 className="font-black text-lg text-slate-900 mt-3">{currentUser.name}</h3>
          <span className="text-xs font-mono text-amber-700 font-bold">{currentUser.staffCode}</span>
          <span className="mt-2 text-[11px] px-3 py-1 rounded-full bg-purple-50 text-purple-700 border border-purple-200 font-bold">
            {currentUser.role === 'manager' ? 'Quản lý Đào tạo & HR' : 'Nhân viên Phục vụ Rạp'}
          </span>
        </div>

        {/* Detailed Fields */}
        <div className="flex-1 w-full space-y-6">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl">
              <div className="text-[10px] uppercase font-bold text-slate-500 flex items-center gap-1.5 mb-1">
                <Shield className="w-3.5 h-3.5 text-amber-600" />
                <span>Bộ Phận Trực Thuộc</span>
              </div>
              <div className="text-xs font-bold text-slate-900">{currentUser.department}</div>
            </div>

            <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl">
              <div className="text-[10px] uppercase font-bold text-slate-500 flex items-center gap-1.5 mb-1">
                <Mail className="w-3.5 h-3.5 text-cyan-600" />
                <span>Email Công Việc</span>
              </div>
              <div className="text-xs font-bold text-slate-900">{currentUser.email}</div>
            </div>

            <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl">
              <div className="text-[10px] uppercase font-bold text-slate-500 flex items-center gap-1.5 mb-1">
                <Phone className="w-3.5 h-3.5 text-emerald-600" />
                <span>Số Điện Thoại</span>
              </div>
              <div className="text-xs font-bold text-slate-900">{currentUser.phone}</div>
            </div>

            <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl">
              <div className="text-[10px] uppercase font-bold text-slate-500 flex items-center gap-1.5 mb-1">
                <Calendar className="w-3.5 h-3.5 text-purple-600" />
                <span>Ngày Gia Nhập Rạp</span>
              </div>
              <div className="text-xs font-bold text-slate-900">{currentUser.joinDate}</div>
            </div>
          </div>

          {/* Performance & Achievements */}
          <div className="p-4 bg-amber-50/60 border border-amber-200 rounded-2xl space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                <Star className="w-4 h-4 text-amber-500 fill-amber-500" />
                <span>Đánh Giá Hiệu Suất (KPI Performance):</span>
              </span>
              <span className="text-sm font-black text-amber-700">{currentUser.performanceScore || 90}/100</span>
            </div>

            {/* Progress bar */}
            <div className="w-full h-2.5 bg-slate-200 rounded-full overflow-hidden">
              <div
                className="h-full bg-gradient-to-r from-amber-500 via-purple-500 to-emerald-500 rounded-full transition-all duration-500"
                style={{ width: `${currentUser.performanceScore || 90}%` }}
              ></div>
            </div>
          </div>
        </div>
      </div>

      {/* FACE ID BIOMETRIC ENROLLMENT CARD (MỤC ĐĂNG KÝ GƯƠNG MẶT) */}
      <div className="bg-gradient-to-r from-purple-500/10 via-white to-amber-500/10 border border-purple-200 rounded-3xl p-6 md:p-8 shadow-sm">
        <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
          <div className="flex items-start gap-3.5">
            <div className="p-3 bg-purple-100 text-purple-700 rounded-2xl shrink-0">
              <Camera className="w-6 h-6" />
            </div>
            <div>
              <div className="flex items-center gap-2">
                <h3 className="font-bold text-base text-slate-900">
                  Dữ Liệu Sinh Trắc Học Face ID (Chấm Công Rạp)
                </h3>
                {enrolledFace ? (
                  <span className="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold text-[10px] border border-emerald-300">
                    ✓ Đã Kích Hoạt
                  </span>
                ) : (
                  <span className="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold text-[10px] border border-amber-300">
                    Chưa Kích Hoạt
                  </span>
                )}
              </div>
              <p className="text-xs text-slate-500 mt-1 max-w-xl">
                Dữ liệu khuôn mặt phục vụ nhận diện khi điểm danh ca làm việc.
              </p>
            </div>
          </div>

          {/* Action buttons */}
          <div className="flex items-center gap-2.5 shrink-0 w-full sm:w-auto">
            {currentUser.role === 'staff' ? (
              <div className="flex items-center gap-2 px-3.5 py-2 bg-slate-100 border border-slate-200 rounded-xl text-slate-600 text-xs font-semibold">
                <ShieldCheck className="w-4 h-4 text-purple-600 shrink-0" />
                <span>{enrolledFace ? 'Đã kích hoạt' : 'Chưa kích hoạt'}</span>
              </div>
            ) : !enrolledFace ? (
              <button
                onClick={() => setIsFaceModalOpen(true)}
                className="w-full sm:w-auto px-5 py-2.5 bg-purple-600 hover:bg-purple-700 active:bg-purple-800 text-white font-extrabold text-xs rounded-xl shadow-md flex items-center justify-center gap-2 transition cursor-pointer"
              >
                <Camera className="w-4 h-4 text-amber-300" />
                📸 Đăng Ký Gương Mặt
              </button>
            ) : (
              <div className="flex items-center gap-2 w-full sm:w-auto">
                <button
                  onClick={() => setIsFaceModalOpen(true)}
                  className="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow-xs transition cursor-pointer"
                >
                  Chụp Cập Nhật Lại
                </button>
                <button
                  onClick={handleRemoveFace}
                  className="p-2 text-rose-600 hover:bg-rose-50 border border-rose-200 rounded-xl transition cursor-pointer"
                  title="Xóa dữ liệu khuôn mặt này"
                >
                  <Trash2 className="w-4 h-4" />
                </button>
              </div>
            )}
          </div>
        </div>

        {/* Display enrolled face thumbnail if exists */}
        {enrolledFace && (
          <div className="mt-5 pt-4 border-t border-purple-100 flex items-center gap-4 bg-white/80 p-3.5 rounded-2xl border">
            <img
              src={enrolledFace.capturedImage}
              alt="Khuôn mặt đã đăng ký"
              className="w-14 h-14 rounded-2xl object-cover ring-2 ring-purple-500 shadow-md"
            />
            <div className="space-y-0.5 text-xs text-slate-600">
              <div className="font-bold text-slate-900">Khuôn mặt mẫu đã được lưu trong hệ thống</div>
              <div className="text-[11px] text-slate-500 font-mono">
                Dữ liệu sinh trắc học Face ID • Lưu ngày: {new Date(enrolledFace.timestamp).toLocaleDateString('vi-VN')}
              </div>
              <div className="text-[11px] text-emerald-700 font-semibold flex items-center gap-1">
                <CheckCircle2 className="w-3.5 h-3.5" />
                Đã kích hoạt Face ID trong hệ thống
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Earned Certificates Summary */}
      <div className="bg-white border border-slate-200 rounded-3xl p-6 shadow-sm">
        <div className="flex items-center justify-between mb-4">
          <h3 className="font-bold text-sm text-slate-900 flex items-center gap-2">
            <Award className="w-4 h-4 text-amber-600" />
            <span>Chứng Chỉ Đào Tạo Đã Đạt Được ({certs.length})</span>
          </h3>
        </div>

        {certs.length === 0 ? (
          <div className="text-center py-6 text-xs text-slate-500">
            Chưa có chứng chỉ nào trong hồ sơ.
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
            {certs.map(c => (
              <div 
                key={c.certificateCode || c.id} 
                className="p-4 bg-slate-50/80 hover:bg-slate-50 border border-slate-200 rounded-2xl flex items-center justify-between gap-3 transition-colors shadow-2xs"
              >
                <div className="flex-1 min-w-0 space-y-1">
                  <div className="text-xs font-bold text-slate-900 leading-snug line-clamp-2" title={c.courseTitle}>
                    {c.courseTitle}
                  </div>
                  <div className="text-[11px] text-slate-500 font-mono truncate">
                    Mã: <span className="font-semibold text-slate-700">{c.certificateCode}</span>
                  </div>
                  <div className="text-[11px] text-slate-500 flex items-center gap-1.5">
                    <Calendar className="w-3 h-3 text-amber-600 shrink-0" />
                    <span>Cấp ngày: <strong className="font-semibold text-slate-700">{formatDateDMY(c.issuedAt)}</strong></span>
                  </div>
                </div>

                <div className="shrink-0 self-center pl-2">
                  <div className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200/90 text-emerald-800 shadow-2xs whitespace-nowrap">
                    <span className="text-sm font-black text-emerald-700 leading-none">{c.score}</span>
                    <span className="text-[11px] font-bold text-emerald-600 leading-none">Điểm</span>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      {/* TÀI KHOẢN NGÂN HÀNG NHẬN LƯƠNG (BẮT BUỘC — MB BANK) */}
      <div className={`bg-white border rounded-3xl p-6 md:p-8 shadow-sm ${savedBankAccountNo ? 'border-slate-200' : 'border-amber-300 ring-2 ring-amber-100'}`}>
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-4 mb-5">
          <div className="flex items-center gap-3">
            <div className={`p-2.5 rounded-2xl ${savedBankAccountNo ? 'bg-indigo-50 text-indigo-700' : 'bg-amber-50 text-amber-700'}`}>
              <Landmark className="w-5 h-5" />
            </div>
            <div>
              <h3 className="font-bold text-base text-slate-900">Tài Khoản Ngân Hàng Nhận Lương (Bắt buộc)</h3>
              <p className="text-xs text-slate-500 mt-0.5">
                Quy định Aurora Cinema: toàn bộ nhân sự sử dụng tài khoản <strong className="text-indigo-700">MB Bank</strong> để Kế toán tất toán lương hàng tháng.
              </p>
            </div>
          </div>

          {savedBankAccountNo ? (
            <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 self-start sm:self-center whitespace-nowrap">
              <CheckCircle2 className="w-3.5 h-3.5" />
              Đã xác thực STK MB Bank
            </span>
          ) : (
            <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-amber-50 text-amber-800 border border-amber-300 self-start sm:self-center whitespace-nowrap">
              <AlertTriangle className="w-3.5 h-3.5" />
              Bắt buộc cập nhật để nhận lương
            </span>
          )}
        </div>

        <form onSubmit={handleSaveBankAccount} className="max-w-xl space-y-4">
          <div>
            <label className="block text-xs font-bold text-slate-700 mb-1 flex items-center justify-between">
              <span>Ngân Hàng Nhận Lương (Quy Định Công Ty) *</span>
              <span className="text-[10px] text-indigo-600 font-semibold">Cố định 1 ngân hàng chung</span>
            </label>
            <div className="flex items-center gap-2.5 px-3.5 py-2.5 bg-indigo-50/70 border border-indigo-200 rounded-xl text-xs font-bold text-indigo-900">
              <CreditCard className="w-4 h-4 text-indigo-600 shrink-0" />
              <span>MB Bank — Ngân hàng TMCP Quân Đội</span>
              <span className="ml-auto inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-md bg-indigo-100 text-indigo-700">
                <Lock className="w-3 h-3" /> Bắt buộc
              </span>
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-bold text-slate-700 mb-1">
                Số Tài Khoản MB Bank *
              </label>
              <input
                type="text"
                inputMode="numeric"
                required
                placeholder="VD: 0901234567 hoặc 6868686868"
                value={bankAccountNo}
                onChange={(e) => {
                  setBankAccountNo(e.target.value.replace(/[^\d\s]/g, ''));
                  setBankError('');
                  setBankSuccess('');
                }}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-mono font-bold text-slate-900 focus:outline-none focus:border-indigo-500 focus:bg-white transition"
              />
            </div>

            <div>
              <label className="block text-xs font-bold text-slate-700 mb-1">
                Tên Chủ Tài Khoản (In Hoa) *
              </label>
              <input
                type="text"
                required
                placeholder="VD: NGUYEN VAN A"
                value={bankAccountName}
                onChange={(e) => {
                  setBankAccountName(e.target.value.toUpperCase());
                  setBankError('');
                  setBankSuccess('');
                }}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold uppercase text-slate-900 focus:outline-none focus:border-indigo-500 focus:bg-white transition"
              />
            </div>
          </div>

          {bankError && (
            <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold flex items-center gap-2">
              <AlertTriangle className="w-4 h-4 shrink-0" />
              <span>{bankError}</span>
            </div>
          )}

          {bankSuccess && (
            <div className="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-semibold flex items-center gap-2">
              <CheckCircle2 className="w-4 h-4 shrink-0" />
              <span>{bankSuccess}</span>
            </div>
          )}

          <div className="flex items-center gap-3 pt-1">
            <button
              type="submit"
              disabled={bankSaving}
              className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white text-xs font-bold shadow-sm transition cursor-pointer"
            >
              <Check className="w-4 h-4" />
              {bankSaving ? 'Đang lưu...' : savedBankAccountNo ? 'Cập nhật STK MB Bank' : 'Lưu tài khoản nhận lương'}
            </button>
            <span className="text-[11px] text-slate-500">
              Kế toán TMS sẽ đối chiếu STK này trước khi chi trả lương.
            </span>
          </div>
        </form>
      </div>

      {/* BẢO MẬT & ĐỔI MẬT KHẨU TÀI KHOẢN NỘI BỘ */}
      <div className="bg-white border border-slate-200 rounded-3xl p-6 md:p-8 shadow-sm">
        <div className="flex items-center justify-between border-b border-slate-100 pb-4 mb-5">
          <div className="flex items-center gap-3">
            <div className="p-2.5 bg-amber-500/10 text-amber-700 rounded-2xl">
              <Lock className="w-5 h-5 text-amber-600" />
            </div>
            <div>
              <h3 className="font-bold text-base text-slate-900">Bảo Mật & Đổi Mật Khẩu</h3>
              <p className="text-xs text-slate-500 mt-0.5">
                Mật khẩu ban đầu mặc định là <strong className="text-amber-700 font-mono">8888</strong>. Bạn có thể thay đổi mật khẩu mới tại đây.
              </p>
            </div>
          </div>
        </div>

        <form onSubmit={handleChangePassword} className="max-w-xl space-y-4">
          <div>
            <label className="block text-xs font-bold text-slate-700 mb-1 flex items-center justify-between">
              <span>Mật Khẩu Hiện Tại *</span>
              <span className="text-[10px] text-amber-600 font-semibold">Mặc định: 8888</span>
            </label>
            <input
              type="password"
              required
              placeholder="Nhập mật khẩu hiện tại (mặc định 8888)"
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-indigo-500 focus:bg-white transition"
            />
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-bold text-slate-700 mb-1">
                Mật Khẩu Mới *
              </label>
              <input
                type="password"
                required
                placeholder="Tối thiểu 4 ký tự"
                value={newPassword}
                onChange={(e) => setNewPassword(e.target.value)}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-indigo-500 focus:bg-white transition"
              />
            </div>

            <div>
              <label className="block text-xs font-bold text-slate-700 mb-1">
                Xác Nhận Mật Khẩu Mới *
              </label>
              <input
                type="password"
                required
                placeholder="Nhập lại mật khẩu mới"
                value={confirmPassword}
                onChange={(e) => setConfirmPassword(e.target.value)}
                className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-indigo-500 focus:bg-white transition"
              />
            </div>
          </div>

          {passErrorMsg && (
            <div className="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-700 font-semibold flex items-center gap-2">
              <AlertTriangle className="w-4 h-4 text-red-500 shrink-0" />
              <span>{passErrorMsg}</span>
            </div>
          )}

          {passSuccessMsg && (
            <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-xl text-xs text-emerald-800 font-bold flex items-center gap-2">
              <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
              <span>{passSuccessMsg}</span>
            </div>
          )}

          <div className="pt-1">
            <button
              type="submit"
              disabled={passLoading}
              className="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 active:bg-indigo-800 disabled:opacity-50 text-white font-extrabold text-xs rounded-xl shadow-md transition cursor-pointer flex items-center gap-2"
            >
              <Key className="w-4 h-4" />
              <span>{passLoading ? 'Đang cập nhật...' : 'Cập Nhật Mật Khẩu Mới'}</span>
            </button>
          </div>
        </form>
      </div>

      {/* MODAL MỞ CAMERA ĐĂNG KÝ GƯƠNG MẶT FACE ID TRỰC TIẾP */}
      {isFaceModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-sm p-4">
          <div className="bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-slate-200 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
              <div className="flex items-center gap-2.5">
                <div className="p-2 bg-purple-100 text-purple-800 rounded-xl">
                  <Camera className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="font-bold text-slate-900 text-base">Đăng Ký Gương Mặt Face ID</h3>
                  <p className="text-xs text-slate-500">Nhân viên: <strong className="text-slate-900">{currentUser.name}</strong></p>
                </div>
              </div>
              <button
                onClick={() => setIsFaceModalOpen(false)}
                className="p-1.5 text-slate-400 hover:text-slate-600 rounded-lg hover:bg-slate-100 transition"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Camera Indicator */}
            <div className="flex items-center gap-2 text-xs font-semibold text-slate-600 mb-2 px-1">
              <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
              <span>Camera đang dùng: <strong className="text-purple-700">{activeCameraName || 'Camera tích hợp của thiết bị này'}</strong></span>
            </div>

            {/* Camera Viewport or Captured Photo Preview */}
            {capturedPreview ? (
              <div className="relative bg-slate-950 rounded-2xl overflow-hidden p-6 flex flex-col items-center justify-center border-2 border-emerald-500 shadow-xl animate-in fade-in zoom-in-95 duration-200">
                <div className="relative mb-3">
                  <img
                    src={capturedPreview}
                    alt="Ảnh Face ID vừa chụp"
                    className="w-36 h-44 rounded-[40%] object-cover ring-4 ring-emerald-400 shadow-[0_0_30px_rgba(52,211,153,0.7)]"
                  />
                  <div className="absolute -bottom-2 -right-2 bg-emerald-500 text-white p-1.5 rounded-full shadow-lg ring-2 ring-white">
                    <CheckCircle2 className="w-5 h-5" />
                  </div>
                </div>

                <div className="text-center">
                  <div className="text-emerald-400 font-extrabold text-sm flex items-center justify-center gap-1.5">
                    <Sparkles className="w-4 h-4 text-amber-300" />
                    Đã Chụp & Lưu Face ID Thành Công!
                  </div>
                  <p className="text-slate-300 text-xs mt-1">
                    Khuôn mặt của <strong className="text-white">{currentUser.name}</strong> đã được đồng bộ vào hệ thống điểm danh rạp.
                  </p>
                </div>
              </div>
            ) : (
              <div className="relative bg-slate-950 rounded-2xl overflow-hidden h-64 flex items-center justify-center border-2 border-slate-800 shadow-inner">
                <video
                  ref={videoRef}
                  autoPlay
                  playsInline
                  muted
                  className="w-full h-full object-cover transform -scale-x-100 block"
                />

                {/* Error if camera blocked */}
                {cameraError && (
                  <div className="absolute inset-0 bg-slate-950/95 flex flex-col items-center justify-center p-4 text-center z-20">
                    <AlertTriangle className="w-10 h-10 text-amber-500 mb-2" />
                    <span className="text-xs text-rose-300 font-semibold mb-2 leading-relaxed max-w-sm">
                      {cameraErrorMessage || 'Không thể truy cập camera!'}
                    </span>
                    <button
                      type="button"
                      onClick={initCamera}
                      className="px-4 py-2 bg-cyan-600 hover:bg-cyan-700 text-white font-bold text-xs rounded-xl shadow-sm transition flex items-center gap-1.5 cursor-pointer"
                    >
                      <RefreshCw className="w-3.5 h-3.5" />
                      Thử Lại Kết Nối Camera
                    </button>
                  </div>
                )}

                {/* Neon oval frame */}
                {!cameraError && (
                  <div className="absolute inset-0 pointer-events-none flex items-center justify-center z-10">
                    <div className="w-44 h-52 rounded-[45%] border-2 border-purple-400 shadow-[0_0_25px_rgba(168,85,247,0.8)]" />
                  </div>
                )}

                {/* Instruction tag */}
                {!cameraError && (
                  <div className="absolute bottom-2.5 px-3 py-1 bg-slate-900/85 backdrop-blur-md rounded-full text-[11px] font-semibold text-white border border-slate-700/80 z-20">
                    Nhìn thẳng chính diện vào khung hình
                  </div>
                )}
              </div>
            )}

            {/* Modal Actions */}
            <div className="flex items-center justify-between gap-3 pt-4 border-t border-slate-100 mt-4">
              {capturedPreview ? (
                <>
                  <button
                    type="button"
                    onClick={() => {
                      setCapturedPreview(null);
                      initCamera();
                    }}
                    className="px-4 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs rounded-xl transition flex items-center gap-1.5 cursor-pointer"
                  >
                    <RefreshCw className="w-4 h-4 text-purple-600" />
                    Chụp Lại Ảnh Khác
                  </button>

                  <button
                    type="button"
                    onClick={() => {
                      setIsFaceModalOpen(false);
                      setCapturedPreview(null);
                    }}
                    className="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-extrabold text-xs rounded-xl shadow-md flex items-center gap-2 transition cursor-pointer"
                  >
                    <Check className="w-4 h-4" />
                    Hoàn Tất & Đóng
                  </button>
                </>
              ) : (
                <>
                  <button
                    type="button"
                    onClick={() => setIsFaceModalOpen(false)}
                    className="px-4 py-2.5 border border-slate-200 text-slate-600 hover:bg-slate-100 text-xs font-semibold rounded-xl transition cursor-pointer"
                  >
                    Hủy Bỏ
                  </button>

                  <button
                    type="button"
                    onClick={handleCaptureAndSaveFace}
                    className="px-6 py-2.5 bg-purple-600 hover:bg-purple-700 active:bg-purple-800 text-white font-extrabold text-xs rounded-xl shadow-md flex items-center gap-2 transition cursor-pointer"
                  >
                    <Camera className="w-4 h-4 text-amber-300" />
                    Chụp & Lưu Gương Mặt
                  </button>
                </>
              )}
            </div>
          </div>
        </div>
      )}

      {/* MODAL: ĐỔI ẢNH ĐẠI DIỆN HỒ SƠ TỰ DO (ĐỘC LẬP VỚI FACE ID) */}
      {isAvatarModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-sm p-4">
          <div className="bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-slate-200 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
              <div className="flex items-center gap-2.5">
                <div className="p-2 bg-amber-100 text-amber-800 rounded-xl">
                  <Camera className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="font-bold text-slate-900 text-base">Đổi Ảnh Đại Diện Hồ Sơ</h3>
                </div>
              </div>
              <button
                onClick={() => setIsAvatarModalOpen(false)}
                className="p-1.5 text-slate-400 hover:text-slate-600 rounded-lg hover:bg-slate-100 transition"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Current / Preview Avatar */}
            <div className="flex flex-col items-center justify-center mb-6">
              <div 
                className="relative group cursor-pointer"
                onClick={() => setLightboxUrl(avatarPreview || avatarUrl)}
                title="Bấm để xem ảnh phóng to"
              >
                <img
                  src={avatarPreview || avatarUrl}
                  alt="Preview avatar"
                  className="w-28 h-28 rounded-3xl object-cover ring-4 ring-amber-500/20 shadow-md group-hover:ring-amber-500/50 transition"
                />
                <div className="absolute inset-0 bg-slate-950/45 rounded-3xl opacity-0 group-hover:opacity-100 transition flex items-center justify-center text-white backdrop-blur-2xs gap-2 text-xs font-bold">
                  <button
                    type="button"
                    onClick={(e) => {
                      e.stopPropagation();
                      setCroppingImage(avatarPreview || avatarUrl);
                    }}
                    className="p-2 bg-amber-500 hover:bg-amber-600 text-slate-950 rounded-xl transition cursor-pointer shadow-sm"
                    title="Cắt góc ảnh này"
                  >
                    <Crop className="w-4 h-4 text-slate-950" />
                  </button>
                  <button
                    type="button"
                    onClick={(e) => {
                      e.stopPropagation();
                      setLightboxUrl(avatarPreview || avatarUrl);
                    }}
                    className="p-2 bg-white/20 hover:bg-white/40 text-white rounded-xl transition cursor-pointer backdrop-blur-sm"
                    title="Phóng to"
                  >
                    <Maximize2 className="w-4 h-4 text-white" />
                  </button>
                </div>
              </div>
              <span className="text-[11px] text-slate-500 mt-2 font-medium">Ảnh đại diện đang áp dụng</span>
              <div className="flex items-center gap-2 mt-2">
                <button
                  type="button"
                  onClick={() => setCroppingImage(avatarPreview || avatarUrl)}
                  className="text-[11px] font-bold text-amber-900 hover:text-amber-950 flex items-center gap-1.5 cursor-pointer bg-amber-100 hover:bg-amber-200 px-3 py-1.5 rounded-xl border border-amber-300 shadow-2xs transition"
                  title="Cắt và căn chỉnh góc ảnh này làm avatar"
                >
                  <Crop className="w-3.5 h-3.5 text-amber-700" />
                  <span>Cắt lại góc ảnh này</span>
                </button>
                <button
                  type="button"
                  onClick={() => setLightboxUrl(avatarPreview || avatarUrl)}
                  className="text-[11px] font-bold text-slate-700 hover:text-slate-900 flex items-center gap-1.5 cursor-pointer bg-slate-100 hover:bg-slate-200 px-3 py-1.5 rounded-xl border border-slate-200 shadow-2xs transition"
                >
                  <Maximize2 className="w-3.5 h-3.5 text-slate-500" />
                  <span>Xem phóng to</span>
                </button>
              </div>
            </div>

            {/* Upload Options */}
            <div className="space-y-4">
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                  <span>1. Tải ảnh từ máy tính / điện thoại</span>
                  <span className="text-[10px] text-amber-600 font-semibold">Cắt tròn khung hình ngay lúc tải</span>
                </label>
                <button
                  type="button"
                  onClick={() => fileInputRef.current?.click()}
                  className="w-full py-2.5 px-4 bg-slate-100 hover:bg-slate-200 border border-slate-300 rounded-xl text-xs font-bold text-slate-700 flex items-center justify-center gap-2 transition cursor-pointer shadow-2xs"
                >
                  <Upload className="w-4 h-4 text-amber-600" />
                  <span>Chọn File Ảnh Từ Thiết Bị (JPG, PNG)</span>
                </button>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1.5">
                  2. Hoặc dán đường dẫn ảnh trực tuyến (Image URL)
                </label>
                <div className="flex gap-2">
                  <input
                    type="url"
                    placeholder="https://example.com/avatar.jpg"
                    value={customAvatarUrl}
                    onChange={(e) => {
                      setCustomAvatarUrl(e.target.value);
                      if (e.target.value.startsWith('http')) {
                        setAvatarPreview(e.target.value);
                      }
                    }}
                    className="flex-1 px-3.5 py-2 border border-slate-300 rounded-xl text-xs text-slate-900 focus:outline-none focus:border-amber-500"
                  />
                  <button
                    type="button"
                    onClick={() => {
                      if (customAvatarUrl.trim()) {
                        setCroppingImage(customAvatarUrl.trim());
                        setIsAvatarModalOpen(false);
                      }
                    }}
                    disabled={!customAvatarUrl.trim()}
                    className="px-4 py-2 bg-amber-500 hover:bg-amber-600 disabled:opacity-50 text-slate-950 font-bold text-xs rounded-xl transition cursor-pointer flex items-center gap-1.5"
                    title="Cắt căn chỉnh ảnh này cho vừa tròn"
                  >
                    <Crop className="w-3.5 h-3.5 text-slate-950" />
                    <span>Cắt & Áp Dụng</span>
                  </button>
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1.5">
                  3. Hoặc chọn nhanh từ bộ sưu tập ảnh đại diện
                </label>
                <div className="grid grid-cols-3 sm:grid-cols-6 gap-2">
                  {PRESET_AVATARS.map((preset, idx) => (
                    <button
                      key={idx}
                      type="button"
                      onClick={() => {
                        setCroppingImage(preset);
                        setIsAvatarModalOpen(false);
                      }}
                      className="group relative rounded-xl overflow-hidden aspect-square border-2 border-transparent hover:border-amber-500 transition cursor-pointer"
                      title="Chọn và cắt ảnh này làm avatar"
                    >
                      <img src={preset} alt={`Preset ${idx}`} className="w-full h-full object-cover" />
                    </button>
                  ))}
                </div>
              </div>
            </div>

            {/* Modal Actions */}
            <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100 mt-6">
              <button
                type="button"
                onClick={() => setIsAvatarModalOpen(false)}
                className="px-4 py-2 text-slate-600 hover:bg-slate-100 text-xs font-semibold rounded-xl transition cursor-pointer"
              >
                Đóng
              </button>
            </div>
          </div>
        </div>
      )}

      {/* MODAL CẮT CHỈNH SỬA ẢNH TRÒN KHUNG HÌNH (AVATAR CROPPER) */}
      <AvatarCropperModal
        isOpen={!!croppingImage}
        imageSrc={croppingImage || ''}
        onClose={() => setCroppingImage(null)}
        onCropComplete={handleCroppedAvatarSave}
      />

      {/* MODAL XEM ẢNH DƯỚI DẠNG PHÓNG TO (LIGHTBOX) */}
      <ImageLightboxModal
        isOpen={!!lightboxUrl}
        imageUrl={lightboxUrl || ''}
        title={`Ảnh Đại Diện - ${currentUser.name}`}
        onClose={() => setLightboxUrl(null)}
      />
    </div>
  );
};
