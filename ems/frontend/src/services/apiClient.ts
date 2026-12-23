/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/services/apiClient.ts
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: promotions, payrolls
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
/**
 * AURORA CINEMAS EMS - Unified API Client Service
 * Kết nối đồng bộ với Backend PHP & CSDL MySQL (aurora_db)
 * Tự động đồng bộ với LocalStorage khi Offline để đảm bảo 100% trải nghiệm mượt mà
 */

import { User, Course, Quiz, QuizAttempt, Certificate, Shift, ShiftRegistration, WorkSchedule, Attendance, AttendanceException } from '../types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import * as storage from './storage'; // Nạp hàm đọc/lưu bộ nhớ tạm trình duyệt (localStorage)

const emsViteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
export const EMS_BASE_URL = (emsViteEnv?.BASE_URL || '/').replace(/\/?$/, '/');
export const emsAsset = (path: string) => `${EMS_BASE_URL}${path.replace(/^\/+/, '')}`;
export const EMS_ORIGIN = (
  emsViteEnv?.VITE_EMS_ORIGIN?.trim()
  || (emsViteEnv?.PROD ? '/ems/backend' : 'http://localhost:8000')
).replace(/\/+$/, '');
export const API_BASE_URL = `${EMS_ORIGIN}/api/v1`;

function buildApiUrl(path: string): URL { // Hàm xử lý nghiệp vụ: buildApiUrl
  const base = typeof window !== 'undefined' ? window.location.origin : 'http://localhost:8000';
  return new URL(`${API_BASE_URL}${path}`, base);
}

// Shared EMS <-> TMS Internal Communication Channel (aurora_db)
export type CommunicationContact = {
  id: number;
  ref: string;
  name: string;
  role: string;
  system: 'ems' | 'tms' | 'group';
  department?: string;
  avatar?: string;
  member_count?: number;
};

export type CommunicationAttachment = {
  id: number;
  name: string;
  mime: string;
  size: number;
};

export type CommunicationMessage = {
  id: number;
  sender_system: string;
  sender_user_id: number;
  sender_name?: string;
  content: string;
  topic_tag?: string;
  read_at?: string;
  created_at: string;
  mine: boolean;
  message_type: 'text' | 'image' | 'audio' | 'file';
  attachment?: CommunicationAttachment | null;
  reply?: {
    id: number;
    content: string;
    type: string;
    sender_system: string;
    sender_name?: string;
  } | null;
  reactions: { emoji: string; count: number; mine: boolean }[];
};

export async function fetchCommunicationContacts(userId: string) { // Hàm xử lý nghiệp vụ: fetchCommunicationContacts
  const id = String(userId).replace('usr-', '');
  const r = await fetch(`${API_BASE_URL}/communications/contacts?user_id=${id}`, { cache: 'no-store' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
  const j = await r.json();
  if (!r.ok || j.status !== 'success') throw new Error(j.message);
  return j.data as {
    contacts: CommunicationContact[];
    conversation_refs: string[];
    unread: Record<string, number>;
  };
}

export async function fetchCommunicationMessages(userId: string, partner: string) { // Hàm xử lý nghiệp vụ: fetchCommunicationMessages
  const id = String(userId).replace('usr-', '');
  const r = await fetch(
    `${API_BASE_URL}/communications/messages?user_id=${id}&partner=${encodeURIComponent(partner)}`,
    { cache: 'no-store' }
  );
  const j = await r.json();
  if (!r.ok || j.status !== 'success') throw new Error(j.message);
  return j.data as CommunicationMessage[];
}

export async function sendCommunicationMessage(
  userId: string,
  partner: string,
  content: string,
  topicTag: string,
  file?: File | null,
  replyToId?: number
) {
  const id = String(userId).replace('usr-', '');
  let body: BodyInit;
  let headers: HeadersInit | undefined;
  if (file) {
    const data = new FormData();
    data.append('user_id', id);
    data.append('partner', partner);
    data.append('content', content);
    data.append('topic_tag', topicTag);
    data.append('attachment', file);
    if (replyToId) data.append('reply_to_id', String(replyToId));
    body = data;
  } else {
    headers = { 'Content-Type': 'application/json' };
    body = JSON.stringify({ user_id: id, partner, content, topic_tag: topicTag, reply_to_id: replyToId });
  }
  const r = await fetch(`${API_BASE_URL}/communications/messages`, { method: 'POST', headers, body }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
  const j = await r.json();
  if (!r.ok || j.status !== 'success') throw new Error(j.message);
  return j;
}

export async function markCommunicationRead(userId: string, partner: string) { // Hàm xử lý nghiệp vụ: markCommunicationRead
  await fetch(`${API_BASE_URL}/communications/read`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ user_id: String(userId).replace('usr-', ''), partner }),
  });
}

export async function reactCommunicationMessage(
  userId: string,
  partner: string,
  messageId: number,
  emoji: string
) {
  const r = await fetch(`${API_BASE_URL}/communications/reactions`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      user_id: String(userId).replace('usr-', ''),
      partner,
      message_id: messageId,
      emoji,
    }),
  });
  const j = await r.json();
  if (!r.ok || j.status !== 'success') throw new Error(j.message);
  return Boolean(j.data?.active);
}

export function communicationFileUrl(userId: string, attachmentId: number, preview = false) { // Hàm xử lý nghiệp vụ: communicationFileUrl
  return `${API_BASE_URL}/communications/files?user_id=${String(userId).replace('usr-', '')}&id=${attachmentId}${preview ? '&preview=1' : ''}`;
}

