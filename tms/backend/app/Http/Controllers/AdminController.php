<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/AdminController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, booking_seats, booking_concessions, showtimes, movies, movie_plans, cinemas, theaters
 * - Dịch vụ / Thư viện tích hợp: OAuth 2.0 (Google/Facebook)
 */

class AdminController // Lớp Controller/Service xử lý nghiệp vụ: AdminController
{
    private $db;
    private $resources = array(
        'movies' => array('table' => 'movies', 'search' => array('title', 'format'), 'fields' => array('title', 'duration_minutes', 'age_rating', 'format', 'status')),
        'screens' => array('table' => 'screens', 'search' => array('screen_code', 'name'), 'fields' => array('theater_id', 'screen_code', 'name', 'screen_type', 'total_seats', 'projector_status', 'sound_system_status', 'hvac_temperature', 'lamp_hours', 'status')),
        'schedules' => array('table' => 'showtimes', 'search' => array(), 'fields' => array('screen_id', 'movie_id', 'start_time', 'end_time', 'show_date', 'booked_seats', 'total_seats', 'status')),
        'staff' => array('table' => 'staff_shifts', 'search' => array('staff_name', 'position'), 'fields' => array('staff_name', 'position', 'shift_name', 'start_time', 'end_time', 'status', 'work_date')),
        'ticket-types' => array('table' => 'ticket_types', 'search' => array('name', 'code'), 'fields' => array('name', 'code', 'price', 'description', 'status')),
        'products' => array('table' => 'products', 'search' => array('name', 'sku'), 'fields' => array('name', 'sku', 'category', 'price', 'stock_quantity', 'status')),
        'vouchers' => array('table' => 'vouchers', 'search' => array('name', 'code'), 'fields' => array('code', 'name', 'discount_type', 'discount_value', 'starts_at', 'ends_at', 'usage_limit', 'status')),
        'customers' => array('table' => 'customers', 'search' => array('full_name', 'phone', 'email'), 'fields' => array('full_name', 'phone', 'email', 'membership_level', 'points')),
        'theaters' => array('table' => 'theaters', 'search' => array('name', 'city'), 'fields' => array('name', 'address', 'city', 'phone', 'total_screens', 'status')),
        'promotions' => array('table' => 'vouchers', 'search' => array('name', 'code'), 'fields' => array('code', 'name', 'discount_type', 'discount_value', 'starts_at', 'ends_at', 'usage_limit', 'status')),
        'transactions' => array('table' => 'transactions', 'search' => array('transaction_code', 'payment_method'), 'fields' => array('transaction_code', 'customer_id', 'channel', 'amount', 'payment_method', 'status')),
        'refunds' => array('table' => 'refunds', 'search' => array('reason', 'status'), 'fields' => array('transaction_id', 'reason', 'amount', 'status', 'requested_by')),
        'movie-allocations' => array('table' => 'movie_allocations', 'search' => array('movie_title', 'theater_name'), 'fields' => array('plan_id', 'movie_id', 'movie_title', 'theater_id', 'theater_name', 'min_screenings_per_day', 'preferred_screen_types', 'allocated_start_date', 'allocated_end_date', 'status', 'confirmed_by', 'confirmed_at')),
    );

    public function __construct($db)
    {
        $this->db = $db;
    }

    // Kept as a named callback because the deployed WAMP server runs PHP 5.2,
    // which cannot parse anonymous functions.
    public static function compareScheduleSlots($left, $right)
    {
        return strcmp($left['start'], $right['start']);
    }

    /**
    /**
     * [BẢO VỆ] LẤY BỘ QUY TẮC RÀNG BUỘC CỨNG & MỀM CHO THUẬT TOÁN LẬP LỊCH CHIẾU TỰ ĐỘNG (CSP & HEURISTIC)
     * - Kết nối CSDL: đọc/lưu bảng `system_configs` trong `aurora_db` để Frontend xem trước & Backend lưu thật dùng chung 1 bộ luật:
     *   (1) schedule_same_screen_gap_minutes = 15 phút: khoảng đệm dọn vệ sinh phòng chiếu giữa 2 suất
     *   (2) schedule_cross_screen_stagger_minutes = 5 phút: độ lệch khởi chiếu liên phòng chống ùn tắc sảnh
     *   (3) schedule_operating_start_time = 09:00: giờ mở cửa vận hành rạp
     *   (4) schedule_same_day_lead_minutes = 120 phút: đệm mở bán tối thiểu 2 tiếng nếu tạo suất trong ngày
     * - Được gọi bởi hàm tạo lịch tự động (auto_schedule) trong chính AdminController.php (dòng ~3021).
     */
    private function getScheduleAutomationRules()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS system_configs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            config_key VARCHAR(100) NOT NULL UNIQUE,
            config_value TEXT NULL,
            description VARCHAR(255) NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("INSERT IGNORE INTO system_configs (config_key,config_value,description,updated_at) VALUES
            ('schedule_same_screen_gap_minutes','15','Khoang dem sau khi phim ket thuc neu xep tiep cung phong',NOW()),
            ('schedule_cross_screen_stagger_minutes','5','Do lech gio bat dau giua cac phong trong cung dot tao lich',NOW()),
            ('schedule_operating_start_time','09:00','Gio bat dau van hanh mac dinh cua lich chieu',NOW()),
            ('schedule_same_day_lead_minutes','120','Su dung gio aurora_db: suat tao trong ngay phai bat dau sau gio hien tai toi thieu 2 tieng',NOW())");
        $values = array(
            'same_screen_gap_minutes' => 15,
            'cross_screen_stagger_minutes' => 5,
            'operating_start_time' => '09:00',
            'same_day_lead_minutes' => 120
        );
        $rows = $this->rows("SELECT config_key,config_value FROM system_configs WHERE config_key IN ('schedule_same_screen_gap_minutes','schedule_cross_screen_stagger_minutes','schedule_operating_start_time','schedule_same_day_lead_minutes')"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `system_configs`
        foreach ($rows as $row) {
            if ($row['config_key'] === 'schedule_same_screen_gap_minutes') $values['same_screen_gap_minutes'] = max(1, min(120, (int)$row['config_value']));
            if ($row['config_key'] === 'schedule_cross_screen_stagger_minutes') $values['cross_screen_stagger_minutes'] = max(1, min(60, (int)$row['config_value']));
            if ($row['config_key'] === 'schedule_operating_start_time' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($row['config_value']))) $values['operating_start_time'] = trim($row['config_value']);
            if ($row['config_key'] === 'schedule_same_day_lead_minutes') $values['same_day_lead_minutes'] = max(120, min(720, (int)$row['config_value']));
        }
        return $values;
    }

    // WAMP đang dùng PHP 5.2/MySQLi cũ, chưa có begin_transaction(),
    // commit() và rollback(). Dùng lệnh SQL để các thao tác ghi vẫn nguyên tử.
    private function beginDbTransaction()
    {
        return $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
    }

    private function commitDbTransaction()
    {
        return $this->db->query('COMMIT'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
    }

    private function rollbackDbTransaction()
    {
        return $this->db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
    }

    public static function getRoleDefinitions()
    {
        return array(
            'super_admin' => array(
                'code' => 'super_admin',
                'name' => 'Quản lý tổng',
                'badge' => 'Quản lý tổng',
                'color' => '#d97706',
                'bg' => '#fef3c7',
                'description' => 'Quản trị viên cấp cao nhất hệ thống AURORA CINEMA. Toàn quyền quản trị hệ thống, rạp, tài khoản nhân sự và phân quyền RBAC.',
                'can_manage_users' => true,
                'can_approve_refunds' => true,
                'can_view_financials' => true,
                'can_edit_screens' => true,
                'can_edit_movies' => true,
                'can_edit_pricing' => true,
            ),
            'cinema_admin' => array(
                'code' => 'cinema_admin',
                'name' => 'Quản lý rạp (Cinema Manager)',
                'badge' => 'Quản lý rạp',
                'color' => '#2563eb',
                'bg' => '#dbeafe',
                'description' => 'Quản lý toàn diện rạp chiếu: Suất chiếu, phim đang chiếu, phòng chiếu & thiết bị, hàng hóa F&B, nhân sự rạp và lập hồ sơ hoàn tiền chờ Kế toán duyệt.',
                'can_manage_users' => false,
                'can_approve_refunds' => false,
                'can_view_financials' => true,
                'can_edit_screens' => true,
                'can_edit_movies' => true,
                'can_edit_pricing' => false,
            ),
            'supervisor' => array(
                'code' => 'supervisor',
                'name' => 'Giám sát ca',
                'badge' => 'Giám sát ca',
                'color' => '#059669',
                'bg' => '#d1fae5',
                'description' => 'Điều hành trực tiếp ca trực rạp: Giám sát vận hành phòng chiếu (máy chiếu, điều hòa, âm thanh), điều phối suất chiếu, chấm công nhân sự và lập yêu cầu hoàn vé.',
                'can_manage_users' => false,
                'can_approve_refunds' => false,
                'can_view_financials' => false,
                'can_edit_screens' => true,
                'can_edit_movies' => false,
                'can_edit_pricing' => false,
            ),
            'accounting' => array(
                'code' => 'accounting',
                'name' => 'Kế Toán (Accounting & Finance)',
                'badge' => 'Accounting',
                'color' => '#7c3aed',
                'bg' => '#ede9fe',
                'description' => 'Quản lý tài chính, hạch toán doanh thu vé & F&B, đối soát kênh thanh toán (POS, Web, OTA), quản lý giá vé và đặc quyền kiểm duyệt hoàn tiền.',
                'can_manage_users' => false,
                'can_approve_refunds' => true,
                'can_view_financials' => true,
                'can_edit_screens' => false,
                'can_edit_movies' => false,
                'can_edit_pricing' => true,
            ),
            'marketing_manager' => array(
                'code' => 'marketing_manager',
                'name' => 'Quản Lý Marketing (Marketing Manager)',
                'badge' => 'Marketing Manager',
                'color' => '#db2777',
                'bg' => '#fce7f3',
                'description' => 'Lập kế hoạch và vận hành chiến dịch Marketing, chương trình khuyến mãi, voucher, nội dung website, thông báo và phân nhóm khách hàng.',
                'can_manage_users' => false,
                'can_approve_refunds' => false,
                'can_view_financials' => false,
                'can_edit_screens' => false,
                'can_edit_movies' => false,
                'can_edit_pricing' => false,
            ),
        );
    }

    public static function normalizeRole($role)
    {
        if ($role === 'director') return 'super_admin';
        if ($role === 'manager') return 'cinema_admin';
        if ($role === 'technician') return 'supervisor';
        if (in_array($role, array('super_admin', 'cinema_admin', 'supervisor', 'accounting', 'marketing_manager'), true)) {
            return $role;
        }
        return 'cinema_admin';
    }

    public static function getPermissionsMatrix()
    {
        return array(
            array(
                'module' => 'Tổng quan & Dashboard',
                'key' => 'dashboard',
                'super_admin' => 'Toàn bộ chỉ số doanh thu hệ thống, biểu đồ, tỷ lệ lấp đầy, top phim',
                'cinema_admin' => 'Chỉ số rạp phụ trách, suất chiếu, vé bán, doanh thu rạp',
                'supervisor' => 'Chỉ số ca trực, thiết bị phòng máy, nhiệt độ, suất chiếu đang chạy',
                'accounting' => 'Chỉ số dòng tiền, doanh thu theo kênh (POS/Web/OTA), công nợ, đối soát'
            ),
            array(
                'module' => 'Quản trị Phim (Movies)',
                'key' => 'movies',
                'super_admin' => 'Toàn quyền (Xem, Thêm, Sửa, Xóa phim)',
                'cinema_admin' => 'Xem và cập nhật trạng thái chiếu tại rạp',
                'supervisor' => 'Xem thông tin phim & thời lượng',
                'accounting' => 'Xem danh sách để đối soát doanh thu phim'
            ),
            array(
                'module' => 'Suất chiếu (Schedules)',
                'key' => 'schedules',
                'super_admin' => 'Toàn quyền (Tạo, Sửa, Khóa, Hủy suất chiếu)',
                'cinema_admin' => 'Lập lịch, đổi phòng chiếu, điều chỉnh giờ chiếu',
                'supervisor' => 'Xem lịch và cập nhật trạng thái suất chiếu (Bắt đầu/Kết thúc)',
                'accounting' => 'Xem suất chiếu đối soát số lượng vé bán'
            ),
            array(
                'module' => 'Phòng chiếu & Thiết bị (Screens)',
                'key' => 'screens',
                'super_admin' => 'Toàn quyền (Cấu hình phòng chiếu, sơ đồ ghế, thiết bị)',
                'cinema_admin' => 'Quản lý phòng chiếu, thiết lập bảo trì thiết bị',
                'supervisor' => 'Giám sát & điều chỉnh: Nhiệt độ HVAC, máy chiếu, âm thanh, dọn dẹp',
                'accounting' => 'Xem thông tin phòng chiếu phục vụ hạch toán tài sản'
            ),
            array(
                'module' => 'Loại vé & Giá vé (Ticket Types & Pricing)',
                'key' => 'ticket_types',
                'super_admin' => 'Toàn quyền duyệt và áp dụng chính sách giá vé',
                'cinema_admin' => 'Xem và áp dụng bảng giá vé tại rạp',
                'supervisor' => 'Xem bảng giá vé hỗ trợ bán vé quầy',
                'accounting' => 'Thiết lập bảng giá, hạch toán phụ thu, cơ cấu thuế giá vé'
            ),
            array(
                'module' => 'Hàng hóa / Bắp nước (F&B Concessions)',
                'key' => 'products',
                'super_admin' => 'Toàn quyền danh mục hàng hóa, bảng giá F&B',
                'cinema_admin' => 'Quản lý kho hàng rạp, kiểm tra hàng tồn',
                'supervisor' => 'Kiểm kê tồn kho tại quầy ca trực, báo cáo hao hụt',
                'accounting' => 'Quản lý giá vốn, giá bán, kiểm toán kho, đối soát xuất nhập tồn'
            ),
            array(
                'module' => 'Voucher / Khuyến mãi (Promotions)',
                'key' => 'vouchers',
                'super_admin' => 'Toàn quyền tạo chiến dịch khuyến mãi toàn hệ thống',
                'cinema_admin' => 'Tạo và áp dụng mã khuyến mãi tại rạp',
                'supervisor' => 'Tra cứu và xác thực voucher của khách hàng',
                'accounting' => 'Kiểm soát ngân sách giảm giá, đối soát chiết khấu khuyến mãi'
            ),
            array(
                'module' => 'Khách hàng & Hội viên (Customers)',
                'key' => 'customers',
                'super_admin' => 'Toàn quyền quản lý dữ liệu thành viên',
                'cinema_admin' => 'Xem và quản lý hội viên tại rạp',
                'supervisor' => 'Tra cứu điểm thưởng, hỗ trợ khách hàng tại quầy',
                'accounting' => 'Xem báo cáo điểm thưởng và tích lũy doanh thu khách'
            ),
            array(
                'module' => 'Lịch sử đặt vé (Booking History)',
                'key' => 'booking_history',
                'super_admin' => 'Toàn quyền tra cứu và xuất lịch sử vé toàn hệ thống',
                'cinema_admin' => 'Xem và xuất booking trong phạm vi rạp phụ trách',
                'supervisor' => 'Xem booking và trạng thái soát vé tại rạp',
                'accounting' => 'Xem và xuất booking phục vụ đối soát doanh thu',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Nhân sự ca trực (Staff & Shifts)',
                'key' => 'staff',
                'super_admin' => 'Toàn quyền phân công nhân sự các rạp',
                'cinema_admin' => 'Lập lịch ca trực, phân công nhân viên rạp',
                'supervisor' => 'Lập lịch ca trực, phân công nhân viên rạp',
                'accounting' => 'Xem dữ liệu chấm công để hạch toán chi phí lương'
            ),
            array(
                'module' => 'Giao dịch & Hoàn tiền (Transactions & Refunds)',
                'key' => 'transactions_refunds',
                'super_admin' => 'Toàn quyền tra cứu giao dịch & duyệt hoàn tiền mọi hạn mức',
                'cinema_admin' => 'Tra cứu giao dịch, lập và gửi hồ sơ hoàn tiền chờ Kế toán duyệt',
                'supervisor' => 'Tra cứu giao dịch, lập yêu cầu hoàn tiền sự cố (chờ duyệt)',
                'accounting' => 'Đặc quyền kiểm duyệt hoàn tiền, đối soát dòng tiền POS/Web/OTA'
            ),
            array(
                'module' => 'Thực hiện hoàn tiền (Refund Execution)',
                'key' => 'refund_execution',
                'super_admin' => 'Toàn quyền thực hiện và tra cứu hoàn tiền toàn hệ thống',
                'cinema_admin' => 'Không có quyền truy cập',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Thực hiện hoàn tiền đã được duyệt và tra cứu lịch sử',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Báo cáo & Thống kê (Reports)',
                'key' => 'reports',
                'super_admin' => 'Xem và xuất tất cả báo cáo tài chính, hiệu suất, đối soát',
                'cinema_admin' => 'Báo cáo doanh thu rạp, tỷ lệ ghế lấp đầy, suất chiếu',
                'supervisor' => 'Báo cáo ca trực (vé bán, lượng khách, sự cố thiết bị)',
                'accounting' => 'Toàn quyền báo cáo doanh thu tài chính chuyên sâu, xuất Excel/PDF'
            ),
            array(
                'module' => 'Thiết bị bán hàng (POS Devices)',
                'key' => 'pos_devices',
                'super_admin' => 'Toàn quyền đăng ký, phê duyệt và quản lý thiết bị POS',
                'cinema_admin' => 'Quản lý và phê duyệt thiết bị POS thuộc rạp phụ trách',
                'supervisor' => 'Xem tình trạng thiết bị POS trong ca trực',
                'accounting' => 'Xem thiết bị phục vụ đối soát giao dịch',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Nhật ký quản trị (Audit Log)',
                'key' => 'audit_logs',
                'super_admin' => 'Toàn quyền tra cứu và xuất nhật ký quản trị bất biến',
                'cinema_admin' => 'Không có quyền truy cập',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Không có quyền truy cập',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Quản lý Tài khoản TMS (User Management)',
                'key' => 'users',
                'super_admin' => 'Đặc quyền: Tạo, sửa, khóa, cấp vai trò cho tất cả User TMS',
                'cinema_admin' => 'Xem danh sách nhân sự tại rạp',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Marketing & Truyền thông',
                'key' => 'marketing',
                'super_admin' => 'Theo dõi, phê duyệt CTKM và giám sát hoạt động Marketing',
                'cinema_admin' => 'Xem CTKM được triển khai tại rạp',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Xem ngân sách và số liệu sử dụng ưu đãi',
                'marketing_manager' => 'Toàn quyền lập kế hoạch, tạo nội dung, voucher, thông báo và báo cáo Marketing'
            ),
            array(
                'module' => 'Hệ thống rạp (Cinema Network)',
                'key' => 'cinemas',
                'super_admin' => 'Toàn quyền quản lý danh sách rạp, hồ sơ và cấu hình toàn hệ thống',
                'cinema_admin' => 'Không có quyền truy cập',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Không có quyền truy cập',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Chấm công nhân sự (Attendance)',
                'key' => 'attendance',
                'super_admin' => 'Toàn quyền xem và xuất dữ liệu chấm công toàn hệ thống',
                'cinema_admin' => '👁️ Xem dữ liệu chấm công trong phạm vi rạp phụ trách',
                'supervisor' => '👁️ Xem dữ liệu chấm công trong ca trực',
                'accounting' => 'Không có quyền truy cập',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Quỹ lương & Chi trả (Payroll)',
                'key' => 'payroll',
                'super_admin' => 'Toàn quyền kiểm soát quỹ lương và chi trả toàn hệ thống',
                'cinema_admin' => 'Quản lý và xác nhận chi trả lương theo phạm vi được giao',
                'supervisor' => 'Không có quyền truy cập',
                'accounting' => 'Quản lý, đối soát và xác nhận chi trả lương',
                'marketing_manager' => 'Không có quyền truy cập'
            ),
            array(
                'module' => 'Kênh trao đổi nội bộ (Communications)',
                'key' => 'communications',
                'super_admin' => 'Toàn quyền quản lý kênh trao đổi nội bộ',
                'cinema_admin' => 'Quản lý trao đổi nghiệp vụ với nhân sự và các bộ phận',
                'supervisor' => 'Quản lý trao đổi nghiệp vụ trong ca trực',
                'accounting' => 'Quản lý trao đổi nghiệp vụ kế toán',
                'marketing_manager' => 'Quản lý trao đổi nghiệp vụ Marketing'
            ),
        );
    }

    /**
     * RBAC policy is stored as individual role/module grants.  Keeping the
     * policy in aurora_db makes this screen a real administration feature,
     * instead of a static description embedded in the browser bundle.
     */
    private function ensureRbacPermissionSchema()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_rbac_permissions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            module_key VARCHAR(80) NOT NULL,
            module_name VARCHAR(160) NOT NULL,
            role_code VARCHAR(40) NOT NULL,
            access_level ENUM('full','manage','view','none') NOT NULL DEFAULT 'none',
            permission_note VARCHAR(255) NULL,
            can_view TINYINT(1) NOT NULL DEFAULT 0,
            can_create TINYINT(1) NOT NULL DEFAULT 0,
            can_update TINYINT(1) NOT NULL DEFAULT 0,
            can_delete TINYINT(1) NOT NULL DEFAULT 0,
            can_approve TINYINT(1) NOT NULL DEFAULT 0,
            can_export TINYINT(1) NOT NULL DEFAULT 0,
            actions_initialized TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            updated_by BIGINT UNSIGNED NULL,
            updated_at DATETIME NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_tms_rbac_module_role (module_key, role_code),
            KEY idx_tms_rbac_role (role_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        if ($this->db->error) jsonResponse(array('success'=>false, 'message'=>'Không thể khởi tạo bảng phân quyền trong aurora_db: '.$this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $actionColumns=array('can_view'=>'TINYINT(1) NOT NULL DEFAULT 0','can_create'=>'TINYINT(1) NOT NULL DEFAULT 0','can_update'=>'TINYINT(1) NOT NULL DEFAULT 0','can_delete'=>'TINYINT(1) NOT NULL DEFAULT 0','can_approve'=>'TINYINT(1) NOT NULL DEFAULT 0','can_export'=>'TINYINT(1) NOT NULL DEFAULT 0','actions_initialized'=>'TINYINT(1) NOT NULL DEFAULT 0');
        foreach($actionColumns as $column=>$definition){$exists=$this->db->query("SHOW COLUMNS FROM tms_rbac_permissions LIKE '".$column."'");if(!$exists||$exists->num_rows===0)$this->db->query("ALTER TABLE tms_rbac_permissions ADD COLUMN ".$column." ".$definition);}

        $roles = array('super_admin', 'cinema_admin', 'supervisor', 'accounting', 'marketing_manager');
        foreach (self::getPermissionsMatrix() as $index => $item) {
            foreach ($roles as $role) {
                $note = isset($item[$role]) ? $item[$role] : '❌';
                $level = (strpos($note, '❌') !== false || strpos($note, 'Không có quyền') !== false) ? 'none' : (strpos($note, '👁️') !== false || strpos($note, 'Xem ') === 0 ? 'view' : (strpos($note, 'Toàn quyền') !== false || strpos($note, 'Đặc quyền') !== false ? 'full' : 'manage'));
                $key = $this->db->real_escape_string($item['key']);
                $name = $this->db->real_escape_string($item['module']);
                $roleEsc = $this->db->real_escape_string($role);
                $noteEsc = $this->db->real_escape_string(str_replace(array('✅ ', '❌ ', '👁️ '), '', $note));
                if (!$this->db->query("INSERT INTO tms_rbac_permissions (module_key,module_name,role_code,access_level,permission_note,sort_order,updated_at) VALUES ('{$key}','{$name}','{$roleEsc}','{$level}','{$noteEsc}',".($index + 1).",NOW()) ON DUPLICATE KEY UPDATE module_name=VALUES(module_name),sort_order=VALUES(sort_order)")) { // Thêm bản ghi mới (INSERT) vào bảng `tms_rbac_permissions`
                    jsonResponse(array('success'=>false,'message'=>'Không thể đồng bộ danh mục chức năng RBAC: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
            }
        }
        $this->db->query("UPDATE tms_rbac_permissions SET can_view=1,can_create=0,can_update=0,can_delete=0,can_approve=1,can_export=0,actions_initialized=1 WHERE module_key='refund_execution' AND role_code='accounting' AND actions_initialized=0"); // Cập nhật dữ liệu (UPDATE) trên bảng `tms_rbac_permissions`
        $this->db->query("UPDATE tms_rbac_permissions SET can_view=IF(access_level='none',0,1),can_create=IF(access_level IN ('full','manage'),1,0),can_update=IF(access_level IN ('full','manage'),1,0),can_delete=IF(access_level='full',1,0),can_approve=IF(access_level IN ('full','manage'),1,0),can_export=IF(access_level IN ('full','manage'),1,0),actions_initialized=1 WHERE actions_initialized=0"); // Cập nhật dữ liệu (UPDATE) trên bảng `tms_rbac_permissions`
        $this->db->query("UPDATE tms_rbac_permissions SET access_level='full',can_view=1,can_create=1,can_update=1,can_delete=1,can_approve=1,can_export=1,actions_initialized=1 WHERE role_code='super_admin'"); // Cập nhật dữ liệu (UPDATE) trên bảng `tms_rbac_permissions`
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_rbac_user_permissions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            module_key VARCHAR(80) NOT NULL,
            permission_note VARCHAR(255) NULL,
            can_view TINYINT(1) NOT NULL DEFAULT 0,
            can_create TINYINT(1) NOT NULL DEFAULT 0,
            can_update TINYINT(1) NOT NULL DEFAULT 0,
            can_delete TINYINT(1) NOT NULL DEFAULT 0,
            can_approve TINYINT(1) NOT NULL DEFAULT 0,
            can_export TINYINT(1) NOT NULL DEFAULT 0,
            updated_by BIGINT UNSIGNED NULL,
            updated_at DATETIME NOT NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_tms_rbac_user_module (user_id,module_key),
            KEY idx_tms_rbac_user (user_id),
            KEY idx_tms_rbac_user_module (module_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        if ($this->db->error) jsonResponse(array('success'=>false,'message'=>'Không thể khởi tạo quyền riêng tài khoản trong aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        // Appearance preferences are personal and available to every actor;
        // remove the obsolete RBAC module that used to restrict Settings.
        $this->db->query("DELETE FROM tms_rbac_user_permissions WHERE module_key='settings'"); // Xóa bản ghi (DELETE) khỏi bảng `tms_rbac_user_permissions`
        $this->db->query("DELETE FROM tms_rbac_permissions WHERE module_key='settings'"); // Xóa bản ghi (DELETE) khỏi bảng `tms_rbac_permissions`
    }

    public function permissionMatrix()
    {
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xem ma trận phân quyền toàn hệ thống.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureRbacPermissionSchema();
        $roles = array('super_admin', 'cinema_admin', 'supervisor', 'accounting', 'marketing_manager');
        $result = $this->db->query("SELECT module_key,module_name,role_code,access_level,permission_note,can_view,can_create,can_update,can_delete,can_approve,can_export,sort_order,updated_at FROM tms_rbac_permissions ORDER BY sort_order,module_name,role_code"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_rbac_permissions`
        $matrix = array();
        while ($row = $result->fetch_assoc()) {
            $key = $row['module_key'];
            if (!isset($matrix[$key])) $matrix[$key] = array('key'=>$key, 'module'=>$row['module_name'], 'sort_order'=>(int)$row['sort_order'], 'permissions'=>array());
            $matrix[$key]['permissions'][$row['role_code']] = array('level'=>$row['access_level'],'note'=>$row['permission_note'],'actions'=>array('view'=>(bool)$row['can_view'],'create'=>(bool)$row['can_create'],'update'=>(bool)$row['can_update'],'delete'=>(bool)$row['can_delete'],'approve'=>(bool)$row['can_approve'],'export'=>(bool)$row['can_export']),'updated_at'=>$row['updated_at']);
        }
        $accounts=$this->rows("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.role,u.status,u.theater_id,t.name theater_name,(SELECT COUNT(*) FROM tms_rbac_user_permissions up WHERE up.user_id=u.id) override_count FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.role<>'customer' ORDER BY u.role='super_admin' DESC,u.status='active' DESC,u.full_name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_rbac_user_permissions`
        foreach($accounts as &$account){$account['id']=(int)$account['id'];$account['theater_id']=(int)$account['theater_id'];$account['override_count']=(int)$account['override_count'];$account['role']=self::normalizeRole($account['role']);}unset($account);
        jsonResponse(array('success'=>true, 'data'=>array_values($matrix), 'roles'=>array_values(self::getRoleDefinitions()),'accounts'=>$accounts)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    /** Enforce one persisted action permission for a core TMS resource. */
    public function requireRbacPermission($moduleKey, $action)
    {
        $role=$this->getCurrentRole();
        if(!$role)jsonResponse(array('success'=>false,'message'=>'Phiên đăng nhập không hợp lệ.'),401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureRbacPermissionSchema();
        if(is_bool($action))$action=$action?'update':'view';
        if(!in_array($action,array('view','create','update','delete','approve','export'),true))$action='view';
        $keyEsc=$this->db->real_escape_string($moduleKey);$roleEsc=$this->db->real_escape_string($role);$column='can_'.$action;$userId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        $row=$userId>0?$this->row("SELECT COALESCE(up.{$column},rp.{$column}) allowed FROM tms_rbac_permissions rp LEFT JOIN tms_rbac_user_permissions up ON up.user_id={$userId} AND up.module_key=rp.module_key WHERE rp.module_key='{$keyEsc}' AND rp.role_code='{$roleEsc}' LIMIT 1"):null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_rbac_permissions`
        if(!$row||!(int)$row['allowed']){
            $labels=array('view'=>'xem','create'=>'tạo mới','update'=>'chỉnh sửa','delete'=>'xóa','approve'=>'phê duyệt','export'=>'xuất dữ liệu');
            jsonResponse(array('success'=>false,'message'=>'Vai trò của bạn không có quyền '.$labels[$action].' trong phân hệ này.','required_permission'=>$moduleKey.'.'.$action),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    private function hasRbacPermission($moduleKey, $action)
    {
        if (!in_array($action,array('view','create','update','delete','approve','export'),true)) return false;
        $role=$this->getCurrentRole();
        $userId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        if (!$role || $userId<=0) return false;
        $keyEsc=$this->db->real_escape_string($moduleKey);
        $roleEsc=$this->db->real_escape_string($role);
        $column='can_'.$action;
        $row=$this->row("SELECT COALESCE(up.{$column},rp.{$column}) allowed FROM tms_rbac_permissions rp
            LEFT JOIN tms_rbac_user_permissions up ON up.user_id={$userId} AND up.module_key=rp.module_key
            WHERE rp.module_key='{$keyEsc}' AND rp.role_code='{$roleEsc}' LIMIT 1");
        return $row && (int)$row['allowed']===1;
    }

    public function myPermissions()
    {
        requireAdmin();$this->ensureRbacPermissionSchema();$role=$this->getCurrentRole();$roleEsc=$this->db->real_escape_string($role);$permissions=array();$userId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        $rows=$this->rows("SELECT rp.module_key,rp.module_name,COALESCE(up.can_view,rp.can_view) can_view,COALESCE(up.can_create,rp.can_create) can_create,COALESCE(up.can_update,rp.can_update) can_update,COALESCE(up.can_delete,rp.can_delete) can_delete,COALESCE(up.can_approve,rp.can_approve) can_approve,COALESCE(up.can_export,rp.can_export) can_export,IF(up.id IS NULL,'role','account') permission_source,COALESCE(up.updated_at,rp.updated_at) updated_at FROM tms_rbac_permissions rp LEFT JOIN tms_rbac_user_permissions up ON up.user_id={$userId} AND up.module_key=rp.module_key WHERE rp.role_code='{$roleEsc}' ORDER BY rp.sort_order,rp.module_name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_rbac_permissions`
        foreach($rows as $row){$actions=array('view'=>(bool)$row['can_view'],'create'=>(bool)$row['can_create'],'update'=>(bool)$row['can_update'],'delete'=>(bool)$row['can_delete'],'approve'=>(bool)$row['can_approve'],'export'=>(bool)$row['can_export']);$enabled=array_sum(array_map('intval',$actions));$permissions[$row['module_key']]=array('module'=>$row['module_name'],'level'=>!$actions['view']?'none':($enabled===6?'full':($actions['create']||$actions['update']||$actions['delete']||$actions['approve']?'manage':'view')),'actions'=>$actions,'source'=>$row['permission_source'],'updated_at'=>$row['updated_at']);}
        jsonResponse(array('success'=>true,'data'=>array('role'=>$role,'user_id'=>$userId,'permissions'=>$permissions,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function accountPermissions()
    {
        requireAdmin();if($this->getCurrentRole()!=='super_admin')jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xem quyền riêng tài khoản.'),403);$this->ensureRbacPermissionSchema(); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $userId=isset($_GET['user_id'])?(int)$_GET['user_id']:0;$user=$this->row("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.role,u.status,u.theater_id,t.name theater_name FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id={$userId} AND u.role<>'customer' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        if(!$user)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy tài khoản TMS.'),404);$user['role']=self::normalizeRole($user['role']);if($user['role']==='super_admin')jsonResponse(array('success'=>false,'message'=>'Quyền Quản lý tổng được khóa để bảo đảm khả năng khôi phục hệ thống.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $roleEsc=$this->db->real_escape_string($user['role']);$rows=$this->rows("SELECT rp.module_key,rp.module_name,rp.sort_order,rp.can_view inherited_view,rp.can_create inherited_create,rp.can_update inherited_update,rp.can_delete inherited_delete,rp.can_approve inherited_approve,rp.can_export inherited_export,up.id override_id,up.permission_note,up.can_view,up.can_create,up.can_update,up.can_delete,up.can_approve,up.can_export,up.updated_at FROM tms_rbac_permissions rp LEFT JOIN tms_rbac_user_permissions up ON up.user_id={$userId} AND up.module_key=rp.module_key WHERE rp.role_code='{$roleEsc}' ORDER BY rp.sort_order,rp.module_name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_rbac_permissions`
        $items=array();foreach($rows as $row){$custom=!empty($row['override_id']);$inherited=array('view'=>(bool)$row['inherited_view'],'create'=>(bool)$row['inherited_create'],'update'=>(bool)$row['inherited_update'],'delete'=>(bool)$row['inherited_delete'],'approve'=>(bool)$row['inherited_approve'],'export'=>(bool)$row['inherited_export']);$actions=$custom?array('view'=>(bool)$row['can_view'],'create'=>(bool)$row['can_create'],'update'=>(bool)$row['can_update'],'delete'=>(bool)$row['can_delete'],'approve'=>(bool)$row['can_approve'],'export'=>(bool)$row['can_export']):$inherited;$items[]=array('key'=>$row['module_key'],'module'=>$row['module_name'],'sort_order'=>(int)$row['sort_order'],'customized'=>$custom,'actions'=>$actions,'inherited_actions'=>$inherited,'note'=>$custom?$row['permission_note']:'','updated_at'=>$row['updated_at']);}
        foreach(array('id','theater_id') as $field)$user[$field]=(int)$user[$field];jsonResponse(array('success'=>true,'data'=>array('account'=>$user,'items'=>$items,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function saveAccountPermissions()
    {
        requireAdmin();if($this->getCurrentRole()!=='super_admin')jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được cập nhật quyền tài khoản.'),403);$this->ensureRbacPermissionSchema();$input=requestJson();$userId=isset($input['user_id'])?(int)$input['user_id']:0;$items=isset($input['items'])&&is_array($input['items'])?$input['items']:array(); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $target=$this->row("SELECT id,username,full_name,role FROM users WHERE id={$userId} AND role<>'customer' LIMIT 1");if(!$target)jsonResponse(array('success'=>false,'message'=>'Tài khoản TMS không tồn tại.'),404);$target['role']=self::normalizeRole($target['role']);if($target['role']==='super_admin')jsonResponse(array('success'=>false,'message'=>'Không thể thay đổi quyền khôi phục của Quản lý tổng.'),409);if(count($items)>100)jsonResponse(array('success'=>false,'message'=>'Dữ liệu quyền tài khoản không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;if(!$this->beginDbTransaction())jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu cập nhật quyền.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try{if(!$this->db->query("DELETE FROM tms_rbac_user_permissions WHERE user_id={$userId}"))throw new Exception($this->db->error);$stmt=$this->db->prepare('INSERT INTO tms_rbac_user_permissions (user_id,module_key,permission_note,can_view,can_create,can_update,can_delete,can_approve,can_export,updated_by,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())');if(!$stmt)throw new Exception($this->db->error);foreach($items as $item){if(empty($item['customized']))continue;$key=isset($item['key'])?trim($item['key']):'';if(!preg_match('/^[a-z0-9_]{2,80}$/',$key))throw new Exception('Mã phân hệ không hợp lệ.');$exists=(int)$this->scalar("SELECT COUNT(*) FROM tms_rbac_permissions WHERE module_key='".$this->db->real_escape_string($key)."'");if(!$exists)throw new Exception('Phân hệ không tồn tại.');$note=isset($item['note'])?trim($item['note']):'';if(strlen($note)>255)throw new Exception('Ghi chú quyền quá dài.');$actions=isset($item['actions'])&&is_array($item['actions'])?$item['actions']:array();$view=!empty($actions['view'])?1:0;$create=!empty($actions['create'])?1:0;$update=!empty($actions['update'])?1:0;$delete=!empty($actions['delete'])?1:0;$approve=!empty($actions['approve'])?1:0;$export=!empty($actions['export'])?1:0;if(!$view&&($create||$update||$delete||$approve||$export))$view=1;$stmt->bind_param('issiiiiiii',$userId,$key,$note,$view,$create,$update,$delete,$approve,$export,$actorId);if(!$stmt->execute())throw new Exception($stmt->error);}$stmt->close();if(!$this->commitDbTransaction())throw new Exception($this->db->error);}catch(Exception $error){$this->rollbackDbTransaction();jsonResponse(array('success'=>false,'message'=>'Không thể lưu quyền tài khoản: '.$error->getMessage()),400);}
        $actor=!empty($_SESSION['tms_user']['username'])?$_SESSION['tms_user']['username']:'system';writeTmsAuditLog($this->db,'rbac.account_permissions_updated','Cập nhật quyền riêng cho '.$target['username'].'.',array('module'=>'accounts','entity_type'=>'user','entity_id'=>(string)$userId,'severity'=>'success','metadata'=>array('target_role'=>$target['role'])));jsonResponse(array('success'=>true,'message'=>'Đã lưu và áp dụng quyền riêng cho '.$target['full_name'].'.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function savePermissionMatrix()
    {
        $role = $this->getCurrentRole();
        if ($role !== 'super_admin') jsonResponse(array('success'=>false, 'message'=>'Chỉ Quản lý tổng được thay đổi chính sách phân quyền.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureRbacPermissionSchema();
        $input = requestJson();
        $items = isset($input['items']) && is_array($input['items']) ? $input['items'] : array();
        if (!$items || count($items) > 80) jsonResponse(array('success'=>false, 'message'=>'Dữ liệu ma trận phân quyền không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $roles = array('super_admin', 'cinema_admin', 'supervisor', 'accounting', 'marketing_manager');
        $levels = array('full', 'manage', 'view', 'none');
        $actorId = !empty($_SESSION['tms_user']['id']) ? (int)$_SESSION['tms_user']['id'] : 0;
        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false, 'message'=>'Không thể bắt đầu cập nhật chính sách phân quyền.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            $stmt = $this->db->prepare('INSERT INTO tms_rbac_permissions (module_key,module_name,role_code,access_level,permission_note,can_view,can_create,can_update,can_delete,can_approve,can_export,actions_initialized,sort_order,updated_by,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE module_name=VALUES(module_name),access_level=VALUES(access_level),permission_note=VALUES(permission_note),can_view=VALUES(can_view),can_create=VALUES(can_create),can_update=VALUES(can_update),can_delete=VALUES(can_delete),can_approve=VALUES(can_approve),can_export=VALUES(can_export),actions_initialized=1,sort_order=VALUES(sort_order),updated_by=VALUES(updated_by),updated_at=NOW()'); // Thêm bản ghi mới (INSERT) vào bảng `tms_rbac_permissions`
            if (!$stmt) throw new Exception($this->db->error);
            foreach ($items as $index => $item) {
                $key = isset($item['key']) ? trim($item['key']) : '';
                $name = isset($item['module']) ? trim($item['module']) : '';
                if (!preg_match('/^[a-z0-9_]{2,80}$/', $key) || $name === '' || strlen($name) > 160) throw new Exception('Có phân hệ không hợp lệ.');
                foreach ($roles as $roleCode) {
                    $grant = isset($item['permissions'][$roleCode]) ? $item['permissions'][$roleCode] : array();
                    $note = isset($grant['note']) ? trim($grant['note']) : '';
                    $actions=isset($grant['actions'])&&is_array($grant['actions'])?$grant['actions']:array();
                    $view=!empty($actions['view'])?1:0;$create=!empty($actions['create'])?1:0;$update=!empty($actions['update'])?1:0;$delete=!empty($actions['delete'])?1:0;$approve=!empty($actions['approve'])?1:0;$export=!empty($actions['export'])?1:0;
                    if($roleCode==='super_admin'){$view=1;$create=1;$update=1;$delete=1;$approve=1;$export=1;}
                    if(!$view&&($create||$update||$delete||$approve||$export))$view=1;
                    $level=!$view?'none':($create&&$update&&$delete&&$approve&&$export?'full':(($create+$update+$delete+$approve)>0?'manage':'view'));
                    if (!in_array($level, $levels, true) || strlen($note) > 255) throw new Exception('Mức quyền hoặc ghi chú không hợp lệ.');
                    $sort = $index + 1;
                    $initialized=1;
                    $stmt->bind_param('sssssiiiiiiiii',$key,$name,$roleCode,$level,$note,$view,$create,$update,$delete,$approve,$export,$initialized,$sort,$actorId);
                    if (!$stmt->execute()) throw new Exception($stmt->error);
                }
            }
            $stmt->close();
            $actor = !empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'system';
            $actorEsc = $this->db->real_escape_string($actor);
            $this->db->query("INSERT INTO audit_logs (username,action,details,ip_address) VALUES ('{$actorEsc}','RBAC_UPDATED','Đã cập nhật ma trận phân quyền RBAC trong aurora_db.', '".$this->db->real_escape_string(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '')."')"); // Thêm bản ghi mới (INSERT) vào bảng `audit_logs`
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success'=>false, 'message'=>'Không thể lưu ma trận phân quyền: '.$error->getMessage()), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>true, 'message'=>'Đã lưu chính sách RBAC vào aurora_db và ghi Audit Log.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function getCurrentRole()
    {
        if (empty($_SESSION['tms_user']['role'])) {
            return null;
        }
        return self::normalizeRole($_SESSION['tms_user']['role']);
    }

    /** Return the cinema explicitly assigned to the signed-in operational user.
     * Never fall back to "all cinemas": an unassigned cinema account must not
     * be able to read another cinema's rooms or showtimes. */
    private function getCurrentTheaterId()
    {
        if (!empty($_SESSION['tms_user']['theater_id'])) return (int)$_SESSION['tms_user']['theater_id'];
        $username = !empty($_SESSION['tms_user']['username']) ? $this->db->real_escape_string($_SESSION['tms_user']['username']) : '';
        if ($username === '') return 0;
        $tmsColumn = $this->db->query("SHOW COLUMNS FROM tms_users LIKE 'theater_id'");
        $fromTms = ($tmsColumn && $tmsColumn->num_rows) ? (int)$this->scalar("SELECT theater_id FROM tms_users WHERE username='{$username}' LIMIT 1") : 0;
        $fromUsers = (int)$this->scalar("SELECT theater_id FROM users WHERE username='{$username}' LIMIT 1");
        $theaterId = $fromTms > 0 ? $fromTms : $fromUsers;
        if ($theaterId > 0) $_SESSION['tms_user']['theater_id'] = $theaterId;
        return $theaterId;
    }

    private function ensureCinemaOwnershipSchema()
    {
        // Ownership is persisted in aurora_db, not inferred from screen names.
        // This migration is safe for existing installations and is intentionally
        // compatible with old MySQL versions used by WAMP.
        $columns = array(
            'users' => array('theater_id' => 'BIGINT UNSIGNED NULL'),
            'screens' => array(
                'theater_id' => 'BIGINT UNSIGNED NULL',
                'screen_code' => "VARCHAR(30) NOT NULL DEFAULT ''",
                'screen_type' => "VARCHAR(40) NOT NULL DEFAULT '2D'",
                'projector_status' => "VARCHAR(20) NOT NULL DEFAULT 'online'",
                'sound_system_status' => "VARCHAR(20) NOT NULL DEFAULT 'online'",
                'hvac_temperature' => 'DECIMAL(4,1) NOT NULL DEFAULT 22.0',
                'lamp_hours' => 'INT UNSIGNED NOT NULL DEFAULT 0',
                'status' => "VARCHAR(20) NOT NULL DEFAULT 'active'"
            ),
            'staff_shifts' => array('theater_id' => 'BIGINT UNSIGNED NULL')
        );
        foreach ($columns as $table => $defs) foreach ($defs as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
            if (!$exists || $exists->num_rows === 0) $this->db->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
        $screenIndex = $this->db->query("SHOW INDEX FROM screens WHERE Key_name='idx_screens_theater_scope'");
        if (!$screenIndex || $screenIndex->num_rows === 0) $this->db->query("CREATE INDEX idx_screens_theater_scope ON screens (theater_id, status)");
        $userIndex = $this->db->query("SHOW INDEX FROM users WHERE Key_name='idx_users_theater_scope'");
        if (!$userIndex || $userIndex->num_rows === 0) $this->db->query("CREATE INDEX idx_users_theater_scope ON users (theater_id, role, status)");
        $staffIndex = $this->db->query("SHOW INDEX FROM staff_shifts WHERE Key_name='idx_staff_shift_theater_date'");
        if (!$staffIndex || $staffIndex->num_rows === 0) $this->db->query("CREATE INDEX idx_staff_shift_theater_date ON staff_shifts (theater_id, work_date, status)");
        $this->db->query("UPDATE screens SET screen_code=CONCAT('SCR-', LPAD(id, 3, '0')) WHERE screen_code='' OR screen_code IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `screens`
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_cinema_scope_audits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            actor_username VARCHAR(120) NOT NULL,
            action_name VARCHAR(80) NOT NULL,
            theater_id BIGINT UNSIGNED NULL,
            screen_id BIGINT UNSIGNED NULL,
            detail VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_scope_audit_theater (theater_id), KEY idx_scope_audit_screen (screen_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        // One business-friendly convention throughout aurora_db: room names
        // are simply “Phòng 01”, “Phòng 02”, ... inside each cinema.  Technical
        // format/details remain in screen_type and never clutter user-facing
        // selections. Seat counts are deliberately untouched.
        $needsRename = $this->scalar("SELECT COUNT(*) FROM screens WHERE name LIKE '% - %'");
        if ((int)$needsRename > 0) {
            $rooms = $this->rows("SELECT id, theater_id FROM screens WHERE theater_id IS NOT NULL ORDER BY theater_id ASC, id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
            $roomNumbers = array();
            foreach ($rooms as $room) {
                $theaterId = (int)$room['theater_id'];
                if (!isset($roomNumbers[$theaterId])) $roomNumbers[$theaterId] = 0;
                $roomNumbers[$theaterId]++;
                $roomName = 'Phòng ' . str_pad((string)$roomNumbers[$theaterId], 2, '0', STR_PAD_LEFT);
                $this->db->query("UPDATE screens SET name='".$this->db->real_escape_string($roomName)."' WHERE id=".(int)$room['id']); // Cập nhật dữ liệu (UPDATE) trên bảng `screens`
            }
        }
        // The aggregate is controlled by rooms, never manually entered.
        $theaters = $this->rows("SELECT id FROM theaters"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        foreach ($theaters as $theater) {
            $theaterId = (int)$theater['id'];
            $count = (int)$this->scalar("SELECT COUNT(*) FROM screens WHERE theater_id={$theaterId}");
            $this->db->query("UPDATE theaters SET total_screens={$count} WHERE id={$theaterId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `theaters`
        }
    }

    /** Keep the theater master profile compatible with existing aurora_db data. */
    private function ensureTheaterProfileSchema()
    {
        $columns = array(
            'theater_code' => 'VARCHAR(30) NULL',
            'phone' => 'VARCHAR(20) NULL',
            'status' => "VARCHAR(20) NOT NULL DEFAULT 'active'",
            'ward' => 'VARCHAR(100) NULL',
            'district' => 'VARCHAR(100) NULL',
            'email' => 'VARCHAR(150) NULL',
            'timezone' => "VARCHAR(50) NOT NULL DEFAULT 'Asia/Ho_Chi_Minh'",
            'opening_time' => "TIME NOT NULL DEFAULT '08:00:00'",
            'closing_time' => "TIME NOT NULL DEFAULT '23:30:00'",
            'latitude' => 'DECIMAL(10,7) NULL',
            'longitude' => 'DECIMAL(10,7) NULL',
            'description' => 'VARCHAR(500) NULL'
        );
        foreach ($columns as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM theaters LIKE '{$column}'");
            if (!$exists || $exists->num_rows === 0) {
                if (!$this->db->query("ALTER TABLE theaters ADD COLUMN {$column} {$definition}")) {
                    throw new Exception('Không thể nâng cấp hồ sơ rạp: '.$this->db->error);
                }
            }
        }
        // Some early aurora_db installations used VARCHAR(120). Only alter
        // that legacy schema once; overview requests must remain read-fast.
        $nameColumn = $this->db->query("SHOW COLUMNS FROM theaters LIKE 'name'");
        $nameDefinition = $nameColumn && $nameColumn->num_rows ? $nameColumn->fetch_assoc() : null;
        if ($nameDefinition && strtolower((string)$nameDefinition['Type']) !== 'varchar(150)'
            && !$this->db->query('ALTER TABLE theaters MODIFY name VARCHAR(150) NOT NULL')) {
            throw new Exception('Không thể chuẩn hóa tên rạp: '.$this->db->error);
        }
        if (!$this->db->query("UPDATE theaters SET theater_code=CONCAT('AUR-',LPAD(id,3,'0')) WHERE theater_code IS NULL OR theater_code=''")) { // Cập nhật dữ liệu (UPDATE) trên bảng `theaters`
            throw new Exception('Không thể chuẩn hóa mã rạp hiện có: '.$this->db->error);
        }
        $index = $this->db->query("SHOW INDEX FROM theaters WHERE Key_name='uq_theaters_code'");
        if (!$index || $index->num_rows === 0) {
            if (!$this->db->query('CREATE UNIQUE INDEX uq_theaters_code ON theaters (theater_code)')) {
                throw new Exception('Không thể tạo ràng buộc mã rạp: '.$this->db->error);
            }
        }
    }

    /**
     * POS employees and selling sessions are shared by TMS and the POS app.
     * Keep this migration here so an existing aurora_db installation is
     * upgraded before a cinema administrator reads or changes the data.
     */
    private function ensurePosManagementSchema()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS pos_counter_roles (
            code VARCHAR(30) NOT NULL PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(255) NOT NULL,
            can_sell_tickets TINYINT(1) NOT NULL DEFAULT 0,
            can_sell_concessions TINYINT(1) NOT NULL DEFAULT 0,
            can_redeem_online_booking TINYINT(1) NOT NULL DEFAULT 0,
            can_sell_merchandise TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        $this->db->query("INSERT INTO pos_counter_roles (code,name,description,can_sell_tickets,can_sell_concessions,can_redeem_online_booking,can_sell_merchandise,is_active,sort_order,updated_at) VALUES
            ('box_ticket','Box Ticket','Bán vé tại quầy, chọn ghế và đổi vé online',1,0,1,0,1,10,NOW()),
            ('concession','Concession','Bán bắp nước, thức ăn và combo',0,1,0,0,1,20,NOW()),
            ('merchandise','Merchandise','Bán quà lưu niệm và sản phẩm phim',0,0,0,1,1,30,NOW())
            ON DUPLICATE KEY UPDATE name=VALUES(name),description=VALUES(description),can_sell_tickets=VALUES(can_sell_tickets),can_sell_concessions=VALUES(can_sell_concessions),can_redeem_online_booking=VALUES(can_redeem_online_booking),can_sell_merchandise=VALUES(can_sell_merchandise),is_active=VALUES(is_active),sort_order=VALUES(sort_order),updated_at=NOW()");
        // Counters belong to a theater. This avoids a free-text counter being
        // shared accidentally by separate cinemas and makes the selector a
        // trustworthy operational data source.
        $this->db->query("CREATE TABLE IF NOT EXISTS pos_counters (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            theater_id BIGINT UNSIGNED NOT NULL,
            counter_code VARCHAR(60) NOT NULL,
            counter_name VARCHAR(120) NOT NULL,
            counter_role_code VARCHAR(30) NOT NULL DEFAULT 'box_ticket',
            status ENUM('active','inactive','maintenance') NOT NULL DEFAULT 'active',
            sort_order INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_pos_counter_theater_code (theater_id,counter_code),
            KEY idx_pos_counter_theater_status (theater_id,status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        // Give each existing theater a sensible editable starting set. These
        // rows are stored in aurora_db and never overwrite local changes.
        $this->db->query("INSERT IGNORE INTO pos_counters (theater_id,counter_code,counter_name,counter_role_code,status,sort_order,created_at) SELECT id,'QUAY-01','Quầy 01','box_ticket','active',10,NOW() FROM theaters"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_counters`
        $this->db->query("INSERT IGNORE INTO pos_counters (theater_id,counter_code,counter_name,counter_role_code,status,sort_order,created_at) SELECT t.id,'QUAY-02','Quầy 02','concession','active',20,NOW() FROM theaters t WHERE (SELECT COUNT(*) FROM screens sc WHERE sc.theater_id=t.id)>=2"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_counters`
        $this->db->query("INSERT IGNORE INTO pos_counters (theater_id,counter_code,counter_name,counter_role_code,status,sort_order,created_at) SELECT t.id,'QUAY-03','Quầy 03','merchandise','active',30,NOW() FROM theaters t WHERE (SELECT COUNT(*) FROM screens sc WHERE sc.theater_id=t.id)>=5"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_counters`
        $this->db->query("CREATE TABLE IF NOT EXISTS pos_users (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(60) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(120) NOT NULL,
            phone VARCHAR(20) NULL,
            employee_code VARCHAR(30) NULL,
            role ENUM('cashier','supervisor','admin') NOT NULL DEFAULT 'cashier',
            counter_role_code VARCHAR(30) NOT NULL DEFAULT 'box_ticket',
            status ENUM('active','inactive','locked') NOT NULL DEFAULT 'active',
            theater_id BIGINT UNSIGNED NOT NULL,
            counter_code VARCHAR(60) NOT NULL DEFAULT 'QUAY-01',
            last_login_at DATETIME NULL,
            issued_by_tms_user_id BIGINT UNSIGNED NULL,
            issued_by_name VARCHAR(120) NULL,
            updated_by_tms_user_id BIGINT UNSIGNED NULL,
            updated_by_name VARCHAR(120) NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_pos_users_username (username),
            KEY idx_pos_users_theater (theater_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        $userColumns = array(
            'counter_role_code' => "VARCHAR(30) NOT NULL DEFAULT 'box_ticket'",
            'employee_code' => 'VARCHAR(30) NULL',
            'issued_by_tms_user_id' => 'BIGINT UNSIGNED NULL',
            'issued_by_name' => 'VARCHAR(120) NULL',
            'updated_by_tms_user_id' => 'BIGINT UNSIGNED NULL',
            'updated_by_name' => 'VARCHAR(120) NULL'
        );
        foreach ($userColumns as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM pos_users LIKE '{$column}'");
            if (!$exists || $exists->num_rows === 0) $this->db->query("ALTER TABLE pos_users ADD COLUMN {$column} {$definition}");
        }
        $employeeIndex = $this->db->query("SHOW INDEX FROM pos_users WHERE Key_name='uq_pos_users_theater_employee'");
        if (!$employeeIndex || $employeeIndex->num_rows === 0) $this->db->query("CREATE UNIQUE INDEX uq_pos_users_theater_employee ON pos_users (theater_id, employee_code)");

        $this->db->query("CREATE TABLE IF NOT EXISTS pos_shifts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            theater_id BIGINT UNSIGNED NOT NULL,
            cinema_name VARCHAR(120) NOT NULL,
            counter VARCHAR(60) NOT NULL,
            initial_cash DECIMAL(12,2) NOT NULL DEFAULT 0,
            cash_at_close DECIMAL(12,2) NULL,
            expected_cash DECIMAL(12,2) NULL,
            cash_difference DECIMAL(12,2) NULL,
            sales_areas VARCHAR(255) NOT NULL DEFAULT 'box_ticket',
            status ENUM('active','paused','closed') NOT NULL DEFAULT 'active',
            opened_at DATETIME NOT NULL,
            closed_at DATETIME NULL,
            notes TEXT NULL,
            close_note TEXT NULL,
            closed_by VARCHAR(120) NULL,
            business_date DATE NULL,
            auto_closed TINYINT(1) NOT NULL DEFAULT 0,
            close_reason VARCHAR(40) NULL,
            authorized_by_tms_user_id BIGINT UNSIGNED NULL,
            authorized_by_name VARCHAR(120) NULL,
            authorized_by_role VARCHAR(30) NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            KEY idx_pos_shifts_user_status (user_id, status),
            KEY idx_pos_shifts_theater (theater_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        $shiftColumns = array(
            'expected_cash' => 'DECIMAL(12,2) NULL',
            'cash_difference' => 'DECIMAL(12,2) NULL',
            'sales_areas' => "VARCHAR(255) NOT NULL DEFAULT 'box_ticket'",
            'close_note' => 'TEXT NULL',
            'closed_by' => 'VARCHAR(120) NULL',
            'business_date' => 'DATE NULL',
            'auto_closed' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'close_reason' => 'VARCHAR(40) NULL',
            'authorized_by_tms_user_id' => 'BIGINT UNSIGNED NULL',
            'authorized_by_name' => 'VARCHAR(120) NULL',
            'authorized_by_role' => 'VARCHAR(30) NULL'
        );
        foreach ($shiftColumns as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM pos_shifts LIKE '{$column}'");
            if (!$exists || $exists->num_rows === 0) $this->db->query("ALTER TABLE pos_shifts ADD COLUMN {$column} {$definition}");
        }
        // Phiên được tạo bởi POS cũ hoặc không có danh tính người cấp quyền
        // không phải phiên nghiệp vụ hợp lệ. Đóng một lần để không tiếp tục
        // xuất hiện là "Đang bán" và không cho POS tái sử dụng.
        $this->db->query("UPDATE pos_shifts SET status='closed',closed_at=COALESCE(closed_at,NOW()),
            close_note=CASE WHEN close_note IS NULL OR TRIM(close_note)='' THEN 'Hệ thống đóng phiên tự tạo không có người cấp quyền hợp lệ.' ELSE close_note END,
            closed_by='Hệ thống kiểm soát phiên',updated_at=NOW()
            WHERE status IN ('active','paused') AND (
              authorized_by_name IS NULL OR TRIM(authorized_by_name)='' OR authorized_by_name='Aurora TMS - đồng bộ phiên cũ'
              OR authorized_by_role IS NULL OR authorized_by_role NOT IN ('super_admin','cinema_admin','supervisor')
            )");
        $this->db->query("UPDATE pos_shifts SET sales_areas=REPLACE(sales_areas,'box_office','box_ticket') WHERE sales_areas LIKE '%box_office%'"); // Cập nhật dữ liệu (UPDATE) trên bảng `pos_shifts`
        $this->db->query("ALTER TABLE pos_shifts MODIFY sales_areas VARCHAR(255) NOT NULL DEFAULT 'box_ticket'");
        $workScheduleColumn = $this->db->query("SHOW COLUMNS FROM pos_shifts LIKE 'work_schedule_id'");
        if (!$workScheduleColumn || $workScheduleColumn->num_rows === 0) $this->db->query("ALTER TABLE pos_shifts ADD COLUMN work_schedule_id BIGINT UNSIGNED NULL");
        $this->db->query("UPDATE pos_shifts SET business_date=DATE(opened_at) WHERE business_date IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `pos_shifts`

        $this->db->query("CREATE TABLE IF NOT EXISTS pos_work_schedules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            theater_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            start_time TIME NOT NULL,
            end_time TIME NOT NULL,
            sales_areas VARCHAR(255) NOT NULL,
            counter VARCHAR(60) NOT NULL,
            initial_cash DECIMAL(12,2) NOT NULL DEFAULT 0,
            status ENUM('scheduled','confirmed','active','completed','cancelled') NOT NULL DEFAULT 'scheduled',
            linked_shift_id BIGINT UNSIGNED NULL,
            notes VARCHAR(1000) NULL,
            created_by_tms_user_id BIGINT UNSIGNED NULL,
            created_by_name VARCHAR(120) NOT NULL,
            updated_by_tms_user_id BIGINT UNSIGNED NULL,
            updated_by_name VARCHAR(120) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_pos_work_assignment (theater_id,user_id,work_date,start_time),
            KEY idx_pos_work_date_status (theater_id,work_date,status),
            KEY idx_pos_work_counter (theater_id,counter,work_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
        $this->db->query("UPDATE pos_work_schedules SET sales_areas=REPLACE(sales_areas,'box_office','box_ticket') WHERE sales_areas LIKE '%box_office%'"); // Cập nhật dữ liệu (UPDATE) trên bảng `pos_work_schedules`

        if ($this->tableExists('orders')) {
            $shiftColumn = $this->db->query("SHOW COLUMNS FROM orders LIKE 'pos_shift_id'");
            if (!$shiftColumn || $shiftColumn->num_rows === 0) $this->db->query("ALTER TABLE orders ADD COLUMN pos_shift_id BIGINT UNSIGNED NULL");
            $shiftIndex = $this->db->query("SHOW INDEX FROM orders WHERE Key_name='idx_orders_pos_shift'");
            if (!$shiftIndex || $shiftIndex->num_rows === 0) $this->db->query("CREATE INDEX idx_orders_pos_shift ON orders (pos_shift_id)");
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS pos_management_audit_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            theater_id BIGINT UNSIGNED NOT NULL,
            pos_user_id BIGINT UNSIGNED NULL,
            actor_user_id BIGINT UNSIGNED NULL,
            actor_name VARCHAR(120) NOT NULL,
            action_name VARCHAR(50) NOT NULL,
            detail VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_pos_management_theater_created (theater_id,created_at),
            KEY idx_pos_management_user_created (pos_user_id,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");
    }

    public function posCounterRoles()
    {
        $this->requirePosManagementAccess();
        $rows=$this->rows("SELECT code,name,description,can_sell_tickets,can_sell_concessions,can_redeem_online_booking,can_sell_merchandise FROM pos_counter_roles WHERE is_active=1 ORDER BY sort_order,name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_counter_roles`
        foreach($rows as &$row){foreach(array('can_sell_tickets','can_sell_concessions','can_redeem_online_booking','can_sell_merchandise') as $field)$row[$field]=(int)$row[$field];} unset($row);
        jsonResponse(array('success'=>true,'data'=>$rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function posCounters()
    {
        $role = $this->requirePosSessionAccess();
        $theaterId = $this->posManagementTheaterId($role, array(), true);
        $rows = $this->rows("SELECT pc.id,pc.theater_id,pc.counter_code,pc.counter_name,pc.counter_role_code,pc.status,pc.sort_order,
            (SELECT ps.id FROM pos_shifts ps WHERE ps.theater_id=pc.theater_id AND ps.counter=pc.counter_code AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) open_shift_id
            FROM pos_counters pc WHERE pc.theater_id={$theaterId} ORDER BY pc.sort_order,pc.counter_code");
        foreach ($rows as &$row) { $row['id']=(int)$row['id']; $row['theater_id']=(int)$row['theater_id']; $row['open_shift_id']=(int)$row['open_shift_id']; }
        unset($row);
        jsonResponse(array('success'=>true,'data'=>$rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function auditPosManagement($theaterId,$posUserId,$action,$detail)
    {
        $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        $actor=!empty($_SESSION['tms_user']['full_name'])?$_SESSION['tms_user']['full_name']:'Quản trị TMS';
        $actorEsc=$this->db->real_escape_string(substr($actor,0,120)); $actionEsc=$this->db->real_escape_string(substr($action,0,50)); $detailEsc=$this->db->real_escape_string(substr($detail,0,500));
        $userValue=$posUserId>0?(int)$posUserId:'NULL'; $actorValue=$actorId>0?$actorId:'NULL';
        $this->db->query("INSERT INTO pos_management_audit_logs (theater_id,pos_user_id,actor_user_id,actor_name,action_name,detail,created_at) VALUES (".(int)$theaterId.",{$userValue},{$actorValue},'{$actorEsc}','{$actionEsc}','{$detailEsc}',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `pos_management_audit_logs`
    }

    /**
     * A selling session belongs to exactly one calendar day in aurora_db.
     * The application is request-driven on the deployed WAMP stack, so the
     * first request at/after midnight performs an idempotent rollover while
     * persisting the effective close timestamp as exactly 00:00:00.
     */
    private function enforcePosDailyRollover()
    {
        $expired=$this->rows("SELECT id,user_id,theater_id,initial_cash,opened_at,work_schedule_id
          FROM pos_shifts WHERE status IN ('active','paused') AND DATE(opened_at)<CURDATE() ORDER BY id");
        $closed=0;
        foreach($expired as $shift){
            $shiftId=(int)$shift['id'];
            $cutoff=$this->db->real_escape_string(date('Y-m-d 00:00:00',strtotime($shift['opened_at'].' +1 day')));
            $cash=(float)$this->scalar("SELECT COALESCE(SUM(CASE WHEN o.status='PAID' AND UPPER(o.payment_method)='CASH' THEN o.total_amount ELSE 0 END),0)
              FROM orders o WHERE o.cashier_id=".(int)$shift['user_id']." AND (o.pos_shift_id={$shiftId} OR (o.pos_shift_id IS NULL AND o.created_at>='".$this->db->real_escape_string($shift['opened_at'])."' AND o.created_at<'{$cutoff}'))");
            $expected=(float)$shift['initial_cash']+$cash;
            $note='Hệ thống cưỡng chế đóng phiên lúc 00:00 khi kết thúc ngày nghiệp vụ. Chưa kiểm đếm tiền mặt thực tế.';
            $noteEsc=$this->db->real_escape_string($note);
            if($this->db->query("UPDATE pos_shifts SET status='closed',business_date=DATE(opened_at),auto_closed=1,close_reason='daily_midnight_rollover',expected_cash={$expected},cash_difference=NULL,cash_at_close=NULL,closed_at='{$cutoff}',close_note='{$noteEsc}',closed_by='Hệ thống Aurora',updated_at=NOW() WHERE id={$shiftId} AND status IN ('active','paused')")){ // Cập nhật dữ liệu (UPDATE) trên bảng `pos_shifts`
                if($this->db->affected_rows>0){
                    $closed++;
                    if(!empty($shift['work_schedule_id']))$this->db->query("UPDATE pos_work_schedules SET status='completed',updated_at=NOW() WHERE id=".(int)$shift['work_schedule_id']); // Cập nhật dữ liệu (UPDATE) trên bảng `pos_work_schedules`
                    $detailEsc=$this->db->real_escape_string('Hệ thống cưỡng chế đóng phiên #'.$shiftId.' tại 00:00 khi chuyển ngày nghiệp vụ.');
                    $this->db->query("INSERT INTO pos_management_audit_logs (theater_id,pos_user_id,actor_user_id,actor_name,action_name,detail,created_at) VALUES (".(int)$shift['theater_id'].",".(int)$shift['user_id'].",NULL,'Hệ thống Aurora','SHIFT_AUTO_CLOSED','{$detailEsc}',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `pos_management_audit_logs`
                }
            }
        }
        return $closed;
    }

    private function posSessionPolicy()
    {
        $row=$this->row("SELECT NOW() server_now,CURDATE() business_date,CURTIME() server_time"); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        $serverTime=$row?(string)$row['server_time']:'00:00:00';
        $canOpen=strcmp($serverTime,'00:01:00')>=0;
        return array(
            'timezone'=>'Asia/Ho_Chi_Minh','server_now'=>$row?$row['server_now']:date('Y-m-d H:i:s'),
            'business_date'=>$row?$row['business_date']:date('Y-m-d'),'force_close_time'=>'00:00',
            'reopen_time'=>'00:01','can_open'=>$canOpen,
            'message'=>$canOpen?'Có thể cấp và mở phiên cho ngày nghiệp vụ hiện tại.':'Đang chốt ngày nghiệp vụ. Có thể mở phiên mới từ 00:01.'
        );
    }

    private function requirePosManagementAccess()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý rạp, Giám sát ca hoặc Quản lý tổng được quản lý nhân viên và phiên bán hàng.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $this->ensureCinemaOwnershipSchema();
        $this->ensurePosManagementSchema();
        return $role;
    }

    private function requirePosSessionAccess()
    {
        requireAdmin();
        $role=$this->getCurrentRole();
        if(!in_array($role,array('super_admin','cinema_admin','supervisor'),true)) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý rạp hoặc Giám sát ca được quản lý phiên bán hàng.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureCinemaOwnershipSchema();$this->ensurePosManagementSchema();
        return $role;
    }

    private function posManagementTheaterId($role, $input, $required)
    {
        if ($role === 'cinema_admin' || $role === 'supervisor') {
            $theaterId = $this->getCurrentTheaterId();
        } else {
            $theaterId = isset($input['theater_id']) ? (int)$input['theater_id'] : (isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0);
        }
        if ($required && $theaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp cần quản lý.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($theaterId > 0 && !(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$theaterId}")) {
            jsonResponse(array('success' => false, 'message' => 'Rạp được chọn không tồn tại trong aurora_db.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        return $theaterId;
    }

    private function posSalesAggregateForShift($shift)
    {
        $shiftId=(int)$shift['id']; $userId=(int)$shift['user_id'];
        $opened=$this->db->real_escape_string($shift['opened_at']);
        $closed=!empty($shift['closed_at'])?"'".$this->db->real_escape_string($shift['closed_at'])."'":'NOW()';
        $row=$this->row("SELECT COUNT(DISTINCT o.id) order_count,
            COALESCE(SUM(CASE WHEN o.status='PAID' THEN o.total_amount ELSE 0 END),0) total_revenue,
            COALESCE(SUM(CASE WHEN o.status='PAID' AND UPPER(o.payment_method)='CASH' THEN o.total_amount ELSE 0 END),0) cash_revenue,
            COALESCE(SUM(CASE WHEN o.status='PAID' AND UPPER(o.payment_method)<>'CASH' THEN o.total_amount ELSE 0 END),0) non_cash_revenue
          FROM orders o WHERE o.cashier_id={$userId}
            AND (o.pos_shift_id={$shiftId} OR (o.pos_shift_id IS NULL AND o.created_at>='{$opened}' AND o.created_at<={$closed}))");
        return $row?$row:array('order_count'=>0,'total_revenue'=>0,'cash_revenue'=>0,'non_cash_revenue'=>0);
    }

    public function posStaff()
    {
        $role = $this->requirePosManagementAccess();
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $input = $method === 'GET' ? array() : requestJson();
        $theaterId = $this->posManagementTheaterId($role, $input, $method !== 'GET');

        if ($method === 'GET') {
            $where = array("pu.role IN ('cashier','supervisor')");
            if ($theaterId > 0) $where[] = 'pu.theater_id=' . $theaterId;
            $summaryWhere=implode(' AND ',$where);
            if (!empty($_GET['q'])) {
                $q = $this->db->real_escape_string(trim((string)$_GET['q']));
                $where[] = "(pu.full_name LIKE '%{$q}%' OR pu.employee_code LIKE '%{$q}%' OR pu.username LIKE '%{$q}%' OR pu.phone LIKE '%{$q}%')";
            }
            if (!empty($_GET['status']) && in_array($_GET['status'], array('active','inactive','locked'), true)) {
                $where[] = "pu.status='" . $this->db->real_escape_string($_GET['status']) . "'";
            }
            $rows = $this->rows("SELECT pu.id,pu.employee_code,pu.username,pu.full_name,pu.phone,pu.role,pu.status,pu.theater_id,pu.last_login_at,pu.created_at,pu.updated_at,pu.issued_by_tms_user_id,pu.issued_by_name,pu.updated_by_tms_user_id,pu.updated_by_name,t.name theater_name,
                (SELECT ps.id FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) open_shift_id,
                (SELECT ps.status FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) shift_status,
                (SELECT COUNT(*) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_orders,
                (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_revenue
              FROM pos_users pu LEFT JOIN theaters t ON t.id=pu.theater_id
              WHERE " . implode(' AND ', $where) . " ORDER BY FIELD(pu.status,'active','locked','inactive'),pu.full_name,pu.id");
            $summary = array('total'=>0,'active'=>0,'working'=>0,'locked'=>0,'inactive'=>0,'cashiers'=>0,'supervisors'=>0,'today_orders'=>0,'today_revenue'=>0);
            foreach ($rows as &$row) {
                $row['id']=(int)$row['id']; $row['theater_id']=(int)$row['theater_id']; $row['open_shift_id']=(int)$row['open_shift_id'];
                $row['today_orders']=(int)$row['today_orders']; $row['today_revenue']=(float)$row['today_revenue'];
                foreach(array('can_sell_tickets','can_sell_concessions','can_redeem_online_booking','can_sell_merchandise') as $field)$row[$field]=(int)$row[$field];
            }
            unset($row);
            $summaryRows=$this->rows("SELECT pu.status,pu.role,
                (SELECT COUNT(*) FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused')) open_shifts,
                (SELECT COUNT(*) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_orders,
                (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_revenue
              FROM pos_users pu WHERE {$summaryWhere}");
            $summary['total']=count($summaryRows);
            foreach($summaryRows as $summaryRow){if($summaryRow['status']==='active')$summary['active']++;if($summaryRow['status']==='locked')$summary['locked']++;if($summaryRow['status']==='inactive')$summary['inactive']++;if($summaryRow['role']==='cashier')$summary['cashiers']++;else if($summaryRow['role']==='supervisor')$summary['supervisors']++;if((int)$summaryRow['open_shifts']>0)$summary['working']++;$summary['today_orders']+=(int)$summaryRow['today_orders'];$summary['today_revenue']+=(float)$summaryRow['today_revenue'];}
            jsonResponse(array('success'=>true,'data'=>$rows,'summary'=>$summary)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if ($method === 'DELETE') {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
            if ($id <= 0) jsonResponse(array('success'=>false,'message'=>'Nhân viên không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $scope = $role === 'cinema_admin' ? " AND theater_id={$theaterId}" : ($theaterId > 0 ? " AND theater_id={$theaterId}" : '');
            if (!(int)$this->scalar("SELECT COUNT(*) FROM pos_users WHERE id={$id} AND role IN ('cashier','supervisor'){$scope}")) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhân viên trong rạp phụ trách.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ((int)$this->scalar("SELECT COUNT(*) FROM pos_shifts WHERE user_id={$id} AND status IN ('active','paused')")) jsonResponse(array('success'=>false,'message'=>'Hãy đóng phiên bán hàng đang mở trước khi ngưng nhân viên.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if (!$this->db->query("UPDATE pos_users SET status='inactive',updated_at=NOW() WHERE id={$id}{$scope}")) jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật nhân viên: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->auditPosManagement($theaterId,$id,'STAFF_DEACTIVATED','Ngưng tài khoản nhân viên bán hàng và giữ nguyên lịch sử nghiệp vụ.');
            jsonResponse(array('success'=>true,'message'=>'Đã ngưng tài khoản bán hàng; lịch sử phiên và đơn hàng vẫn được giữ lại.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if ($method !== 'POST' && $method !== 'PUT') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $id = isset($input['id']) ? (int)$input['id'] : 0;
        $fullName = trim(isset($input['full_name']) ? (string)$input['full_name'] : '');
        $phone = trim(isset($input['phone']) ? (string)$input['phone'] : '');
        $phone = preg_replace('/[^0-9+]/', '', $phone);
        $username = $phone;
        $employeeCode = $phone;
        $posRole = isset($input['role']) && in_array($input['role'],array('cashier','supervisor'),true) ? $input['role'] : 'cashier';
        if ($id > 0 && !isset($input['role'])) {
            $existingRole = $this->row("SELECT role FROM pos_users WHERE id={$id} AND theater_id={$theaterId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_users`
            if ($existingRole && in_array($existingRole['role'],array('cashier','supervisor'),true)) $posRole = $existingRole['role'];
        }
        $status = isset($input['status']) && in_array($input['status'],array('active','inactive','locked'),true) ? $input['status'] : 'active';
        $password = isset($input['password']) ? (string)$input['password'] : '';
        if (strlen($fullName)<2 || strlen($fullName)>120) jsonResponse(array('success'=>false,'message'=>'Họ tên nhân viên phải có từ 2 đến 120 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!preg_match('/^\+?[0-9]{9,15}$/',$phone)) jsonResponse(array('success'=>false,'message'=>'Mã nhân viên / số điện thoại cần có từ 9 đến 15 chữ số.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($password==='' && $id===0) $password='88888888';
        if ($id===0 && strlen($password)<4) jsonResponse(array('success'=>false,'message'=>'Mật khẩu ban đầu cần ít nhất 4 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($password!=='' && (strlen($password)<4 || strlen($password)>128)) jsonResponse(array('success'=>false,'message'=>'Mật khẩu cần có từ 4 đến 128 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $fullNameEsc=$this->db->real_escape_string($fullName); $usernameEsc=$this->db->real_escape_string($username); $phoneEsc=$this->db->real_escape_string($phone);
        $employeeEsc=$this->db->real_escape_string($employeeCode);
        $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        $actorName=!empty($_SESSION['tms_user']['full_name'])?(string)$_SESSION['tms_user']['full_name']:'Quản trị TMS';
        $actorNameEsc=$this->db->real_escape_string(substr($actorName,0,120));
        $actorIdSql=$actorId>0?(string)$actorId:'NULL';
        $duplicateId = (int)$this->scalar("SELECT id FROM pos_users WHERE username='{$usernameEsc}' AND id<>".$id." LIMIT 1");
        if ($duplicateId) jsonResponse(array('success'=>false,'message'=>'Mã nhân viên / số điện thoại đã được sử dụng.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $duplicateEmployee = (int)$this->scalar("SELECT id FROM pos_users WHERE theater_id={$theaterId} AND employee_code='{$employeeEsc}' AND id<>".$id." LIMIT 1");
        if ($duplicateEmployee) jsonResponse(array('success'=>false,'message'=>'Mã nhân viên / số điện thoại đã tồn tại tại rạp này.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($id>0) {
            if (!(int)$this->scalar("SELECT COUNT(*) FROM pos_users WHERE id={$id} AND theater_id={$theaterId} AND role IN ('cashier','supervisor')")) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhân viên trong rạp phụ trách.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($status!=='active' && (int)$this->scalar("SELECT COUNT(*) FROM pos_shifts WHERE user_id={$id} AND status IN ('active','paused')")) jsonResponse(array('success'=>false,'message'=>'Không thể khóa/ngưng nhân viên khi phiên bán hàng còn mở.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $passwordSql='';
            if ($password!=='') { $hash=$this->db->real_escape_string('sha256:aurora-pos-local-2026:'.hash('sha256','aurora-pos-local-2026:'.$password)); $passwordSql=",password_hash='{$hash}'"; }
            $sql="UPDATE pos_users SET employee_code='{$employeeEsc}',username='{$usernameEsc}',full_name='{$fullNameEsc}',phone='{$phoneEsc}',role='{$posRole}',status='{$status}',updated_by_tms_user_id={$actorIdSql},updated_by_name='{$actorNameEsc}',updated_at=NOW(){$passwordSql} WHERE id={$id} AND theater_id={$theaterId}";
            if (!$this->db->query($sql)) jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật nhân viên: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->auditPosManagement($theaterId,$id,'STAFF_UPDATED','Cập nhật thông tin nhân viên hoặc tài khoản POS.');
            jsonResponse(array('success'=>true,'message'=>'Đã cập nhật hồ sơ và quyền đăng nhập POS.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $hash=$this->db->real_escape_string('sha256:aurora-pos-local-2026:'.hash('sha256','aurora-pos-local-2026:'.$password));
        $sql="INSERT INTO pos_users (employee_code,username,password_hash,full_name,phone,role,status,theater_id,issued_by_tms_user_id,issued_by_name,updated_by_tms_user_id,updated_by_name,created_at,updated_at) VALUES ('{$employeeEsc}','{$usernameEsc}','{$hash}','{$fullNameEsc}','{$phoneEsc}','{$posRole}','{$status}',{$theaterId},{$actorIdSql},'{$actorNameEsc}',{$actorIdSql},'{$actorNameEsc}',NOW(),NOW())"; // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
        if (!$this->db->query($sql)) jsonResponse(array('success'=>false,'message'=>'Không thể tạo nhân viên: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $createdId=(int)$this->db->insert_id; $this->auditPosManagement($theaterId,$createdId,'STAFF_CREATED','Tạo nhân viên bán hàng và cấp tài khoản đăng nhập POS.');
        jsonResponse(array('success'=>true,'message'=>'Đã tạo nhân viên bán hàng và tài khoản đăng nhập POS.','data'=>array('id'=>$createdId)),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function posStaffDetail()
    {
        $role=$this->requirePosManagementAccess();
        $id=isset($_GET['id'])?(int)$_GET['id']:0;
        $theaterId=$this->posManagementTheaterId($role,array(),false);
        if($id<=0) jsonResponse(array('success'=>false,'message'=>'Nhân viên không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $scope=$theaterId>0?' AND pu.theater_id='.$theaterId:'';
        $staff=$this->row("SELECT pu.id,pu.employee_code,pu.username,pu.full_name,pu.phone,pu.role,pu.status,pu.theater_id,pu.last_login_at,pu.created_at,pu.updated_at,pu.issued_by_tms_user_id,pu.issued_by_name,pu.updated_by_tms_user_id,pu.updated_by_name,t.name theater_name,t.address theater_address,
          (SELECT ps.id FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) open_shift_id,
          (SELECT ps.status FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) shift_status,
          (SELECT COUNT(*) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_orders,
          (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.cashier_id=pu.id AND o.status='PAID' AND DATE(o.created_at)=CURDATE()) today_revenue
          FROM pos_users pu LEFT JOIN theaters t ON t.id=pu.theater_id
          WHERE pu.id={$id} AND pu.role IN ('cashier','supervisor'){$scope} LIMIT 1");
        if(!$staff) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhân viên trong phạm vi rạp phụ trách.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $userId=(int)$staff['id'];
        $performance=$this->row("SELECT
            COUNT(CASE WHEN o.status='PAID' THEN 1 END) order_count,
            COALESCE(SUM(CASE WHEN o.status='PAID' THEN o.total_amount ELSE 0 END),0) revenue,
            COALESCE(AVG(CASE WHEN o.status='PAID' THEN o.total_amount ELSE NULL END),0) average_order,
            COUNT(CASE WHEN o.status='CANCELLED' THEN 1 END) cancelled_orders,
            COUNT(DISTINCT CASE WHEN o.status='PAID' THEN DATE(o.created_at) END) selling_days
          FROM orders o WHERE o.cashier_id={$userId} AND o.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)");
        if(!$performance)$performance=array('order_count'=>0,'revenue'=>0,'average_order'=>0,'cancelled_orders'=>0,'selling_days'=>0);
        $performance['order_count']=(int)$performance['order_count']; $performance['revenue']=(float)$performance['revenue'];
        $performance['average_order']=(float)$performance['average_order']; $performance['cancelled_orders']=(int)$performance['cancelled_orders']; $performance['selling_days']=(int)$performance['selling_days'];
        $paymentMethods=$this->rows("SELECT UPPER(payment_method) method,COUNT(*) order_count,COALESCE(SUM(total_amount),0) revenue FROM orders WHERE cashier_id={$userId} AND status='PAID' AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY UPPER(payment_method) ORDER BY revenue DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `orders`
        foreach($paymentMethods as &$payment){$payment['order_count']=(int)$payment['order_count'];$payment['revenue']=(float)$payment['revenue'];} unset($payment);
        $recentShifts=$this->rows("SELECT * FROM pos_shifts WHERE user_id={$userId} AND theater_id=".(int)$staff['theater_id']." ORDER BY opened_at DESC,id DESC LIMIT 8"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_shifts`
        foreach($recentShifts as &$shift){
            $sales=$this->posSalesAggregateForShift($shift); $shift['id']=(int)$shift['id']; $shift['initial_cash']=(float)$shift['initial_cash'];
            $shift['cash_at_close']=$shift['cash_at_close']===null?null:(float)$shift['cash_at_close']; $shift['order_count']=(int)$sales['order_count']; $shift['total_revenue']=(float)$sales['total_revenue']; $shift['cash_revenue']=(float)$sales['cash_revenue'];
            $shift['expected_cash']=$shift['expected_cash']===null?$shift['initial_cash']+$shift['cash_revenue']:(float)$shift['expected_cash'];
            $shift['cash_difference']=$shift['cash_difference']===null?($shift['cash_at_close']===null?null:$shift['cash_at_close']-$shift['expected_cash']):(float)$shift['cash_difference'];
        } unset($shift);
        $loginEvents=$this->rows("SELECT id,event_type,is_success,ip_address,created_at FROM pos_login_events WHERE user_id={$userId} ORDER BY created_at DESC,id DESC LIMIT 8"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_login_events`
        foreach($loginEvents as &$event){$event['id']=(int)$event['id'];$event['is_success']=(int)$event['is_success'];} unset($event);
        $staff['id']=(int)$staff['id']; $staff['theater_id']=(int)$staff['theater_id']; $staff['open_shift_id']=(int)$staff['open_shift_id']; $staff['today_orders']=(int)$staff['today_orders']; $staff['today_revenue']=(float)$staff['today_revenue'];
        $managementEvents=$this->rows("SELECT id,actor_name,action_name,detail,created_at FROM pos_management_audit_logs WHERE pos_user_id={$userId} AND theater_id=".(int)$staff['theater_id']." ORDER BY created_at DESC,id DESC LIMIT 8"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_management_audit_logs`
        jsonResponse(array('success'=>true,'data'=>array('staff'=>$staff,'performance_30_days'=>$performance,'payment_methods'=>$paymentMethods,'recent_shifts'=>$recentShifts,'login_events'=>$loginEvents,'management_events'=>$managementEvents))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function posSessions()
    {
        $role = $this->requirePosSessionAccess();
        $autoClosedCount=$this->enforcePosDailyRollover();
        $sessionPolicy=$this->posSessionPolicy();
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $input = $method === 'GET' ? array() : requestJson();
        $theaterId = $this->posManagementTheaterId($role,$input,$method!=='GET');
        if ($method === 'GET') {
            $where=array("pu.role IN ('cashier','supervisor')");
            if ($theaterId>0) $where[]='ps.theater_id='.$theaterId;
            $date=isset($_GET['date'])?trim((string)$_GET['date']):date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) jsonResponse(array('success'=>false,'message'=>'Ngày xem phiên không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $dateEsc=$this->db->real_escape_string($date);
            $view=isset($_GET['view'])?strtolower(trim((string)$_GET['view'])):'today';
            if (!in_array($view,array('today','history'),true)) jsonResponse(array('success'=>false,'message'=>'Chế độ xem phiên không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($view === 'history') {
                // A shift is grouped by its business day (the day it opened),
                // even when automatic rollover closes it at 00:00 the next day.
                $where[]="ps.status='closed' AND COALESCE(ps.business_date,DATE(ps.opened_at))<'{$dateEsc}'";
            } else {
                // Keep every shift on exactly one operational day. In
                // particular, a shift auto-closed at midnight stays on the
                // day it opened and does not leak into the following day's list.
                $where[]="COALESCE(ps.business_date,DATE(ps.opened_at))='{$dateEsc}'";
            }
            if (!empty($_GET['status']) && in_array($_GET['status'],array('active','paused','closed'),true)) $where[]="ps.status='".$this->db->real_escape_string($_GET['status'])."'";
            $rows=$this->rows("SELECT ps.*,pu.employee_code,pu.full_name,pu.username,pu.phone,pu.role,t.name theater_name
              FROM pos_shifts ps INNER JOIN pos_users pu ON pu.id=ps.user_id LEFT JOIN theaters t ON t.id=ps.theater_id
              WHERE ".implode(' AND ',$where)." ORDER BY ps.opened_at DESC,ps.id DESC");
            $summary=array('total'=>count($rows),'active'=>0,'paused'=>0,'closed'=>0,'order_count'=>0,'total_revenue'=>0,'cash_difference'=>0);
            foreach($rows as &$row){
                $sales=$this->posSalesAggregateForShift($row);
                $row['order_count']=$sales['order_count']; $row['total_revenue']=$sales['total_revenue']; $row['cash_revenue']=$sales['cash_revenue']; $row['non_cash_revenue']=$sales['non_cash_revenue'];
                $row['id']=(int)$row['id']; $row['user_id']=(int)$row['user_id']; $row['theater_id']=(int)$row['theater_id'];
                $row['initial_cash']=(float)$row['initial_cash']; $row['cash_at_close']=$row['cash_at_close']===null?null:(float)$row['cash_at_close'];
                $row['sales_areas']=$row['sales_areas']===''?array():explode(',',$row['sales_areas']);
                $row['order_count']=(int)$row['order_count']; $row['total_revenue']=(float)$row['total_revenue']; $row['cash_revenue']=(float)$row['cash_revenue']; $row['non_cash_revenue']=(float)$row['non_cash_revenue'];
                $row['expected_cash']=$row['expected_cash']===null?$row['initial_cash']+$row['cash_revenue']:(float)$row['expected_cash'];
                $row['cash_difference']=$row['cash_difference']===null?($row['cash_at_close']===null?null:$row['cash_at_close']-$row['expected_cash']):(float)$row['cash_difference'];
                $summary[$row['status']]++; $summary['order_count']+=$row['order_count']; $summary['total_revenue']+=$row['total_revenue']; if($row['cash_difference']!==null)$summary['cash_difference']+=$row['cash_difference'];
            }
            $availableStaff=$this->rows("SELECT pu.id,pu.employee_code,pu.username,pu.full_name,pu.phone,pu.role,pu.status,pu.theater_id,t.name theater_name,(SELECT ps.id FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) open_shift_id FROM pos_users pu LEFT JOIN theaters t ON t.id=pu.theater_id WHERE pu.role IN ('cashier','supervisor') AND pu.status='active'".($theaterId>0?' AND pu.theater_id='.$theaterId:'')." ORDER BY pu.full_name");
            foreach($availableStaff as &$candidate){$candidate['id']=(int)$candidate['id'];$candidate['theater_id']=(int)$candidate['theater_id'];$candidate['open_shift_id']=(int)$candidate['open_shift_id'];}unset($candidate);
            unset($row); jsonResponse(array('success'=>true,'data'=>$rows,'summary'=>$summary,'date'=>$date,'view'=>$view,'available_staff'=>$availableStaff,'session_policy'=>$sessionPolicy,'auto_closed_count'=>$autoClosedCount));
        }
        if ($method!=='POST' && $method!=='PUT') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405);
        $operation=isset($input['operation'])?strtolower(trim((string)$input['operation'])):'';
        if ($operation==='open') {
            if(empty($sessionPolicy['can_open'])) jsonResponse(array('success'=>false,'code'=>'DAILY_ROLLOVER_IN_PROGRESS','message'=>$sessionPolicy['message'],'session_policy'=>$sessionPolicy),409);
            if (empty($input['confirm_open']) || $input['confirm_open'] !== true) jsonResponse(array('success'=>false,'message'=>'Bạn phải xác nhận rõ việc cấp quyền trước khi mở phiên.'),422);
            $scheduleId=isset($input['work_schedule_id'])?(int)$input['work_schedule_id']:0;
            $schedule=null;
            if($scheduleId>0){
                $schedule=$this->row("SELECT * FROM pos_work_schedules WHERE id={$scheduleId} AND theater_id={$theaterId} LIMIT 1");
                if(!$schedule) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy ca làm việc trong rạp phụ trách.'),404);
                if(!in_array($schedule['status'],array('scheduled','confirmed'),true)) jsonResponse(array('success'=>false,'message'=>'Ca làm việc này đã mở phiên, hoàn tất hoặc bị hủy.'),409);
                if($schedule['work_date']!==date('Y-m-d')) jsonResponse(array('success'=>false,'message'=>'Chỉ có thể mở phiên cho ca làm việc trong ngày hôm nay.'),409);
                $input['user_id']=(int)$schedule['user_id'];
                if(empty($input['counter']))$input['counter']=$schedule['counter'];
                $input['sales_areas']=explode(',',(string)$schedule['sales_areas']);
                if(!isset($input['initial_cash']))$input['initial_cash']=$schedule['initial_cash'];
                if(empty($input['notes']))$input['notes']=$schedule['notes'];
            }
            $userId=isset($input['user_id'])?(int)$input['user_id']:0; $initial=isset($input['initial_cash'])?(float)$input['initial_cash']:0;
            $counter=strtoupper(trim(isset($input['counter'])?(string)$input['counter']:'')); $notes=trim(isset($input['notes'])?(string)$input['notes']:'');
            $allowedAreas=array('box_ticket','concession','merchandise');$areas=array();
            if(isset($input['sales_areas'])&&is_array($input['sales_areas']))foreach($input['sales_areas'] as $area)if(in_array($area,$allowedAreas,true)&&!in_array($area,$areas,true))$areas[]=$area;
            if($userId<=0 || $initial<0 || $initial>100000000) jsonResponse(array('success'=>false,'message'=>'Nhân viên hoặc tiền đầu phiên không hợp lệ.'),422);
            if(!$areas)jsonResponse(array('success'=>false,'message'=>'Hãy chọn ít nhất một khu vực nghiệp vụ cho phiên.'),422);
            if($counter===''||strlen($counter)>60)jsonResponse(array('success'=>false,'message'=>'Quầy bán không hợp lệ.'),422);
            $counterCheck=$this->row("SELECT id,counter_name FROM pos_counters WHERE theater_id={$theaterId} AND counter_code='".$this->db->real_escape_string($counter)."' AND status='active' LIMIT 1");
            if(!$counterCheck) jsonResponse(array('success'=>false,'message'=>'Quầy bán không hoạt động hoặc không thuộc rạp được chọn.'),422);
            $staff=$this->row("SELECT id,full_name FROM pos_users WHERE id={$userId} AND theater_id={$theaterId} AND role IN ('cashier','supervisor') AND status='active' LIMIT 1");
            if(!$staff) jsonResponse(array('success'=>false,'message'=>'Nhân viên không hoạt động hoặc không thuộc rạp phụ trách.'),404);
            if((int)$this->scalar("SELECT COUNT(*) FROM pos_shifts WHERE user_id={$userId} AND status IN ('active','paused')")) jsonResponse(array('success'=>false,'message'=>'Nhân viên này đang có một phiên chưa đóng.'),409);
            $counterEsc=$this->db->real_escape_string(substr($counter,0,60));$areasEsc=$this->db->real_escape_string(implode(',',$areas));
            if((int)$this->scalar("SELECT COUNT(*) FROM pos_shifts WHERE theater_id={$theaterId} AND counter='{$counterEsc}' AND status IN ('active','paused')")) jsonResponse(array('success'=>false,'message'=>'Quầy này đang được sử dụng bởi một phiên khác.'),409);
            $theater=$this->row("SELECT name FROM theaters WHERE id={$theaterId} LIMIT 1"); $cinemaEsc=$this->db->real_escape_string($theater['name']); $notesEsc=$this->db->real_escape_string(substr($notes,0,1000));
            $scheduleValue=$scheduleId>0?(string)$scheduleId:'NULL';
            $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;$actorName=!empty($_SESSION['tms_user']['full_name'])?$_SESSION['tms_user']['full_name']:'Quản trị TMS';$actorNameEsc=$this->db->real_escape_string(substr($actorName,0,120));$roleEsc=$this->db->real_escape_string($role);$actorIdSql=$actorId>0?(string)$actorId:'NULL';
            if(!$this->db->query("INSERT INTO pos_shifts (user_id,theater_id,cinema_name,counter,sales_areas,initial_cash,status,opened_at,business_date,auto_closed,notes,work_schedule_id,authorized_by_tms_user_id,authorized_by_name,authorized_by_role,created_at,updated_at) VALUES ({$userId},{$theaterId},'{$cinemaEsc}','{$counterEsc}','{$areasEsc}',{$initial},'active',NOW(),CURDATE(),0,'{$notesEsc}',{$scheduleValue},{$actorIdSql},'{$actorNameEsc}','{$roleEsc}',NOW(),NOW())")) jsonResponse(array('success'=>false,'message'=>'Không thể mở phiên bán hàng: '.$this->db->error),500);
            $createdShiftId=(int)$this->db->insert_id;
            if($scheduleId>0)$this->db->query("UPDATE pos_work_schedules SET status='active',linked_shift_id={$createdShiftId},updated_at=NOW() WHERE id={$scheduleId} AND theater_id={$theaterId}");
            $areaNames=array('box_ticket'=>'Box Ticket','concession'=>'Concession','merchandise'=>'Merchandise');$grantedNames=array();foreach($areas as $area)$grantedNames[]=$areaNames[$area];
            $this->auditPosManagement($theaterId,$userId,'SHIFT_AUTHORIZED',''.$actorName.' ('.($role==='supervisor'?'Giám sát ca':'Quản lý rạp').') đã cấp phiên tại '.$counter.' với quyền: '.implode(', ',$grantedNames).'.');
            jsonResponse(array('success'=>true,'message'=>'Đã cấp quyền '.implode(', ',$grantedNames).' và mở phiên bán hàng cho '.$staff['full_name'].'.','data'=>array('id'=>$createdShiftId,'sales_areas'=>$areas)),201);
        }
        $shiftId=isset($input['id'])?(int)$input['id']:0;
        $shift=$this->row("SELECT * FROM pos_shifts WHERE id={$shiftId} AND theater_id={$theaterId} LIMIT 1");
        if(!$shift) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy phiên bán hàng trong rạp phụ trách.'),404);
        if($operation==='pause' || $operation==='resume') {
            $required=$operation==='pause'?'active':'paused'; $target=$operation==='pause'?'paused':'active';
            if($shift['status']!==$required) jsonResponse(array('success'=>false,'message'=>'Trạng thái phiên đã thay đổi. Hãy tải lại dữ liệu.'),409);
            if(!$this->db->query("UPDATE pos_shifts SET status='{$target}',updated_at=NOW() WHERE id={$shiftId} AND theater_id={$theaterId} AND status='{$required}'")) jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật phiên: '.$this->db->error),500);
            $this->auditPosManagement($theaterId,(int)$shift['user_id'],$operation==='pause'?'SHIFT_PAUSED':'SHIFT_RESUMED',($operation==='pause'?'Tạm dừng':'Tiếp tục').' phiên bán hàng #'.$shiftId.'.');
            jsonResponse(array('success'=>true,'message'=>$operation==='pause'?'Đã tạm dừng phiên bán hàng.':'Đã tiếp tục phiên bán hàng.'));
        }
        if($operation!=='close') jsonResponse(array('success'=>false,'message'=>'Thao tác phiên không hợp lệ.'),422);
        if(!in_array($shift['status'],array('active','paused'),true)) jsonResponse(array('success'=>false,'message'=>'Phiên bán hàng này đã được đóng.'),409);
        $cashAtClose=isset($input['cash_at_close'])?(float)$input['cash_at_close']:-1; $closeNote=trim(isset($input['close_note'])?(string)$input['close_note']:'');
        if($cashAtClose<0 || $cashAtClose>1000000000) jsonResponse(array('success'=>false,'message'=>'Tiền mặt kiểm đếm cuối phiên không hợp lệ.'),422);
        $sales=$this->posSalesAggregateForShift($shift);
        $expected=(float)$shift['initial_cash']+(float)$sales['cash_revenue']; $difference=$cashAtClose-$expected;
        $noteEsc=$this->db->real_escape_string(substr($closeNote,0,1000)); $actor=!empty($_SESSION['tms_user']['full_name'])?$_SESSION['tms_user']['full_name']:'Quản lý rạp'; $actorEsc=$this->db->real_escape_string($actor);
        if(!$this->db->query("UPDATE pos_shifts SET status='closed',business_date=DATE(opened_at),auto_closed=0,close_reason='manual',cash_at_close={$cashAtClose},expected_cash={$expected},cash_difference={$difference},closed_at=NOW(),close_note='{$noteEsc}',closed_by='{$actorEsc}',updated_at=NOW() WHERE id={$shiftId} AND theater_id={$theaterId} AND status IN ('active','paused')")) jsonResponse(array('success'=>false,'message'=>'Không thể đóng phiên: '.$this->db->error),500);
        if(!empty($shift['work_schedule_id']))$this->db->query("UPDATE pos_work_schedules SET status='completed',updated_at=NOW() WHERE id=".(int)$shift['work_schedule_id']." AND theater_id={$theaterId}");
        $this->auditPosManagement($theaterId,(int)$shift['user_id'],'SHIFT_CLOSED','Kết phiên #'.$shiftId.', chênh lệch tiền mặt '.number_format($difference,0,'.','').' VND.');
        jsonResponse(array('success'=>true,'message'=>'Đã kết phiên. Tài khoản POS sẽ không thể đăng nhập cho đến khi được Quản lý rạp hoặc Giám sát ca mở phiên mới.','data'=>array('id'=>$shiftId,'status'=>'closed','expected_cash'=>$expected,'cash_at_close'=>$cashAtClose,'cash_difference'=>$difference)));
    }

    /** Detailed, auditable revenue report for one POS shift in aurora_db. */
    public function posSessionReport()
    {
        $role = $this->requirePosSessionAccess();
        $shiftId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($shiftId <= 0) jsonResponse(array('success'=>false,'message'=>'Mã phiên bán hàng không hợp lệ.'),422);
        $theaterId = $this->posManagementTheaterId($role, array(), false);
        $scope = $theaterId > 0 ? ' AND ps.theater_id='.$theaterId : '';
        $shift = $this->row("SELECT ps.*,pu.full_name,pu.employee_code,pu.username,t.name theater_name FROM pos_shifts ps INNER JOIN pos_users pu ON pu.id=ps.user_id LEFT JOIN theaters t ON t.id=ps.theater_id WHERE ps.id={$shiftId}{$scope} LIMIT 1");
        if (!$shift) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy phiên bán hàng trong phạm vi rạp phụ trách.'),404);

        $opened = $this->db->real_escape_string($shift['opened_at']);
        $closed = !empty($shift['closed_at']) ? "'".$this->db->real_escape_string($shift['closed_at'])."'" : 'NOW()';
        // A few older POS orders predate pos_shift_id. Keep them in the same
        // report only when they belong to this cashier and fall inside the
        // exact opening/closing window of the shift.
        $orderScope = "(o.pos_shift_id={$shiftId} OR (o.pos_shift_id IS NULL AND o.cashier_id=".(int)$shift['user_id']." AND o.created_at>='{$opened}' AND o.created_at<={$closed})) AND o.status='PAID'";
        $summary = $this->row("SELECT COUNT(*) order_count,COALESCE(SUM(o.subtotal),0) gross_revenue,COALESCE(SUM(o.discount_amount),0) promotion_discount,COALESCE(SUM(o.total_amount),0) total_revenue,COALESCE(SUM(CASE WHEN UPPER(o.payment_method)='CASH' THEN o.total_amount ELSE 0 END),0) cash_revenue,COALESCE(SUM(CASE WHEN UPPER(o.payment_method)='CARD' THEN o.total_amount ELSE 0 END),0) card_revenue,COALESCE(SUM(CASE WHEN UPPER(o.payment_method)='TRANSFER' THEN o.total_amount ELSE 0 END),0) transfer_revenue FROM orders o WHERE {$orderScope}");
        if (!$summary) $summary=array('order_count'=>0,'gross_revenue'=>0,'promotion_discount'=>0,'total_revenue'=>0,'cash_revenue'=>0,'card_revenue'=>0,'transfer_revenue'=>0);

        $items = $this->rows("SELECT oi.item_type,oi.item_code,oi.item_name,oi.quantity,oi.unit_price,COALESCE(p.category,'') product_category FROM order_items oi INNER JOIN orders o ON o.id=oi.order_id LEFT JOIN products p ON BINARY p.sku = BINARY oi.item_code WHERE {$orderScope} ORDER BY oi.item_type,oi.item_name");
        $groups = array(
            'tickets'=>array('label'=>'Vé phim','quantity'=>0,'revenue'=>0,'items'=>array()),
            'combos'=>array('label'=>'Combo bắp nước','quantity'=>0,'revenue'=>0,'items'=>array()),
            'retail'=>array('label'=>'Bán lẻ F&B','quantity'=>0,'revenue'=>0,'items'=>array()),
            'merchandise'=>array('label'=>'Hàng hóa','quantity'=>0,'revenue'=>0,'items'=>array()),
        );
        foreach ($items as $item) {
            $category = strtolower(trim((string)$item['product_category']));
            $name = strtolower(trim((string)$item['item_name']));
            if ($item['item_type'] === 'TICKET') $groupKey = 'tickets';
            elseif (in_array($category,array('merchandise','merchandising'),true)) $groupKey = 'merchandise';
            elseif (strpos($name,'combo') !== false) $groupKey = 'combos';
            else $groupKey = 'retail';
            $quantity=(int)$item['quantity']; $unit=(float)$item['unit_price']; $amount=$quantity*$unit;
            $code=(string)$item['item_code'];
            if (!isset($groups[$groupKey]['items'][$code])) $groups[$groupKey]['items'][$code]=array('code'=>$code,'name'=>$item['item_name'],'quantity'=>0,'unit_price'=>$unit,'revenue'=>0);
            $groups[$groupKey]['quantity'] += $quantity; $groups[$groupKey]['revenue'] += $amount;
            $groups[$groupKey]['items'][$code]['quantity'] += $quantity; $groups[$groupKey]['items'][$code]['revenue'] += $amount;
        }
        foreach ($groups as &$group) {
            $group['quantity']=(int)$group['quantity']; $group['revenue']=(float)$group['revenue'];
            $group['items']=array_values($group['items']);
            foreach ($group['items'] as &$line) {$line['quantity']=(int)$line['quantity'];$line['unit_price']=(float)$line['unit_price'];$line['revenue']=(float)$line['revenue'];} unset($line);
        } unset($group);
        $payments=$this->rows("SELECT UPPER(o.payment_method) method,COUNT(*) order_count,COALESCE(SUM(o.total_amount),0) revenue FROM orders o WHERE {$orderScope} GROUP BY UPPER(o.payment_method) ORDER BY revenue DESC");
        foreach($payments as &$payment){$payment['order_count']=(int)$payment['order_count'];$payment['revenue']=(float)$payment['revenue'];}unset($payment);
        $promotion=$this->row("SELECT COUNT(*) order_count,COALESCE(SUM(o.discount_amount),0) discount_amount FROM orders o WHERE {$orderScope} AND o.discount_amount>0");
        if(!$promotion)$promotion=array('order_count'=>0,'discount_amount'=>0);
        $orders=$this->rows("SELECT o.order_code,o.created_at,o.payment_method,o.subtotal,o.total_amount,o.discount_amount,COALESCE(SUM(oi.quantity),0) item_quantity,COALESCE(GROUP_CONCAT(CONCAT(oi.item_name,' ×',oi.quantity) ORDER BY oi.item_type,oi.item_name SEPARATOR ' | '),'') item_summary FROM orders o LEFT JOIN order_items oi ON oi.order_id=o.id WHERE {$orderScope} GROUP BY o.id,o.order_code,o.created_at,o.payment_method,o.subtotal,o.total_amount,o.discount_amount ORDER BY o.created_at DESC,o.id DESC LIMIT 100");
        foreach($orders as &$order){$order['subtotal']=(float)$order['subtotal'];$order['total_amount']=(float)$order['total_amount'];$order['discount_amount']=(float)$order['discount_amount'];$order['item_quantity']=(int)$order['item_quantity'];}unset($order);
        foreach(array('order_count') as $field)$summary[$field]=(int)$summary[$field];
        foreach(array('gross_revenue','promotion_discount','total_revenue','cash_revenue','card_revenue','transfer_revenue') as $field)$summary[$field]=(float)$summary[$field];
        $summary['total_quantity']=0;foreach($groups as $group)$summary['total_quantity']+=(int)$group['quantity'];
        $promotion['order_count']=(int)$promotion['order_count'];$promotion['discount_amount']=(float)$promotion['discount_amount'];
        $shift['id']=(int)$shift['id'];$shift['user_id']=(int)$shift['user_id'];$shift['theater_id']=(int)$shift['theater_id'];$shift['initial_cash']=(float)$shift['initial_cash'];$shift['cash_at_close']=$shift['cash_at_close']===null?null:(float)$shift['cash_at_close'];
        $reconciliation=array('initial_cash'=>(float)$shift['initial_cash'],'cash_revenue'=>(float)$summary['cash_revenue'],'expected_cash'=>(float)$shift['initial_cash']+(float)$summary['cash_revenue'],'cash_at_close'=>$shift['cash_at_close']===null?null:(float)$shift['cash_at_close'],'cash_difference'=>$shift['cash_at_close']===null?null:(float)$shift['cash_at_close']-((float)$shift['initial_cash']+(float)$summary['cash_revenue']));
        jsonResponse(array('success'=>true,'data'=>array('shift'=>$shift,'summary'=>$summary,'groups'=>$groups,'promotion'=>$promotion,'payments'=>$payments,'orders'=>$orders,'reconciliation'=>$reconciliation,'generated_at'=>date('Y-m-d H:i:s'))));
    }

    /** Validate the exported shift and persist a traceable PDF export event. */
    public function posSessionReportExport()
    {
        $role=$this->requirePosSessionAccess();
        $method=isset($_SERVER['REQUEST_METHOD'])?strtoupper($_SERVER['REQUEST_METHOD']):'GET';
        if($method!=='POST')jsonResponse(array('success'=>false,'message'=>'Chỉ hỗ trợ ghi nhận xuất báo cáo bằng POST.'),405);
        $input=requestJson();$format=isset($input['format'])?strtolower(trim((string)$input['format'])):'';
        if($format!=='pdf')jsonResponse(array('success'=>false,'message'=>'Định dạng báo cáo phiên không hợp lệ.'),422);
        $shiftId=isset($input['id'])?(int)$input['id']:0;
        if($shiftId<=0)jsonResponse(array('success'=>false,'message'=>'Mã phiên bán hàng không hợp lệ.'),422);
        $theaterId=$this->posManagementTheaterId($role,$input,false);$scope=$theaterId>0?' AND ps.theater_id='.$theaterId:'';
        $shift=$this->row("SELECT ps.id,ps.theater_id,ps.counter,ps.opened_at,ps.closed_at,ps.status,pu.full_name,t.name theater_name FROM pos_shifts ps INNER JOIN pos_users pu ON pu.id=ps.user_id LEFT JOIN theaters t ON t.id=ps.theater_id WHERE ps.id={$shiftId}{$scope} LIMIT 1");
        if(!$shift)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy phiên trong phạm vi rạp phụ trách.'),404);
        $user=requireAdmin();
        writeTmsAuditLog($this->db,'POS_SESSION_REPORT_EXPORTED','Đã tải báo cáo PDF phiên PS-'.str_pad($shiftId,5,'0',STR_PAD_LEFT).'.',array(
            'user_id'=>(int)$user['id'],'username'=>$user['username'],'role'=>$user['role'],'module'=>'staff',
            'entity_type'=>'pos_shift','entity_id'=>$shiftId,'severity'=>'info','status_code'=>200,
            'metadata'=>array('format'=>'pdf','theater_id'=>(int)$shift['theater_id'],'theater_name'=>$shift['theater_name'],'counter'=>$shift['counter'],'shift_status'=>$shift['status'])
        ));
        jsonResponse(array('success'=>true,'message'=>'Đã ghi nhận lần tải báo cáo PDF.','data'=>array('id'=>$shiftId,'exported_at'=>date('Y-m-d H:i:s'))));
    }

    public function posWorkSchedules()
    {
        $role=$this->requirePosManagementAccess();
        $method=isset($_SERVER['REQUEST_METHOD'])?$_SERVER['REQUEST_METHOD']:'GET';
        $input=$method==='GET'?array():requestJson();
        $theaterId=$this->posManagementTheaterId($role,$input,$method!=='GET');
        if($method==='GET'){
            $date=isset($_GET['date'])?trim((string)$_GET['date']):date('Y-m-d');
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date))jsonResponse(array('success'=>false,'message'=>'Ngày xem lịch ca không hợp lệ.'),422);
            $where=array("pws.work_date='".$this->db->real_escape_string($date)."'");
            if($theaterId>0)$where[]='pws.theater_id='.$theaterId;
            if(!empty($_GET['status'])&&in_array($_GET['status'],array('scheduled','confirmed','active','completed','cancelled'),true))$where[]="pws.status='".$this->db->real_escape_string($_GET['status'])."'";
            $rows=$this->rows("SELECT pws.*,pu.employee_code,pu.full_name,pu.username,pu.role,pu.status user_status,t.name theater_name,ps.status shift_status
                FROM pos_work_schedules pws INNER JOIN pos_users pu ON pu.id=pws.user_id
                LEFT JOIN theaters t ON t.id=pws.theater_id LEFT JOIN pos_shifts ps ON ps.id=pws.linked_shift_id
                WHERE ".implode(' AND ',$where)." ORDER BY pws.start_time,pws.id");
            $summary=array('total'=>count($rows),'scheduled'=>0,'confirmed'=>0,'active'=>0,'completed'=>0,'cancelled'=>0);
            foreach($rows as &$row){$row['id']=(int)$row['id'];$row['theater_id']=(int)$row['theater_id'];$row['user_id']=(int)$row['user_id'];$row['linked_shift_id']=$row['linked_shift_id']===null?null:(int)$row['linked_shift_id'];$row['initial_cash']=(float)$row['initial_cash'];$row['sales_areas']=$row['sales_areas']===''?array():explode(',',$row['sales_areas']);$summary[$row['status']]++;}
            unset($row);jsonResponse(array('success'=>true,'data'=>$rows,'summary'=>$summary,'date'=>$date));
        }
        if(!in_array($method,array('POST','PUT','DELETE'),true))jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405);
        $id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        if($method==='DELETE'||(isset($input['operation'])&&$input['operation']==='cancel')){
            if($id<=0)jsonResponse(array('success'=>false,'message'=>'Ca làm việc không hợp lệ.'),422);
            $schedule=$this->row("SELECT * FROM pos_work_schedules WHERE id={$id} AND theater_id={$theaterId} LIMIT 1");
            if(!$schedule)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy ca làm việc trong rạp phụ trách.'),404);
            if(in_array($schedule['status'],array('active','completed'),true))jsonResponse(array('success'=>false,'message'=>'Không thể hủy ca đã mở hoặc đã hoàn tất.'),409);
            if(!$this->db->query("UPDATE pos_work_schedules SET status='cancelled',updated_at=NOW() WHERE id={$id} AND theater_id={$theaterId}"))jsonResponse(array('success'=>false,'message'=>'Không thể hủy ca làm việc: '.$this->db->error),500);
            $this->auditPosManagement($theaterId,(int)$schedule['user_id'],'WORK_SCHEDULE_CANCELLED','Hủy kế hoạch ca #'.$id.'.');
            jsonResponse(array('success'=>true,'message'=>'Đã hủy ca làm việc và giữ lại lịch sử phân công.'));
        }
        $userId=isset($input['user_id'])?(int)$input['user_id']:0;$workDate=trim(isset($input['work_date'])?(string)$input['work_date']:'');
        $start=trim(isset($input['start_time'])?(string)$input['start_time']:'');$end=trim(isset($input['end_time'])?(string)$input['end_time']:'');
        $counter=strtoupper(trim(isset($input['counter'])?(string)$input['counter']:''));$initial=isset($input['initial_cash'])?(float)$input['initial_cash']:0;$notes=trim(isset($input['notes'])?(string)$input['notes']:'');
        $allowedAreas=array('box_ticket','concession','merchandise');$areas=array();
        if(isset($input['sales_areas'])&&is_array($input['sales_areas']))foreach($input['sales_areas'] as $area)if(in_array($area,$allowedAreas,true)&&!in_array($area,$areas,true))$areas[]=$area;
        if($userId<=0||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$workDate)||!preg_match('/^\d{2}:\d{2}$/',$start)||!preg_match('/^\d{2}:\d{2}$/',$end))jsonResponse(array('success'=>false,'message'=>'Nhân viên, ngày hoặc thời gian ca chưa hợp lệ.'),422);
        if($start>=$end)jsonResponse(array('success'=>false,'message'=>'Giờ kết thúc phải sau giờ bắt đầu trong cùng ngày làm việc.'),422);
        if(!$areas)jsonResponse(array('success'=>false,'message'=>'Hãy chọn ít nhất một khu vực bán hàng.'),422);
        if($counter===''||strlen($counter)>60)jsonResponse(array('success'=>false,'message'=>'Quầy POS không hợp lệ.'),422);
        $counterCheck=$this->row("SELECT id FROM pos_counters WHERE theater_id={$theaterId} AND counter_code='".$this->db->real_escape_string($counter)."' AND status='active' LIMIT 1");
        if(!$counterCheck)jsonResponse(array('success'=>false,'message'=>'Quầy POS không hoạt động hoặc không thuộc rạp được chọn.'),422);
        if($initial<0||$initial>100000000)jsonResponse(array('success'=>false,'message'=>'Tiền đầu ca không hợp lệ.'),422);
        $staff=$this->row("SELECT id,full_name,status FROM pos_users WHERE id={$userId} AND theater_id={$theaterId} AND role IN ('cashier','supervisor') LIMIT 1");
        if(!$staff||$staff['status']!=='active')jsonResponse(array('success'=>false,'message'=>'Nhân viên không hoạt động hoặc không thuộc rạp phụ trách.'),404);
        if($id>0){$current=$this->row("SELECT * FROM pos_work_schedules WHERE id={$id} AND theater_id={$theaterId} LIMIT 1");if(!$current)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy ca làm việc.'),404);if(in_array($current['status'],array('active','completed','cancelled'),true))jsonResponse(array('success'=>false,'message'=>'Chỉ có thể chỉnh sửa ca đang lên lịch.'),409);}
        $dateEsc=$this->db->real_escape_string($workDate);$startEsc=$this->db->real_escape_string($start);$endEsc=$this->db->real_escape_string($end);$counterEsc=$this->db->real_escape_string($counter);
        $conflictId=(int)$this->scalar("SELECT id FROM pos_work_schedules WHERE theater_id={$theaterId} AND work_date='{$dateEsc}' AND status<>'cancelled' AND id<>".$id." AND (user_id={$userId} OR counter='{$counterEsc}') AND start_time<'{$endEsc}:00' AND end_time>'{$startEsc}:00' LIMIT 1");
        if($conflictId)jsonResponse(array('success'=>false,'message'=>'Nhân viên hoặc quầy POS đã có ca trùng thời gian.'),409);
        $areasEsc=$this->db->real_escape_string(implode(',',$areas));$notesEsc=$this->db->real_escape_string(substr($notes,0,1000));
        $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;$actor=!empty($_SESSION['tms_user']['full_name'])?(string)$_SESSION['tms_user']['full_name']:'Quản trị TMS';$actorEsc=$this->db->real_escape_string(substr($actor,0,120));$actorIdSql=$actorId>0?(string)$actorId:'NULL';
        if($id>0){
            if(!$this->db->query("UPDATE pos_work_schedules SET user_id={$userId},work_date='{$dateEsc}',start_time='{$startEsc}:00',end_time='{$endEsc}:00',sales_areas='{$areasEsc}',counter='{$counterEsc}',initial_cash={$initial},notes='{$notesEsc}',updated_by_tms_user_id={$actorIdSql},updated_by_name='{$actorEsc}',updated_at=NOW() WHERE id={$id} AND theater_id={$theaterId}"))jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật ca làm việc: '.$this->db->error),500);
            $this->auditPosManagement($theaterId,$userId,'WORK_SCHEDULE_UPDATED','Cập nhật kế hoạch ca #'.$id.'.');jsonResponse(array('success'=>true,'message'=>'Đã cập nhật kế hoạch ca làm việc.'));
        }
        if(!$this->db->query("INSERT INTO pos_work_schedules (theater_id,user_id,work_date,start_time,end_time,sales_areas,counter,initial_cash,status,notes,created_by_tms_user_id,created_by_name,updated_by_tms_user_id,updated_by_name,created_at,updated_at) VALUES ({$theaterId},{$userId},'{$dateEsc}','{$startEsc}:00','{$endEsc}:00','{$areasEsc}','{$counterEsc}',{$initial},'scheduled','{$notesEsc}',{$actorIdSql},'{$actorEsc}',{$actorIdSql},'{$actorEsc}',NOW(),NOW())"))jsonResponse(array('success'=>false,'message'=>'Không thể tạo ca làm việc: '.$this->db->error),500);
        $createdId=(int)$this->db->insert_id;$this->auditPosManagement($theaterId,$userId,'WORK_SCHEDULE_CREATED','Thiết lập ca #'.$createdId.' từ '.$start.' đến '.$end.' tại '.$counter.'.');
        jsonResponse(array('success'=>true,'message'=>'Đã thiết lập ca làm việc cho '.$staff['full_name'].'.','data'=>array('id'=>$createdId)),201);
    }

    /**
     * Central ticket price matrix.  Pricing belongs to Aurora DB rather than
     * being calculated in the browser so POS, website and TMS always use one
     * approved source of truth.
     */
    private function ensureTicketPricingSchema()
    {
        $pricingColumn = $this->db->query("SHOW COLUMNS FROM ticket_types LIKE 'pricing_enabled'");
        if (!$pricingColumn || $pricingColumn->num_rows === 0) $this->db->query("ALTER TABLE ticket_types ADD COLUMN pricing_enabled TINYINT(1) NOT NULL DEFAULT 0");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_ticket_price_matrix (
            ticket_type_id BIGINT UNSIGNED NOT NULL,
            day_type VARCHAR(20) NOT NULL,
            time_slot VARCHAR(20) NOT NULL,
            price DECIMAL(12,0) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            updated_by VARCHAR(120) NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (ticket_type_id, day_type, time_slot),
            KEY idx_ticket_price_lookup (day_type, time_slot, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_ticket_price_audits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ticket_type_id BIGINT UNSIGNED NOT NULL,
            actor_username VARCHAR(120) NOT NULL,
            old_matrix TEXT NULL,
            new_matrix TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_ticket_price_audit_type (ticket_type_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_ticket_price_metadata (
            ticket_type_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            category VARCHAR(60) NOT NULL DEFAULT 'standard',
            eligibility_note VARCHAR(500) NULL,
            purchase_limit INT UNSIGNED NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_holiday_dates (
            holiday_date DATE NOT NULL PRIMARY KEY,
            holiday_name VARCHAR(120) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("INSERT IGNORE INTO tms_holiday_dates (holiday_date, holiday_name, is_active, updated_at) VALUES
            ('2026-01-01','Tết Dương lịch',1,NOW()),('2026-04-30','Ngày Giải phóng miền Nam',1,NOW()),
            ('2026-05-01','Quốc tế Lao động',1,NOW()),('2026-09-02','Quốc khánh',1,NOW())");

        $definitions = array(
            array('TICKET_REGULAR', 'Vé thường', 90000, 'Vé tiêu chuẩn áp dụng cho khách hàng phổ thông.'),
            array('TICKET_CHILD', 'Vé trẻ em', 60000, 'Áp dụng cho trẻ em theo điều kiện của rạp.'),
            array('TICKET_STUDENT', 'Vé học sinh sinh viên', 70000, 'Yêu cầu xuất trình thẻ học sinh, sinh viên hợp lệ.'),
            array('TICKET_INVITATION', 'Vé Invitation', 0, 'Vé mời theo danh sách được phê duyệt.'),
            array('TICKET_STAFF_A', 'Vé Staff A', 30000, 'Ưu đãi nội bộ nhóm Staff A.'),
            array('TICKET_STAFF_B', 'Vé Staff B', 50000, 'Ưu đãi nội bộ nhóm Staff B.'),
            array('TICKET_COUPLE', 'Vé ghế đôi', 220000, 'Giá cho một cặp ghế đôi.')
        );
        foreach ($definitions as $definition) {
            $code = $this->db->real_escape_string($definition[0]);
            $name = $this->db->real_escape_string($definition[1]);
            $price = (int)$definition[2];
            $description = $this->db->real_escape_string($definition[3]);
            // INSERT IGNORE preserves every price that has been approved before.
            $this->db->query("INSERT IGNORE INTO ticket_types (code, name, price, description, status, pricing_enabled) VALUES ('{$code}', '{$name}', {$price}, '{$description}', 'active', 1)");
            $this->db->query("UPDATE ticket_types SET pricing_enabled=1 WHERE code='{$code}'");
        }
        // Retire the old holiday-ticket product without deleting historical
        // showtime links used for reconciliation. It is no longer selectable
        // or returned by the pricing API.
        $holidayTicketId = (int)$this->scalar("SELECT id FROM ticket_types WHERE code='TICKET_HOLIDAY' LIMIT 1");
        if ($holidayTicketId > 0) {
            $this->db->query("UPDATE ticket_types SET status='inactive', pricing_enabled=0, updated_at=NOW() WHERE id={$holidayTicketId}");
            $this->db->query("UPDATE tms_ticket_price_matrix SET is_active=0, updated_at=NOW() WHERE ticket_type_id={$holidayTicketId}");
        }

        $defaults = array(
            'TICKET_REGULAR' => array('weekday'=>array(75000,90000,105000), 'weekend'=>array(90000,105000,120000), 'holiday'=>array(115000,130000,145000)),
            'TICKET_CHILD' => array('weekday'=>array(50000,60000,65000), 'weekend'=>array(60000,70000,75000), 'holiday'=>array(70000,80000,85000)),
            'TICKET_STUDENT' => array('weekday'=>array(60000,70000,80000), 'weekend'=>array(70000,80000,90000), 'holiday'=>array(80000,90000,100000)),
            'TICKET_INVITATION' => array('weekday'=>array(0,0,0), 'weekend'=>array(0,0,0), 'holiday'=>array(0,0,0)),
            'TICKET_STAFF_A' => array('weekday'=>array(25000,30000,35000), 'weekend'=>array(30000,35000,40000), 'holiday'=>array(35000,40000,45000)),
            'TICKET_STAFF_B' => array('weekday'=>array(40000,50000,60000), 'weekend'=>array(50000,60000,70000), 'holiday'=>array(60000,70000,80000)),
            'TICKET_COUPLE' => array('weekday'=>array(180000,220000,250000), 'weekend'=>array(220000,250000,280000), 'holiday'=>array(260000,290000,320000))
        );
        $slots = array('morning', 'standard', 'evening');
        foreach ($defaults as $code => $days) {
            $ticketId = (int)$this->scalar("SELECT id FROM ticket_types WHERE code='".$this->db->real_escape_string($code)."' LIMIT 1");
            if ($ticketId <= 0) continue;
            foreach ($days as $day => $prices) foreach ($slots as $index => $slot) {
                $price = (int)$prices[$index];
                $this->db->query("INSERT IGNORE INTO tms_ticket_price_matrix (ticket_type_id, day_type, time_slot, price, is_active, updated_at) VALUES ({$ticketId}, '{$day}', '{$slot}', {$price}, 1, NOW())");
            }
        }
        // Internal Staff tickets are complimentary. Availability is a business
        // rule stored in the matrix: Staff A is unavailable on public holidays;
        // Staff B is only valid Monday through Friday.
        $staffAId = (int)$this->scalar("SELECT id FROM ticket_types WHERE code='TICKET_STAFF_A' LIMIT 1");
        $staffBId = (int)$this->scalar("SELECT id FROM ticket_types WHERE code='TICKET_STAFF_B' LIMIT 1");
        if ($staffAId > 0) {
            $this->db->query("UPDATE ticket_types SET price=0, updated_at=NOW() WHERE id={$staffAId}");
            $this->db->query("UPDATE tms_ticket_price_matrix SET price=0, is_active=IF(day_type='holiday',0,1), updated_at=NOW() WHERE ticket_type_id={$staffAId}");
        }
        if ($staffBId > 0) {
            $this->db->query("UPDATE ticket_types SET price=0, updated_at=NOW() WHERE id={$staffBId}");
            $this->db->query("UPDATE tms_ticket_price_matrix SET price=0, is_active=IF(day_type='weekday',1,0), updated_at=NOW() WHERE ticket_type_id={$staffBId}");
        }
    }

    public function ticketPricingPolicies()
    {
        $this->ensureTicketPricingSchema();
        requireAdmin();
        $codes = "'TICKET_REGULAR','TICKET_CHILD','TICKET_STUDENT','TICKET_INVITATION','TICKET_STAFF_A','TICKET_STAFF_B','TICKET_COUPLE'";
        $types = $this->rows("SELECT t.id, t.code, t.name, t.price, t.description, t.status, COALESCE(md.category,'standard') category, COALESCE(md.eligibility_note,'') eligibility_note, md.purchase_limit FROM ticket_types t LEFT JOIN tms_ticket_price_metadata md ON md.ticket_type_id=t.id WHERE t.pricing_enabled=1 AND t.status='active' ORDER BY FIELD(t.code, {$codes}), t.name");
        $matrixRows = $this->rows("SELECT p.ticket_type_id, p.day_type, p.time_slot, p.price, p.is_active, p.updated_at, p.updated_by FROM tms_ticket_price_matrix p INNER JOIN ticket_types t ON t.id=p.ticket_type_id WHERE t.pricing_enabled=1 AND t.status='active' ORDER BY t.id, p.day_type, p.time_slot");
        $matrix = array();
        foreach ($matrixRows as $row) {
            $id = (int)$row['ticket_type_id'];
            if (!isset($matrix[$id])) $matrix[$id] = array();
            if (!isset($matrix[$id][$row['day_type']])) $matrix[$id][$row['day_type']] = array();
            // -1 is intentionally returned to the client for an unavailable
            // cell; zero remains a valid complimentary ticket price.
            $matrix[$id][$row['day_type']][$row['time_slot']] = (int)$row['is_active'] ? (int)$row['price'] : -1;
        }
        foreach ($types as &$type) {
            $type['id'] = (int)$type['id']; $type['price'] = (int)$type['price'];
            $type['matrix'] = isset($matrix[$type['id']]) ? $matrix[$type['id']] : array();
        }
        unset($type);
        jsonResponse(array('success' => true, 'data' => array('types' => $types, 'can_edit' => $this->getCurrentRole() === 'super_admin')));
    }

    public function saveTicketPricingPolicy()
    {
        requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng có quyền ban hành chính sách giá.'), 403);
        $this->ensureTicketPricingSchema();
        $input = requestJson(); $ticketId = isset($input['ticket_type_id']) ? (int)$input['ticket_type_id'] : 0;
        $isCreate = isset($input['mode']) && $input['mode'] === 'create';
        $prices = isset($input['prices']) && is_array($input['prices']) ? $input['prices'] : array();
        if ((!$isCreate && $ticketId <= 0) || !$prices) jsonResponse(array('success' => false, 'message' => 'Thiếu loại vé hoặc bảng giá cần cập nhật.'), 400);
        // Validate the complete matrix before creating anything. This prevents
        // a half-created ticket type if a client submits an incomplete price grid.
        $days = array('weekday','weekend','holiday'); $slots = array('morning','standard','evening'); $clean = array();
        foreach ($days as $day) foreach ($slots as $slot) {
            if (!isset($prices[$day][$slot]) || !is_numeric($prices[$day][$slot])) jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập đủ giá cho từng khung giờ.'), 400);
            $value = (int)$prices[$day][$slot];
            if ($value < 0 || $value > 3000000) jsonResponse(array('success' => false, 'message' => 'Mức giá phải từ 0 đến 3.000.000 ₫.'), 400);
            $clean[$day][$slot] = $value;
        }
        $newTicket = array();
        if ($isCreate) {
            $name = trim(isset($input['name']) ? (string)$input['name'] : '');
            $code = strtoupper(trim(isset($input['code']) ? (string)$input['code'] : ''));
            $description = trim(isset($input['description']) ? (string)$input['description'] : '');
            $category = trim(isset($input['category']) ? (string)$input['category'] : 'standard');
            $eligibility = trim(isset($input['eligibility_note']) ? (string)$input['eligibility_note'] : '');
            $limit = isset($input['purchase_limit']) && $input['purchase_limit'] !== '' ? (int)$input['purchase_limit'] : 0;
            if (mb_strlen($name, 'UTF-8') < 3 || mb_strlen($name, 'UTF-8') > 100) jsonResponse(array('success'=>false,'message'=>'Tên loại vé cần từ 3 đến 100 ký tự.'),400);
            if (!preg_match('/^TICKET_[A-Z0-9_]{3,32}$/', $code)) jsonResponse(array('success'=>false,'message'=>'Mã vé phải có dạng TICKET_TEN_VE, chỉ gồm chữ in hoa, số và dấu gạch dưới.'),400);
            if (in_array($code, array('TICKET_HOLIDAY','TICKET_STAFF_A','TICKET_STAFF_B'), true)) jsonResponse(array('success'=>false,'message'=>'Mã vé này thuộc chính sách hệ thống và không thể tạo lại.'),400);
            if ((int)$this->scalar("SELECT COUNT(*) FROM ticket_types WHERE code='".$this->db->real_escape_string($code)."'") > 0) jsonResponse(array('success'=>false,'message'=>'Mã vé đã tồn tại trong Aurora DB.'),400);
            if (!in_array($category, array('standard','discount','member','special'), true)) jsonResponse(array('success'=>false,'message'=>'Nhóm vé không hợp lệ.'),400);
            if ($limit < 0 || $limit > 99) jsonResponse(array('success'=>false,'message'=>'Giới hạn mua phải từ 1 đến 99 vé, hoặc để trống.'),400);
            $newTicket = array(
                'name' => $this->db->real_escape_string($name), 'code' => $this->db->real_escape_string($code),
                'description' => $this->db->real_escape_string(substr($description,0,255)),
                'category' => $this->db->real_escape_string($category), 'eligibility' => $this->db->real_escape_string(substr($eligibility,0,500)),
                'limit' => $limit > 0 ? (string)$limit : 'NULL'
            );
        }
        $actor = $this->db->real_escape_string(isset($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'system');
        if (!$this->db->query('START TRANSACTION')) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu cập nhật giá.'),500);
        try {
            if ($isCreate) {
                if (!$this->db->query("INSERT INTO ticket_types (code,name,price,description,status,pricing_enabled,created_at,updated_at) VALUES ('{$newTicket['code']}','{$newTicket['name']}',0,'{$newTicket['description']}','active',1,NOW(),NOW())")) throw new Exception($this->db->error);
                $ticketId = (int)$this->db->insert_id;
                if ($ticketId <= 0) throw new Exception('Không nhận được mã loại vé mới.');
                if (!$this->db->query("INSERT INTO tms_ticket_price_metadata (ticket_type_id,category,eligibility_note,purchase_limit,updated_at) VALUES ({$ticketId},'{$newTicket['category']}','{$newTicket['eligibility']}',{$newTicket['limit']},NOW())")) throw new Exception($this->db->error);
            }
            $ticketRecord = $this->rows("SELECT code, pricing_enabled FROM ticket_types WHERE id={$ticketId} LIMIT 1");
            $ticketCode = !empty($ticketRecord) ? (string)$ticketRecord[0]['code'] : '';
            $allowed = !empty($ticketRecord) && (int)$ticketRecord[0]['pricing_enabled'] === 1 && $ticketCode !== 'TICKET_HOLIDAY';
            if (!$allowed) throw new Exception('Loại vé không thuộc chính sách giá Aurora.');
            $oldRows = $this->rows("SELECT day_type, time_slot, price FROM tms_ticket_price_matrix WHERE ticket_type_id={$ticketId}");
            foreach ($days as $day) foreach ($slots as $slot) {
                $unavailable = ($ticketCode === 'TICKET_STAFF_A' && $day === 'holiday') || ($ticketCode === 'TICKET_STAFF_B' && $day !== 'weekday');
                $value = in_array($ticketCode, array('TICKET_STAFF_A','TICKET_STAFF_B'), true) ? 0 : $clean[$day][$slot];
                $active = $unavailable ? 0 : 1;
                if (!$this->db->query("INSERT INTO tms_ticket_price_matrix (ticket_type_id, day_type, time_slot, price, is_active, updated_by, updated_at) VALUES ({$ticketId}, '{$day}', '{$slot}', {$value}, {$active}, '{$actor}', NOW()) ON DUPLICATE KEY UPDATE price={$value}, is_active={$active}, updated_by='{$actor}', updated_at=NOW()")) throw new Exception($this->db->error);
            }
            $standard = in_array($ticketCode, array('TICKET_STAFF_A','TICKET_STAFF_B'), true) ? 0 : $clean['weekday']['standard'];
            if (!$this->db->query("UPDATE ticket_types SET price={$standard}, updated_at=NOW() WHERE id={$ticketId}")) throw new Exception($this->db->error);
            $old = $this->db->real_escape_string(json_encode($oldRows)); $new = $this->db->real_escape_string(json_encode($clean));
            if (!$this->db->query("INSERT INTO tms_ticket_price_audits (ticket_type_id, actor_username, old_matrix, new_matrix, created_at) VALUES ({$ticketId}, '{$actor}', '{$old}', '{$new}', NOW())")) throw new Exception($this->db->error);
            if (!$this->db->query('COMMIT')) throw new Exception($this->db->error);
        } catch (Exception $e) { $this->db->query('ROLLBACK'); jsonResponse(array('success'=>false,'message'=>'Không thể lưu chính sách giá: '.$e->getMessage()),500); }
        jsonResponse(array('success' => true, 'message' => $isCreate ? 'Đã tạo loại vé và ban hành bảng giá vào Aurora DB.' : 'Đã ban hành bảng giá mới vào Aurora DB.', 'data'=>array('ticket_type_id'=>$ticketId)));
    }

    private function enforceCinemaScope($alias = '')
    {
        $role = $this->getCurrentRole();
        if (!in_array($role, array('cinema_admin', 'supervisor'), true)) return '';
        $theaterId = $this->getCurrentTheaterId();
        if ($theaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Tài khoản rạp chưa được gán rạp phụ trách. Vui lòng liên hệ Quản lý tổng để gán phạm vi rạp.'), 403);
        return ($alias !== '' ? $alias.'.' : '') . 'theater_id = ' . $theaterId;
    }

    private function enforceMovieAllocationAccess($allocationId)
    {
        $role = $this->getCurrentRole();
        if (!in_array($role, array('cinema_admin', 'supervisor'), true)) return;
        $theaterId = $this->getCurrentTheaterId();
        if ($theaterId <= 0) {
            jsonResponse(array('success' => false, 'message' => 'Tài khoản rạp chưa được gán rạp phụ trách trong aurora_db.'), 403);
        }
        $allocationId = (int)$allocationId;
        if ($allocationId <= 0 || !(int)$this->scalar("SELECT COUNT(*) FROM movie_allocations WHERE id={$allocationId} AND theater_id={$theaterId}")) {
            jsonResponse(array('success' => false, 'message' => 'Phân bổ phim không thuộc rạp bạn đang phụ trách.'), 403);
        }
    }

    public function dashboard()
    {
        requireAdmin();
        $this->ensureCinemaOwnershipSchema();
        $role = $this->getCurrentRole();
        $reportDate = !empty($_GET['date']) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $_GET['date']) ? $_GET['date'] : date('Y-m-d');
        $reportDateEsc = $this->db->real_escape_string($reportDate);
        $theaterId = in_array($role, array('cinema_admin', 'supervisor'), true) ? $this->getCurrentTheaterId() : 0;
        if (in_array($role, array('cinema_admin', 'supervisor'), true) && $theaterId <= 0) jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa được gán rạp phụ trách trong aurora_db.'),403);
        $screenScope = $theaterId > 0 ? ' AND sc.theater_id='.$theaterId : '';
        $staffScope = $theaterId > 0 ? ' AND ss.theater_id='.$theaterId : '';
        $orderScope = $theaterId > 0 ? ' AND sc.theater_id='.$theaterId : '';
        $theater = $theaterId > 0 ? $this->row('SELECT id,name,address,city FROM theaters WHERE id='.$theaterId) : null;

        $orderTodayRows = $this->rows("SELECT COALESCE(SUM(o.total_amount),0) total_revenue,
            COALESCE(SUM(CASE WHEN LOWER(o.channel)='pos' THEN o.total_amount ELSE 0 END),0) pos_revenue,
            COALESCE(SUM(CASE WHEN LOWER(o.channel) IN ('website','web','app') THEN o.total_amount ELSE 0 END),0) website_revenue,
            COALESCE(SUM(CASE WHEN LOWER(o.channel)='ota' THEN o.total_amount ELSE 0 END),0) ota_revenue,
            COUNT(DISTINCT o.id) transaction_count
            FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            WHERE o.status='PAID' AND DATE(o.created_at)='{$reportDateEsc}'{$orderScope}");
        $orderToday = !empty($orderTodayRows) ? $orderTodayRows[0] : array('total_revenue'=>0,'pos_revenue'=>0,'website_revenue'=>0,'ota_revenue'=>0,'transaction_count'=>0);
        $ticketCount = (int)$this->scalar("SELECT COUNT(bs.id) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id WHERE b.status='PAID' AND DATE(st.starts_at)='{$reportDateEsc}'{$screenScope}");
        $capacity = (int)$this->scalar("SELECT COALESCE(SUM(sc.total_seats),0) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE DATE(st.starts_at)='{$reportDateEsc}' AND st.status<>'CANCELLED'{$screenScope}");
        $occupancy = $capacity > 0 ? round($ticketCount * 100 / $capacity, 2) : 0;
        $revenue = array('total_revenue'=>(float)$orderToday['total_revenue'],'ticket_sales'=>(float)$orderToday['total_revenue'],'concession_sales'=>0,'total_tickets'=>$ticketCount,'occupancy_rate'=>$occupancy);

        $dailyRows = $this->rows("SELECT DATE(o.created_at) date, COALESCE(SUM(o.total_amount),0) total_revenue
            FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            WHERE o.status='PAID' AND o.created_at>=DATE_SUB('{$reportDateEsc}',INTERVAL 6 DAY) AND o.created_at<DATE_ADD('{$reportDateEsc}',INTERVAL 1 DAY){$orderScope}
            GROUP BY DATE(o.created_at) ORDER BY date");
        $normalizedDailyRows = array();
        foreach ($dailyRows as $dailyRow) {
            $normalizedDailyRows[] = $this->numberFields($dailyRow, array('ticket_sales', 'concession_sales', 'total_revenue', 'total_tickets', 'occupancy_rate'));
        }

        $roleDefs = self::getRoleDefinitions();
        $roleDef = isset($roleDefs[$role]) ? $roleDefs[$role] : null;

        $data = array(
            'date' => $reportDate,
            'role' => $role,
            'role_definition' => $roleDef,
            'scope' => array('type'=>$theaterId > 0 ? 'theater' : 'system','theater_id'=>$theaterId,'data_source'=>'aurora_db'),
            'capabilities' => array('can_view_schedule_board'=>in_array($role,array('super_admin','cinema_admin','supervisor'),true),'can_update_showtimes'=>in_array($role,array('super_admin','cinema_admin'),true),'can_monitor_operations'=>in_array($role,array('cinema_admin','supervisor'),true)),
            'theater' => $theater,
            'revenue' => $this->numberFields($revenue, array('total_revenue', 'ticket_sales', 'concession_sales', 'occupancy_rate')),
            'revenue_source' => 'orders',
            'previous_day_revenue' => (float)$this->scalar("SELECT COALESCE(SUM(o.total_amount),0) FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id WHERE o.status='PAID' AND DATE(o.created_at)=DATE_SUB('{$reportDateEsc}',INTERVAL 1 DAY){$orderScope}"),
            'transaction_count' => (int)$orderToday['transaction_count'],
            'channels' => array(
                array('code' => 'pos', 'name' => 'Quầy vé (POS)', 'amount' => (float)$orderToday['pos_revenue']),
                array('code' => 'website', 'name' => 'Website / Ứng dụng', 'amount' => (float)$orderToday['website_revenue']),
                array('code' => 'ota', 'name' => 'Đối tác OTA', 'amount' => (float)$orderToday['ota_revenue'])
            ),
            'active_theaters' => $theaterId > 0 ? 1 : $this->scalar("SELECT COUNT(*) FROM theaters"),
            'active_users' => $this->scalar("SELECT COUNT(*) FROM users WHERE status = 'active'"),
            'active_screens' => $this->scalar("SELECT COUNT(*) FROM screens sc WHERE sc.status='active'{$screenScope}"),
            'showtimes' => $this->scalar("SELECT COUNT(*) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE DATE(st.starts_at)='{$reportDateEsc}' AND st.status<>'CANCELLED'{$screenScope}"),
            'booked_seats' => $ticketCount,
            'staff_on_duty' => $this->scalar("SELECT COUNT(*) FROM staff_shifts ss WHERE ss.work_date='{$reportDateEsc}' AND ss.status IN ('on_duty','checked_in'){$staffScope}"),
            'pending_refunds' => $theaterId > 0 ? $this->scalar("SELECT COUNT(*) FROM refunds r INNER JOIN users requester ON requester.id=r.requested_by WHERE r.status='pending' AND requester.theater_id={$theaterId}") : $this->scalar("SELECT COUNT(*) FROM refunds WHERE status='pending'"),
            'revenue_7_days' => $normalizedDailyRows,
            'top_movies' => $this->rows("SELECT m.id,m.title,COUNT(DISTINCT st.id) showtimes,COUNT(bs.id) booked_seats FROM movies m INNER JOIN showtimes st ON st.movie_id=m.id INNER JOIN screens sc ON sc.id=st.screen_id LEFT JOIN bookings b ON b.showtime_id=st.id AND b.status='PAID' LEFT JOIN booking_seats bs ON bs.booking_id=b.id WHERE DATE(st.starts_at)='{$reportDateEsc}'{$screenScope} GROUP BY m.id,m.title ORDER BY booked_seats DESC,showtimes DESC LIMIT 5"),
            'recent_transactions' => $this->rows("SELECT o.id,o.order_code transaction_code,u.full_name customer_name,o.total_amount amount,LOWER(o.channel) channel,o.status,o.created_at FROM orders o LEFT JOIN users u ON u.id=o.customer_id LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id WHERE DATE(o.created_at)='{$reportDateEsc}'{$orderScope} ORDER BY o.id DESC LIMIT 5"),
            'screens_status' => $this->rows("SELECT sc.id,sc.screen_code,sc.name,sc.screen_type,sc.projector_status,sc.sound_system_status,sc.hvac_temperature,sc.lamp_hours,sc.status,sc.total_seats FROM screens sc WHERE 1=1{$screenScope} ORDER BY sc.screen_code,sc.id"),
        );
        jsonResponse(array('success' => true, 'data' => $data));
    }

    public function cinemaScheduleBoard()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền xem bảng điều phối lịch chiếu.'), 403);
        }
        $date = !empty($_GET['date']) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $_GET['date']) ? $_GET['date'] : date('Y-m-d');
        $dateEsc = $this->db->real_escape_string($date);
        $this->ensureSchedulePublishSchema();
        $screenScope = $this->enforceCinemaScope();
        $theaterId = $screenScope !== '' ? $this->getCurrentTheaterId() : 0;
        $scopeSql = $theaterId > 0 ? ' AND theater_id='.$theaterId : '';
        $showtimeScopeSql = $theaterId > 0 ? ' AND s.theater_id='.$theaterId : '';
        $screens = $this->rows("SELECT id,screen_code,name,screen_type,total_seats,projector_status,sound_system_status,hvac_temperature,lamp_hours,status FROM screens WHERE status<>'inactive'{$scopeSql} ORDER BY screen_code,id");
        $showtimes = $this->rows("SELECT st.id,st.screen_id,st.movie_id,DATE(st.starts_at) show_date,TIME(st.starts_at) start_time,TIME(st.ends_at) end_time,
            (SELECT COUNT(bs.id) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE b.showtime_id=st.id AND b.status='PAID') booked_seats,
            s.total_seats,CASE WHEN st.status='CANCELLED' THEN 'cancelled' WHEN st.status='CLOSED' OR NOW()>st.ends_at THEN 'finished' WHEN NOW() BETWEEN st.starts_at AND st.ends_at THEN 'running' ELSE 'scheduled' END status,
            st.ticket_price,COALESCE(d.operational_note,'') operational_note,m.title movie_title,m.age_rating,m.format movie_format,
            COALESCE((SELECT GROUP_CONCAT(tt.ticket_type_id ORDER BY tt.ticket_type_id) FROM tms_showtime_ticket_types tt WHERE tt.showtime_id=st.id),'') ticket_type_ids
            FROM showtimes st INNER JOIN screens s ON s.id=st.screen_id LEFT JOIN movies m ON m.id=st.movie_id LEFT JOIN tms_schedule_details d ON d.showtime_id=st.id
            WHERE DATE(st.starts_at)='{$dateEsc}'{$showtimeScopeSql} ORDER BY st.screen_id,st.starts_at");
        foreach ($showtimes as &$showtime) {
            $showtime = $this->numberFields($showtime, array('id', 'screen_id', 'movie_id', 'booked_seats', 'total_seats', 'ticket_price'));
        }
        unset($showtime);
        $theater = $theaterId > 0 ? $this->row('SELECT id,name,address,city FROM theaters WHERE id='.$theaterId) : null;
        $totalBooked = 0; $totalCapacity = 0; $scheduled = 0; $running = 0; $finished = 0; $cancelled = 0;
        foreach ($showtimes as $showtimeSummary) {
            $totalBooked += (int)$showtimeSummary['booked_seats'];
            if ($showtimeSummary['status'] !== 'cancelled') $totalCapacity += (int)$showtimeSummary['total_seats'];
            if ($showtimeSummary['status'] === 'scheduled') $scheduled++;
            else if ($showtimeSummary['status'] === 'running') $running++;
            else if ($showtimeSummary['status'] === 'finished') $finished++;
            else $cancelled++;
        }
        $revenueScope = $theaterId > 0 ? ' AND sc.theater_id='.$theaterId : '';
        $salesRows = $this->rows("SELECT COUNT(DISTINCT o.id) paid_orders,COALESCE(SUM(o.total_amount),0) revenue FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id WHERE o.status='PAID' AND DATE(o.created_at)='{$dateEsc}'{$revenueScope}");
        $sales = !empty($salesRows) ? $salesRows[0] : array('paid_orders'=>0,'revenue'=>0);
        $summary = array('total_showtimes'=>count($showtimes),'scheduled'=>$scheduled,'running'=>$running,'finished'=>$finished,'cancelled'=>$cancelled,'active_screens'=>count($screens),'booked_seats'=>$totalBooked,'total_capacity'=>$totalCapacity,'occupancy_rate'=>$totalCapacity > 0 ? round($totalBooked*100/$totalCapacity,1) : 0,'paid_orders'=>(int)$sales['paid_orders'],'revenue'=>(float)$sales['revenue']);
        jsonResponse(array('success' => true, 'data' => array('date'=>$date,'role'=>$role,'theater'=>$theater,'cinema_name'=>$theater ? $theater['name'] : 'Toàn hệ thống Aurora','scope'=>array('type'=>$theaterId>0?'theater':'system','theater_id'=>$theaterId,'data_source'=>'aurora_db'),'capabilities'=>array('can_update_showtimes'=>in_array($role,array('super_admin','cinema_admin'),true),'can_monitor_operations'=>true),'screens'=>$screens,'showtimes'=>$showtimes,'summary'=>$summary)));
    }

    private function ensureMovieAllocationTasksSchema()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS movie_allocation_tasks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            allocation_id BIGINT UNSIGNED NOT NULL,
            task_key VARCHAR(60) NOT NULL,
            task_name VARCHAR(180) NOT NULL,
            task_description VARCHAR(500) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            updated_by VARCHAR(120) NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_allocation_task (allocation_id, task_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS movie_allocation_briefings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            allocation_id BIGINT UNSIGNED NOT NULL,
            message VARCHAR(500) NOT NULL,
            recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
            sent_by VARCHAR(120) NOT NULL,
            sent_at DATETIME NOT NULL,
            UNIQUE KEY uq_allocation_briefing (allocation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS movie_allocation_screen_preparations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            allocation_id BIGINT UNSIGNED NOT NULL,
            screen_id BIGINT UNSIGNED NOT NULL,
            preparation_status VARCHAR(20) NOT NULL DEFAULT 'ready',
            content_playback_checked TINYINT(1) NOT NULL DEFAULT 0,
            projector_checked TINYINT(1) NOT NULL DEFAULT 0,
            sound_checked TINYINT(1) NOT NULL DEFAULT 0,
            auditorium_checked TINYINT(1) NOT NULL DEFAULT 0,
            safety_checked TINYINT(1) NOT NULL DEFAULT 0,
            note VARCHAR(500) NOT NULL,
            prepared_by VARCHAR(120) NOT NULL,
            prepared_at DATETIME NOT NULL,
            UNIQUE KEY uq_allocation_prepared_screen (allocation_id, screen_id),
            KEY idx_preparation_allocation (allocation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $preparationColumns = array(
            'content_playback_checked' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'projector_checked' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'sound_checked' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'auditorium_checked' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'safety_checked' => 'TINYINT(1) NOT NULL DEFAULT 0'
        );
        foreach ($preparationColumns as $column => $definition) {
            $columnResult = $this->db->query("SHOW COLUMNS FROM movie_allocation_screen_preparations LIKE '{$column}'");
            if ($columnResult && $columnResult->num_rows === 0) {
                $this->db->query("ALTER TABLE movie_allocation_screen_preparations ADD COLUMN {$column} {$definition}");
            }
        }
        $recipientColumn = $this->db->query("SHOW COLUMNS FROM movie_allocation_briefings LIKE 'recipient_count'");
        if ($recipientColumn && $recipientColumn->num_rows === 0) {
            $this->db->query("ALTER TABLE movie_allocation_briefings ADD COLUMN recipient_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER message");
        }
    }

    private function movieAllocationReadinessSnapshot($allocation, $movie)
    {
        $allocationId = (int)$allocation['id'];
        $movieId = (int)$allocation['movie_id'];
        $theaterId = isset($allocation['theater_id']) ? (int)$allocation['theater_id'] : 0;
        $minimum = max(1, (int)$allocation['min_screenings_per_day']);
        $start = !empty($allocation['allocated_start_date']) ? $allocation['allocated_start_date'] : date('Y-m-d');
        $end = !empty($allocation['allocated_end_date']) ? $allocation['allocated_end_date'] : $start;
        $dayCount = max(1, (int)floor((strtotime($end) - strtotime($start)) / 86400) + 1);
        $startEsc = $this->db->real_escape_string($start);
        $endEsc = $this->db->real_escape_string($end);
        $scheduledDays = (int)$this->scalar("SELECT COUNT(*) FROM (
            SELECT DATE(st.starts_at) AS show_day
            FROM showtimes st
            INNER JOIN screens sc ON sc.id=st.screen_id
            WHERE st.movie_id={$movieId}
              AND sc.theater_id={$theaterId}
              AND DATE(st.starts_at) BETWEEN '{$startEsc}' AND '{$endEsc}'
              AND st.status <> 'CANCELLED'
            GROUP BY DATE(st.starts_at)
            HAVING COUNT(*) >= {$minimum}
        ) compliant_days");
        $scheduled = $theaterId > 0 && $scheduledDays >= $dayCount;
        $preparedScreenCount = (int)$this->scalar("SELECT COUNT(*) FROM movie_allocation_screen_preparations p INNER JOIN screens s ON s.id=p.screen_id WHERE p.allocation_id={$allocationId} AND p.preparation_status='ready' AND p.content_playback_checked=1 AND p.projector_checked=1 AND p.sound_checked=1 AND p.auditorium_checked=1 AND p.safety_checked=1 AND s.status='active' AND s.projector_status='online' AND s.sound_system_status='online' AND s.total_seats>0");
        $prepared = $preparedScreenCount > 0;
        $briefingRows = $this->rows("SELECT message, recipient_count, sent_by, sent_at FROM movie_allocation_briefings WHERE allocation_id={$allocationId} LIMIT 1");
        $briefing = !empty($briefingRows) ? $briefingRows[0] : null;
        $briefed = $briefing !== null && (int)$briefing['recipient_count'] > 0;
        $assetFields = array(
            'poster' => !empty($movie['poster_url']),
            'trailer' => !empty($movie['trailer_url']),
            'duration' => !empty($movie['duration_minutes']) && (int)$movie['duration_minutes'] > 0,
            'age_rating' => !empty($movie['age_rating']),
            'format' => !empty($movie['format']) || !empty($allocation['preferred_screen_types'])
        );
        $assetReadyCount = count(array_filter($assetFields));
        $assetsReady = $assetReadyCount === count($assetFields);
        $checks = array(
            'review_assets' => $assetsReady,
            'prepare_screens' => $prepared,
            'create_showtimes' => $scheduled,
            'brief_team' => $briefed,
            'opening_check' => $assetsReady && $prepared && $scheduled && $briefed
        );
        return array(
            'checks' => $checks,
            'assets_ready_count' => $assetReadyCount,
            'assets_required_count' => count($assetFields),
            'asset_fields' => $assetFields,
            'prepared_screen_count' => $preparedScreenCount,
            'scheduled_days' => $scheduledDays,
            'required_days' => $dayCount,
            'minimum_screenings_per_day' => $minimum,
            'briefing' => $briefing
        );
    }

    private function syncMovieAllocationTasks($allocation, $movie)
    {
        $this->ensureMovieAllocationTasksSchema();
        $allocationId = (int)$allocation['id'];
        $snapshot = $this->movieAllocationReadinessSnapshot($allocation, $movie);
        $names = array(
            'review_assets' => 'Hoàn thiện hồ sơ phát hành',
            'prepare_screens' => 'Kiểm tra kỹ thuật phòng chiếu',
            'create_showtimes' => 'Xếp đủ suất chiếu được giao',
            'brief_team' => 'Gửi phân công cho đội vận hành',
            'opening_check' => 'Đủ điều kiện mở bán & vận hành'
        );
        $descriptions = array(
            'review_assets' => 'Poster, trailer, thời lượng, phân loại độ tuổi và định dạng phim phải đầy đủ.',
            'prepare_screens' => 'Ít nhất một phòng phải đạt kiểm tra nội dung, máy chiếu, âm thanh, khán phòng và an toàn.',
            'create_showtimes' => 'Mỗi ngày trong thời gian phân bổ phải đạt số suất tối thiểu được giao.',
            'brief_team' => 'Lưu thông báo phân công cho nhân sự có ca trong thời gian triển khai.',
            'opening_check' => 'Tự động hoàn tất khi bốn điều kiện vận hành phía trên đều đạt.'
        );
        foreach ($snapshot['checks'] as $key => $completed) {
            $nameEsc = $this->db->real_escape_string($names[$key]);
            $descriptionEsc = $this->db->real_escape_string($descriptions[$key]);
            $keyEsc = $this->db->real_escape_string($key);
            $status = $completed ? 'completed' : 'pending';
            $actor = $completed ? 'Hệ thống Aurora DB' : '';
            $actorEsc = $this->db->real_escape_string($actor);
            $this->db->query("INSERT INTO movie_allocation_tasks (allocation_id, task_key, task_name, task_description, status, updated_by, updated_at) VALUES ({$allocationId}, '{$keyEsc}', '{$nameEsc}', '{$descriptionEsc}', '{$status}', '{$actorEsc}', NOW()) ON DUPLICATE KEY UPDATE task_name='{$nameEsc}', task_description='{$descriptionEsc}', updated_at=IF(status <> '{$status}', NOW(), updated_at), status='{$status}', updated_by='{$actorEsc}'");
        }
        return $snapshot;
    }

    public function moviePlanDetail()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền xem chi tiết kế hoạch triển khai.'), 403);
        }
        $allocationId = isset($_GET['allocation_id']) ? (int)$_GET['allocation_id'] : 0;
        if ($allocationId <= 0) jsonResponse(array('success' => false, 'message' => 'Thiếu mã phân bổ.'), 400);
        $this->ensurePlanningSchema();
        $this->enforceMovieAllocationAccess($allocationId);
        $this->ensureMovieAllocationTasksSchema();
        // m.* keeps this endpoint compatible with older Aurora DB installations
        // where the movie catalogue has fewer optional metadata columns.
        $rows = $this->rows("SELECT m.*, m.status movie_status, mp.plan_code, mp.plan_name, mp.plan_month, mp.plan_year, mp.format plan_format, mp.expected_start_date plan_start_date, mp.expected_end_date plan_end_date, mp.target_revenue, mp.target_screenings_per_day, mp.priority_level, mp.note plan_note, mp.created_by plan_created_by, mp.created_at plan_created_at, ma.* FROM movie_allocations ma LEFT JOIN movie_plans mp ON mp.id = ma.plan_id LEFT JOIN movies m ON m.id = ma.movie_id WHERE ma.id = " . $allocationId . " LIMIT 1");
        if (empty($rows)) jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phân bổ phim.'), 404);
        $snapshot = $this->syncMovieAllocationTasks($rows[0], $rows[0]);
        $taskRows = $this->rows("SELECT task_key, task_name, task_description, status, updated_by, updated_at FROM movie_allocation_tasks WHERE allocation_id = " . $allocationId . " ORDER BY id ASC");
        $savedTasks = array();
        foreach ($taskRows as $task) $savedTasks[$task['task_key']] = $task;
        $briefing = $snapshot['briefing'];
        $taskBlueprints = array(
            array('task_key' => 'review_assets', 'task_name' => 'Hoàn thiện hồ sơ phát hành', 'task_description' => 'Cần đủ poster, trailer, thời lượng, phân loại độ tuổi và định dạng phim.', 'evidence' => 'Đã có '.$snapshot['assets_ready_count'].'/'.$snapshot['assets_required_count'].' dữ liệu bắt buộc.', 'action_view' => 'Xem kế hoạch phim', 'action_label' => 'Bổ sung hồ sơ'),
            array('task_key' => 'prepare_screens', 'task_name' => 'Kiểm tra kỹ thuật phòng chiếu', 'task_description' => 'Xác nhận nội dung phát đúng phiên bản, hình ảnh, âm thanh, khán phòng và lối thoát hiểm.', 'evidence' => $snapshot['prepared_screen_count'].' phòng đã đạt đầy đủ kiểm tra và có thiết bị online.', 'action_view' => 'screens', 'action_label' => 'Kiểm tra phòng'),
            array('task_key' => 'create_showtimes', 'task_name' => 'Xếp đủ suất chiếu được giao', 'task_description' => 'Mỗi ngày trong thời gian phân bổ cần tối thiểu '.$snapshot['minimum_screenings_per_day'].' suất không bị hủy.', 'evidence' => $snapshot['scheduled_days'].'/'.$snapshot['required_days'].' ngày đã đạt chỉ tiêu.', 'action_view' => 'schedules', 'action_label' => 'Xếp lịch chiếu'),
            array('task_key' => 'brief_team', 'task_name' => 'Gửi phân công cho đội vận hành', 'task_description' => 'Thông báo phim, thời gian triển khai và yêu cầu vận hành cho nhân sự có ca.', 'evidence' => $briefing ? 'Đã gửi cho '.(int)$briefing['recipient_count'].' nhân sự bởi '.$briefing['sent_by'].' lúc '.$briefing['sent_at'].'.' : 'Chưa có thông báo phân công được lưu.', 'action_view' => '', 'action_label' => $briefing ? 'Gửi lại phân công' : 'Gửi phân công'),
            array('task_key' => 'opening_check', 'task_name' => 'Đủ điều kiện mở bán & vận hành', 'task_description' => 'Hệ thống tự xác nhận khi hồ sơ, phòng chiếu, lịch chiếu và phân công đều đạt.', 'evidence' => $snapshot['checks']['opening_check'] ? 'Toàn bộ điều kiện đã được đối chiếu từ Aurora DB.' : 'Còn điều kiện chưa hoàn thành ở các bước phía trên.', 'action_view' => '', 'action_label' => '')
        );
        $tasks = array();
        foreach ($taskBlueprints as $blueprint) {
            $key = $blueprint['task_key'];
            $saved = isset($savedTasks[$key]) ? $savedTasks[$key] : array('status' => 'pending', 'updated_by' => '', 'updated_at' => '');
            $tasks[] = array_merge($saved, $blueprint, array('status' => isset($saved['status']) ? $saved['status'] : 'pending'));
        }
        jsonResponse(array('success' => true, 'data' => array('plan' => $rows[0], 'tasks' => $tasks, 'readiness' => $snapshot)));
    }

    public function executeMoviePlanAction()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền thực hiện công việc triển khai.'), 403);
        $input = requestJson();
        $allocationId = isset($input['allocation_id']) ? (int)$input['allocation_id'] : 0;
        $taskKey = isset($input['task_key']) ? preg_replace('/[^a-z_]/', '', $input['task_key']) : '';
        if ($allocationId <= 0 || $taskKey !== 'brief_team') jsonResponse(array('success' => false, 'message' => 'Thao tác triển khai không hợp lệ.'), 400);
        $this->ensurePlanningSchema(); $this->ensureCinemaOwnershipSchema(); $this->ensureMovieAllocationTasksSchema();
        $this->enforceMovieAllocationAccess($allocationId);
        $rows = $this->rows("SELECT ma.*, m.poster_url, m.trailer_url, m.duration_minutes, m.age_rating, m.format movie_format FROM movie_allocations ma LEFT JOIN movies m ON m.id=ma.movie_id WHERE ma.id={$allocationId} LIMIT 1");
        if (empty($rows)) jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phân bổ phim.'), 404);
        $allocation = $rows[0];
        $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý rạp';
        $theaterId = (int)$allocation['theater_id'];
        $startEsc = $this->db->real_escape_string($allocation['allocated_start_date']);
        $endEsc = $this->db->real_escape_string($allocation['allocated_end_date']);
        $recipientCount = (int)$this->scalar("SELECT COUNT(DISTINCT staff_name) FROM staff_shifts WHERE theater_id={$theaterId} AND work_date BETWEEN '{$startEsc}' AND '{$endEsc}' AND status <> 'absent'");
        if ($recipientCount <= 0) jsonResponse(array('success' => false, 'message' => 'Chưa có nhân sự được xếp ca trong thời gian triển khai. Hãy lập ca làm việc trước khi gửi phân công.'), 400);
        $message = 'Phân công triển khai phim '.$allocation['movie_title'].' từ '.$allocation['allocated_start_date'].' đến '.$allocation['allocated_end_date'].'. Kiểm tra phân loại độ tuổi, đúng phòng và giờ chiếu, vệ sinh khán phòng và sẵn sàng đón khách.';
        $messageEsc = $this->db->real_escape_string($message); $actorEsc = $this->db->real_escape_string($actor);
        if (!$this->db->query("INSERT INTO movie_allocation_briefings (allocation_id, message, recipient_count, sent_by, sent_at) VALUES ({$allocationId}, '{$messageEsc}', {$recipientCount}, '{$actorEsc}', NOW()) ON DUPLICATE KEY UPDATE message='{$messageEsc}', recipient_count={$recipientCount}, sent_by='{$actorEsc}', sent_at=NOW()")) jsonResponse(array('success' => false, 'message' => 'Không thể lưu phân công vận hành: '.$this->db->error), 500);
        $this->syncMovieAllocationTasks($allocation, $allocation);
        jsonResponse(array('success' => true, 'message' => 'Đã lưu phân công cho '.$recipientCount.' nhân sự có ca trong Aurora DB.', 'data' => array('recipient_count' => $recipientCount, 'message' => $message)));
    }

    public function moviePlanScreenPreparation()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền xác nhận kiểm tra kỹ thuật phòng chiếu.'), 403);
        $this->ensurePlanningSchema(); $this->ensureMovieAllocationTasksSchema();
        $allocationId = isset($_GET['allocation_id']) ? (int)$_GET['allocation_id'] : 0;
        $input = requestJson();
        if (!$allocationId && isset($input['allocation_id'])) $allocationId = (int)$input['allocation_id'];
        if ($allocationId <= 0) jsonResponse(array('success' => false, 'message' => 'Thiếu mã phân bổ phim.'), 400);
        $this->enforceMovieAllocationAccess($allocationId);
        $rows = $this->rows("SELECT ma.*, m.format movie_format, m.title, m.poster_url, m.trailer_url, m.duration_minutes, m.age_rating FROM movie_allocations ma LEFT JOIN movies m ON m.id=ma.movie_id WHERE ma.id={$allocationId} LIMIT 1");
        if (empty($rows)) jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phân bổ phim.'), 404);
        $allocation = $rows[0];
        $allocationTheaterId = (int)$allocation['theater_id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $screenId = isset($input['screen_id']) ? (int)$input['screen_id'] : 0;
            $note = isset($input['note']) ? trim((string)$input['note']) : '';
            $checkFields = array('content_playback_checked', 'projector_checked', 'sound_checked', 'auditorium_checked', 'safety_checked');
            $checks = array();
            foreach ($checkFields as $field) $checks[$field] = !empty($input[$field]) ? 1 : 0;
            if (array_sum($checks) !== count($checkFields)) jsonResponse(array('success' => false, 'message' => 'Cần xác nhận đủ 5 nội dung kiểm tra trước khi lưu biên bản.'), 400);
            $screen = $this->rows("SELECT id, name, status, projector_status, sound_system_status, total_seats FROM screens WHERE id={$screenId} AND theater_id={$allocationTheaterId} LIMIT 1");
            if (!$screen) jsonResponse(array('success' => false, 'message' => 'Phòng chiếu không thuộc rạp được phân bổ.'), 404);
            $screenRow = $screen[0];
            $blockingReasons = array();
            if ($screenRow['status'] !== 'active') $blockingReasons[] = 'phòng chưa ở trạng thái hoạt động';
            if ($screenRow['projector_status'] !== 'online') $blockingReasons[] = 'máy chiếu chưa online';
            if ($screenRow['sound_system_status'] !== 'online') $blockingReasons[] = 'hệ thống âm thanh chưa online';
            if ((int)$screenRow['total_seats'] <= 0) $blockingReasons[] = 'phòng chưa có sơ đồ ghế';
            if ($blockingReasons) jsonResponse(array('success' => false, 'message' => 'Chưa thể xác nhận: '.implode(', ', $blockingReasons).'.'), 400);
            $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý rạp';
            $noteEsc = $this->db->real_escape_string($note); $actorEsc = $this->db->real_escape_string($actor);
            if (!$this->db->query("INSERT INTO movie_allocation_screen_preparations (allocation_id, screen_id, preparation_status, content_playback_checked, projector_checked, sound_checked, auditorium_checked, safety_checked, note, prepared_by, prepared_at) VALUES ({$allocationId}, {$screenId}, 'ready', 1, 1, 1, 1, 1, '{$noteEsc}', '{$actorEsc}', NOW()) ON DUPLICATE KEY UPDATE preparation_status='ready', content_playback_checked=1, projector_checked=1, sound_checked=1, auditorium_checked=1, safety_checked=1, note='{$noteEsc}', prepared_by='{$actorEsc}', prepared_at=NOW()")) jsonResponse(array('success' => false, 'message' => 'Không thể lưu biên bản kiểm tra phòng: '.$this->db->error), 500);
            $this->syncMovieAllocationTasks($allocation, $allocation);
            jsonResponse(array('success' => true, 'message' => 'Phòng '.$screenRow['name'].' đã đạt đủ 5 nội dung kiểm tra; biên bản đã lưu vào Aurora DB.'));
        }
        $screens = $this->rows("SELECT s.id, s.screen_code, s.name, s.screen_type, s.total_seats, s.projector_status, s.sound_system_status, s.hvac_temperature, s.status, p.preparation_status, COALESCE(p.content_playback_checked,0) content_playback_checked, COALESCE(p.projector_checked,0) projector_checked, COALESCE(p.sound_checked,0) sound_checked, COALESCE(p.auditorium_checked,0) auditorium_checked, COALESCE(p.safety_checked,0) safety_checked, p.note, p.prepared_by, p.prepared_at, IF(s.status='active' AND s.projector_status='online' AND s.sound_system_status='online' AND s.total_seats>0,1,0) system_ready FROM screens s LEFT JOIN movie_allocation_screen_preparations p ON p.screen_id=s.id AND p.allocation_id={$allocationId} WHERE s.theater_id={$allocationTheaterId} ORDER BY s.screen_code, s.id");
        $readyCount = 0;
        foreach ($screens as &$screenItem) {
            $screenItem['checks_completed'] = (int)$screenItem['content_playback_checked'] + (int)$screenItem['projector_checked'] + (int)$screenItem['sound_checked'] + (int)$screenItem['auditorium_checked'] + (int)$screenItem['safety_checked'];
            $screenItem['is_ready'] = $screenItem['preparation_status'] === 'ready' && $screenItem['checks_completed'] === 5 && (int)$screenItem['system_ready'] === 1;
            if ($screenItem['is_ready']) $readyCount++;
        }
        unset($screenItem);
        jsonResponse(array('success' => true, 'data' => array('allocation' => $allocation, 'screens' => $screens, 'summary' => array('ready_screens' => $readyCount, 'total_screens' => count($screens), 'required_checks' => 5))));
    }

    public function updateMoviePlanTask()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền cập nhật kế hoạch triển khai.'), 403);
        $input = requestJson();
        $allocationId = isset($input['allocation_id']) ? (int)$input['allocation_id'] : 0;
        $taskKey = isset($input['task_key']) ? preg_replace('/[^a-z_]/', '', $input['task_key']) : '';
        $status = isset($input['status']) ? $input['status'] : '';
        if ($allocationId <= 0 || !$taskKey || !in_array($status, array('pending', 'completed'), true)) jsonResponse(array('success' => false, 'message' => 'Dữ liệu công việc triển khai không hợp lệ.'), 400);
        $this->ensurePlanningSchema();
        $this->ensureMovieAllocationTasksSchema();
        $this->enforceMovieAllocationAccess($allocationId);
        if (!$this->scalar("SELECT COUNT(*) FROM movie_allocations WHERE id = " . $allocationId)) jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phân bổ phim.'), 404);
        $taskNames = array('review_assets' => 'Hoàn thiện hồ sơ phát hành', 'prepare_screens' => 'Kiểm tra kỹ thuật phòng chiếu', 'create_showtimes' => 'Xếp đủ suất chiếu được giao', 'brief_team' => 'Gửi phân công cho đội vận hành', 'opening_check' => 'Đủ điều kiện mở bán & vận hành');
        if (!isset($taskNames[$taskKey])) jsonResponse(array('success' => false, 'message' => 'Công việc triển khai không hợp lệ.'), 400);
        $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý rạp';
        $keyEsc = $this->db->real_escape_string($taskKey); $nameEsc = $this->db->real_escape_string($taskNames[$taskKey]); $actorEsc = $this->db->real_escape_string($actor); $statusEsc = $this->db->real_escape_string($status);
        $sql = "INSERT INTO movie_allocation_tasks (allocation_id, task_key, task_name, task_description, status, updated_by, updated_at) VALUES ({$allocationId}, '{$keyEsc}', '{$nameEsc}', '', '{$statusEsc}', '{$actorEsc}', NOW()) ON DUPLICATE KEY UPDATE status = '{$statusEsc}', updated_by = '{$actorEsc}', updated_at = NOW()";
        if (!$this->db->query($sql)) jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật công việc: ' . $this->db->error), 500);
        jsonResponse(array('success' => true, 'message' => $status === 'completed' ? 'Đã đánh dấu hoàn tất công việc triển khai.' : 'Đã chuyển công việc về trạng thái cần thực hiện.'));
    }

    public function listResource($resource)
    {
        if (!isset($this->resources[$resource])) {
            jsonResponse(array('success' => false, 'message' => 'Resource không tồn tại.'), 404);
        }
        if (in_array($resource, array('screens', 'schedules', 'theaters', 'movie-allocations'), true)) {
            requireAdmin();
            $this->ensureCinemaOwnershipSchema();
        }
        if ($resource === 'movies') {
            $this->ensureMovieCatalogSchema();
            $this->listMovies();
        }
        if ($resource === 'movie-allocations') {
            $this->ensurePlanningSchema();
        }
        if ($resource === 'schedules') {
            $this->ensureSchedulePublishSchema();
        }
        $cfg = $this->resources[$resource];
        $where = array('1=1');
        $role = $this->getCurrentRole();
        // Data scope is enforced on the API, so manipulating the browser
        // request cannot expose rooms or showtimes belonging to another rạp.
        if ($resource === 'screens') {
            $scope = $this->enforceCinemaScope();
            if ($scope !== '') $where[] = $scope;
        }
        if ($resource === 'schedules') {
            $scope = $this->enforceCinemaScope('sc');
            if ($scope !== '') $where[] = $scope;
            if ($role === 'super_admin') {
                $requestedTheaterId = isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0;
                if ($requestedTheaterId <= 0) {
                    jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp trước khi xem lịch chiếu.'), 422);
                }
                if (!(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$requestedTheaterId}")) {
                    jsonResponse(array('success' => false, 'message' => 'Cụm rạp được chọn không tồn tại trong aurora_db.'), 422);
                }
                $where[] = 'sc.theater_id = ' . $requestedTheaterId;
            }
            if (isset($_GET['movie_id']) && (int)$_GET['movie_id'] > 0) {
                $requestedMovieId = (int)$_GET['movie_id'];
                if (!(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE id={$requestedMovieId}")) {
                    jsonResponse(array('success' => false, 'message' => 'Phim được chọn không tồn tại trong aurora_db.'), 422);
                }
                $where[] = 's.movie_id = ' . $requestedMovieId;
            }
        }
        if ($resource === 'theaters') {
            $scope = $this->enforceCinemaScope();
            if ($scope !== '') $where[] = 'id = ' . $this->getCurrentTheaterId();
        }
        if ($resource === 'movie-allocations') {
            $scope = $this->enforceCinemaScope();
            if ($scope !== '') $where[] = $scope;
        }

        if (!empty($_GET['q'])) {
            $qEsc = $this->db->real_escape_string(trim((string)$_GET['q']));
            if ($resource === 'schedules') {
                $where[] = "(m.title LIKE '%{$qEsc}%' OR sc.name LIKE '%{$qEsc}%' OR th.name LIKE '%{$qEsc}%')";
            } else if (!empty($cfg['search'])) {
                $parts = array();
                foreach ($cfg['search'] as $field) {
                    $parts[] = "`{$field}` LIKE '%{$qEsc}%'";
                }
                $where[] = '(' . implode(' OR ', $parts) . ')';
            }
        }
        if (!empty($_GET['status'])) {
            if ($resource === 'schedules') {
                $requestedStatus = strtolower(trim((string)$_GET['status']));
                if ($requestedStatus === 'cancelled') $where[] = "s.status='CANCELLED'";
                else if ($requestedStatus === 'finished') $where[] = "(s.status='CLOSED' OR (s.status<>'CANCELLED' AND s.ends_at<NOW()))";
                else if ($requestedStatus === 'running') $where[] = "s.status='OPEN' AND NOW() BETWEEN s.starts_at AND s.ends_at";
                else if ($requestedStatus === 'scheduled') $where[] = "s.status='OPEN' AND s.starts_at>NOW()";
            } else $where[] = "`status` = '" . $this->db->real_escape_string($_GET['status']) . "'";
        }
        if ($resource === 'schedules' && !empty($_GET['date'])) {
            $requestedDate = trim((string)$_GET['date']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)) {
                $where[] = "DATE(s.starts_at) = '" . $this->db->real_escape_string($requestedDate) . "'";
            }
        }
        if ($resource === 'schedules') {
            $requestedView = isset($_GET['view']) ? strtolower(trim((string)$_GET['view'])) : 'active';
            if ($requestedView === 'upcoming') $where[] = "s.status='OPEN' AND s.starts_at>NOW()";
            else if ($requestedView === 'history') $where[] = "(s.status='CLOSED' OR s.ends_at<NOW())";
            else if ($requestedView === 'active') $where[] = "s.status='OPEN' AND s.ends_at>=NOW()";
        }

        if ($resource === 'movie-allocations') {
            $allocTable = $this->db->query("SHOW TABLES LIKE 'movie_allocations'");
            if (!$allocTable || $allocTable->num_rows === 0) {
                jsonResponse(array('success' => true, 'data' => array()));
            }
            if (!empty($_GET['plan_id'])) {
                $where[] = "`plan_id` = " . (int)$_GET['plan_id'];
            }
            if (!empty($_GET['movie_id'])) {
                $where[] = "`movie_id` = " . (int)$_GET['movie_id'];
            }
            if (!empty($_GET['theater_id'])) {
                $where[] = "`theater_id` = " . (int)$_GET['theater_id'];
            }
            // Quản lý rạp only receives allocations produced by the Marketing
            // approval workflow. Legacy/system backfills remain queryable in
            // aurora_db for audit purposes, but are not operational plans.
            $where[] = "EXISTS (SELECT 1 FROM movie_plans workflow_mp WHERE workflow_mp.id=movie_allocations.plan_id AND workflow_mp.marketing_owner_id IS NOT NULL AND workflow_mp.approval_status='approved')";
            $lifecycle = isset($_GET['lifecycle']) ? strtolower(trim((string)$_GET['lifecycle'])) : 'all';
            if ($lifecycle === 'active') {
                $where[] = "allocated_end_date >= CURDATE() AND status NOT IN ('expired','completed','cancelled')
                    AND EXISTS (SELECT 1 FROM movie_plans lifecycle_mp WHERE lifecycle_mp.id=movie_allocations.plan_id
                        AND lifecycle_mp.expected_end_date>=CURDATE() AND lifecycle_mp.status NOT IN ('completed','cancelled'))";
            } else if ($lifecycle === 'history') {
                $where[] = "(allocated_end_date < CURDATE() OR status IN ('expired','completed','cancelled')
                    OR EXISTS (SELECT 1 FROM movie_plans lifecycle_mp WHERE lifecycle_mp.id=movie_allocations.plan_id
                        AND (lifecycle_mp.expected_end_date<CURDATE() OR lifecycle_mp.status IN ('completed','cancelled'))))";
            }
            $sql = "SELECT movie_allocations.*, CURDATE() server_date,
                           CASE WHEN allocated_end_date < CURDATE() OR status IN ('expired','completed','cancelled')
                                      OR EXISTS (SELECT 1 FROM movie_plans lifecycle_mp WHERE lifecycle_mp.id=movie_allocations.plan_id
                                          AND (lifecycle_mp.expected_end_date<CURDATE() OR lifecycle_mp.status IN ('completed','cancelled'))) THEN 'history'
                                WHEN allocated_start_date > CURDATE() THEN 'upcoming' ELSE 'active' END lifecycle_status,
                           DATEDIFF(allocated_end_date, CURDATE()) remaining_days,
                           (SELECT COUNT(*) FROM showtimes lifecycle_st
                             INNER JOIN screens lifecycle_sc ON lifecycle_sc.id=lifecycle_st.screen_id
                            WHERE lifecycle_st.movie_id=movie_allocations.movie_id
                              AND lifecycle_sc.theater_id=movie_allocations.theater_id
                              AND lifecycle_st.status<>'CANCELLED') schedule_count
                      FROM movie_allocations WHERE " . implode(' AND ', $where) . " ORDER BY allocated_end_date DESC, id DESC";
            $rows = $this->rows($sql);
            jsonResponse(array('success' => true, 'data' => $rows));
        }

        $select = '*';
        if ($resource === 'schedules') {
            $select = "s.id, s.screen_id, s.movie_id, sc.theater_id, th.name theater_name, th.city theater_city, DATE(s.starts_at) show_date, TIME(s.starts_at) start_time, TIME(s.ends_at) end_time, (SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE b.showtime_id=s.id AND b.status NOT IN ('CANCELLED','EXPIRED')) booked_seats, sc.total_seats, CASE WHEN s.status='CANCELLED' THEN 'cancelled' WHEN s.status='CLOSED' OR NOW() > s.ends_at THEN 'finished' WHEN NOW() BETWEEN s.starts_at AND s.ends_at THEN 'running' ELSE 'scheduled' END status, m.title movie_title, sc.name screen_name, s.ticket_price, COALESCE(d.operational_note, '') operational_note, COALESCE((SELECT GROUP_CONCAT(stt.ticket_type_id ORDER BY stt.ticket_type_id) FROM tms_showtime_ticket_types stt WHERE stt.showtime_id=s.id), '') ticket_type_ids, CASE WHEN s.starts_at > NOW() AND NOT EXISTS (SELECT 1 FROM bookings booking_history WHERE booking_history.showtime_id=s.id) THEN 1 ELSE 0 END can_delete, CASE WHEN s.starts_at <= NOW() THEN 'started' WHEN EXISTS (SELECT 1 FROM bookings booking_history WHERE booking_history.showtime_id=s.id) THEN 'has_booking_history' ELSE '' END delete_block_reason";

            $fromSql = ' FROM showtimes s JOIN movies m ON m.id=s.movie_id JOIN screens sc ON sc.id=s.screen_id JOIN theaters th ON th.id=sc.theater_id LEFT JOIN tms_schedule_details d ON d.showtime_id=s.id';
            $whereSql = implode(' AND ', $where);
            $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
            $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
            if ($perPage < 10) $perPage = 10;
            if ($perPage > 50) $perPage = 50;
            $total = (int)$this->scalar("SELECT COUNT(*){$fromSql} WHERE {$whereSql}");
            $totalPages = max(1, (int)ceil($total / $perPage));
            if ($page > $totalPages) $page = $totalPages;
            $offset = ($page - 1) * $perPage;
            $orderSql = $requestedView === 'history'
                ? ' ORDER BY s.starts_at DESC'
                : ' ORDER BY CASE WHEN NOW() BETWEEN s.starts_at AND s.ends_at THEN 0 ELSE 1 END, s.starts_at ASC';
            $rows = $this->rows("SELECT {$select}{$fromSql} WHERE {$whereSql}{$orderSql} LIMIT {$offset},{$perPage}");

            $summaryWhere = array('1=1');
            $summaryScope = $this->enforceCinemaScope('sc');
            if ($summaryScope !== '') $summaryWhere[] = $summaryScope;
            if (isset($requestedMovieId) && $requestedMovieId > 0) $summaryWhere[] = 's.movie_id=' . $requestedMovieId;
            if ($role === 'super_admin' && isset($requestedTheaterId) && $requestedTheaterId > 0) $summaryWhere[] = 'sc.theater_id=' . $requestedTheaterId;
            $summarySql = "SELECT
                SUM(CASE WHEN s.status='OPEN' AND s.starts_at>NOW() THEN 1 ELSE 0 END) scheduled,
                SUM(CASE WHEN s.status='OPEN' AND NOW() BETWEEN s.starts_at AND s.ends_at THEN 1 ELSE 0 END) running,
                SUM(CASE WHEN s.status='CLOSED' OR (s.status<>'CANCELLED' AND s.ends_at<NOW()) THEN 1 ELSE 0 END) finished,
                COUNT(DISTINCT CASE WHEN s.status='OPEN' AND s.ends_at>=NOW() THEN s.screen_id ELSE NULL END) active_rooms,
                COUNT(DISTINCT sc.theater_id) theaters
                FROM showtimes s JOIN screens sc ON sc.id=s.screen_id
                WHERE ".implode(' AND ', $summaryWhere);
            $summaryResult = $this->db->query($summarySql);
            $summary = $summaryResult ? $summaryResult->fetch_assoc() : array();
            $bookedWhere = array("b.status NOT IN ('CANCELLED','EXPIRED')");
            if ($summaryScope !== '') $bookedWhere[] = $summaryScope;
            if (isset($requestedMovieId) && $requestedMovieId > 0) $bookedWhere[] = 's.movie_id=' . $requestedMovieId;
            if ($role === 'super_admin' && isset($requestedTheaterId) && $requestedTheaterId > 0) $bookedWhere[] = 'sc.theater_id=' . $requestedTheaterId;
            $summary['booked_seats'] = (int)$this->scalar("SELECT COUNT(bs.id) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes s ON s.id=b.showtime_id INNER JOIN screens sc ON sc.id=s.screen_id WHERE ".implode(' AND ', $bookedWhere));
            jsonResponse(array(
                'success' => true,
                'data' => $rows,
                'meta' => array(
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'total_pages' => $totalPages,
                    'view' => $requestedView,
                    'theater_id' => isset($requestedTheaterId) ? $requestedTheaterId : ($role === 'super_admin' ? 0 : $this->getCurrentTheaterId()),
                    'summary' => $summary
                )
            ));
        }
        $sql = "SELECT {$select} FROM {$cfg['table']}" . ($resource === 'schedules' ? ' s JOIN movies m ON m.id=s.movie_id JOIN screens sc ON sc.id=s.screen_id LEFT JOIN tms_schedule_details d ON d.showtime_id=s.id' : '') . ' WHERE ' . implode(' AND ', $where) . ($resource === 'schedules' ? ' ORDER BY s.starts_at DESC' : ' ORDER BY id DESC');
        $rows = $this->rows($sql);
        jsonResponse(array('success' => true, 'data' => $rows));
    }

    private function fillMissingValues(array $values, $resource = '')
    {
        $filled = array();
        foreach ($values as $field => $value) {
            $fieldKey = strtolower((string)$field);
            $raw = $value;
            if (is_string($raw)) {
                $raw = trim($raw);
            }

            $default = null;
            if ($raw === null || $raw === '' || $raw === array()) {
                $lower = strtolower((string)$field);
                if (strpos($lower, 'name') !== false || strpos($lower, 'title') !== false || strpos($lower, 'label') !== false || strpos($lower, 'movie_title') !== false || strpos($lower, 'plan_name') !== false) {
                    $default = 'Thông tin đang cập nhật';
                } elseif (strpos($lower, 'description') !== false || strpos($lower, 'note') !== false || strpos($lower, 'details') !== false || strpos($lower, 'summary') !== false) {
                    $default = 'Mô tả đang được cập nhật.';
                } elseif (strpos($lower, 'phone') !== false || strpos($lower, 'address') !== false || strpos($lower, 'city') !== false || strpos($lower, 'location') !== false) {
                    $default = 'Đang cập nhật';
                } elseif (strpos($lower, 'code') !== false || strpos($lower, 'id') !== false || strpos($lower, 'sku') !== false || strpos($lower, 'no_') !== false) {
                    $default = 'AUTO-' . strtoupper(substr(md5((string)microtime(true) . $field), 0, 8));
                } elseif (strpos($lower, 'status') !== false) {
                    $default = $resource === 'movies' ? 'coming_soon' : ($resource === 'schedules' ? 'scheduled' : 'active');
                } elseif (strpos($lower, 'date') !== false || strpos($lower, 'time') !== false || strpos($lower, 'at') !== false) {
                    $default = date('Y-m-d');
                } elseif (strpos($lower, 'amount') !== false || strpos($lower, 'price') !== false || strpos($lower, 'cost') !== false || strpos($lower, 'value') !== false || strpos($lower, 'discount') !== false || strpos($lower, 'total') !== false) {
                    $default = 0;
                } elseif (strpos($lower, 'url') !== false || strpos($lower, 'image') !== false || strpos($lower, 'media') !== false || strpos($lower, 'file') !== false) {
                    $default = 'https://placehold.co/600x900/1f2937/ffffff?text=Aurora+Media';
                } elseif (strpos($lower, 'role') !== false) {
                    $default = 'cinema_admin';
                } elseif (strpos($lower, 'email') !== false) {
                    $default = 'contact@aurora-cinema.vn';
                } elseif (strpos($lower, 'country') !== false || strpos($lower, 'language') !== false || strpos($lower, 'genre') !== false || strpos($lower, 'format') !== false) {
                    $default = 'Việt Nam';
                } else {
                    $default = 'Thông tin đang cập nhật';
                }
            }

            $filled[$field] = $default !== null ? $default : $value;
        }
        return $filled;
    }

    public function save($resource)
    {
        if (!isset($this->resources[$resource])) {
            jsonResponse(array('success' => false, 'message' => 'Resource không tồn tại.'), 404);
        }
        if ($resource === 'movies') {
            $this->saveMovie();
        }
        if ($resource === 'schedules') {
            $this->saveSchedule();
        }
        if ($resource === 'movie-allocations') {
            $this->ensurePlanningSchema();
        }
        requireAdmin();
        $role = $this->getCurrentRole();
        $input = requestJson();
        $cfg = $this->resources[$resource];
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        if ($resource === 'screens' && $id > 0) {
            $scope = $this->enforceCinemaScope();
            if ($scope !== '' && !(int)$this->scalar('SELECT COUNT(*) FROM screens WHERE id='.$id.' AND '.$scope)) {
                jsonResponse(array('success' => false, 'message' => 'Bạn không được phép cập nhật phòng chiếu của rạp khác.'), 403);
            }
        }
        if ($resource === 'screens') {
            $this->ensureCinemaOwnershipSchema();
            if ($role === 'cinema_admin') {
                $ownedTheaterId = $this->getCurrentTheaterId();
                if ($ownedTheaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Tài khoản Quản lý rạp chưa được gán rạp phụ trách.'), 403);
                $input['theater_id'] = $ownedTheaterId;
            } elseif ($id === 0 && (!isset($input['theater_id']) || (int)$input['theater_id'] <= 0)) {
                jsonResponse(array('success' => false, 'message' => 'Quản lý tổng cần chọn rạp sở hữu trước khi tạo phòng chiếu.'), 400);
            }
        }

        // Kiểm tra phân quyền thực hiện theo từng vai trò
        if ($resource === 'ticket-types' && !in_array($role, array('super_admin', 'accounting'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng hoặc Kế Toán mới có quyền chỉnh sửa bảng giá vé.'), 403);
        }
        if ($resource === 'movies' && $role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền chỉnh sửa danh mục phim dùng chung.'), 403);
        }
        if ($resource === 'schedules') {
            if ($role === 'supervisor') {
                // Giám sát ca chỉ được phép cập nhật trạng thái suất chiếu
                if (isset($input['status']) && count($input) <= 2) {
                    $this->execute("UPDATE showtimes SET status = ? WHERE id = ?", 'si', array($input['status'], $id));
                    jsonResponse(array('success' => true, 'message' => 'Đã cập nhật trạng thái suất chiếu.'));
                }
                jsonResponse(array('success' => false, 'message' => 'Giám sát ca chỉ được phép cập nhật trạng thái vận hành của suất chiếu.'), 403);
            } elseif (!in_array($role, array('super_admin', 'cinema_admin'), true)) {
                jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng hoặc Quản lý rạp mới có quyền quản lý suất chiếu.'), 403);
            }
            $scope = $this->enforceCinemaScope('s');
            if ($scope !== '' && !(int)$this->scalar('SELECT COUNT(*) FROM showtimes s INNER JOIN screens sc ON sc.id=s.screen_id WHERE s.id='.$id.' AND '.$scope)) {
                jsonResponse(array('success' => false, 'message' => 'Bạn không được phép hủy suất chiếu của rạp khác.'), 403);
            }
        }
        if ($resource === 'screens') {
            if ($role === 'supervisor') {
                // Giám sát ca cập nhật thông số thiết bị phòng chiếu
                $allowedFields = array('projector_status', 'sound_system_status', 'hvac_temperature', 'status');
                $sets = array(); $params = array(); $types = '';
                foreach ($allowedFields as $f) {
                    if (array_key_exists($f, $input)) {
                        $sets[] = "`{$f}` = ?";
                        $params[] = $input[$f];
                        $types .= ($f === 'hvac_temperature' ? 'd' : 's');
                    }
                }
                if ($sets && $id > 0) {
                    $params[] = $id; $types .= 'i';
                    $this->execute("UPDATE screens SET " . implode(',', $sets) . " WHERE id = ?", $types, $params);
                    jsonResponse(array('success' => true, 'message' => 'Đã cập nhật trạng thái thiết bị phòng chiếu.'));
                }
                jsonResponse(array('success' => false, 'message' => 'Giám sát ca chỉ được phép điều chỉnh trạng thái thiết bị và nhiệt độ phòng.'), 403);
            } elseif (!in_array($role, array('super_admin', 'cinema_admin'), true)) {
                jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền quản lý phòng chiếu.'), 403);
            }
        }
        if ($resource === 'staff' && !in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền quản lý ca trực nhân viên.'), 403);
        }
        if ($resource === 'movie-allocations' && isset($input['status']) && $input['status'] === 'confirmed') {
            if ($role !== 'cinema_admin') {
                jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý rạp được xác nhận tiếp nhận kế hoạch của rạp mình.'), 403);
            }
            if ($id <= 0) jsonResponse(array('success' => false, 'message' => 'Thiếu mã phân bổ cần xác nhận.'), 400);
            $this->enforceMovieAllocationAccess($id);
            $allocationRows = $this->rows("SELECT ma.status FROM movie_allocations ma INNER JOIN movie_plans mp ON mp.id=ma.plan_id WHERE ma.id={$id} AND mp.marketing_owner_id IS NOT NULL AND mp.approval_status='approved' LIMIT 1");
            if (!$allocationRows) {
                jsonResponse(array('success' => false, 'message' => 'Phân bổ không thuộc luồng kế hoạch Marketing đã được Quản lý tổng duyệt.'), 409);
            }
            $allocationStatus = !empty($allocationRows[0]['status']) ? strtolower(trim((string)$allocationRows[0]['status'])) : '';
            if ($allocationStatus !== 'pending') {
                jsonResponse(array('success' => false, 'message' => 'Phân bổ này không còn ở trạng thái chờ xác nhận.'), 409);
            }
            $approver = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý rạp';
            $input['confirmed_by'] = $approver;
            $input['confirmed_at'] = date('Y-m-d H:i:s');
        }
        if ($resource === 'movie-allocations' && (!isset($input['status']) || $input['status'] !== 'confirmed')) {
            if ($role !== 'super_admin') {
                jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền phân bổ kế hoạch cho rạp.'), 403);
            }
            $planId = isset($input['plan_id']) ? (int)$input['plan_id'] : 0;
            $planRows = $planId > 0 ? $this->rows("SELECT movie_id, movie_title, format, expected_start_date, expected_end_date, status, approval_status, marketing_owner_id FROM movie_plans WHERE id = " . $planId) : array();
            if (empty($planRows) || $planRows[0]['status'] !== 'published' || $planRows[0]['approval_status'] !== 'approved' || empty($planRows[0]['marketing_owner_id'])) {
                jsonResponse(array('success' => false, 'message' => 'Chỉ kế hoạch Marketing đã được Quản lý tổng phê duyệt mới được phân bổ cho Quản lý rạp.'), 422);
            }
            $theaterId = isset($input['theater_id']) ? (int)$input['theater_id'] : 0;
            $theaterRows = $theaterId > 0 ? $this->rows("SELECT id, name FROM theaters WHERE id = " . $theaterId) : array();
            if (empty($theaterRows)) {
                jsonResponse(array('success' => false, 'message' => 'Cụm rạp được chọn không tồn tại trong aurora_db.'), 422);
            }
            if ($id === 0 && (int)$this->scalar("SELECT COUNT(*) FROM movie_allocations WHERE plan_id = {$planId} AND theater_id = {$theaterId}")) {
                jsonResponse(array('success' => false, 'message' => 'Kế hoạch này đã được phân bổ cho cụm rạp đã chọn.'), 409);
            }
            // Tên rạp và thông tin phim luôn lấy từ Aurora DB; không tin dữ
            // liệu mô tả do trình duyệt gửi lên.
            $input['movie_id'] = (int)$planRows[0]['movie_id'];
            $input['movie_title'] = $planRows[0]['movie_title'];
            $input['theater_id'] = $theaterId;
            $input['theater_name'] = $theaterRows[0]['name'];
            $input['preferred_screen_types'] = $planRows[0]['format'];
            $input['allocated_start_date'] = $planRows[0]['expected_start_date'];
            $input['allocated_end_date'] = $planRows[0]['expected_end_date'];
            $input['status'] = 'pending';
        }

        $values = array();
        foreach ($cfg['fields'] as $field) {
            if (array_key_exists($field, $input)) {
                $values[$field] = $input[$field];
            }
        }
        $values = $this->fillMissingValues($values, $resource);
        if (!$values) {
            jsonResponse(array('success' => false, 'message' => 'Không có dữ liệu hợp lệ.'), 400);
        }

        if ($id > 0) {
            $sets = array();
            foreach ($values as $field => $value) {
                $valEsc = $this->db->real_escape_string($value);
                $sets[] = "`{$field}` = '{$valEsc}'";
            }
            if (!$this->db->query("UPDATE {$cfg['table']} SET " . implode(',', $sets) . " WHERE id = " . $id)) {
                jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật dữ liệu trong aurora_db: ' . $this->db->error), 500);
            }
            $message = 'Cập nhật thành công.';
        } else {
            $fields = array_keys($values);
            $valEscaped = array();
            foreach ($values as $value) {
                $valEscaped[] = "'" . $this->db->real_escape_string($value) . "'";
            }
            if (!$this->db->query("INSERT INTO {$cfg['table']} (`" . implode('`,`', $fields) . "`) VALUES (" . implode(',', $valEscaped) . ")")) {
                jsonResponse(array('success' => false, 'message' => 'Không thể ghi dữ liệu vào aurora_db: ' . $this->db->error), 500);
            }
            $id = $this->db->insert_id;
            $message = 'Tạo mới thành công.';
        }

        if ($resource === 'screens') {
            $actor = !empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'system';
            $actorEsc = $this->db->real_escape_string($actor);
            $detail = $id > 0 ? 'Cập nhật thông tin phòng và sức chứa.' : 'Tạo phòng chiếu mới.';
            $detailEsc = $this->db->real_escape_string($detail);
            $theaterId = isset($values['theater_id']) ? (int)$values['theater_id'] : (int)$this->scalar('SELECT theater_id FROM screens WHERE id='.$id);
            $this->db->query("INSERT INTO tms_cinema_scope_audits (actor_username, action_name, theater_id, screen_id, detail, created_at) VALUES ('{$actorEsc}', 'screen_saved', {$theaterId}, {$id}, '{$detailEsc}', NOW())");
        }

        jsonResponse(array('success' => true, 'message' => $message, 'data' => array('id' => $id)), $id && !isset($input['id']) ? 201 : 200);
    }

    private function ensureMovieCatalogSchema()
    {
        $masterTable = $this->db->query("SHOW TABLES LIKE 'movies'");
        if (!$masterTable || !$masterTable->num_rows) {
            jsonResponse(array('success' => false, 'message' => 'Không tìm thấy bảng movies trong aurora_db.'), 500);
        }
        $managementColumns = array(
            'management_priority' => "VARCHAR(20) NOT NULL DEFAULT 'normal'",
            'management_note' => 'TEXT NULL',
            'lifecycle_updated_by' => 'VARCHAR(120) NULL',
            'lifecycle_updated_at' => 'DATETIME NULL'
        );
        foreach ($managementColumns as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM movies LIKE '{$column}'");
            if (!$exists || $exists->num_rows === 0) {
                if (!$this->db->query("ALTER TABLE movies ADD COLUMN {$column} {$definition}")) {
                    jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp dữ liệu điều hành phim trong aurora_db: '.$this->db->error),500);
                }
            }
        }
        $priorityIndex = $this->db->query("SHOW INDEX FROM movies WHERE Key_name='idx_movies_management_priority'");
        if (!$priorityIndex || $priorityIndex->num_rows === 0) $this->db->query('CREATE INDEX idx_movies_management_priority ON movies (management_priority,status,release_date)');
    }

    private function ensurePlanningSchema()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS movie_plans (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, plan_code VARCHAR(50) NOT NULL, plan_name VARCHAR(255) NOT NULL,
            plan_month INT NOT NULL, plan_year INT NOT NULL, movie_id BIGINT UNSIGNED NOT NULL, movie_title VARCHAR(200) NOT NULL,
            format VARCHAR(100) NOT NULL, expected_start_date DATE NOT NULL, expected_end_date DATE NOT NULL,
            target_revenue DECIMAL(14,2) NOT NULL DEFAULT 0, target_screenings_per_day INT NOT NULL DEFAULT 0,
            priority_level VARCHAR(20) NOT NULL DEFAULT 'medium', status VARCHAR(30) NOT NULL DEFAULT 'draft', note TEXT NOT NULL,
            created_by VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, approved_by VARCHAR(120) NOT NULL, approved_at DATETIME NOT NULL,
            updated_by VARCHAR(120) NOT NULL, updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS movie_allocations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, plan_id BIGINT UNSIGNED NOT NULL, movie_id BIGINT UNSIGNED NOT NULL,
            movie_title VARCHAR(200) NOT NULL, theater_id BIGINT UNSIGNED NOT NULL, theater_name VARCHAR(150) NOT NULL,
            min_screenings_per_day INT NOT NULL DEFAULT 0, preferred_screen_types VARCHAR(120) NOT NULL,
            allocated_start_date DATE NOT NULL, allocated_end_date DATE NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'pending',
            confirmed_by VARCHAR(120) NOT NULL, confirmed_at DATETIME NOT NULL,
            UNIQUE KEY uq_movie_allocation_plan_theater (plan_id, theater_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        // Đồng bộ tên hiển thị từ bảng chủ và bổ sung ràng buộc cho database
        // cũ. BINARY tránh lỗi trộn collation giữa các bản schema lịch sử.
        $this->db->query("UPDATE movie_allocations ma INNER JOIN theaters t ON t.id=ma.theater_id SET ma.theater_name=t.name WHERE BINARY ma.theater_name<>BINARY t.name");
        $allocationUniqueIndex = $this->db->query("SHOW INDEX FROM movie_allocations WHERE Key_name='uq_movie_allocation_plan_theater'");
        if ($allocationUniqueIndex && $allocationUniqueIndex->num_rows === 0) {
            $this->db->query("ALTER TABLE movie_allocations ADD UNIQUE KEY uq_movie_allocation_plan_theater (plan_id, theater_id)");
        }
        // Dữ liệu từ luồng cũ có bước duyệt không phù hợp với quyền Quản lý tổng.
        // Chuẩn hóa ngay khi khởi tạo để giao diện và dữ liệu luôn dùng cùng một vòng đời.
        $this->db->query("UPDATE movie_plans SET status = CASE WHEN status = 'pending_approval' THEN 'draft' WHEN status = 'approved' THEN 'published' ELSE status END WHERE status IN ('pending_approval', 'approved')");
        $this->db->query("DELETE ma FROM movie_allocations ma INNER JOIN movie_plans mp ON mp.id = ma.plan_id WHERE mp.status = 'draft'");
        // Lưu kế hoạch hết thời hạn vào lịch sử trong aurora_db. Không xóa dữ
        // liệu, chỉ khóa khả năng dùng bản phân bổ đó để tạo suất chiếu mới.
        $this->db->query("UPDATE movie_allocations SET status='expired' WHERE allocated_end_date < CURDATE() AND status IN ('pending','confirmed','deploying')");
        $this->db->query("UPDATE movie_plans SET status='completed', updated_at=NOW() WHERE expected_end_date < CURDATE() AND status IN ('published','in_progress')");
    }

    /**
     * Historical databases allowed showtimes to be created without a movie
     * plan. Repair those records once, in-place, so every movie/theater pair
     * used by scheduling has an approved plan and allocation in aurora_db.
     * The deterministic plan code makes this safe to run on every deployment.
     */
    private function backfillScheduledMoviePlans()
    {
        $missing = $this->rows("SELECT m.id movie_id,m.title movie_title,m.format movie_format,sc.theater_id,t.name theater_name,
                    DATE(MIN(st.starts_at)) first_show_date,DATE(MAX(st.ends_at)) last_show_date
               FROM showtimes st
               INNER JOIN screens sc ON sc.id=st.screen_id
               INNER JOIN theaters t ON t.id=sc.theater_id
               INNER JOIN movies m ON m.id=st.movie_id
              WHERE st.status<>'CANCELLED'
                AND NOT EXISTS (
                    SELECT 1 FROM movie_allocations existing_ma
                    INNER JOIN movie_plans existing_mp ON existing_mp.id=existing_ma.plan_id
                    WHERE existing_ma.movie_id=st.movie_id
                      AND existing_ma.theater_id=sc.theater_id
                      AND existing_mp.status IN ('published','in_progress','completed')
                )
              GROUP BY m.id,m.title,m.format,sc.theater_id,t.name
              ORDER BY m.id,sc.theater_id");
        if (!$missing) return 0;

        if (!$this->beginDbTransaction()) {
            jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu đồng bộ kế hoạch cho lịch chiếu hiện hữu.'),500);
        }
        $createdAllocations = 0;
        try {
            foreach ($missing as $item) {
                $movieId = (int)$item['movie_id'];
                $theaterId = (int)$item['theater_id'];
                $movieTitle = trim((string)$item['movie_title']);
                $movieFormat = trim((string)$item['movie_format']);
                if ($movieFormat === '') $movieFormat = '2D Digital';
                $startDate = trim((string)$item['first_show_date']);
                $endDate = trim((string)$item['last_show_date']);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) $startDate = date('Y-m-d');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) || $endDate < $startDate) $endDate = $startDate;
                $planCode = 'AUTO-SCHEDULE-M' . $movieId;
                $planCodeEsc = $this->db->real_escape_string($planCode);
                $titleEsc = $this->db->real_escape_string($movieTitle);
                $formatEsc = $this->db->real_escape_string($movieFormat);
                $startEsc = $this->db->real_escape_string($startDate);
                $endEsc = $this->db->real_escape_string($endDate);
                $planRows = $this->rows("SELECT id,expected_start_date,expected_end_date,status FROM movie_plans WHERE plan_code='{$planCodeEsc}' AND movie_id={$movieId} ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $dailyMinimum = max(1, (int)$this->scalar("SELECT MAX(daily_count) FROM (SELECT COUNT(*) daily_count FROM showtimes daily_st INNER JOIN screens daily_sc ON daily_sc.id=daily_st.screen_id WHERE daily_st.movie_id={$movieId} AND daily_sc.theater_id={$theaterId} AND daily_st.status<>'CANCELLED' GROUP BY DATE(daily_st.starts_at)) schedule_days"));
                $planStatus = $endDate < date('Y-m-d') ? 'completed' : 'published';
                if (!$planRows) {
                    $planNameEsc = $this->db->real_escape_string('Kế hoạch khôi phục lịch hiện hữu - ' . $movieTitle);
                    $noteEsc = $this->db->real_escape_string('Tự động tạo từ các suất chiếu đã tồn tại để chuẩn hóa dữ liệu kế hoạch. Không phải dữ liệu giả.');
                    $month = (int)substr($startDate, 5, 2); $year = (int)substr($startDate, 0, 4);
                    $statusEsc = $this->db->real_escape_string($planStatus);
                    $insertPlan = "INSERT INTO movie_plans (plan_code,plan_name,plan_month,plan_year,movie_id,movie_title,format,expected_start_date,expected_end_date,target_revenue,target_screenings_per_day,priority_level,status,note,created_by,created_at,approved_by,approved_at,updated_by,updated_at)
                        VALUES ('{$planCodeEsc}','{$planNameEsc}',{$month},{$year},{$movieId},'{$titleEsc}','{$formatEsc}','{$startEsc}','{$endEsc}',0,{$dailyMinimum},'medium','{$statusEsc}','{$noteEsc}','system_schedule_backfill',NOW(),'Quản lý tổng - khôi phục lịch hiện hữu',NOW(),'system_schedule_backfill',NOW())";
                    if (!$this->db->query($insertPlan)) throw new Exception('Không thể tạo kế hoạch cho phim '.$movieTitle.': '.$this->db->error);
                    $planId = (int)$this->db->insert_id;
                } else {
                    $planId = (int)$planRows[0]['id'];
                    $mergedStart = $startDate < $planRows[0]['expected_start_date'] ? $startDate : $planRows[0]['expected_start_date'];
                    $mergedEnd = $endDate > $planRows[0]['expected_end_date'] ? $endDate : $planRows[0]['expected_end_date'];
                    $mergedStatus = $mergedEnd < date('Y-m-d') ? 'completed' : 'published';
                    $this->db->query("UPDATE movie_plans SET expected_start_date='".$this->db->real_escape_string($mergedStart)."',expected_end_date='".$this->db->real_escape_string($mergedEnd)."',target_screenings_per_day=GREATEST(target_screenings_per_day,{$dailyMinimum}),status='".$this->db->real_escape_string($mergedStatus)."',updated_by='system_schedule_backfill',updated_at=NOW() WHERE id={$planId}");
                }
                $allocationStatus = $endDate < date('Y-m-d') ? 'completed' : 'deploying';
                $theaterEsc = $this->db->real_escape_string((string)$item['theater_name']);
                $allocationStatusEsc = $this->db->real_escape_string($allocationStatus);
                $insertAllocation = "INSERT INTO movie_allocations (plan_id,movie_id,movie_title,theater_id,theater_name,min_screenings_per_day,preferred_screen_types,allocated_start_date,allocated_end_date,status,confirmed_by,confirmed_at)
                    VALUES ({$planId},{$movieId},'{$titleEsc}',{$theaterId},'{$theaterEsc}',{$dailyMinimum},'{$formatEsc}','{$startEsc}','{$endEsc}','{$allocationStatusEsc}','Quản lý tổng - khôi phục lịch hiện hữu',NOW())
                    ON DUPLICATE KEY UPDATE movie_id=VALUES(movie_id),movie_title=VALUES(movie_title),theater_name=VALUES(theater_name),min_screenings_per_day=GREATEST(min_screenings_per_day,VALUES(min_screenings_per_day)),preferred_screen_types=VALUES(preferred_screen_types),allocated_start_date=LEAST(allocated_start_date,VALUES(allocated_start_date)),allocated_end_date=GREATEST(allocated_end_date,VALUES(allocated_end_date)),status=VALUES(status),confirmed_by=VALUES(confirmed_by),confirmed_at=VALUES(confirmed_at)";
                if (!$this->db->query($insertAllocation)) throw new Exception('Không thể tạo phân bổ cho phim '.$movieTitle.': '.$this->db->error);
                $createdAllocations++;
            }
            if (!$this->commitDbTransaction()) throw new Exception('Không thể hoàn tất đồng bộ kế hoạch phim vào aurora_db.');
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success'=>false,'message'=>$error->getMessage()),500);
        }
        if ($createdAllocations > 0 && function_exists('writeTmsAuditLog')) {
            writeTmsAuditLog($this->db,'SCHEDULE_PLAN_BACKFILLED','Đã tạo kế hoạch và phân bổ cho '.$createdAllocations.' phim-rạp có lịch chiếu hiện hữu.',array('module'=>'movies','entity_type'=>'movie_plan','entity_id'=>'schedule_backfill','severity'=>'success','metadata'=>array('created_allocations'=>$createdAllocations)));
        }
        return $createdAllocations;
    }

    /**
     * Build one canonical movie-catalogue snapshot directly from
     * aurora_db.movies.  Both the normal GET route and the explicit sync
     * command use this method, so there is no second cache/table that can
     * drift away from the database.
     */
    private function movieCatalogSnapshot()
    {
        $where = array('1=1');
        if (!empty($_GET['q'])) {
            $query = $this->db->real_escape_string($_GET['q']);
            $where[] = "(title LIKE '%{$query}%' OR format LIKE '%{$query}%' OR movie_code LIKE '%{$query}%')";
        }
        if (!empty($_GET['status'])) {
            $status = $this->db->real_escape_string(strtolower($_GET['status']));
            $where[] = "LOWER(status) = '{$status}'";
        }
        $sql = "SELECT *, LOWER(status) normalized_status FROM movies WHERE " . implode(' AND ', $where) . ' ORDER BY id DESC';
        $movies = $this->rows($sql);
        foreach ($movies as &$movie) {
            $movie['status'] = isset($movie['normalized_status']) ? $movie['normalized_status'] : strtolower((string)$movie['status']);
            unset($movie['normalized_status']);
        }
        unset($movie);
        $versionParts = array();
        $lastModifiedAt = null;
        foreach ($movies as $movie) {
            $updatedAt = isset($movie['updated_at']) ? (string)$movie['updated_at'] : '';
            $versionParts[] = (int)$movie['id'] . ':' . $updatedAt . ':' . (string)$movie['status'];
            if ($updatedAt !== '' && ($lastModifiedAt === null || $updatedAt > $lastModifiedAt)) $lastModifiedAt = $updatedAt;
        }
        $serverClock = $this->rows("SELECT DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s') server_time");
        return array(
            'data' => $movies,
            'meta' => array(
                'source' => 'aurora_db.movies',
                'row_count' => count($movies),
                'version' => sha1(implode('|', $versionParts)),
                'last_modified_at' => $lastModifiedAt,
                'server_time' => $serverClock ? (string)$serverClock[0]['server_time'] : ''
            )
        );
    }

    private function listMovies()
    {
        $snapshot = $this->movieCatalogSnapshot();
        jsonResponse(array('success' => true, 'data' => $snapshot['data'], 'meta' => $snapshot['meta']));
    }

    /**
     * Manual synchronization command used by the catalogue reload button.
     * It reads a fresh snapshot in the same request and records the completed
     * synchronization in aurora_db for traceability.
     */
    public function syncMovieCatalog($user)
    {
        $this->ensureMovieCatalogSchema();
        $snapshot = $this->movieCatalogSnapshot();
        $actor = !empty($user['username']) ? $user['username'] : (!empty($user['full_name']) ? $user['full_name'] : 'system');
        $actorEsc = $this->db->real_escape_string($actor);
        $versionEsc = $this->db->real_escape_string($snapshot['meta']['version']);
        $rowCount = (int)$snapshot['meta']['row_count'];

        if (!$this->db->query("CREATE TABLE IF NOT EXISTS tms_data_sync_state (
            resource_key VARCHAR(80) NOT NULL PRIMARY KEY,
            source_name VARCHAR(120) NOT NULL,
            snapshot_version CHAR(40) NOT NULL,
            row_count INT NOT NULL DEFAULT 0,
            last_synced_by VARCHAR(120) NOT NULL,
            last_synced_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8")) {
            jsonResponse(array('success'=>false,'message'=>'Không thể khởi tạo trạng thái đồng bộ trong aurora_db: '.$this->db->error),500);
        }
        $syncSql = "INSERT INTO tms_data_sync_state (resource_key,source_name,snapshot_version,row_count,last_synced_by,last_synced_at,updated_at)
            VALUES ('movie_catalog','aurora_db.movies','{$versionEsc}',{$rowCount},'{$actorEsc}',NOW(),NOW())
            ON DUPLICATE KEY UPDATE source_name=VALUES(source_name),snapshot_version=VALUES(snapshot_version),row_count=VALUES(row_count),last_synced_by=VALUES(last_synced_by),last_synced_at=NOW(),updated_at=NOW()";
        if (!$this->db->query($syncSql)) {
            jsonResponse(array('success'=>false,'message'=>'Không thể ghi trạng thái đồng bộ vào aurora_db: '.$this->db->error),500);
        }
        $snapshot['meta']['manual_sync'] = true;
        $snapshot['meta']['synced_by'] = $actor;
        $syncClock = $this->rows("SELECT DATE_FORMAT(last_synced_at,'%Y-%m-%d %H:%i:%s') synced_at FROM tms_data_sync_state WHERE resource_key='movie_catalog' LIMIT 1");
        $snapshot['meta']['synced_at'] = $syncClock ? (string)$syncClock[0]['synced_at'] : $snapshot['meta']['server_time'];
        if (function_exists('writeTmsAuditLog')) {
            writeTmsAuditLog($this->db, 'MOVIE_CATALOG_SYNCED', 'Đồng bộ lại danh sách phim trực tiếp từ aurora_db.movies.', array('module'=>'movies','entity_type'=>'movie_catalog','entity_id'=>'movie_catalog','severity'=>'info','metadata'=>array('row_count'=>$rowCount,'snapshot_version'=>$snapshot['meta']['version'])));
        }
        jsonResponse(array('success'=>true,'message'=>'Đã đồng bộ '.$rowCount.' phim mới nhất từ aurora_db.','data'=>$snapshot['data'],'meta'=>$snapshot['meta']));
    }

    /**
     * Operational command center for a movie lifecycle.  This is deliberately
     * separate from the master catalogue CRUD: it changes release operations,
     * priority and internal notes without rewriting the movie profile.
     */
    public function movieManagement()
    {
        $user = requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được điều hành vòng đời phim toàn hệ thống.'),403);
        $this->ensureMovieCatalogSchema();
        $this->ensurePlanningSchema();
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if ($method === 'GET') return $this->listMovieManagement();
        if ($method === 'PUT' || $method === 'POST') return $this->updateMovieManagement($user);
        jsonResponse(array('success'=>false,'message'=>'Phương thức điều hành phim không được hỗ trợ.'),405);
    }

    private function listMovieManagement()
    {
        $where = array('1=1');
        if (!empty($_GET['q'])) {
            $q = $this->db->real_escape_string(trim((string)$_GET['q']));
            $where[] = "(m.title LIKE '%{$q}%' OR m.original_title LIKE '%{$q}%' OR m.movie_code LIKE '%{$q}%')";
        }
        if (!empty($_GET['status']) && in_array($_GET['status'],array('draft','coming_soon','now_showing','special_showing','ended'),true)) {
            $where[] = "m.status='".$this->db->real_escape_string($_GET['status'])."'";
        }
        if (!empty($_GET['priority']) && in_array($_GET['priority'],array('normal','high','critical'),true)) {
            $where[] = "m.management_priority='".$this->db->real_escape_string($_GET['priority'])."'";
        }
        $activeShowtimeSql = "(SELECT COUNT(*) FROM showtimes live_st WHERE live_st.movie_id=m.id AND live_st.status='OPEN' AND live_st.ends_at>=NOW())";
        $attentionSql = "(TRIM(COALESCE(m.poster_url,''))='' OR TRIM(COALESCE(m.trailer_url,''))='' OR m.expected_end_date<m.release_date OR (m.status='now_showing' AND {$activeShowtimeSql}=0) OR (m.status='coming_soon' AND m.release_date<CURDATE()))";
        if (!empty($_GET['attention']) && $_GET['attention']==='1') $where[] = $attentionSql;
        $sql = "SELECT m.id,m.movie_code,m.title,m.original_title,m.genre,m.duration_minutes,m.age_rating,m.format,m.release_date,m.expected_end_date,m.poster_url,m.trailer_url,m.status,m.is_hot,m.management_priority,m.management_note,m.lifecycle_updated_by,m.lifecycle_updated_at,m.updated_at,
            (SELECT COUNT(DISTINCT ma.theater_id) FROM movie_allocations ma WHERE ma.movie_id=m.id AND ma.status IN ('pending','confirmed','deploying')) allocated_theaters,
            (SELECT COUNT(*) FROM movie_allocations ma WHERE ma.movie_id=m.id AND ma.status IN ('confirmed','deploying') AND ma.allocated_end_date>=CURDATE()) active_allocations,
            {$activeShowtimeSql} active_showtimes,
            (SELECT COUNT(*) FROM showtimes all_st WHERE all_st.movie_id=m.id) total_showtimes,
            (SELECT MIN(next_st.starts_at) FROM showtimes next_st WHERE next_st.movie_id=m.id AND next_st.status='OPEN' AND next_st.starts_at>=NOW()) next_showtime_at,
            (SELECT COUNT(bs.id) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes sold_st ON sold_st.id=b.showtime_id WHERE sold_st.movie_id=m.id AND b.status NOT IN ('CANCELLED','EXPIRED')) sold_tickets,
            CASE WHEN m.expected_end_date<m.release_date OR (m.status='now_showing' AND {$activeShowtimeSql}=0) THEN 'critical' WHEN {$attentionSql} THEN 'warning' ELSE 'ready' END attention_level,
            CASE WHEN m.expected_end_date<m.release_date THEN 'Ngày kết thúc trước ngày phát hành' WHEN m.status='now_showing' AND {$activeShowtimeSql}=0 THEN 'Đang chiếu nhưng chưa có suất chiếu hoạt động' WHEN m.status='coming_soon' AND m.release_date<CURDATE() THEN 'Đã qua ngày phát hành nhưng vẫn ở trạng thái sắp chiếu' WHEN TRIM(COALESCE(m.poster_url,''))='' THEN 'Thiếu poster phim' WHEN TRIM(COALESCE(m.trailer_url,''))='' THEN 'Thiếu trailer phim' ELSE '' END attention_message
            FROM movies m WHERE ".implode(' AND ',$where)." ORDER BY CASE m.management_priority WHEN 'critical' THEN 0 WHEN 'high' THEN 1 ELSE 2 END,CASE m.status WHEN 'now_showing' THEN 0 WHEN 'special_showing' THEN 1 WHEN 'coming_soon' THEN 2 WHEN 'draft' THEN 3 ELSE 4 END,m.release_date ASC,m.id DESC";
        $rows = $this->rows($sql);
        foreach ($rows as &$row) {
            foreach (array('id','duration_minutes','is_hot','allocated_theaters','active_allocations','active_showtimes','total_showtimes','sold_tickets') as $field) $row[$field]=(int)$row[$field];
        }
        unset($row);
        $summary = array(
            'total'=>(int)$this->scalar('SELECT COUNT(*) FROM movies'),
            'now_showing'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='now_showing'"),
            'coming_soon'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='coming_soon'"),
            'special_showing'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='special_showing'"),
            'hot'=>(int)$this->scalar('SELECT COUNT(*) FROM movies WHERE is_hot=1'),
            'attention'=>(int)$this->scalar("SELECT COUNT(*) FROM movies m WHERE {$attentionSql}"),
            'active_showtimes'=>(int)$this->scalar("SELECT COUNT(*) FROM showtimes WHERE status='OPEN' AND ends_at>=NOW()"),
            'active_theaters'=>(int)$this->scalar("SELECT COUNT(DISTINCT theater_id) FROM movie_allocations WHERE status IN ('confirmed','deploying') AND allocated_end_date>=CURDATE()")
        );
        jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('summary'=>$summary,'server_date'=>(string)$this->scalar('SELECT CURDATE()'),'source'=>'aurora_db')));
    }

    private function updateMovieManagement($user)
    {
        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id'])?(int)$input['id']:0);
        if ($id<=0) jsonResponse(array('success'=>false,'message'=>'Phim cần điều hành không hợp lệ.'),422);
        $existing = $this->rows("SELECT id,movie_code,title,status,management_priority,is_hot,release_date,expected_end_date FROM movies WHERE id={$id} LIMIT 1");
        if (!$existing) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy phim trong aurora_db.'),404);
        $status = isset($input['status'])?trim((string)$input['status']):$existing[0]['status'];
        $priority = isset($input['management_priority'])?trim((string)$input['management_priority']):$existing[0]['management_priority'];
        $isHot = isset($input['is_hot'])&&!empty($input['is_hot'])?1:0;
        $note = isset($input['management_note'])?trim((string)$input['management_note']):'';
        $release = isset($input['release_date'])?trim((string)$input['release_date']):$existing[0]['release_date'];
        $end = isset($input['expected_end_date'])?trim((string)$input['expected_end_date']):$existing[0]['expected_end_date'];
        if (!in_array($status,array('coming_soon','now_showing','special_showing','ended'),true)) jsonResponse(array('success'=>false,'message'=>'Trạng thái vòng đời phim không hợp lệ.'),422);
        if (!in_array($priority,array('normal','high','critical'),true)) jsonResponse(array('success'=>false,'message'=>'Mức ưu tiên điều hành không hợp lệ.'),422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$release)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$end)||$end<$release) jsonResponse(array('success'=>false,'message'=>'Thời gian phát hành không hợp lệ hoặc ngày kết thúc đứng trước ngày phát hành.'),422);
        if (strlen($note)>2000) jsonResponse(array('success'=>false,'message'=>'Ghi chú điều hành chỉ được tối đa 2.000 ký tự.'),422);
        $actor = isset($user['full_name'])?$user['full_name']:(isset($user['username'])?$user['username']:'Quản lý tổng');
        $statusEsc=$this->db->real_escape_string($status);$priorityEsc=$this->db->real_escape_string($priority);$noteEsc=$this->db->real_escape_string($note);$releaseEsc=$this->db->real_escape_string($release);$endEsc=$this->db->real_escape_string($end);$actorEsc=$this->db->real_escape_string($actor);
        if (!$this->db->query("UPDATE movies SET status='{$statusEsc}',management_priority='{$priorityEsc}',is_hot={$isHot},management_note='{$noteEsc}',release_date='{$releaseEsc}',expected_end_date='{$endEsc}',lifecycle_updated_by='{$actorEsc}',lifecycle_updated_at=NOW(),updated_at=NOW() WHERE id={$id} LIMIT 1")) jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật điều hành phim trong aurora_db: '.$this->db->error),500);
        if (function_exists('writeTmsAuditLog')) writeTmsAuditLog($this->db,'MOVIE_LIFECYCLE_UPDATED','Điều hành vòng đời phim '.$existing[0]['movie_code'].' - '.$existing[0]['title'].'.',array('module'=>'movies','entity_type'=>'movie','entity_id'=>(string)$id,'severity'=>'success','metadata'=>array('from_status'=>$existing[0]['status'],'to_status'=>$status,'priority'=>$priority,'is_hot'=>$isHot)));
        jsonResponse(array('success'=>true,'message'=>'Đã cập nhật trạng thái điều hành phim trong aurora_db.','data'=>array('id'=>$id)));
    }

    /**
     * Return the cinema workspaces available to the schedule module. Counts
     * come directly from aurora_db so the selection screen is operational,
     * not a hard-coded directory.
     */
    public function scheduleTheaters()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền xem phạm vi rạp lập lịch.'), 403);
        }
        $this->ensureCinemaOwnershipSchema();
        $this->ensurePlanningSchema();
        $where = array('1=1');
        if ($role !== 'super_admin') {
            $theaterId = $this->getCurrentTheaterId();
            if ($theaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Tài khoản chưa được gán rạp phụ trách.'), 403);
            $where[] = 't.id=' . $theaterId;
        }
        $sql = "SELECT t.id, t.name, t.address, t.city,
                       (SELECT COUNT(*) FROM screens sc WHERE sc.theater_id=t.id) screen_count,
                       (SELECT COUNT(DISTINCT ma.movie_id)
                          FROM movie_allocations ma
                          INNER JOIN movie_plans mp ON mp.id=ma.plan_id
                         WHERE ma.theater_id=t.id
                           AND ma.status IN ('confirmed','deploying')
                           AND mp.status IN ('published','in_progress')
                           AND mp.approval_status='approved'
                           AND mp.marketing_owner_id IS NOT NULL
                           AND ma.allocated_start_date<=CURDATE() AND ma.allocated_end_date>=CURDATE()
                           AND mp.expected_start_date<=CURDATE() AND mp.expected_end_date>=CURDATE()) allocated_movie_count,
                       (SELECT COUNT(*) FROM showtimes st
                          INNER JOIN screens active_sc ON active_sc.id=st.screen_id
                         WHERE active_sc.theater_id=t.id
                           AND st.status='OPEN' AND st.ends_at>=NOW()) active_showtime_count,
                       (SELECT MIN(st.starts_at) FROM showtimes st
                          INNER JOIN screens next_sc ON next_sc.id=st.screen_id
                         WHERE next_sc.theater_id=t.id
                           AND st.status='OPEN' AND st.starts_at>=NOW()) next_showtime_at
                  FROM theaters t
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY t.city ASC, t.name ASC";
        jsonResponse(array('success' => true, 'data' => $this->rows($sql)));
    }

    public function scheduleMovies()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin', 'supervisor'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền xem danh mục phim lập lịch.'), 403);
        }
        $this->ensureMovieCatalogSchema();
        $this->ensurePlanningSchema();
        if ($role === 'super_admin') {
            $theaterId = isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0;
            if ($theaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp trước khi chọn phim.'), 422);
            if (!(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$theaterId}")) {
                jsonResponse(array('success' => false, 'message' => 'Cụm rạp được chọn không tồn tại trong aurora_db.'), 422);
            }
        } else if ($role === 'cinema_admin' || $role === 'supervisor') {
            $theaterId = $this->getCurrentTheaterId();
            if ($theaterId <= 0) {
                jsonResponse(array('success' => false, 'message' => 'Tài khoản chưa được gán rạp phụ trách.'), 403);
            }
        }
        // The scheduling catalogue follows the real workflow only:
        // Marketing plan -> Quản lý tổng approval/allocation -> Quản lý rạp
        // confirmation. Historical AUTO-SCHEDULE repair records stay in the
        // database for audit/history but never become new scheduling input.
        $this->ensureMovieAllocationTasksSchema();
        $sql = "SELECT m.*,
                       MAX(ma.id) allocation_id,
                       {$theaterId} theater_id,
                       (SELECT name FROM theaters WHERE id={$theaterId} LIMIT 1) theater_name,
                       MIN(ma.allocated_start_date) allocated_start_date,
                       MAX(ma.allocated_end_date) allocated_end_date,
                       MAX(ma.min_screenings_per_day) min_screenings_per_day,
                       MAX(ma.preferred_screen_types) preferred_screen_types,
                       MAX(ma.status) allocation_status,
                       MAX(mp.id) plan_id,
                       MAX(mp.plan_code) plan_code,
                       MAX(mp.plan_name) plan_name,
                       MAX(mp.status) plan_status,
                       (SELECT GROUP_CONCAT(DISTINCT p.screen_id ORDER BY p.screen_id) FROM movie_allocation_screen_preparations p INNER JOIN screens ps ON ps.id=p.screen_id WHERE p.allocation_id=MAX(ma.id) AND p.preparation_status='ready' AND p.content_playback_checked=1 AND p.projector_checked=1 AND p.sound_checked=1 AND p.auditorium_checked=1 AND p.safety_checked=1 AND ps.status='active' AND ps.projector_status='online' AND ps.sound_system_status='online' AND ps.total_seats>0) prepared_screen_ids_csv,
                       (SELECT COUNT(*) FROM showtimes st INNER JOIN screens schedule_screen ON schedule_screen.id=st.screen_id WHERE st.movie_id=m.id AND schedule_screen.theater_id={$theaterId} AND st.status<>'CANCELLED') schedule_count,
                       (SELECT COUNT(*) FROM showtimes st INNER JOIN screens schedule_screen ON schedule_screen.id=st.screen_id WHERE st.movie_id=m.id AND schedule_screen.theater_id={$theaterId} AND st.status='OPEN' AND st.ends_at>=NOW()) active_schedule_count,
                       (SELECT MIN(st.starts_at) FROM showtimes st INNER JOIN screens schedule_screen ON schedule_screen.id=st.screen_id WHERE st.movie_id=m.id AND schedule_screen.theater_id={$theaterId} AND st.status='OPEN' AND st.starts_at>=NOW()) next_showtime_at,
                       (SELECT COUNT(DISTINCT st.screen_id) FROM showtimes st INNER JOIN screens schedule_screen ON schedule_screen.id=st.screen_id WHERE st.movie_id=m.id AND schedule_screen.theater_id={$theaterId} AND st.status='OPEN' AND st.ends_at>=NOW()) active_screen_count,
                       CASE WHEN LOWER(m.status)='ended' OR (m.expected_end_date IS NOT NULL AND m.expected_end_date<CURDATE()) THEN 0
                            WHEN MAX(CASE WHEN ma.status IN ('confirmed','deploying') AND mp.status IN ('published','in_progress','approved') AND ma.allocated_end_date>=CURDATE() AND mp.expected_end_date>=CURDATE() THEN 1 ELSE 0 END)=1 THEN 1 ELSE 0 END is_schedulable
                  FROM movies m
                  INNER JOIN movie_allocations ma ON ma.movie_id=m.id AND ma.theater_id={$theaterId}
                  INNER JOIN movie_plans mp ON mp.id=ma.plan_id
                 WHERE ma.status IN ('confirmed','deploying')
                   AND mp.status IN ('published','in_progress','approved')
                   AND mp.approval_status='approved'
                   AND mp.marketing_owner_id IS NOT NULL
                   AND ma.allocated_end_date>=CURDATE()
                   AND mp.expected_end_date>=CURDATE()
                 GROUP BY m.id
                 ORDER BY CASE WHEN LOWER(m.status) IN ('now_showing','special_showing') THEN 0 WHEN LOWER(m.status)='coming_soon' THEN 1 ELSE 2 END, m.release_date ASC, m.title ASC";
        $rows = $this->rows($sql);
        foreach ($rows as &$row) {
            foreach (array('id','allocation_id','theater_id','plan_id','min_screenings_per_day','schedule_count','active_schedule_count','active_screen_count','is_schedulable') as $numericField) $row[$numericField]=(int)$row[$numericField];
            $csv = isset($row['prepared_screen_ids_csv']) ? trim((string)$row['prepared_screen_ids_csv']) : '';
            $preparedIds = $csv !== '' ? array_values(array_unique(array_filter(array_map('intval', explode(',', $csv))))) : array();
            $row['prepared_screen_ids'] = $preparedIds;
            $row['prepared_screen_count'] = count($preparedIds);
            unset($row['prepared_screen_ids_csv']);
        }
        unset($row);
        jsonResponse(array('success' => true, 'data' => $rows, 'meta' => array('source' => 'aurora_db.movie_plans+movie_allocations', 'theater_id' => $theaterId, 'total' => count($rows), 'workflow' => 'marketing_approved_confirmed', 'plan_required' => true)));
    }

    private function saveMovie()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if ($role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền quản lý kho phim dùng chung.'), 403);
        }
        $this->ensureMovieCatalogSchema();
        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        $fieldMap = array(
            'movie_code', 'title', 'original_title', 'genre', 'age_rating', 'director', 'cast', 'writer',
            'producer', 'production_country', 'description', 'plot_details', 'original_language',
            'localization_versions', 'format', 'release_date', 'expected_end_date', 'distributor',
            'poster_url', 'banner_url', 'trailer_url', 'status'
        );
        $movie = array();
        foreach ($fieldMap as $field) {
            $movie[$field] = isset($input[$field]) ? trim((string)$input[$field]) : '';
        }

        if ($movie['title'] === '') jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập tiêu đề phim.'), 400);
        if ($movie['original_title'] === '') $movie['original_title'] = $movie['title'];
        if ($movie['genre'] === '') $movie['genre'] = 'Khác';
        if ($movie['director'] === '') $movie['director'] = 'Đang cập nhật';
        if ($movie['cast'] === '') $movie['cast'] = 'Đang cập nhật';
        if ($movie['writer'] === '') $movie['writer'] = 'Đang cập nhật';
        if ($movie['producer'] === '') $movie['producer'] = 'Aurora Pictures Việt Nam';
        if ($movie['production_country'] === '') $movie['production_country'] = 'Việt Nam';
        if ($movie['description'] === '') $movie['description'] = 'Mô tả phim đang được cập nhật.';
        if ($movie['plot_details'] === '') $movie['plot_details'] = $movie['description'];
        if ($movie['original_language'] === '') $movie['original_language'] = 'Tiếng Việt';
        if ($movie['localization_versions'] === '') $movie['localization_versions'] = 'Phụ đề Việt / Lồng tiếng Việt';
        if ($movie['distributor'] === '') $movie['distributor'] = 'Aurora Pictures Việt Nam';
        if ($movie['expected_end_date'] === '') $movie['expected_end_date'] = $movie['release_date'];
        if ($movie['status'] === '') $movie['status'] = 'coming_soon';

        $duration = isset($input['duration_minutes']) ? filter_var($input['duration_minutes'], FILTER_VALIDATE_INT) : false;
        if ($duration === false || $duration < 1 || $duration > 600) jsonResponse(array('success' => false, 'message' => 'Thời lượng phim phải từ 1 đến 600 phút.'), 400);

        $year = isset($input['production_year']) && $input['production_year'] !== '' ? filter_var($input['production_year'], FILTER_VALIDATE_INT) : null;
        if ($year === false || ($year !== null && ($year < 1888 || $year > 2100))) jsonResponse(array('success' => false, 'message' => 'Năm sản xuất không hợp lệ.'), 400);

        $movie['duration_minutes'] = $duration;
        $movie['production_year'] = $year;
        $movie['status'] = strtolower($movie['status']);

        if (!in_array($movie['status'], array('now_showing', 'coming_soon', 'special_showing', 'ended'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Trạng thái phim không hợp lệ.'), 400);
        }

        $this->beginDbTransaction();
        try {
            if ($id > 0) {
                $existing = $this->rows('SELECT id FROM movies WHERE id = ' . $id . ' FOR UPDATE');
                if (!$existing) throw new Exception('Không tìm thấy phim cần cập nhật.');
                $cols = array();
                $params = array();
                $types = '';
                foreach (array('movie_code','title','original_title','genre','duration_minutes','age_rating','director','cast','writer','producer','production_country','production_year','description','plot_details','original_language','localization_versions','format','release_date','expected_end_date','distributor','poster_url','banner_url','trailer_url','status') as $field) {
                    $cols[] = "`{$field}` = ?";
                    $params[] = isset($movie[$field]) ? $movie[$field] : null;
                    $types .= in_array($field, array('duration_minutes','production_year'), true) ? 'i' : 's';
                }
                $params[] = $id;
                $types .= 'i';
                $this->executeMovieStatement('UPDATE movies SET ' . implode(', ', $cols) . ' WHERE id = ?', $types, $params);
                $message = 'Cập nhật thông tin phim thành công.';
            } else {
                $cols = array();
                $values = array();
                $types = '';
                foreach (array('movie_code','title','original_title','genre','duration_minutes','age_rating','director','cast','writer','producer','production_country','production_year','description','plot_details','original_language','localization_versions','format','release_date','expected_end_date','distributor','poster_url','banner_url','trailer_url','status') as $field) {
                    $cols[] = "`{$field}`";
                    $values[] = isset($movie[$field]) ? $movie[$field] : null;
                    $types .= in_array($field, array('duration_minutes','production_year'), true) ? 'i' : 's';
                }
                $this->executeMovieStatement('INSERT INTO movies (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', $types, $values);
                $id = (int)$this->db->insert_id;
                $message = 'Đã lưu đầy đủ thông tin phim vào aurora_db.';
            }
            $this->commitDbTransaction();
            jsonResponse(array('success' => true, 'message' => $message, 'data' => array('id' => $id)), 200);
        } catch (Exception $e) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success' => false, 'message' => $e->getMessage()), 400);
        }
    }

    public function toggleMovieLock()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if ($role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền khóa/mở khóa phim.'), 403);
        }
        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        if ($id <= 0) {
            jsonResponse(array('success' => false, 'message' => 'Mã phim không hợp lệ.'), 400);
        }
        // Đảm bảo cột status là VARCHAR(40) để tránh trường hợp MySQL ENUM chặn giá trị 'ended'
        $colRes = $this->db->query("SHOW COLUMNS FROM movies LIKE 'status'");
        if ($colRes && ($colRow = $colRes->fetch_assoc())) {
            $colType = strtolower((string)($colRow['Type'] ?? ''));
            if (strpos($colType, 'enum') !== false) {
                $this->db->query("ALTER TABLE movies MODIFY COLUMN status VARCHAR(40) NOT NULL DEFAULT 'now_showing'");
            }
        }
        $rows = $this->rows("SELECT id, title, status FROM movies WHERE id = {$id} LIMIT 1");
        if (!$rows) {
            jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phim trong aurora_db.'), 404);
        }
        $currentStatus = strtolower(trim((string)$rows[0]['status']));
        $wantLock = isset($input['locked']) ? (bool)$input['locked'] : ($currentStatus !== 'ended' && $currentStatus !== 'locked');
        $nextStatus = $wantLock ? 'ended' : 'now_showing';
        $nextEsc = $this->db->real_escape_string($nextStatus);
        if (!$this->db->query("UPDATE movies SET status = '{$nextEsc}', updated_at = NOW() WHERE id = {$id} LIMIT 1")) {
            jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật trạng thái khóa phim: ' . $this->db->error), 500);
        }
        $verify = $this->rows("SELECT status FROM movies WHERE id = {$id} LIMIT 1");
        $actualStatus = $verify ? strtolower(trim((string)$verify[0]['status'])) : '';
        if ($actualStatus !== $nextStatus) {
            jsonResponse(array('success' => false, 'message' => "CSDL không lưu được trạng thái '{$nextStatus}' (hiện tại: '{$actualStatus}')."), 500);
        }
        jsonResponse(array(
            'success' => true,
            'message' => $wantLock ? 'Đã khóa phim — phim đã được ẩn khỏi trang khách hàng.' : 'Đã mở khóa phim — phim đã hiển thị lại trên trang khách hàng.',
            'data' => array('id' => $id, 'status' => $actualStatus)
        ), 200);
    }

    /**
     * A TMS schedule is the source of truth for a cinema manager.  The link
     * table lets us publish that schedule to the customer-facing showtimes
     * table without assuming that IDs in the two screen tables are identical.
     */
    private function saveSchedule()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng hoặc Quản lý rạp mới có quyền lập suất chiếu.'), 403);
        $input = requestJson();
        $selectedTheaterId = $role === 'super_admin'
            ? (isset($input['theater_id']) ? (int)$input['theater_id'] : 0)
            : $this->getCurrentTheaterId();
        if ($selectedTheaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp trước khi lưu lịch chiếu.'), 422);
        if (!(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$selectedTheaterId}")) {
            jsonResponse(array('success' => false, 'message' => 'Cụm rạp được chọn không tồn tại trong aurora_db.'), 422);
        }
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        $wasUpdate = $id > 0;
        $legacyScreenIds = isset($input['screen_ids']) && is_array($input['screen_ids']) ? array_values(array_unique(array_filter(array_map('intval', $input['screen_ids'])))) : array();
        $movieId = isset($input['movie_id']) ? (int)$input['movie_id'] : 0;
        $showDate = isset($input['show_date']) ? trim((string)$input['show_date']) : '';
        $status = isset($input['status']) ? strtolower(trim((string)$input['status'])) : 'scheduled';
        $ticketTypeIds = isset($input['ticket_type_ids']) && is_array($input['ticket_type_ids']) ? $input['ticket_type_ids'] : array();
        $ticketTypeIds = array_values(array_unique(array_filter(array_map('intval', $ticketTypeIds))));
        $note = isset($input['operational_note']) ? trim((string)$input['operational_note']) : '';
        $rawSlots = isset($input['time_slots']) && is_array($input['time_slots']) ? $input['time_slots'] : array(array('start_time' => isset($input['start_time']) ? $input['start_time'] : ''));
        if ($id > 0) $rawSlots = array_slice($rawSlots, 0, 1);
        $screenIds = array();
        foreach ($rawSlots as $slotInput) {
            $slotScreenId = is_array($slotInput) && isset($slotInput['screen_id']) ? (int)$slotInput['screen_id'] : (count($legacyScreenIds) === 1 ? (int)$legacyScreenIds[0] : 0);
            if ($slotScreenId > 0) $screenIds[] = $slotScreenId;
        }
        $screenIds = array_values(array_unique($screenIds));
        if (empty($screenIds) || !$movieId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $showDate) || !$rawSlots || !in_array($status, array('scheduled', 'running', 'finished', 'cancelled'), true)) jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập đủ phim, phòng, ngày và giờ chiếu hợp lệ.'), 400);
        $showDateParts = explode('-', $showDate);
        if (count($showDateParts) !== 3 || !checkdate((int)$showDateParts[1], (int)$showDateParts[2], (int)$showDateParts[0])) jsonResponse(array('success'=>false,'message'=>'Ngày chiếu không hợp lệ. Vui lòng chọn theo thứ tự ngày / tháng / năm.'),422);
        if (!$wasUpdate && $status !== 'scheduled') jsonResponse(array('success' => false, 'message' => 'Suất chiếu mới chỉ được tạo ở trạng thái Mở bán theo lịch (OPEN).'), 422);
        if (empty($ticketTypeIds)) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn ít nhất một loại vé áp dụng cho suất chiếu.'), 400);
        $this->ensureTicketPricingSchema();
        if ($id > 0 && count($rawSlots) !== 1) jsonResponse(array('success' => false, 'message' => 'Một lần chỉnh sửa chỉ áp dụng cho một suất chiếu.'), 400);
        $screenSql = implode(',', $screenIds);
        $dateEsc = $this->db->real_escape_string($showDate);
        $screens = $this->rows('SELECT id, name, total_seats, theater_id FROM screens WHERE id IN ('.$screenSql.') AND theater_id='.$selectedTheaterId);
        $movie = $this->rows('SELECT id, duration_minutes, status, release_date, expected_end_date FROM movies WHERE id=' . $movieId);
        if (count($screens) !== count($screenIds) || !$movie) jsonResponse(array('success' => false, 'message' => 'Phim hoặc một trong các phòng chiếu không tồn tại hoặc không thuộc phạm vi rạp của bạn.'), 400);
        $movieStatus = strtolower(trim((string)$movie[0]['status']));
        $movieReleaseDate = trim((string)$movie[0]['release_date']);
        $movieEndDate = trim((string)$movie[0]['expected_end_date']);
        if ($movieStatus === 'ended') jsonResponse(array('success'=>false,'message'=>'Phim đã kết thúc phát hành nên không thể tạo suất chiếu mới.'),422);
        if ($movieReleaseDate !== '' && $showDate < $movieReleaseDate) jsonResponse(array('success'=>false,'message'=>'Ngày chiếu không được trước ngày khởi chiếu của phim trong aurora_db.'),422);
        if ($movieEndDate !== '' && $showDate > $movieEndDate) jsonResponse(array('success'=>false,'message'=>'Ngày chiếu vượt quá ngày kết thúc phát hành của phim trong aurora_db.'),422);
        $this->ensurePlanningSchema();
        $preparedAllowedIds = array();
        if (!$wasUpdate) {
            $this->ensureMovieAllocationTasksSchema();
            $approvedAllocation = $this->rows("SELECT ma.id,mp.plan_code FROM movie_allocations ma INNER JOIN movie_plans mp ON mp.id=ma.plan_id
                WHERE ma.movie_id={$movieId} AND ma.theater_id={$selectedTheaterId}
                  AND ma.status IN ('confirmed','deploying') AND mp.status IN ('published','in_progress','approved')
                  AND mp.approval_status='approved' AND mp.marketing_owner_id IS NOT NULL
                  AND '{$dateEsc}' BETWEEN ma.allocated_start_date AND ma.allocated_end_date
                  AND '{$dateEsc}' BETWEEN mp.expected_start_date AND mp.expected_end_date
                ORDER BY ma.id DESC LIMIT 1");
            if (!$approvedAllocation) {
                jsonResponse(array('success'=>false,'message'=>'Phim chưa có kế hoạch đã được Quản lý tổng duyệt, phân bổ và Quản lý rạp xác nhận cho ngày chiếu này.'),409);
            }
            $allocIdForCheck = (int)$approvedAllocation[0]['id'];
            $prepRows = $this->rows("SELECT p.screen_id FROM movie_allocation_screen_preparations p INNER JOIN screens s ON s.id=p.screen_id WHERE p.allocation_id={$allocIdForCheck} AND p.preparation_status='ready' AND p.content_playback_checked=1 AND p.projector_checked=1 AND p.sound_checked=1 AND p.auditorium_checked=1 AND p.safety_checked=1 AND s.status='active' AND s.projector_status='online' AND s.sound_system_status='online' AND s.total_seats>0");
            foreach ($prepRows as $pr) $preparedAllowedIds[(int)$pr['screen_id']] = true;
            if (!$preparedAllowedIds) {
                jsonResponse(array('success'=>false,'message'=>'Vui lòng hoàn tất bước Kiểm tra phòng chiếu trong mục Triển khai phim tại rạp trước khi tạo lịch chiếu cho phim này.'),409);
            }
        }
        $autoSchedule = isset($input['auto_schedule']) && is_array($input['auto_schedule']) ? $input['auto_schedule'] : array();
        if ($autoSchedule) {
            if ($wasUpdate) jsonResponse(array('success'=>false,'message'=>'Lịch tự động chỉ áp dụng khi tạo suất chiếu mới.'),422);
            $autoAllocationId = isset($autoSchedule['allocation_id']) ? (int)$autoSchedule['allocation_id'] : 0;
            $autoExpectedCount = isset($autoSchedule['expected_count']) ? (int)$autoSchedule['expected_count'] : 0;
            $autoExpectedNewCount = isset($autoSchedule['expected_new_count']) ? (int)$autoSchedule['expected_new_count'] : 0;
            $autoAllocation = $autoAllocationId > 0 ? $this->row("SELECT ma.min_screenings_per_day FROM movie_allocations ma INNER JOIN movie_plans mp ON mp.id=ma.plan_id WHERE ma.id={$autoAllocationId} AND ma.movie_id={$movieId} AND ma.theater_id={$selectedTheaterId} AND ma.status IN ('confirmed','deploying') AND mp.status IN ('published','in_progress') AND mp.approval_status='approved' AND mp.marketing_owner_id IS NOT NULL AND '{$dateEsc}' BETWEEN ma.allocated_start_date AND ma.allocated_end_date LIMIT 1") : null;
            if (!$autoAllocation) jsonResponse(array('success'=>false,'message'=>'Phân bổ dùng để xếp lịch không còn hiệu lực cho phim, rạp hoặc ngày đã chọn. Hãy thực hiện lại xếp lịch tự động.'),409);
            $existingAutoShowtimes = (int)$this->scalar("SELECT COUNT(*) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.movie_id={$movieId} AND sc.theater_id={$selectedTheaterId} AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED'");
            $minimumAutoCount = max(1, (int)$autoAllocation['min_screenings_per_day']);
            if ($autoExpectedCount < $minimumAutoCount || $autoExpectedCount > 120 || $autoExpectedNewCount !== count($rawSlots) || $existingAutoShowtimes + count($rawSlots) !== $autoExpectedCount) jsonResponse(array('success'=>false,'message'=>'Tổng số suất sau khi tạo phải ít nhất '.$minimumAutoCount.' suất/ngày theo kế hoạch và khớp với số lượng đã xác nhận. Hãy thực hiện lại xếp lịch tự động.'),422);
        }
        $duration = (int)$movie[0]['duration_minutes'];
        $scheduleRules = $this->getScheduleAutomationRules();
        // Non-negotiable turnaround time for cleaning, safety and room reset.
        $turnaroundMinutes = (int)$scheduleRules['same_screen_gap_minutes'];
        if ($duration < 1 || $duration > 600) jsonResponse(array('success'=>false, 'message'=>'Thời lượng phim trong Aurora DB không hợp lệ.'), 400);
        $screenMap = array(); foreach ($screens as $screenRow) $screenMap[(int)$screenRow['id']] = $screenRow;
        $slots = array(); $seenSlots = array(); $ticketTypeSql = implode(',', $ticketTypeIds);
        $isHoliday = (int)$this->scalar("SELECT COUNT(*) FROM tms_holiday_dates WHERE holiday_date='{$dateEsc}' AND is_active=1") > 0;
        $dayType = $isHoliday ? 'holiday' : ((int)date('N', strtotime($showDate)) >= 6 ? 'weekend' : 'weekday');
        foreach ($rawSlots as $rawSlot) {
            $slotScreenId = is_array($rawSlot) && isset($rawSlot['screen_id']) ? (int)$rawSlot['screen_id'] : (count($legacyScreenIds) === 1 ? (int)$legacyScreenIds[0] : 0);
            if ($slotScreenId < 1 || !isset($screenMap[$slotScreenId])) jsonResponse(array('success'=>false,'message'=>'Mỗi khung giờ phải chọn một phòng chiếu hợp lệ.'),400);
            if (!$wasUpdate && !empty($preparedAllowedIds) && !isset($preparedAllowedIds[$slotScreenId])) jsonResponse(array('success'=>false,'message'=>'Phòng chiếu '.$screenMap[$slotScreenId]['name'].' chưa được kiểm tra đạt chuẩn cho phim này trong mục Triển khai phim tại rạp.'),422);
            $rawStart = trim((string)(is_array($rawSlot) && isset($rawSlot['start_time']) ? $rawSlot['start_time'] : ''));
            if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $rawStart)) jsonResponse(array('success'=>false,'message'=>'Giờ bắt đầu phải đúng định dạng HH:mm hoặc HH:mm:ss.'),400);
            // All following SQL statements append seconds themselves. Keeping
            // an incoming HH:mm:ss value would produce HH:mm:ss:00, which
            // MySQL treats as an invalid/past datetime.
            $start = substr($rawStart, 0, 5);
            $slotKey = $slotScreenId.'|'.$start;
            if (isset($seenSlots[$slotKey])) jsonResponse(array('success'=>false,'message'=>'Cùng một phòng không thể có hai suất bắt đầu trùng giờ.'),400);
            $startTimestamp = strtotime('2000-01-01 '.substr($start, 0, 5).':00'); if ($startTimestamp === false) jsonResponse(array('success'=>false,'message'=>'Giờ bắt đầu không hợp lệ.'),400);
            $endTimestamp = $startTimestamp + ($duration * 60);
            if (date('Y-m-d', $endTimestamp) !== date('Y-m-d', $startTimestamp)) jsonResponse(array('success'=>false,'message'=>'Khung giờ không được vượt qua 24:00.'),400);
            $end = date('H:i', $endTimestamp); $seenSlots[$slotKey] = true;
            $timeSlot = (int)substr($start, 0, 2) < 12 ? 'morning' : ((int)substr($start, 0, 2) < 18 ? 'standard' : 'evening');
            $types = $this->rows("SELECT t.id, p.price FROM ticket_types t INNER JOIN tms_ticket_price_matrix p ON p.ticket_type_id=t.id AND p.day_type='{$dayType}' AND p.time_slot='{$timeSlot}' AND p.is_active=1 WHERE t.id IN ({$ticketTypeSql}) AND t.status='active'");
            if (count($types) !== count($ticketTypeIds)) jsonResponse(array('success'=>false,'message'=>'Một hoặc nhiều loại vé không áp dụng cho khung giờ '.$start.'.'),400);
            $values=array(); foreach ($types as $type) $values[]=(float)$type['price'];
            $slots[] = array('screen_id'=>$slotScreenId, 'start'=>$start, 'end'=>$end, 'price'=>min($values), 'types'=>$types);
        }
        usort($slots, array('AdminController', 'compareScheduleSlots'));
        $sameDayLeadMinutes = (int)$scheduleRules['same_day_lead_minutes'];
        $isSameDayCreate = !$wasUpdate && (int)$this->scalar("SELECT '{$dateEsc}' = CURDATE()") === 1;
        foreach ($slots as $statusSlot) {
            $statusStartEsc = $this->db->real_escape_string($showDate.' '.$statusSlot['start'].':00');
            $statusEndEsc = $this->db->real_escape_string($showDate.' '.$statusSlot['end'].':00');
            if ($status === 'scheduled' && $isSameDayCreate && !(int)$this->scalar("SELECT '{$statusStartEsc}' >= DATE_ADD(NOW(),INTERVAL {$sameDayLeadMinutes} MINUTE)")) jsonResponse(array('success'=>false,'message'=>'Suất chiếu mới trong ngày phải bắt đầu cách giờ thực tế của aurora_db ít nhất 2 tiếng.'),422);
            if ($status === 'scheduled' && !$isSameDayCreate && !(int)$this->scalar("SELECT '{$statusStartEsc}' > NOW()")) jsonResponse(array('success'=>false,'message'=>'Chỉ suất chưa bắt đầu mới có thể ở trạng thái Sắp chiếu · Mở bán.'),422);
            if ($status === 'running' && !(int)$this->scalar("SELECT NOW() BETWEEN '{$statusStartEsc}' AND '{$statusEndEsc}'")) jsonResponse(array('success'=>false,'message'=>'Trạng thái Đang chiếu được hệ thống xác định tự động theo khung giờ, không thể đặt thủ công.'),422);
            if ($status === 'finished' && !(int)$this->scalar("SELECT '{$statusEndEsc}' < NOW()")) jsonResponse(array('success'=>false,'message'=>'Trạng thái Đã kết thúc được hệ thống xác định tự động sau giờ kết thúc.'),422);
        }
        for ($i=0; $i<count($slots); $i++) for ($j=$i+1; $j<count($slots); $j++) {
            if ($slots[$i]['screen_id'] !== $slots[$j]['screen_id']) continue;
            $leftEnd = strtotime('2000-01-01 '.$slots[$i]['end']) + ($turnaroundMinutes * 60);
            $rightStart = strtotime('2000-01-01 '.$slots[$j]['start']);
            if ($rightStart < $leftEnd) jsonResponse(array('success'=>false,'message'=>'Các suất của phòng '.$screenMap[$slots[$i]['screen_id']]['name'].' phải cách nhau tối thiểu '.$turnaroundMinutes.' phút để dọn dẹp và chuẩn bị phòng.'),400);
        }
        foreach ($slots as $slot) { $candidateId=(int)$slot['screen_id']; $startAt=$dateEsc.' '.$slot['start'].':00'; $endAt=$dateEsc.' '.$slot['end'].':00'; $conflicts=$this->rows("SELECT starts_at,ends_at FROM showtimes WHERE screen_id={$candidateId} AND status <> 'CANCELLED' AND id <> {$id} AND starts_at < DATE_ADD('{$endAt}', INTERVAL {$turnaroundMinutes} MINUTE) AND ends_at > DATE_SUB('{$startAt}', INTERVAL {$turnaroundMinutes} MINUTE) LIMIT 1"); if ($conflicts) jsonResponse(array('success'=>false,'message'=>'Phòng '.$screenMap[$candidateId]['name'].' cần tối thiểu '.$turnaroundMinutes.' phút dọn dẹp giữa các suất chiếu. Hãy chọn khung giờ khác.'),409); }
        $this->db->query("CREATE TABLE IF NOT EXISTS schedule_operation_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, showtime_id BIGINT UNSIGNED NOT NULL,
            action_name VARCHAR(40) NOT NULL, performed_by VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL,
            KEY idx_schedule_operation_showtime (showtime_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_schedule_details (
            showtime_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            ticket_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            operational_note VARCHAR(500) NOT NULL DEFAULT '',
            updated_by VARCHAR(120) NOT NULL,
            updated_at DATETIME NOT NULL,
            CONSTRAINT fk_tms_schedule_details_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_showtime_ticket_types (
            showtime_id BIGINT UNSIGNED NOT NULL,
            ticket_type_id BIGINT UNSIGNED NOT NULL,
            price DECIMAL(12,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (showtime_id, ticket_type_id),
            KEY idx_showtime_ticket_type (ticket_type_id),
            CONSTRAINT fk_tms_showtime_ticket_types_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $this->beginDbTransaction();
        try {
            $created = array();
            $canonicalStatus = $status === 'cancelled' ? 'CANCELLED' : ($status === 'finished' ? 'CLOSED' : 'OPEN');
            if ($id > 0) {
                $slot=$slots[0]; $screen = $screenMap[(int)$slot['screen_id']];
                $old = $this->rows('SELECT st.id FROM showtimes st INNER JOIN screens old_sc ON old_sc.id=st.screen_id WHERE st.id=' . $id . ' AND old_sc.theater_id=' . $selectedTheaterId . ' FOR UPDATE');
                if (!$old) throw new Exception('Không tìm thấy suất chiếu cần cập nhật.');
                $startsAt=$showDate.' '.$slot['start'].':00'; $endsAt=$showDate.' '.$slot['end'].':00';
                $this->executeMovieStatement('UPDATE showtimes SET screen_id=?, movie_id=?, starts_at=?, ends_at=?, ticket_price=?, status=? WHERE id=?', 'iissdsi', array((int)$screen['id'], $movieId, $startsAt, $endsAt, (float)$slot['price'], $canonicalStatus, $id)); $created[]=array('id'=>$id,'slot'=>$slot);
            } else {
                foreach ($slots as $slot) { $screen=$screenMap[(int)$slot['screen_id']]; $startsAt=$showDate.' '.$slot['start'].':00'; $endsAt=$showDate.' '.$slot['end'].':00'; $this->executeMovieStatement('INSERT INTO showtimes (screen_id, movie_id, starts_at, ends_at, ticket_price, status) VALUES (?, ?, ?, ?, ?, ?)', 'iissds', array((int)$screen['id'], $movieId, $startsAt, $endsAt, (float)$slot['price'], $canonicalStatus)); $created[]=array('id'=>(int)$this->db->insert_id,'slot'=>$slot); }
                $id = $created[0]['id'];
            }
            $noteEsc = $this->db->real_escape_string(substr($note, 0, 500));
            $actorForDetail = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý rạp';
            $actorForDetailEsc = $this->db->real_escape_string($actorForDetail);
            foreach ($created as $item) { $createdId=(int)$item['id']; $price=(float)$item['slot']['price']; $this->db->query("INSERT INTO tms_schedule_details (showtime_id, ticket_price, operational_note, updated_by, updated_at) VALUES ({$createdId}, {$price}, '{$noteEsc}', '{$actorForDetailEsc}', NOW()) ON DUPLICATE KEY UPDATE ticket_price={$price}, operational_note='{$noteEsc}', updated_by='{$actorForDetailEsc}', updated_at=NOW()");
                $this->db->query("DELETE FROM tms_showtime_ticket_types WHERE showtime_id={$createdId}");
                foreach ($item['slot']['types'] as $ticketType) $this->db->query("INSERT INTO tms_showtime_ticket_types (showtime_id, ticket_type_id, price) VALUES ({$createdId}, ".(int)$ticketType['id'].", ".(float)$ticketType['price'].")");
            }
            $this->commitDbTransaction();
        } catch (Exception $e) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success' => false, 'message' => $e->getMessage()), 400);
        }
        // A saved showtime is an operational action. Re-evaluate every related
        // allocation immediately so its deployment checklist reflects Aurora DB.
        $allocations = $this->rows('SELECT ma.*, m.poster_url, m.trailer_url FROM movie_allocations ma LEFT JOIN movies m ON m.id=ma.movie_id WHERE ma.movie_id=' . $movieId . ' AND ma.theater_id=' . $selectedTheaterId);
        foreach ($allocations as $allocation) $this->syncMovieAllocationTasks($allocation, $allocation);
        $actor = !empty($_SESSION['tms_user']['full_name']) ? $this->db->real_escape_string($_SESSION['tms_user']['full_name']) : 'Quản lý rạp';
        $createdIds=array(); foreach($created as $item) { $createdId=(int)$item['id']; $createdIds[]=$createdId; $this->db->query("INSERT INTO schedule_operation_logs (showtime_id, action_name, performed_by, created_at) VALUES ({$createdId}, '".($wasUpdate ? 'updated' : 'created')."', '{$actor}', NOW())"); }
        $successMessage = $autoSchedule
            ? 'Đã tự động xếp và lưu '.count($createdIds).' suất chiếu vào aurora_db. Lịch customer sử dụng trực tiếp các suất này.'
            : (count($createdIds) > 1 ? 'Đã tạo '.count($createdIds).' suất chiếu, mỗi khung giờ đúng phòng đã chọn trong aurora_db.' : 'Đã lưu suất chiếu vào aurora_db.');
        jsonResponse(array('success' => true, 'message' => $successMessage, 'data' => array('id' => $id, 'ids' => $createdIds, 'show_date' => $showDate, 'display_date' => date('d/m/Y', strtotime($showDate)), 'persisted' => true)), $wasUpdate ? 200 : 201);
    }

    /**
     * Calculate automatic showtime suggestions without writing them. The
     * operator reviews the returned slots in the editor and saveSchedule()
     * remains the only endpoint that commits showtimes to aurora_db.
     */
    public function scheduleAuto()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin','cinema_admin'), true)) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng hoặc Quản lý rạp được xếp lịch chiếu.'),403);
        $input = requestJson();
        $theaterId = $role === 'super_admin' ? (isset($input['theater_id']) ? (int)$input['theater_id'] : 0) : $this->getCurrentTheaterId();
        $movieId = isset($input['movie_id']) ? (int)$input['movie_id'] : 0;
        $allocationId = isset($input['allocation_id']) ? (int)$input['allocation_id'] : 0;
        $showDate = isset($input['show_date']) ? trim((string)$input['show_date']) : '';
        $ticketTypeIds = isset($input['ticket_type_ids']) && is_array($input['ticket_type_ids']) ? array_values(array_unique(array_filter(array_map('intval',$input['ticket_type_ids'])))) : array();
        $previewOnly = !empty($input['preview_only']);
        $additionalCount = isset($input['additional_count']) ? (int)$input['additional_count'] : 0;
        if ($theaterId < 1 || $movieId < 1 || !$ticketTypeIds || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$showDate)) jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn rạp, phim, ngày chiếu và ít nhất một loại vé.'),422);
        $dateParts = explode('-',$showDate);
        if (!checkdate((int)$dateParts[1],(int)$dateParts[2],(int)$dateParts[0])) jsonResponse(array('success'=>false,'message'=>'Ngày chiếu không hợp lệ.'),422);
        $dateEsc = $this->db->real_escape_string($showDate);
        if ($showDate < (string)$this->scalar('SELECT CURDATE()')) jsonResponse(array('success'=>false,'message'=>'Không thể tự xếp lịch vào ngày đã qua.'),422);
        $this->ensurePlanningSchema();
        $allocationWhere = $allocationId > 0 ? ' AND ma.id='.$allocationId : '';
        $allocationRows = $this->rows("SELECT ma.id allocation_id,ma.plan_id,ma.min_screenings_per_day,ma.preferred_screen_types,mp.plan_code,mp.plan_name,m.duration_minutes
            FROM movie_allocations ma INNER JOIN movie_plans mp ON mp.id=ma.plan_id INNER JOIN movies m ON m.id=ma.movie_id
            WHERE ma.movie_id={$movieId} AND ma.theater_id={$theaterId}{$allocationWhere}
              AND ma.status IN ('confirmed','deploying') AND mp.status IN ('published','in_progress')
              AND mp.approval_status='approved' AND mp.marketing_owner_id IS NOT NULL
              AND '{$dateEsc}' BETWEEN ma.allocated_start_date AND ma.allocated_end_date
            ORDER BY ma.id DESC LIMIT 1");
        if (!$allocationRows) jsonResponse(array('success'=>false,'message'=>'Phim chưa có phân bổ đang hiệu lực cho rạp và ngày đã chọn.'),409);
        $allocation = $allocationRows[0];
        $minimumCount = (int)$allocation['min_screenings_per_day'];
        $duration = (int)$allocation['duration_minutes'];
        if ($minimumCount < 1 || $minimumCount > 120) jsonResponse(array('success'=>false,'message'=>'Chỉ tiêu suất/ngày của phân bổ phải nằm trong khoảng 1 đến 120.'),422);
        $existingCount = (int)$this->scalar("SELECT COUNT(*) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.movie_id={$movieId} AND sc.theater_id={$theaterId} AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED'");
        $minimumAdditionalCount = max(1, $minimumCount - $existingCount);
        $maximumAdditionalCount = max(0, 120 - $existingCount);
        if ($maximumAdditionalCount < 1) jsonResponse(array('success'=>false,'message'=>'Ngày này đã đạt giới hạn 120 suất cho phim, không thể xếp thêm.'),409);
        if ($previewOnly) {
            jsonResponse(array('success'=>true,'data'=>array(
                'allocation_id'=>(int)$allocation['allocation_id'],
                'plan_code'=>$allocation['plan_code'],
                'plan_name'=>$allocation['plan_name'],
                'minimum_count'=>$minimumCount,
                'existing_count'=>$existingCount,
                'minimum_additional_count'=>$minimumAdditionalCount,
                'maximum_additional_count'=>$maximumAdditionalCount
            )));
        }
        if ($additionalCount < $minimumAdditionalCount) jsonResponse(array('success'=>false,'message'=>'Cần thêm tối thiểu '.$minimumAdditionalCount.' suất để đáp ứng chỉ tiêu '.$minimumCount.' suất/ngày của kế hoạch '.$allocation['plan_code'].'.'),422);
        if ($additionalCount > $maximumAdditionalCount) jsonResponse(array('success'=>false,'message'=>'Ngày này đã có '.$existingCount.' suất; chỉ có thể thêm tối đa '.$maximumAdditionalCount.' suất để không vượt 120 suất/ngày.'),422);
        $missingCount = $additionalCount;
        $targetCount = $existingCount + $additionalCount;
        if ($duration < 1 || $duration > 600) jsonResponse(array('success'=>false,'message'=>'Thời lượng phim trong aurora_db không hợp lệ.'),422);
        $this->ensureMovieAllocationTasksSchema();
        $allocIdAuto = (int)$allocation['allocation_id'];
        $screens = $this->rows("SELECT s.id,s.name,s.screen_type FROM movie_allocation_screen_preparations p INNER JOIN screens s ON s.id=p.screen_id WHERE p.allocation_id={$allocIdAuto} AND s.theater_id={$theaterId} AND p.preparation_status='ready' AND p.content_playback_checked=1 AND p.projector_checked=1 AND p.sound_checked=1 AND p.auditorium_checked=1 AND p.safety_checked=1 AND s.status='active' AND s.projector_status='online' AND s.sound_system_status='online' AND s.total_seats>0 ORDER BY s.id");
        if (!$screens) jsonResponse(array('success'=>false,'message'=>'Phim chưa có phòng chiếu nào hoàn tất bước Kiểm tra phòng trong mục Triển khai phim tại rạp. Vui lòng kiểm tra phòng trước khi tự động xếp lịch.'),409);
        $screenIds = array();
        $screenRanks = array();
        $preferredTypes = strtolower((string)$allocation['preferred_screen_types']);
        foreach ($screens as $screen) {
            $screenId = (int)$screen['id'];
            $screenIds[] = $screenId;
            $screenType = strtolower(trim((string)$screen['screen_type']));
            $rank = $screenType !== '' ? strpos($preferredTypes,$screenType) : false;
            $screenRanks[$screenId] = $rank === false ? 10000 : (int)$rank;
        }
        $this->ensureTicketPricingSchema();
        $ticketTypeSql = implode(',',$ticketTypeIds);
        $isHoliday = (int)$this->scalar("SELECT COUNT(*) FROM tms_holiday_dates WHERE holiday_date='{$dateEsc}' AND is_active=1") > 0;
        $dayType = $isHoliday ? 'holiday' : ((int)date('N',strtotime($showDate)) >= 6 ? 'weekend' : 'weekday');
        $priceRows = $this->rows("SELECT t.id ticket_type_id,p.time_slot,p.price FROM ticket_types t INNER JOIN tms_ticket_price_matrix p ON p.ticket_type_id=t.id WHERE t.id IN ({$ticketTypeSql}) AND t.status='active' AND p.day_type='{$dayType}' AND p.is_active=1");
        $pricesByTimeSlot = array();
        foreach ($priceRows as $priceRow) $pricesByTimeSlot[$priceRow['time_slot']][(int)$priceRow['ticket_type_id']] = (float)$priceRow['price'];
        $occupiedRows = $this->rows("SELECT screen_id,starts_at,ends_at FROM showtimes WHERE screen_id IN (".implode(',',$screenIds).") AND status<>'CANCELLED' AND DATE(starts_at)='{$dateEsc}' ORDER BY starts_at");
        $occupiedByScreen = array();
        foreach ($screens as $screen) $occupiedByScreen[(int)$screen['id']] = array();
        foreach ($occupiedRows as $occupiedRow) {
            $screenId = (int)$occupiedRow['screen_id'];
            $start = substr($occupiedRow['starts_at'],11,5);
            $end = substr($occupiedRow['ends_at'],11,5);
            $occupiedByScreen[$screenId][] = array('start'=>((int)substr($start,0,2))*60+(int)substr($start,3,2),'end'=>((int)substr($end,0,2))*60+(int)substr($end,3,2));
        }
        $rules = $this->getScheduleAutomationRules();
        $operatingStart = ((int)substr($rules['operating_start_time'],0,2))*60+(int)substr($rules['operating_start_time'],3,2);
        $turnaround = (int)$rules['same_screen_gap_minutes'];
        $stagger = (int)$rules['cross_screen_stagger_minutes'];
        $sameDayLeadMinutes = (int)$rules['same_day_lead_minutes'];
        // Let Aurora DB decide whether the selected date is today. Comparing
        // PHP strings here was vulnerable to timezone/format drift and could
        // generate an already-expired schedule before the final save check.
        $isToday = (int)$this->scalar("SELECT '{$dateEsc}' = CURDATE()");
        $minimumStartMinute = $operatingStart;
        if ($isToday === 1) {
            $leadMinute = (int)$this->scalar("SELECT TIMESTAMPDIFF(MINUTE,CONCAT(CURDATE(),' 00:00:00'),DATE_ADD(NOW(),INTERVAL {$sameDayLeadMinutes} MINUTE))");
            $roundedMinute = (int)(ceil($leadMinute/5)*5);
            if ($roundedMinute > $minimumStartMinute) $minimumStartMinute = $roundedMinute;
        }
        if ($minimumStartMinute + $duration > 1440) jsonResponse(array('success'=>false,'message'=>'Hôm nay không còn khung giờ đủ điều kiện bắt đầu sau giờ thực tế 2 tiếng và kết thúc trước 24:00. Vui lòng chọn ngày khác.'),409);
        $operatingStart = $minimumStartMinute;
        $slots = array();
        $batchStart = null;
        $usedScreens = array();
        $lastEndMinuteByScreen = array();
        for ($slotIndex=0; $slotIndex<$missingCount; $slotIndex++) {
            $best = null;
            foreach ($screens as $screen) {
                $screenId = (int)$screen['id'];
                $targetMinute = $operatingStart;
                if ($slots) {
                    if (isset($usedScreens[$screenId])) {
                        if (isset($lastEndMinuteByScreen[$screenId]) && ((int)$lastEndMinuteByScreen[$screenId] + $turnaround) > $targetMinute) {
                            $targetMinute = (int)$lastEndMinuteByScreen[$screenId] + $turnaround;
                        }
                    } else {
                        $targetMinute = (int)$batchStart + (count($usedScreens)*$stagger);
                    }
                }
                for ($minute=$targetMinute; $minute+$duration<1440; $minute+=5) {
                    $endMinute = $minute+$duration;
                    $hour = (int)floor($minute/60);
                    $timeSlot = $hour<12 ? 'morning' : ($hour<18 ? 'standard' : 'evening');
                    $validTicketTypes = isset($pricesByTimeSlot[$timeSlot]) ? $pricesByTimeSlot[$timeSlot] : array();
                    $slotPrice = null;
                    $allTicketsAvailable = true;
                    foreach ($ticketTypeIds as $ticketTypeId) {
                        if (!isset($validTicketTypes[$ticketTypeId])) { $allTicketsAvailable=false; break; }
                        if ($slotPrice===null || $validTicketTypes[$ticketTypeId]<$slotPrice) $slotPrice=$validTicketTypes[$ticketTypeId];
                    }
                    if (!$allTicketsAvailable) continue;
                    $free = true;
                    foreach ($occupiedByScreen[$screenId] as $busy) {
                        if ($minute<(int)$busy['end']+$turnaround && $endMinute>(int)$busy['start']-$turnaround) { $free=false; break; }
                    }
                    if (!$free) continue;
                    $candidate = array('screen_id'=>$screenId,'screen_name'=>$screen['name'],'start_minute'=>$minute,'end_minute'=>$endMinute,'price'=>(float)$slotPrice,'rank'=>$screenRanks[$screenId]);
                    if ($best===null || $candidate['start_minute']<$best['start_minute'] || ($candidate['start_minute']===$best['start_minute'] && ($candidate['rank']<$best['rank'] || ($candidate['rank']===$best['rank'] && $candidate['screen_id']<$best['screen_id'])))) $best=$candidate;
                    break;
                }
            }
            if ($best===null) jsonResponse(array('success'=>false,'message'=>'Chỉ xếp được '.count($slots).'/'.$missingCount.' suất còn thiếu theo phòng trống, giờ vận hành và loại vé đã chọn. Hãy đổi ngày, phòng hoặc loại vé.'),409);
            if ($batchStart===null) $batchStart=(int)$best['start_minute'];
            $bestScreenId = (int)$best['screen_id'];
            $bestEndMinute = (int)$best['end_minute'];
            $usedScreens[$bestScreenId]=true;
            if (!isset($lastEndMinuteByScreen[$bestScreenId]) || $bestEndMinute > $lastEndMinuteByScreen[$bestScreenId]) {
                $lastEndMinuteByScreen[$bestScreenId] = $bestEndMinute;
            }
            $occupiedByScreen[$bestScreenId][]=array('start'=>(int)$best['start_minute'],'end'=>$bestEndMinute);
            $slots[]=array('screen_id'=>$bestScreenId,'screen_name'=>$best['screen_name'],'start_time'=>sprintf('%02d:%02d',(int)floor($best['start_minute']/60),$best['start_minute']%60),'end_time'=>sprintf('%02d:%02d',(int)floor($bestEndMinute/60),$bestEndMinute%60),'price'=>(float)$best['price']);
        }
        jsonResponse(array('success'=>true,'message'=>'Đã xếp '.$additionalCount.' suất vào bản xem trước. Chưa có dữ liệu nào được ghi vào aurora_db.','data'=>array('allocation_id'=>(int)$allocation['allocation_id'],'plan_code'=>$allocation['plan_code'],'plan_name'=>$allocation['plan_name'],'minimum_count'=>$minimumCount,'additional_count'=>$additionalCount,'target_count'=>$targetCount,'existing_count'=>$existingCount,'required_count'=>$missingCount,'duration_minutes'=>$duration,'turnaround_minutes'=>$turnaround,'same_day_lead_minutes'=>$sameDayLeadMinutes,'minimum_start_time'=>sprintf('%02d:%02d',(int)floor($minimumStartMinute/60),$minimumStartMinute%60),'slots'=>$slots)));
    }

    public function scheduleAvailability()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) jsonResponse(array('success'=>false, 'message'=>'Chỉ Quản lý tổng hoặc Quản lý rạp được lập lịch chiếu.'), 403);
        $input = requestJson();
        $selectedTheaterId = $role === 'super_admin'
            ? (isset($input['theater_id']) ? (int)$input['theater_id'] : 0)
            : $this->getCurrentTheaterId();
        if ($selectedTheaterId <= 0) jsonResponse(array('success'=>false, 'message'=>'Vui lòng chọn rạp trước khi tìm khung giờ trống.'), 422);
        $movieId = isset($input['movie_id']) ? (int)$input['movie_id'] : 0;
        $screenId = isset($input['screen_id']) ? (int)$input['screen_id'] : 0;
        $date = isset($input['show_date']) ? trim((string)$input['show_date']) : '';
        $excludeId = isset($input['exclude_showtime_id']) ? (int)$input['exclude_showtime_id'] : 0;
        $currentSlotKey = isset($input['slot_key']) ? trim((string)$input['slot_key']) : '';
        $requestedStart = isset($input['requested_start_time']) ? substr(trim((string)$input['requested_start_time']), 0, 5) : '';
        if (!$movieId || !$screenId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonResponse(array('success'=>false, 'message'=>'Thiếu phim, phòng hoặc ngày chiếu để tìm khung giờ trống.'), 422);
        $dateParts = explode('-', $date);
        if (!checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0])) jsonResponse(array('success'=>false, 'message'=>'Ngày chiếu không hợp lệ.'), 422);
        $screen = $this->row('SELECT id,name,theater_id FROM screens WHERE id='.$screenId.' AND theater_id='.$selectedTheaterId.' LIMIT 1');
        $movie = $this->row('SELECT id,duration_minutes FROM movies WHERE id='.$movieId.' LIMIT 1');
        if (!$screen || !$movie || (int)$movie['duration_minutes'] < 1) jsonResponse(array('success'=>false, 'message'=>'Phim hoặc phòng chiếu không hợp lệ trong phạm vi rạp của bạn.'), 422);
        $dateEsc = $this->db->real_escape_string($date);
        $whereExclude = $excludeId > 0 ? ' AND id<>'.$excludeId : '';
        $rows = $this->rows("SELECT id, starts_at, ends_at FROM showtimes WHERE screen_id={$screenId} AND status<>'CANCELLED' AND DATE(starts_at)='{$dateEsc}'{$whereExclude} ORDER BY starts_at");
        $occupied = array();
        foreach ($rows as $row) {
            $occupied[] = array('source'=>'saved', 'id'=>(int)$row['id'], 'start'=>substr($row['starts_at'], 11, 5), 'end'=>substr($row['ends_at'], 11, 5));
        }
        $draftSlots = isset($input['draft_slots']) && is_array($input['draft_slots']) ? $input['draft_slots'] : array();
        foreach ($draftSlots as $draft) {
            if (!is_array($draft) || (int)(isset($draft['screen_id']) ? $draft['screen_id'] : 0) !== $screenId) continue;
            if ($currentSlotKey !== '' && isset($draft['key']) && $draft['key'] === $currentSlotKey) continue;
            $start = isset($draft['start_time']) ? substr(trim((string)$draft['start_time']), 0, 5) : '';
            $end = isset($draft['end_time']) ? substr(trim((string)$draft['end_time']), 0, 5) : '';
            if (preg_match('/^\d{2}:\d{2}$/', $start) && preg_match('/^\d{2}:\d{2}$/', $end) && $end > $start) $occupied[] = array('source'=>'draft', 'id'=>0, 'start'=>$start, 'end'=>$end);
        }
        usort($occupied, array('AdminController', 'compareScheduleSlots'));
        $duration = (int)$movie['duration_minutes'];
        $scheduleRules = $this->getScheduleAutomationRules();
        $turnaroundMinutes = (int)$scheduleRules['same_screen_gap_minutes'];
        $staggerMinutes = (int)$scheduleRules['cross_screen_stagger_minutes'];
        $sameDayLeadMinutes = (int)$scheduleRules['same_day_lead_minutes'];
        $operatingStart = $scheduleRules['operating_start_time'];
        $operatingStartMinute = ((int)substr($operatingStart,0,2))*60 + (int)substr($operatingStart,3,2);
        $dateEsc = $this->db->real_escape_string($date);
        $isToday = (int)$this->scalar("SELECT '{$dateEsc}' = CURDATE()");
        $serverNow = (string)$this->scalar("SELECT DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s')");
        $minimumStartMinute = $operatingStartMinute;
        if ($isToday === 1) {
            $minimumMinute = (int)$this->scalar("SELECT TIMESTAMPDIFF(MINUTE,CONCAT(CURDATE(),' 00:00:00'),DATE_ADD(NOW(),INTERVAL {$sameDayLeadMinutes} MINUTE))");
            $minimumStartMinute = max($minimumStartMinute,(int)(ceil($minimumMinute/5)*5));
        }
        $requested = null;
        if (preg_match('/^\d{2}:\d{2}$/', $requestedStart)) {
            $requestedHour = (int)substr($requestedStart, 0, 2);
            $requestedMinutePart = (int)substr($requestedStart, 3, 2);
            if ($requestedHour <= 23 && $requestedMinutePart <= 59) {
            $requestedMinute = $requestedHour * 60 + $requestedMinutePart;
            $requestedEndMinute = $requestedMinute + $duration;
            $requestedAvailable = $requestedMinute >= $minimumStartMinute && $requestedEndMinute <= 1440;
            $requestedConflict = null;
            if ($requestedMinute < $minimumStartMinute) {
                $requestedConflict = array('source'=>'past_or_too_close','id'=>0,'start'=>$requestedStart,'end'=>$requestedEndMinute <= 1440 ? sprintf('%02d:%02d',(int)floor($requestedEndMinute/60),$requestedEndMinute%60) : '');
            }
            foreach ($occupied as $busy) {
                $busyStart = ((int)substr($busy['start'],0,2))*60 + (int)substr($busy['start'],3,2);
                $busyEnd = ((int)substr($busy['end'],0,2))*60 + (int)substr($busy['end'],3,2);
                if ($requestedMinute < $busyEnd + $turnaroundMinutes && $requestedEndMinute > $busyStart - $turnaroundMinutes) {
                    $requestedAvailable = false;
                    $requestedConflict = $busy;
                    break;
                }
            }
            $requested = array(
                'start' => $requestedStart,
                'end' => $requestedEndMinute <= 1440 ? sprintf('%02d:%02d', (int)floor($requestedEndMinute / 60), $requestedEndMinute % 60) : '',
                'available' => $requestedAvailable,
                'conflict' => $requestedConflict
            );
            }
        }
        // Determine the intended start from the batch order. Reusing a room
        // continues after that room's previous film +15 minutes. The first
        // occurrence of each additional room is staggered +5 minutes from the
        // earliest batch start (+5, +10, +15...) for auditorium hand-off.
        $priorDrafts = array();
        foreach ($draftSlots as $draft) {
            if (!is_array($draft)) continue;
            $draftKey = isset($draft['key']) ? trim((string)$draft['key']) : '';
            if ($currentSlotKey !== '' && $draftKey === $currentSlotKey) break;
            $draftScreenId = isset($draft['screen_id']) ? (int)$draft['screen_id'] : 0;
            $draftStart = isset($draft['start_time']) ? substr(trim((string)$draft['start_time']),0,5) : '';
            $draftEnd = isset($draft['end_time']) ? substr(trim((string)$draft['end_time']),0,5) : '';
            if ($draftScreenId > 0 && preg_match('/^\d{2}:\d{2}$/',$draftStart) && preg_match('/^\d{2}:\d{2}$/',$draftEnd)) {
                $priorDrafts[] = array('screen_id'=>$draftScreenId,'start'=>$draftStart,'end'=>$draftEnd);
            }
        }
        $automaticMinute = $operatingStartMinute;
        $automaticStrategy = 'operating_start';
        $automaticOffset = 0;
        $automaticMessage = 'Suất đầu tiên bắt đầu theo giờ vận hành sớm nhất.';
        if ($excludeId > 0 && preg_match('/^\d{2}:\d{2}$/',$requestedStart)) {
            $automaticMinute = ((int)substr($requestedStart,0,2))*60 + (int)substr($requestedStart,3,2);
            $automaticStrategy = 'manual_edit';
            $automaticMessage = 'Giữ giờ hiện tại khi chỉnh sửa một suất chiếu.';
        } else if (count($priorDrafts)) {
            $sameScreenLatestEnd = -1;
            $earliestBatchStart = 1440;
            $distinctScreens = array();
            foreach ($priorDrafts as $priorDraft) {
                $priorStartMinute = ((int)substr($priorDraft['start'],0,2))*60 + (int)substr($priorDraft['start'],3,2);
                $priorEndMinute = ((int)substr($priorDraft['end'],0,2))*60 + (int)substr($priorDraft['end'],3,2);
                if ($priorStartMinute < $earliestBatchStart) $earliestBatchStart = $priorStartMinute;
                $distinctScreens[(int)$priorDraft['screen_id']] = true;
                if ((int)$priorDraft['screen_id'] === $screenId && $priorEndMinute > $sameScreenLatestEnd) $sameScreenLatestEnd = $priorEndMinute;
            }
            if ($sameScreenLatestEnd >= 0) {
                $automaticMinute = $sameScreenLatestEnd + $turnaroundMinutes;
                $automaticStrategy = 'same_screen_turnaround';
                $automaticOffset = $turnaroundMinutes;
                $automaticMessage = 'Cùng phòng: bắt đầu sau khi phim trước kết thúc '.$turnaroundMinutes.' phút.';
            } else {
                $automaticOffset = count($distinctScreens) * $staggerMinutes;
                $automaticMinute = $earliestBatchStart + $automaticOffset;
                $automaticStrategy = 'cross_screen_stagger';
                $automaticMessage = 'Phòng mới: lệch +'.$automaticOffset.' phút so với giờ bắt đầu sớm nhất để nhân viên tắt đèn và bàn giao phòng.';
            }
        }
        if ($automaticMinute < $minimumStartMinute) {
            $automaticMinute = $minimumStartMinute;
            $automaticStrategy = 'future_time_guard';
            $automaticMessage = 'Ngày hiện tại: suất mới phải bắt đầu sau giờ thực tế của aurora_db tối thiểu 2 tiếng.';
        }

        $suggestions = array();
        // Search forward from the rule-derived target in five-minute steps.
        // Existing aurora_db showtimes and draft rows are both respected.
        for ($minute=$automaticMinute; $minute+$duration<=1440 && count($suggestions)<4; $minute+=5) {
            $candidateStart = sprintf('%02d:%02d', (int)floor($minute / 60), $minute % 60);
            $candidateEndMinutes = $minute + $duration;
            $candidateEnd = sprintf('%02d:%02d', (int)floor($candidateEndMinutes / 60), $candidateEndMinutes % 60);
            $free = true;
            foreach ($occupied as $busy) {
                $busyStart = ((int)substr($busy['start'],0,2))*60 + (int)substr($busy['start'],3,2);
                $busyEnd = ((int)substr($busy['end'],0,2))*60 + (int)substr($busy['end'],3,2);
                // Reserve the database-configured same-room reset time before
                // and after every existing or draft showtime.
                if ($minute < $busyEnd + $turnaroundMinutes && $candidateEndMinutes > $busyStart - $turnaroundMinutes) { $free = false; break; }
            }
            if ($free) $suggestions[] = array('start'=>$candidateStart, 'end'=>$candidateEnd);
        }
        $suggested = count($suggestions) ? $suggestions[0] : null;
        $automatic = $suggested ? array(
            'start'=>$suggested['start'],
            'end'=>$suggested['end'],
            'target_start'=>sprintf('%02d:%02d',(int)floor($automaticMinute/60),$automaticMinute%60),
            'strategy'=>$automaticStrategy,
            'offset_minutes'=>$automaticOffset,
            'adjusted_for_conflict'=>$suggested['start'] !== sprintf('%02d:%02d',(int)floor($automaticMinute/60),$automaticMinute%60),
            'message'=>$automaticMessage
        ) : null;
        jsonResponse(array('success'=>true, 'data'=>array(
            'screen'=>array('id'=>(int)$screen['id'], 'name'=>$screen['name']),
            'date'=>$date,
            'duration_minutes'=>$duration,
            'turnaround_minutes'=>$turnaroundMinutes,
            'stagger_minutes'=>$staggerMinutes,
            'same_day_lead_minutes'=>$sameDayLeadMinutes,
            'operating_start_time'=>$operatingStart,
            'minimum_start_time'=>$minimumStartMinute >= 1440 ? '24:00' : sprintf('%02d:%02d',(int)floor($minimumStartMinute/60),$minimumStartMinute%60),
            'server_now'=>$serverNow,
            'requested'=>$requested,
            'occupied'=>$occupied,
            'suggestions'=>$suggestions,
            'suggested'=>$suggested,
            'automatic'=>$automatic
        )));
    }

    private function ensureSchedulePublishSchema()
    {
        $this->ensureMovieCatalogSchema();
        $this->db->query("CREATE TABLE IF NOT EXISTS audit_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(80) NOT NULL,
            action VARCHAR(80) NOT NULL,
            details TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS schedule_operation_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            showtime_id BIGINT UNSIGNED NOT NULL,
            action_name VARCHAR(40) NOT NULL,
            performed_by VARCHAR(120) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_schedule_operation_showtime (showtime_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS schedule_deletion_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            showtime_id BIGINT UNSIGNED NOT NULL,
            movie_id BIGINT UNSIGNED NOT NULL,
            screen_id BIGINT UNSIGNED NOT NULL,
            starts_at DATETIME NOT NULL,
            ends_at DATETIME NOT NULL,
            status VARCHAR(20) NOT NULL,
            ticket_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            deleted_by VARCHAR(120) NOT NULL,
            batch_code VARCHAR(40) NOT NULL,
            deleted_at DATETIME NOT NULL,
            KEY idx_schedule_deletion_showtime (showtime_id),
            KEY idx_schedule_deletion_batch (batch_code),
            KEY idx_schedule_deletion_time (deleted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_schedule_details (
            showtime_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            ticket_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            operational_note VARCHAR(500) NOT NULL DEFAULT '',
            updated_by VARCHAR(120) NOT NULL,
            updated_at DATETIME NOT NULL,
            CONSTRAINT fk_tms_schedule_details_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_showtime_ticket_types (
            showtime_id BIGINT UNSIGNED NOT NULL,
            ticket_type_id BIGINT UNSIGNED NOT NULL,
            price DECIMAL(12,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (showtime_id, ticket_type_id),
            KEY idx_showtime_ticket_type (ticket_type_id),
            CONSTRAINT fk_tms_showtime_ticket_types_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    }

    private function customerScreenForTmsScreen($tmsScreenId, $tmsScreenName)
    {
        $escaped = $this->db->real_escape_string($tmsScreenName);
        $candidate = $this->rows("SELECT id FROM screens WHERE name='{$escaped}' ORDER BY id LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
        return $candidate ? (int)$candidate[0]['id'] : (int)$tmsScreenId;
    }

    private function isMovieMediaReference($value, $kind)
    {
        if (filter_var($value, FILTER_VALIDATE_URL)) return true;
        $path = parse_url($value, PHP_URL_PATH);
        $extensions = $kind === 'trailer' ? 'mp4|webm|mov' : 'jpg|png|webp';
        return is_string($path) && preg_match('#^/(?:[A-Za-z0-9%._-]+/)*uploads/movies/movie-' . $kind . '-[a-f0-9]{40}\\.(' . $extensions . ')$#i', $path) === 1;
    }

    private function executeMovieStatement($sql, $types, $params)
    {
        $stmt = $this->prepare($sql, $types, $params);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $duplicate = $stmt->errno === 1062;
            $this->rollbackDbTransaction();
            jsonResponse(array('success' => false, 'message' => $duplicate ? 'Mã phim đã tồn tại trong kho hệ thống.' : $error), $duplicate ? 400 : 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        return $stmt;
    }

    public function delete($resource)
    {
        if (!isset($this->resources[$resource])) {
            jsonResponse(array('success' => false, 'message' => 'Resource không tồn tại.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        requireAdmin();
        $role = $this->getCurrentRole();

        // Kiểm tra quyền xóa
        if ($role === 'supervisor') {
            jsonResponse(array('success' => false, 'message' => 'Giám sát ca không có quyền xóa dữ liệu hệ thống.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($role === 'accounting' && in_array($resource, array('movies', 'screens', 'schedules', 'movie-allocations'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Kế toán không có quyền xóa phim hoặc kế hoạch phim.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        // Thu hồi hàng loạt chỉ áp dụng cho các phân bổ Quản lý rạp chưa tiếp nhận.
        // Các phân bổ đã xác nhận hoặc đang triển khai luôn được giữ nguyên.
        if ($resource === 'movie-allocations' && isset($_GET['bulk']) && $_GET['bulk'] === 'pending') {
            if ($role !== 'super_admin') {
                jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền thu hồi phân bổ hàng loạt.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $this->ensurePlanningSchema();
            if (!$this->db->query("DELETE FROM movie_allocations WHERE status = 'pending'")) { // Xóa bản ghi (DELETE) khỏi bảng `movie_allocations`
                jsonResponse(array('success' => false, 'message' => 'Không thể thu hồi các phân bổ chưa tiếp nhận: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $deleted = (int)$this->db->affected_rows;
            jsonResponse(array('success' => true, 'message' => 'Đã thu hồi ' . $deleted . ' phân bổ chưa tiếp nhận khỏi Aurora DB.', 'data' => array('deleted_count' => $deleted))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if ($resource === 'schedules') {
            if (!in_array($role, array('super_admin', 'cinema_admin'), true)) {
                jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng hoặc Quản lý rạp mới có quyền xóa suất chiếu.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }

            $input = requestJson();
            if (isset($input['ids']) && !is_array($input['ids'])) {
                jsonResponse(array('success' => false, 'message' => 'Danh sách suất chiếu không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $rawIds = isset($input['ids'])
                ? $input['ids']
                : (isset($_GET['id']) ? array($_GET['id']) : array());
            if (count($rawIds) > 2000) jsonResponse(array('success' => false, 'message' => 'Mỗi lần chỉ được xóa tối đa 2.000 suất chiếu.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $ids = array();
            foreach ($rawIds as $rawId) {
                $scheduleId = 0;
                if (is_int($rawId)) {
                    $scheduleId = $rawId;
                } else if (is_string($rawId) && ctype_digit($rawId)) {
                    $normalizedId = ltrim($rawId, '0');
                    $scheduleId = (int)$rawId;
                    if ($normalizedId === '' || (string)$scheduleId !== $normalizedId) $scheduleId = 0;
                }
                if ($scheduleId < 1) {
                    jsonResponse(array('success' => false, 'message' => 'Mã suất chiếu phải là số nguyên dương.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $ids[$scheduleId] = $scheduleId;
            }
            $ids = array_values($ids);
            sort($ids);
            if (count($ids) < 1) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn ít nhất một suất chiếu cần xóa.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $requestedIds = $ids;

            if ($role === 'super_admin') {
                $selectedTheaterId = isset($input['theater_id']) ? (int)$input['theater_id'] : 0;
                if ($selectedTheaterId <= 0) jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp trước khi xóa lịch chiếu.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if (!(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$selectedTheaterId}")) {
                    jsonResponse(array('success' => false, 'message' => 'Cụm rạp được chọn không tồn tại trong aurora_db.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $scope = 'sc.theater_id=' . $selectedTheaterId;
            } else {
                $scope = $this->enforceCinemaScope('sc');
            }
            $this->ensureSchedulePublishSchema();
            $this->ensureScheduleDeleteIntegrity();
            if (!$this->beginDbTransaction()) jsonResponse(array('success' => false, 'message' => 'Không thể bắt đầu giao dịch xóa lịch chiếu.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $deletedMovieIds = array();
            $alreadyMissingIds = array();
            $deletedIds = array();
            $deletedCount = 0;
            $batchCode = '';
            try {
                $idSql = implode(',', $ids);
                $scopeSql = $scope !== '' ? ' AND '.$scope : '';
                $result = $this->db->query("SELECT s.id, s.movie_id, s.screen_id, s.starts_at, s.ends_at, s.status, s.ticket_price,
                           CASE WHEN s.starts_at <= NOW() THEN 1 ELSE 0 END AS has_started
                    FROM showtimes s
                    INNER JOIN screens sc ON sc.id=s.screen_id
                    WHERE s.id IN ({$idSql}){$scopeSql}
                    FOR UPDATE");
                if (!$result) throw new Exception($this->db->error);
                $schedules = array();
                while ($row = $result->fetch_assoc()) $schedules[] = $row;
                if (count($schedules) !== count($ids)) {
                    $foundMap = array();
                    foreach ($schedules as $schedule) $foundMap[(int)$schedule['id']] = (int)$schedule['id'];
                    $existingMap = array();
                    $existingResult = $this->db->query("SELECT id FROM showtimes WHERE id IN ({$idSql}) FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
                    if (!$existingResult) throw new Exception($this->db->error);
                    while ($existingRow = $existingResult->fetch_assoc()) $existingMap[(int)$existingRow['id']] = (int)$existingRow['id'];
                    $outsideScopeIds = array_values(array_diff(array_values($existingMap), array_values($foundMap)));
                    if (count($outsideScopeIds) > 0) {
                        $this->rollbackDbTransaction();
                        jsonResponse(array(
                            'success' => false,
                            'message' => 'Một hoặc nhiều suất chiếu không thuộc phạm vi rạp bạn quản lý.',
                            'data' => array('outside_scope_ids' => $outsideScopeIds)
                        ), 403);
                    }
                    $alreadyMissingIds = array_values(array_diff($requestedIds, array_values($existingMap)));
                }

                $ids = array();
                foreach ($schedules as $schedule) $ids[] = (int)$schedule['id'];
                sort($ids);
                $idSql = implode(',', $ids);

                if (count($ids) === 0) {
                    if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
                } else {

                $startedIds = array();
                foreach ($schedules as $schedule) if ((int)$schedule['has_started'] === 1) $startedIds[] = (int)$schedule['id'];
                if (count($startedIds) > 0) {
                    $this->rollbackDbTransaction();
                    jsonResponse(array(
                        'success' => false,
                        'message' => 'Chỉ được xóa suất chiếu chưa bắt đầu. Không có suất nào bị xóa.',
                        'data' => array('blocked_ids' => $startedIds)
                    ), 409);
                }

                $bookingResult = $this->db->query("SELECT id, showtime_id FROM bookings WHERE showtime_id IN ({$idSql}) FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
                if (!$bookingResult) throw new Exception($this->db->error);
                $blockedMap = array();
                while ($booking = $bookingResult->fetch_assoc()) $blockedMap[(int)$booking['showtime_id']] = (int)$booking['showtime_id'];
                $blockedIds = array_values($blockedMap);
                if (count($blockedIds) > 0) {
                    $this->rollbackDbTransaction();
                    jsonResponse(array(
                        'success' => false,
                        'message' => 'Không thể xóa vì '.count($blockedIds).' suất chiếu đã có lịch sử đặt vé. Không có suất nào bị xóa.',
                        'data' => array('blocked_ids' => $blockedIds)
                    ), 409);
                }

                $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : (!empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'TMS Admin');
                $actorEsc = $this->db->real_escape_string($actor);
                $batchCode = 'DEL-' . strtoupper(substr(sha1(uniqid((string)mt_rand(), true)), 0, 20));
                foreach ($schedules as $schedule) {
                    $showtimeId = (int)$schedule['id'];
                    $movieId = (int)$schedule['movie_id'];
                    $deletedMovieIds[$movieId] = $movieId;
                    $screenId = (int)$schedule['screen_id'];
                    $startsAtEsc = $this->db->real_escape_string($schedule['starts_at']);
                    $endsAtEsc = $this->db->real_escape_string($schedule['ends_at']);
                    $statusEsc = $this->db->real_escape_string($schedule['status']);
                    $ticketPrice = (float)$schedule['ticket_price'];
                    if (!$this->db->query("INSERT INTO schedule_deletion_logs (showtime_id,movie_id,screen_id,starts_at,ends_at,status,ticket_price,deleted_by,batch_code,deleted_at) VALUES ({$showtimeId},{$movieId},{$screenId},'{$startsAtEsc}','{$endsAtEsc}','{$statusEsc}',{$ticketPrice},'{$actorEsc}','{$batchCode}',NOW())")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `schedule_deletion_logs`
                    if (!$this->db->query("INSERT INTO schedule_operation_logs (showtime_id,action_name,performed_by,created_at) VALUES ({$showtimeId},'deleted','{$actorEsc}',NOW())")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `schedule_operation_logs`
                }
                $username = !empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : $actor;
                $usernameEsc = $this->db->real_escape_string($username);
                $ipAddress = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
                $ipEsc = $this->db->real_escape_string($ipAddress);
                $auditDetails = $this->db->real_escape_string(json_encode(array('batch_code'=>$batchCode, 'deleted_ids'=>$ids, 'deleted_count'=>count($ids))));
                $auditAction = count($ids) > 1 ? 'BULK_DELETE_SHOWTIMES' : 'DELETE_SHOWTIME';
                if (!$this->db->query("INSERT INTO audit_logs (username,action,details,ip_address) VALUES ('{$usernameEsc}','{$auditAction}','{$auditDetails}','{$ipEsc}')")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `audit_logs`

                $deleteTables = array('seat_holds', 'tms_showtime_ticket_types', 'tms_schedule_details');
                foreach ($deleteTables as $table) {
                    if ($this->tableExists($table) && !$this->db->query("DELETE FROM {$table} WHERE showtime_id IN ({$idSql})")) throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi CSDL aurora_db
                }
                $eventTables = array('customer_schedule_events', 'customer_theater_schedule_events', 'customer_theater_detail_events');
                foreach ($eventTables as $table) {
                    if ($this->tableExists($table) && !$this->db->query("UPDATE {$table} SET showtime_id=NULL WHERE showtime_id IN ({$idSql})")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên CSDL aurora_db
                }
                if (!$this->db->query("DELETE FROM showtimes WHERE id IN ({$idSql})")) throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi bảng `showtimes`
                $deletedCount = (int)$this->db->affected_rows;
                if ($deletedCount !== count($ids)) throw new Exception('Số suất chiếu đã xóa không khớp với yêu cầu.');
                $deletedIds = $ids;
                if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
                }
            } catch (Exception $e) {
                $this->rollbackDbTransaction();
                error_log('Aurora schedule deletion failed: '.$e->getMessage());
                jsonResponse(array('success' => false, 'message' => 'Không thể xóa lịch chiếu khỏi aurora_db. Vui lòng thử lại hoặc liên hệ quản trị hệ thống.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }

            if (count($deletedMovieIds) > 0) {
                $allocationMovieSql = implode(',', array_values($deletedMovieIds));
                $allocations = $this->rows("SELECT ma.*, m.poster_url, m.trailer_url FROM movie_allocations ma LEFT JOIN movies m ON m.id=ma.movie_id WHERE ma.movie_id IN ({$allocationMovieSql})"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movie_allocations`
                foreach ($allocations as $allocation) $this->syncMovieAllocationTasks($allocation, $allocation);
            }

            if ($deletedCount > 0) {
                $message = $deletedCount > 1 ? 'Đã xóa '.$deletedCount.' suất chiếu đã chọn khỏi aurora_db.' : 'Đã xóa suất chiếu khỏi aurora_db.';
                if (count($alreadyMissingIds) > 0) $message .= ' '.count($alreadyMissingIds).' suất đã được xóa trước đó và đã được loại khỏi danh sách.';
            } else {
                $message = 'Các suất chiếu đã chọn đã được xóa trước đó. Danh sách đã được đồng bộ lại.';
            }
            jsonResponse(array(
                'success' => true,
                'message' => $message,
                'data' => array(
                    'requested_count' => count($requestedIds),
                    'deleted_count' => $deletedCount,
                    'deleted_ids' => $deletedIds,
                    'already_missing_ids' => $alreadyMissingIds,
                    'batch_code' => $batchCode
                )
            ));
        }
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$id) {
            jsonResponse(array('success' => false, 'message' => 'Thiếu id.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($resource === 'movies') {
            $this->ensureMovieCatalogSchema();
            $showtimesTable = $this->db->query("SHOW TABLES LIKE 'showtimes'");
            $hasShowtimes = $showtimesTable && $showtimesTable->num_rows && $this->scalar('SELECT COUNT(*) FROM showtimes WHERE movie_id = ' . $id) > 0;
            if ($hasShowtimes) {
                jsonResponse(array('success' => false, 'message' => 'Không thể xóa phim đã có lịch chiếu hoặc suất chiếu được mở bán.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $this->beginDbTransaction();
            if (!$this->db->query('DELETE FROM movies WHERE id = ' . $id)) { // Xóa bản ghi (DELETE) khỏi bảng `movies`
                $error = $this->db->error;
                $this->rollbackDbTransaction();
                jsonResponse(array('success' => false, 'message' => $error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $this->commitDbTransaction();
            jsonResponse(array('success' => true, 'message' => 'Đã xóa phim khỏi kho hệ thống.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $this->db->query("DELETE FROM {$this->resources[$resource]['table']} WHERE id = " . $id); // Xóa bản ghi (DELETE) khỏi CSDL aurora_db
        jsonResponse(array('success' => true, 'message' => 'Đã xóa dữ liệu thành công.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // ========================================================
    // QUẢN LÝ TÀI KHOẢN NGƯỜI DÙNG TMS & PHÂN QUYỀN (RBAC)
    // ========================================================

    private function ensureUserManagementSchema()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tms_user_activity_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            target_user_id BIGINT UNSIGNED NOT NULL,
            action_name VARCHAR(80) NOT NULL,
            detail VARCHAR(500) NOT NULL,
            performed_by VARCHAR(120) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_tms_user_activity_target (target_user_id),
            KEY idx_tms_user_activity_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        // Older Aurora DB installations did not keep the cinema assignment on
        // the account itself.  Keep this migration idempotent so the account
        // dialog can be deployed safely against an existing database.
        $columns = array('email' => "VARCHAR(180) NULL", 'theater_id' => "BIGINT UNSIGNED NULL");
        foreach ($columns as $column => $definition) {
            $exists = $this->db->query("SHOW COLUMNS FROM users LIKE '".$column."'");
            if (!$exists || $exists->num_rows === 0) {
                $this->db->query("ALTER TABLE users ADD COLUMN ".$column." ".$definition);
            }
        }
    }

    private function logUserManagementActivity($userId, $action, $detail)
    {
        $this->ensureUserManagementSchema();
        $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản lý tổng';
        $actionEsc = $this->db->real_escape_string($action);
        $detailEsc = $this->db->real_escape_string($detail);
        $actorEsc = $this->db->real_escape_string($actor);
        $this->db->query("INSERT INTO tms_user_activity_logs (target_user_id, action_name, detail, performed_by, created_at) VALUES (".(int)$userId.", '{$actionEsc}', '{$detailEsc}', '{$actorEsc}', NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `tms_user_activity_logs`
    }

    public function listUsers()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin', 'cinema_admin'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng hoặc Quản lý rạp mới có quyền xem danh sách nhân sự TMS.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $this->ensureUserManagementSchema();
        $accountType = isset($_GET['account_type']) && $_GET['account_type'] === 'customer' ? 'customer' : 'internal';
        if ($accountType === 'customer' && $role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Không gian tài khoản customer chỉ dành cho Quản lý tổng.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $where = array($accountType === 'customer' ? "u.role = 'customer'" : "u.role <> 'customer'");
        if (!empty($_GET['q'])) { $q = $this->db->real_escape_string(trim($_GET['q'])); $where[] = "(u.username LIKE '%{$q}%' OR u.full_name LIKE '%{$q}%' OR u.phone LIKE '%{$q}%' OR u.email LIKE '%{$q}%')"; }
        if ($accountType === 'internal' && !empty($_GET['role'])) { $roleFilter = $this->db->real_escape_string(self::normalizeRole($_GET['role'])); $where[] = "u.role = '{$roleFilter}'"; }
        if ($accountType === 'customer' && !empty($_GET['membership']) && in_array($_GET['membership'], array('STANDARD', 'SILVER', 'GOLD', 'PLATINUM'), true)) { $where[] = "u.membership_level = '".$this->db->real_escape_string($_GET['membership'])."'"; }
        if (!empty($_GET['status']) && in_array($_GET['status'], array('active', 'inactive', 'locked'), true)) { $where[] = "status = '".$this->db->real_escape_string($_GET['status'])."'"; }
        $users = $this->rows("SELECT u.id, u.username, u.full_name, u.phone, u.email, u.theater_id, t.name AS theater_name, u.role, u.status, u.last_login, u.membership_level, u.points, u.created_at, MAX(l.created_at) AS last_management_action,
            (SELECT COUNT(*) FROM bookings b WHERE b.user_id=u.id) AS booking_count,
            (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.customer_id=u.id AND o.status='PAID') AS total_spent,
            (SELECT GROUP_CONCAT(DISTINCT oa.provider ORDER BY oa.provider SEPARATOR ',') FROM oauth_accounts oa WHERE oa.user_id=u.id) AS oauth_providers
            FROM users u LEFT JOIN theaters t ON t.id=u.theater_id LEFT JOIN tms_user_activity_logs l ON l.target_user_id=u.id WHERE ".implode(' AND ', $where)." GROUP BY u.id, u.username, u.full_name, u.phone, u.email, u.theater_id, t.name, u.role, u.status, u.last_login, u.membership_level, u.points, u.created_at ORDER BY u.status='active' DESC, u.full_name ASC");
        $rolesDef = self::getRoleDefinitions();
        $clockResult = $this->db->query('SELECT NOW()'); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        if (!$clockResult) {
            jsonResponse(array('success' => false, 'message' => 'Không thể xác định giờ hiện tại từ aurora_db: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $clockRow = $clockResult->fetch_row();
        $currentTime = isset($clockRow[0]) ? (string)$clockRow[0] : '';
        $clockResult->free();
        if ($currentTime === '') {
            jsonResponse(array('success' => false, 'message' => 'aurora_db không trả về giờ hiện tại hợp lệ.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        foreach ($users as &$u) {
            if (empty($u['last_login']) || $u['last_login'] === '1970-01-01 00:00:00' || $u['last_login'] > $currentTime) {
                $u['last_login'] = null;
            }
            $normalized = self::normalizeRole($u['role']);
            $u['normalized_role'] = $normalized;
            $u['account_type'] = $u['role'] === 'customer' ? 'customer' : 'internal';
            $u['booking_count'] = (int)$u['booking_count'];
            $u['total_spent'] = (float)$u['total_spent'];
            $u['points'] = (int)$u['points'];
            $u['role_info'] = isset($rolesDef[$normalized]) ? $rolesDef[$normalized] : array('name' => 'Khách hàng', 'badge' => 'Customer');
        }
        unset($u);

        jsonResponse(array(
            'success' => true,
            'data' => $users,
            'account_type' => $accountType,
            'summary' => array(
                'total' => (int)$this->scalar('SELECT COUNT(*) FROM users'),
                'active' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE status='active'"),
                'locked' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE status IN ('locked','inactive')"),
                'internal_total' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role <> 'customer'"),
                'internal_active' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role <> 'customer' AND status='active'"),
                'customer_total' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role = 'customer'"),
                'customer_active' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role = 'customer' AND status='active'"),
                'customer_points' => (int)$this->scalar("SELECT COALESCE(SUM(points),0) FROM users WHERE role = 'customer'"),
                'admins' => (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role IN ('super_admin','cinema_admin') AND status='active'")
            ),
            'roles' => array_values($rolesDef),
            'theaters' => $this->rows("SELECT id, name, city, status FROM theaters WHERE status = 'active' ORDER BY name ASC"),
            'matrix' => self::getPermissionsMatrix()
        ));
    }

    /** Unified, read-only identity projection across TMS, POS, EMS and Customer. */
    public function identityDirectory()
    {
        requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xem danh bạ tài khoản toàn hệ thống.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureUserManagementSchema();
        $this->ensurePosManagementSchema();
        $accounts=array();

        $userRows=$this->rows("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.role,u.status,u.last_login,u.created_at,u.theater_id,t.name theater_name,u.membership_level,u.points,
            (SELECT COUNT(*) FROM bookings b WHERE b.user_id=u.id) booking_count,
            (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.customer_id=u.id AND o.status='PAID') total_spent,
            (SELECT GROUP_CONCAT(DISTINCT oa.provider ORDER BY oa.provider SEPARATOR ',') FROM oauth_accounts oa WHERE oa.user_id=u.id) oauth_providers
            FROM users u LEFT JOIN theaters t ON t.id=u.theater_id ORDER BY u.id DESC");
        $tmsRoleLabels=array('super_admin'=>'Quản lý tổng','cinema_admin'=>'Quản lý rạp','supervisor'=>'Giám sát ca','accounting'=>'Kế toán','marketing_manager'=>'Marketing','customer'=>'Khách hàng');
        foreach($userRows as $row){
            $system=$row['role']==='customer'?'customer':'tms';
            $isManagedTms=$system==='tms'&&in_array($row['role'],array('cinema_admin','supervisor','accounting','marketing_manager'),true);
            $accounts[]=array('account_key'=>$system.':'.(int)$row['id'],'id'=>(int)$row['id'],'system'=>$system,'system_label'=>$system==='customer'?'Customer':'TMS','full_name'=>$row['full_name'],'username'=>$row['username'],'email'=>$row['email'],'phone'=>$row['phone'],'role'=>$row['role'],'role_label'=>isset($tmsRoleLabels[$row['role']])?$tmsRoleLabels[$row['role']]:$row['role'],'status'=>$row['status'],'scope_name'=>$system==='customer'?'Thành viên toàn hệ thống':(!empty($row['theater_name'])?$row['theater_name']:'Toàn hệ thống'),'scope_type'=>$system==='customer'?'CRM':'RBAC','last_login'=>(empty($row['last_login'])||$row['last_login']==='1970-01-01 00:00:00')?null:$row['last_login'],'created_at'=>$row['created_at'],'theater_id'=>(int)$row['theater_id'],'membership_level'=>$row['membership_level'],'points'=>(int)$row['points'],'booking_count'=>(int)$row['booking_count'],'total_spent'=>(float)$row['total_spent'],'oauth_providers'=>$row['oauth_providers'],'open_shift_id'=>0,'department'=>'','manageable'=>$isManagedTms?1:0,'management_policy'=>$isManagedTms?'tms_rbac':'read_only');
        }

        $posRows=$this->rows("SELECT pu.id,pu.username,pu.full_name,pu.email,pu.phone,pu.employee_code,pu.role,pu.status,pu.last_login_at,pu.created_at,pu.theater_id,t.name theater_name,
            (SELECT ps.id FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) open_shift_id,
            (SELECT ps.status FROM pos_shifts ps WHERE ps.user_id=pu.id AND ps.status IN ('active','paused') ORDER BY ps.id DESC LIMIT 1) shift_status
            FROM pos_users pu LEFT JOIN theaters t ON t.id=pu.theater_id ORDER BY pu.id DESC");
        $posRoleLabels=array('cashier'=>'Thu ngân','supervisor'=>'Giám sát ca POS','admin'=>'Tài khoản hệ thống cũ');
        foreach($posRows as $row)$accounts[]=array('account_key'=>'pos:'.(int)$row['id'],'id'=>(int)$row['id'],'system'=>'pos','system_label'=>'POS','full_name'=>$row['full_name'],'username'=>$row['username'],'email'=>$row['email'],'phone'=>$row['phone'],'role'=>$row['role'],'role_label'=>isset($posRoleLabels[$row['role']])?$posRoleLabels[$row['role']]:$row['role'],'status'=>$row['status'],'scope_name'=>!empty($row['theater_name'])?$row['theater_name']:'Chưa phân rạp','scope_type'=>'Quầy bán','last_login'=>$row['last_login_at'],'created_at'=>$row['created_at'],'theater_id'=>(int)$row['theater_id'],'employee_code'=>$row['employee_code'],'open_shift_id'=>(int)$row['open_shift_id'],'shift_status'=>$row['shift_status'],'department'=>'','membership_level'=>'','points'=>0,'booking_count'=>0,'total_spent'=>0,'oauth_providers'=>'','manageable'=>0,'management_policy'=>'read_only');

        if ($this->tableExists('ems_users')) {
            $emsRows=$this->rows("SELECT id,staff_code,name,email,phone,role,department,status,join_date,performance_score,google_id,facebook_id,created_at,updated_at FROM ems_users ORDER BY id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            foreach($emsRows as $row){
                $oauth=array();if(!empty($row['google_id']))$oauth[]='google';if(!empty($row['facebook_id']))$oauth[]='facebook';
                $isManagedEms=$row['role']==='manager';
                $accounts[]=array('account_key'=>'ems:'.(int)$row['id'],'id'=>(int)$row['id'],'system'=>'ems','system_label'=>'EMS','full_name'=>$row['name'],'username'=>$row['staff_code'],'email'=>$row['email'],'phone'=>$row['phone'],'role'=>$row['role'],'role_label'=>$row['role']==='manager'?'Quản lý nhân sự':'Nhân viên','status'=>$row['status'],'scope_name'=>$row['department'],'scope_type'=>'Phòng ban','last_login'=>null,'created_at'=>$row['created_at'],'theater_id'=>0,'employee_code'=>$row['staff_code'],'open_shift_id'=>0,'department'=>$row['department'],'join_date'=>$row['join_date'],'performance_score'=>(int)$row['performance_score'],'membership_level'=>'','points'=>0,'booking_count'=>0,'total_spent'=>0,'oauth_providers'=>implode(',',$oauth),'manageable'=>$isManagedEms?1:0,'management_policy'=>$isManagedEms?'ems_manager':'read_only');
            }
        }

        $systems=array('tms'=>array('label'=>'TMS','total'=>0,'active'=>0,'restricted'=>0,'roles'=>array()),'pos'=>array('label'=>'POS','total'=>0,'active'=>0,'restricted'=>0,'roles'=>array()),'ems'=>array('label'=>'EMS','total'=>0,'active'=>0,'restricted'=>0,'roles'=>array()),'customer'=>array('label'=>'Customer','total'=>0,'active'=>0,'restricted'=>0,'roles'=>array()));
        $active=0;$restricted=0;
        foreach($accounts as $account){$key=$account['system'];$systems[$key]['total']++;if($account['status']==='active'){$systems[$key]['active']++;$active++;}else{$systems[$key]['restricted']++;$restricted++;}$systems[$key]['roles'][$account['role']]=true;}
        foreach($systems as &$system)$system['role_count']=count($system['roles']);unset($system);
        // Keep this endpoint compatible with the PHP 5.2 runtime used by the legacy WAMP installation.
        $roleKeys=array();
        foreach($accounts as $account)$roleKeys[$account['system'].':'.$account['role']]=true;
        jsonResponse(array('success'=>true,'data'=>array('accounts'=>$accounts,'systems'=>$systems,'summary'=>array('total'=>count($accounts),'active'=>$active,'restricted'=>$restricted,'system_count'=>4,'role_count'=>count($roleKeys),'open_pos_shifts'=>(int)$this->scalar("SELECT COUNT(*) FROM pos_shifts WHERE status IN ('active','paused')")),'generated_at'=>date('Y-m-d H:i:s'),'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    /** Read-only CRM projection used by Quản lý rạp and the Quản lý tổng account directory. */
    public function cinemaCustomers()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!$role) jsonResponse(array('success'=>false, 'message'=>'Phiên đăng nhập không hợp lệ.'), 401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $theaterId = $role !== 'super_admin' ? $this->getCurrentTheaterId() : (isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0);
        if ($role !== 'super_admin' && $theaterId < 1) {
            jsonResponse(array('success'=>false, 'message'=>'Tài khoản chưa được gán rạp phụ trách.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $theater = $theaterId > 0 ? $this->row("SELECT id,name,address,city FROM theaters WHERE id={$theaterId} LIMIT 1") : null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        if ($theaterId > 0 && !$theater) jsonResponse(array('success'=>false, 'message'=>'Không tìm thấy rạp trong aurora_db.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $hasShift = $this->columnExists('orders', 'pos_shift_id') && $this->tableExists('pos_shifts');
        $bookingScope = $theaterId > 0 ? " AND sc.theater_id={$theaterId}" : '';
        $orderScope = $theaterId > 0
            ? " AND (EXISTS (SELECT 1 FROM bookings ob INNER JOIN showtimes ost ON ost.id=ob.showtime_id INNER JOIN screens osc ON osc.id=ost.screen_id WHERE ob.id=o.booking_id AND osc.theater_id={$theaterId})".($hasShift ? " OR EXISTS (SELECT 1 FROM pos_shifts ops WHERE ops.id=o.pos_shift_id AND ops.theater_id={$theaterId})" : '').')'
            : '';
        $activityScope = "(EXISTS (SELECT 1 FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id WHERE b.user_id=u.id{$bookingScope}) OR EXISTS (SELECT 1 FROM orders o WHERE o.customer_id=u.id{$orderScope}))";

        // Quản lý tổng owns the system-wide customer directory: newly registered
        // members must be visible even before their first booking. Cinema roles
        // remain restricted to customers with activity at their assigned cinema.
        $where = array("u.role='customer'", $role === 'super_admin' ? '1=1' : $activityScope);
        if (!empty($_GET['q'])) {
            $q = $this->db->real_escape_string(trim($_GET['q']));
            $where[] = "(u.full_name LIKE '%{$q}%' OR u.phone LIKE '%{$q}%' OR u.email LIKE '%{$q}%' OR u.username LIKE '%{$q}%')";
        }
        if (!empty($_GET['membership']) && in_array($_GET['membership'], array('STANDARD','SILVER','GOLD','PLATINUM'), true)) {
            $where[] = "u.membership_level='".$this->db->real_escape_string($_GET['membership'])."'";
        }
        if (!empty($_GET['status']) && in_array($_GET['status'], array('active','locked','inactive'), true)) {
            $where[] = "u.status='".$this->db->real_escape_string($_GET['status'])."'";
        }
        $whereSql = implode(' AND ', $where);
        $limit = isset($_GET['limit']) ? max(10, min(200, (int)$_GET['limit'])) : 100;
        $customers = $this->rows("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.status,u.membership_level,u.points,u.last_login,u.created_at,
            (SELECT COUNT(*) FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id WHERE b.user_id=u.id{$bookingScope}) booking_count,
            (SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id WHERE b.user_id=u.id AND b.status NOT IN ('CANCELLED','EXPIRED'){$bookingScope}) ticket_count,
            (SELECT COUNT(*) FROM orders o WHERE o.customer_id=u.id{$orderScope}) order_count,
            (SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE o.customer_id=u.id AND o.status='PAID'{$orderScope}) total_spent,
            GREATEST(
                COALESCE((SELECT MAX(b2.created_at) FROM bookings b2 INNER JOIN showtimes st2 ON st2.id=b2.showtime_id INNER JOIN screens sc2 ON sc2.id=st2.screen_id WHERE b2.user_id=u.id".($theaterId > 0 ? " AND sc2.theater_id={$theaterId}" : '')."),'1970-01-01 00:00:00'),
                COALESCE((SELECT MAX(o.created_at) FROM orders o WHERE o.customer_id=u.id{$orderScope}),'1970-01-01 00:00:00')
            ) last_activity_at
            FROM users u WHERE {$whereSql} ORDER BY last_activity_at DESC,u.full_name ASC LIMIT {$limit}");
        foreach ($customers as &$customer) {
            foreach (array('id','points','booking_count','ticket_count','order_count') as $field) $customer[$field]=(int)$customer[$field];
            $customer['total_spent']=(float)$customer['total_spent'];
        }
        unset($customer);
        $summary = array(
            'total'=>(int)$this->scalar("SELECT COUNT(*) FROM users u WHERE {$whereSql}"),
            'active'=>(int)$this->scalar("SELECT COUNT(*) FROM users u WHERE {$whereSql} AND u.status='active'"),
            'tickets'=>(int)$this->scalar("SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN users u ON u.id=b.user_id WHERE u.role='customer' AND b.status NOT IN ('CANCELLED','EXPIRED'){$bookingScope}"),
            'revenue'=>(float)$this->scalar("SELECT COALESCE(SUM(o.total_amount),0) FROM orders o INNER JOIN users u ON u.id=o.customer_id WHERE u.role='customer' AND o.status='PAID'{$orderScope}")
        );
        $theaters = $role === 'super_admin' ? $this->rows("SELECT id,name,city FROM theaters WHERE status='active' ORDER BY name ASC") : array(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        foreach ($theaters as &$item) $item['id'] = (int)$item['id'];
        unset($item);
        jsonResponse(array('success'=>true,'data'=>array('customers'=>$customers,'summary'=>$summary,'scope'=>array('mode'=>$theaterId>0?'theater':'system','theater_id'=>$theaterId,'theater_name'=>$theater?$theater['name']:'Toàn hệ thống'),'theaters'=>$theaters,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function customerCommerceProfile()
    {
        requireAdmin();
        $role=$this->getCurrentRole();
        if(!$role)jsonResponse(array('success'=>false,'message'=>'Phiên đăng nhập không hợp lệ.'),401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $customerId=isset($_GET['id'])?(int)$_GET['id']:0;
        if($customerId<1) jsonResponse(array('success'=>false,'message'=>'Khách hàng không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $theaterId=$role!=='super_admin'?$this->getCurrentTheaterId():(isset($_GET['theater_id'])?(int)$_GET['theater_id']:0);
        if($role!=='super_admin'&&$theaterId<1) jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa được gán rạp.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $hasShift=$this->columnExists('orders','pos_shift_id')&&$this->tableExists('pos_shifts');
        $bookingScope=$theaterId>0?" AND sc.theater_id={$theaterId}":'';
        $orderScope=$theaterId>0?" AND (sc.theater_id={$theaterId}".($hasShift?" OR ps.theater_id={$theaterId}":'').')':'';
        $profile=$this->row("SELECT id,username,full_name,email,phone,birthday,gender,city,district,address,status,membership_level,points,last_login,created_at FROM users WHERE id={$customerId} AND role='customer' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        if(!$profile) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy khách hàng trong aurora_db.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($theaterId>0){
            $orderAccess="EXISTS (SELECT 1 FROM orders o LEFT JOIN bookings ob ON ob.id=o.booking_id LEFT JOIN showtimes ost ON ost.id=ob.showtime_id LEFT JOIN screens osc ON osc.id=ost.screen_id".($hasShift?' LEFT JOIN pos_shifts ops ON ops.id=o.pos_shift_id':'')." WHERE o.customer_id={$customerId} AND (osc.theater_id={$theaterId}".($hasShift?" OR ops.theater_id={$theaterId}":'').'))';
            $bookingAccess="EXISTS (SELECT 1 FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens sc ON sc.id=st.screen_id WHERE b.user_id={$customerId} AND sc.theater_id={$theaterId})";
            if(!(int)$this->scalar("SELECT {$bookingAccess} OR {$orderAccess}")) jsonResponse(array('success'=>false,'message'=>'Khách hàng này chưa phát sinh giao dịch tại rạp bạn phụ trách.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        foreach(array('id','points') as $field)$profile[$field]=(int)$profile[$field];
        $card=$this->tableExists('customer_membership_cards')?$this->row("SELECT card_number,activated_at,expires_at FROM customer_membership_cards WHERE user_id={$customerId} LIMIT 1"):null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_membership_cards`
        $bookings=$this->rows("SELECT b.id,b.booking_code,b.total_amount,b.status,b.created_at,st.starts_at,st.ends_at,m.title movie_title,sc.name screen_name,t.id theater_id,t.name theater_name,t.address theater_address,GROUP_CONCAT(CONCAT(se.seat_row,se.seat_number) ORDER BY se.seat_row,se.seat_number SEPARATOR ', ') seats,COUNT(bs.id) ticket_count
            FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN movies m ON m.id=st.movie_id INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN theaters t ON t.id=sc.theater_id LEFT JOIN booking_seats bs ON bs.booking_id=b.id LEFT JOIN seats se ON se.id=bs.seat_id WHERE b.user_id={$customerId}{$bookingScope} GROUP BY b.id ORDER BY st.starts_at DESC LIMIT 100");
        foreach($bookings as &$booking){$booking['id']=(int)$booking['id'];$booking['ticket_count']=(int)$booking['ticket_count'];$booking['total_amount']=(float)$booking['total_amount'];}unset($booking);
        $shiftJoin=$hasShift?' LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id':'';
        $orders=$this->rows("SELECT o.id,o.order_code,o.booking_id,o.channel,o.subtotal,o.discount_amount,o.total_amount,o.payment_method,o.amount_received,o.change_amount,o.status,o.created_at,b.booking_code,m.title movie_title,st.starts_at,sc.name screen_name,t.name theater_name FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN movies m ON m.id=st.movie_id LEFT JOIN screens sc ON sc.id=st.screen_id LEFT JOIN theaters t ON t.id=sc.theater_id{$shiftJoin} WHERE o.customer_id={$customerId}{$orderScope} ORDER BY o.created_at DESC LIMIT 100"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `orders`
        $orderIds=array();foreach($orders as &$order){$order['id']=(int)$order['id'];$order['booking_id']=(int)$order['booking_id'];foreach(array('subtotal','discount_amount','total_amount','amount_received','change_amount') as $field)$order[$field]=(float)$order[$field];$order['items']=array();$order['payments']=array();$orderIds[]=$order['id'];}unset($order);
        if(count($orderIds)){
            $orderMap=array();foreach($orders as $index=>$order)$orderMap[$order['id']]=$index;
            foreach($this->rows("SELECT order_id,item_type,item_code,item_name,quantity,unit_price FROM order_items WHERE order_id IN (".implode(',',$orderIds).") ORDER BY id") as $item){$item['quantity']=(int)$item['quantity'];$item['unit_price']=(float)$item['unit_price'];$orders[$orderMap[(int)$item['order_id']]]['items'][]=$item;}
            if($this->tableExists('payments'))foreach($this->rows("SELECT order_id,method,amount,reference_code,created_at FROM payments WHERE order_id IN (".implode(',',$orderIds).") ORDER BY id") as $payment){$payment['amount']=(float)$payment['amount'];$orders[$orderMap[(int)$payment['order_id']]]['payments'][]=$payment;}
        }
        $points=$this->tableExists('loyalty_point_transactions')?$this->rows("SELECT id,booking_id,points_change,balance_after,transaction_type,description,created_at FROM loyalty_point_transactions WHERE user_id={$customerId} ORDER BY created_at DESC LIMIT 50"):array(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `loyalty_point_transactions`
        foreach($points as &$point){foreach(array('id','booking_id','points_change','balance_after') as $field)$point[$field]=(int)$point[$field];}unset($point);
        $theater=$theaterId>0?$this->row("SELECT id,name FROM theaters WHERE id={$theaterId} LIMIT 1"):null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        $statistics=array('booking_count'=>count($bookings),'ticket_count'=>0,'order_count'=>count($orders),'total_spent'=>0.0);
        foreach($bookings as $booking)$statistics['ticket_count']+=(int)$booking['ticket_count'];
        foreach($orders as $order)if($order['status']==='PAID')$statistics['total_spent']+=(float)$order['total_amount'];
        jsonResponse(array('success'=>true,'data'=>array('profile'=>$profile,'membership_card'=>$card,'statistics'=>$statistics,'orders'=>$orders,'bookings'=>$bookings,'points_history'=>$points,'scope'=>array('mode'=>$theaterId>0?'theater':'system','theater_id'=>$theaterId,'theater_name'=>$theater?$theater['name']:'Toàn hệ thống'),'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    /**
     * Read-only booking ledger backed by aurora_db.
     *
     * Operational accounts are always restricted to their assigned theater.
     * Quản lý tổng can inspect the whole system or explicitly select one theater.
     */
    public function cinemaBookingHistory()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!$role) jsonResponse(array('success'=>false,'message'=>'Phiên đăng nhập không hợp lệ.'),401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $theaterId = $role !== 'super_admin'
            ? $this->getCurrentTheaterId()
            : (isset($_GET['theater_id']) ? max(0, (int)$_GET['theater_id']) : 0);
        if ($role !== 'super_admin' && $theaterId < 1) {
            jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa được gán rạp phụ trách.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($role === 'super_admin' && $theaterId > 0 && !(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id={$theaterId}")) {
            jsonResponse(array('success'=>false,'message'=>'Cụm rạp được chọn không tồn tại trong aurora_db.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $timeline = isset($_GET['timeline']) ? strtolower(trim((string)$_GET['timeline'])) : 'all';
        if (!in_array($timeline,array('today','upcoming','past','all'),true)) $timeline = 'all';
        $where=array();
        if ($theaterId > 0) $where[] = 'sc.theater_id='.$theaterId;
        if ($timeline === 'today') $where[] = 'st.starts_at>=CURDATE() AND st.starts_at<DATE_ADD(CURDATE(),INTERVAL 1 DAY)';
        if ($timeline === 'upcoming') $where[] = 'st.starts_at>=DATE_ADD(CURDATE(),INTERVAL 1 DAY)';
        if ($timeline === 'past') $where[] = 'st.starts_at<CURDATE()';

        $from = !empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : '';
        $to = !empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : '';
        if ($from !== '' && $to !== '' && strcmp($from, $to) > 0) {
            jsonResponse(array('success'=>false,'message'=>'Khoảng ngày tra cứu không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($from !== '') $where[] = "st.starts_at>='".$this->db->real_escape_string($from)." 00:00:00'";
        if ($to !== '') $where[] = "st.starts_at<DATE_ADD('".$this->db->real_escape_string($to)." 00:00:00',INTERVAL 1 DAY)";

        $status = !empty($_GET['status']) ? strtoupper(trim((string)$_GET['status'])) : '';
        if (in_array($status,array('PENDING','PAID','CANCELLED','EXPIRED'),true)) $where[] = "b.status='".$this->db->real_escape_string($status)."'";
        $channel = !empty($_GET['channel']) ? strtoupper(trim((string)$_GET['channel'])) : '';
        if ($channel !== '') {
            $channelEsc = $this->db->real_escape_string($channel);
            $where[] = "EXISTS (SELECT 1 FROM orders channel_order WHERE channel_order.booking_id=b.id AND UPPER(channel_order.channel)='{$channelEsc}')";
        }
        $paymentMethod = !empty($_GET['payment_method']) ? strtoupper(trim((string)$_GET['payment_method'])) : '';
        if ($paymentMethod !== '') {
            $paymentEsc = $this->db->real_escape_string($paymentMethod);
            $where[] = "EXISTS (SELECT 1 FROM orders payment_order WHERE payment_order.booking_id=b.id AND UPPER(payment_order.payment_method)='{$paymentEsc}')";
        }
        $movieId = !empty($_GET['movie_id']) ? (int)$_GET['movie_id'] : 0;
        $screenId = !empty($_GET['screen_id']) ? (int)$_GET['screen_id'] : 0;
        if ($movieId > 0) $where[] = 'm.id='.$movieId;
        if ($screenId > 0) $where[] = 'sc.id='.$screenId;
        if (!empty($_GET['q']) && trim((string)$_GET['q']) !== '') {
            $q = $this->db->real_escape_string(trim((string)$_GET['q']));
            $where[] = "(b.booking_code LIKE '%{$q}%' OR u.full_name LIKE '%{$q}%' OR u.phone LIKE '%{$q}%' OR u.email LIKE '%{$q}%' OR m.title LIKE '%{$q}%' OR EXISTS (SELECT 1 FROM orders search_order WHERE search_order.booking_id=b.id AND search_order.order_code LIKE '%{$q}%'))";
        }

        $whereSql = count($where) ? implode(' AND ',$where) : '1=1';
        $allowedLimits = array(20,50,100);
        $requestedLimit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
        $limit = in_array($requestedLimit,$allowedLimits,true) ? $requestedLimit : 20;
        $page = isset($_GET['page']) ? max(1,(int)$_GET['page']) : 1;
        $offset = ($page-1)*$limit;
        $hasTickets = $this->tableExists('customer_booking_tickets');
        $hasRedemptions = $this->tableExists('pos_booking_redemptions');

        // Aggregate seats and issued tickets independently. Joining both detail
        // tables directly multiplies rows and previously over-counted used tickets.
        $ticketSelect = $hasTickets
            ? ',COALESCE(ticket_data.issued_ticket_count,0) issued_ticket_count,COALESCE(ticket_data.used_ticket_count,0) used_ticket_count'
            : ',0 issued_ticket_count,0 used_ticket_count';
        $ticketJoin = $hasTickets
            ? " LEFT JOIN (SELECT booking_id,COUNT(*) issued_ticket_count,SUM(CASE WHEN status='USED' THEN 1 ELSE 0 END) used_ticket_count FROM customer_booking_tickets GROUP BY booking_id) ticket_data ON ticket_data.booking_id=b.id"
            : '';
        $redemptionSelect = $hasRedemptions ? ',redemption_data.redeemed_at' : ',NULL redeemed_at';
        $redemptionJoin = $hasRedemptions
            ? ' LEFT JOIN (SELECT booking_id,MAX(redeemed_at) redeemed_at FROM pos_booking_redemptions GROUP BY booking_id) redemption_data ON redemption_data.booking_id=b.id'
            : '';
        $sort = isset($_GET['sort']) ? strtolower(trim((string)$_GET['sort'])) : '';
        $sortOptions = array(
            'showtime_asc'=>'st.starts_at ASC,b.created_at DESC,b.id DESC',
            'showtime_desc'=>'st.starts_at DESC,b.created_at DESC,b.id DESC',
            'created_desc'=>'b.created_at DESC,b.id DESC',
            'amount_desc'=>'b.total_amount DESC,b.created_at DESC,b.id DESC'
        );
        if (!isset($sortOptions[$sort])) $sort = $timeline === 'upcoming' ? 'showtime_asc' : 'showtime_desc';
        $orderBy = $sortOptions[$sort];

        $rows = $this->requiredRows("SELECT b.id,b.booking_code,b.total_amount,b.status,b.created_at,b.updated_at,
                u.id customer_id,u.full_name customer_name,u.email customer_email,u.phone customer_phone,
                st.id showtime_id,st.starts_at,st.ends_at,m.id movie_id,m.title movie_title,m.format movie_format,m.age_rating,
                sc.id screen_id,sc.name screen_name,t.id theater_id,t.name theater_name,
                COALESCE(seat_data.seats,'') seats,COALESCE(seat_data.ticket_count,0) ticket_count,
                o.order_code,o.channel,o.payment_method{$ticketSelect}{$redemptionSelect}
            FROM bookings b
            INNER JOIN users u ON u.id=b.user_id
            INNER JOIN showtimes st ON st.id=b.showtime_id
            INNER JOIN movies m ON m.id=st.movie_id
            INNER JOIN screens sc ON sc.id=st.screen_id
            INNER JOIN theaters t ON t.id=sc.theater_id
            LEFT JOIN (SELECT bs.booking_id,GROUP_CONCAT(CONCAT(se.seat_row,se.seat_number) ORDER BY se.seat_row,se.seat_number SEPARATOR ', ') seats,COUNT(*) ticket_count FROM booking_seats bs INNER JOIN seats se ON se.id=bs.seat_id GROUP BY bs.booking_id) seat_data ON seat_data.booking_id=b.id
            LEFT JOIN orders o ON o.id=(SELECT MAX(latest_order.id) FROM orders latest_order WHERE latest_order.booking_id=b.id)
            {$ticketJoin}{$redemptionJoin}
            WHERE {$whereSql}
            ORDER BY {$orderBy}
            LIMIT {$offset},{$limit}", 'Không thể tải danh sách lịch sử đặt vé từ aurora_db.');
        foreach ($rows as &$row) {
            foreach (array('id','customer_id','showtime_id','movie_id','screen_id','theater_id','ticket_count','issued_ticket_count','used_ticket_count') as $field) $row[$field]=(int)$row[$field];
            $row['total_amount']=(float)$row['total_amount'];
        }
        unset($row);

        $issuedTicketSummary = $hasTickets ? "COALESCE(SUM((SELECT COUNT(*) FROM customer_booking_tickets issued_summary WHERE issued_summary.booking_id=b.id)),0)" : '0';
        $usedTicketSummary = $hasTickets ? "COALESCE(SUM((SELECT COUNT(*) FROM customer_booking_tickets used_summary WHERE used_summary.booking_id=b.id AND used_summary.status='USED')),0)" : '0';
        $summary = $this->requiredRow("SELECT COUNT(*) booking_count,
                COALESCE(SUM((SELECT COUNT(*) FROM booking_seats summary_seats WHERE summary_seats.booking_id=b.id)),0) ticket_count,
                COALESCE(SUM(CASE WHEN b.status='PAID' THEN b.total_amount ELSE 0 END),0) revenue,
                COALESCE(AVG(CASE WHEN b.status='PAID' THEN b.total_amount ELSE NULL END),0) average_paid_value,
                COALESCE(SUM(CASE WHEN b.status='PAID' THEN 1 ELSE 0 END),0) paid_count,
                COALESCE(SUM(CASE WHEN b.status='PENDING' THEN 1 ELSE 0 END),0) pending_count,
                COALESCE(SUM(CASE WHEN b.status IN ('CANCELLED','EXPIRED') THEN 1 ELSE 0 END),0) cancelled_count,
                {$issuedTicketSummary} issued_ticket_count,
                {$usedTicketSummary} used_ticket_count
            FROM bookings b
            INNER JOIN users u ON u.id=b.user_id
            INNER JOIN showtimes st ON st.id=b.showtime_id
            INNER JOIN movies m ON m.id=st.movie_id
            INNER JOIN screens sc ON sc.id=st.screen_id
            WHERE {$whereSql}", 'Không thể tổng hợp lịch sử đặt vé từ aurora_db.');
        foreach (array('booking_count','ticket_count','paid_count','pending_count','cancelled_count','issued_ticket_count','used_ticket_count') as $field) $summary[$field]=(int)$summary[$field];
        $summary['revenue']=(float)$summary['revenue'];
        $summary['average_paid_value']=(float)$summary['average_paid_value'];

        $scopeWhere = $theaterId > 0 ? ' WHERE sc.theater_id='.$theaterId : '';
        $movies = $this->requiredRows("SELECT DISTINCT m.id,m.title FROM movies m INNER JOIN showtimes st ON st.movie_id=m.id INNER JOIN screens sc ON sc.id=st.screen_id{$scopeWhere} ORDER BY m.title", 'Không thể tải bộ lọc phim.');
        $screens = $this->requiredRows("SELECT sc.id,sc.name,sc.theater_id,t.name theater_name FROM screens sc INNER JOIN theaters t ON t.id=sc.theater_id".($theaterId>0?' WHERE sc.theater_id='.$theaterId:'')." ORDER BY t.name,sc.name", 'Không thể tải bộ lọc phòng chiếu.');
        $theaters = $role === 'super_admin' ? $this->requiredRows('SELECT id,name,city FROM theaters ORDER BY name', 'Không thể tải danh sách cụm rạp.') : array();
        $orderScopeJoin = $theaterId > 0
            ? ' INNER JOIN bookings filter_booking ON filter_booking.id=filter_order.booking_id INNER JOIN showtimes filter_showtime ON filter_showtime.id=filter_booking.showtime_id INNER JOIN screens filter_screen ON filter_screen.id=filter_showtime.screen_id AND filter_screen.theater_id='.$theaterId
            : '';
        $channels = $this->requiredRows("SELECT DISTINCT UPPER(filter_order.channel) value FROM orders filter_order{$orderScopeJoin} WHERE filter_order.channel<>'' ORDER BY value", 'Không thể tải bộ lọc kênh bán.');
        $paymentMethods = $this->requiredRows("SELECT DISTINCT UPPER(filter_order.payment_method) value FROM orders filter_order{$orderScopeJoin} WHERE filter_order.payment_method<>'' ORDER BY value", 'Không thể tải bộ lọc thanh toán.');
        foreach ($movies as &$item) $item['id']=(int)$item['id'];
        unset($item);
        foreach ($screens as &$item) { $item['id']=(int)$item['id']; $item['theater_id']=(int)$item['theater_id']; }
        unset($item);
        foreach ($theaters as &$item) $item['id']=(int)$item['id'];
        unset($item);

        $theater = $theaterId>0 ? $this->requiredRow("SELECT id,name FROM theaters WHERE id={$theaterId} LIMIT 1", 'Không thể xác định cụm rạp.') : null;
        jsonResponse(array('success'=>true,'data'=>array(
            'bookings'=>$rows,
            'summary'=>$summary,
            'pagination'=>array('page'=>$page,'limit'=>$limit,'total'=>$summary['booking_count'],'pages'=>max(1,(int)ceil($summary['booking_count']/$limit))),
            'filters'=>array('movies'=>$movies,'screens'=>$screens,'theaters'=>$theaters,'channels'=>$channels,'payment_methods'=>$paymentMethods),
            'timeline'=>$timeline,
            'sort'=>$sort,
            'scope'=>array('mode'=>$theaterId>0?'theater':'system','theater_id'=>$theaterId,'theater_name'=>$theater?$theater['name']:'Toàn hệ thống','can_filter_theater'=>$role==='super_admin'),
            'generated_at'=>date('Y-m-d H:i:s'),
            'source'=>'aurora_db'
        )));
    }

    public function cinemaBookingDetail()
    {
        requireAdmin();
        $role=$this->getCurrentRole();
        if(!$role)jsonResponse(array('success'=>false,'message'=>'Phiên đăng nhập không hợp lệ.'),401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $bookingId=isset($_GET['id'])?(int)$_GET['id']:0;if($bookingId<1)jsonResponse(array('success'=>false,'message'=>'Mã booking không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $theaterId=$role!=='super_admin'?$this->getCurrentTheaterId():(isset($_GET['theater_id'])?(int)$_GET['theater_id']:0);
        if($role!=='super_admin'&&$theaterId<1)jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa được gán rạp.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $scope=$theaterId>0?' AND sc.theater_id='.$theaterId:'';
        $booking=$this->requiredRow("SELECT b.id,b.booking_code,b.total_amount,b.status,b.created_at,b.updated_at,u.id customer_id,u.full_name customer_name,u.username customer_username,u.email customer_email,u.phone customer_phone,u.membership_level,u.points,st.id showtime_id,st.starts_at,st.ends_at,m.id movie_id,m.title movie_title,m.format movie_format,m.age_rating,m.duration_minutes,sc.id screen_id,sc.name screen_name,t.id theater_id,t.name theater_name,t.address theater_address,t.city theater_city FROM bookings b INNER JOIN users u ON u.id=b.user_id INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN movies m ON m.id=st.movie_id INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN theaters t ON t.id=sc.theater_id WHERE b.id={$bookingId}{$scope} LIMIT 1", 'Không thể tải thông tin booking từ aurora_db.');
        if(!$booking)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy booking trong phạm vi rạp của bạn.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        foreach(array('id','customer_id','points','showtime_id','movie_id','screen_id','theater_id','duration_minutes') as $field)$booking[$field]=(int)$booking[$field];$booking['total_amount']=(float)$booking['total_amount'];
        $ticketJoin=$this->tableExists('customer_booking_tickets')?' LEFT JOIN customer_booking_tickets cbt ON cbt.booking_seat_id=bs.id':'';
        $ticketFields=$this->tableExists('customer_booking_tickets')?',cbt.ticket_code,cbt.status ticket_status,cbt.issued_at,cbt.checked_in_at':",NULL ticket_code,CASE WHEN b.status='PAID' THEN 'VALID' ELSE 'CANCELLED' END ticket_status,NULL issued_at,NULL checked_in_at";
        $tickets=$this->requiredRows("SELECT bs.id booking_seat_id,bs.price,se.id seat_id,se.seat_row,se.seat_number,se.seat_type{$ticketFields} FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN seats se ON se.id=bs.seat_id{$ticketJoin} WHERE bs.booking_id={$bookingId} ORDER BY se.seat_row,se.seat_number", 'Không thể tải danh sách vé và ghế từ aurora_db.');
        foreach($tickets as &$ticket){foreach(array('booking_seat_id','seat_id') as $field)$ticket[$field]=(int)$ticket[$field];$ticket['price']=(float)$ticket['price'];}unset($ticket);
        $voucherField=$this->columnExists('orders','voucher_code')?'voucher_code':'NULL voucher_code';
        $order=$this->requiredRow("SELECT id,order_code,channel,subtotal,discount_amount,{$voucherField},total_amount,payment_method,amount_received,change_amount,status,created_at FROM orders WHERE booking_id={$bookingId} ORDER BY id DESC LIMIT 1", 'Không thể tải hóa đơn của booking từ aurora_db.');
        $items=array();$payments=array();if($order){$orderId=(int)$order['id'];foreach(array('id') as $field)$order[$field]=(int)$order[$field];foreach(array('subtotal','discount_amount','total_amount','amount_received','change_amount') as $field)$order[$field]=(float)$order[$field];$items=$this->requiredRows("SELECT item_type,item_code,item_name,quantity,unit_price FROM order_items WHERE order_id={$orderId} ORDER BY id", 'Không thể tải chi tiết hóa đơn từ aurora_db.');foreach($items as &$item){$item['quantity']=(int)$item['quantity'];$item['unit_price']=(float)$item['unit_price'];}unset($item);if($this->tableExists('payments')){$payments=$this->requiredRows("SELECT method,amount,reference_code,created_at FROM payments WHERE order_id={$orderId} ORDER BY id", 'Không thể tải giao dịch thanh toán từ aurora_db.');foreach($payments as &$payment)$payment['amount']=(float)$payment['amount'];unset($payment);}}
        $concessions=$this->tableExists('booking_concessions')?$this->requiredRows("SELECT item_code,item_name,quantity,unit_price FROM booking_concessions WHERE booking_id={$bookingId} ORDER BY id", 'Không thể tải sản phẩm đi kèm từ aurora_db.'):array();foreach($concessions as &$item){$item['quantity']=(int)$item['quantity'];$item['unit_price']=(float)$item['unit_price'];}unset($item);
        $redemption=$this->tableExists('pos_booking_redemptions')?$this->requiredRow("SELECT redeemed_at,note FROM pos_booking_redemptions WHERE booking_id={$bookingId} ORDER BY redeemed_at DESC LIMIT 1", 'Không thể tải trạng thái đổi vé từ aurora_db.'):null;
        if ($order) {
            $booking['order_code']=$order['order_code'];
            $booking['channel']=$order['channel'];
            $booking['payment_method']=$order['payment_method'];
        }
        jsonResponse(array('success'=>true,'data'=>array('booking'=>$booking,'tickets'=>$tickets,'order'=>$order,'items'=>$items,'payments'=>$payments,'concessions'=>$concessions,'redemption'=>$redemption,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function updateIdentityStatus()
    {
        requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được cập nhật trạng thái tài khoản toàn hệ thống.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $input=requestJson();$system=isset($input['system'])?strtolower(trim((string)$input['system'])):'';$id=isset($input['id'])?(int)$input['id']:0;$status=isset($input['status'])?strtolower(trim((string)$input['status'])):'';
        if($id<1||!in_array($system,array('tms','ems'),true))jsonResponse(array('success'=>false,'message'=>'POS và Customer là tài khoản cố định; Quản lý tổng chỉ được xem, không được thay đổi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($system==='tms'){
            if(!in_array($status,array('active','locked','inactive'),true))jsonResponse(array('success'=>false,'message'=>'Trạng thái TMS không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $account=$this->row("SELECT role FROM users WHERE id={$id} AND role<>'customer' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
            if(!$account)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy tài khoản TMS.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($account['role'],array('cinema_admin','supervisor','accounting','marketing_manager'),true))jsonResponse(array('success'=>false,'message'=>'Tài khoản Quản lý tổng là tài khoản cố định và không thể thay đổi tại danh bạ.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $statusEsc=$this->db->real_escape_string($status);if(!$this->db->query("UPDATE users SET status='{$statusEsc}',updated_at=NOW() WHERE id={$id}"))jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật tài khoản TMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }else{
            if(!in_array($status,array('active','leave','inactive'),true))jsonResponse(array('success'=>false,'message'=>'Trạng thái EMS không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!(int)$this->scalar("SELECT COUNT(*) FROM ems_users WHERE id={$id} AND role='manager'"))jsonResponse(array('success'=>false,'message'=>'Chỉ tài khoản Quản lý nhân sự EMS do Quản lý tổng cấp mới có thể thay đổi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $statusEsc=$this->db->real_escape_string($status);if(!$this->db->query("UPDATE ems_users SET status='{$statusEsc}',updated_at=NOW() WHERE id={$id}"))jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật tài khoản EMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        writeTmsAuditLog($this->db,'identity.status_updated','Cập nhật trạng thái tài khoản '.$system.' #'.$id.' thành '.$status.'.',array('module'=>'accounts','entity_type'=>$system.'_account','entity_id'=>(string)$id,'severity'=>'success','metadata'=>array('system'=>$system,'status'=>$status)));
        jsonResponse(array('success'=>true,'message'=>'Đã cập nhật trạng thái tài khoản trong aurora_db.','data'=>array('system'=>$system,'id'=>$id,'status'=>$status))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function saveEmsManagerAccount($input, $id)
    {
        if (!$this->tableExists('ems_users')) jsonResponse(array('success'=>false,'message'=>'Bảng ems_users chưa tồn tại trong aurora_db.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $staffCode=isset($input['username'])?strtoupper(trim((string)$input['username'])):'';
        $fullName=isset($input['full_name'])?trim((string)$input['full_name']):'';
        $email=isset($input['email'])?strtolower(trim((string)$input['email'])):'';
        $phone=isset($input['phone'])?preg_replace('/[\s.\-]+/','',trim((string)$input['phone'])):'';
        $department=isset($input['department'])?trim((string)$input['department']):'Quản lý Đào tạo & Nhân sự';
        $password=isset($input['password'])?trim((string)$input['password']):'';
        $status=isset($input['status'])?strtolower(trim((string)$input['status'])):'active';
        if(!preg_match('/^[A-Z0-9._-]{3,50}$/',$staffCode))jsonResponse(array('success'=>false,'message'=>'Mã nhân sự EMS gồm 3–50 ký tự: chữ, số, dấu chấm, gạch dưới hoặc gạch ngang.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(strlen($fullName)<2||strlen($fullName)>120)jsonResponse(array('success'=>false,'message'=>'Họ tên Quản lý nhân sự phải có từ 2 đến 120 ký tự.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(!filter_var($email,FILTER_VALIDATE_EMAIL))jsonResponse(array('success'=>false,'message'=>'Email công việc EMS không đúng định dạng.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($phone!==''&&!preg_match('/^(?:\+84|0)[0-9]{9,10}$/',$phone))jsonResponse(array('success'=>false,'message'=>'Số điện thoại EMS không hợp lệ.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($department===''||strlen($department)>255)jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập phòng ban EMS hợp lệ.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(!in_array($status,array('active','leave','inactive'),true))jsonResponse(array('success'=>false,'message'=>'Trạng thái EMS không hợp lệ.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(!$id&&strlen($password)<6)jsonResponse(array('success'=>false,'message'=>'Mật khẩu khởi tạo EMS cần có ít nhất 6 ký tự.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($password!==''&&strlen($password)<6)jsonResponse(array('success'=>false,'message'=>'Mật khẩu EMS mới cần có ít nhất 6 ký tự.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $codeEsc=$this->db->real_escape_string($staffCode);$nameEsc=$this->db->real_escape_string($fullName);$emailEsc=$this->db->real_escape_string($email);$phoneEsc=$this->db->real_escape_string($phone);$departmentEsc=$this->db->real_escape_string($department);$statusEsc=$this->db->real_escape_string($status);
        if((int)$this->scalar("SELECT COUNT(*) FROM ems_users WHERE LOWER(email)=LOWER('{$emailEsc}')".($id?' AND id<>'.$id:'').""))jsonResponse(array('success'=>false,'message'=>'Email đã được sử dụng trong EMS.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if((int)$this->scalar("SELECT COUNT(*) FROM ems_users WHERE UPPER(staff_code)=UPPER('{$codeEsc}')".($id?' AND id<>'.$id:'').""))jsonResponse(array('success'=>false,'message'=>'Mã nhân sự EMS đã tồn tại.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($id){
            $existing=$this->row("SELECT id,role FROM ems_users WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            if(!$existing)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy tài khoản EMS.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($existing['role']!=='manager')jsonResponse(array('success'=>false,'message'=>'Nhân viên EMS là tài khoản cố định; Quản lý tổng không được thay đổi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $passwordSql='';if($password!==''){$hash=function_exists('password_hash')?password_hash($password,PASSWORD_BCRYPT):crypt($password);$passwordSql=",password='".$this->db->real_escape_string($hash)."'";}
            if(!$this->db->query("UPDATE ems_users SET name='{$nameEsc}',email='{$emailEsc}',phone='{$phoneEsc}',department='{$departmentEsc}',status='{$statusEsc}'{$passwordSql},updated_at=NOW() WHERE id={$id} AND role='manager'"))jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật Quản lý nhân sự EMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,'identity.ems_manager_updated','Cập nhật tài khoản Quản lý nhân sự EMS '.$staffCode.'.',array('module'=>'accounts','entity_type'=>'ems_account','entity_id'=>(string)$id,'severity'=>'success'));
            jsonResponse(array('success'=>true,'message'=>'Đã cập nhật tài khoản Quản lý nhân sự trong aurora_db.','data'=>$this->row("SELECT id,staff_code username,name full_name,email,phone,role,department,status,updated_at FROM ems_users WHERE id={$id}"))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $hash=function_exists('password_hash')?password_hash($password,PASSWORD_BCRYPT):crypt($password);$hashEsc=$this->db->real_escape_string($hash); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
        if(!$this->db->query("INSERT INTO ems_users (staff_code,name,email,password,role,department,phone,join_date,status,performance_score,created_at,updated_at) VALUES ('{$codeEsc}','{$nameEsc}','{$emailEsc}','{$hashEsc}','manager','{$departmentEsc}','{$phoneEsc}',CURDATE(),'{$statusEsc}',90,NOW(),NOW())"))jsonResponse(array('success'=>false,'message'=>'Không thể tạo Quản lý nhân sự EMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $newId=(int)$this->db->insert_id;
        writeTmsAuditLog($this->db,'identity.ems_manager_created','Tạo tài khoản Quản lý nhân sự EMS '.$staffCode.'.',array('module'=>'accounts','entity_type'=>'ems_account','entity_id'=>(string)$newId,'severity'=>'success'));
        jsonResponse(array('success'=>true,'message'=>'Đã tạo tài khoản Quản lý nhân sự EMS trong aurora_db.','data'=>$this->row("SELECT id,staff_code username,name full_name,email,phone,role,department,status,created_at FROM ems_users WHERE id={$newId}")),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function accountTheaters()
    {
        requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') {
            jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được tải danh sách rạp để cấp tài khoản.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $theaters = $this->requiredRows(
            'SELECT id,name,city,status FROM theaters ORDER BY name ASC,id ASC',
            'Không thể tải danh sách rạp từ aurora_db.'
        );
        foreach ($theaters as &$theater) {
            $theater['id'] = (int)$theater['id'];
        }
        unset($theater);

        jsonResponse(array('success'=>true,'data'=>$theaters,'source'=>'aurora_db')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function saveUser()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if ($role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Đặc quyền tạo và phân quyền tài khoản TMS chỉ dành cho Quản lý tổng.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        $system=isset($input['system'])?strtolower(trim((string)$input['system'])):'tms';
        if($system==='ems')$this->saveEmsManagerAccount($input,$id);
        if($system!=='tms')jsonResponse(array('success'=>false,'message'=>'Quản lý tổng chỉ được tạo tài khoản quản trị TMS hoặc Quản lý nhân sự EMS.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $username = isset($input['username']) ? trim((string)$input['username']) : '';
        $fullName = isset($input['full_name']) ? trim((string)$input['full_name']) : '';
        $phone = isset($input['phone']) ? trim((string)$input['phone']) : '';
        $email = isset($input['email']) ? trim((string)$input['email']) : '';
        $theaterId = isset($input['theater_id']) ? (int)$input['theater_id'] : 0;
        $userRole = isset($input['role']) ? self::normalizeRole($input['role']) : 'cinema_admin';
        if (!in_array($userRole, array('cinema_admin', 'supervisor', 'accounting', 'marketing_manager'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Quản lý tổng chỉ được cấp các vai trò Quản lý rạp, Giám sát ca, Kế toán hoặc Marketing.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $allowedStatuses = array('active', 'inactive', 'locked');
        $statusProvided = array_key_exists('status', $input);
        $status = $statusProvided ? $input['status'] : ($id > 0 ? null : 'active');
        $password = isset($input['password']) ? trim((string)$input['password']) : '';

        if ($userRole === '') $userRole = 'cinema_admin';
        if ($statusProvided && !in_array($status, $allowedStatuses, true)) {
            jsonResponse(array('success' => false, 'message' => 'Trạng thái tài khoản không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($username === '' || $fullName === '' || $email === '') {
            jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập tên đăng nhập, họ tên và email công việc.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($username !== '' && !preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) jsonResponse(array('success' => false, 'message' => 'Tên đăng nhập gồm 3–60 ký tự: chữ, số, dấu chấm, gạch dưới hoặc gạch ngang.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (strlen($fullName) < 2 || strlen($fullName) > 120) jsonResponse(array('success' => false, 'message' => 'Họ tên nhân sự phải có từ 2 đến 120 ký tự.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) jsonResponse(array('success' => false, 'message' => 'Email công việc không đúng định dạng.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $phone = preg_replace('/[\s.\-]+/', '', $phone);
        if ($phone !== '' && !preg_match('/^(?:\+84|0)[0-9]{9,10}$/', $phone)) jsonResponse(array('success' => false, 'message' => 'Số điện thoại phải bắt đầu bằng 0 hoặc +84 và có độ dài hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!$id && strlen($password) < 6) jsonResponse(array('success' => false, 'message' => 'Mật khẩu khởi tạo cần có ít nhất 6 ký tự.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($password !== '' && strlen($password) < 6) jsonResponse(array('success' => false, 'message' => 'Mật khẩu mới cần có ít nhất 6 ký tự.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (in_array($userRole, array('cinema_admin', 'supervisor'), true) && !$theaterId) jsonResponse(array('success' => false, 'message' => 'Vui lòng chỉ định rạp phụ trách cho vai trò này.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($theaterId > 0 && !(int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE id=".$theaterId)) jsonResponse(array('success' => false, 'message' => 'Rạp được chọn không tồn tại trong Aurora DB.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $fnEsc = $this->db->real_escape_string($fullName);
        $phEsc = $this->db->real_escape_string($phone);
        $emEsc = $this->db->real_escape_string($email);
        $theaterSql = $theaterId > 0 ? (string)$theaterId : 'NULL';
        $rlEsc = $this->db->real_escape_string($userRole);
        $duplicateEmailId = (int)$this->scalar("SELECT id FROM users WHERE LOWER(email)=LOWER('{$emEsc}')".($id > 0 ? ' AND id<>'.$id : '')." LIMIT 1");
        if ($duplicateEmailId > 0) jsonResponse(array('success' => false, 'message' => 'Email này đã được sử dụng bởi một tài khoản khác trong aurora_db.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        if ($id > 0) {
            $existingUser = $this->row("SELECT status, role FROM users WHERE id = " . $id); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
            if (!$existingUser) jsonResponse(array('success' => false, 'message' => 'Tài khoản không tồn tại trong Aurora DB.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if (!in_array($existingUser['role'],array('cinema_admin','supervisor','accounting','marketing_manager'),true)) jsonResponse(array('success' => false, 'message' => 'Tài khoản này là tài khoản cố định và không thể thay đổi tại chức năng phân quyền.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($status === null) {
                $status = $existingUser['status'];
            }
            $stEsc = $this->db->real_escape_string($status);
            if (!empty($_SESSION['tms_user']['id']) && (int)$_SESSION['tms_user']['id'] === $id && $status !== 'active') jsonResponse(array('success' => false, 'message' => 'Không thể khóa tài khoản đang đăng nhập.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($password !== '') {
                $hash = function_exists('password_hash') ? password_hash($password, PASSWORD_BCRYPT) : crypt($password); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
                $hashEsc = $this->db->real_escape_string($hash);
                $updated = $this->db->query("UPDATE users SET full_name = '{$fnEsc}', phone = '{$phEsc}', email = '{$emEsc}', theater_id = {$theaterSql}, role = '{$rlEsc}', status = '{$stEsc}', password_hash = '{$hashEsc}', updated_at = NOW() WHERE id = " . $id); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            } else {
                $updated = $this->db->query("UPDATE users SET full_name = '{$fnEsc}', phone = '{$phEsc}', email = '{$emEsc}', theater_id = {$theaterSql}, role = '{$rlEsc}', status = '{$stEsc}', updated_at = NOW() WHERE id = " . $id); // Cập nhật dữ liệu (UPDATE) trên bảng `users`
            }
            if (!$updated) jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật tài khoản: '.$this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->logUserManagementActivity($id, 'updated', 'Cập nhật hồ sơ, vai trò, rạp phụ trách hoặc trạng thái tài khoản.');
            $saved = $this->row("SELECT u.id,u.username,u.full_name,u.phone,u.email,u.theater_id,u.role,u.status,u.updated_at,t.name theater_name FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id=".$id." LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
            jsonResponse(array('success' => true, 'message' => 'Đã cập nhật tài khoản và phân quyền trong Aurora DB.', 'data' => $saved)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        } else {
            $stEsc = $this->db->real_escape_string($status);
            // Check username unique
            $uEsc = $this->db->real_escape_string($username);
            $check = $this->rows("SELECT id FROM users WHERE username = '{$uEsc}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
            if ($check) {
                jsonResponse(array('success' => false, 'message' => 'Tên đăng nhập đã tồn tại trong hệ thống.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $pwdToUse = $password;
            $hash = function_exists('password_hash') ? password_hash($pwdToUse, PASSWORD_BCRYPT) : crypt($pwdToUse); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $hashEsc = $this->db->real_escape_string($hash);
            if (!$this->db->query("INSERT INTO users (username, password_hash, full_name, phone, email, theater_id, role, status) VALUES ('{$uEsc}', '{$hashEsc}', '{$fnEsc}', '{$phEsc}', '{$emEsc}', {$theaterSql}, '{$rlEsc}', '{$stEsc}')")) jsonResponse(array('success' => false, 'message' => 'Không thể tạo tài khoản: '.$this->db->error), 500); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $newId = (int)$this->db->insert_id;
            $this->logUserManagementActivity($newId, 'created', 'Tạo tài khoản, gán vai trò '.$userRole.' và phạm vi rạp '.($theaterId > 0 ? '#'.$theaterId : 'toàn hệ thống').'.');
            $saved = $this->row("SELECT u.id,u.username,u.full_name,u.phone,u.email,u.theater_id,u.role,u.status,u.created_at,t.name theater_name FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id=".$newId." LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
            jsonResponse(array('success' => true, 'message' => 'Đã tạo tài khoản và gán quyền trong Aurora DB.', 'data' => $saved), 201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    public function updateCustomerStatus()
    {
        requireAdmin();
        if ($this->getCurrentRole() !== 'super_admin') jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền thay đổi trạng thái customer.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $input = requestJson();
        $id = isset($input['id']) ? (int)$input['id'] : 0;
        $status = isset($input['status']) ? trim((string)$input['status']) : '';
        if ($id < 1 || !in_array($status, array('active', 'locked', 'inactive'), true)) jsonResponse(array('success' => false, 'message' => 'Dữ liệu trạng thái customer không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $customer = $this->row("SELECT id, full_name, role FROM users WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        if (!$customer || $customer['role'] !== 'customer') jsonResponse(array('success' => false, 'message' => 'Không tìm thấy tài khoản customer trong Aurora DB.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $statusEsc = $this->db->real_escape_string($status);
        if (!$this->db->query("UPDATE users SET status='{$statusEsc}', updated_at=NOW() WHERE id={$id} AND role='customer'")) jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật trạng thái customer: '.$this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->logUserManagementActivity($id, 'customer_status_updated', 'Cập nhật trạng thái customer thành '.$status.'.');
        writeTmsAuditLog($this->db, 'customer.status_updated', 'Cập nhật trạng thái customer '.$customer['full_name'].' thành '.$status.'.', array('module'=>'customers','entity_type'=>'customer','entity_id'=>(string)$id,'severity'=>'success','metadata'=>array('status'=>$status)));
        jsonResponse(array('success' => true, 'message' => $status === 'active' ? 'Đã mở lại quyền truy cập của customer.' : 'Đã hạn chế quyền truy cập của customer.', 'data' => array('id'=>$id, 'status'=>$status))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function deleteUser()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if ($role !== 'super_admin') {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng mới có quyền xóa tài khoản TMS.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        if (!$id) {
            jsonResponse(array('success' => false, 'message' => 'Thiếu ID người dùng cần xóa.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        // Không cho phép tự xóa tài khoản của chính mình
        if (!empty($_SESSION['tms_user']['id']) && (int)$_SESSION['tms_user']['id'] === $id) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không thể tự xóa tài khoản đang đăng nhập.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        // Lấy thông tin tài khoản trước khi xóa để ghi nhật ký
        $userRow = $this->row("SELECT id, username, full_name, role FROM users WHERE id = {$id}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        if (!$userRow) {
            jsonResponse(array('success' => false, 'message' => 'Tài khoản không tồn tại trong Aurora DB.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if (!in_array($userRow['role'],array('cinema_admin','supervisor','accounting','marketing_manager'),true)) {
            jsonResponse(array('success' => false, 'message' => 'Tài khoản này là tài khoản cố định và không được phép xóa tại danh bạ.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        // Dọn dẹp an toàn các bảng liên quan để tránh lỗi Foreign Key
        $this->db->query("DELETE FROM oauth_accounts WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `oauth_accounts`
        $this->db->query("UPDATE oauth_login_attempts SET user_id = NULL WHERE user_id = {$id}"); // Cập nhật dữ liệu (UPDATE) trên bảng `oauth_login_attempts`
        $this->db->query("DELETE FROM tms_user_activity_logs WHERE target_user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `tms_user_activity_logs`
        $this->db->query("DELETE FROM loyalty_point_transactions WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `loyalty_point_transactions`
        $this->db->query("DELETE FROM customer_ticket_price_views WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_ticket_price_views`
        $this->db->query("DELETE FROM movie_search_logs WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `movie_search_logs`
        $this->db->query("DELETE FROM customer_home_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_home_events`
        $this->db->query("DELETE FROM customer_movie_catalog_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_movie_catalog_events`
        $this->db->query("DELETE FROM customer_schedule_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_schedule_events`
        $this->db->query("DELETE FROM customer_theater_detail_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_theater_detail_events`
        $this->db->query("DELETE FROM customer_theater_schedule_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `customer_theater_schedule_events`
        $this->db->query("DELETE FROM pos_login_events WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `pos_login_events`
        $this->db->query("DELETE FROM pos_shifts WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `pos_shifts`
        $this->db->query("DELETE FROM seat_holds WHERE user_id = {$id}"); // Xóa bản ghi (DELETE) khỏi bảng `seat_holds`
        $this->db->query("UPDATE refunds SET requested_by = NULL WHERE requested_by = {$id}"); // Cập nhật dữ liệu (UPDATE) trên bảng `refunds`
        $this->db->query("UPDATE orders SET customer_id = 0 WHERE customer_id = {$id}"); // Cập nhật dữ liệu (UPDATE) trên bảng `orders`
        $this->db->query("UPDATE transactions SET customer_id = NULL WHERE customer_id = {$id}"); // Cập nhật dữ liệu (UPDATE) trên bảng `transactions`

        // Xử lý booking ghế và combo nếu có
        $bookings = $this->rows("SELECT id FROM bookings WHERE user_id = {$id}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `bookings`
        if (!empty($bookings)) {
            $bIds = array();
            foreach ($bookings as $b) {
                $bIds[] = (int)$b['id'];
            }
            $bIdList = implode(',', $bIds);
            if ($bIdList !== '') {
                $this->db->query("UPDATE orders SET booking_id = 0 WHERE booking_id IN ({$bIdList})"); // Cập nhật dữ liệu (UPDATE) trên bảng `orders`
                $this->db->query("DELETE FROM booking_seats WHERE booking_id IN ({$bIdList})"); // Xóa bản ghi (DELETE) khỏi bảng `booking_seats`
                $this->db->query("DELETE FROM booking_concessions WHERE booking_id IN ({$bIdList})"); // Xóa bản ghi (DELETE) khỏi bảng `booking_concessions`
                $this->db->query("DELETE FROM bookings WHERE id IN ({$bIdList})"); // Xóa bản ghi (DELETE) khỏi bảng `bookings`
            }
        }

        $deleted = $this->db->query("DELETE FROM users WHERE id = " . $id); // Xóa bản ghi (DELETE) khỏi bảng `users`
        if (!$deleted) {
            jsonResponse(array('success' => false, 'message' => 'Không thể xóa tài khoản trong Aurora DB: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $this->logUserManagementActivity($id, 'deleted', "Quản lý tổng đã xóa vĩnh viễn tài khoản @{$userRow['username']} ({$userRow['full_name']}) khỏi Aurora DB.");
        jsonResponse(array('success' => true, 'message' => "Đã xóa vĩnh viễn tài khoản {$userRow['full_name']} (@{$userRow['username']}) khỏi Aurora DB.")); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // ========================================================
    // GIAO DỊCH & HOÀN TIỀN (TRANSACTIONS & REFUNDS)
    // ========================================================

    public function transactions()
    {
        $rows = $this->rows("SELECT t.*, c.full_name customer_name, c.phone customer_phone FROM transactions t LEFT JOIN customers c ON c.id=t.customer_id ORDER BY t.id DESC LIMIT 100"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `transactions`
        // Nếu bảng transactions chưa có dữ liệu, hệ thống trả về danh sách trống.
        if (empty($rows)) {
            $rows = array();
        }
        jsonResponse(array('success' => true, 'data' => $rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function createTransaction()
    {
        requireAdmin();
        $input = requestJson();
        $code = isset($input['transaction_code']) ? trim((string)$input['transaction_code']) : ('TXN-' . date('ymdHis') . rand(10, 99));
        $customer = isset($input['customer_id']) && $input['customer_id'] !== '' ? (int)$input['customer_id'] : null;
        $channel = isset($input['channel']) ? $input['channel'] : 'pos';
        $amount = isset($input['amount']) ? (float)$input['amount'] : 0;
        $method = isset($input['payment_method']) ? $input['payment_method'] : 'cash';
        if ($amount < 0 || !in_array($channel, array('pos', 'website', 'ota'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Dữ liệu giao dịch không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        // Kiểm tra code trùng
        $codeEsc = $this->db->real_escape_string($code);
        $exist = $this->rows("SELECT id FROM transactions WHERE transaction_code = '{$codeEsc}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `transactions`
        if ($exist) {
            $code = $code . '-' . rand(100, 999);
            $codeEsc = $this->db->real_escape_string($code);
        }
        $custVal = $customer ? $customer : 'NULL';
        $channelEsc = $this->db->real_escape_string($channel);
        $methodEsc = $this->db->real_escape_string($method);
        $this->db->query("INSERT INTO transactions (transaction_code, customer_id, channel, amount, payment_method, status) VALUES ('{$codeEsc}', {$custVal}, '{$channelEsc}', {$amount}, '{$methodEsc}', 'paid')"); // Thêm bản ghi mới (INSERT) vào bảng `transactions`
        if ($this->db->error) {
            jsonResponse(array('success' => false, 'message' => 'Lỗi tạo giao dịch: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        // Ghi audit log
        $userInfo = isset($_SESSION['tms_user']) ? $_SESSION['tms_user'] : array('username' => 'system', 'role' => 'system');
        $uname = isset($userInfo['username']) ? $this->db->real_escape_string($userInfo['username']) : 'system';
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';
        $ipEsc = $this->db->real_escape_string($ip);
        $this->db->query("INSERT INTO audit_logs (username, action, details, ip_address) VALUES ('{$uname}', 'CREATE_TRANSACTION', 'Tạo giao dịch {$codeEsc} - {$amount} VND', '{$ipEsc}')"); // Thêm bản ghi mới (INSERT) vào bảng `audit_logs`
        jsonResponse(array('success' => true, 'message' => 'Đã tạo giao dịch.', 'data' => array('id' => $this->db->insert_id, 'transaction_code' => $code)), 201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function refunds()
    {
        $rows = $this->rows("SELECT * FROM refunds ORDER BY id DESC LIMIT 100"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `refunds`
        jsonResponse(array('success' => true, 'data' => $rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function updateRefund()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        $input = requestJson();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        $status = isset($input['status']) ? $input['status'] : '';

        if ($id <= 0) {
            $transactionCode = isset($input['transaction_code']) ? trim((string)$input['transaction_code']) : ('TXN-' . time());
            $transaction = $this->rows("SELECT id, customer_id, amount FROM transactions WHERE transaction_code = '{$this->db->real_escape_string($transactionCode)}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `transactions`
            if (!$transaction) {
                jsonResponse(array('success' => false, 'message' => 'Không tìm thấy giao dịch để hoàn trả.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $amount = isset($input['amount']) ? (float)$input['amount'] : (float)$transaction[0]['amount'];
            $reason = isset($input['reason']) ? trim((string)$input['reason']) : 'Yêu cầu hoàn trả vé';
            $requestedBy = !empty($_SESSION['tms_user']['id']) ? (int)$_SESSION['tms_user']['id'] : null;
            $this->db->query("INSERT INTO refunds (transaction_id, reason, amount, status, requested_by, processed_at) VALUES ({$transaction[0]['id']}, '{$this->db->real_escape_string($reason)}', {$amount}, 'pending', " . ($requestedBy ? $requestedBy : 'NULL') . ", NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `refunds`
            jsonResponse(array('success' => true, 'message' => 'Đã tạo yêu cầu hoàn vé thành công.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if (in_array($status, array('approved', 'rejected', 'completed'), true) && !in_array($role, array('super_admin', 'supervisor', 'cinema_admin'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chỉ Giám sát ca hoặc Ban quản lý rạp mới có quyền phê duyệt hoàn vé.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if (!$id || !in_array($status, array('approved', 'rejected', 'completed', 'pending'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Dữ liệu hoàn tiền không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $approver = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : 'Quản trị viên';
        $this->execute("UPDATE refunds SET status=?, processed_at=NOW() WHERE id=?", 'si', array($status, $id));
        jsonResponse(array('success' => true, 'message' => 'Đã cập nhật yêu cầu hoàn tiền thành công.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    /**
     * Unified POS transaction and approval workspace.
     * Orders are the source of truth. Approval records are deliberately kept
     * in a separate table so every decision remains auditable in aurora_db.
     */
    private function ensureTransactionCenterSchema()
    {
        $sql = "CREATE TABLE IF NOT EXISTS tms_transaction_cases (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NOT NULL,
            theater_id BIGINT UNSIGNED NOT NULL,
            case_type VARCHAR(20) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            requested_by BIGINT UNSIGNED NULL,
            requester_name VARCHAR(120) NOT NULL,
            reviewed_by BIGINT UNSIGNED NULL,
            reviewer_name VARCHAR(120) NULL,
            review_note VARCHAR(500) NULL,
            reviewed_at DATETIME NULL,
            completed_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            KEY idx_tms_txn_cases_order (order_id),
            KEY idx_tms_txn_cases_theater_status (theater_id,status),
            KEY idx_tms_txn_cases_type_status (case_type,status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        if (!$this->db->query($sql)) jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị dữ liệu nghiệp vụ giao dịch: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function transactionTheaterExpression()
    {
        return 'COALESCE(ps.theater_id,sc.theater_id,pu.theater_id,0)';
    }

    private function transactionCenterScope($expression, $requestedTheaterId)
    {
        $role = $this->getCurrentRole();
        if ($role === 'super_admin') return $requestedTheaterId > 0 ? $expression.'='.(int)$requestedTheaterId : '1=1';
        $theaterId = $this->getCurrentTheaterId();
        if ($theaterId <= 0) jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa được phân công rạp nên không thể truy cập dữ liệu giao dịch.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        return $expression.'='.(int)$theaterId;
    }

    public function accountingDashboard()
    {
        $theaterId = (int)$this->getCurrentTheaterId();
        if ($this->getCurrentRole() !== 'accounting' || $theaterId <= 0) {
            jsonResponse(array('success'=>false,'message'=>'Tổng quan tài chính dành cho Kế toán đã được phân công rạp.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        require_once dirname(__FILE__).'/AccountingDashboardController.php';
        $dashboard = new AccountingDashboardController($this->db, $theaterId, $this->transactionTheaterExpression());
        $dashboard->index();
    }

    public function accountingReconciliation($method)
    {
        if ($this->getCurrentRole() !== 'accounting' || $this->getCurrentTheaterId() <= 0) {
            jsonResponse(array('success'=>false,'message'=>'Chức năng này dành cho Kế toán đã được phân công rạp.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        require_once dirname(__FILE__).'/AccountingReconciliationController.php';
        $controller = new AccountingReconciliationController($this->db, (int)$this->getCurrentTheaterId(), $this->transactionTheaterExpression());
        $controller->handle($method, $_SESSION['tms_user']);
    }

    public function accountingInvoices($method)
    {
        if ($this->getCurrentRole() !== 'accounting') {
            jsonResponse(array('success'=>false,'message'=>'Chức năng hóa đơn dành cho tài khoản Kế toán.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $actor = $_SESSION['tms_user'];
        $theaterId = (int)$this->getCurrentTheaterId();
        if ($theaterId <= 0) {
            jsonResponse(array('success'=>false,'message'=>'Tài khoản Kế toán chưa được phân công rạp.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $this->ensureAccountingInvoiceSchema();

        $theater = $this->transactionTheaterExpression();
        $orderFrom = " FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id
            LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id LEFT JOIN pos_users pu ON pu.id=o.cashier_id
            INNER JOIN theaters th ON th.id={$theater}
            LEFT JOIN users buyer ON buyer.id=IF(o.customer_id>0,o.customer_id,b.user_id) AND buyer.role='customer'";
        $orderFields = "o.id order_id,o.order_code,th.id theater_id,th.name theater_name,
            COALESCE(buyer.full_name,'Khách vãng lai') customer_name,o.channel,o.payment_method,
            o.created_at order_created_at,o.subtotal,o.discount_amount,o.total_amount";
        $orderScope = "th.id={$theaterId} AND o.status='PAID'";
        $invoiceScope = "i.theater_id={$theaterId}";
        $invoiceFrom = ' FROM tms_accounting_invoices i';
        $invoiceFields = 'i.*';
        $pendingFrom = $orderFrom.' LEFT JOIN tms_accounting_invoices i ON i.order_id=o.id';
        $pendingScope = $orderScope.' AND i.id IS NULL AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id=o.id)';
        $issued = !isset($_GET['view']) || $_GET['view'] !== 'pending';

        if ($method === 'POST') {
            $input = requestJson();
            $orderId = isset($input['order_id']) ? (int)$input['order_id'] : 0;
            if ($orderId <= 0) jsonResponse(array('success'=>false,'message'=>'Chọn giao dịch cần lập hóa đơn.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->issueAccountingInvoice($actor, $orderId, $orderFields, $orderFrom, $orderScope, $theaterId);
        }

        try {
            $from = $issued ? $invoiceFrom : $pendingFrom;
            $scope = $issued ? $invoiceScope : $pendingScope;
            $fields = $issued ? $invoiceFields : $orderFields;
            $entity = $issued ? 'i' : 'o';
            if (isset($_GET['id'])) {
                $id = (int)$_GET['id'];
                $result = $this->accountingInvoiceQuery("SELECT {$fields}{$from} WHERE {$scope} AND {$entity}.id={$id} LIMIT 1");
                $detail = $result->fetch_assoc();
                if (!$detail) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy chứng từ hoặc giao dịch trong phạm vi rạp.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $items = $issued ? 'tms_accounting_invoice_items' : 'order_items';
                $key = $issued ? 'invoice_id' : 'order_id';
                $result = $this->accountingInvoiceQuery("SELECT id,item_type,item_code,item_name,quantity,unit_price FROM {$items} WHERE {$key}={$id} ORDER BY id");
                $detail['items'] = array();
                while ($item = $result->fetch_assoc()) $detail['items'][] = $item;
                jsonResponse(array('success'=>true,'data'=>$detail)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }

            $dateColumn = $issued ? 'i.issued_at' : 'o.created_at';
            $where = $scope;
            foreach (array('from','to') as $key) {
                if (empty($_GET[$key])) continue;
                $value = $_GET[$key];
                if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) ||
                    (int)$parts[1] < 1000 || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) {
                    jsonResponse(array('success'=>false,'message'=>'Ngày lọc không hợp lệ.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $where .= $key === 'from' ? " AND {$dateColumn}>='{$value} 00:00:00'" : " AND {$dateColumn}<='{$value} 23:59:59'";
            }
            if (!empty($_GET['from']) && !empty($_GET['to']) && $_GET['from'] > $_GET['to']) {
                jsonResponse(array('success'=>false,'message'=>'Ngày bắt đầu phải trước hoặc bằng ngày kết thúc.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if (isset($_GET['q']) && is_string($_GET['q']) && trim($_GET['q']) !== '') {
                $term = $this->db->real_escape_string(strtr(trim($_GET['q']), array('!'=>'!!','%'=>'!%','_'=>'!_')));
                $pattern = "'%{$term}%' ESCAPE '!'";
                $customer = $issued ? 'i.customer_name' : "COALESCE(buyer.full_name,'Khách vãng lai')";
                $number = $issued ? " OR i.invoice_number LIKE {$pattern}" : '';
                $where .= " AND ({$entity}.order_code LIKE {$pattern} OR {$customer} LIKE {$pattern}{$number})";
            }
            $result = $this->accountingInvoiceQuery("SELECT COUNT(*) total,COALESCE(SUM({$entity}.total_amount),0) amount {$from} WHERE {$where}");
            $summary = $result->fetch_assoc();
            $limit = 20;
            $pages = max(1,(int)ceil($summary['total']/$limit));
            $page = isset($_GET['page']) ? max(1,min($pages,(int)$_GET['page'])) : 1;
            $offset = ($page-1)*$limit;
            $result = $this->accountingInvoiceQuery("SELECT {$fields}{$from} WHERE {$where} ORDER BY {$dateColumn} DESC,{$entity}.id DESC LIMIT {$offset},{$limit}");
            $rows = array();
            while ($row = $result->fetch_assoc()) $rows[] = $row;
            $theaterResult = $this->accountingInvoiceQuery("SELECT name FROM theaters WHERE id={$theaterId}");
            $theaterRow = $theaterResult->fetch_assoc();
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('total'=>(int)$summary['total'],
                'amount'=>$summary['amount'],'page'=>$page,'pages'=>$pages,'theater_name'=>$theaterRow ? $theaterRow['name'] : '')));
        } catch (Exception $error) {
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể đọc dữ liệu hóa đơn.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    private function ensureAccountingInvoiceSchema()
    {
        $statements = array(
            'tms_accounting_invoices' => "CREATE TABLE tms_accounting_invoices (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                invoice_number VARCHAR(40) NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                order_code VARCHAR(30) NOT NULL,
                theater_id BIGINT UNSIGNED NOT NULL,
                theater_name VARCHAR(180) NOT NULL,
                customer_name VARCHAR(180) NOT NULL,
                channel VARCHAR(12) NOT NULL,
                payment_method VARCHAR(30) NOT NULL,
                order_created_at DATETIME NOT NULL,
                subtotal DECIMAL(12,2) NOT NULL,
                discount_amount DECIMAL(12,2) NOT NULL,
                total_amount DECIMAL(12,2) NOT NULL,
                issued_by BIGINT UNSIGNED NOT NULL,
                issuer_name VARCHAR(120) NOT NULL,
                issued_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tms_invoice_order (order_id),
                UNIQUE KEY uq_tms_invoice_number (invoice_number),
                KEY idx_tms_invoice_theater_date (theater_id, issued_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            'tms_accounting_invoice_items' => "CREATE TABLE tms_accounting_invoice_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                invoice_id BIGINT UNSIGNED NOT NULL,
                source_item_id BIGINT UNSIGNED NOT NULL,
                item_type VARCHAR(20) NOT NULL,
                item_code VARCHAR(60) NOT NULL,
                item_name VARCHAR(180) NOT NULL,
                quantity INT UNSIGNED NOT NULL,
                unit_price DECIMAL(12,2) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tms_invoice_source_item (invoice_id, source_item_id),
                CONSTRAINT fk_tms_invoice_items_invoice FOREIGN KEY (invoice_id) REFERENCES tms_accounting_invoices (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"
        );
        foreach ($statements as $tableName => $statement) {
            $tableEsc = $this->db->real_escape_string($tableName);
            $exists = $this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$tableEsc}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `information_schema`
            if (!$exists) {
                error_log('TMS accounting invoice schema lookup error: '.$this->db->error);
                jsonResponse(array('success'=>false,'message'=>'Không thể kiểm tra cấu hình bảng hóa đơn trong aurora_db.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if ($exists->num_rows > 0) continue;
            if (!$this->db->query($statement)) {
                error_log('TMS accounting invoice schema error: '.$this->db->error);
                jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị bảng hóa đơn. Hãy kiểm tra quyền tạo bảng của kết nối aurora_db.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
    }

    private function accountingInvoiceQuery($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) throw new Exception($this->db->error);
        return $result;
    }

    private function issueAccountingInvoice($actor, $orderId, $fields, $from, $scope, $theaterId)
    {
        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu lập hóa đơn.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            $locked = $this->accountingInvoiceQuery("SELECT id FROM orders WHERE id={$orderId} FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
            if (!$locked->fetch_assoc()) throw new Exception('Không tìm thấy giao dịch trong phạm vi rạp.',404);
            $result = $this->accountingInvoiceQuery("SELECT {$fields}{$from} WHERE o.id={$orderId} AND th.id={$theaterId} LIMIT 1");
            $order = $result->fetch_assoc();
            if (!$order) throw new Exception('Không tìm thấy giao dịch trong phạm vi rạp.',404);
            $existing = $this->accountingInvoiceQuery("SELECT id,invoice_number FROM tms_accounting_invoices WHERE order_id={$orderId} AND theater_id={$theaterId}");
            if ($invoice = $existing->fetch_assoc()) {
                if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
                jsonResponse(array('success'=>true,'data'=>$invoice,'message'=>'Giao dịch đã có hóa đơn.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $actorId = (int)$actor['id'];
            $name = $this->db->real_escape_string($actor['full_name']);
            $number = 'INV-'.date('Ym').'-'.str_pad((string)$orderId,6,'0',STR_PAD_LEFT);
            $this->accountingInvoiceQuery("INSERT INTO tms_accounting_invoices
                (order_id,order_code,theater_id,theater_name,customer_name,channel,payment_method,order_created_at,subtotal,
                 discount_amount,total_amount,invoice_number,issued_by,issuer_name,issued_at)
                SELECT {$fields},'{$number}',{$actorId},'{$name}',NOW(){$from} WHERE o.id={$orderId} AND {$scope}");
            if ($this->db->affected_rows !== 1) throw new Exception('Chỉ giao dịch đã thanh toán mới được lập hóa đơn.',409);
            $id = (int)$this->db->insert_id;
            $this->accountingInvoiceQuery("INSERT INTO tms_accounting_invoice_items
                (invoice_id,source_item_id,item_type,item_code,item_name,quantity,unit_price)
                SELECT {$id},id,item_type,item_code,item_name,quantity,unit_price FROM order_items WHERE order_id={$orderId}");
            if ($this->db->affected_rows < 1) throw new Exception('Giao dịch chưa có dòng hàng để lập hóa đơn.',409);
            $username = $this->db->real_escape_string($actor['username']);
            $ip = $this->db->real_escape_string(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
            $details = $this->db->real_escape_string($number.' | '.$order['order_code']);
            $this->accountingInvoiceQuery("INSERT INTO audit_logs (user_id,username,role,action,module,entity_type,entity_id,details,ip_address)
                VALUES ({$actorId},'{$username}','accounting','ACCOUNTING_INVOICE_ISSUED','transactions_refunds','accounting_invoice','{$id}','{$details}','{$ip}')");
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
            jsonResponse(array('success'=>true,'data'=>array('id'=>$id,'invoice_number'=>$number),'message'=>'Đã lập hóa đơn.'),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            $status = (int)$error->getCode();
            if ($status === 404 || $status === 409) jsonResponse(array('success'=>false,'message'=>$error->getMessage()),$status); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể lưu hóa đơn.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    public function transactionCenter()
    {
        $this->ensureTransactionCenterSchema();
        $role = $this->getCurrentRole();
        if (!in_array($role,array('super_admin','cinema_admin','supervisor','accounting'),true)) jsonResponse(array('success'=>false,'message'=>'Vai trò hiện tại không được truy cập trung tâm giao dịch.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $view = isset($_GET['view']) ? strtolower(trim((string)$_GET['view'])) : 'transactions';
        if (!in_array($view,array('transactions','cancel','refund','exception'),true)) $view='transactions';
        // Accounting uses this workspace as the refund approval inbox only.
        if ($role === 'accounting') $view = 'refund';
        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : 'all';
        $q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
        $defaultFrom = $role === 'accounting' ? '2000-01-01' : date('Y-m-01');
        $from = isset($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/',$_GET['from']) ? $_GET['from'] : $defaultFrom;
        $to = isset($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/',$_GET['to']) ? $_GET['to'] : date('Y-m-d');
        $requestedTheaterId = isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0;
        $page = isset($_GET['page']) ? max(1,(int)$_GET['page']) : 1;
        $perPage = isset($_GET['per_page']) ? max(10,min(100,(int)$_GET['per_page'])) : 30;
        $offset = ($page-1)*$perPage;
        $theaterExpr = $this->transactionTheaterExpression();
        $scope = $this->transactionCenterScope($theaterExpr,$requestedTheaterId);
        $joins = " FROM orders o
            LEFT JOIN bookings b ON b.id=o.booking_id
            LEFT JOIN showtimes st ON st.id=b.showtime_id
            LEFT JOIN screens sc ON sc.id=st.screen_id
            LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id
            LEFT JOIN pos_users pu ON pu.id=o.cashier_id
            LEFT JOIN users cu ON cu.id=o.customer_id
            LEFT JOIN theaters th ON th.id={$theaterExpr}";
        $dateExpression = $view === 'transactions' ? 'o.created_at' : 'tc.created_at';
        $where = array($scope,"DATE({$dateExpression})>='".$this->db->real_escape_string($from)."'","DATE({$dateExpression})<='".$this->db->real_escape_string($to)."'");
        if ($q !== '') {
            $qEsc=$this->db->real_escape_string($q);
            $where[]="(o.order_code LIKE '%{$qEsc}%' OR cu.full_name LIKE '%{$qEsc}%' OR cu.phone LIKE '%{$qEsc}%' OR pu.full_name LIKE '%{$qEsc}%')";
        }
        if ($view === 'transactions' && $status !== 'all') $where[]="LOWER(o.status)='".$this->db->real_escape_string($status)."'";
        $whereSql=' WHERE '.implode(' AND ',$where);

        if ($view === 'transactions') {
            $total=(int)$this->scalar('SELECT COUNT(DISTINCT o.id)'.$joins.$whereSql);
            $rows=$this->rows("SELECT o.id,o.order_code transaction_code,o.channel,o.total_amount amount,o.payment_method,LOWER(o.status) status,o.created_at,
                COALESCE(cu.full_name,'Khách vãng lai') customer_name,COALESCE(cu.phone,'') customer_phone,
                COALESCE(pu.full_name,'Hệ thống/Online') cashier_name,{$theaterExpr} theater_id,COALESCE(th.name,'Chưa xác định rạp') theater_name,
                (SELECT COUNT(*) FROM tms_transaction_cases tc WHERE tc.order_id=o.id AND tc.status IN ('pending','approved')) open_case_count
                {$joins}{$whereSql} GROUP BY o.id ORDER BY o.id DESC LIMIT {$offset},{$perPage}");
        } else {
            $caseWhere=$where;
            $caseWhere[]="tc.case_type='".$this->db->real_escape_string($view)."'";
            if ($status !== 'all') $caseWhere[]="tc.status='".$this->db->real_escape_string($status)."'";
            $caseWhereSql=' WHERE '.implode(' AND ',$caseWhere);
            $caseJoin=$joins.' INNER JOIN tms_transaction_cases tc ON tc.order_id=o.id';
            $total=(int)$this->scalar('SELECT COUNT(DISTINCT tc.id)'.$caseJoin.$caseWhereSql);
            $rows=$this->rows("SELECT tc.*,o.order_code transaction_code,o.channel,o.total_amount order_amount,o.payment_method,LOWER(o.status) transaction_status,o.created_at transaction_created_at,
                COALESCE(cu.full_name,'Khách vãng lai') customer_name,COALESCE(cu.phone,'') customer_phone,
                COALESCE(pu.full_name,'Hệ thống/Online') cashier_name,COALESCE(th.name,'Chưa xác định rạp') theater_name
                {$caseJoin}{$caseWhereSql} GROUP BY tc.id ORDER BY CASE tc.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END,tc.id DESC LIMIT {$offset},{$perPage}");
        }

        $summaryWhere=' WHERE '.$scope." AND DATE(o.created_at)>='".$this->db->real_escape_string($from)."' AND DATE(o.created_at)<='".$this->db->real_escape_string($to)."'";
        $caseSummaryWhere=' WHERE '.$scope." AND DATE(tc.created_at)>='".$this->db->real_escape_string($from)."' AND DATE(tc.created_at)<='".$this->db->real_escape_string($to)."'";
        // Keep sales totals independent from case rows: one transaction can
        // have multiple historical cases and must never be counted twice.
        $salesSummary=$this->row("SELECT COUNT(DISTINCT o.id) transaction_count,COALESCE(SUM(o.total_amount),0) total_amount{$joins}{$summaryWhere}"); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        $caseSummary=$this->row("SELECT COUNT(DISTINCT CASE WHEN tc.status='pending' THEN tc.id END) pending_count,
            COUNT(DISTINCT CASE WHEN tc.case_type='cancel' AND tc.status='pending' THEN tc.id END) pending_cancel,
            COUNT(DISTINCT CASE WHEN tc.case_type='refund' AND tc.status='pending' THEN tc.id END) pending_refund,
            COUNT(DISTINCT CASE WHEN tc.case_type='exception' AND tc.status='pending' THEN tc.id END) pending_exception
            {$joins} INNER JOIN tms_transaction_cases tc ON tc.order_id=o.id{$caseSummaryWhere}");
        $summary=array_merge($salesSummary?$salesSummary:array('transaction_count'=>0,'total_amount'=>0),$caseSummary?$caseSummary:array('pending_count'=>0,'pending_cancel'=>0,'pending_refund'=>0,'pending_exception'=>0));
        $theaters=$role==='super_admin'?$this->rows("SELECT id,name,city FROM theaters WHERE status='active' ORDER BY name"):array(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        $canApprove=$view==='refund'
            ? in_array($role,array('super_admin','accounting'),true)
            : in_array($role,array('super_admin','cinema_admin','supervisor','accounting'),true);
        $canApprove=$canApprove && $this->hasRbacPermission('transactions_refunds','approve');
        $canCreate=in_array($role,array('super_admin','cinema_admin','supervisor'),true)
            && $this->hasRbacPermission('transactions_refunds','create');
        $completionModule=(isset($_GET['action'])&&$_GET['action']==='accounting-refunds')?'refund_execution':'transactions_refunds';
        $canComplete=in_array($role,array('super_admin','accounting'),true)
            && $this->hasRbacPermission($completionModule,'approve')
            && ($role!=='accounting'||(isset($_GET['action'])&&$_GET['action']==='accounting-refunds'));
        jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array(
            'page'=>$page,'per_page'=>$perPage,'total'=>$total,'total_pages'=>max(1,(int)ceil($total/$perPage)),
            'view'=>$view,'from'=>$from,'to'=>$to,'summary'=>$summary?$summary:array(),'theaters'=>$theaters,
            'scope'=>array('global'=>$role==='super_admin','theater_id'=>$role==='super_admin'?$requestedTheaterId:$this->getCurrentTheaterId()),
            'capabilities'=>array('can_create'=>$canCreate,'can_approve'=>$canApprove,'can_complete'=>$canComplete)
        )));
    }

    private function transactionCaseAvailability($order, $lock = false)
    {
        $orderId = (int)$order['id'];
        $result = $this->db->query("SELECT case_type,status,amount FROM tms_transaction_cases WHERE order_id={$orderId} AND status IN ('pending','approved','completed')".($lock ? ' FOR UPDATE' : '')); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
        if (!$result) throw new Exception($this->db->error);
        $refunded = 0.0;
        $financialOpen = false;
        $exceptionOpen = false;
        while ($case = $result->fetch_assoc()) {
            if ($case['status'] === 'completed') {
                if ($case['case_type'] === 'refund') $refunded += (float)$case['amount'];
            } elseif ($case['case_type'] === 'exception') {
                $exceptionOpen = true;
            } else {
                $financialOpen = true;
            }
        }
        $remaining = max(0, round((float)$order['total_amount'] - $refunded, 2));
        $paid = strtoupper($order['status']) === 'PAID';
        return array(
            'refunded' => $refunded,
            'remaining' => $remaining,
            'financial_open' => $financialOpen,
            'allowed' => array(
                'cancel' => $paid && !$financialOpen && $refunded == 0,
                'refund' => $paid && !$financialOpen && $remaining > 0,
                'exception' => !$exceptionOpen
            )
        );
    }

    public function transactionCasePreview()
    {
        if (!in_array($this->getCurrentRole(), array('super_admin','cinema_admin','supervisor'), true)) {
            jsonResponse(array('success'=>false,'message'=>'Bạn không có quyền xem giao dịch này.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $this->ensureTransactionCenterSchema();
        $orderId = (int)$_GET['order_id'];
        $theater = $this->transactionTheaterExpression();
        $scope = $this->transactionCenterScope($theater, 0);
        $order = $this->row("SELECT o.id,o.order_code,o.total_amount,o.subtotal,o.discount_amount,o.voucher_code,
            o.status,o.channel,o.payment_method,o.created_at,o.booking_id,o.pos_shift_id,
            COALESCE(th.name,'Chưa xác định rạp') theater_name,
            COALESCE(cu.full_name,'Khách vãng lai') customer_name,cu.phone customer_phone,pu.full_name cashier_name
            FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id
            LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id LEFT JOIN pos_users pu ON pu.id=o.cashier_id
            LEFT JOIN theaters th ON th.id={$theater} LEFT JOIN users cu ON cu.id=o.customer_id
            WHERE o.id={$orderId} AND {$scope} LIMIT 1");
        if (!$order) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy giao dịch trong phạm vi rạp được cấp quyền.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            $availability = $this->transactionCaseAvailability($order);
            $items = $this->db->query("SELECT id,item_name,item_type,item_code,quantity,unit_price FROM order_items WHERE order_id={$orderId} ORDER BY id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `order_items`
            if (!$items) throw new Exception($this->db->error);
            $order['items'] = array();
            while ($item = $items->fetch_assoc()) $order['items'][] = $item;
        } catch (Exception $error) {
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể đọc chi tiết giao dịch.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $order['availability'] = $availability;
        jsonResponse(array('success'=>true,'data'=>$order)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function logTransactionCase($id, $actorId, $role, $action, $details)
    {
        $session = $_SESSION['tms_user'];
        $username = $this->db->real_escape_string($session['username']);
        $role = $this->db->real_escape_string($role);
        $details = $this->db->real_escape_string($details);
        $ip = $this->db->real_escape_string(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
        if (!$this->db->query("INSERT INTO audit_logs (user_id,username,role,action,module,entity_type,entity_id,details,ip_address)
            VALUES ({$actorId},'{$username}','{$role}','{$action}','transactions_refunds','transaction_case','{$id}','{$details}','{$ip}')")) {
            throw new Exception($this->db->error);
        }
    }

    private function createTransactionCase($input, $actorId, $actorNameEsc, $role)
    {
        if (!in_array($role,array('super_admin','cinema_admin','supervisor'),true)) {
            jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý rạp hoặc Giám sát ca được lập hồ sơ giao dịch.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $orderId = isset($input['order_id']) ? (int)$input['order_id'] : 0;
        $type = isset($input['case_type']) && is_string($input['case_type']) ? $input['case_type'] : '';
        $reason = isset($input['reason']) && is_string($input['reason']) ? trim($input['reason']) : '';
        $amountInput = isset($input['amount']) ? $input['amount'] : null;
        if (!$orderId || !in_array($type, array('cancel','refund','exception'), true) || !preg_match('/^.{5,500}$/usD', $reason)) {
            jsonResponse(array('success'=>false,'message'=>'Chọn giao dịch, loại nghiệp vụ và nhập lý do từ 5 đến 500 ký tự.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($type === 'refund' && (!is_scalar($amountInput) || !preg_match('/^\d{1,10}(\.\d{1,2})?$/D', (string)$amountInput) || (float)$amountInput <= 0)) {
            jsonResponse(array('success'=>false,'message'=>'Nhập số tiền hoàn lớn hơn 0, tối đa hai chữ số thập phân.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $theater = $this->transactionTheaterExpression();
        $scope = $this->transactionCenterScope($theater, 0);
        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu tạo hồ sơ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            $result = $this->db->query("SELECT o.id,o.order_code,o.total_amount,o.status,{$theater} theater_id
                FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id LEFT JOIN showtimes st ON st.id=b.showtime_id
                LEFT JOIN screens sc ON sc.id=st.screen_id LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id
                LEFT JOIN pos_users pu ON pu.id=o.cashier_id WHERE o.id={$orderId} AND {$scope} LIMIT 1 FOR UPDATE");
            if (!$result) throw new Exception($this->db->error);
            $order = $result->fetch_assoc();
            if (!$order) throw new Exception('Không tìm thấy giao dịch trong phạm vi rạp được cấp quyền.',404);
            $availability = $this->transactionCaseAvailability($order, true);
            if (!$availability['allowed'][$type]) throw new Exception('Giao dịch hiện không đủ điều kiện tạo hồ sơ loại này. Hãy tải lại chi tiết.',409);
            $amount = $type === 'cancel' ? (float)$order['total_amount'] : ($type === 'refund' ? (float)$amountInput : 0);
            if ($amount > $availability['remaining']) throw new Exception('Số tiền hoàn vượt quá số dư có thể hoàn.',400);
            $amountSql = number_format($amount, 2, '.', '');
            $reasonEsc = $this->db->real_escape_string($reason);
            $theaterId = (int)$order['theater_id'];
            if (!$this->db->query("INSERT INTO tms_transaction_cases (order_id,theater_id,case_type,reason,amount,status,requested_by,requester_name,created_at)
                VALUES ({$orderId},{$theaterId},'{$type}','{$reasonEsc}',{$amountSql},'pending',{$actorId},'{$actorNameEsc}',NOW())")) {
                throw new Exception($this->db->error);
            }
            $id = (int)$this->db->insert_id;
            $this->logTransactionCase($id, $actorId, $role, 'TRANSACTION_CASE_CREATED', $order['order_code'].' | '.$type.' | '.$amountSql.' | '.$reason);
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            $status = (int)$error->getCode();
            if (in_array($status, array(400,404,409), true)) jsonResponse(array('success'=>false,'message'=>$error->getMessage()),$status); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể lưu hồ sơ nghiệp vụ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>true,'data'=>array('id'=>$id),'message'=>'Đã tạo hồ sơ và gửi chờ phê duyệt.'),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function updateTransactionCenter()
    {
        $this->ensureTransactionCenterSchema();
        $input=requestJson();
        $method=isset($_SERVER['REQUEST_METHOD'])?strtoupper($_SERVER['REQUEST_METHOD']):'POST';
        $role=$this->getCurrentRole();
        $actorId=!empty($_SESSION['tms_user']['id'])?(int)$_SESSION['tms_user']['id']:0;
        $actorName=!empty($_SESSION['tms_user']['full_name'])?trim((string)$_SESSION['tms_user']['full_name']):'Người dùng TMS';
        $actorNameEsc=$this->db->real_escape_string($actorName);

        if (!in_array($role, array('super_admin','cinema_admin','supervisor','accounting'), true) || $actorId <= 0) {
            jsonResponse(array('success'=>false,'message'=>'Bạn không có quyền xử lý hồ sơ.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($method === 'POST') $this->createTransactionCase($input, $actorId, $actorNameEsc, $role);
        $id=isset($input['id'])?(int)$input['id']:0;
        $decision=isset($input['decision'])?strtolower(trim((string)$input['decision'])):'';
        $note=isset($input['note'])?trim((string)$input['note']):'';
        if (!$id||!in_array($decision,array('approved','rejected','completed'),true)) jsonResponse(array('success'=>false,'message'=>'Quyết định xử lý không hợp lệ.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $case=$this->row("SELECT tc.*,o.order_code,o.status transaction_status,o.total_amount FROM tms_transaction_cases tc INNER JOIN orders o ON o.id=tc.order_id WHERE tc.id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_transaction_cases`
        if (!$case) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ nghiệp vụ.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $scope=$this->transactionCenterScope('tc.theater_id',0);
        if (!(int)$this->scalar("SELECT COUNT(*) FROM tms_transaction_cases tc WHERE tc.id={$id} AND {$scope}")) jsonResponse(array('success'=>false,'message'=>'Bạn không được xử lý hồ sơ của rạp khác.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($case['case_type']==='refund'&&in_array($decision,array('approved','rejected'),true)&&!in_array($role,array('accounting','super_admin'),true)) {
            jsonResponse(array('success'=>false,'message'=>'Yêu cầu hoàn tiền phải được Kế toán hoặc Quản lý tổng phê duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($decision==='completed'&&(!in_array($role,array('accounting','super_admin'),true)||!isset($_GET['action'])||$_GET['action']!=='accounting-refunds')) {
            jsonResponse(array('success'=>false,'message'=>'Chỉ Kế toán thực hiện hoàn tiền trong chức năng Hoàn tiền.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($role==='accounting'&&$case['case_type']!=='refund'&&$decision!=='completed') {
            jsonResponse(array('success'=>false,'message'=>'Kế toán chỉ xử lý hồ sơ yêu cầu hoàn tiền trong khung này.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($decision==='completed'&&!in_array($role,array('super_admin','cinema_admin','accounting'),true)) jsonResponse(array('success'=>false,'message'=>'Bạn không có quyền xác nhận hoàn tất nghiệp vụ tài chính.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($decision==='completed'&&$case['status']!=='approved') jsonResponse(array('success'=>false,'message'=>'Hồ sơ phải được phê duyệt trước khi hoàn tất.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($decision!=='completed'&&$case['status']!=='pending') jsonResponse(array('success'=>false,'message'=>'Hồ sơ đã được xử lý trước đó. Hãy tải lại dữ liệu.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!preg_match('/^.{0,500}$/usD', $note) || ($decision==='rejected' && !preg_match('/^.{3,500}$/usD', $note))) {
            jsonResponse(array('success'=>false,'message'=>'Ghi chú tối đa 500 ký tự. Lý do từ chối cần ít nhất 3 ký tự.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($decision === 'completed' && $case['case_type'] !== 'refund') {
            jsonResponse(array('success'=>false,'message'=>'Thao tác hoàn tất chỉ áp dụng cho hồ sơ hoàn tiền.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $noteEsc=$this->db->real_escape_string($note);
        $actorSql=$actorId>0?$actorId:'NULL';
        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu xử lý hồ sơ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            $orderId = (int)$case['order_id'];
            $result = $this->db->query("SELECT id,total_amount,status FROM orders WHERE id={$orderId} FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
            if (!$result) throw new Exception($this->db->error);
            $order = $result->fetch_assoc();
            if (!$order || ($case['case_type'] !== 'exception' && $decision !== 'rejected' && strtoupper($order['status']) !== 'PAID')) {
                throw new Exception('Trạng thái giao dịch đã thay đổi. Hãy tải lại dữ liệu.',409);
            }
            $expected = $decision === 'completed' ? 'approved' : 'pending';
            $reviewSql = $decision === 'completed' ? 'completed_at=NOW()' :
                "reviewed_by={$actorSql},reviewer_name='{$actorNameEsc}',review_note='{$noteEsc}',reviewed_at=NOW()";
            if (!$this->db->query("UPDATE tms_transaction_cases SET status='{$decision}',updated_at=NOW(),{$reviewSql} WHERE id={$id} AND status='{$expected}'")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `tms_transaction_cases`
            if ($this->db->affected_rows !== 1) throw new Exception('Hồ sơ vừa được xử lý. Hãy tải lại dữ liệu.',409);
            if ($decision==='approved'&&$case['case_type']==='cancel') {
                if (!$this->db->query("UPDATE orders SET status='CANCELLED',updated_at=NOW() WHERE id={$orderId}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `orders`
            }
            if ($decision==='completed'&&$case['case_type']==='refund') {
                $availability = $this->transactionCaseAvailability($order, true);
                if (round($availability['refunded'], 2) > (float)$order['total_amount']) throw new Exception('Tổng tiền hoàn vượt giá trị giao dịch.',409);
                if ($availability['remaining'] == 0 && !$this->db->query("UPDATE orders SET status='REFUNDED',updated_at=NOW() WHERE id={$orderId}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `orders`
            }
            $this->logTransactionCase($id, $actorId, $role, 'TRANSACTION_CASE_REVIEWED', $case['order_code'].' | '.$decision.' | '.$note);
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            if ((int)$error->getCode() === 409) jsonResponse(array('success'=>false,'message'=>$error->getMessage()),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật hồ sơ nghiệp vụ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>true,'message'=>$decision==='approved'?'Đã phê duyệt hồ sơ.':($decision==='rejected'?'Đã từ chối hồ sơ.':'Đã hoàn tất nghiệp vụ hoàn tiền.'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function seats()
    {
        $screen = isset($_GET['screen_id']) ? (int)$_GET['screen_id'] : 0;
        if (!$screen) {
            jsonResponse(array('success' => false, 'message' => 'Thiếu screen_id.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        requireAdmin();
        $this->ensureCinemaOwnershipSchema();
        $scope = $this->enforceCinemaScope('sc');
        if ($scope !== '' && !(int)$this->scalar('SELECT COUNT(*) FROM screens sc WHERE sc.id='.$screen.' AND '.$scope)) {
            jsonResponse(array('success' => false, 'message' => 'Bạn không được phép xem sơ đồ ghế của rạp khác.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $rows = $this->rows('SELECT se.* FROM seats se INNER JOIN screens sc ON sc.id=se.screen_id WHERE se.screen_id=' . $screen . ' ORDER BY se.seat_row, se.seat_number'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `seats`
        jsonResponse(array('success' => true, 'data' => $rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function ensureShowtimeSeatLockSchema()
    {
        $lockSql = "CREATE TABLE IF NOT EXISTS tms_showtime_seat_locks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            showtime_id BIGINT UNSIGNED NOT NULL,
            seat_id BIGINT UNSIGNED NOT NULL,
            reason VARCHAR(255) NOT NULL DEFAULT '',
            locked_by VARCHAR(120) NOT NULL,
            locked_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_tms_showtime_seat_lock (showtime_id, seat_id),
            KEY idx_tms_showtime_seat_lock_seat (seat_id),
            CONSTRAINT fk_tms_seat_lock_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes(id) ON DELETE CASCADE,
            CONSTRAINT fk_tms_seat_lock_seat FOREIGN KEY (seat_id) REFERENCES seats(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8";
        if (!$this->db->query($lockSql)) jsonResponse(array('success' => false, 'message' => 'Không thể khởi tạo dữ liệu khóa ghế: '.$this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $logSql = "CREATE TABLE IF NOT EXISTS tms_showtime_seat_lock_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            showtime_id BIGINT UNSIGNED NOT NULL,
            seat_id BIGINT UNSIGNED NOT NULL,
            action_name VARCHAR(20) NOT NULL,
            reason VARCHAR(255) NOT NULL DEFAULT '',
            performed_by VARCHAR(120) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_tms_seat_lock_log_showtime (showtime_id),
            KEY idx_tms_seat_lock_log_seat (seat_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8";
        if (!$this->db->query($logSql)) jsonResponse(array('success' => false, 'message' => 'Không thể khởi tạo lịch sử khóa ghế: '.$this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function screenSeatMap()
    {
        requireAdmin();
        $this->ensureCinemaOwnershipSchema();
        $this->ensureShowtimeSeatLockSchema();
        $screenId = isset($_GET['screen_id']) ? (int)$_GET['screen_id'] : 0;
        $showtimeId = isset($_GET['showtime_id']) ? (int)$_GET['showtime_id'] : 0;
        $date = isset($_GET['date']) ? trim((string)$_GET['date']) : date('Y-m-d');
        if ($screenId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonResponse(array('success' => false, 'message' => 'Phòng chiếu hoặc ngày xem không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $scope = $this->enforceCinemaScope('sc');
        $scopeSql = $scope !== '' ? ' AND '.$scope : '';
        $screenRows = $this->rows("SELECT sc.id,sc.theater_id,sc.screen_code,sc.name,sc.screen_type,sc.total_seats,sc.status,th.name theater_name,th.address theater_address FROM screens sc INNER JOIN theaters th ON th.id=sc.theater_id WHERE sc.id={$screenId}{$scopeSql} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
        if (empty($screenRows)) jsonResponse(array('success' => false, 'message' => 'Không tìm thấy phòng chiếu trong phạm vi rạp được phân quyền.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $dateEsc = $this->db->real_escape_string($date);
        $showtimes = $this->rows("SELECT st.id,st.movie_id,m.title movie_title,m.duration_minutes,m.age_rating,m.poster_url,st.starts_at,st.ends_at,st.status,
            (SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE b.showtime_id=st.id AND b.status NOT IN ('CANCELLED','EXPIRED')) booked_seats,
            (SELECT COUNT(*) FROM tms_showtime_seat_locks sl WHERE sl.showtime_id=st.id) locked_seats
            FROM showtimes st INNER JOIN movies m ON m.id=st.movie_id
            WHERE st.screen_id={$screenId} AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED' ORDER BY st.starts_at");
        if ($showtimeId <= 0 && !empty($showtimes)) $showtimeId = (int)$showtimes[0]['id'];
        $selectedShowtime = null;
        foreach ($showtimes as $showtime) if ((int)$showtime['id'] === $showtimeId) { $selectedShowtime = $showtime; break; }
        if ($showtimeId > 0 && empty($selectedShowtime)) jsonResponse(array('success' => false, 'message' => 'Suất chiếu không thuộc phòng hoặc ngày đang chọn.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $seats = array();
        if ($showtimeId > 0) {
            $seats = $this->rows("SELECT se.id,se.seat_row,se.seat_number,se.seat_type,
                CASE WHEN EXISTS (SELECT 1 FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE b.showtime_id={$showtimeId} AND bs.seat_id=se.id AND b.status NOT IN ('CANCELLED','EXPIRED')) THEN 'booked'
                     WHEN EXISTS (SELECT 1 FROM tms_showtime_seat_locks sl WHERE sl.showtime_id={$showtimeId} AND sl.seat_id=se.id) THEN 'locked'
                     WHEN EXISTS (SELECT 1 FROM seat_holds sh WHERE sh.showtime_id={$showtimeId} AND sh.seat_id=se.id AND sh.expires_at>NOW()) THEN 'held'
                     ELSE 'available' END seat_status,
                COALESCE((SELECT sl.reason FROM tms_showtime_seat_locks sl WHERE sl.showtime_id={$showtimeId} AND sl.seat_id=se.id LIMIT 1),'') lock_reason,
                COALESCE((SELECT sl.locked_by FROM tms_showtime_seat_locks sl WHERE sl.showtime_id={$showtimeId} AND sl.seat_id=se.id LIMIT 1),'') locked_by
                FROM seats se WHERE se.screen_id={$screenId} ORDER BY se.seat_row,se.seat_number");
        } else {
            // Vẫn trả sơ đồ vật lý của phòng khi ngày đang xem chưa có suất chiếu.
            // Trạng thái khóa/đặt chỉ có ý nghĩa sau khi người dùng chọn một suất cụ thể.
            $seats = $this->rows("SELECT se.id,se.seat_row,se.seat_number,se.seat_type,
                'available' seat_status,'' lock_reason,'' locked_by
                FROM seats se WHERE se.screen_id={$screenId} ORDER BY se.seat_row,se.seat_number");
        }
        $counts = array('available'=>0,'booked'=>0,'locked'=>0,'held'=>0);
        foreach ($seats as $seat) if (isset($counts[$seat['seat_status']])) $counts[$seat['seat_status']]++;
        jsonResponse(array('success'=>true,'data'=>array('date'=>$date,'screen'=>$screenRows[0],'showtimes'=>$showtimes,'selected_showtime'=>$selectedShowtime,'seats'=>$seats,'summary'=>$counts))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function cinemaSystemOverview()
    {
        requireAdmin();
        $this->ensureCinemaOwnershipSchema();
        $this->ensureTheaterProfileSchema();
        $this->ensureShowtimeSeatLockSchema();
        $date = isset($_GET['date']) ? trim((string)$_GET['date']) : date('Y-m-d');
        $theaterId = isset($_GET['theater_id']) ? (int)$_GET['theater_id'] : 0;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonResponse(array('success'=>false,'message'=>'Ngày vận hành không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($theaterId > 0 && !(int)$this->scalar('SELECT COUNT(*) FROM theaters WHERE id='.$theaterId)) {
            jsonResponse(array('success'=>false,'message'=>'Rạp được chọn không tồn tại trong aurora_db.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $dateEsc = $this->db->real_escape_string($date);
        $theaters = $this->rows("SELECT th.id,th.theater_code,th.name,th.address,th.ward,th.district,th.city,th.phone,th.email,
            th.timezone,th.opening_time,th.closing_time,th.latitude,th.longitude,th.description,th.status,
            COUNT(DISTINCT sc.id) total_screens,COALESCE(SUM(sc.total_seats),0) total_seats,
            COALESCE(SUM(CASE WHEN sc.status='active' THEN 1 ELSE 0 END),0) active_screens,
            COALESCE((SELECT u.full_name FROM users u WHERE u.theater_id=th.id AND u.role='cinema_admin' AND u.status='active'
                ORDER BY CASE WHEN u.username='admin_rap' OR u.username LIKE 'admin_rap_%' THEN 0 ELSE 1 END,
                    u.updated_at DESC,u.id DESC LIMIT 1),'Chưa phân công') admin_name,
            (SELECT COUNT(*) FROM showtimes st INNER JOIN screens day_sc ON day_sc.id=st.screen_id WHERE day_sc.theater_id=th.id AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED') showtimes,
            (SELECT COUNT(*) FROM showtimes st INNER JOIN screens run_sc ON run_sc.id=st.screen_id WHERE run_sc.theater_id=th.id AND DATE(st.starts_at)='{$dateEsc}' AND st.status='OPEN' AND NOW() BETWEEN st.starts_at AND st.ends_at) running_showtimes,
            (SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN screens book_sc ON book_sc.id=st.screen_id WHERE book_sc.theater_id=th.id AND DATE(st.starts_at)='{$dateEsc}' AND b.status NOT IN ('CANCELLED','EXPIRED')) booked_seats,
            (SELECT COUNT(*) FROM tms_showtime_seat_locks sl INNER JOIN showtimes st ON st.id=sl.showtime_id INNER JOIN screens lock_sc ON lock_sc.id=st.screen_id WHERE lock_sc.theater_id=th.id AND DATE(st.starts_at)='{$dateEsc}') locked_seats
            FROM theaters th LEFT JOIN screens sc ON sc.theater_id=th.id
            GROUP BY th.id,th.theater_code,th.name,th.address,th.ward,th.district,th.city,th.phone,th.email,
                th.timezone,th.opening_time,th.closing_time,th.latitude,th.longitude,th.description,th.status
            ORDER BY th.name");
        $screens = array();
        if ($theaterId > 0) {
            $screens = $this->rows("SELECT sc.id,sc.theater_id,sc.screen_code,sc.name,sc.screen_type,sc.total_seats,sc.status,
                (SELECT COUNT(*) FROM showtimes st WHERE st.screen_id=sc.id AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED') showtimes,
                (SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id INNER JOIN showtimes st ON st.id=b.showtime_id WHERE st.screen_id=sc.id AND DATE(st.starts_at)='{$dateEsc}' AND b.status NOT IN ('CANCELLED','EXPIRED')) booked_seats,
                (SELECT st.starts_at FROM showtimes st WHERE st.screen_id=sc.id AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED' ORDER BY st.starts_at LIMIT 1) first_showtime,
                COALESCE((SELECT m.title FROM showtimes st INNER JOIN movies m ON m.id=st.movie_id WHERE st.screen_id=sc.id AND DATE(st.starts_at)='{$dateEsc}' AND st.status<>'CANCELLED' ORDER BY st.starts_at LIMIT 1),'Chưa có lịch') first_movie
                FROM screens sc WHERE sc.theater_id={$theaterId} ORDER BY sc.screen_code,sc.id");
        }
        $summary = array('theaters'=>count($theaters),'screens'=>0,'active_screens'=>0,'seats'=>0,'showtimes'=>0,'booked_seats'=>0,'locked_seats'=>0);
        foreach ($theaters as $theater) {
            $summary['screens'] += (int)$theater['total_screens']; $summary['active_screens'] += (int)$theater['active_screens'];
            $summary['seats'] += (int)$theater['total_seats']; $summary['showtimes'] += (int)$theater['showtimes'];
            $summary['booked_seats'] += (int)$theater['booked_seats']; $summary['locked_seats'] += (int)$theater['locked_seats'];
        }
        jsonResponse(array('success'=>true,'data'=>array('date'=>$date,'selected_theater_id'=>$theaterId,'summary'=>$summary,'theaters'=>$theaters,'screens'=>$screens))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function cinemaAddressCatalog()
    {
        requireAdmin();
        $level = isset($_GET['level']) ? strtolower(trim((string)$_GET['level'])) : 'province';
        if ($level === 'province') {
            $items = $this->requiredRows("SELECT code,name,full_name FROM administrative_provinces WHERE is_active=1 ORDER BY sort_order,name", 'Không thể tải danh mục tỉnh/thành từ aurora_db.');
            jsonResponse(array('success'=>true,'data'=>array('items'=>$items,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $provinceCode = isset($_GET['province_code']) ? trim((string)$_GET['province_code']) : '';
        if (!preg_match('/^\d{2}$/', $provinceCode)) jsonResponse(array('success'=>false,'message'=>'Mã tỉnh/thành không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $provinceEsc = $this->db->real_escape_string($provinceCode);
        if ($level === 'district') {
            $items = $this->requiredRows("SELECT code,name,full_name FROM administrative_districts WHERE province_code='{$provinceEsc}' AND is_active=1 ORDER BY sort_order,name", 'Không thể tải danh mục quận/huyện từ aurora_db.');
            jsonResponse(array('success'=>true,'data'=>array('items'=>$items,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($level === 'ward') {
            $districtCode = isset($_GET['district_code']) ? trim((string)$_GET['district_code']) : '';
            if (!preg_match('/^\d{3}$/', $districtCode)) jsonResponse(array('success'=>false,'message'=>'Mã quận/huyện không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $districtEsc = $this->db->real_escape_string($districtCode);
            $districtRows = $this->requiredRows("SELECT d.name district_name,d.full_name district_full_name,p.name province_name,p.full_name province_full_name FROM administrative_districts d INNER JOIN administrative_provinces p ON p.code=d.province_code WHERE d.code='{$districtEsc}' AND d.province_code='{$provinceEsc}' AND d.is_active=1 AND p.is_active=1 LIMIT 1", 'Không thể đối chiếu địa chỉ trong aurora_db.');
            if (empty($districtRows)) jsonResponse(array('success'=>false,'message'=>'Quận/huyện không thuộc tỉnh/thành đã chọn.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $districtNames = array($districtRows[0]['district_name'],$districtRows[0]['district_full_name']);
            $districtSql = array();
            foreach ($districtNames as $districtName) $districtSql[] = "'".$this->db->real_escape_string($districtName)."'";
            $provinceName = $districtRows[0]['province_name'];
            $cityNames = array($provinceName,$districtRows[0]['province_full_name']);
            if ($provinceName === 'Hồ Chí Minh') $cityNames[] = 'TP. Hồ Chí Minh';
            $citySql = array();
            foreach ($cityNames as $cityName) $citySql[] = "'".$this->db->real_escape_string($cityName)."'";
            $items = $this->requiredRows("SELECT DISTINCT ward name FROM theaters WHERE ward IS NOT NULL AND TRIM(ward)<>'' AND district IN (".implode(',',$districtSql).") AND city IN (".implode(',',$citySql).") ORDER BY ward", 'Không thể tải danh mục phường/xã từ aurora_db.');
            jsonResponse(array('success'=>true,'data'=>array('items'=>$items,'source'=>'aurora_db','allows_custom'=>true))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>false,'message'=>'Cấp địa chỉ không được hỗ trợ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function createCinemaTheater()
    {
        requireAdmin();
        try { $this->ensureCinemaOwnershipSchema(); $this->ensureTheaterProfileSchema(); }
        catch (Exception $error) { jsonResponse(array('success'=>false,'message'=>$error->getMessage()),500); }

        $input = requestJson();
        $theaterId = isset($input['id']) ? (int)$input['id'] : 0;
        $isEditing = $theaterId > 0;
        if ($isEditing && !(int)$this->scalar('SELECT COUNT(*) FROM theaters WHERE id='.$theaterId)) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy rạp cần chỉnh sửa.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $code = strtoupper(trim(isset($input['theater_code']) ? (string)$input['theater_code'] : ''));
        $name = trim(isset($input['name']) ? (string)$input['name'] : '');
        $address = trim(isset($input['address']) ? (string)$input['address'] : '');
        $ward = trim(isset($input['ward']) ? (string)$input['ward'] : '');
        $provinceCode = trim(isset($input['province_code']) ? (string)$input['province_code'] : '');
        $districtCode = trim(isset($input['district_code']) ? (string)$input['district_code'] : '');
        $district = ''; $city = '';
        $phone = trim(isset($input['phone']) ? (string)$input['phone'] : '');
        $email = strtolower(trim(isset($input['email']) ? (string)$input['email'] : ''));
        $timezone = trim(isset($input['timezone']) ? (string)$input['timezone'] : 'Asia/Ho_Chi_Minh');
        $openingTime = trim(isset($input['opening_time']) ? (string)$input['opening_time'] : '08:00');
        $closingTime = trim(isset($input['closing_time']) ? (string)$input['closing_time'] : '23:30');
        $description = trim(isset($input['description']) ? (string)$input['description'] : '');
        $status = strtolower(trim(isset($input['status']) ? (string)$input['status'] : 'inactive'));
        $latitude = isset($input['latitude']) && $input['latitude'] !== '' ? (float)$input['latitude'] : null;
        $longitude = isset($input['longitude']) && $input['longitude'] !== '' ? (float)$input['longitude'] : null;
        $screens = isset($input['screens']) && is_array($input['screens']) ? array_values($input['screens']) : array();

        $errors = array();
        if (!preg_match('/^AUR-[A-Z0-9][A-Z0-9-]{1,16}$/', $code)) $errors['theater_code'] = 'Mã rạp phải bắt đầu bằng AUR- và chỉ gồm chữ in hoa, số, dấu gạch.';
        if (mb_strlen($name,'UTF-8') < 4 || mb_strlen($name,'UTF-8') > 150) $errors['name'] = 'Tên rạp phải có từ 4 đến 150 ký tự.';
        if (mb_strlen($address,'UTF-8') < 8 || mb_strlen($address,'UTF-8') > 255) $errors['address'] = 'Địa chỉ chi tiết phải có từ 8 đến 255 ký tự.';
        if (!preg_match('/^\d{2}$/',$provinceCode)) $errors['city'] = 'Vui lòng chọn tỉnh/thành phố trong danh sách.';
        if (!preg_match('/^\d{3}$/',$districtCode)) $errors['district'] = 'Vui lòng chọn quận/huyện trong danh sách.';
        if (!isset($errors['city']) && !isset($errors['district'])) {
            $provinceEsc=$this->db->real_escape_string($provinceCode); $districtEsc=$this->db->real_escape_string($districtCode);
            $location=$this->requiredRows("SELECT p.name province_name,d.name district_name FROM administrative_provinces p INNER JOIN administrative_districts d ON d.province_code=p.code WHERE p.code='{$provinceEsc}' AND d.code='{$districtEsc}' AND p.is_active=1 AND d.is_active=1 LIMIT 1",'Không thể đối chiếu địa chỉ trong aurora_db.');
            if (!$location) $errors['district']='Quận/huyện không thuộc tỉnh/thành phố đã chọn.';
            else { $city=$location[0]['province_name']==='Hồ Chí Minh'?'TP. Hồ Chí Minh':$location[0]['province_name']; $district=$location[0]['district_name']; }
        }
        if ($ward !== '' && mb_strlen($ward,'UTF-8') > 100) $errors['ward']='Phường/xã không được quá 100 ký tự.';
        if (!preg_match('/^[0-9+().\-\s]{8,20}$/',$phone)) $errors['phone']='Vui lòng nhập số điện thoại rạp hợp lệ.';
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) $errors['email']='Vui lòng nhập email liên hệ hợp lệ.';
        if ($timezone !== 'Asia/Ho_Chi_Minh') $errors['timezone']='Múi giờ vận hành không được hỗ trợ.';
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$openingTime)) $errors['opening_time']='Giờ mở cửa không hợp lệ.';
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$closingTime) || $openingTime===$closingTime) $errors['closing_time']='Giờ đóng cửa không hợp lệ.';
        if ($latitude !== null && ($latitude < -90 || $latitude > 90)) $errors['latitude']='Vĩ độ phải nằm trong khoảng -90 đến 90.';
        if ($longitude !== null && ($longitude < -180 || $longitude > 180)) $errors['longitude']='Kinh độ phải nằm trong khoảng -180 đến 180.';
        if (mb_strlen($description,'UTF-8') > 500) $errors['description']='Mô tả không được quá 500 ký tự.';
        if (!in_array($status,array('active','inactive','maintenance'),true)) $errors['status']='Trạng thái rạp không hợp lệ.';
        if (count($screens) < 1 || count($screens) > 30) $errors['screens']='Mỗi rạp phải có từ 1 đến 30 phòng chiếu trước khi lưu.';

        $normalizedScreens=array(); $screenCodes=array(); $screenIds=array();
        $allowedTypes=array('STANDARD','IMAX','3D_DOLBY_ATMOS','4DX','VIP_STARIUM');
        $allowedScreenStatuses=array('active','paused','cleaning','closed');
        foreach ($screens as $index=>$screen) {
            $screenId=isset($screen['id'])?(int)$screen['id']:0;
            $screenCode=strtoupper(trim(isset($screen['screen_code'])?(string)$screen['screen_code']:''));
            $screenName=trim(isset($screen['name'])?(string)$screen['name']:'');
            $screenType=strtoupper(trim(isset($screen['screen_type'])?(string)$screen['screen_type']:'STANDARD'));
            $totalSeats=isset($screen['total_seats'])?(int)$screen['total_seats']:0;
            $seatsPerRow=isset($screen['seats_per_row'])?(int)$screen['seats_per_row']:10;
            $screenStatus=strtolower(trim(isset($screen['status'])?(string)$screen['status']:'active'));
            $label='Phòng '.($index+1).': ';
            if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/',$screenCode)) $errors['screens']=$label.'mã phòng chỉ gồm chữ in hoa, số và dấu gạch.';
            if (mb_strlen($screenName,'UTF-8') < 2 || mb_strlen($screenName,'UTF-8') > 100) $errors['screens']=$label.'tên phòng không hợp lệ.';
            if (!in_array($screenType,$allowedTypes,true)) $errors['screens']=$label.'loại phòng không hợp lệ.';
            if ($totalSeats < 8 || $totalSeats > 500) $errors['screens']=$label.'số ghế phải từ 8 đến 500.';
            if ($seatsPerRow < 4 || $seatsPerRow > 30 || ($totalSeats > 0 && ceil($totalSeats/$seatsPerRow)>26)) $errors['screens']=$label.'số ghế mỗi hàng không hợp lệ.';
            if (!in_array($screenStatus,$allowedScreenStatuses,true)) $errors['screens']=$label.'trạng thái không hợp lệ.';
            if (isset($screenCodes[$screenCode])) $errors['screens']='Mã phòng '.$screenCode.' bị trùng trong danh sách.';
            $screenCodes[$screenCode]=1;
            if ($screenId>0) { if (isset($screenIds[$screenId])) $errors['screens']='Danh sách phòng có dữ liệu trùng.'; $screenIds[$screenId]=1; }
            $normalizedScreens[]=array('id'=>$screenId,'screen_code'=>$screenCode,'name'=>$screenName,'screen_type'=>$screenType,'total_seats'=>$totalSeats,'seats_per_row'=>$seatsPerRow,'status'=>$screenStatus);
        }
        if (!empty($errors)) jsonResponse(array('success'=>false,'message'=>'Chưa thể lưu rạp. Vui lòng hoàn tất thông tin và phòng chiếu.','errors'=>$errors),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $codeEsc=$this->db->real_escape_string($code); $nameEsc=$this->db->real_escape_string($name); $cityEsc=$this->db->real_escape_string($city);
        $exclude=$isEditing?' AND id<>'.$theaterId:'';
        if ((int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE theater_code='{$codeEsc}'{$exclude}")) jsonResponse(array('success'=>false,'message'=>'Mã rạp đã tồn tại.','errors'=>array('theater_code'=>'Mã rạp này đã được sử dụng.')),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ((int)$this->scalar("SELECT COUNT(*) FROM theaters WHERE LOWER(name)=LOWER('{$nameEsc}') AND LOWER(city)=LOWER('{$cityEsc}'){$exclude}")) jsonResponse(array('success'=>false,'message'=>'Rạp cùng tên trong thành phố này đã tồn tại.','errors'=>array('name'=>'Tên rạp bị trùng.')),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        foreach ($normalizedScreens as $screen) {
            $screenCodeEsc=$this->db->real_escape_string($screen['screen_code']);
            $screenExclude=$screen['id']>0?' AND id<>'.(int)$screen['id']:'';
            if ((int)$this->scalar("SELECT COUNT(*) FROM screens WHERE screen_code='{$screenCodeEsc}'{$screenExclude}")) jsonResponse(array('success'=>false,'message'=>'Mã phòng '.$screen['screen_code'].' đã được sử dụng trong hệ thống.','errors'=>array('screens'=>'Hãy chọn mã phòng khác.')),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($screen['id']>0 && (!$isEditing || !(int)$this->scalar('SELECT COUNT(*) FROM screens WHERE id='.(int)$screen['id'].' AND theater_id='.$theaterId))) jsonResponse(array('success'=>false,'message'=>'Phòng chỉnh sửa không thuộc rạp đã chọn.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu giao dịch lưu rạp.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            if ($isEditing) {
                $stmt=$this->db->prepare("UPDATE theaters SET theater_code=?,name=?,address=?,ward=?,district=?,city=?,phone=?,email=?,timezone=?,opening_time=?,closing_time=?,latitude=?,longitude=?,description=?,total_screens=?,status=?,updated_at=NOW() WHERE id=?"); // Cập nhật dữ liệu (UPDATE) trên bảng `theaters`
                $screenCount=count($normalizedScreens);
                if (!$stmt) throw new Exception($this->db->error);
                $stmt->bind_param('sssssssssssddsisi',$code,$name,$address,$ward,$district,$city,$phone,$email,$timezone,$openingTime,$closingTime,$latitude,$longitude,$description,$screenCount,$status,$theaterId);
            } else {
                $stmt=$this->db->prepare("INSERT INTO theaters (theater_code,name,address,ward,district,city,phone,email,timezone,opening_time,closing_time,latitude,longitude,description,total_screens,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `theaters`
                $screenCount=count($normalizedScreens);
                if (!$stmt) throw new Exception($this->db->error);
                $stmt->bind_param('sssssssssssddsis',$code,$name,$address,$ward,$district,$city,$phone,$email,$timezone,$openingTime,$closingTime,$latitude,$longitude,$description,$screenCount,$status);
            }
            if (!$stmt->execute()) throw new Exception($stmt->error);
            if (!$isEditing) $theaterId=(int)$stmt->insert_id;
            $stmt->close();

            if ($isEditing) {
                $existing=$this->rows('SELECT id FROM screens WHERE theater_id='.$theaterId); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
                foreach ($existing as $oldScreen) if (!isset($screenIds[(int)$oldScreen['id']])) {
                    $oldId=(int)$oldScreen['id'];
                    if ((int)$this->scalar('SELECT COUNT(*) FROM showtimes WHERE screen_id='.$oldId)) throw new Exception('Không thể xóa phòng đã phát sinh lịch chiếu. Hãy chuyển phòng sang trạng thái đóng.');
                    if (!$this->db->query('DELETE FROM seats WHERE screen_id='.$oldId) || !$this->db->query('DELETE FROM screens WHERE id='.$oldId.' AND theater_id='.$theaterId)) throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi bảng `seats`
                }
            }

            foreach ($normalizedScreens as $screen) {
                $screenId=(int)$screen['id']; $oldSeatCount=0;
                if ($screenId>0) {
                    $oldSeatCount=(int)$this->scalar('SELECT COUNT(*) FROM seats WHERE screen_id='.$screenId);
                    if ($oldSeatCount !== (int)$screen['total_seats'] && (int)$this->scalar('SELECT COUNT(*) FROM showtimes WHERE screen_id='.$screenId)) throw new Exception('Không thể đổi số ghế của '.$screen['name'].' vì phòng đã có lịch chiếu.');
                    $sql="UPDATE screens SET screen_code='".$this->db->real_escape_string($screen['screen_code'])."',name='".$this->db->real_escape_string($screen['name'])."',screen_type='".$this->db->real_escape_string($screen['screen_type'])."',total_seats=".(int)$screen['total_seats'].",status='".$this->db->real_escape_string($screen['status'])."',updated_at=NOW() WHERE id={$screenId} AND theater_id={$theaterId}";
                    if (!$this->db->query($sql)) throw new Exception($this->db->error);
                } else {
                    $sql="INSERT INTO screens (theater_id,screen_code,name,screen_type,total_seats,projector_status,sound_system_status,hvac_temperature,lamp_hours,status,created_at,updated_at) VALUES ({$theaterId},'".$this->db->real_escape_string($screen['screen_code'])."','".$this->db->real_escape_string($screen['name'])."','".$this->db->real_escape_string($screen['screen_type'])."',".(int)$screen['total_seats'].",'online','online',22.5,0,'".$this->db->real_escape_string($screen['status'])."',NOW(),NOW())";
                    if (!$this->db->query($sql)) throw new Exception($this->db->error);
                    $screenId=(int)$this->db->insert_id;
                }
                if ($oldSeatCount !== (int)$screen['total_seats']) {
                    if (!$this->db->query('DELETE FROM seats WHERE screen_id='.$screenId)) throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi bảng `seats`
                    $seatStmt=$this->db->prepare('INSERT INTO seats (screen_id,seat_row,seat_number,seat_type) VALUES (?,?,?,?)'); // Thêm bản ghi mới (INSERT) vào bảng `seats`
                    if (!$seatStmt) throw new Exception($this->db->error);
                    for ($position=0;$position<(int)$screen['total_seats'];$position++) {
                        $rowIndex=(int)floor($position/(int)$screen['seats_per_row']);
                        $seatRow=chr(65+$rowIndex); $seatNumber=($position%(int)$screen['seats_per_row'])+1; $seatType=$rowIndex<2?'VIP':'STANDARD';
                        $seatStmt->bind_param('isis',$screenId,$seatRow,$seatNumber,$seatType);
                        if (!$seatStmt->execute()) throw new Exception($seatStmt->error);
                    }
                    $seatStmt->close();
                }
            }
            $actor=!empty($_SESSION['tms_user']['username'])?$_SESSION['tms_user']['username']:'admin';
            $actorEsc=$this->db->real_escape_string($actor); $action=$isEditing?'THEATER_UPDATED':'THEATER_CREATED';
            $detailEsc=$this->db->real_escape_string(($isEditing?'Cập nhật ':'Tạo ').$code.' - '.$name.' với '.count($normalizedScreens).' phòng chiếu.');
            if (!$this->db->query("INSERT INTO tms_cinema_scope_audits (actor_username,action_name,theater_id,screen_id,detail,created_at) VALUES ('{$actorEsc}','{$action}',{$theaterId},NULL,'{$detailEsc}',NOW())")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `tms_cinema_scope_audits`
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success'=>false,'message'=>'Không thể lưu rạp trong aurora_db: '.$error->getMessage()),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>true,'message'=>($isEditing?'Đã cập nhật ':'Đã tạo ').$name.' cùng '.count($normalizedScreens).' phòng chiếu.','data'=>array('id'=>$theaterId,'theater_code'=>$code,'name'=>$name,'status'=>$status,'total_screens'=>count($normalizedScreens))),$isEditing?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    /**
     * Quản lý tổng thêm phòng chiếu mới cho một rạp đang có và tự động tạo sơ đồ ghế
     * theo số lượng từng phân loại (STANDARD, VIP, COUPLE) vào aurora_db.
     */
    public function createCinemaScreen()
    {
        requireAdmin();
        $input = requestJson();
        $theaterId = isset($input['theater_id']) ? (int)$input['theater_id'] : 0;
        $name = trim(isset($input['name']) ? (string)$input['name'] : '');
        $screenCode = strtoupper(trim(isset($input['screen_code']) ? (string)$input['screen_code'] : ''));
        $screenType = strtoupper(trim(isset($input['screen_type']) ? (string)$input['screen_type'] : '2D'));
        $status = strtolower(trim(isset($input['status']) ? (string)$input['status'] : 'active'));
        $standardSeats = isset($input['standard_seats']) ? (int)$input['standard_seats'] : 0;
        $vipSeats = isset($input['vip_seats']) ? (int)$input['vip_seats'] : 0;
        $coupleSeats = isset($input['couple_seats']) ? (int)$input['couple_seats'] : 0;
        $seatsPerRow = isset($input['seats_per_row']) ? (int)$input['seats_per_row'] : 12;

        if ($theaterId <= 0) {
            jsonResponse(array('success' => false, 'message' => 'Vui lòng chọn rạp cần thêm phòng chiếu.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $theater = $this->row('SELECT id, name, theater_code, status FROM theaters WHERE id=' . $theaterId . ' LIMIT 1'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        if (!$theater) {
            jsonResponse(array('success' => false, 'message' => 'Không tìm thấy cụm rạp trong aurora_db.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $allowedTypes = array('2D', '3D', 'IMAX', '4DX', 'VIP', 'STANDARD');
        if (!in_array($screenType, $allowedTypes, true)) $screenType = '2D';
        if (!in_array($status, array('active', 'inactive'), true)) $status = 'active';
        if ($seatsPerRow < 6 || $seatsPerRow > 24) {
            jsonResponse(array('success' => false, 'message' => 'Số ghế mỗi hàng phải từ 6 đến 24.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($standardSeats < 0 || $vipSeats < 0 || $coupleSeats < 0) {
            jsonResponse(array('success' => false, 'message' => 'Số lượng ghế theo phân loại không được âm.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $totalSeats = $standardSeats + $vipSeats + $coupleSeats;
        if ($totalSeats < 10 || $totalSeats > 500) {
            jsonResponse(array('success' => false, 'message' => 'Tổng số ghế của phòng chiếu phải từ 10 đến 500 ghế.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $existingCount = (int)$this->scalar('SELECT COUNT(*) FROM screens WHERE theater_id=' . $theaterId);
        if ($name === '') {
            $name = 'Phòng ' . str_pad((string)($existingCount + 1), 2, '0', STR_PAD_LEFT);
        }
        if ($screenCode === '') {
            $screenCode = 'P' . str_pad((string)($existingCount + 1), 2, '0', STR_PAD_LEFT);
        }
        $nameEsc = $this->db->real_escape_string($name);
        $codeEsc = $this->db->real_escape_string($screenCode);
        if ((int)$this->scalar("SELECT COUNT(*) FROM screens WHERE theater_id={$theaterId} AND (LOWER(name)=LOWER('{$nameEsc}') OR UPPER(screen_code)=UPPER('{$codeEsc}'))") > 0) {
            jsonResponse(array('success' => false, 'message' => 'Tên phòng hoặc mã phòng đã tồn tại trong rạp này. Vui lòng chọn tên/mã khác.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        // Tạo danh sách nhãn hàng ghế chuẩn rạp chiếu phim (bỏ chữ I để tránh nhầm với số 1)
        $rowLabels = array('A','B','C','D','E','F','G','H','J','K','L','M','N','P','Q','R','S','T','U','V','W','X','Y','Z','AA','AB','AC','AD');
        $generatedSeats = array();
        $rowCursor = 0;

        // 1) Hàng đầu: Ghế Thường (STANDARD)
        $remStd = $standardSeats;
        while ($remStd > 0) {
            $rowLabel = isset($rowLabels[$rowCursor]) ? $rowLabels[$rowCursor] : ('R' . ($rowCursor + 1));
            $take = min($seatsPerRow, $remStd);
            for ($n = 1; $n <= $take; $n++) {
                $generatedSeats[] = array('row' => $rowLabel, 'number' => $n, 'type' => 'STANDARD');
            }
            $remStd -= $take;
            $rowCursor++;
        }

        // 2) Hàng giữa: Ghế VIP (VIP)
        $remVip = $vipSeats;
        while ($remVip > 0) {
            $rowLabel = isset($rowLabels[$rowCursor]) ? $rowLabels[$rowCursor] : ('R' . ($rowCursor + 1));
            $take = min($seatsPerRow, $remVip);
            for ($n = 1; $n <= $take; $n++) {
                $generatedSeats[] = array('row' => $rowLabel, 'number' => $n, 'type' => 'VIP');
            }
            $remVip -= $take;
            $rowCursor++;
        }

        // 3) Hàng cuối: Ghế Đôi (COUPLE — mỗi hàng tối đa floor(seatsPerRow / 2) ghế đôi, tối thiểu 4)
        $couplePerRow = max(4, (int)floor($seatsPerRow / 2));
        $remCouple = $coupleSeats;
        while ($remCouple > 0) {
            $rowLabel = isset($rowLabels[$rowCursor]) ? $rowLabels[$rowCursor] : ('R' . ($rowCursor + 1));
            $take = min($couplePerRow, $remCouple);
            for ($n = 1; $n <= $take; $n++) {
                $generatedSeats[] = array('row' => $rowLabel, 'number' => $n, 'type' => 'COUPLE');
            }
            $remCouple -= $take;
            $rowCursor++;
        }

        $typeEsc = $this->db->real_escape_string($screenType);
        $statusEsc = $this->db->real_escape_string($status);
        $screenId = 0;

        if (!$this->beginDbTransaction()) {
            jsonResponse(array('success' => false, 'message' => 'Không thể mở giao dịch lưu phòng chiếu.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        try {
            $insertScreenSql = "INSERT INTO screens (theater_id, name, total_seats, screen_code, screen_type, projector_status, sound_system_status, hvac_temperature, lamp_hours, status)
                VALUES ({$theaterId}, '{$nameEsc}', {$totalSeats}, '{$codeEsc}', '{$typeEsc}', 'online', 'online', 22.0, 0, '{$statusEsc}')";
            if (!$this->db->query($insertScreenSql)) {
                throw new Exception($this->db->error);
            }
            $screenId = (int)$this->db->insert_id;

            $seatStmt = $this->db->prepare('INSERT INTO seats (screen_id, seat_row, seat_number, seat_type) VALUES (?, ?, ?, ?)'); // Thêm bản ghi mới (INSERT) vào bảng `seats`
            if (!$seatStmt) throw new Exception($this->db->error);
            foreach ($generatedSeats as $seat) {
                $sRow = $seat['row'];
                $sNum = (int)$seat['number'];
                $sType = $seat['type'];
                $seatStmt->bind_param('isis', $screenId, $sRow, $sNum, $sType);
                if (!$seatStmt->execute()) throw new Exception($seatStmt->error);
            }
            $seatStmt->close();

            $newTotalScreens = (int)$this->scalar('SELECT COUNT(*) FROM screens WHERE theater_id=' . $theaterId);
            if (!$this->db->query("UPDATE theaters SET total_screens={$newTotalScreens}, status=IF(status='inactive' AND '{$statusEsc}'='active','active',status) WHERE id={$theaterId}")) { // Cập nhật dữ liệu (UPDATE) trên bảng `theaters`
                throw new Exception($this->db->error);
            }

            $actor = !empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'admin_tong';
            $actorEsc = $this->db->real_escape_string($actor);
            $detailEsc = $this->db->real_escape_string("Thêm phòng {$name} ({$screenCode}, {$screenType}) cho {$theater['name']} với {$totalSeats} ghế (Thường: {$standardSeats}, VIP: {$vipSeats}, Đôi: {$coupleSeats}).");
            $this->db->query("INSERT INTO tms_cinema_scope_audits (actor_username, action_name, theater_id, screen_id, detail, created_at) VALUES ('{$actorEsc}', 'SCREEN_CREATED', {$theaterId}, {$screenId}, '{$detailEsc}', NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `tms_cinema_scope_audits`

            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $error) {
            $this->rollbackDbTransaction();
            jsonResponse(array('success' => false, 'message' => 'Không thể tạo phòng chiếu trong aurora_db: ' . $error->getMessage()), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        jsonResponse(array(
            'success' => true,
            'message' => "Đã tạo {$name} ({$screenCode}) cho {$theater['name']} kèm sơ đồ {$totalSeats} ghế ({$rowCursor} hàng).",
            'data' => array(
                'id' => $screenId,
                'theater_id' => $theaterId,
                'name' => $name,
                'screen_code' => $screenCode,
                'screen_type' => $screenType,
                'total_seats' => $totalSeats,
                'status' => $status,
                'seat_summary' => array(
                    'total' => $totalSeats,
                    'standard' => $standardSeats,
                    'vip' => $vipSeats,
                    'couple' => $coupleSeats,
                    'rows' => $rowCursor,
                    'seats_per_row' => $seatsPerRow
                )
            )
        ), 201);
    }

    public function updateShowtimeSeatLocks()
    {
        requireAdmin();
        $role = $this->getCurrentRole();
        if (!in_array($role, array('super_admin','cinema_admin'), true)) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng hoặc Quản lý rạp được khóa ghế theo suất chiếu.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->ensureCinemaOwnershipSchema();
        $this->ensureShowtimeSeatLockSchema();
        $input = requestJson();
        $showtimeId = isset($input['showtime_id']) ? (int)$input['showtime_id'] : 0;
        $mode = isset($input['mode']) ? strtolower(trim((string)$input['mode'])) : '';
        $reason = isset($input['reason']) ? trim((string)$input['reason']) : '';
        $seatIds = isset($input['seat_ids']) && is_array($input['seat_ids']) ? array_values(array_unique(array_map('intval',$input['seat_ids']))) : array();
        $validIds = array(); foreach ($seatIds as $seatId) if ($seatId > 0) $validIds[] = $seatId; $seatIds = $validIds;
        if ($showtimeId <= 0 || empty($seatIds) || count($seatIds) > 200 || !in_array($mode,array('lock','unlock'),true)) jsonResponse(array('success'=>false,'message'=>'Dữ liệu khóa ghế không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($mode === 'lock' && $reason === '') $reason = 'Khóa ghế theo yêu cầu vận hành';
        $scope = $this->enforceCinemaScope('sc'); $scopeSql = $scope !== '' ? ' AND '.$scope : '';
        $showtimeRows = $this->rows("SELECT st.id,st.screen_id,st.starts_at,st.status FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.id={$showtimeId}{$scopeSql} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
        if (empty($showtimeRows)) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy suất chiếu trong phạm vi rạp được phân quyền.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $screenId = (int)$showtimeRows[0]['screen_id'];
        // Ghế COUPLE được bố trí thành từng cặp liên tiếp (1-2, 3-4...).
        // Luôn mở rộng request thành đủ cặp ở backend để không thể khóa lệch
        // một nửa ghế đôi bằng cách sửa payload từ trình duyệt.
        $requestedIdSql = implode(',',$seatIds);
        $pairRows = $this->rows("SELECT pair_seat.id FROM seats selected_seat INNER JOIN seats pair_seat
            ON pair_seat.screen_id=selected_seat.screen_id AND pair_seat.seat_row=selected_seat.seat_row
            AND pair_seat.seat_type='COUPLE'
            AND pair_seat.seat_number=IF(MOD(selected_seat.seat_number,2)=1,selected_seat.seat_number+1,selected_seat.seat_number-1)
            WHERE selected_seat.screen_id={$screenId} AND selected_seat.seat_type='COUPLE' AND selected_seat.id IN ({$requestedIdSql})");
        foreach ($pairRows as $pairRow) $seatIds[] = (int)$pairRow['id'];
        $seatIds = array_values(array_unique($seatIds));
        if (count($seatIds) > 200) jsonResponse(array('success'=>false,'message'=>'Chỉ được cập nhật tối đa 200 vị trí ghế mỗi lần.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $idSql = implode(',',$seatIds);
        if ((int)$this->scalar("SELECT COUNT(*) FROM seats WHERE screen_id={$screenId} AND id IN ({$idSql})") !== count($seatIds)) jsonResponse(array('success'=>false,'message'=>'Một hoặc nhiều ghế không thuộc phòng chiếu của suất này.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($mode === 'lock') {
            if ((int)$this->scalar("SELECT COUNT(*) FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE b.showtime_id={$showtimeId} AND bs.seat_id IN ({$idSql}) AND b.status NOT IN ('CANCELLED','EXPIRED')") > 0) jsonResponse(array('success'=>false,'message'=>'Không thể khóa ghế đã được khách đặt.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ((int)$this->scalar("SELECT COUNT(*) FROM seat_holds WHERE showtime_id={$showtimeId} AND seat_id IN ({$idSql}) AND expires_at>NOW()") > 0) jsonResponse(array('success'=>false,'message'=>'Một hoặc nhiều ghế đang được khách giữ tạm thời. Vui lòng thử lại sau.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $actor = !empty($_SESSION['tms_user']['full_name']) ? $_SESSION['tms_user']['full_name'] : (!empty($_SESSION['tms_user']['username']) ? $_SESSION['tms_user']['username'] : 'Quản trị viên');
        $actorEsc = $this->db->real_escape_string($actor); $reasonEsc = $this->db->real_escape_string(substr($reason,0,255));
        if (!$this->beginDbTransaction()) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu cập nhật khóa ghế.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        try {
            foreach ($seatIds as $seatId) {
                if ($mode === 'lock') {
                    if (!$this->db->query("INSERT INTO tms_showtime_seat_locks (showtime_id,seat_id,reason,locked_by,locked_at,updated_at) VALUES ({$showtimeId},{$seatId},'{$reasonEsc}','{$actorEsc}',NOW(),NOW()) ON DUPLICATE KEY UPDATE reason='{$reasonEsc}',locked_by='{$actorEsc}',updated_at=NOW()")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `tms_showtime_seat_locks`
                } else {
                    if (!$this->db->query("DELETE FROM tms_showtime_seat_locks WHERE showtime_id={$showtimeId} AND seat_id={$seatId}")) throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi bảng `tms_showtime_seat_locks`
                }
                if (!$this->db->query("INSERT INTO tms_showtime_seat_lock_logs (showtime_id,seat_id,action_name,reason,performed_by,created_at) VALUES ({$showtimeId},{$seatId},'{$mode}','{$reasonEsc}','{$actorEsc}',NOW())")) throw new Exception($this->db->error); // Thêm bản ghi mới (INSERT) vào bảng `tms_showtime_seat_lock_logs`
            }
            if (!$this->commitDbTransaction()) throw new Exception($this->db->error);
        } catch (Exception $e) { $this->rollbackDbTransaction(); jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật khóa ghế: '.$e->getMessage()),500); }
        jsonResponse(array('success'=>true,'message'=>$mode==='lock' ? 'Đã khóa '.count($seatIds).' ghế cho suất chiếu.' : 'Đã mở khóa '.count($seatIds).' ghế cho suất chiếu.','data'=>array('showtime_id'=>$showtimeId,'seat_ids'=>$seatIds,'mode'=>$mode))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    public function report()
    {
        $role = $this->getCurrentRole();
        $from = isset($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-6 days'));
        $to = isset($_GET['to']) ? $_GET['to'] : date('Y-m-d');
        $from = $this->db->real_escape_string($from);
        $to = $this->db->real_escape_string($to);

        $daily = $this->rows("SELECT * FROM revenue_logs WHERE log_date BETWEEN '{$from}' AND '{$to}' ORDER BY log_date"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `revenue_logs`
        $summary = $this->rows("SELECT COALESCE(SUM(total_revenue),0) total_revenue, COALESCE(SUM(ticket_sales),0) ticket_sales, COALESCE(SUM(concession_sales),0) concession_sales, COALESCE(SUM(total_tickets),0) total_tickets, COALESCE(AVG(occupancy_rate),0) occupancy_rate FROM revenue_logs WHERE log_date BETWEEN '{$from}' AND '{$to}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `revenue_logs`
        $summaryRow = isset($summary[0]) ? $summary[0] : array();

        // Thống kê theo phương thức và kênh bán (hữu ích cho Kế toán & Quản lý tổng)
        $byChannel = $this->rows("SELECT channel, COUNT(*) count, COALESCE(SUM(amount), 0) total FROM transactions WHERE status = 'paid' GROUP BY channel"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `transactions`
        $byMethod = $this->rows("SELECT payment_method, COUNT(*) count, COALESCE(SUM(amount), 0) total FROM transactions WHERE status = 'paid' GROUP BY payment_method"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `transactions`

        jsonResponse(array(
            'success' => true,
            'data' => array(
                'from' => $from,
                'to' => $to,
                'role' => $role,
                'summary' => $summaryRow,
                'daily' => $daily,
                'channels' => $byChannel,
                'payment_methods' => $byMethod,
            )
        ));
    }

    private function scalar($sql)
    {
        $result = $this->db->query($sql);
        $row = $result ? $result->fetch_row() : array(0);
        if (!isset($row[0]) || $row[0] === null) {
            return 0;
        }
        // Preserve decimal aggregates such as occupancy/revenue while keeping
        // count queries as integers for API consumers.
        return strpos((string)$row[0], '.') !== false ? (float)$row[0] : (int)$row[0];
    }

    private function tableExists($table)
    {
        $tableEsc = $this->db->real_escape_string($table);
        $result = $this->db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `information_schema`
        return $result && $result->num_rows > 0;
    }

    private function columnExists($table, $column)
    {
        $tableEsc=$this->db->real_escape_string($table);$columnEsc=$this->db->real_escape_string($column);
        return (int)$this->scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' AND COLUMN_NAME='{$columnEsc}'")>0;
    }

    private function ensureScheduleDeleteIntegrity()
    {
        $cascadeTables = array(
            'seat_holds' => 'fk_seat_holds_showtime',
            'tms_schedule_details' => 'fk_tms_schedule_details_showtime',
            'tms_showtime_ticket_types' => 'fk_tms_showtime_ticket_types_showtime'
        );
        foreach ($cascadeTables as $table => $constraint) {
            if (!$this->tableExists($table)) continue;
            if (!$this->db->query("DELETE child_row FROM `{$table}` child_row LEFT JOIN showtimes s ON s.id=child_row.showtime_id WHERE s.id IS NULL")) { // Xóa bản ghi (DELETE) khỏi bảng `showtimes`
                error_log('Aurora orphan cleanup failed for '.$table.': '.$this->db->error);
                jsonResponse(array('success'=>false, 'message'=>'Không thể chuẩn bị toàn vẹn dữ liệu lịch chiếu trong aurora_db.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if (!$this->ensureShowtimeForeignKey($table, $constraint, 'CASCADE')) {
                error_log('Aurora foreign key setup failed for '.$table.': '.$this->db->error);
                jsonResponse(array('success'=>false, 'message'=>'Không thể thiết lập ràng buộc dữ liệu lịch chiếu trong aurora_db.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }

        $eventTables = array(
            'customer_schedule_events' => 'fk_customer_schedule_events_showtime',
            'customer_theater_schedule_events' => 'fk_customer_theater_schedule_events_showtime',
            'customer_theater_detail_events' => 'fk_customer_theater_detail_events_showtime'
        );
        foreach ($eventTables as $table => $constraint) {
            if (!$this->tableExists($table)) continue;
            if (!$this->db->query("UPDATE `{$table}` event_row LEFT JOIN showtimes s ON s.id=event_row.showtime_id SET event_row.showtime_id=NULL WHERE event_row.showtime_id IS NOT NULL AND s.id IS NULL")) { // Cập nhật dữ liệu (UPDATE) trên bảng `showtimes`
                error_log('Aurora event cleanup failed for '.$table.': '.$this->db->error);
                jsonResponse(array('success'=>false, 'message'=>'Không thể chuẩn bị dữ liệu theo dõi lịch chiếu trong aurora_db.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if (!$this->ensureShowtimeForeignKey($table, $constraint, 'SET NULL')) {
                error_log('Aurora event foreign key setup failed for '.$table.': '.$this->db->error);
                jsonResponse(array('success'=>false, 'message'=>'Không thể thiết lập ràng buộc dữ liệu theo dõi lịch chiếu trong aurora_db.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
    }

    private function ensureShowtimeForeignKey($table, $constraint, $deleteRule)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $constraint)) return false;
        $rule = strtoupper($deleteRule) === 'SET NULL' ? 'SET NULL' : 'CASCADE';
        $tableEsc = $this->db->real_escape_string($table);
        $existing = $this->db->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' AND COLUMN_NAME='showtime_id' AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='showtimes' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `information_schema`
        if (!$existing) return false;
        if ($existing->num_rows > 0) return true;
        return (bool)$this->db->query("ALTER TABLE `{$table}` ADD CONSTRAINT `{$constraint}` FOREIGN KEY (`showtime_id`) REFERENCES `showtimes` (`id`) ON DELETE {$rule}"); // Xóa bản ghi (DELETE) khỏi CSDL aurora_db
    }

    private function row($sql)
    {
        $result = $this->db->query($sql);
        return $result ? $result->fetch_assoc() : null;
    }

    /** Execute a required SELECT and expose a stable API error instead of an empty ledger. */
    private function requiredRow($sql, $message)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            error_log('Aurora TMS query failed: '.$this->db->error.' | SQL: '.$sql);
            jsonResponse(array('success'=>false,'message'=>$message),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        return $result->fetch_assoc();
    }

    private function rows($sql)
    {
        $result = $this->db->query($sql);
        $rows = array();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** Execute a required list SELECT and fail loudly when aurora_db rejects it. */
    private function requiredRows($sql, $message)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            error_log('Aurora TMS query failed: '.$this->db->error.' | SQL: '.$sql);
            jsonResponse(array('success'=>false,'message'=>$message),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        return $rows;
    }

    private function numberFields($row, $fields)
    {
        foreach ($fields as $field) {
            if (isset($row[$field])) {
                $row[$field] = (float)$row[$field];
            }
        }
        return $row;
    }

    private function preparedRows($sql, $types, $params)
    {
        $stmt = $this->prepare($sql, $types, $params);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }

    private function execute($sql, $types, $params)
    {
        $stmt = $this->prepare($sql, $types, $params);
        if (!$stmt->execute()) {
            jsonResponse(array('success' => false, 'message' => $stmt->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    private function prepare($sql, $types, $params)
    {
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            jsonResponse(array('success' => false, 'message' => $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($types !== '') {
            $refs = array($types);
            foreach ($params as $key => $value) {
                $refs[] = &$params[$key];
            }
            call_user_func_array(array($stmt, 'bind_param'), $refs);
        }
        return $stmt;
    }
}
