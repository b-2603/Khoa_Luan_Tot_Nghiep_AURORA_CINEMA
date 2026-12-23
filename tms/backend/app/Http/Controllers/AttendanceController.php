<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/AttendanceController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: ems_users, ems_attendances
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

/**
 * Read-only attendance view for cinema administrators and supervisors.
 * The EMS remains the owner of check-in/check-out writes; TMS reads the same
 * ems_* tables in aurora_db so there is no copied or browser-only data.
 */
class AttendanceController // Lớp Controller/Service xử lý nghiệp vụ: AttendanceController
{
    private $db;

    public function __construct($database)
    {
        $this->db = $database;
    }

    public function handle($method)
    {
        if ($method !== 'GET') {
            jsonResponse(array('success' => false, 'message' => 'Màn hình TMS chỉ được phép xem dữ liệu chấm công từ EMS.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        requireAdmin();

        $from = $this->validDate(isset($_GET['from']) ? $_GET['from'] : '', date('Y-m-d', strtotime('-90 days')));
        $to = $this->validDate(isset($_GET['to']) ? $_GET['to'] : '', date('Y-m-d'));
        if ($from > $to) {
            $swap = $from;
            $from = $to;
            $to = $swap;
        }

        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : 'all';
        $allowedStatuses = array('all', 'on_time', 'late', 'early_leave', 'absent', 'working', 'completed');
        if (!in_array($status, $allowedStatuses, true)) $status = 'all';
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
        if (strlen($search) > 100) $search = substr($search, 0, 100);
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $perPage = isset($_GET['per_page']) ? max(10, min(100, (int)$_GET['per_page'])) : 25;
        $offset = ($page - 1) * $perPage;

        $where = "a.date BETWEEN '" . $this->escape($from) . "' AND '" . $this->escape($to) . "'";
        if ($status === 'working') $where .= " AND a.check_in IS NOT NULL AND a.check_out IS NULL";
        else if ($status === 'completed') $where .= " AND a.check_in IS NOT NULL AND a.check_out IS NOT NULL";
        else if ($status !== 'all') $where .= " AND a.status='" . $this->escape($status) . "'";
        if ($search !== '') {
            $needle = $this->escape($search);
            $where .= " AND (u.name LIKE '%{$needle}%' OR u.staff_code LIKE '%{$needle}%' OR u.department LIKE '%{$needle}%')";
        }

        $countResult = $this->db->query("SELECT COUNT(*) AS total FROM ems_attendances a INNER JOIN ems_users u ON u.id=a.user_id WHERE {$where}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
        if (!$countResult) $this->databaseError();
        $countRow = $countResult->fetch_assoc();
        $total = (int)$countRow['total'];

        $summaryResult = $this->db->query("SELECT
            COUNT(*) AS total,
            SUM(IF(a.status='on_time',1,0)) AS on_time,
            SUM(IF(a.status='late',1,0)) AS late,
            SUM(IF(a.status='early_leave',1,0)) AS early_leave,
            SUM(IF(a.status='absent',1,0)) AS absent,
            SUM(IF(a.check_in IS NOT NULL AND a.check_out IS NULL,1,0)) AS working,
            SUM(IF(a.check_in IS NOT NULL AND a.check_out IS NOT NULL,1,0)) AS completed,
            IFNULL(SUM(a.hours_worked),0) AS hours_worked
            FROM ems_attendances a INNER JOIN ems_users u ON u.id=a.user_id WHERE {$where}");
        if (!$summaryResult) $this->databaseError();
        $summary = $summaryResult->fetch_assoc();

        $sql = "SELECT a.id,a.user_id,a.date,a.check_in,a.check_out,a.status,a.hours_worked,a.note,
                u.name AS employee_name,u.staff_code,u.department,u.role AS employee_role,u.status AS employee_status,
                ws.location,ws.shift_name,ws.shift_start,ws.shift_end
            FROM ems_attendances a
            INNER JOIN ems_users u ON u.id=a.user_id
            LEFT JOIN (
                SELECT work.user_id,work.date,MAX(work.location) AS location,MAX(sh.name) AS shift_name,
                       MAX(sh.start_time) AS shift_start,MAX(sh.end_time) AS shift_end
                FROM ems_work_schedules work
                LEFT JOIN ems_shifts sh ON sh.id=work.shift_id
                GROUP BY work.user_id,work.date
            ) ws ON ws.user_id=a.user_id AND ws.date=a.date
            WHERE {$where}
            ORDER BY a.date DESC,IFNULL(a.check_in,'23:59:59') DESC,a.id DESC
            LIMIT {$offset},{$perPage}";
        $result = $this->db->query($sql);
        if (!$result) $this->databaseError();

        $records = array();
        while ($row = $result->fetch_assoc()) {
            $records[] = array(
                'id' => (int)$row['id'],
                'user_id' => (int)$row['user_id'],
                'employee_name' => $row['employee_name'],
                'staff_code' => $row['staff_code'],
                'department' => $row['department'],
                'employee_role' => $row['employee_role'],
                'employee_status' => $row['employee_status'],
                'date' => $row['date'],
                'check_in' => $this->shortTime($row['check_in']),
                'check_out' => $this->shortTime($row['check_out']),
                'status' => $row['status'],
                'hours_worked' => (float)$row['hours_worked'],
                'note' => $row['note'],
                'location' => $row['location'],
                'shift_name' => $row['shift_name'],
                'shift_start' => $this->shortTime($row['shift_start']),
                'shift_end' => $this->shortTime($row['shift_end'])
            );
        }

        jsonResponse(array(
            'success' => true,
            'data' => $records,
            'summary' => array(
                'total' => (int)$summary['total'],
                'on_time' => (int)$summary['on_time'],
                'late' => (int)$summary['late'],
                'early_leave' => (int)$summary['early_leave'],
                'absent' => (int)$summary['absent'],
                'working' => (int)$summary['working'],
                'completed' => (int)$summary['completed'],
                'hours_worked' => (float)$summary['hours_worked']
            ),
            'pagination' => array(
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int)ceil($total / $perPage))
            ),
            'filters' => array('from' => $from, 'to' => $to, 'status' => $status, 'search' => $search),
            'source' => 'aurora_db.ems_attendances',
            'read_only' => true
        ));
    }

    private function validDate($value, $fallback)
    {
        $value = trim((string)$value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $fallback;
        $parts = explode('-', $value);
        return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]) ? $value : $fallback;
    }

    private function shortTime($value)
    {
        if ($value === null || $value === '') return null;
        return substr((string)$value, 0, 5);
    }

    private function escape($value)
    {
        return $this->db->real_escape_string((string)$value);
    }

    private function databaseError()
    {
        jsonResponse(array('success' => false, 'message' => 'Không thể đọc dữ liệu chấm công EMS trong aurora_db: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
}