// Kiểm tra trạng thái kết nối MySQL Backend
export async function checkBackendHealth(): Promise<{ connected: boolean; message: string; data?: any }> { // Hàm xử lý nghiệp vụ: checkBackendHealth
  try {
    const res = await fetch(`${EMS_ORIGIN}/health`, { method: 'GET', signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) throw new Error('Status not OK');
    const data = await res.json();
    return {
      connected: true,
      message: 'Kết nối thành công CSDL MySQL (aurora_db:3306)',
      data
    };
  } catch (e) {
    return {
      connected: false,
      message: 'Backend Offline - Đang sử dụng chế độ bộ nhớ cục bộ an toàn'
    };
  }
}

// 1. NHÂN SỰ & HỒ SƠ (UC02, UC03, UC04)
export async function fetchEmployees(search = '', dept = 'all'): Promise<User[]> { // Hàm xử lý nghiệp vụ: fetchEmployees
  try {
    const url = buildApiUrl('/employees');
    if (search) url.searchParams.set('search', search);
    if (dept !== 'all') url.searchParams.set('dept', dept);

    const res = await fetch(url.toString(), { signal: AbortSignal.timeout(8000), cache: 'no-store' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const localUsers = storage.getUsers();
        const cleanId = (val?: string) => String(val || '').replace('usr-', '').trim();
        const mappedUsers: User[] = json.data.map((u: any) => {
          const localMatch = localUsers.find(
            lu => cleanId(lu.id) === String(u.id) || (u.phone && lu.phone === u.phone)
          );
          const backendAvatar =
            u.avatar && !(u.avatar.startsWith('data:image/') && u.avatar.length < 300)
              ? u.avatar
              : '';
          const bestAvatar =
            localMatch?.avatar?.startsWith('data:image/')
              ? localMatch.avatar
              : backendAvatar || localMatch?.avatar || 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80';
          return {
            id: `usr-${u.id}`,
            staffCode: u.phone || u.staff_code,
            name: String(u.name || '').replace(/\s*\(Training Manager\)/i, ' (Quản lý Đào tạo)'),
            email: u.email,
            role: u.role,
            department: u.department,
            avatar: bestAvatar,
            phone: u.phone,
            joinDate: u.join_date,
            status: u.status,
            performanceScore: u.performance_score,
            bankName: u.bank_name || 'MB Bank',
            bankAccountNo: u.bank_account_no || '',
            bankAccountName: u.bank_account_name || ''
          };
        });
        localStorage.setItem('aurora_ems_users', JSON.stringify(mappedUsers)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return mappedUsers;
      }
    }
  } catch (err) {
    console.warn('[API Client] Backend offline, using storage cache for Employees');
  }
  return storage.getUsers();
}

export async function createEmployee(user: Omit<User, 'id'>, password = '8888'): Promise<User> {
  // Always update storage
  const createdLocal = storage.addUser(user);

  // Try sync to MySQL (+ tự đồng bộ sang pos_users cho POS & TMS)
  try {
    await fetch(`${API_BASE_URL}/employees`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        name: user.name,
        email: user.email,
        role: user.role,
        department: user.department,
        phone: user.phone,
        password: password || '8888',
        bank_name: 'MB Bank',
        bank_account_no: user.bankAccountNo || '',
        bank_account_name: user.bankAccountName || ''
      }),
      signal: AbortSignal.timeout(3000)
    });
  } catch (e) {
    console.warn('[API Client] Saved to local storage, backend sync pending.');
  }

  return createdLocal;
}

export async function updateEmployee(id: string, updates: Partial<User>): Promise<User | null> {
  const updatedLocal = storage.updateUser(id, updates);
  const numericId = id.replace('usr-', '');

  try {
    const res = await fetch(`${API_BASE_URL}/employees/update`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id: numericId,
        staff_code: updates.staffCode || updates.phone,
        name: updates.name,
        email: updates.email,
        role: updates.role,
        department: updates.department,
        avatar: updates.avatar,
        phone: updates.phone,
        status: updates.status,
        performance_score: updates.performanceScore,
        ...(updates.bankName !== undefined ? { bank_name: updates.bankName } : {}),
        ...(updates.bankAccountNo !== undefined ? { bank_account_no: updates.bankAccountNo } : {}),
        ...(updates.bankAccountName !== undefined ? { bank_account_name: updates.bankAccountName } : {})
      }),
      signal: AbortSignal.timeout(10000)
    });
    const json = await res.json().catch(() => null);
    if (!res.ok) {
      throw new Error(json?.message || `Máy chủ EMS từ chối cập nhật (HTTP ${res.status}).`);
    }
    if (json?.data) {
      const u = json.data;
      const fresh: User = {
        id: `usr-${u.id}`,
        staffCode: u.phone || u.staff_code,
        name: u.name,
        email: u.email,
        role: u.role,
        department: u.department,
        avatar: updates.avatar || u.avatar || 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80',
        phone: u.phone,
        joinDate: u.join_date || updates.joinDate || new Date().toISOString().split('T')[0],
        status: u.status,
        performanceScore: u.performance_score,
        bankName: u.bank_name || 'MB Bank',
        bankAccountNo: u.bank_account_no || '',
        bankAccountName: u.bank_account_name || ''
      };
      storage.updateUser(id, fresh);
      return fresh;
    }
  } catch (e) {
    if (updates.bankAccountNo !== undefined) {
      throw e;
    }
    console.warn('[API Client] Updated locally, backend sync pending.', e);
  }

  return updatedLocal;
}

