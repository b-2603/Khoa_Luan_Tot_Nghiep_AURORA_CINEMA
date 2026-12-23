/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/App.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import React, { useState, useEffect, useRef } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Home, Clock, Calendar, MessageSquare, Users } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { User } from './types'; // Nạp các kiểu dữ liệu TypeScript dùng chung trong phân hệ
import { getCurrentUser, logoutUser, getSessionBootTs, setSessionBootTs } from './services/storage'; // Nạp hàm đọc/lưu bộ nhớ tạm trình duyệt (localStorage)
import { API_BASE_URL } from './services/apiClient'; // Nạp các hàm gọi API kết nối sang máy chủ Backend PHP
import { Navbar } from './components/Navbar'; // Nạp module/thành phần từ ./components/Navbar
import { Sidebar, NavTab } from './components/Sidebar'; // Nạp module/thành phần từ ./components/Sidebar
import { OpenAiKeyModal } from './components/OpenAiKeyModal'; // Nạp module/thành phần từ ./components/OpenAiKeyModal
import { MascotAssistantWidget } from './components/MascotAssistantWidget'; // Nạp module/thành phần từ ./components/MascotAssistantWidget

// Pages
import { LoginPage } from './pages/LoginPage'; // Nạp module/thành phần từ ./pages/LoginPage
import { DashboardPage } from './pages/DashboardPage'; // Nạp module/thành phần từ ./pages/DashboardPage
import { ProfilePage } from './pages/ProfilePage'; // Nạp module/thành phần từ ./pages/ProfilePage
import { EmployeesPage } from './pages/EmployeesPage'; // Nạp module/thành phần từ ./pages/EmployeesPage
import { CreateEmployeePage } from './pages/CreateEmployeePage'; // Nạp module/thành phần từ ./pages/CreateEmployeePage
import { CoursesPage } from './pages/CoursesPage'; // Nạp module/thành phần từ ./pages/CoursesPage
import { QuizzesPage } from './pages/QuizzesPage'; // Nạp module/thành phần từ ./pages/QuizzesPage
import { CertificatesPage } from './pages/CertificatesPage'; // Nạp module/thành phần từ ./pages/CertificatesPage
import { ManagerQuizCreatorPage } from './pages/ManagerQuizCreatorPage'; // Nạp module/thành phần từ ./pages/ManagerQuizCreatorPage
import { StaffShiftRegisterPage } from './pages/StaffShiftRegisterPage'; // Nạp module/thành phần từ ./pages/StaffShiftRegisterPage
import { StaffShiftViewPage } from './pages/StaffShiftViewPage'; // Nạp module/thành phần từ ./pages/StaffShiftViewPage
import { ManagerShiftSchedulerPage } from './pages/ManagerShiftSchedulerPage'; // Nạp module/thành phần từ ./pages/ManagerShiftSchedulerPage
import { AttendancePage } from './pages/AttendancePage'; // Nạp module/thành phần từ ./pages/AttendancePage
import { AttendanceExceptionsPage } from './pages/AttendanceExceptionsPage'; // Nạp module/thành phần từ ./pages/AttendanceExceptionsPage
import { InternalChatPage } from './pages/InternalChatPage'; // Nạp module/thành phần từ ./pages/InternalChatPage

