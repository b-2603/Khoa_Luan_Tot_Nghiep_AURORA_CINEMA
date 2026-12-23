<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/config/app.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

return array(
    'name' => 'Aurora Cinema - Theater Management System (TMS)',
    'env' => 'local',
    'debug' => true,
    'timezone' => 'Asia/Ho_Chi_Minh',
    'db_timezone' => '+07:00',
    'db' => array(
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'aurora_db',
        'username' => 'root',
        'password' => '',
    ),
    'allowed_origins' => array(
        'http://localhost:5175',
        'http://localhost:5174',
        'http://localhost:5173',
        'http://localhost:3000',
        'http://127.0.0.1:5175',
        'http://127.0.0.1:5174',
        'http://127.0.0.1:5173',
        'http://127.0.0.1:3000',
    ),
);