export async function deleteEmployee(id: string): Promise<boolean> { // Hàm xử lý nghiệp vụ: deleteEmployee
  const deletedLocal = storage.deleteUser(id);
  const numericId = id.replace('usr-', '');

  try {
    const res = await fetch(`${API_BASE_URL}/employees/${numericId}`, {
      method: 'DELETE',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: numericId }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok || deletedLocal;
  } catch (e) {
    console.warn('[API Client] Deleted from local storage, backend sync pending.');
  }

  return deletedLocal;
}

// 2. KHÓA ĐÀO TẠO (UC05)
export async function fetchCourses(): Promise<Course[]> { // Hàm xử lý nghiệp vụ: fetchCourses
  try {
    const res = await fetch(`${API_BASE_URL}/courses`, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const localCourses = storage.getCourses();
        const mappedCourses: Course[] = json.data.map((c: any) => {
          const matched = localCourses.find(lc => lc.id === `crs-${c.id}`);
          return {
            id: `crs-${c.id}`,
            title: c.title,
            description: c.description,
            category: c.category,
            durationMinutes: c.duration_minutes,
            isCtkm: Boolean(c.is_ctkm),
            thumbnail: c.thumbnail,
            quizId: `quiz-${c.id}`,
            enrolledCount: c.enrolled_count,
            completedCount: c.completed_count,
            instructorName: c.instructorName || matched?.instructorName || 'Phạm Thu Hương',
            instructorTitle: c.instructorTitle || matched?.instructorTitle || 'Quản lý Đào tạo Aurora',
            instructorAvatar: c.instructorAvatar || matched?.instructorAvatar || 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80',
            level: c.level || matched?.level || 'Tiêu Chuẩn SOP',
            rating: c.rating || matched?.rating || 4.9,
            reviewCount: c.reviewCount || matched?.reviewCount || 45,
            modules: (c.modules && c.modules.length > 0) ? c.modules : (matched?.modules || []),
            examCheckpoints: (c.examCheckpoints && c.examCheckpoints.length > 0) ? c.examCheckpoints : (matched?.examCheckpoints || [])
          };
        });
        localStorage.setItem('aurora_ems_courses', JSON.stringify(mappedCourses)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return mappedCourses;
      }
    }
  } catch (err) {
    console.warn('[API Client] Using storage cache for Courses');
  }
  return storage.getCourses();
}

export async function saveCourseApi(course: Course, isEdit = false): Promise<{ course: Course; syncedToDb: boolean }> { // Hàm xử lý nghiệp vụ: saveCourseApi
  const payload = {
    title: course.title,
    description: course.description,
    category: course.category,
    duration_minutes: course.durationMinutes,
    is_ctkm: course.isCtkm,
    thumbnail: course.thumbnail,
    level: course.level,
    instructorName: course.instructorName,
    instructorTitle: course.instructorTitle,
    instructorAvatar: course.instructorAvatar,
    modules: course.modules,
    examCheckpoints: course.examCheckpoints,
    rating: course.rating,
    reviewCount: course.reviewCount,
  };

  try {
    const numericId = parseInt(String(course.id).replace('crs-', ''), 10);
    const shouldUpdate = isEdit && !isNaN(numericId) && numericId > 0 && numericId < 1000000000;
    const url = shouldUpdate ? `${API_BASE_URL}/courses/${numericId}` : `${API_BASE_URL}/courses`;
    const res = await fetch(url, {
      method: shouldUpdate ? 'PUT' : 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(4000),
    });

    if (res.ok) {
      const json = await res.json();
      const dbId = json.id || numericId;
      const persistedCourse: Course = {
        ...course,
        id: `crs-${dbId}`,
        quizId: course.quizId && !course.quizId.includes(String(Date.now()).slice(0, 5)) ? course.quizId : `quiz-${dbId}`,
      };
      storage.saveCourse(persistedCourse);
      return { course: persistedCourse, syncedToDb: true };
    }
  } catch (err) {
    console.warn('[API Client] Save course offline fallback:', err);
  }

  storage.saveCourse(course);
  return { course, syncedToDb: false };
}

export interface SyncedPayrollRecord {
  month_key: string;
  user_id: string;
  status: 'draft' | 'approved' | 'paid';
  paid_by?: string | null;
  paid_at?: string | null;
}

export async function fetchMonthlyPayrollsApi(monthKey: string): Promise<SyncedPayrollRecord[]> { // Hàm xử lý nghiệp vụ: fetchMonthlyPayrollsApi
  try {
    const res = await fetch(`${API_BASE_URL}/payrolls?month=${encodeURIComponent(monthKey)}`, {
      signal: AbortSignal.timeout(4000),
    });
    if (!res.ok) return [];
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return [];
  }
}

export async function syncMonthlyPayrollsApi(
  monthKey: string,
  items: Array<{
    userId: string;
    staffCode: string;
    userName: string;
    department: string;
    totalShifts: number;
    totalHours: number;
    hourlyRate: number;
    baseWageTotal: number;
    premiumAndOt: number;
    totalAllowancesAndBonuses: number;
    totalPenalties: number;
    manualBonus: number;
    manualDeduction: number;
    totalNetWage: number;
    status: 'draft' | 'approved' | 'paid';
  }>,
  submittedBy = 'Quản lý EMS'
): Promise<boolean> {
  try {
    const res = await fetch(`${API_BASE_URL}/payrolls/sync`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ month: monthKey, items, submitted_by: submittedBy }),
      signal: AbortSignal.timeout(15000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export async function deleteCourseApi(id: string): Promise<boolean> { // Hàm xử lý nghiệp vụ: deleteCourseApi
  storage.deleteCourse(id);
  const numericId = parseInt(String(id).replace('crs-', ''), 10);
  if (!isNaN(numericId) && numericId > 0 && numericId < 1000000000) {
    try {
      const res = await fetch(`${API_BASE_URL}/courses/${numericId}`, {
        method: 'DELETE',
        signal: AbortSignal.timeout(4000),
      });
      return res.ok;
    } catch (err) {
      console.warn('[API Client] Delete course offline fallback:', err);
    }
  }
  return false;
}

export async function saveQuizApi(quiz: Quiz): Promise<{ quiz: Quiz; syncedToDb: boolean }> { // Hàm xử lý nghiệp vụ: saveQuizApi
  const numericCourseId = parseInt(String(quiz.courseId).replace('crs-', ''), 10);
  if (!isNaN(numericCourseId) && numericCourseId > 0 && numericCourseId < 1000000000) {
    try {
      const res = await fetch(`${API_BASE_URL}/quizzes`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          course_id: numericCourseId,
          title: quiz.title,
          pass_score: quiz.passScore,
          duration_minutes: quiz.durationMinutes,
          is_ctkm: quiz.isCtkm,
          questions: quiz.questions,
        }),
        signal: AbortSignal.timeout(4000),
      });
      if (res.ok) {
        const json = await res.json();
        let persistedQuiz: Quiz = {
          ...quiz,
          id: json.id ? `quiz-${json.id}` : quiz.id,
        };
        // Read back database question IDs; quiz attempts submit answers keyed by these IDs.
        // Keeping temporary AI IDs here would make valid attempts score as zero on the server.
        const refreshedQuizzes = await fetchQuizzes();
        const databaseQuiz = refreshedQuizzes.find(item => item.id === persistedQuiz.id);
        if (databaseQuiz) persistedQuiz = { ...databaseQuiz, courseTitle: quiz.courseTitle };
        storage.saveQuiz(persistedQuiz);
        return { quiz: persistedQuiz, syncedToDb: true };
      }
    } catch (err) {
      console.warn('[API Client] Save quiz offline fallback:', err);
    }
  }

  storage.saveQuiz(quiz);
  return { quiz, syncedToDb: false };
}

