<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/StaffController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

class StaffController // Lớp Controller/Service xử lý nghiệp vụ: StaffController
{
    private $db;

    public function __construct($database)
    {
        $this->db = $database;
    }

    public function index()
    {
        $res = $this->db->query("SELECT * FROM tms_staff_shifts WHERE work_date = CURDATE() ORDER BY id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_staff_shifts`
        $shifts = array();
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $shifts[] = array(
                    'id' => (int)$row['id'],
                    'name' => $row['staff_name'],
                    'position' => $row['position'],
                    'shift' => $row['shift_name'],
                    'start_time' => $row['start_time'],
                    'end_time' => $row['end_time'],
                    'status' => $row['status'],
                    'check_in' => $row['check_in_at']
                );
            }
        }

        jsonResponse(array(
            'success' => true,
            'data' => $shifts
        ));
    }
}
