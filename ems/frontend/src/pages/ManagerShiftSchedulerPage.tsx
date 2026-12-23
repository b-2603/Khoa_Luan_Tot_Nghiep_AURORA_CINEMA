/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/pages/ManagerShiftSchedulerPage.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: users
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useState, useEffect, useRef } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { User, WorkSchedule, ShiftRegistration, Shift } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import {
  getUsers, getWorkSchedules, saveWorkSchedules, getShiftRegistrations,
  saveShiftRegistrations, updateShiftRegistrationStatus, syncApprovedRegistrationsToSchedules,
  mergeWorkSchedules, saveSingleWorkSchedule, removeSingleWorkSchedule,
  approveShiftRegistrationsForDate, getShiftReminders, sendShiftReminders, ShiftReminder
} from '../services/storage';
import {
  fetchWorkSchedules, fetchShiftRegistrations, fetchShifts, fetchEmployees,
  approveShiftRegistration, rejectShiftRegistration, approveAllShiftRegistrations,
  assignWorkSchedule, deleteWorkScheduleApi, publishWorkSchedules,
  fetchPlannerGateApi, setPlannerGateApi
} from '../services/apiClient';
import {
  Sparkles, RefreshCw, CheckCircle2, MapPin,
  Check, AlertCircle, XCircle, Inbox, LayoutGrid, CheckCheck,
  X, Edit3, Trash2, Save, Bell, Lock,
  Unlock, Zap, BarChart3,
  ClipboardList, ShieldCheck, UserPlus
} from 'lucide-react';
import { getWeekDaysByOffset, getTodayDateString } from '../utils/dateUtils'; // Nạp module/thành phần từ ../utils/dateUtils
import { MonthlyPlannerPanel } from '../components/MonthlyPlannerPanel'; // Nạp module/thành phần từ ../components/MonthlyPlannerPanel

const LOCATIONS = [
  'Cụm Rạp 1 - Quầy Vé Box Office',
  'Cụm Rạp 1 - Quầy Bắp Nước Concession',
  'Phòng Máy Chiếu & Kỹ Thuật IMAX',
  'Sảnh Chính & Kiểm Soát Vé',
];

const FIXED_SHIFTS = [
  {
    shiftId: 'shift-1',
    shiftName: 'Ca Sáng (08:00–16:00)',
    shortName: 'Ca Sáng',
    neededWeekday: 5,
    neededWeekend: 7,
  },
  {
    shiftId: 'shift-2',
    shiftName: 'Ca Chiều (15:30–23:00)',
    shortName: 'Ca Chiều',
    neededWeekday: 7,
    neededWeekend: 9,
  },
  {
    shiftId: 'shift-3',
    shiftName: 'Ca Đêm (22:00–02:00)',
    shortName: 'Ca Đêm',
    neededWeekday: 3,
    neededWeekend: 4,
  },
];

const MIN_SHIFTS_PER_WEEK = 4;
const MAX_SHIFTS_PER_WEEK = 6;

const matchUserId = (a?: string | number, b?: string | number) =>
  a && b ? String(a).replace('usr-', '').trim() === String(b).replace('usr-', '').trim() : false;

const matchShiftId = (a?: string | number, b?: string | number) =>
  a && b ? String(a).replace('shift-', '').trim() === String(b).replace('shift-', '').trim() : false;

function getDefaultLocationForStaff(staff?: User, offset = 0): string { // Hàm xử lý nghiệp vụ: getDefaultLocationForStaff
  const dept = (staff?.department || '').toLowerCase();
  if (dept.includes('bắp') || dept.includes('concession') || dept.includes('nước')) {
    return offset % 2 === 0 ? 'Cụm Rạp 1 - Quầy Bắp Nước Concession' : 'Sảnh Chính & Kiểm Soát Vé';
  }
  if (dept.includes('kỹ thuật') || dept.includes('usher') || dept.includes('soát')) {
    return offset % 2 === 0 ? 'Phòng Máy Chiếu & Kỹ Thuật IMAX' : 'Sảnh Chính & Kiểm Soát Vé';
  }
  return offset % 2 === 0 ? 'Cụm Rạp 1 - Quầy Vé Box Office' : 'Cụm Rạp 1 - Quầy Bắp Nước Concession';
}