// 3. BÀI KIỂM TRA ĐÁNH GIÁ (UC06, UC08)
export async function fetchQuizzes(): Promise<Quiz[]> { // Hàm xử lý nghiệp vụ: fetchQuizzes
  try {
    const res = await fetch(`${API_BASE_URL}/quizzes`, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const mappedQuizzes: Quiz[] = json.data.map((q: any) => ({
          id: `quiz-${q.id}`,
          courseId: `crs-${q.course_id}`,
          courseTitle: q.course_title,
          title: q.title,
          passScore: q.pass_score,
          durationMinutes: q.duration_minutes,
          isCtkm: Boolean(q.is_ctkm),
          questions: (q.questions || []).map((qt: any) => ({
            id: `q-${qt.id}`,
            questionText: qt.question_text,
            options: qt.options,
            correctAnswerIndex: qt.correct_answer_index,
            explanation: qt.explanation
          }))
        }));
        localStorage.setItem('aurora_ems_quizzes', JSON.stringify(mappedQuizzes)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return mappedQuizzes;
      }
    }
  } catch (err) {
    console.warn('[API Client] Using storage cache for Quizzes');
  }
  return storage.getQuizzes();
}

export async function submitQuizAttemptApi(
  quizId: string, 
  answers: Record<string, number>, 
  userId: string | number = 2,
  certCode?: string,
  score?: number
): Promise<{ score: number; passed: boolean; certificateCode?: string }> {
  const numericQuizId = parseInt(String(quizId).replace('quiz-', '')) || 1;
  const numericUserId = typeof userId === 'string' ? (parseInt(userId.replace('usr-', '')) || 2) : userId;

  try {
    const res = await fetch(`${API_BASE_URL}/quizzes/${numericQuizId}/attempt`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ 
        answers, 
        user_id: numericUserId,
        certificate_code: certCode,
        score
      }),
      signal: AbortSignal.timeout(3000)
    });
    if (res.ok) {
      const json = await res.json();
      return {
        score: json.score,
        passed: json.passed,
        certificateCode: json.certificate_code
      };
    }
  } catch (e) {
    console.warn('[API Client] Offline submission calculation');
  }

  // Fallback calculate
  return { 
    score: score ?? 90, 
    passed: (score ?? 90) >= 80, 
    certificateCode: certCode || `AURORA-CERT-2026-${Math.floor(10000 + Math.random() * 90000)}` 
  };
}

// 4. CHỨNG CHỈ ĐIỆN TỬ (UC07)
export async function saveCertificateApi(cert: Certificate): Promise<boolean> { // Hàm xử lý nghiệp vụ: saveCertificateApi
  try {
    const numUserId = parseInt(String(cert.userId).replace('usr-', ''), 10);
    const numCourseId = parseInt(String(cert.courseId).replace('crs-', ''), 10);
    // Never attach an offline/synthetic course certificate to default course 1.
    if (!Number.isInteger(numUserId) || numUserId <= 0 || !Number.isInteger(numCourseId) || numCourseId <= 0) return false;

    const res = await fetch(`${API_BASE_URL}/certificates`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: numUserId,
        course_id: numCourseId,
        certificate_code: cert.certificateCode,
        score: cert.score,
        qr_code_url: cert.qrCodeUrl,
        issued_at: cert.issuedAt
      }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    console.warn('[API Client] Offline certificate sync fallback');
    return false;
  }
}

export async function fetchCertificates(userId?: string): Promise<Certificate[]> { // Hàm xử lý nghiệp vụ: fetchCertificates
  try {
    let url = `${API_BASE_URL}/certificates`;
    if (userId) {
      const numUserId = parseInt(userId.replace('usr-', ''));
      if (numUserId) url += `?user_id=${numUserId}`;
    }

    const res = await fetch(url, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const mappedCerts: Certificate[] = json.data.map((c: any) => ({
          id: `cert-${c.id}`,
          userId: `usr-${c.user_id}`,
          userName: c.user_name,
          userStaffCode: (c.phone || c.user_phone) || (c.user_staff_code && !c.user_staff_code.startsWith('AR-') ? c.user_staff_code : (c.phone || c.user_phone || '0395852972')),
          courseId: `crs-${c.course_id}`,
          courseTitle: c.course_title,
          certificateCode: c.certificate_code,
          issuedAt: c.issued_at,
          score: c.score,
          qrCodeUrl: c.qr_code_url
        }));

        // Hợp nhất (merge) an toàn giữa server và client storage:
        const localCerts = storage.getCertificates();
        const mergedMap = new Map<string, Certificate>();

        // Nạp chứng chỉ từ MySQL
        mappedCerts.forEach(c => mergedMap.set(c.certificateCode, c));

        // Giữ lại các chứng chỉ trong local chưa kịp đồng bộ
        localCerts.forEach(c => {
          if (!mergedMap.has(c.certificateCode)) {
            mergedMap.set(c.certificateCode, c);
          }
        });

        const finalCerts = Array.from(mergedMap.values());
        localStorage.setItem('aurora_ems_certificates', JSON.stringify(finalCerts)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return finalCerts;
      }
    }
  } catch (e) {
    console.warn('[API Client] Using storage cache for Certificates');
  }
  return storage.getCertificates();
}

// 5. CA LÀM VIỆC & PHÂN LỊCH BẰNG AI (UC09, UC10, UC11)
export async function fetchShifts(): Promise<Shift[]> { // Hàm xử lý nghiệp vụ: fetchShifts
  try {
    const res = await fetch(`${API_BASE_URL}/shifts`, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        return json.data.map((s: any) => ({
          id: `shift-${s.id}`,
          name: s.name,
          startTime: s.start_time.slice(0, 5),
          endTime: s.end_time.slice(0, 5),
          code: s.code,
          color: s.color
        }));
      }
    }
  } catch (e) {}
  return [
    { id: 'shift-1', name: 'Ca Sáng (08:00 - 16:00)', startTime: '08:00', endTime: '16:00', code: 'SH1', color: '#06b6d4' },
    { id: 'shift-2', name: 'Ca Chiều (15:30 - 23:00)', startTime: '15:30', endTime: '23:00', code: 'SH2', color: '#f59e0b' },
    { id: 'shift-3', name: 'Ca Đêm / Suất Chiếu Muộn (22:00 - 02:00)', startTime: '22:00', endTime: '02:00', code: 'SH3', color: '#8b5cf6' },
  ];
}