export function App() { // Hàm xử lý nghiệp vụ: App
  const [currentUser, setCurrentUser] = useState<User | null>(getCurrentUser());
  const [activeTab, setActiveTab] = useState<NavTab>('dashboard');

  const [isOpenAiKeyModalOpen, setIsOpenAiKeyModalOpen] = useState(false); // State lưu trạng thái "isOpenAiKeyModalOpen" hiển thị và cập nhật trên giao diện
  const [isAiAssistantOpen, setIsAiAssistantOpen] = useState(false); // State lưu trạng thái "isAiAssistantOpen" hiển thị và cập nhật trên giao diện
  const [isMobileSidebarOpen, setIsMobileSidebarOpen] = useState(false); // State lưu trạng thái "isMobileSidebarOpen" hiển thị và cập nhật trên giao diện
  const emsMainRef = useRef<HTMLElement | null>(null);

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    window.scrollTo({ top: 0, behavior: 'auto' });
    if (emsMainRef.current) emsMainRef.current.scrollTop = 0;
  }, [activeTab]);

  const handleUserChange = (user: User | null) => { // Hàm xử lý sự kiện / nghiệp vụ: handleUserChange
    setCurrentUser(user);
    setActiveTab('dashboard');
    if (user) {
      fetch(`${API_BASE_URL}/health`)
        .then(r => (r.ok ? r.json() : null))
        .then(data => {
          if (data && typeof data.boot_ts === 'number') {
            setSessionBootTs(data.boot_ts);
          }
        })
        .catch(() => { /* ignore */ });
    }
  };

  // Giữ phiên đăng nhập ổn định trên production hosting (chỉ đăng xuất khi người dùng bấm Đăng xuất)
  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!currentUser) return;
    fetch(`${API_BASE_URL}/health`).catch(() => { /* ignore transient network hiccup */ });
  }, [currentUser]);

  // If NOT logged in, render authentic Login & Registration screen FIRST!
  if (!currentUser) {
    return <LoginPage onLoginSuccess={handleUserChange} />;
  }

  // Once Logged in, render EMS System for that role!
  return (
    <div className="h-screen bg-slate-50 text-slate-900 flex flex-col font-sans overflow-hidden">
      {/* Top Navigation Bar */}
      <Navbar
        currentUser={currentUser}
        onUserChange={handleUserChange}
        onOpenAiKeyClick={() => setIsOpenAiKeyModalOpen(true)}
        onOpenAiAssistant={() => setIsAiAssistantOpen(true)}
        isSidebarOpen={isMobileSidebarOpen}
        onToggleSidebar={() => setIsMobileSidebarOpen((prev) => !prev)}
      />

      {/* Main Workspace Layout */}
      <div className="flex-1 flex overflow-hidden relative">
        {/* Sidebar Navigation */}
        <Sidebar
          userRole={currentUser.role}
          activeTab={activeTab}
          onTabChange={(tab) => {
            setActiveTab(tab);
            setIsMobileSidebarOpen(false);
          }}
          isOpen={isMobileSidebarOpen}
          onClose={() => setIsMobileSidebarOpen(false)}
        />

        {/* Content Body */}
        <main ref={emsMainRef} className="flex-1 min-w-0 p-3.5 pb-28 sm:p-5 sm:pb-24 lg:p-8 lg:pb-12 overflow-y-auto overflow-x-hidden max-w-7xl mx-auto w-full">
          {activeTab === 'dashboard' && (
            <DashboardPage currentUser={currentUser} onNavigate={setActiveTab} />
          )}
          {activeTab === 'profile' && <ProfilePage currentUser={currentUser} onUpdateUser={setCurrentUser} />}
          {activeTab === 'employees' && <EmployeesPage />}
          {activeTab === 'create-employee' && <EmployeesPage initialAddModal={true} />}
          {activeTab === 'courses' && (
            <CoursesPage onNavigateToQuiz={() => setActiveTab('quizzes')} />
          )}
          {activeTab === 'quizzes' && (
            <QuizzesPage 
              currentUser={currentUser} 
              onNavigateToCertificates={() => setActiveTab('certificates')}
              onNavigateToCourses={() => setActiveTab('courses')}
            />
          )}
          {activeTab === 'certificates' && <CertificatesPage currentUser={currentUser} />}
          {activeTab === 'manager-quiz-creator' && <ManagerQuizCreatorPage />}
          {activeTab === 'shift-register' && (
            <StaffShiftRegisterPage 
              currentUser={currentUser} 
              onNavigateToSchedule={() => setActiveTab('shift-view')} 
            />
          )}
          {activeTab === 'shift-view' && <StaffShiftViewPage currentUser={currentUser} />}
          {activeTab === 'manager-scheduler' && <ManagerShiftSchedulerPage />}
          {activeTab === 'attendance' && (
            <AttendancePage 
              currentUser={currentUser} 
              onUpdateUser={setCurrentUser} 
              onNavigateTab={setActiveTab} 
            />
          )}
          {activeTab === 'attendance-exceptions' && (
            <AttendancePage 
              currentUser={currentUser} 
              onUpdateUser={setCurrentUser} 
              onNavigateTab={setActiveTab} 
              initialSubTab="exceptions"
            />
          )}
          {activeTab === 'internal-chat' && (
            <InternalChatPage currentUser={currentUser} />
          )}
          {/* Fallback to DashboardPage if activeTab is not recognized to prevent blank white screen */}
          {![
            'dashboard', 'profile', 'employees', 'create-employee', 
            'courses', 'quizzes', 'certificates', 'manager-quiz-creator', 
            'shift-register', 'shift-view', 'manager-scheduler', 
            'attendance', 'attendance-exceptions', 'internal-chat'
          ].includes(activeTab) && (
            <DashboardPage currentUser={currentUser} onNavigate={setActiveTab} />
          )}
        </main>
      </div>

      {/* Modals */}
      <OpenAiKeyModal
        isOpen={isOpenAiKeyModalOpen}
        onClose={() => setIsOpenAiKeyModalOpen(false)}
      />

      {/* Mobile App Bottom Tab Bar (< 768px only) */}
      <nav
        className="md:hidden fixed bottom-0 left-0 right-0 z-40 h-[58px] bg-white/95 backdrop-blur-md border-t border-slate-200 shadow-[0_-4px_18px_rgba(15,23,42,0.08)] grid grid-cols-4"
        aria-label="Điều hướng nhanh EMS"
      >
        {(currentUser.role === 'manager'
          ? [
              { id: 'dashboard' as NavTab, label: 'Quản trị', icon: Home },
              { id: 'employees' as NavTab, label: 'Nhân sự', icon: Users },
              { id: 'manager-scheduler' as NavTab, label: 'Xếp lịch', icon: Calendar },
              { id: 'attendance' as NavTab, label: 'Chấm công', icon: Clock },
            ]
          : [
              { id: 'dashboard' as NavTab, label: 'Tổng quan', icon: Home },
              { id: 'attendance' as NavTab, label: 'Chấm công', icon: Clock },
              { id: 'shift-view' as NavTab, label: 'Lịch ca', icon: Calendar },
              { id: 'internal-chat' as NavTab, label: 'Trao đổi', icon: MessageSquare },
            ]
        ).map((item) => {
          const Icon = item.icon;
          const isActive =
            activeTab === item.id ||
            (item.id === 'attendance' && activeTab === 'attendance-exceptions');
          return (
            <button
              key={item.id}
              type="button"
              onClick={() => {
                setActiveTab(item.id);
                setIsMobileSidebarOpen(false);
              }}
              className={`flex flex-col items-center justify-center gap-0.5 text-[10px] font-bold transition cursor-pointer ${
                isActive ? 'text-slate-900' : 'text-slate-500'
              }`}
            >
              <Icon className={`w-5 h-5 ${isActive ? 'text-amber-500' : 'text-slate-400'}`} />
              <span>{item.label}</span>
            </button>
          );
        })}
      </nav>

      <MascotAssistantWidget
        isFullModalOpen={isAiAssistantOpen}
        onToggleFullModal={setIsAiAssistantOpen}
        onOpenKeyModal={() => setIsOpenAiKeyModalOpen(true)}
        userRole={currentUser.role}
        userId={currentUser.id}
        userName={currentUser.name}
        onNavigateTab={(tab) => {
          const isManager = currentUser.role === 'manager';
          let target: NavTab = 'dashboard';

          switch (tab) {
            case 'dashboard':
            case 'profile':
            case 'courses':
            case 'quizzes':
            case 'certificates':
            case 'shift-register':
            case 'shift-view':
            case 'employees':
            case 'create-employee':
            case 'manager-scheduler':
            case 'attendance':
            case 'attendance-exceptions':
            case 'manager-quiz-creator':
              target = tab as NavTab;
              break;
            case 'shifts':
            case 'shift':
              target = isManager ? 'manager-scheduler' : 'shift-register';
              break;
            case 'schedule':
              target = isManager ? 'manager-scheduler' : 'shift-view';
              break;
            case 'timesheet':
            case 'timekeeping':
              target = 'attendance';
              break;
            case 'course':
              target = 'courses';
              break;
            case 'quiz':
              target = 'quizzes';
              break;
            case 'certificate':
            case 'certs':
              target = 'certificates';
              break;
            default:
              target = 'dashboard';
              break;
          }

          setActiveTab(target);
          setIsAiAssistantOpen(false);
        }}
      />
    </div>
  );
}

export default App;
