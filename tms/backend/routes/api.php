<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/routes/api.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: screens
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

return array(
    'login' => array('AuthController', 'login'),
    'logout' => array('AuthController', 'logout'),
    'me' => array('AuthController', 'me'),
    'sso' => array('AuthController', 'sso'),
    'dashboard' => array('TheaterController', 'dashboard'),
    'screens' => array('TheaterController', 'screens'),
    'schedules' => array('TheaterController', 'schedules'),
    'revenue' => array('RevenueController', 'index'),
    'staff' => array('StaffController', 'index'),
);