// 5.1. LẤY DANH SÁCH NGUYỆN VỌNG ĐĂNG KÝ CA (UC09, UC11)
export async function fetchShiftRegistrations(userId?: string, date?: string): Promise<ShiftRegistration[]> { // Hàm xử lý nghiệp vụ: fetchShiftRegistrations
  try {
    const url = buildApiUrl('/shifts/registrations');
    if (userId) {
      const numUserId = parseInt(userId.replace('usr-', ''));
      if (numUserId) url.searchParams.set('user_id', numUserId.toString());
    }
    if (date) url.searchParams.set('date', date);

    const res = await fetch(url.toString(), { signal: AbortSignal.timeout(8000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const mapped: ShiftRegistration[] = json.data.map((r: any) => ({
          id: `reg-${r.id}`,
          userId: `usr-${r.user_id}`,
          userName: r.user_name,
          date: r.date,
          shiftId: `shift-${r.shift_id}`,
          status: r.status,
          submittedAt: r.created_at ? r.created_at.split(' ')[0] : new Date().toISOString().split('T')[0]
        }));
        const localRegs = storage.getShiftRegistrations();
        const cleanId = (id: string) => String(id).replace('usr-', '').trim();
        const cleanShift = (s: string) => String(s).replace('shift-', '').trim();
        const mergedMap = new Map<string, ShiftRegistration>();

        mapped.forEach(r => {
          const key = `${cleanId(r.userId)}_${r.date}_${cleanShift(r.shiftId)}`;
          mergedMap.set(key, r);
        });

        localRegs.forEach(lr => {
          const key = `${cleanId(lr.userId)}_${lr.date}_${cleanShift(lr.shiftId)}`;
          const existing = mergedMap.get(key);
          if (!existing) {
            mergedMap.set(key, lr);
          } else if (lr.status !== 'pending' && existing.status === 'pending') {
            mergedMap.set(key, { ...existing, status: lr.status });
          }
        });

        const mergedList = Array.from(mergedMap.values());
        localStorage.setItem('aurora_ems_registrations', JSON.stringify(mergedList)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return mergedList;
      }
    }
  } catch (e) {
    console.warn('[API Client] Using storage cache for Shift Registrations');
  }
  return storage.getShiftRegistrations();
}

// 5.2. ĐĂNG KÝ NGUYỆN VỌNG CA LÀM VIỆC (UC09)
export async function registerShiftPreference(userId: string, shiftId: string, date: string, forceOverride?: boolean): Promise<boolean> { // Hàm xử lý nghiệp vụ: registerShiftPreference
  const numUserId = parseInt(userId.replace('usr-', '')) || 2;
  const numShiftId = parseInt(shiftId.replace('shift-', '')) || 1;

  try {
    const res = await fetch(`${API_BASE_URL}/shifts/register`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: numUserId,
        shift_id: numShiftId,
        date,
        force_override: !!forceOverride
      }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    return false;
  }
}

// 5.3. HỦY NGUYỆN VỌNG ĐĂNG KÝ CA LÀM VIỆC (UC09)
export async function cancelShiftRegistration(userId: string, shiftId: string, date: string, forceOverride?: boolean): Promise<boolean> { // Hàm xử lý nghiệp vụ: cancelShiftRegistration
  const numUserId = parseInt(userId.replace('usr-', '')) || 2;
  const numShiftId = parseInt(shiftId.replace('shift-', '')) || 1;

  try {
    const res = await fetch(`${API_BASE_URL}/shifts/register/cancel`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: numUserId,
        shift_id: numShiftId,
        date,
        force_override: !!forceOverride
      }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    return false;
  }
}

// 5.4. LẤY LỊCH LÀM VIỆC CHÍNH THỨC (UC10, UC11)
export async function fetchWorkSchedules(date?: string): Promise<WorkSchedule[]> { // Hàm xử lý nghiệp vụ: fetchWorkSchedules
  try {
    const url = buildApiUrl('/schedules');
    if (date) url.searchParams.set('date', date);

    const res = await fetch(url.toString(), { signal: AbortSignal.timeout(8000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const mappedSchedules: WorkSchedule[] = json.data.map((s: any) => ({
          id: `sch-${s.id}`,
          userId: `usr-${s.user_id}`,
          userName: s.user_name,
          staffCode: s.staff_code,
          userAvatar: s.user_avatar || 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80',
          department: s.department,
          date: s.date,
          shiftId: `shift-${s.shift_id}`,
          shiftName: s.shift_name,
          location: s.location,
          status: s.status,
          assignedBy: s.assigned_by
        }));
        const localSchedules = storage.getWorkSchedules();
        const cleanId = (id: string) => String(id).replace('usr-', '').trim();
        const cleanShift = (s: string) => String(s).replace('shift-', '').trim();
        const mergedMap = new Map<string, WorkSchedule>();

        mappedSchedules.forEach(s => {
          mergedMap.set(`${cleanId(s.userId)}_${s.date}_${cleanShift(s.shiftId)}`, s);
        });

        localSchedules.forEach(ls => {
          mergedMap.set(`${cleanId(ls.userId)}_${ls.date}_${cleanShift(ls.shiftId)}`, ls);
        });

        const mergedSchedules = storage.syncApprovedRegistrationsToSchedules(
          undefined,
          Array.from(mergedMap.values())
        );
        localStorage.setItem('aurora_ems_schedules', JSON.stringify(mergedSchedules)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return mergedSchedules;
      }
    }
  } catch (e) {
    console.warn('[API Client] Using storage cache for Schedules');
  }
  return storage.syncApprovedRegistrationsToSchedules();
}

// 5.5. AI TỰ ĐỘNG XẾP LỊCH TỐI ƯU DỰA TRÊN NGUYỆN VỌNG (UC11)
// Hỗ trợ xếp 1 ngày hoặc cả tuần, kèm seed để đổi phương án khi bấm tối ưu lại
export async function triggerAiAutoScheduler(dateOrDates: string | string[], seed?: number): Promise<{ success: boolean; data?: any }> { // Hàm xử lý nghiệp vụ: triggerAiAutoScheduler
  try {
    const payload: any = {};
    if (Array.isArray(dateOrDates)) {
      payload.dates = dateOrDates;
    } else {
      payload.date = dateOrDates;
    }
    if (seed !== undefined) {
      payload.seed = seed;
    }

    const res = await fetch(`${API_BASE_URL}/shifts/auto-schedule`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(6000)
    });
    if (res.ok) {
      const json = await res.json();
      return { success: true, data: json };
    }
  } catch (e) {
    console.warn('[API Client] AI auto schedule error:', e);
  }
  return { success: false };
}

// 5.5.1. QUẢN LÝ TINH CHỈNH THỦ CÔNG 1 CA LÀM VIỆC
export async function assignWorkSchedule(params: {  // Hàm xử lý nghiệp vụ: assignWorkSchedule
  userId: string; 
  shiftId: string; 
  date: string; 
  location: string; 
  managerName?: string 
}): Promise<{ success: boolean; message: string; id?: number }> {
  try {
    const res = await fetch(`${API_BASE_URL}/schedules/assign`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: params.userId,
        shift_id: params.shiftId,
        date: params.date,
        location: params.location,
        manager_name: params.managerName || 'Quản lý Phạm Thu Hương (Đã Tinh Chỉnh Thủ Công)'
      }),
      signal: AbortSignal.timeout(3500)
    });
    if (res.ok) {
      const json = await res.json();
      return { success: true, message: json.message || 'Đã lưu phân công', id: json.id };
    }
  } catch (e) {
    console.warn('[API Client] assignWorkSchedule error:', e);
  }
  return { success: false, message: 'Lỗi kết nối máy chủ' };
}