export const ManagerShiftSchedulerPage: React.FC = () => {
  const [weekOffset, setWeekOffset] = useState<number>(1); // State lưu trạng thái "weekOffset" hiển thị và cập nhật trên giao diện
  const weekDays = getWeekDaysByOffset(weekOffset);
  const currentWeekDays = getWeekDaysByOffset(0);
  const nextWeekDays = getWeekDaysByOffset(1);
  const today = getTodayDateString();

  const [users, setUsers] = useState<User[]>(getUsers().filter(u => u.role === 'staff')); // State lưu trạng thái "users" hiển thị và cập nhật trên giao diện
  const [schedules, setSchedules] = useState<WorkSchedule[]>(getWorkSchedules()); // State lưu trạng thái "schedules" hiển thị và cập nhật trên giao diện
  const [registrations, setRegistrations] = useState<ShiftRegistration[]>([]); // State lưu trạng thái "registrations" hiển thị và cập nhật trên giao diện
  const [shifts, setShifts] = useState<Shift[]>([]); // State lưu trạng thái "shifts" hiển thị và cập nhật trên giao diện
  const [reminders, setReminders] = useState<ShiftReminder[]>(getShiftReminders()); // State lưu trạng thái "reminders" hiển thị và cập nhật trên giao diện

  const [registrationGateStatus, setRegistrationGateStatus] = useState<'open' | 'locked'>(() => { // State lưu trạng thái "registrationGateStatus" hiển thị và cập nhật trên giao diện
    try {
      const saved = localStorage.getItem('aurora_ems_gate_status'); // Đọc dữ liệu lưu tạm từ localStorage trình duyệt
      return saved === 'locked' ? 'locked' : 'open';
    } catch {
      return 'open';
    }
  });

  const [activeTab, setActiveTab] = useState<'published' | 'registrations' | 'monthly'>('monthly'); // State lưu trạng thái "activeTab" hiển thị và cập nhật trên giao diện
  const [isAiLoading, setIsAiLoading] = useState(false); // State lưu trạng thái "isAiLoading" hiển thị và cập nhật trên giao diện
  const [isPublishing, setIsPublishing] = useState(false); // State lưu trạng thái "isPublishing" hiển thị và cập nhật trên giao diện
  const [processingId, setProcessingId] = useState<string | null>(null); // State lưu trạng thái "processingId" hiển thị và cập nhật trên giao diện
  const [toast, setToast] = useState<{ type: 'success' | 'info' | 'error'; msg: string } | null>(null); // State lưu trạng thái "toast" hiển thị và cập nhật trên giao diện

  const [editingCell, setEditingCell] = useState<{ userId: string; date: string; shiftId?: string } | null>(null); // State lưu trạng thái "editingCell" hiển thị và cập nhật trên giao diện
  const [editShiftId, setEditShiftId] = useState(''); // State lưu trạng thái "editShiftId" hiển thị và cập nhật trên giao diện
  const [editLocation, setEditLocation] = useState(''); // State lưu trạng thái "editLocation" hiển thị và cập nhật trên giao diện
  const [isSavingEdit, setIsSavingEdit] = useState(false); // State lưu trạng thái "isSavingEdit" hiển thị và cập nhật trên giao diện

  const [planVersion, setPlanVersion] = useState<number>(1); // State lưu trạng thái "planVersion" hiển thị và cập nhật trên giao diện
  const seedRef = useRef<number>(1); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "seedRef" không gây render lại
  const [viewDate, setViewDate] = useState<string>(weekDays[0]?.date || today); // State lưu trạng thái "viewDate" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    (async () => {
      try {
        const [staffList, shiftList, regList, schedList, gate] = await Promise.all([
          fetchEmployees(),
          fetchShifts(),
          fetchShiftRegistrations(),
          fetchWorkSchedules(),
          fetchPlannerGateApi(),
        ]);
        if (gate) {
          setRegistrationGateStatus(gate);
          localStorage.setItem('aurora_ems_gate_status', gate); // Lưu dữ liệu tạm vào localStorage trình duyệt
        }
        const staffOnly = staffList.filter(u => u.role === 'staff');
        if (staffOnly.length > 0) setUsers(staffOnly);
        if (shiftList?.length) setShifts(shiftList);
        const finalRegs = regList?.length ? regList : getShiftRegistrations();
        setRegistrations(finalRegs);

        const baseScheds = schedList?.length ? schedList : getWorkSchedules();
        const syncedScheds = syncApprovedRegistrationsToSchedules(finalRegs, baseScheds);
        setSchedules(syncedScheds);
      } catch {
        const localRegs = getShiftRegistrations();
        setRegistrations(localRegs);
        setSchedules(syncApprovedRegistrationsToSchedules(localRegs));
      }
    })();
  }, []);

  const showToast = (type: 'success' | 'info' | 'error', msg: string) => { // Hàm xử lý sự kiện / nghiệp vụ: showToast
    setToast({ type, msg });
    setTimeout(() => setToast(null), 5000);
  };

  const handleToggleGate = async () => { // Hàm xử lý sự kiện / nghiệp vụ: handleToggleGate
    const nextStatus: 'open' | 'locked' = registrationGateStatus === 'open' ? 'locked' : 'open';
    setRegistrationGateStatus(nextStatus);
    localStorage.setItem('aurora_ems_gate_status', nextStatus); // Lưu dữ liệu tạm vào localStorage trình duyệt
    await setPlannerGateApi(nextStatus);
    showToast(
      nextStatus === 'open' ? 'success' : 'info',
      nextStatus === 'open' ? 'Đã mở cổng đăng ký ca!' : 'Đã khóa cổng đăng ký ca!'
    );
  };

  const handleApproveSingle = async (reg: ShiftRegistration) => { // Hàm xử lý sự kiện / nghiệp vụ: handleApproveSingle
    setProcessingId(reg.id);
    const shift = shifts.find(s => matchShiftId(s.id, reg.shiftId)) || FIXED_SHIFTS.find(n => matchShiftId(n.shiftId, reg.shiftId));
    const staff = users.find(u => matchUserId(u.id, reg.userId));
    const location = getDefaultLocationForStaff(staff, 0);

    try {
      await approveShiftRegistration(reg.id, location);
      const updatedRegs = updateShiftRegistrationStatus(reg.id, 'approved');
      setRegistrations(updatedRegs);

      const newItem: WorkSchedule = {
        id: `sch-${Date.now()}-${reg.userId}`,
        userId: staff?.id || reg.userId,
        userName: staff?.name || reg.userName,
        userAvatar: staff?.avatar || '',
        staffCode: staff?.phone || staff?.staffCode || '',
        department: staff?.department || 'Box ticket',
        date: reg.date,
        shiftId: reg.shiftId.startsWith('shift-') ? reg.shiftId : `shift-${reg.shiftId}`,
        shiftName: (shift as any)?.shiftName || (shift as any)?.name || reg.shiftId,
        location: location as any,
        status: 'assigned',
        assignedBy: 'Quản lý duyệt'
      };

      const updated = saveSingleWorkSchedule(newItem);
      setSchedules(updated);
      try {
        await assignWorkSchedule({
          userId: String(staff?.id || reg.userId).replace('usr-', ''),
          date: reg.date,
          shiftId: String(reg.shiftId).replace('shift-', ''),
          location,
          managerName: 'Quản lý duyệt',
        });
      } catch {}
      showToast('success', `Đã duyệt và thêm vào lịch tuần: ${newItem.shiftName} ngày ${reg.date} (${newItem.userName})`);
    } catch {
      showToast('error', 'Lỗi khi duyệt ca');
    } finally {
      setProcessingId(null);
    }
  };

  const handleRejectSingle = async (reg: ShiftRegistration) => { // Hàm xử lý sự kiện / nghiệp vụ: handleRejectSingle
    setProcessingId(reg.id);
    try {
      await rejectShiftRegistration(reg.id);
      const updatedRegs = updateShiftRegistrationStatus(reg.id, 'rejected');
      setRegistrations(updatedRegs);
      const updatedScheds = removeSingleWorkSchedule(reg.userId, reg.date, reg.shiftId);
      setSchedules(updatedScheds);
      showToast('info', `Đã từ chối nguyện vọng của ${reg.userName} ngày ${reg.date}`);
    } catch {
      showToast('error', 'Lỗi khi từ chối ca');
    } finally {
      setProcessingId(null);
    }
  };

  const handleApproveAll = async () => { // Hàm xử lý sự kiện / nghiệp vụ: handleApproveAll
    setIsPublishing(true);
    try {
      await approveAllShiftRegistrations();
      const updatedRegs: ShiftRegistration[] = registrations.map(r =>
        r.status === 'pending' ? { ...r, status: 'approved' } : r
      );
      saveShiftRegistrations(updatedRegs);
      setRegistrations(updatedRegs);

      const syncedScheds = syncApprovedRegistrationsToSchedules(updatedRegs, schedules);
      setSchedules(syncedScheds);

      showToast('success', 'Đã phê duyệt toàn bộ nguyện vọng và cập nhật ngay lên Lịch Tuần!');
    } catch {
      showToast('error', 'Lỗi khi duyệt tất cả');
    } finally {
      setIsPublishing(false);
    }
  };

  // =========================================================================
  // [BẢO VỆ] THUẬT TOÁN XẾP LỊCH PHÂN CA THÔNG MINH THEO TUẦN (PHÂN HỆ EMS)
  // - Đầu vào: danh sách nhân viên (users) + nguyện vọng đăng ký ca (registrations từ CSDL)
  // - Đầu ra: danh sách lịch phân ca chính thức (generatedSchedules) để Quản lý xem trước & Công bố lưu CSDL
  // - Áp dụng 3 RÀNG BUỘC CỨNG trong canAssignStaffToShift():
  //   (1) Mỗi ngày mỗi nhân viên CHỈ làm tối đa 1 ca (chặn trùng Ca Chiều 15:30–23:00 & Ca Đêm 22:00–02:00)
  //   (2) Tổng số ca trong tuần <= MAX_SHIFTS_PER_WEEK (6 ca/tuần)
  //   (3) ĐÃ LÀM CA ĐÊM HÔM TRƯỚC (shift-3, tan 02:00) -> CẤM XẾP CA SÁNG HÔM SAU (shift-1, vào 08:00)!
  // - Ưu tiên công bằng: sắp xếp ưu tiên người ít ca tuần hơn và ít ca đêm/cuối tuần (nightWeekendCount) hơn.
  // =========================================================================
  const handleRunSmartWeeklyScheduler = async (customSeed?: number) => { // Hàm xử lý sự kiện / nghiệp vụ: handleRunSmartWeeklyScheduler
    setIsAiLoading(true);
    const currentSeed = customSeed !== undefined ? customSeed : seedRef.current;
    setPlanVersion(currentSeed);

    const allDates = weekDays.map(d => d.date);
    const generatedSchedules: WorkSchedule[] = [];

    const weeklyShiftCount: Record<string, number> = {};
    const nightWeekendCount: Record<string, number> = {};
    const assignedShiftByDay: Record<string, Record<string, string>> = {};

    users.forEach(u => {
      weeklyShiftCount[u.id] = 0;
      nightWeekendCount[u.id] = 0;
    });

    for (let dayIdx = 0; dayIdx < weekDays.length; dayIdx++) {
      const dayObj = weekDays[dayIdx];
      const dateStr = dayObj.date;
      const prevDateStr = dayIdx > 0 ? weekDays[dayIdx - 1].date : '';
      const isWeekend = dayObj.dayLabel.includes('Thứ Bảy') || dayObj.dayLabel.includes('Chủ Nhật');

      assignedShiftByDay[dateStr] = {};

      // [BẢO VỆ] Hàm kiểm tra 3 ràng buộc cứng trước khi gán 1 nhân viên vào 1 ca cụ thể
      const canAssignStaffToShift = (staff: User, shiftId: string): boolean => { // Hàm xử lý sự kiện / nghiệp vụ: canAssignStaffToShift
        if (assignedShiftByDay[dateStr][staff.id]) return false; // Ràng buộc 1: Đã có ca trong ngày -> CHẶN
        if (weeklyShiftCount[staff.id] >= MAX_SHIFTS_PER_WEEK) return false; // Ràng buộc 2: Quá 6 ca/tuần -> CHẶN
        if (shiftId === 'shift-1' && prevDateStr) {
          const prevShift = assignedShiftByDay[prevDateStr]?.[staff.id];
          if (prevShift === 'shift-3') return false; // Ràng buộc 3: Hôm trước làm Ca Đêm (02:00) -> CHẶN Ca Sáng (08:00)
        }
        return true;
      };

      for (const need of FIXED_SHIFTS) {
        const targetCount = isWeekend ? need.neededWeekend : need.neededWeekday;
        if (targetCount <= 0) continue;

        const applicants = registrations
          .filter(r => r.date === dateStr && matchShiftId(r.shiftId, need.shiftId) && r.status !== 'rejected')
          .map(r => users.find(u => matchUserId(u.id, r.userId)))
          .filter((u): u is User => Boolean(u))
          .filter(u => canAssignStaffToShift(u, need.shiftId));

        let chosenApplicants: User[] = [];

        if (applicants.length <= targetCount) {
          chosenApplicants = applicants;
        } else {
          chosenApplicants = [...applicants].sort((a, b) => {
            const countDiff = (weeklyShiftCount[a.id] || 0) - (weeklyShiftCount[b.id] || 0);
            if (countDiff !== 0) return countDiff;

            const nwDiff = (nightWeekendCount[a.id] || 0) - (nightWeekendCount[b.id] || 0);
            if (nwDiff !== 0) return nwDiff;

            const hashA = ((Number(a.id.replace(/\D/g, '')) || 1) * 31 + currentSeed * 17 + dayIdx * 7) % 100;
            const hashB = ((Number(b.id.replace(/\D/g, '')) || 2) * 31 + currentSeed * 17 + dayIdx * 7) % 100;
            return hashA - hashB;
          }).slice(0, targetCount);
        }

        chosenApplicants.forEach((staff, idx) => {
          assignedShiftByDay[dateStr][staff.id] = need.shiftId;
          weeklyShiftCount[staff.id] = (weeklyShiftCount[staff.id] || 0) + 1;
          if (isWeekend || need.shiftId === 'shift-3') {
            nightWeekendCount[staff.id] = (nightWeekendCount[staff.id] || 0) + 1;
          }

          const loc = getDefaultLocationForStaff(staff, currentSeed + idx);
          generatedSchedules.push({
            id: `sch-${Date.now()}-${dateStr}-${staff.id}`,
            userId: staff.id,
            userName: staff.name,
            userAvatar: staff.avatar,
            staffCode: staff.phone || staff.staffCode,
            department: staff.department,
            date: dateStr,
            shiftId: need.shiftId,
            shiftName: need.shiftName,
            location: loc as any,
            status: 'assigned',
            assignedBy: `Khớp đăng ký (PA #${currentSeed})`,
          });
        });
      }

      for (const need of FIXED_SHIFTS) {
        const targetCount = isWeekend ? need.neededWeekend : need.neededWeekday;
        const currentAssignedInShift = Object.values(assignedShiftByDay[dateStr]).filter(sId => sId === need.shiftId).length;
        const shortage = targetCount - currentAssignedInShift;

        if (shortage <= 0) continue;

        const availableCandidates = users
          .filter(u => canAssignStaffToShift(u, need.shiftId))
          .sort((a, b) => {
            const aHasRegToday = registrations.some(r => r.date === dateStr && matchUserId(r.userId, a.id)) ? 0 : 1;
            const bHasRegToday = registrations.some(r => r.date === dateStr && matchUserId(r.userId, b.id)) ? 0 : 1;
            if (aHasRegToday !== bHasRegToday) return aHasRegToday - bHasRegToday;

            const aBelowMin = (weeklyShiftCount[a.id] || 0) < MIN_SHIFTS_PER_WEEK ? 0 : 1;
            const bBelowMin = (weeklyShiftCount[b.id] || 0) < MIN_SHIFTS_PER_WEEK ? 0 : 1;
            if (aBelowMin !== bBelowMin) return aBelowMin - bBelowMin;

            const countDiff = (weeklyShiftCount[a.id] || 0) - (weeklyShiftCount[b.id] || 0);
            if (Math.abs(countDiff) > 1) return countDiff;

            const rotA = ((Number(a.id.replace(/\D/g, '')) || 1) * 19 + currentSeed * 23 + dayIdx * 11) % 97;
            const rotB = ((Number(b.id.replace(/\D/g, '')) || 2) * 19 + currentSeed * 23 + dayIdx * 11) % 97;
            return rotA - rotB;
          });

        const selectedFillers = availableCandidates.slice(0, shortage);

        selectedFillers.forEach((staff, idx) => {
          assignedShiftByDay[dateStr][staff.id] = need.shiftId;
          weeklyShiftCount[staff.id] = (weeklyShiftCount[staff.id] || 0) + 1;
          if (isWeekend || need.shiftId === 'shift-3') {
            nightWeekendCount[staff.id] = (nightWeekendCount[staff.id] || 0) + 1;
          }

          const loc = getDefaultLocationForStaff(staff, currentSeed + dayIdx + idx);
          const hadOtherReg = registrations.some(r => r.date === dateStr && matchUserId(r.userId, staff.id));

          generatedSchedules.push({
            id: `sch-${Date.now()}-${dateStr}-${staff.id}-${idx}`,
            userId: staff.id,
            userName: staff.name,
            userAvatar: staff.avatar,
            staffCode: staff.phone || staff.staffCode,
            department: staff.department,
            date: dateStr,
            shiftId: need.shiftId,
            shiftName: need.shiftName,
            location: loc as any,
            status: 'assigned',
            assignedBy: hadOtherReg
              ? `Điều chuyển ca (PA #${currentSeed})`
              : `Bù ca thiếu (PA #${currentSeed})`,
          });
        });
      }
    }

    const merged = mergeWorkSchedules(generatedSchedules, allDates);
    setSchedules(merged);

    allDates.forEach(d => {
      if (assignedShiftByDay[d]) {
        approveShiftRegistrationsForDate(d, assignedShiftByDay[d]);
      }
    });
    setRegistrations(prev =>
      prev.map(r => {
        if (!allDates.includes(r.date)) return r;
        const staff = users.find(u => matchUserId(u.id, r.userId));
        const assignedShift = staff ? assignedShiftByDay[r.date]?.[staff.id] : undefined;
        if (assignedShift && matchShiftId(assignedShift, r.shiftId)) {
          return { ...r, status: 'approved' };
        }
        return r;
      })
    );

    try {
      for (const dateStr of allDates) {
        const dayScheds = generatedSchedules.filter(s => s.date === dateStr);
        await publishWorkSchedules(dayScheds, dateStr, `AI Phân Ca (PA #${currentSeed})`);
      }
    } catch {}

    setIsAiLoading(false);
    showToast(
      'success',
      `Đã xếp lịch 7 ngày (Phương án #${currentSeed} — ${generatedSchedules.length} suất ca).`
    );
  };

  const handleRegeneratePlan = () => { // Hàm xử lý sự kiện / nghiệp vụ: handleRegeneratePlan
    seedRef.current += 1;
    handleRunSmartWeeklyScheduler(seedRef.current);
  };

  const startEdit = (userId: string, date: string, targetShiftId?: string) => { // Hàm xử lý sự kiện / nghiệp vụ: startEdit
    const dayScheds = schedules.filter(s => matchUserId(s.userId, userId) && s.date === date);
    const sch = targetShiftId
      ? dayScheds.find(s => matchShiftId(s.shiftId, targetShiftId))
      : undefined;
    const defaultFreeShift =
      FIXED_SHIFTS.find(n => !dayScheds.some(s => matchShiftId(s.shiftId, n.shiftId)))?.shiftId || 'shift-1';

    setEditingCell({ userId, date, shiftId: targetShiftId });
    setEditShiftId(sch?.shiftId || defaultFreeShift);
    setEditLocation(sch?.location || getDefaultLocationForStaff(users.find(u => matchUserId(u.id, userId))));
  };

  const cancelEdit = () => { // Hàm xử lý sự kiện / nghiệp vụ: cancelEdit
    setEditingCell(null);
    setEditShiftId('');
    setEditLocation('');
  };

  const handleSaveManual = async (userId: string, date: string) => { // Hàm xử lý sự kiện / nghiệp vụ: handleSaveManual
    setIsSavingEdit(true);
    const staff = users.find(u => matchUserId(u.id, userId));

    if (editShiftId === 'off') {
      await handleGiveOff(userId, date, staff?.name || 'Nhân viên', editingCell?.shiftId);
      cancelEdit();
      setIsSavingEdit(false);
      return;
    }

    const needInfo = FIXED_SHIFTS.find(n => matchShiftId(n.shiftId, editShiftId));
    const shiftObj = shifts.find(s => matchShiftId(s.id, editShiftId));
    const shiftName = needInfo?.shiftName || shiftObj?.name || editShiftId;

    const newItem: WorkSchedule = {
      id: `sch-${Date.now()}-${userId}-${date}-${editShiftId}`,
      userId: staff?.id || userId,
      userName: staff?.name || 'Nhân viên',
      userAvatar: staff?.avatar || '',
      staffCode: staff?.phone || staff?.staffCode || '',
      department: staff?.department || 'Box ticket',
      date,
      shiftId: editShiftId,
      shiftName,
      location: editLocation as any,
      status: 'assigned',
      assignedBy: 'Chỉnh thủ công',
    };

    try {
      await assignWorkSchedule({
        userId: String(userId).replace('usr-', ''),
        date,
        shiftId: String(editShiftId).replace('shift-', ''),
        location: editLocation,
      });
    } catch {}

    const updated = saveSingleWorkSchedule(newItem, editingCell?.shiftId);
    setSchedules(updated);
    cancelEdit();
    setIsSavingEdit(false);
    showToast('success', `Đã lưu: ${newItem.userName} → ${shiftName} (${date})`);
  };

  const handleGiveOff = async (userId: string, date: string, name: string, shiftId?: string) => { // Hàm xử lý sự kiện / nghiệp vụ: handleGiveOff
    try {
      await deleteWorkScheduleApi({ userId: String(userId).replace('usr-', ''), date });
    } catch {}
    const updated = removeSingleWorkSchedule(userId, date, shiftId);
    setSchedules(updated);
    showToast('info', `Đã xóa ca trực của ${name} ngày ${date}`);
  };

  const weekDateSet = new Set(weekDays.map(d => d.date));
  const weekRegistrations = registrations.filter(r => weekDateSet.has(r.date));
  const pendingRegs = weekRegistrations.filter(r => r.status === 'pending');
  const weekSchedules = schedules.filter(s => weekDateSet.has(s.date));

  const totalSlotsNeededWeek = weekDays.reduce((sum, d) => {
    const isWe = d.dayLabel.includes('Thứ Bảy') || d.dayLabel.includes('Chủ Nhật');
    return sum + FIXED_SHIFTS.reduce((acc, n) => acc + (isWe ? n.neededWeekend : n.neededWeekday), 0);
  }, 0);

  const fillPct = totalSlotsNeededWeek > 0 ? Math.min(100, Math.round((weekSchedules.length / totalSlotsNeededWeek) * 100)) : 0;

  const staffUnderMinRegs = users.filter(u => {
    const count = weekRegistrations.filter(r => matchUserId(r.userId, u.id)).length;
    return count < MIN_SHIFTS_PER_WEEK;
  });

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="bg-white border border-slate-200/80 rounded-2xl shadow-xs overflow-hidden">
        <div className="px-6 pt-5 pb-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
          <div className="flex items-center gap-3.5">
            <div className="w-11 h-11 rounded-2xl bg-slate-900 text-amber-400 flex items-center justify-center shrink-0">
              <LayoutGrid className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-slate-900 tracking-tight">Xếp Lịch & Duyệt Ca</h2>
              <p className="text-sm text-slate-500 mt-0.5">
                Tuần {weekDays[0]?.dayNum} – {weekDays[6]?.dayNum} • Tự động xếp ca theo lịch rảnh nhân viên
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2.5">
            <button
              type="button"
              onClick={handleToggleGate}
              className={`flex items-center gap-1.5 px-3.5 py-2 border text-xs font-semibold rounded-xl transition cursor-pointer ${
                registrationGateStatus === 'open'
                  ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100'
                  : 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100'
              }`}
              title="Bấm để đóng / mở cổng đăng ký ca"
            >
              {registrationGateStatus === 'open' ? <Unlock className="w-3.5 h-3.5" /> : <Lock className="w-3.5 h-3.5" />}
              <span>Cổng đăng ký: {registrationGateStatus === 'open' ? 'Đang mở' : 'Đã khóa'}</span>
            </button>

            <div className="inline-flex bg-slate-100 p-1 rounded-xl border border-slate-200/80">
              <button
                onClick={() => {
                  setWeekOffset(0);
                  setViewDate(currentWeekDays[0]?.date || today);
                  cancelEdit();
                }}
                className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer ${
                  weekOffset === 0 ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-800'
                }`}
              >
                Tuần này
              </button>
              <button
                onClick={() => {
                  setWeekOffset(1);
                  setViewDate(nextWeekDays[0]?.date || today);
                  cancelEdit();
                }}
                className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer ${
                  weekOffset === 1 ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-800'
                }`}
              >
                Tuần sau
              </button>
            </div>
          </div>
        </div>

        {/* Underline tabs */}
        <div className="px-6 border-t border-slate-100 flex items-center gap-2 overflow-x-auto">
          {[
            { key: 'monthly', icon: Sparkles, label: 'Lịch Tháng Tự Động', badge: null as number | null },
            { key: 'published', icon: LayoutGrid, label: 'Lịch Tuần', badge: weekSchedules.length },
            { key: 'registrations', icon: ClipboardList, label: 'Duyệt Đăng Ký', badge: pendingRegs.length },
          ].map(tab => {
            const isActive = activeTab === tab.key;
            return (
              <button
                key={tab.key}
                onClick={() => setActiveTab(tab.key as any)}
                className={`flex items-center gap-2 px-4 py-3.5 text-sm font-semibold border-b-2 transition whitespace-nowrap cursor-pointer ${
                  isActive
                    ? 'border-amber-500 text-slate-900'
                    : 'border-transparent text-slate-500 hover:text-slate-800 hover:border-slate-300'
                }`}
              >
                <tab.icon className={`w-4 h-4 ${isActive ? 'text-amber-600' : 'text-slate-400'}`} />
                <span>{tab.label}</span>
                {tab.badge !== null && tab.badge > 0 && (
                  <span
                    className={`px-2 py-0.5 rounded-full text-xs font-bold ${
                      tab.key === 'registrations' ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-600'
                    }`}
                  >
                    {tab.badge}
                  </span>
                )}
              </button>
            );
          })}
        </div>
      </div>

      {toast && (
        <div
          className={`flex items-center justify-between gap-2.5 px-5 py-3 rounded-xl text-sm font-medium border ${
            toast.type === 'success'
              ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
              : toast.type === 'info'
              ? 'bg-slate-900 border-slate-700 text-white'
              : 'bg-rose-50 border-rose-200 text-rose-900'
          }`}
        >
          <div className="flex items-center gap-2.5">
            {toast.type === 'success' ? (
              <CheckCircle2 className="w-4.5 h-4.5 shrink-0 text-emerald-600" />
            ) : toast.type === 'info' ? (
              <AlertCircle className="w-4.5 h-4.5 shrink-0 text-amber-400" />
            ) : (
              <XCircle className="w-4.5 h-4.5 shrink-0 text-rose-600" />
            )}
            <span>{toast.msg}</span>
          </div>
          <button onClick={() => setToast(null)} className="opacity-60 hover:opacity-100 cursor-pointer">
            <X className="w-4 h-4" />
          </button>
        </div>
      )}

      {/* KPI */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
        {[
          { label: 'Ca đã xếp trong tuần', value: weekSchedules.length, sub: `${fillPct}% so với nhu cầu (${totalSlotsNeededWeek})`, icon: BarChart3, iconCls: 'bg-emerald-50 text-emerald-600', valCls: 'text-slate-900' },
          { label: 'Đơn chờ duyệt', value: pendingRegs.length, sub: pendingRegs.length > 0 ? 'Cần xử lý' : 'Đã xử lý hết', icon: Inbox, iconCls: 'bg-amber-50 text-amber-600', valCls: pendingRegs.length > 0 ? 'text-amber-700' : 'text-slate-900' },
          { label: 'Đăng ký thiếu ca', value: staffUnderMinRegs.length, sub: `trên ${users.length} nhân viên`, icon: Bell, iconCls: staffUnderMinRegs.length > 0 ? 'bg-rose-50 text-rose-600' : 'bg-emerald-50 text-emerald-600', valCls: staffUnderMinRegs.length > 0 ? 'text-rose-600' : 'text-slate-900' },
          { label: 'Tổng nhân sự', value: users.length, sub: 'Nhân viên ca trực', icon: ShieldCheck, iconCls: 'bg-slate-100 text-slate-600', valCls: 'text-slate-900' },
        ].map((k, i) => (
          <div key={i} className="bg-white border border-slate-200/80 rounded-2xl p-4 shadow-xs flex items-center gap-3.5">
            <div className={`w-11 h-11 rounded-xl flex items-center justify-center shrink-0 ${k.iconCls}`}>
              <k.icon className="w-5 h-5" />
            </div>
            <div className="min-w-0">
              <div className={`text-2xl font-bold leading-none ${k.valCls}`}>{k.value}</div>
              <div className="text-xs font-semibold text-slate-700 mt-1">{k.label}</div>
              <div className="text-[11px] text-slate-400 truncate">{k.sub}</div>
            </div>
          </div>
        ))}
      </div>

      {activeTab === 'monthly' && (
        <MonthlyPlannerPanel
          staff={users}
          onPublished={count => {
            setSchedules(getWorkSchedules());
            showToast('success', `Đã xuất bản ${count} ca vào lịch chính thức.`);
            setActiveTab('published');
          }}
        />
      )}

      {activeTab === 'published' && (
        <div className="space-y-4">
          {/* Action bar for weekly AI scheduling + legend */}
          <div className="bg-white border border-slate-200/80 rounded-2xl px-5 py-3.5 shadow-xs flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap items-center gap-3 text-xs text-slate-500">
              <span className="inline-flex items-center gap-1.5">
                <span className="w-2.5 h-2.5 rounded bg-amber-400" /> Ca Sáng (08:00–16:00)
              </span>
              <span className="inline-flex items-center gap-1.5">
                <span className="w-2.5 h-2.5 rounded bg-purple-500" /> Ca Chiều (15:30–23:00)
              </span>
              <span className="inline-flex items-center gap-1.5">
                <span className="w-2.5 h-2.5 rounded bg-slate-800" /> Ca Đêm (22:00–02:00)
              </span>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => handleRunSmartWeeklyScheduler()}
                disabled={isAiLoading}
                className="px-4 py-2 bg-slate-900 hover:bg-slate-800 disabled:opacity-50 text-white text-xs font-semibold rounded-xl flex items-center gap-1.5 transition cursor-pointer"
              >
                <Sparkles className={`w-3.5 h-3.5 text-amber-400 ${isAiLoading ? 'animate-spin' : ''}`} />
                <span>{isAiLoading ? 'Đang xếp lịch...' : 'Xếp lịch tuần tự động'}</span>
              </button>
              <button
                type="button"
                onClick={handleRegeneratePlan}
                disabled={isAiLoading}
                className="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold rounded-xl flex items-center gap-1.5 transition cursor-pointer"
                title="Tạo phương án phân ca tuần khác"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Đổi phương án (#{planVersion})</span>
              </button>
            </div>
          </div>

          <div className="bg-white border border-slate-200/80 rounded-2xl overflow-hidden shadow-xs">
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead className="bg-slate-50 border-b border-slate-200">
                <tr>
                  <th className="px-4 py-3 text-left font-bold text-slate-600 uppercase text-[10px] min-w-[160px]">
                    Nhân Viên
                  </th>
                  {weekDays.map(d => (
                    <th key={d.date} className="px-2.5 py-3 text-center font-bold text-slate-600 uppercase text-[10px] min-w-[135px]">
                      <div>{d.shortLabel}</div>
                      <div className="font-mono text-slate-400">{d.dayNum}</div>
                    </th>
                  ))}
                  <th className="px-3 py-3 text-center font-bold text-slate-600 uppercase text-[10px]">
                    Tổng Ca
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {users.map(staff => {
                  const userScheds = weekSchedules.filter(s => matchUserId(s.userId, staff.id));
                  return (
                    <tr key={staff.id} className="hover:bg-slate-50/60">
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-2">
                          <img src={staff.avatar} alt={staff.name} className="w-7 h-7 rounded-lg object-cover shrink-0" />
                          <div>
                            <div className="font-bold text-slate-900">{staff.name}</div>
                            <div className="text-[10px] text-slate-500">{staff.department}</div>
                          </div>
                        </div>
                      </td>

                      {weekDays.map(d => {
                        const dayScheds = userScheds
                          .filter(s => s.date === d.date)
                          .sort((a, b) => a.shiftId.localeCompare(b.shiftId));
                        const isCellEditing = editingCell?.userId === staff.id && editingCell?.date === d.date;

                        return (
                          <td key={d.date} className="p-2 text-center align-top">
                            {isCellEditing ? (
                              <div className="p-2 bg-indigo-50 border border-indigo-300 rounded-xl space-y-1.5 text-left shadow-sm">
                                <select
                                  value={editShiftId}
                                  onChange={e => setEditShiftId(e.target.value)}
                                  className="w-full border border-indigo-300 rounded px-1.5 py-1 text-[11px] font-bold bg-white"
                                >
                                  {FIXED_SHIFTS.map(n => (
                                    <option key={n.shiftId} value={n.shiftId}>{n.shortName}</option>
                                  ))}
                                  {editingCell?.shiftId && <option value="off">Xóa ca này</option>}
                                </select>
                                {editShiftId !== 'off' && (
                                  <select
                                    value={editLocation}
                                    onChange={e => setEditLocation(e.target.value)}
                                    className="w-full border border-indigo-300 rounded px-1.5 py-1 text-[10px] bg-white"
                                  >
                                    {LOCATIONS.map(loc => (
                                      <option key={loc} value={loc}>{loc}</option>
                                    ))}
                                  </select>
                                )}
                                <div className="flex gap-1">
                                  <button
                                    onClick={() => handleSaveManual(staff.id, d.date)}
                                    disabled={isSavingEdit}
                                    className="flex-1 py-1 bg-indigo-600 text-white rounded text-[10px] font-bold cursor-pointer"
                                  >Lưu</button>
                                  <button
                                    onClick={cancelEdit}
                                    className="px-2 py-1 bg-slate-200 text-slate-700 rounded text-[10px] font-bold cursor-pointer"
                                  >Đóng</button>
                                </div>
                              </div>
                            ) : dayScheds.length > 0 ? (
                              <div className="space-y-1.5">
                                {dayScheds.map(sch => (
                                  <button
                                    key={sch.id}
                                    onClick={() => startEdit(staff.id, d.date, sch.shiftId)}
                                    className={`w-full p-2 rounded-xl border text-left transition cursor-pointer hover:ring-2 hover:ring-indigo-400 ${
                                      matchShiftId(sch.shiftId, 'shift-1')
                                        ? 'bg-amber-50/90 border-amber-200 text-amber-950'
                                        : matchShiftId(sch.shiftId, 'shift-2')
                                        ? 'bg-purple-50/90 border-purple-200 text-purple-950'
                                        : 'bg-slate-800 border-slate-700 text-white'
                                    }`}
                                  >
                                    <div className="font-bold text-[11px] flex items-center justify-between">
                                      <span>{matchShiftId(sch.shiftId, 'shift-1') ? 'Ca Sáng' : matchShiftId(sch.shiftId, 'shift-2') ? 'Ca Chiều' : 'Ca Đêm'}</span>
                                      <Edit3 className="w-3 h-3 opacity-60" />
                                    </div>
                                    <div className={`text-[10px] truncate mt-0.5 ${matchShiftId(sch.shiftId, 'shift-3') ? 'text-slate-300' : 'text-slate-500'}`}>
                                      {sch.location.replace('Cụm Rạp 1 - ', '')}
                                    </div>
                                  </button>
                                ))}
                                {dayScheds.length < 3 && (
                                  <button
                                    onClick={() => startEdit(staff.id, d.date)}
                                    className="w-full py-1 rounded-lg border border-dashed border-slate-200 hover:border-indigo-300 hover:bg-indigo-50/40 text-slate-400 hover:text-indigo-600 text-[10px] font-semibold transition cursor-pointer flex items-center justify-center gap-0.5"
                                  >
                                    <UserPlus className="w-2.5 h-2.5" />
                                    <span>Thêm ca</span>
                                  </button>
                                )}
                              </div>
                            ) : (
                              <button
                                onClick={() => startEdit(staff.id, d.date)}
                                className="w-full py-3 rounded-xl border border-dashed border-slate-200 hover:border-indigo-300 hover:bg-indigo-50/40 text-slate-400 hover:text-indigo-600 text-[11px] font-medium transition cursor-pointer flex items-center justify-center gap-1"
                              >
                                <UserPlus className="w-3 h-3" />
                                <span>Nghỉ</span>
                              </button>
                            )}
                          </td>
                        );
                      })}

                      <td className="px-3 py-3 text-center">
                        <span className={`font-black text-xs px-2.5 py-1 rounded-lg ${
                          userScheds.length >= MIN_SHIFTS_PER_WEEK && userScheds.length <= MAX_SHIFTS_PER_WEEK
                            ? 'bg-emerald-50 text-emerald-700'
                            : 'bg-amber-50 text-amber-700'
                        }`}>
                          {userScheds.length} ca
                        </span>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
        </div>
      )}

      {activeTab === 'registrations' && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            {staffUnderMinRegs.length > 0 ? (
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-bold text-amber-900 bg-amber-100 px-3 py-1.5 rounded-xl">
                  Đăng ký thiếu ca ({staffUnderMinRegs.length}):
                </span>
                {staffUnderMinRegs.map(u => {
                  const cnt = weekRegistrations.filter(r => matchUserId(r.userId, u.id)).length;
                  const isReminded = reminders.some(r => matchUserId(r.userId, u.id) && !r.isRead);
                  return (
                    <span key={u.id} className="px-2.5 py-1 bg-white border border-amber-300 rounded-lg text-xs font-bold text-amber-900 inline-flex items-center gap-1.5">
                      <span>{u.name} ({cnt}/{MIN_SHIFTS_PER_WEEK})</span>
                      {isReminded && (
                        <span className="text-[10px] px-1.5 py-0.2 rounded bg-emerald-100 text-emerald-700">
                          Đã nhắc
                        </span>
                      )}
                    </span>
                  );
                })}
                <button
                  onClick={() => {
                    const payload = staffUnderMinRegs.map(u => {
                      const cnt = weekRegistrations.filter(r => matchUserId(r.userId, u.id)).length;
                      return {
                        userId: u.id,
                        userName: u.name,
                        registeredCount: cnt,
                        requiredCount: MIN_SHIFTS_PER_WEEK,
                        message: `Quản lý nhắc nhở: Bạn mới đăng ký ${cnt}/${MIN_SHIFTS_PER_WEEK} ca làm việc trong tuần này. Vui lòng đăng ký bổ sung đủ tối thiểu ${MIN_SHIFTS_PER_WEEK} ca!`
                      };
                    });
                    const updated = sendShiftReminders(payload);
                    setReminders(updated);
                    showToast('success', `Đã gửi thông báo nhắc đăng ký ca trực tiếp đến tài khoản của ${staffUnderMinRegs.length} nhân viên!`);
                  }}
                  className="px-3 py-1.5 bg-amber-600 hover:bg-amber-500 text-white font-bold text-xs rounded-xl cursor-pointer"
                >
                  Gửi Nhắc Nhở
                </button>
              </div>
            ) : <div />}

            {pendingRegs.length > 0 && (
              <button
                onClick={handleApproveAll}
                disabled={isPublishing}
                className="px-4 py-2 bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs rounded-xl flex items-center gap-1.5 cursor-pointer"
              >
                <CheckCheck className="w-4 h-4" />
                <span>Duyệt Tất Cả ({pendingRegs.length})</span>
              </button>
            )}
          </div>

          <div className="bg-white border border-slate-200 rounded-2xl overflow-hidden shadow-sm">
            <div className="overflow-x-auto">
              <table className="w-full text-xs">
                <thead className="bg-slate-50 border-b border-slate-200">
                  <tr>
                    <th className="px-4 py-3 text-left font-bold text-slate-600 uppercase text-[10px]">Nhân Viên</th>
                    {weekDays.map(d => (
                      <th key={d.date} className="px-3 py-3 text-center font-bold text-slate-600 uppercase text-[10px]">
                        <div>{d.shortLabel}</div>
                        <div className="font-mono text-slate-400">{d.dayNum}</div>
                      </th>
                    ))}
                    <th className="px-4 py-3 text-center font-bold text-slate-600 uppercase text-[10px]">Tổng ĐK</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {users.map(staff => {
                    const myRegs = weekRegistrations.filter(r => matchUserId(r.userId, staff.id));
                    return (
                      <tr key={staff.id} className="hover:bg-slate-50">
                        <td className="px-4 py-3">
                          <div className="flex items-center gap-2.5">
                            <img src={staff.avatar} alt={staff.name} className="w-7 h-7 rounded-lg object-cover" />
                            <div>
                              <div className="font-bold text-slate-900">{staff.name}</div>
                              <div className="text-[10px] text-slate-500">{staff.department}</div>
                            </div>
                          </div>
                        </td>
                        {weekDays.map(d => {
                          const dayRegs = myRegs
                            .filter(r => r.date === d.date)
                            .sort((a, b) => a.shiftId.localeCompare(b.shiftId));
                          return (
                            <td key={d.date} className="px-2 py-2.5 text-center align-top">
                              {dayRegs.length > 0 ? (
                                <div className="flex flex-col items-center gap-1.5">
                                  {dayRegs.map(reg => (
                                    <div key={reg.id} className="inline-flex flex-col items-center gap-1 bg-slate-50/80 p-1.5 rounded-lg border border-slate-100 w-full">
                                      <span className={`px-2 py-0.5 rounded text-[10px] font-bold ${
                                        reg.status === 'approved' ? 'bg-emerald-100 text-emerald-800' :
                                        reg.status === 'rejected' ? 'bg-rose-100 text-rose-700' :
                                        'bg-amber-100 text-amber-900'
                                      }`}>
                                        {matchShiftId(reg.shiftId, 'shift-1') ? 'Ca Sáng' : matchShiftId(reg.shiftId, 'shift-2') ? 'Ca Chiều' : 'Ca Đêm'}
                                      </span>
                                      {reg.status === 'pending' && (
                                        <div className="flex items-center gap-1">
                                          <button
                                            onClick={() => handleApproveSingle(reg)}
                                            disabled={processingId === reg.id}
                                            className="px-1.5 py-0.5 rounded bg-emerald-600 text-white text-[9px] font-bold cursor-pointer"
                                          >Duyệt</button>
                                          <button
                                            onClick={() => handleRejectSingle(reg)}
                                            disabled={processingId === reg.id}
                                            className="px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 text-[9px] font-bold cursor-pointer"
                                          >Hủy</button>
                                        </div>
                                      )}
                                    </div>
                                  ))}
                                </div>
                              ) : (
                                <span className="text-slate-300">—</span>
                              )}
                            </td>
                          );
                        })}
                        <td className="px-4 py-3 text-center">
                          <span className={`font-black text-xs px-2 py-1 rounded-lg ${
                            myRegs.length >= MIN_SHIFTS_PER_WEEK
                              ? 'bg-emerald-50 text-emerald-700'
                              : 'bg-rose-50 text-rose-600'
                          }`}>
                            {myRegs.length}/{MIN_SHIFTS_PER_WEEK}
                          </span>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

function StatCard({ label, value, unit, color, icon }: { // Hàm xử lý nghiệp vụ: StatCard
  label: string; value: string | number; unit: string; color: string; icon: React.ReactNode;
}) {
  const colorMap: Record<string, string> = {
    amber: 'text-amber-600 border-amber-200',
    emerald: 'text-emerald-600 border-emerald-200',
    red: 'text-rose-600 border-rose-200',
    purple: 'text-purple-600 border-purple-200',
  };
  const cls = colorMap[color] || 'text-slate-700 border-slate-200';
  return (
    <div className={`bg-white border rounded-2xl p-3.5 shadow-sm ${cls.split(' ')[1]}`}>
      <div className="flex items-center justify-between mb-1">
        <span className="text-xs text-slate-500 font-medium">{label}</span>
        <span className={cls.split(' ')[0]}>{icon}</span>
      </div>
      <div className={`text-xl font-black ${cls.split(' ')[0]} flex items-baseline gap-1`}>
        <span>{value}</span>
        {unit && <span className="text-xs font-normal text-slate-400">{unit}</span>}
      </div>
    </div>
  );
}