// 5.5.2. QUẢN LÝ XÓA / CHO NGHỈ CA PHÂN CÔNG
export async function deleteWorkScheduleApi(params: {  // Hàm xử lý nghiệp vụ: deleteWorkScheduleApi
  id?: string | number; 
  userId?: string; 
  date?: string 
}): Promise<{ success: boolean }> {
  try {
    const res = await fetch(`${API_BASE_URL}/schedules/delete`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id: params.id,
        user_id: params.userId,
        date: params.date
      }),
      signal: AbortSignal.timeout(3000)
    });
    return { success: res.ok };
  } catch {
    return { success: false };
  }
}

// 5.6. XUẤT BẢN & PHÊ DUYỆT LỊCH LÀM VIỆC CHÍNH THỨC (UC11 -> UC10)
export async function publishWorkSchedules(schedules: WorkSchedule[], date: string, managerName?: string): Promise<boolean> { // Hàm xử lý nghiệp vụ: publishWorkSchedules
  try {
    const res = await fetch(`${API_BASE_URL}/schedules/publish`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        date,
        schedules,
        manager_name: managerName || 'Phạm Thu Hương (Quản lý Đào tạo & Nhân sự)'
      }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    return false;
  }
}

export async function publishMonthlySchedulesApi(
  schedules: WorkSchedule[],
  replaceDates: string[],
  managerName = 'Quản lý EMS'
): Promise<boolean> {
  try {
    const res = await fetch(`${API_BASE_URL}/schedules/publish`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        schedules,
        replace_dates: replaceDates,
        manager_name: managerName,
      }),
      signal: AbortSignal.timeout(8000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export async function fetchPlannerGateApi(): Promise<'open' | 'locked' | null> { // Hàm xử lý nghiệp vụ: fetchPlannerGateApi
  try {
    const res = await fetch(`${API_BASE_URL}/planner/gate`, { signal: AbortSignal.timeout(3000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) return null;
    const json = await res.json();
    return json.gate === 'locked' ? 'locked' : 'open';
  } catch {
    return null;
  }
}

export async function setPlannerGateApi(gate: 'open' | 'locked'): Promise<boolean> { // Hàm xử lý nghiệp vụ: setPlannerGateApi
  try {
    const res = await fetch(`${API_BASE_URL}/planner/gate`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ gate }),
      signal: AbortSignal.timeout(3000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export async function fetchAvailabilitiesApi(): Promise<Array<{ // Hàm xử lý nghiệp vụ: fetchAvailabilitiesApi
  userId: string;
  userName: string;
  month: string;
  weekly: Record<number, string[]>;
  blockedDates: string[];
  updatedAt: string;
}> | null> {
  try {
    const res = await fetch(`${API_BASE_URL}/planner/availabilities`, { signal: AbortSignal.timeout(4000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) return null;
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return null;
  }
}

export async function saveAvailabilityApi(av: { // Hàm xử lý nghiệp vụ: saveAvailabilityApi
  userId: string;
  userName: string;
  month: string;
  weekly: Record<number, string[]>;
  blockedDates: string[];
}): Promise<boolean> {
  try {
    const res = await fetch(`${API_BASE_URL}/planner/availabilities`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(av),
      signal: AbortSignal.timeout(4000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export async function fetchSwapRequestsApi(): Promise<any[] | null> { // Hàm xử lý nghiệp vụ: fetchSwapRequestsApi
  try {
    const res = await fetch(`${API_BASE_URL}/planner/swaps`, { signal: AbortSignal.timeout(4000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) return null;
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return null;
  }
}

export async function upsertSwapRequestApi(swap: Record<string, any>): Promise<boolean> { // Hàm xử lý nghiệp vụ: upsertSwapRequestApi
  try {
    const res = await fetch(`${API_BASE_URL}/planner/swaps`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(swap),
      signal: AbortSignal.timeout(4000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export async function fetchChatMessagesApi(): Promise<any[] | null> { // Hàm xử lý nghiệp vụ: fetchChatMessagesApi
  try {
    const res = await fetch(`${API_BASE_URL}/chat/messages`, { signal: AbortSignal.timeout(4000) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) return null;
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return null;
  }
}

export async function syncChatMessageApi(msg: Record<string, any>): Promise<boolean> { // Hàm xử lý nghiệp vụ: syncChatMessageApi
  try {
    const res = await fetch(`${API_BASE_URL}/chat/messages`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(msg),
      signal: AbortSignal.timeout(4000),
    });
    return res.ok;
  } catch {
    return false;
  }
}

export interface LivePromotionItem {
  id: number;
  promotion_code: string;
  name: string;
  discount_type: string;
  discount_value: string | number;
  start_date?: string | null;
  end_date?: string | null;
  description?: string | null;
  badge_text?: string | null;
  category?: string | null;
  approval_status?: string | null;
  status?: string | null;
  publication_status?: string | null;
  has_training_course?: boolean;
  training_course_id?: string | null;
}

export async function fetchLivePromotionsApi(): Promise<LivePromotionItem[]> { // Hàm xử lý nghiệp vụ: fetchLivePromotionsApi
  try {
    const res = await fetch(`${API_BASE_URL}/integrations/live-promotions`, { signal: AbortSignal.timeout(8000), cache: 'no-store' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (!res.ok) return [];
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return [];
  }
}

export interface KpiRankingRow {
  userId: string;
  staffCode: string;
  name: string;
  department: string;
  avatar: string;
  totalShifts: number;
  lateCount: number;
  absentCount: number;
  certCount: number;
  posOrders: number;
  posRevenue: number;
  attendanceScore: number;
  trainingScore: number;
  opsScore: number;
  totalScore: number;
  grade: 'S' | 'A' | 'B' | 'C';
}

export async function fetchKpiRankingApi(month: string): Promise<KpiRankingRow[]> { // Hàm xử lý nghiệp vụ: fetchKpiRankingApi
  try {
    const res = await fetch(`${API_BASE_URL}/kpi/ranking?month=${encodeURIComponent(month)}`, {
      signal: AbortSignal.timeout(4000),
    });
    if (!res.ok) return [];
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return [];
  }
}

export async function syncKpiScoresApi(month: string): Promise<KpiRankingRow[] | null> { // Hàm xử lý nghiệp vụ: syncKpiScoresApi
  try {
    const res = await fetch(`${API_BASE_URL}/kpi/sync-scores`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ month }),
      signal: AbortSignal.timeout(5000),
    });
    if (!res.ok) return null;
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return null;
  }
}

export async function generateKpiAiReviewApi(month: string): Promise<string | null> { // Hàm xử lý nghiệp vụ: generateKpiAiReviewApi
  try {
    const res = await fetch(`${API_BASE_URL}/kpi/ai-review`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ month }),
      signal: AbortSignal.timeout(25000),
    });
    if (!res.ok) return null;
    const json = await res.json();
    return typeof json.review === 'string' ? json.review : null;
  } catch {
    return null;
  }
}

export async function aiAuditPayrollApi(payload: { // Hàm xử lý nghiệp vụ: aiAuditPayrollApi
  monthName: string;
  totalEmployees: number;
  totalFund: number;
  totalHours: number;
  totalPenalties: number;
  totalOt: number;
  highlights: string[];
}): Promise<string | null> {
  try {
    const res = await fetch(`${API_BASE_URL}/ai/payroll-audit`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(25000),
    });
    if (!res.ok) return null;
    const json = await res.json();
    return typeof json.audit === 'string' ? json.audit : null;
  } catch {
    return null;
  }
}

export async function aiAdviceExceptionApi(payload: { // Hàm xử lý nghiệp vụ: aiAdviceExceptionApi
  userId: string;
  userName: string;
  typeTitle: string;
  targetDate: string;
  reason: string;
  hasProof: boolean;
}): Promise<string | null> {
  try {
    const res = await fetch(`${API_BASE_URL}/ai/exception-advice`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(25000),
    });
    if (!res.ok) return null;
    const json = await res.json();
    return typeof json.advice === 'string' ? json.advice : null;
  } catch {
    return null;
  }
}

export async function aiDraftChatMessageApi(payload: { // Hàm xử lý nghiệp vụ: aiDraftChatMessageApi
  senderRole: string;
  senderName: string;
  topic?: string;
  recentContext?: string;
  isGroup?: boolean;
}): Promise<string | null> {
  try {
    const res = await fetch(`${API_BASE_URL}/ai/chat-draft`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(20000),
    });
    if (!res.ok) return null;
    const json = await res.json();
    return typeof json.draft === 'string' ? json.draft : null;
  } catch {
    return null;
  }
}

// 5.7. QUẢN LÝ DUYỆT TỪNG NGUYỆN VỌNG ĐĂNG KÝ CA (UC09 -> UC11)
export async function approveShiftRegistration(regId: string, location?: string): Promise<{ success: boolean; message: string }> { // Hàm xử lý nghiệp vụ: approveShiftRegistration
  const numId = parseInt(regId.replace('reg-', '')) || 1;
  try {
    const res = await fetch(`${API_BASE_URL}/shifts/registrations/${numId}/approve`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ location }),
      signal: AbortSignal.timeout(3000)
    });
    const json = await res.json();
    return { success: res.ok, message: json.message || 'Đã duyệt ca' };
  } catch (e) {
    return { success: false, message: 'Lỗi kết nối máy chủ' };
  }
}

// 5.8. QUẢN LÝ TỪ CHỐI NGUYỆN VỌNG ĐĂNG KÝ CA
export async function rejectShiftRegistration(regId: string, reason?: string): Promise<{ success: boolean; message: string }> { // Hàm xử lý nghiệp vụ: rejectShiftRegistration
  const numId = parseInt(regId.replace('reg-', '')) || 1;
  try {
    const res = await fetch(`${API_BASE_URL}/shifts/registrations/${numId}/reject`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason }),
      signal: AbortSignal.timeout(3000)
    });
    const json = await res.json();
    return { success: res.ok, message: json.message || 'Đã từ chối ca' };
  } catch (e) {
    return { success: false, message: 'Lỗi kết nối máy chủ' };
  }
}

// 5.9. QUẢN LÝ DUYỆT TẤT CẢ NGUYỆN VỌNG ĐANG CHỜ
export async function approveAllShiftRegistrations(date?: string): Promise<{ success: boolean; message: string }> { // Hàm xử lý nghiệp vụ: approveAllShiftRegistrations
  try {
    const res = await fetch(`${API_BASE_URL}/shifts/registrations/approve-all`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ date }),
      signal: AbortSignal.timeout(4000)
    });
    const json = await res.json();
    return { success: res.ok, message: json.message || 'Đã duyệt toàn bộ ca' };
  } catch (e) {
    return { success: false, message: 'Lỗi kết nối máy chủ' };
  }
}

// 6. CHẤM CÔNG & XỬ LÝ ĐƠN (UC12, UC13)
export async function saveAttendanceApi(att: Attendance): Promise<boolean> { // Hàm xử lý nghiệp vụ: saveAttendanceApi
  const numericUserId = parseInt(String(att.userId).replace('usr-', '')) || 2;
  try {
    const res = await fetch(`${API_BASE_URL}/attendances`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: numericUserId,
        date: att.date,
        check_in: att.checkIn,
        check_out: att.checkOut,
        status: att.status,
        hours_worked: att.hoursWorked,
        note: att.note
      }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    return false;
  }
}

const attendanceExceptionSubmissions = new Map<string, Promise<boolean>>();

export async function submitAttendanceExceptionApi(exc: Omit<AttendanceException, 'id'>): Promise<boolean> { // Hàm xử lý nghiệp vụ: submitAttendanceExceptionApi
  const numericUserId = parseInt(String(exc.userId).replace('usr-', '')) || 2;
  const requestKey = [numericUserId, exc.type, exc.targetDate, exc.reason.trim(), exc.submittedAt].join('|');
  const inFlight = attendanceExceptionSubmissions.get(requestKey);
  if (inFlight) return inFlight;

  const request = (async () => { // Hàm xử lý sự kiện / nghiệp vụ: request
    try {
      const res = await fetch(`${API_BASE_URL}/attendance-exceptions`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        user_id: numericUserId,
        type: exc.type,
        type_title: exc.typeTitle,
        reason: exc.reason,
        target_date: exc.targetDate,
        proof_image: exc.proofImage,
      }),
      signal: AbortSignal.timeout(8000)
      });
      if (!res.ok) return false;
      const result = await res.json().catch(() => null);
      if (result?.id) storage.reconcileAttendanceException(exc, result.id);
      return true;
    } catch {
      return false;
    }
  })();
  attendanceExceptionSubmissions.set(requestKey, request);
  try {
    return await request;
  } finally {
    attendanceExceptionSubmissions.delete(requestKey);
  }
}

export async function fetchAttendances(): Promise<Attendance[]> { // Hàm xử lý nghiệp vụ: fetchAttendances
  try {
    const res = await fetch(`${API_BASE_URL}/attendances`, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const backendMapped: Attendance[] = json.data.map((a: any) => ({
          id: `att-${a.id}`,
          userId: `usr-${a.user_id}`,
          userName: a.user_name,
          staffCode: a.staff_code,
          date: a.date,
          checkIn: a.check_in ? a.check_in.slice(0, 5) : undefined,
          checkOut: a.check_out ? a.check_out.slice(0, 5) : undefined,
          status: a.status,
          hoursWorked: parseFloat(a.hours_worked) || 8.0,
          note: a.note
        }));

        const localRecords = storage.getAttendances();
        const cleanId = (id?: string) => String(id || '').replace('usr-', '').trim();
        const cleanShift = (s?: string) => String(s || '1').replace('shift-', '').trim();
        const userKeyOf = (r: Attendance) =>
          r.userName ? r.userName.toLowerCase().trim() : cleanId(r.userId);
        const mergedMap = new Map<string, Attendance>();
        const localUserDates = new Set(
          localRecords.map(l => `${userKeyOf(l)}_${l.date}`)
        );

        for (const b of backendMapped) {
          if (b.checkIn === '15:15' && b.checkOut === '15:33') continue;
          const userDateKey = `${userKeyOf(b)}_${b.date}`;
          if (localUserDates.has(userDateKey)) continue;
          const key = `${userDateKey}_${cleanShift(b.shiftId)}`;
          mergedMap.set(key, b);
        }

        for (const l of localRecords) {
          const key = `${userKeyOf(l)}_${l.date}_${cleanShift(l.shiftId)}`;
          mergedMap.set(key, l);
        }

        const merged = Array.from(mergedMap.values());
        merged.sort((a, b) => (b.date || '').localeCompare(a.date || ''));
        localStorage.setItem('aurora_ems_attendance', JSON.stringify(merged)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return storage.getAttendances();
      }
    }
  } catch (e) {
    console.warn('[API Client] Using storage cache for Attendances');
  }
  return storage.getAttendances();
}

export async function fetchAttendanceExceptions(): Promise<AttendanceException[]> { // Hàm xử lý nghiệp vụ: fetchAttendanceExceptions
  try {
    const res = await fetch(`${API_BASE_URL}/attendance-exceptions`, { signal: AbortSignal.timeout(2500) }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
    if (res.ok) {
      const json = await res.json();
      if (json.data && Array.isArray(json.data)) {
        const backendMapped: AttendanceException[] = json.data.map((e: any) => ({
          id: `exc-${e.id}`,
          userId: `usr-${e.user_id}`,
          userName: e.user_name,
          staffCode: e.staff_code,
          type: e.type,
          typeTitle: e.type_title,
          reason: e.reason,
          targetDate: e.target_date,
          status: e.status,
          submittedAt: e.created_at,
          reviewedBy: e.reviewed_by,
          reviewComment: e.review_comment
        }));

        const localList = storage.getAttendanceExceptions();
        const mergedMap = new Map<string, AttendanceException>();
        const cleanId = (value: string) => String(value || '').replace(/^usr-/, '').trim();
        const minuteKey = (value: string) => { // Hàm xử lý sự kiện / nghiệp vụ: minuteKey
          const iso = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
          if (iso) return `${iso[1]}-${iso[2]}-${iso[3]}T${iso[4]}:${iso[5]}`;
          const dmy = String(value || '').match(/^(\d{2})\/(\d{2})\/(\d{4})\s+(\d{2}):(\d{2})/);
          if (dmy) return `${dmy[3]}-${dmy[2]}-${dmy[1]}T${dmy[4]}:${dmy[5]}`;
          return String(value || '').slice(0, 16);
        };
        const identityKey = (item: AttendanceException) => [
          cleanId(item.userId), item.type, item.targetDate, item.reason.trim().toLocaleLowerCase(), minuteKey(item.submittedAt),
        ].join('|');

        for (const b of backendMapped) {
          const key = identityKey(b);
          if (!mergedMap.has(key)) mergedMap.set(key, b);
        }
        for (const l of localList) {
          const key = identityKey(l);
          const existing = mergedMap.get(key);
          if (!existing) {
            mergedMap.set(key, l);
          } else if (l.status !== 'pending' && existing.status === 'pending') {
            mergedMap.set(key, { ...existing, status: l.status, reviewedBy: l.reviewedBy, reviewComment: l.reviewComment });
          }
        }

        const merged = Array.from(mergedMap.values());
        merged.sort((a, b) => (b.submittedAt || '').localeCompare(a.submittedAt || ''));
        localStorage.setItem('aurora_ems_exceptions', JSON.stringify(merged)); // Lưu dữ liệu tạm vào localStorage trình duyệt
        return merged;
      }
    }
  } catch (e) {
    console.warn('[API Client] Using storage cache for Attendance Exceptions');
  }
  return storage.getAttendanceExceptions();
}

export async function handleExceptionActionApi(id: string, action: 'approved' | 'rejected', comment?: string): Promise<boolean> { // Hàm xử lý nghiệp vụ: handleExceptionActionApi
  const numericId = parseInt(id.replace('exc-', '')) || 1;
  try {
    const res = await fetch(`${API_BASE_URL}/attendance-exceptions/${numericId}/action`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action, comment }),
      signal: AbortSignal.timeout(3000)
    });
    return res.ok;
  } catch (e) {
    return false;
  }
}

