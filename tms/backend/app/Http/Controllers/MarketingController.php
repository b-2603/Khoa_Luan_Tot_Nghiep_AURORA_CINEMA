<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/MarketingController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: showtimes, movies, movie_plans, theaters, screens, promotions, vouchers, products
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

class MarketingController // Lớp Controller/Service xử lý nghiệp vụ: MarketingController
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    private function rows($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) jsonResponse(array('success' => false, 'message' => 'Không thể đọc dữ liệu Marketing từ aurora_db: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        $result->free();
        return $rows;
    }

    private function scalar($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) jsonResponse(array('success' => false, 'message' => 'Không thể đọc dữ liệu Marketing từ aurora_db: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $row = $result->fetch_row();
        $result->free();
        return isset($row[0]) ? $row[0] : 0;
    }

    private function genreOptions()
    {
        $options=array('Hành động','Phiêu lưu','Hoạt hình','Hài hước','Tâm lý','Tình cảm','Khoa học viễn tưởng','Kinh dị','Giật gân','Bí ẩn','Tội phạm','Gia đình','Âm nhạc','Tài liệu','Võ thuật','Thể thao','Lịch sử','Chiến tranh');
        $rows=$this->rows("SELECT genre FROM movies WHERE genre IS NOT NULL AND TRIM(genre)<>''"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movies`
        foreach($rows as $row){$parts=explode(',',(string)$row['genre']);foreach($parts as $part){$genre=trim($part);if($genre!==''&&!in_array($genre,$options,true))$options[]=$genre;}}
        natcasesort($options);
        return array_values($options);
    }

    private function movieLanguageOptions()
    {
        return $this->rows("SELECT code,name_vi,name_en FROM movie_audio_languages WHERE status='active' ORDER BY sort_order,name_vi"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movie_audio_languages`
    }

    private function movieSubtitleOptions()
    {
        return $this->rows("SELECT code,label_vi,label_en FROM movie_subtitle_options WHERE status='active' ORDER BY sort_order,label_vi"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movie_subtitle_options`
    }

    private function moviePlanReasonOptions()
    {
        return $this->rows("SELECT code,label_vi,description_vi FROM movie_plan_reason_options WHERE status='active' ORDER BY sort_order,label_vi"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movie_plan_reason_options`
    }

    private function activeMovieCatalogValueExists($table, $column, $value)
    {
        $allowed = array('movie_audio_languages'=>array('name_vi'), 'movie_subtitle_options'=>array('label_vi'));
        if (!isset($allowed[$table]) || !in_array($column, $allowed[$table], true)) return false;
        $valueEsc = $this->db->real_escape_string(trim((string)$value));
        return (int)$this->scalar("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`='{$valueEsc}' AND status='active'") === 1;
    }

    private function columnExists($table, $column)
    {
        $tableEsc = $this->db->real_escape_string($table);
        $columnEsc = $this->db->real_escape_string($column);
        return (int)$this->scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' AND COLUMN_NAME='{$columnEsc}'") > 0;
    }

    private function actor($write)
    {
        $user = requireAdmin();
        $role = AdminController::normalizeRole($user['role']);
        if (!in_array($role, array('super_admin', 'marketing_manager'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chức năng này chỉ dành cho Quản lý Marketing hoặc Quản lý tổng.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($write && $role === 'super_admin' && isset($_GET['read_only'])) {
            jsonResponse(array('success' => false, 'message' => 'Phiên xem của Quản lý tổng không cho phép thay đổi dữ liệu.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        return $user;
    }

    public function ensureSchema()
    {
        $queries = array(
            "CREATE TABLE IF NOT EXISTS marketing_campaigns (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_code VARCHAR(40) NOT NULL UNIQUE,
                name VARCHAR(180) NOT NULL,
                objective VARCHAR(255) NULL,
                channel VARCHAR(80) NOT NULL DEFAULT 'Đa kênh',
                budget DECIMAL(14,2) NOT NULL DEFAULT 0,
                start_date DATE NULL,
                end_date DATE NULL,
                status ENUM('draft','planned','running','paused','completed') NOT NULL DEFAULT 'draft',
                owner_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_campaign_status (status, start_date, end_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_promotions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                promotion_code VARCHAR(40) NOT NULL UNIQUE,
                name VARCHAR(180) NOT NULL,
                discount_type ENUM('percent','amount','gift') NOT NULL DEFAULT 'percent',
                discount_value DECIMAL(12,2) NOT NULL DEFAULT 0,
                start_date DATE NULL,
                end_date DATE NULL,
                approval_status ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'draft',
                status ENUM('inactive','active','expired') NOT NULL DEFAULT 'inactive',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_promotion_status (status, approval_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_vouchers (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                voucher_code VARCHAR(40) NOT NULL UNIQUE,
                name VARCHAR(180) NOT NULL,
                discount_type ENUM('percent','amount') NOT NULL DEFAULT 'percent',
                discount_value DECIMAL(12,2) NOT NULL DEFAULT 0,
                quantity INT UNSIGNED NOT NULL DEFAULT 0,
                used_count INT UNSIGNED NOT NULL DEFAULT 0,
                start_date DATE NULL,
                end_date DATE NULL,
                status ENUM('draft','active','paused','expired') NOT NULL DEFAULT 'draft',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_voucher_status (status, end_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_contents (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(200) NOT NULL,
                content_type ENUM('banner','featured_movie','news') NOT NULL DEFAULT 'banner',
                placement VARCHAR(100) NOT NULL DEFAULT 'Trang chủ',
                summary TEXT NULL,
                media_url VARCHAR(500) NULL,
                publish_at DATETIME NULL,
                status ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_content_status (status, publish_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(200) NOT NULL,
                channel ENUM('email','push','sms','in_app') NOT NULL DEFAULT 'in_app',
                audience VARCHAR(160) NOT NULL DEFAULT 'Tất cả khách hàng',
                segment_id BIGINT UNSIGNED NULL,
                audience_count INT UNSIGNED NOT NULL DEFAULT 0,
                message TEXT NULL,
                image_name VARCHAR(255) NULL,
                image_mime VARCHAR(50) NULL,
                image_size INT UNSIGNED NOT NULL DEFAULT 0,
                image_data MEDIUMBLOB NULL,
                image_alt VARCHAR(255) NULL,
                action_label VARCHAR(80) NULL,
                action_url VARCHAR(500) NULL,
                scheduled_at DATETIME NULL,
                sent_at DATETIME NULL,
                sent_count INT UNSIGNED NOT NULL DEFAULT 0,
                status ENUM('draft','scheduled','sent','cancelled') NOT NULL DEFAULT 'draft',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_notification_status (status, scheduled_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_customer_segments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(180) NOT NULL,
                description VARCHAR(255) NULL,
                criteria_json TEXT NULL,
                estimated_size INT UNSIGNED NOT NULL DEFAULT 0,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_marketing_segment_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS movie_countries (
                id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                iso_code CHAR(2) NOT NULL UNIQUE,
                name_vi VARCHAR(100) NOT NULL UNIQUE,
                name_en VARCHAR(100) NOT NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_movie_country_status (status,sort_order,name_vi)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS movie_audio_languages (
                id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(20) NOT NULL UNIQUE,
                name_vi VARCHAR(80) NOT NULL UNIQUE,
                name_en VARCHAR(80) NOT NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_movie_audio_language_status (status,sort_order,name_vi)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS movie_subtitle_options (
                id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(40) NOT NULL UNIQUE,
                label_vi VARCHAR(120) NOT NULL UNIQUE,
                label_en VARCHAR(120) NOT NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_movie_subtitle_status (status,sort_order,label_vi)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS movie_plan_reason_options (
                id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(50) NOT NULL UNIQUE,
                label_vi VARCHAR(160) NOT NULL UNIQUE,
                description_vi VARCHAR(255) NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                KEY idx_movie_plan_reason_status (status,sort_order,label_vi)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_movie_plan_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                plan_id BIGINT UNSIGNED NOT NULL,
                action_name VARCHAR(40) NOT NULL,
                from_status VARCHAR(30) NULL,
                to_status VARCHAR(30) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                actor_name VARCHAR(120) NOT NULL,
                actor_role VARCHAR(40) NOT NULL,
                note TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_mkt_plan_history (plan_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_movie_plan_review_items (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                plan_id BIGINT UNSIGNED NOT NULL,
                review_round INT UNSIGNED NOT NULL DEFAULT 1,
                section_key VARCHAR(40) NOT NULL,
                section_label VARCHAR(120) NOT NULL DEFAULT '',
                field_key VARCHAR(60) NOT NULL DEFAULT '',
                field_label VARCHAR(120) NOT NULL,
                current_value TEXT NULL,
                comment TEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'open',
                created_by BIGINT UNSIGNED NULL,
                created_by_name VARCHAR(120) NOT NULL,
                created_at DATETIME NOT NULL,
                resolved_at DATETIME NULL,
                KEY idx_mkt_plan_review (plan_id,review_round,status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_promotion_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                promotion_id BIGINT UNSIGNED NOT NULL,
                action_name VARCHAR(40) NOT NULL,
                from_status VARCHAR(30) NULL,
                to_status VARCHAR(30) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                actor_name VARCHAR(120) NOT NULL,
                actor_role VARCHAR(40) NOT NULL,
                note TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_mkt_promotion_history (promotion_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS marketing_voucher_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                voucher_plan_id BIGINT UNSIGNED NOT NULL,
                action_name VARCHAR(40) NOT NULL,
                from_status VARCHAR(30) NULL,
                to_status VARCHAR(30) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                actor_name VARCHAR(120) NOT NULL,
                actor_role VARCHAR(40) NOT NULL,
                note TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_mkt_voucher_history (voucher_plan_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS promotion_theater_deployments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                promotion_id BIGINT UNSIGNED NOT NULL,voucher_id BIGINT UNSIGNED NOT NULL,theater_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'pending',received_by BIGINT UNSIGNED NULL,received_by_name VARCHAR(120) NULL,received_at DATETIME NULL,
                pos_button_label VARCHAR(50) NULL,pos_button_color VARCHAR(20) NOT NULL DEFAULT '#D99A1B',pos_button_icon VARCHAR(30) NOT NULL DEFAULT 'gift',
                pos_sort_order INT NOT NULL DEFAULT 0,applies_to VARCHAR(20) NOT NULL DEFAULT 'all',pos_enabled TINYINT(1) NOT NULL DEFAULT 0,
                configured_by BIGINT UNSIGNED NULL,configured_by_name VARCHAR(120) NULL,configured_at DATETIME NULL,
                redemption_count INT UNSIGNED NOT NULL DEFAULT 0,last_redeemed_at DATETIME NULL,created_at DATETIME NOT NULL,updated_at DATETIME NULL,
                UNIQUE KEY uq_promotion_theater (promotion_id,theater_id),KEY idx_promotion_deployment_theater (theater_id,status,pos_enabled),KEY idx_promotion_deployment_voucher (voucher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS promotion_department_assignments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,promotion_id BIGINT UNSIGNED NOT NULL,
                recipient_role VARCHAR(40) NOT NULL,recipient_label VARCHAR(120) NOT NULL,theater_id BIGINT UNSIGNED NULL,
                responsibility TEXT NOT NULL,due_date DATE NULL,status VARCHAR(30) NOT NULL DEFAULT 'assigned',
                assigned_by BIGINT UNSIGNED NOT NULL,assigned_by_name VARCHAR(120) NOT NULL,assigned_at DATETIME NOT NULL,
                accepted_at DATETIME NULL,completed_at DATETIME NULL,updated_at DATETIME NULL,
                KEY idx_promotion_assignment (promotion_id,status),KEY idx_promotion_recipient (recipient_role,theater_id,status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"
        );
        foreach ($queries as $query) {
            if (!$this->db->query($query)) jsonResponse(array('success' => false, 'message' => 'Không thể khởi tạo dữ liệu Marketing trong aurora_db: ' . $this->db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $planColumns = array(
            'marketing_owner_id' => 'BIGINT UNSIGNED NULL',
            'approval_status' => "VARCHAR(30) NOT NULL DEFAULT 'draft'",
            'submitted_by' => 'VARCHAR(120) NULL',
            'submitted_at' => 'DATETIME NULL',
            'reviewed_by' => 'VARCHAR(120) NULL',
            'reviewed_at' => 'DATETIME NULL',
            'approval_note' => 'TEXT NULL',
            'recommendation_reason' => 'TEXT NULL',
            'recommendation_reason_codes' => 'TEXT NULL',
            'recommendation_reason_detail' => 'TEXT NULL',
            'target_tickets' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'campaign_name' => 'VARCHAR(200) NULL',
            'marketing_budget' => 'DECIMAL(14,2) NOT NULL DEFAULT 0',
            'promotion_proposed' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'release_rights_status' => "VARCHAR(30) NOT NULL DEFAULT 'pending_verification'",
            'content_classification_status' => "VARCHAR(30) NOT NULL DEFAULT 'pending_review'"
        );
        foreach ($planColumns as $column => $definition) {
            if (!$this->columnExists('movie_plans', $column) && !$this->db->query("ALTER TABLE movie_plans ADD COLUMN `{$column}` {$definition}")) {
                jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp quy trình duyệt kế hoạch phim: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        $reviewColumns = array(
            'section_label' => "VARCHAR(120) NOT NULL DEFAULT ''",
            'field_key' => "VARCHAR(60) NOT NULL DEFAULT ''",
            'current_value' => 'TEXT NULL'
        );
        foreach ($reviewColumns as $column => $definition) {
            if (!$this->columnExists('marketing_movie_plan_review_items', $column) && !$this->db->query("ALTER TABLE marketing_movie_plan_review_items ADD COLUMN `{$column}` {$definition}")) {
                jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp dữ liệu phản hồi phê duyệt: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        $campaignColumns = array(
            'movie_id' => 'BIGINT UNSIGNED NULL',
            'target_audience' => "VARCHAR(180) NOT NULL DEFAULT 'Khách hàng Aurora Cinema'",
            'description' => 'TEXT NULL',
            'expected_reach' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'actual_reach' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'impressions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'clicks' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'conversions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'spent_budget' => 'DECIMAL(14,2) NOT NULL DEFAULT 0'
        );
        foreach ($campaignColumns as $column => $definition) {
            if (!$this->columnExists('marketing_campaigns', $column) && !$this->db->query("ALTER TABLE marketing_campaigns ADD COLUMN `{$column}` {$definition}")) {
                jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp dữ liệu chiến dịch Marketing: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        $promotionColumns = array(
            'description' => 'VARCHAR(255) NULL',
            'details' => 'TEXT NULL',
            'terms_text' => 'TEXT NULL',
            'category' => "VARCHAR(30) NOT NULL DEFAULT 'ticket'",
            'audience' => "VARCHAR(30) NOT NULL DEFAULT 'all'",
            'badge_text' => 'VARCHAR(60) NULL',
            'theme_color' => "VARCHAR(20) NOT NULL DEFAULT '#D99A1B'",
            'image_url' => 'VARCHAR(500) NULL',
            'min_order_amount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'max_discount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'usage_limit' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'is_featured' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'publication_status' => "VARCHAR(30) NOT NULL DEFAULT 'draft'",
            'submitted_by' => 'VARCHAR(120) NULL',
            'submitted_at' => 'DATETIME NULL',
            'reviewed_by' => 'VARCHAR(120) NULL',
            'reviewed_at' => 'DATETIME NULL',
            'review_note' => 'TEXT NULL',
            'published_by' => 'VARCHAR(120) NULL',
            'published_at' => 'DATETIME NULL',
            'voucher_id' => 'BIGINT UNSIGNED NULL',
            'benefit_type' => "VARCHAR(30) NOT NULL DEFAULT 'percent'",
            'benefit_title' => 'VARCHAR(150) NULL',
            'benefit_description' => 'TEXT NULL',
            'gift_product_id' => 'BIGINT UNSIGNED NULL',
            'gift_quantity' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'buy_quantity' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'get_quantity' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'application_scope' => "VARCHAR(20) NOT NULL DEFAULT 'order'",
            'redemption_instructions' => 'TEXT NULL',
            'source_type' => "VARCHAR(30) NOT NULL DEFAULT 'marketing_plan'",
            'admin_objective' => 'TEXT NULL',
            'coordination_note' => 'TEXT NULL'
        );
        foreach ($promotionColumns as $column => $definition) {
            if (!$this->columnExists('marketing_promotions', $column) && !$this->db->query("ALTER TABLE marketing_promotions ADD COLUMN `{$column}` {$definition}")) {
                jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp quy trình khuyến mãi: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        $approvalType = strtolower((string)$this->scalar("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_promotions' AND COLUMN_NAME='approval_status'"));
        if (strpos($approvalType, 'enum(') === 0 && !$this->db->query("ALTER TABLE marketing_promotions MODIFY approval_status VARCHAR(30) NOT NULL DEFAULT 'draft'")) {
            jsonResponse(array('success'=>false,'message'=>'Không thể mở rộng trạng thái duyệt khuyến mãi: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $promotionDiscountType = strtolower((string)$this->scalar("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_promotions' AND COLUMN_NAME='discount_type'"));
        if(strpos($promotionDiscountType,'enum(')===0&&!$this->db->query("ALTER TABLE marketing_promotions MODIFY discount_type VARCHAR(30) NOT NULL DEFAULT 'percent'"))jsonResponse(array('success'=>false,'message'=>'Không thể mở rộng loại quyền lợi CTKM: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->db->query("UPDATE marketing_promotions SET approval_status='pending_approval' WHERE approval_status='pending'"); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
        $marketingVoucherColumns=array(
            'description'=>'VARCHAR(255) NULL','terms_text'=>'TEXT NULL','audience'=>"VARCHAR(80) NOT NULL DEFAULT 'all'",
            'min_order_amount'=>'DECIMAL(12,2) NOT NULL DEFAULT 0','max_discount'=>'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'plan_objective'=>'VARCHAR(500) NULL',
            'approval_status'=>"VARCHAR(30) NOT NULL DEFAULT 'draft'",'submitted_by'=>'VARCHAR(120) NULL','submitted_at'=>'DATETIME NULL',
            'reviewed_by'=>'VARCHAR(120) NULL','reviewed_at'=>'DATETIME NULL','approval_note'=>'TEXT NULL',
            'published_by'=>'VARCHAR(120) NULL','published_at'=>'DATETIME NULL','core_voucher_id'=>'BIGINT UNSIGNED NULL'
        );
        foreach($marketingVoucherColumns as $column=>$definition){
            if(!$this->columnExists('marketing_vouchers',$column)&&!$this->db->query("ALTER TABLE marketing_vouchers ADD COLUMN `{$column}` {$definition}"))jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp quy trình kế hoạch voucher: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $marketingVoucherStatus=strtolower((string)$this->scalar("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_vouchers' AND COLUMN_NAME='status'"));
        if(strpos($marketingVoucherStatus,'enum(')===0&&!$this->db->query("ALTER TABLE marketing_vouchers MODIFY status VARCHAR(30) NOT NULL DEFAULT 'draft'"))jsonResponse(array('success'=>false,'message'=>'Không thể mở rộng trạng thái phát hành voucher: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->db->query("UPDATE marketing_vouchers SET approval_status='approved',reviewed_by='Dữ liệu kế thừa',reviewed_at=COALESCE(updated_at,created_at) WHERE status='active' AND approval_status='draft' AND created_by IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_vouchers`
        $voucherColumns = array(
            'short_description' => 'VARCHAR(255) NULL', 'details' => 'TEXT NULL', 'terms_text' => 'TEXT NULL',
            'category' => "VARCHAR(30) NOT NULL DEFAULT 'ticket'", 'audience' => "VARCHAR(30) NOT NULL DEFAULT 'all'",
            'badge_text' => 'VARCHAR(60) NULL', 'theme_color' => "VARCHAR(20) NOT NULL DEFAULT '#D99A1B'",
            'image_url' => 'VARCHAR(500) NULL', 'min_order_amount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'max_discount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0', 'is_featured' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'sort_order' => 'INT NOT NULL DEFAULT 0', 'source_promotion_id' => 'BIGINT UNSIGNED NULL',
            'benefit_type' => "VARCHAR(30) NOT NULL DEFAULT 'percent'",'benefit_title'=>'VARCHAR(150) NULL','benefit_description'=>'TEXT NULL',
            'gift_product_id'=>'BIGINT UNSIGNED NULL','gift_quantity'=>'INT UNSIGNED NOT NULL DEFAULT 0','buy_quantity'=>'INT UNSIGNED NOT NULL DEFAULT 0',
            'get_quantity'=>'INT UNSIGNED NOT NULL DEFAULT 0','application_scope'=>"VARCHAR(20) NOT NULL DEFAULT 'order'",'redemption_instructions'=>'TEXT NULL'
        );
        foreach ($voucherColumns as $column => $definition) {
            if (!$this->columnExists('vouchers', $column) && !$this->db->query("ALTER TABLE vouchers ADD COLUMN `{$column}` {$definition}")) {
                jsonResponse(array('success'=>false,'message'=>'Không thể đồng bộ schema ưu đãi Customer: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        $voucherDiscountType=strtolower((string)$this->scalar("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='vouchers' AND COLUMN_NAME='discount_type'"));
        if(strpos($voucherDiscountType,'enum(')===0&&!$this->db->query("ALTER TABLE vouchers MODIFY discount_type VARCHAR(30) NOT NULL DEFAULT 'percent'"))jsonResponse(array('success'=>false,'message'=>'Không thể mở rộng loại quyền lợi voucher: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(!$this->db->query("CREATE TABLE IF NOT EXISTS promotion_media_assets (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,promotion_id BIGINT UNSIGNED NULL,file_name VARCHAR(180) NOT NULL,original_name VARCHAR(255) NOT NULL,mime_type VARCHAR(80) NOT NULL,file_size INT UNSIGNED NOT NULL,public_url VARCHAR(500) NOT NULL,uploaded_by BIGINT UNSIGNED NULL,created_at DATETIME NOT NULL,KEY idx_promotion_media_promotion(promotion_id),KEY idx_promotion_media_uploader(uploaded_by,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"))jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị thư viện ảnh CTKM: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $contentColumns=array(
            'placement_key'=>"VARCHAR(50) NOT NULL DEFAULT 'home_hero'",'eyebrow'=>'VARCHAR(140) NULL',
            'body_text'=>'TEXT NULL','button_label'=>'VARCHAR(80) NULL','button_url'=>'VARCHAR(500) NULL',
            'alt_text'=>'VARCHAR(255) NULL','sort_order'=>'INT NOT NULL DEFAULT 0','is_visible'=>'TINYINT(1) NOT NULL DEFAULT 1',
            'starts_at'=>'DATETIME NULL','ends_at'=>'DATETIME NULL','published_at'=>'DATETIME NULL','published_by'=>'VARCHAR(120) NULL'
        );
        foreach($contentColumns as $column=>$definition){
            if(!$this->columnExists('marketing_contents',$column)&&!$this->db->query("ALTER TABLE marketing_contents ADD COLUMN `{$column}` {$definition}"))jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp CMS Customer Website: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if(!$this->db->query("CREATE TABLE IF NOT EXISTS marketing_content_history (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,action_name VARCHAR(40) NOT NULL,snapshot_json TEXT NULL,actor_id BIGINT UNSIGNED NULL,actor_name VARCHAR(120) NULL,created_at DATETIME NOT NULL,KEY idx_content_history(content_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"))jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị lịch sử CMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(!$this->db->query("CREATE TABLE IF NOT EXISTS marketing_content_assets (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NULL,file_name VARCHAR(180) NOT NULL,original_name VARCHAR(255) NOT NULL,mime_type VARCHAR(80) NOT NULL,file_size INT UNSIGNED NOT NULL,public_url VARCHAR(500) NOT NULL,uploaded_by BIGINT UNSIGNED NULL,created_at DATETIME NOT NULL,KEY idx_content_asset(content_id),KEY idx_content_asset_uploader(uploaded_by,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"))jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị thư viện CMS: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->db->query("UPDATE marketing_contents SET placement_key=CASE WHEN content_type='featured_movie' THEN 'home_featured' WHEN content_type='news' THEN 'home_announcement' ELSE 'home_hero' END WHERE placement_key IS NULL OR placement_key='' OR (placement_key='home_hero' AND placement<>'Hero trang chủ')"); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_contents`
        $this->db->query("UPDATE marketing_contents SET starts_at=publish_at WHERE starts_at IS NULL AND publish_at IS NOT NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_contents`
        $this->db->query("UPDATE marketing_contents SET sort_order=id WHERE sort_order=0"); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_contents`
        if (!$this->columnExists('movies', 'marketing_owner_id') && !$this->db->query("ALTER TABLE movies ADD COLUMN marketing_owner_id BIGINT UNSIGNED NULL")) {
            jsonResponse(array('success'=>false,'message'=>'Không thể bổ sung quyền sở hữu hồ sơ phim Marketing: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $notificationColumns=array(
            'segment_id'=>'BIGINT UNSIGNED NULL AFTER audience','audience_count'=>'INT UNSIGNED NOT NULL DEFAULT 0 AFTER segment_id','sent_at'=>'DATETIME NULL AFTER scheduled_at',
            'image_name'=>'VARCHAR(255) NULL AFTER message','image_mime'=>'VARCHAR(50) NULL AFTER image_name','image_size'=>'INT UNSIGNED NOT NULL DEFAULT 0 AFTER image_mime','image_data'=>'MEDIUMBLOB NULL AFTER image_size','image_alt'=>'VARCHAR(255) NULL AFTER image_data',
            'action_label'=>'VARCHAR(80) NULL AFTER image_alt','action_url'=>'VARCHAR(500) NULL AFTER action_label'
        );
        foreach($notificationColumns as $column=>$definition){
            if(!$this->columnExists('marketing_notifications',$column)&&!$this->db->query("ALTER TABLE marketing_notifications ADD COLUMN `{$column}` {$definition}"))jsonResponse(array('success'=>false,'message'=>'Không thể nâng cấp Thông báo Marketing trong aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        // Kế hoạch cũ của Quản lý tổng được xem là đã duyệt; kế hoạch Marketing
        // luôn có marketing_owner_id và đi qua quy trình mới bên dưới.
        $this->db->query("UPDATE movie_plans SET approval_status=CASE WHEN status='draft' THEN 'draft' ELSE 'approved' END WHERE marketing_owner_id IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `movie_plans`
        $this->seedStarterData();
    }

    private function seedStarterData()
    {
        $this->db->query("INSERT IGNORE INTO movie_countries (iso_code,name_vi,name_en,sort_order,status) VALUES
            ('VN','Việt Nam','Vietnam',1,'active'),('US','Hoa Kỳ','United States',2,'active'),
            ('KR','Hàn Quốc','South Korea',3,'active'),('JP','Nhật Bản','Japan',4,'active'),
            ('CN','Trung Quốc','China',5,'active'),('TH','Thái Lan','Thailand',6,'active'),
            ('HK','Hong Kong','Hong Kong',7,'active'),('GB','Anh','United Kingdom',8,'active'),
            ('FR','Pháp','France',9,'active'),('DE','Đức','Germany',10,'active'),
            ('CA','Canada','Canada',11,'active'),('AU','Úc','Australia',12,'active'),
            ('IN','Ấn Độ','India',13,'active'),('ES','Tây Ban Nha','Spain',14,'active'),
            ('IT','Ý','Italy',15,'active'),('SG','Singapore','Singapore',16,'active'),
            ('TW','Đài Loan','Taiwan',17,'active'),('ID','Indonesia','Indonesia',18,'active'),
            ('MY','Malaysia','Malaysia',19,'active'),('PH','Philippines','Philippines',20,'active')");
        $this->db->query("INSERT IGNORE INTO movie_audio_languages (code,name_vi,name_en,sort_order,status) VALUES
            ('vi','Tiếng Việt','Vietnamese',1,'active'),('en','Tiếng Anh','English',2,'active'),
            ('ko','Tiếng Hàn','Korean',3,'active'),('ja','Tiếng Nhật','Japanese',4,'active'),
            ('zh','Tiếng Trung','Chinese',5,'active'),('th','Tiếng Thái','Thai',6,'active'),
            ('fr','Tiếng Pháp','French',7,'active'),('es','Tiếng Tây Ban Nha','Spanish',8,'active'),
            ('de','Tiếng Đức','German',9,'active'),('ru','Tiếng Nga','Russian',10,'active'),
            ('hi','Tiếng Hindi','Hindi',11,'active'),('id','Tiếng Indonesia','Indonesian',12,'active')");
        $this->db->query("INSERT IGNORE INTO movie_subtitle_options (code,label_vi,label_en,sort_order,status) VALUES
            ('none','Không','None',1,'active'),('vi','Tiếng Việt','Vietnamese',2,'active'),
            ('en','Tiếng Anh','English',3,'active'),('vi_en','Song ngữ Việt - Anh','Vietnamese - English bilingual',4,'active'),
            ('sub_vi','Phụ đề Việt','Vietnamese subtitles',5,'active'),('sub_en','Phụ đề Anh','English subtitles',6,'active'),
            ('sub_vi_dub_vi','Phụ đề Việt / Lồng tiếng Việt','Vietnamese subtitles / Vietnamese dub',7,'active'),
            ('sub_vi_dub_en','Phụ đề Việt / Lồng tiếng Anh','Vietnamese subtitles / English dub',8,'active'),
            ('sub_en_dub_vi','Phụ đề Anh / Lồng tiếng Việt','English subtitles / Vietnamese dub',9,'active'),
            ('sub_vi_dub_ko','Phụ đề Việt / Lồng tiếng Hàn','Vietnamese subtitles / Korean dub',10,'active')");
        $this->db->query("INSERT IGNORE INTO movie_plan_reason_options (code,label_vi,description_vi,sort_order,status) VALUES
            ('market_demand','Nhu cầu thị trường cao','Phù hợp xu hướng tìm kiếm và nhu cầu xem phim hiện tại.',1,'active'),
            ('target_audience','Phù hợp đối tượng khán giả mục tiêu','Nội dung phù hợp nhóm khách hàng trọng tâm của Aurora Cinema.',2,'active'),
            ('revenue_potential','Tiềm năng doanh thu tốt','Có khả năng đạt mục tiêu vé bán và doanh thu kỳ phát hành.',3,'active'),
            ('strong_franchise','Thương hiệu phim có sức hút','Thuộc thương hiệu, loạt phim hoặc sở hữu dàn diễn viên nổi bật.',4,'active'),
            ('seasonal_fit','Phù hợp mùa vụ hoặc dịp lễ','Thời điểm phát hành phù hợp lễ, Tết, hè hoặc sự kiện đặc biệt.',5,'active'),
            ('content_diversity','Bổ sung đa dạng nội dung','Giúp cân bằng thể loại và làm phong phú danh mục phim đang khai thác.',6,'active'),
            ('marketing_support','Có lợi thế truyền thông','Có tài nguyên, đối tác hoặc chiến dịch hỗ trợ quảng bá tốt.',7,'active'),
            ('competitive_advantage','Tạo lợi thế cạnh tranh','Tăng sức cạnh tranh với các cụm rạp và nội dung cùng thời điểm.',8,'active'),
            ('customer_request','Theo yêu cầu hoặc phản hồi khách hàng','Được đề xuất từ khảo sát, lượt quan tâm hoặc phản hồi khách hàng.',9,'active'),
            ('strategic_partnership','Phù hợp hợp tác chiến lược','Gắn với thỏa thuận nhà phát hành hoặc đối tác chiến lược.',10,'active')");
        // Preserve valid values already stored by older versions by promoting
        // them into the managed catalogs instead of losing them in the new
        // select controls.
        $this->db->query("INSERT IGNORE INTO movie_audio_languages (code,name_vi,name_en,sort_order,status)
            SELECT CONCAT('legacy_',LEFT(SHA1(TRIM(original_language)),12)),TRIM(original_language),TRIM(original_language),90,'active'
            FROM movies WHERE original_language IS NOT NULL AND TRIM(original_language)<>'' GROUP BY TRIM(original_language)");
        $this->db->query("INSERT IGNORE INTO movie_subtitle_options (code,label_vi,label_en,sort_order,status)
            SELECT CONCAT('legacy_',LEFT(SHA1(TRIM(localization_versions)),12)),TRIM(localization_versions),TRIM(localization_versions),90,'active'
            FROM movies WHERE localization_versions IS NOT NULL AND TRIM(localization_versions)<>'' GROUP BY TRIM(localization_versions)");
        $this->db->query("UPDATE movie_plans SET recommendation_reason_detail=recommendation_reason WHERE (recommendation_reason_detail IS NULL OR TRIM(recommendation_reason_detail)='') AND recommendation_reason IS NOT NULL AND TRIM(recommendation_reason)<>''"); // Cập nhật dữ liệu (UPDATE) trên bảng `movie_plans`
        if ((int)$this->scalar('SELECT COUNT(*) FROM marketing_campaigns') === 0) {
            $this->db->query("INSERT INTO marketing_campaigns (campaign_code,name,objective,channel,budget,start_date,end_date,status,created_at) VALUES
                ('MKT-AUTUMN','Mùa phim cuối năm','Tăng nhận diện và lượng vé đặt trực tuyến','Facebook, Website',120000000,CURDATE(),DATE_ADD(CURDATE(), INTERVAL 45 DAY),'planned',NOW()),
                ('MKT-MEMBER','Aurora Member Week','Tăng tỷ lệ khách hàng quay lại','Email, Push',45000000,CURDATE(),DATE_ADD(CURDATE(), INTERVAL 14 DAY),'running',NOW())");
        }
        if ((int)$this->scalar('SELECT COUNT(*) FROM marketing_promotions') === 0) {
            $this->db->query("INSERT INTO marketing_promotions (promotion_code,name,discount_type,discount_value,start_date,end_date,approval_status,status,created_at) VALUES
                ('CTKM-WEEKEND','Cuối tuần rực rỡ','percent',10,CURDATE(),DATE_ADD(CURDATE(), INTERVAL 30 DAY),'pending_approval','inactive',NOW())");
        }
        if ((int)$this->scalar('SELECT COUNT(*) FROM marketing_vouchers') === 0) {
            $this->db->query("INSERT INTO marketing_vouchers (voucher_code,name,discount_type,discount_value,quantity,used_count,start_date,end_date,status,created_at) VALUES
                ('AURORA10','Giảm 10% vé xem phim','percent',10,1000,128,CURDATE(),DATE_ADD(CURDATE(), INTERVAL 60 DAY),'active',NOW())");
        }
        if ((int)$this->scalar('SELECT COUNT(*) FROM marketing_contents') === 0) {
            $this->db->query("INSERT INTO marketing_contents (title,content_type,placement,summary,publish_at,status,created_at) VALUES
                ('Phim nổi bật tuần này','featured_movie','Trang chủ','Khối phim nổi bật trên website Aurora Cinema',NOW(),'published',NOW()),
                ('Banner thành viên Aurora','banner','Hero trang chủ','Banner giới thiệu quyền lợi thành viên',DATE_ADD(NOW(), INTERVAL 2 DAY),'scheduled',NOW())");
        }
        if ((int)$this->scalar('SELECT COUNT(*) FROM marketing_customer_segments') === 0) {
            $customerCount = (int)$this->scalar("SELECT COUNT(*) FROM users WHERE role='customer'");
            $this->db->query("INSERT INTO marketing_customer_segments (name,description,criteria_json,estimated_size,status,created_at) VALUES
                ('Khách hàng thành viên','Toàn bộ tài khoản khách hàng đang hoạt động','{\"status\":\"active\"}'," . $customerCount . ",'active',NOW()),
                ('Khách hàng thân thiết','Khách hàng hạng Gold và Platinum','{\"membership\":[\"GOLD\",\"PLATINUM\"]}',0,'active',NOW())");
        }
    }

    public function handle($resource)
    {
        global $requestMethod;
        $this->actor($requestMethod !== 'GET');
        $this->ensureSchema();
        if ($resource === 'dashboard') return $this->dashboard();
        if ($resource === 'reports') return $this->reports();
        if ($resource === 'movies') return $this->movieCatalog();
        if ($resource === 'movie-plans') return $this->moviePlans();
        if ($resource === 'plan-approvals') return $this->planApprovals();
        if ($resource === 'campaigns') return $this->campaigns();
        if ($resource === 'promotions') return $this->promotions();
        if ($resource === 'promotion-approvals') return $this->promotions(true);
        if ($resource === 'voucher-plans') return $this->voucherPlans();
        if ($resource === 'segments') return $this->segments();
        if ($resource === 'notifications') return $this->notifications();
        if ($resource === 'contents') return $this->websiteContents();
        if ($resource === 'content-media') return $this->contentMedia();
        if ($resource === 'support-tickets') return $this->supportTickets();

        $definitions = $this->resourceDefinitions();
        if (!isset($definitions[$resource])) jsonResponse(array('success' => false, 'message' => 'Phân hệ Marketing không tồn tại.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($requestMethod === 'GET') return $this->listResource($definitions[$resource]);
        if ($requestMethod === 'POST' || $requestMethod === 'PUT') return $this->saveResource($definitions[$resource]);
        if ($requestMethod === 'DELETE') return $this->deleteResource($definitions[$resource]);
        jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function resourceDefinitions()
    {
        return array(
            'promotions' => array('table'=>'marketing_promotions','code'=>'promotion_code','required'=>'name','fields'=>array('promotion_code','name','discount_type','discount_value','start_date','end_date','approval_status','status')),
            'vouchers' => array('table'=>'marketing_vouchers','code'=>'voucher_code','required'=>'name','fields'=>array('voucher_code','name','discount_type','discount_value','quantity','start_date','end_date','status')),
            'notifications' => array('table'=>'marketing_notifications','code'=>'','required'=>'title','fields'=>array('title','channel','audience','message','scheduled_at','status'))
        );
    }

    private function voucherPlans()
    {
        global $requestMethod;
        $user=requireAdmin();$role=AdminController::normalizeRole($user['role']);$actorId=(int)$user['id'];$actor=$this->db->real_escape_string(isset($user['full_name'])?$user['full_name']:$user['username']);
        if(!in_array($role,array('marketing_manager','super_admin'),true))jsonResponse(array('success'=>false,'message'=>'Chức năng kế hoạch voucher chỉ dành cho Marketing và Quản lý tổng.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($requestMethod==='GET'){
            $where=array('1=1');
            if($role==='marketing_manager')$where[]='v.created_by='.$actorId;
            $detailId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if (isset($_GET['id'])) {
                if ($detailId <= 0) jsonResponse(array('success'=>false,'message'=>'Mã hồ sơ không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $where[] = 'v.id='.$detailId;
            }
            if(!empty($_GET['approval_status'])&&in_array($_GET['approval_status'],array('draft','pending_approval','approved','revision_requested'),true))$where[]="v.approval_status='".$this->db->real_escape_string($_GET['approval_status'])."'";
            if(!empty($_GET['q'])){$q=$this->db->real_escape_string(trim((string)$_GET['q']));$where[]="(v.voucher_code LIKE '%{$q}%' OR v.name LIKE '%{$q}%' OR v.description LIKE '%{$q}%')";}
            $scope=implode(' AND ',$where);
            $rows=$this->rows("SELECT v.*,u.full_name creator_name,cv.used_count core_used_count,cv.status core_status FROM marketing_vouchers v LEFT JOIN users u ON u.id=v.created_by LEFT JOIN vouchers cv ON cv.id=v.core_voucher_id WHERE {$scope} ORDER BY FIELD(v.approval_status,'pending_approval','revision_requested','approved','draft'),COALESCE(v.updated_at,v.created_at) DESC,v.id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_vouchers`
            foreach($rows as $key=>$row){foreach(array('id','quantity','used_count','core_voucher_id','core_used_count') as $field)$rows[$key][$field]=(int)$row[$field];}
            if ($detailId > 0) {
                if (!$rows) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ voucher trong phạm vi được phép.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $detail = $rows[0];
                $detail['history'] = $this->rows("SELECT id,action_name,from_status,to_status,actor_name,actor_role,note,created_at
                    FROM marketing_voucher_history WHERE voucher_plan_id={$detailId} ORDER BY id DESC");
                jsonResponse(array('success'=>true,'data'=>$detail)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $base=$role==='marketing_manager'?' WHERE created_by='.$actorId:'';$and=$base===''?' WHERE ':' AND ';
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('summary'=>array(
                'total'=>(int)$this->scalar('SELECT COUNT(*) FROM marketing_vouchers'.$base),
                'draft'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers{$base}{$and}approval_status='draft'"),
                'pending'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers{$base}{$and}approval_status='pending_approval'"),
                'approved'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers{$base}{$and}approval_status='approved'"),
                'revision'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers{$base}{$and}approval_status='revision_requested'"),
                'published'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers{$base}{$and}status='active'")),
                'role'=>$role,'source'=>'aurora_db','workflow'=>array('draft','pending_approval','approved','active'))));
        }
        $input=requestJson();$operation=isset($input['operation'])?trim((string)$input['operation']):(isset($_GET['operation'])?trim((string)$_GET['operation']):'save');$id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        $found=$id>0?$this->rows("SELECT * FROM marketing_vouchers WHERE id={$id} LIMIT 1"):array();$row=$found?$found[0]:null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_vouchers`
        if($requestMethod==='DELETE'){
            if($role!=='marketing_manager'||!$row||(int)$row['created_by']!==$actorId)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy bản nháp voucher thuộc quyền quản lý.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($row['approval_status'],array('draft','revision_requested'),true)||$row['status']==='active')jsonResponse(array('success'=>false,'message'=>'Chỉ được xóa kế hoạch nháp hoặc đang yêu cầu chỉnh sửa.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query("DELETE FROM marketing_vouchers WHERE id={$id} LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể xóa kế hoạch voucher: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->logVoucherHistory($id,'deleted',$row['approval_status'],'deleted',$user,'Đã xóa kế hoạch voucher.');
            writeTmsAuditLog($this->db,'MARKETING_VOUCHER_PLAN_DELETED','Đã xóa kế hoạch voucher '.$row['voucher_code'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_voucher_plan','entity_id'=>$id,'severity'=>'warning','status_code'=>200));
            jsonResponse(array('success'=>true,'message'=>'Đã xóa kế hoạch voucher khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($requestMethod!=='POST'&&$requestMethod!=='PUT')jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(in_array($operation,array('submit','withdraw','review','publish','pause'),true)){
            if(!$row)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy kế hoạch voucher.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($operation==='submit'){
                if($role!=='marketing_manager'||(int)$row['created_by']!==$actorId||!in_array($row['approval_status'],array('draft','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Kế hoạch không ở trạng thái có thể gửi duyệt.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $this->validateVoucherPlan($row);
                if(!$this->db->query("UPDATE marketing_vouchers SET approval_status='pending_approval',submitted_by='{$actor}',submitted_at=NOW(),reviewed_by=NULL,reviewed_at=NULL,approval_note=NULL,updated_at=NOW() WHERE id={$id} AND approval_status IN ('draft','revision_requested')")||$this->db->affected_rows!==1)jsonResponse(array('success'=>false,'message'=>'Kế hoạch đã thay đổi hoặc không thể gửi duyệt.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $this->logVoucherHistory($id,'submitted',$row['approval_status'],'pending_approval',$user,'Gửi Quản lý tổng phê duyệt.');
                $key=$this->db->real_escape_string('voucher-plan-approval:'.$id.':'.date('YmdHis'));$title=$this->db->real_escape_string('Kế hoạch voucher chờ phê duyệt');$message=$this->db->real_escape_string($row['voucher_code'].' · '.$row['name'].' · '.number_format((int)$row['quantity']).' mã');
                $this->db->query("INSERT INTO tms_notifications(notification_key,category,severity,title,message,target_roles,action_view,action_label,entity_type,entity_id,created_by,created_at) VALUES('{$key}','voucher_plan','warning','{$title}','{$message}','super_admin','voucher_plan_approvals','Xem hồ sơ voucher','marketing_voucher_plan',{$id},'{$actor}',NOW()) ON DUPLICATE KEY UPDATE message=VALUES(message),action_view=VALUES(action_view),expires_at=NULL"); // Thêm bản ghi mới (INSERT) vào bảng `tms_notifications`
                writeTmsAuditLog($this->db,'MARKETING_VOUCHER_PLAN_SUBMITTED','Gửi kế hoạch voucher '.$row['voucher_code'].' đến Quản lý tổng.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_voucher_plan','entity_id'=>$id,'severity'=>'info','status_code'=>200));
                jsonResponse(array('success'=>true,'message'=>'Đã gửi kế hoạch voucher đến Quản lý tổng phê duyệt.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if($operation==='withdraw'){
                if($role!=='marketing_manager'||(int)$row['created_by']!==$actorId||$row['approval_status']!=='pending_approval')jsonResponse(array('success'=>false,'message'=>'Không thể thu hồi kế hoạch này.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if (!$this->db->query("UPDATE marketing_vouchers SET approval_status='draft',submitted_at=NULL,updated_at=NOW() WHERE id={$id} AND approval_status='pending_approval'") || $this->db->affected_rows!==1) { // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_vouchers`
                    jsonResponse(array('success'=>false,'message'=>'Kế hoạch vừa đổi trạng thái. Hãy tải lại danh sách.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $this->logVoucherHistory($id,'withdrawn','pending_approval','draft',$user,'Marketing thu hồi kế hoạch.');
                $this->db->query("UPDATE tms_notifications SET expires_at=NOW() WHERE entity_type='marketing_voucher_plan' AND entity_id={$id} AND target_roles='super_admin' AND expires_at IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `tms_notifications`
                jsonResponse(array('success'=>true,'message'=>'Đã thu hồi kế hoạch về bản nháp.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if($operation==='review'){
                if($role!=='super_admin'||$row['approval_status']!=='pending_approval')jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xử lý kế hoạch đang chờ duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $decision=isset($input['decision'])?trim((string)$input['decision']):'';$note=isset($input['note'])?trim((string)$input['note']):'';
                if(!in_array($decision,array('approved','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Quyết định phê duyệt không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if(!preg_match('/^[\x{0001}-\x{FFFF}]{0,500}$/uD',$note)||($decision==='revision_requested'&&$note===''))jsonResponse(array('success'=>false,'message'=>'Ghi chú tối đa 500 ký tự và bắt buộc khi yêu cầu chỉnh sửa.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $noteEsc=$this->db->real_escape_string($note);
                if (!ensureTmsNotificationSchema($this->db) || !$this->db->query('START TRANSACTION')) { // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                    jsonResponse(array('success'=>false,'message'=>'Không thể mở giao dịch phê duyệt voucher.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                try {
                    if (!$this->db->query("UPDATE marketing_vouchers SET approval_status='{$decision}',reviewed_by='{$actor}',reviewed_at=NOW(),
                        approval_note=".($note===''?'NULL':"'{$noteEsc}'").",updated_at=NOW() WHERE id={$id} AND approval_status='pending_approval'")) {
                        throw new Exception($this->db->error);
                    }
                    if ($this->db->affected_rows !== 1) throw new Exception('Kế hoạch vừa được xử lý. Hãy tải lại hồ sơ.',409);
                    $key = $this->db->real_escape_string('voucher-plan-result:'.$id.':'.date('YmdHis'));
                    $resultTitle = $this->db->real_escape_string($decision==='approved'?'Kế hoạch voucher đã được duyệt':'Kế hoạch voucher cần chỉnh sửa');
                    $resultMessage = $this->db->real_escape_string($row['voucher_code'].' · '.$row['name']);
                    $severity = $decision==='approved'?'success':'warning';
                    $owner = (int)$row['created_by'];
                    if (!$this->logVoucherHistory($id,'reviewed','pending_approval',$decision,$user,$note) ||
                        !$this->db->query("UPDATE tms_notifications SET expires_at=NOW() WHERE entity_type='marketing_voucher_plan'
                            AND entity_id={$id} AND target_roles='super_admin' AND expires_at IS NULL") ||
                        !$this->db->query("INSERT INTO tms_notifications(notification_key,category,severity,title,message,target_roles,
                            target_user_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
                            VALUES('{$key}','voucher_plan','{$severity}','{$resultTitle}','{$resultMessage}','marketing_manager',
                            {$owner},'mkt-vouchers','Xem kết quả','marketing_voucher_plan',{$id},'{$actor}',NOW())
                            ON DUPLICATE KEY UPDATE severity=VALUES(severity),title=VALUES(title),message=VALUES(message),expires_at=NULL")) throw new Exception($this->db->error);
                    if ($decision === 'approved') {
                        $code=$this->db->real_escape_string($row['voucher_code']);$name=$this->db->real_escape_string($row['name']);$description=$this->db->real_escape_string((string)$row['description']);$terms=$this->db->real_escape_string((string)$row['terms_text']);$type=$this->db->real_escape_string($row['discount_type']);$audience=$this->db->real_escape_string($row['audience']?:'all');$starts=$this->db->real_escape_string($row['start_date'].' 00:00:00');$ends=$this->db->real_escape_string($row['end_date'].' 23:59:59');
                        $coreId=(int)$row['core_voucher_id'];
                        if($coreId>0) $pubOk=$this->db->query("UPDATE vouchers SET name='{$name}',short_description='{$description}',terms_text='{$terms}',audience='{$audience}',discount_type='{$type}',benefit_type='{$type}',discount_value=".(float)$row['discount_value'].",min_order_amount=".(float)$row['min_order_amount'].",max_discount=".(float)$row['max_discount'].",starts_at='{$starts}',ends_at='{$ends}',usage_limit=".(int)$row['quantity'].",status='active',updated_at=NOW() WHERE id={$coreId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `vouchers`
                        else {
                            $pubOk=$this->db->query("INSERT INTO vouchers(code,name,short_description,terms_text,category,audience,discount_type,benefit_type,discount_value,min_order_amount,max_discount,starts_at,ends_at,usage_limit,used_count,status,is_featured,created_at,updated_at) VALUES('{$code}','{$name}','{$description}','{$terms}','ticket','{$audience}','{$type}','{$type}',".(float)$row['discount_value'].",".(float)$row['min_order_amount'].",".(float)$row['max_discount'].",'{$starts}','{$ends}',".(int)$row['quantity'].",0,'active',0,NOW(),NOW()) ON DUPLICATE KEY UPDATE name=VALUES(name),short_description=VALUES(short_description),terms_text=VALUES(terms_text),audience=VALUES(audience),discount_type=VALUES(discount_type),benefit_type=VALUES(benefit_type),discount_value=VALUES(discount_value),min_order_amount=VALUES(min_order_amount),max_discount=VALUES(max_discount),starts_at=VALUES(starts_at),ends_at=VALUES(ends_at),usage_limit=VALUES(usage_limit),status='active',updated_at=NOW()"); // Thêm bản ghi mới (INSERT) vào bảng `vouchers`
                            $coreId=(int)$this->scalar("SELECT id FROM vouchers WHERE code='{$code}' LIMIT 1");
                        }
                        if(!$pubOk || !$this->db->query("UPDATE marketing_vouchers SET core_voucher_id={$coreId},status='active',published_by='{$actor}',published_at=NOW(),updated_at=NOW() WHERE id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_vouchers`
                        $this->logVoucherHistory($id,'published','approved','active',$user,'Tự động phát hành voucher lên Customer Website sau khi Quản lý tổng duyệt.');
                    }
                    if (!$this->db->query('COMMIT')) throw new Exception($this->db->error); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
                } catch (Exception $error) {
                    $this->db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                    if ((int)$error->getCode() === 409) jsonResponse(array('success'=>false,'message'=>$error->getMessage()),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                    error_log($error->getMessage());
                    jsonResponse(array('success'=>false,'message'=>'Không thể lưu quyết định phê duyệt voucher.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                writeTmsAuditLog($this->db,$decision==='approved'?'MARKETING_VOUCHER_PLAN_APPROVED':'MARKETING_VOUCHER_PLAN_REVISION_REQUESTED','Quản lý tổng xử lý kế hoạch voucher '.$row['voucher_code'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_voucher_plan','entity_id'=>$id,'severity'=>$decision==='approved'?'success':'warning','status_code'=>200,'metadata'=>array('decision'=>$decision,'note'=>$note)));
                jsonResponse(array('success'=>true,'message'=>$decision==='approved'?'Đã duyệt và phát hành voucher lên trang Customer Website.':'Đã gửi yêu cầu chỉnh sửa đến Marketing.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if($operation==='publish'){
                if($role!=='marketing_manager'||(int)$row['created_by']!==$actorId||$row['approval_status']!=='approved'||$row['status']==='active')jsonResponse(array('success'=>false,'message'=>'Chỉ kế hoạch đã được Quản lý tổng duyệt mới được phát hành.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if ($row['end_date'] < date('Y-m-d')) jsonResponse(array('success'=>false,'message'=>'Kế hoạch đã hết thời gian hiệu lực.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $code=$this->db->real_escape_string($row['voucher_code']);$name=$this->db->real_escape_string($row['name']);$description=$this->db->real_escape_string($row['description']);$terms=$this->db->real_escape_string($row['terms_text']);$type=$this->db->real_escape_string($row['discount_type']);$audience=$this->db->real_escape_string($row['audience']);$starts=$this->db->real_escape_string($row['start_date'].' 00:00:00');$ends=$this->db->real_escape_string($row['end_date'].' 23:59:59');
                if(!$this->db->query('START TRANSACTION'))jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu phát hành voucher.'),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                $coreId=(int)$row['core_voucher_id'];
                if($coreId>0)$ok=$this->db->query("UPDATE vouchers SET name='{$name}',short_description='{$description}',terms_text='{$terms}',audience='{$audience}',discount_type='{$type}',benefit_type='{$type}',discount_value=".(float)$row['discount_value'].",min_order_amount=".(float)$row['min_order_amount'].",max_discount=".(float)$row['max_discount'].",starts_at='{$starts}',ends_at='{$ends}',usage_limit=".(int)$row['quantity'].",status='active',updated_at=NOW() WHERE id={$coreId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `vouchers`
                else{$ok=$this->db->query("INSERT INTO vouchers(code,name,short_description,terms_text,category,audience,discount_type,benefit_type,discount_value,min_order_amount,max_discount,starts_at,ends_at,usage_limit,used_count,status,is_featured,created_at,updated_at) VALUES('{$code}','{$name}','{$description}','{$terms}','ticket','{$audience}','{$type}','{$type}',".(float)$row['discount_value'].",".(float)$row['min_order_amount'].",".(float)$row['max_discount'].",'{$starts}','{$ends}',".(int)$row['quantity'].",0,'active',0,NOW(),NOW())");$coreId=(int)$this->db->insert_id;}
                if(!$ok||!$this->db->query("UPDATE marketing_vouchers SET core_voucher_id={$coreId},status='active',published_by='{$actor}',published_at=NOW(),updated_at=NOW() WHERE id={$id}")){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể phát hành voucher: '.$error),500);}
                $this->logVoucherHistory($id,'published','approved','active',$user,'Phát hành voucher vào hệ thống bán hàng.');$this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
                writeTmsAuditLog($this->db,'MARKETING_VOUCHER_PUBLISHED','Đã phát hành voucher '.$row['voucher_code'].' từ kế hoạch được duyệt.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_voucher_plan','entity_id'=>$id,'severity'=>'success','status_code'=>200,'metadata'=>array('core_voucher_id'=>$coreId,'quantity'=>(int)$row['quantity'])));
                jsonResponse(array('success'=>true,'message'=>'Đã phát hành voucher và đồng bộ sang hệ thống bán hàng.','data'=>array('core_voucher_id'=>$coreId))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if($operation==='pause'){
                if($role!=='marketing_manager'||(int)$row['created_by']!==$actorId||$row['status']!=='active')jsonResponse(array('success'=>false,'message'=>'Voucher không ở trạng thái có thể tạm dừng.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $coreId=(int)$row['core_voucher_id'];if(!$this->db->query("UPDATE marketing_vouchers SET status='paused',updated_at=NOW() WHERE id={$id}")||($coreId>0&&!$this->db->query("UPDATE vouchers SET status='inactive',updated_at=NOW() WHERE id={$coreId}")))jsonResponse(array('success'=>false,'message'=>'Không thể tạm dừng voucher: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $this->logVoucherHistory($id,'paused','active','paused',$user,'Marketing tạm dừng phát hành.');jsonResponse(array('success'=>true,'message'=>'Đã tạm dừng voucher trên hệ thống bán hàng.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        if($operation!=='save'||$role!=='marketing_manager')jsonResponse(array('success'=>false,'message'=>'Thao tác không được phép.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($id>0&&(!$row||(int)$row['created_by']!==$actorId||!in_array($row['approval_status'],array('draft','revision_requested'),true)))jsonResponse(array('success'=>false,'message'=>'Chỉ được chỉnh sửa kế hoạch nháp hoặc đang yêu cầu sửa.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->saveVoucherPlan($input, $id, $user);
    }

    private function voucherText($input, $key, $default = '')
    {
        return isset($input[$key]) && is_scalar($input[$key]) ? trim((string)$input[$key]) : $default;
    }

    private function validateVoucherPlan($input)
    {
        $fields = array();
        foreach (array('name'=>150,'description'=>255,'terms_text'=>2000,'plan_objective'=>500) as $key=>$limit) {
            $value = $this->voucherText($input, $key);
            $minimum = $key === 'plan_objective' ? 0 : 1;
            if (!preg_match('/^[\x{0001}-\x{FFFF}]{'.$minimum.','.$limit.'}$/uD', $value)) {
                $labels = array('name'=>'Tên', 'description'=>'Mô tả', 'terms_text'=>'Điều kiện sử dụng', 'plan_objective'=>'Mục tiêu nội bộ');
                jsonResponse(array('success'=>false,'message'=>$labels[$key].' cần đúng giới hạn '.$limit.' ký tự và dùng văn bản hỗ trợ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $fields[$key] = $value;
        }
        $fields['discount_type'] = $this->voucherText($input, 'discount_type', 'percent');
        $fields['audience'] = $this->voucherText($input, 'audience', 'all');
        if (!in_array($fields['discount_type'],array('percent','amount'),true) ||
            !in_array($fields['audience'],array('all','member','vip','new_customer'),true)) {
            jsonResponse(array('success'=>false,'message'=>'Loại ưu đãi hoặc đối tượng không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        foreach (array('discount_value','min_order_amount','max_discount') as $key) {
            $value = $this->voucherText($input,$key,$key === 'discount_value' ? '' : '0');
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/D',$value)) {
                jsonResponse(array('success'=>false,'message'=>'Nhập giá trị ưu đãi và các ngưỡng tiền hợp lệ, tối đa hai chữ số thập phân.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $fields[$key] = $value;
        }
        if ((float)$fields['discount_value'] <= 0 || ($fields['discount_type'] === 'percent' && (float)$fields['discount_value'] > 100)) {
            jsonResponse(array('success'=>false,'message'=>'Giá trị ưu đãi phải lớn hơn 0 và tỷ lệ giảm tối đa 100%.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $quantity = $this->voucherText($input,'quantity');
        if (!preg_match('/^[1-9]\d{0,9}$/D',$quantity) || (float)$quantity > 2147483647) {
            jsonResponse(array('success'=>false,'message'=>'Số lượt phát hành phải là số nguyên dương hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $fields['quantity'] = $quantity;
        foreach (array('start_date','end_date') as $key) {
            $value = $this->voucherText($input,$key);
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts) || (int)$parts[1] < 1000 ||
                !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) {
                jsonResponse(array('success'=>false,'message'=>'Nhập ngày hiệu lực đúng định dạng và đúng lịch.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $fields[$key] = $value;
        }
        if ($fields['end_date'] < $fields['start_date'] || $fields['end_date'] < date('Y-m-d')) {
            jsonResponse(array('success'=>false,'message'=>'Ngày hết hạn phải từ hôm nay và không trước ngày bắt đầu.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        return $fields;
    }

    private function saveVoucherPlan($input,$id,$user)
    {
        $fields = $this->validateVoucherPlan($input);
        $code = strtoupper($this->voucherText($input,'voucher_code'));
        if ($code === '') $code = 'AURORA'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,8));
        if (!preg_match('/^[A-Z0-9_-]{4,40}$/D',$code)) {
            jsonResponse(array('success'=>false,'message'=>'Mã voucher gồm 4–40 ký tự A–Z, 0–9, dấu gạch ngang hoặc gạch dưới.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $actorId = (int)$user['id'];
        if (!$this->db->query('START TRANSACTION')) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu lưu kế hoạch.'),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        try {
            $existing = null;
            if ($id > 0) {
                $locked = $this->db->query("SELECT approval_status,core_voucher_id FROM marketing_vouchers
                    WHERE id={$id} AND created_by={$actorId} AND approval_status IN ('draft','revision_requested') FOR UPDATE");
                if (!$locked) throw new Exception($this->db->error);
                $existing = $locked->fetch_assoc();
                if (!$existing) throw new Exception('Kế hoạch đã đổi trạng thái. Hãy tải lại danh sách.',409);
            }
            $coreId = $existing ? (int)$existing['core_voucher_id'] : 0;
            $codeSql = $this->db->real_escape_string($code);
            if ((int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers WHERE voucher_code='{$codeSql}' AND id<>{$id}") ||
                (int)$this->scalar("SELECT COUNT(*) FROM vouchers WHERE code='{$codeSql}' AND id<>{$coreId}")) {
                throw new Exception('Mã voucher đã tồn tại trong kế hoạch hoặc hệ thống bán hàng.',409);
            }
            $fields['voucher_code'] = $code;
            $sets = array();
            foreach ($fields as $field=>$value) $sets[] = "`{$field}`='".$this->db->real_escape_string($value)."'";
            $sql = implode(',',$sets).',updated_at=NOW()';
            $statement = $id > 0 ? "UPDATE marketing_vouchers SET {$sql} WHERE id={$id}" :
                "INSERT INTO marketing_vouchers SET {$sql},approval_status='draft',status='draft',created_by={$actorId},created_at=NOW()";
            if (!$this->db->query($statement)) {
                if ($this->db->errno === 1062) throw new Exception('Mã voucher đã được sử dụng.',409);
                throw new Exception($this->db->error);
            }
            $savedId = $id > 0 ? $id : (int)$this->db->insert_id;
            $from = $existing ? $existing['approval_status'] : '';
            $to = $existing ? $from : 'draft';
            if (!$this->logVoucherHistory($savedId,$existing?'updated':'created',$from,$to,$user,$existing?'Cập nhật nội dung kế hoạch.':'Tạo kế hoạch voucher.') ||
                !$this->db->query('COMMIT')) { // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
                throw new Exception($this->db->error);
            }
        } catch (Exception $error) {
            $this->db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
            if ((int)$error->getCode() === 409) jsonResponse(array('success'=>false,'message'=>$error->getMessage()),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể lưu kế hoạch và lịch sử voucher.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật kế hoạch voucher.':'Đã tạo bản nháp kế hoạch voucher.',
            'data'=>array('id'=>$savedId,'voucher_code'=>$code)),$id>0?200:201);
    }

    private function logVoucherHistory($id,$action,$from,$to,$user,$note)
    {
        $values=array($action,$from,$to,isset($user['full_name'])?$user['full_name']:$user['username'],AdminController::normalizeRole($user['role']),$note);foreach($values as $key=>$value)$values[$key]=$this->db->real_escape_string((string)$value);
        return(bool)$this->db->query("INSERT INTO marketing_voucher_history(voucher_plan_id,action_name,from_status,to_status,actor_id,actor_name,actor_role,note,created_at) VALUES(".(int)$id.",'{$values[0]}','{$values[1]}','{$values[2]}',".(int)$user['id'].",'{$values[3]}','{$values[4]}','{$values[5]}',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `marketing_voucher_history`
    }

    private function segments()
    {
        global $requestMethod;
        $user=requireAdmin();
        $actorId=(int)$user['id'];
        if($requestMethod==='GET'){
            $id=isset($_GET['id'])?(int)$_GET['id']:0;
            if($id>0){
                $rows=$this->rows("SELECT s.*,u.full_name creator_name FROM marketing_customer_segments s LEFT JOIN users u ON u.id=s.created_by WHERE s.id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
                if(!$rows)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhóm khách hàng.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $criteria=$this->segmentCriteria(isset($rows[0]['criteria_json'])?$rows[0]['criteria_json']:'');
                $members=$this->segmentMembers($criteria,100);
                $rows[0]['criteria']=$criteria;$rows[0]['estimated_size']=count($this->segmentMembers($criteria,0));
                jsonResponse(array('success'=>true,'data'=>$rows[0],'meta'=>array('members'=>$members,'member_count'=>(int)$rows[0]['estimated_size'],'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $where=array('1=1');
            if(!empty($_GET['status'])&&in_array($_GET['status'],array('active','inactive'),true))$where[]="s.status='".$this->db->real_escape_string($_GET['status'])."'";
            if(!empty($_GET['q'])){$q=$this->db->real_escape_string(trim((string)$_GET['q']));$where[]="(s.name LIKE '%{$q}%' OR s.description LIKE '%{$q}%')";}
            $rows=$this->rows("SELECT s.*,u.full_name creator_name FROM marketing_customer_segments s LEFT JOIN users u ON u.id=s.created_by WHERE ".implode(' AND ',$where)." ORDER BY FIELD(s.status,'active','inactive'),COALESCE(s.updated_at,s.created_at) DESC,s.id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
            foreach($rows as $key=>$row){
                $criteria=$this->segmentCriteria(isset($row['criteria_json'])?$row['criteria_json']:'');
                $members=$this->segmentMembers($criteria,0);$rows[$key]['criteria']=$criteria;$rows[$key]['estimated_size']=count($members);
            }
            // KPI values always describe every active segment, independent of
            // the current search/filter applied to the table below them.
            $unique=array();$activeMembers=0;$activeRows=$this->rows("SELECT criteria_json FROM marketing_customer_segments WHERE status='active'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
            foreach($activeRows as $activeRow){$activeCriteria=$this->segmentCriteria(isset($activeRow['criteria_json'])?$activeRow['criteria_json']:'');$activeSegmentMembers=$this->segmentMembers($activeCriteria,0);$activeMembers+=count($activeSegmentMembers);foreach($activeSegmentMembers as $member)$unique[(int)$member['id']]=true;}
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array(
                'summary'=>array('total'=>(int)$this->scalar('SELECT COUNT(*) FROM marketing_customer_segments'),'filtered'=>count($rows),'active'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_customer_segments WHERE status='active'"),'inactive'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_customer_segments WHERE status='inactive'"),'active_members'=>$activeMembers,'unique_customers'=>count($unique),'customers'=>(int)$this->scalar("SELECT COUNT(*) FROM users WHERE role='customer'")),
                'membership_options'=>array('STANDARD','SILVER','GOLD','VIP','PLATINUM'),'source'=>'aurora_db','generated_at'=>date('Y-m-d H:i:s'),
                'capabilities'=>array('can_create'=>true,'can_update'=>true,'can_delete'=>true,'can_preview'=>true)
            )));
        }
        if($requestMethod==='POST'||$requestMethod==='PUT'){
            $input=requestJson();$operation=isset($_GET['operation'])?trim((string)$_GET['operation']):'';
            $criteria=$this->segmentCriteria(isset($input['criteria'])?$input['criteria']:(isset($input['criteria_json'])?$input['criteria_json']:''));
            $members=$this->segmentMembers($criteria,100);
            if($operation==='preview')jsonResponse(array('success'=>true,'data'=>array('members'=>$members,'member_count'=>count($this->segmentMembers($criteria,0)),'criteria'=>$criteria))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $id=isset($input['id'])?(int)$input['id']:0;$name=isset($input['name'])?trim((string)$input['name']):'';$description=isset($input['description'])?trim((string)$input['description']):'';$status=isset($input['status'])?trim((string)$input['status']):'active';
            if($name===''||$this->contentLength($name)>180)jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập tên nhóm khách hàng hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($this->contentLength($description)>255)jsonResponse(array('success'=>false,'message'=>'Mô tả không được vượt quá 255 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($status,array('active','inactive'),true))jsonResponse(array('success'=>false,'message'=>'Trạng thái nhóm khách hàng không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $nameCheck=$this->db->real_escape_string($name);$duplicateSql="SELECT COUNT(*) FROM marketing_customer_segments WHERE name='{$nameCheck}'".($id>0?' AND id<>'.$id:'');
            if((int)$this->scalar($duplicateSql)>0)jsonResponse(array('success'=>false,'message'=>'Tên nhóm khách hàng đã tồn tại. Vui lòng sử dụng tên khác.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $criteriaJson=$this->db->real_escape_string(json_encode($criteria));$nameEsc=$this->db->real_escape_string($name);$descriptionEsc=$this->db->real_escape_string($description);$size=count($this->segmentMembers($criteria,0));
            if($id>0){
                if((int)$this->scalar("SELECT COUNT(*) FROM marketing_customer_segments WHERE id={$id}")!==1)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhóm khách hàng cần cập nhật.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $sql="UPDATE marketing_customer_segments SET name='{$nameEsc}',description='{$descriptionEsc}',criteria_json='{$criteriaJson}',estimated_size={$size},status='{$status}',updated_at=NOW() WHERE id={$id}";
            }else $sql="INSERT INTO marketing_customer_segments(name,description,criteria_json,estimated_size,status,created_by,created_at,updated_at) VALUES ('{$nameEsc}','{$descriptionEsc}','{$criteriaJson}',{$size},'{$status}',{$actorId},NOW(),NOW())";
            if(!$this->db->query($sql))jsonResponse(array('success'=>false,'message'=>'Không thể lưu nhóm khách hàng vào aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $savedId=$id>0?$id:(int)$this->db->insert_id;
            writeTmsAuditLog($this->db,$id>0?'MARKETING_SEGMENT_UPDATED':'MARKETING_SEGMENT_CREATED',($id>0?'Cập nhật':'Tạo').' nhóm khách hàng '.$name.'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_customer_segment','entity_id'=>$savedId,'severity'=>'success','status_code'=>200,'metadata'=>array('member_count'=>$size,'status'=>$status)));
            jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật nhóm khách hàng trong aurora_db.':'Đã tạo nhóm khách hàng trong aurora_db.','data'=>array('id'=>$savedId,'name'=>$name,'description'=>$description,'status'=>$status,'criteria'=>$criteria,'member_count'=>$size,'updated_at'=>date('Y-m-d H:i:s'))),$id>0?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($requestMethod==='DELETE'){
            $id=isset($_GET['id'])?(int)$_GET['id']:0;$rows=$this->rows("SELECT id,name FROM marketing_customer_segments WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
            if(!$rows)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy nhóm khách hàng.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query("DELETE FROM marketing_customer_segments WHERE id={$id} LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể xóa nhóm khách hàng khỏi aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,'MARKETING_SEGMENT_DELETED','Đã xóa nhóm khách hàng '.$rows[0]['name'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_customer_segment','entity_id'=>$id,'severity'=>'warning','status_code'=>200));
            jsonResponse(array('success'=>true,'message'=>'Đã xóa nhóm khách hàng khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function notifications()
    {
        global $requestMethod;
        $user=requireAdmin();$actorId=(int)$user['id'];
        $operation=isset($_GET['operation'])?trim((string)$_GET['operation']):'';
        if($requestMethod==='GET'){
            if($operation==='image'){
                $imageId=isset($_GET['id'])?(int)$_GET['id']:0;
                $images=$this->rows("SELECT image_name,image_mime,image_size,image_data FROM marketing_notifications WHERE id={$imageId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_notifications`
                if(!$images||empty($images[0]['image_data'])||(int)$images[0]['image_size']<=0)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy ảnh thông báo.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $image=$images[0];$name=$image['image_name']!==''?$image['image_name']:'marketing-image';
                header('X-Content-Type-Options: nosniff');header('Cache-Control: private, max-age=300');header('Content-Security-Policy: default-src \'none\'; sandbox');header('Content-Type: '.$image['image_mime']);header('Content-Length: '.(int)$image['image_size']);header("Content-Disposition: inline; filename*=UTF-8''".rawurlencode($name));echo $image['image_data'];exit;
            }
            $where=array('1=1');
            if(!empty($_GET['id']))$where[]='n.id='.(int)$_GET['id'];
            if(!empty($_GET['status'])&&in_array($_GET['status'],array('draft','scheduled','sent','cancelled'),true))$where[]="n.status='".$this->db->real_escape_string($_GET['status'])."'";
            if(!empty($_GET['channel'])&&in_array($_GET['channel'],array('email','push','sms','in_app'),true))$where[]="n.channel='".$this->db->real_escape_string($_GET['channel'])."'";
            if(!empty($_GET['q'])){$q=$this->db->real_escape_string(trim((string)$_GET['q']));$where[]="(n.title LIKE '%{$q}%' OR n.message LIKE '%{$q}%' OR n.audience LIKE '%{$q}%')";}
            $rows=$this->rows("SELECT n.id,n.title,n.channel,n.audience,n.segment_id,n.audience_count,n.message,n.image_name,n.image_mime,n.image_size,n.image_alt,n.action_label,n.action_url,n.scheduled_at,n.sent_at,n.sent_count,n.status,n.created_by,n.created_at,n.updated_at,u.full_name creator_name,s.name segment_name FROM marketing_notifications n LEFT JOIN users u ON u.id=n.created_by LEFT JOIN marketing_customer_segments s ON s.id=n.segment_id WHERE ".implode(' AND ',$where)." ORDER BY FIELD(n.status,'scheduled','draft','sent','cancelled'),COALESCE(n.scheduled_at,n.created_at) DESC,n.id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_notifications`
            foreach($rows as $key=>$row){foreach(array('id','segment_id','audience_count','sent_count','image_size') as $field)$rows[$key][$field]=(int)$row[$field];$rows[$key]['has_image']=!empty($row['image_name'])&&(int)$row['image_size']>0;}
            $segments=$this->rows("SELECT id,name,criteria_json,estimated_size FROM marketing_customer_segments WHERE status='active' ORDER BY name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
            $segmentSizes=array();foreach($segments as $key=>$segment){$criteria=$this->segmentCriteria(isset($segment['criteria_json'])?$segment['criteria_json']:'');$segments[$key]['id']=(int)$segment['id'];$segments[$key]['estimated_size']=count($this->segmentMembers($criteria,0));$segmentSizes[(int)$segment['id']]=(int)$segments[$key]['estimated_size'];unset($segments[$key]['criteria_json']);}
            $allCustomers=(int)$this->scalar("SELECT COUNT(*) FROM users WHERE role='customer' AND status='active'");
            foreach($rows as $key=>$row){if(in_array($row['status'],array('draft','scheduled'),true))$rows[$key]['audience_count']=$row['segment_id']>0&&isset($segmentSizes[$row['segment_id']])?$segmentSizes[$row['segment_id']]:($row['segment_id']>0?(int)$row['audience_count']:$allCustomers);}
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array(
                'summary'=>array('total'=>(int)$this->scalar('SELECT COUNT(*) FROM marketing_notifications'),'draft'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_notifications WHERE status='draft'"),'scheduled'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_notifications WHERE status='scheduled'"),'sent'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_notifications WHERE status='sent'"),'cancelled'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_notifications WHERE status='cancelled'"),'recipients'=>(int)$this->scalar("SELECT COALESCE(SUM(sent_count),0) FROM marketing_notifications WHERE status='sent'")),
                'segments'=>$segments,'all_customers'=>$allCustomers,'source'=>'aurora_db','generated_at'=>date('Y-m-d H:i:s')
            )));
        }
        $input=requestJson();$id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        if($requestMethod==='PUT'&&in_array($operation,array('send','cancel'),true)){
            $found=$this->rows("SELECT * FROM marketing_notifications WHERE id={$id} LIMIT 1");if(!$found)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy thông báo Marketing.'),404);$row=$found[0]; // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($operation==='send'){
                if(!in_array($row['status'],array('draft','scheduled'),true))jsonResponse(array('success'=>false,'message'=>'Chỉ thông báo nháp hoặc đã lên lịch mới có thể gửi.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $audience=$this->notificationAudience((int)$row['segment_id']);
                if((int)$audience['count']<=0)jsonResponse(array('success'=>false,'message'=>'Nhóm đã chọn hiện không có khách hàng phù hợp nên chưa thể gửi thông báo.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if(!$this->db->query("UPDATE marketing_notifications SET status='sent',audience_count=".(int)$audience['count'].",sent_count=".(int)$audience['count'].",sent_at=NOW(),updated_at=NOW() WHERE id={$id}"))jsonResponse(array('success'=>false,'message'=>'Không thể ghi nhận gửi thông báo trong aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                writeTmsAuditLog($this->db,'MARKETING_NOTIFICATION_SENT','Đã gửi thông báo '.$row['title'].' đến '.$audience['label'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_notification','entity_id'=>$id,'severity'=>'success','status_code'=>200,'metadata'=>array('recipient_count'=>(int)$audience['count'],'channel'=>$row['channel'])));
                jsonResponse(array('success'=>true,'message'=>'Đã gửi thông báo và ghi nhận '.(int)$audience['count'].' người nhận trong aurora_db.','data'=>array('id'=>$id,'sent_count'=>(int)$audience['count']))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if(!in_array($row['status'],array('draft','scheduled'),true))jsonResponse(array('success'=>false,'message'=>'Không thể hủy thông báo ở trạng thái hiện tại.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query("UPDATE marketing_notifications SET status='cancelled',updated_at=NOW() WHERE id={$id}"))jsonResponse(array('success'=>false,'message'=>'Không thể hủy thông báo: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,'MARKETING_NOTIFICATION_CANCELLED','Đã hủy thông báo '.$row['title'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_notification','entity_id'=>$id,'severity'=>'warning','status_code'=>200));
            jsonResponse(array('success'=>true,'message'=>'Đã hủy thông báo Marketing.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($requestMethod==='POST'||$requestMethod==='PUT'){
            $title=isset($input['title'])?trim((string)$input['title']):'';$message=isset($input['message'])?trim((string)$input['message']):'';$channel=isset($input['channel'])?trim((string)$input['channel']):'in_app';$status=isset($input['status'])?trim((string)$input['status']):'draft';$segmentId=isset($input['segment_id'])?(int)$input['segment_id']:0;
            $imageAlt=isset($input['image_alt'])?trim((string)$input['image_alt']):'';$actionLabel=isset($input['action_label'])?trim((string)$input['action_label']):'';$actionUrl=isset($input['action_url'])?trim((string)$input['action_url']):'';
            if($title===''||$this->contentLength($title)>200)jsonResponse(array('success'=>false,'message'=>'Tiêu đề thông báo phải từ 1 đến 200 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($message===''||$this->contentLength($message)>5000)jsonResponse(array('success'=>false,'message'=>'Nội dung thông báo phải từ 1 đến 5.000 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($this->contentLength($imageAlt)>255)jsonResponse(array('success'=>false,'message'=>'Mô tả ảnh không được vượt quá 255 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($this->contentLength($actionLabel)>80)jsonResponse(array('success'=>false,'message'=>'Tên nút hành động không được vượt quá 80 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($this->contentLength($actionUrl)>500)jsonResponse(array('success'=>false,'message'=>'Liên kết hành động không được vượt quá 500 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(($actionLabel===''&&$actionUrl!=='')||($actionLabel!==''&&$actionUrl===''))jsonResponse(array('success'=>false,'message'=>'Nút hành động cần có đủ tên nút và liên kết.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($actionUrl!==''&&!preg_match('#^https?://#i',$actionUrl))jsonResponse(array('success'=>false,'message'=>'Liên kết hành động phải bắt đầu bằng http:// hoặc https://.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($channel,array('email','push','sms','in_app'),true))jsonResponse(array('success'=>false,'message'=>'Kênh gửi không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($status,array('draft','scheduled'),true))jsonResponse(array('success'=>false,'message'=>'Thông báo chỉ được lưu nháp hoặc lên lịch.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($id>0){$current=$this->rows("SELECT status FROM marketing_notifications WHERE id={$id} LIMIT 1");if(!$current)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy thông báo cần cập nhật.'),404);if($current[0]['status']==='sent')jsonResponse(array('success'=>false,'message'=>'Thông báo đã gửi không thể chỉnh sửa.'),422);}
            $audience=$this->notificationAudience($segmentId);$scheduledAt=null;
            if($status==='scheduled'){$scheduledAt=$this->contentDate(isset($input['scheduled_at'])?$input['scheduled_at']:'','Thời gian gửi');if($scheduledAt===null||strtotime($scheduledAt)<=time())jsonResponse(array('success'=>false,'message'=>'Thời gian gửi phải lớn hơn thời điểm hiện tại.'),422);}
            $titleEsc=$this->db->real_escape_string($title);$messageEsc=$this->db->real_escape_string($message);$channelEsc=$this->db->real_escape_string($channel);$audienceEsc=$this->db->real_escape_string($audience['label']);$scheduledSql=$scheduledAt===null?'NULL':"'".$this->db->real_escape_string($scheduledAt)."'";$segmentSql=$segmentId>0?(string)$segmentId:'NULL';
            $imageAltSql=$imageAlt===''?'NULL':"'".$this->db->real_escape_string($imageAlt)."'";$actionLabelSql=$actionLabel===''?'NULL':"'".$this->db->real_escape_string($actionLabel)."'";$actionUrlSql=$actionUrl===''?'NULL':"'".$this->db->real_escape_string($actionUrl)."'";
            $imageDataUrl=isset($input['image_data_url'])?trim((string)$input['image_data_url']):'';$removeImage=!empty($input['remove_image']);$imageSet='';$imageInsertColumns='';$imageInsertValues='';
            if($imageDataUrl!==''){
                if(!preg_match('#^data:(image/(?:jpeg|png|webp|gif));base64,(.+)$#s',$imageDataUrl,$matches))jsonResponse(array('success'=>false,'message'=>'Ảnh phải là JPG, PNG, WEBP hoặc GIF hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $imageBinary=base64_decode($matches[2],true);$imageSize=$imageBinary===false?0:strlen($imageBinary);
                if($imageSize<=0||$imageSize>5*1024*1024)jsonResponse(array('success'=>false,'message'=>'Ảnh đính kèm phải có dung lượng tối đa 5 MB.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $imageName=isset($input['image_name'])?basename(trim((string)$input['image_name'])):'marketing-image';$imageName=preg_replace('/[^A-Za-z0-9._-]/','_',$imageName);if($imageName==='')$imageName='marketing-image';$imageName=substr($imageName,0,255);
                $imageNameEsc=$this->db->real_escape_string($imageName);$imageMimeEsc=$this->db->real_escape_string($matches[1]);$imageDataEsc=$this->db->real_escape_string($imageBinary);
                $imageSet=",image_name='{$imageNameEsc}',image_mime='{$imageMimeEsc}',image_size={$imageSize},image_data='{$imageDataEsc}'";
                $imageInsertColumns=',image_name,image_mime,image_size,image_data';$imageInsertValues=",'{$imageNameEsc}','{$imageMimeEsc}',{$imageSize},'{$imageDataEsc}'";
            }elseif($removeImage){$imageSet=',image_name=NULL,image_mime=NULL,image_size=0,image_data=NULL';}
            if($id>0)$sql="UPDATE marketing_notifications SET title='{$titleEsc}',channel='{$channelEsc}',audience='{$audienceEsc}',segment_id={$segmentSql},audience_count=".(int)$audience['count'].",message='{$messageEsc}',image_alt={$imageAltSql},action_label={$actionLabelSql},action_url={$actionUrlSql}{$imageSet},scheduled_at={$scheduledSql},status='{$status}',sent_count=0,sent_at=NULL,updated_at=NOW() WHERE id={$id}";
            else $sql="INSERT INTO marketing_notifications(title,channel,audience,segment_id,audience_count,message,image_alt,action_label,action_url,scheduled_at,status,created_by,created_at,updated_at{$imageInsertColumns}) VALUES ('{$titleEsc}','{$channelEsc}','{$audienceEsc}',{$segmentSql},".(int)$audience['count'].",'{$messageEsc}',{$imageAltSql},{$actionLabelSql},{$actionUrlSql},{$scheduledSql},'{$status}',{$actorId},NOW(),NOW(){$imageInsertValues})";
            if(!$this->db->query($sql))jsonResponse(array('success'=>false,'message'=>'Không thể lưu thông báo Marketing vào aurora_db: '.$this->db->error),500);$savedId=$id>0?$id:(int)$this->db->insert_id; // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,$id>0?'MARKETING_NOTIFICATION_UPDATED':'MARKETING_NOTIFICATION_CREATED',($id>0?'Cập nhật':'Tạo').' thông báo '.$title.'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_notification','entity_id'=>$savedId,'severity'=>'success','status_code'=>200,'metadata'=>array('status'=>$status,'channel'=>$channel,'audience_count'=>(int)$audience['count'],'has_image'=>$imageDataUrl!==''||(!$removeImage&&$id>0),'action_url'=>$actionUrl)));
            jsonResponse(array('success'=>true,'message'=>$status==='scheduled'?'Đã lên lịch thông báo trong aurora_db.':($id>0?'Đã cập nhật bản nháp thông báo.':'Đã tạo bản nháp thông báo.'),'data'=>array('id'=>$savedId,'audience_count'=>(int)$audience['count'],'has_image'=>$imageDataUrl!==''||(!$removeImage&&$id>0))),$id>0?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($requestMethod==='DELETE'){
            $found=$this->rows("SELECT id,title,status FROM marketing_notifications WHERE id={$id} LIMIT 1");if(!$found)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy thông báo Marketing.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($found[0]['status'],array('draft','cancelled'),true))jsonResponse(array('success'=>false,'message'=>'Chỉ được xóa thông báo nháp hoặc đã hủy.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query("DELETE FROM marketing_notifications WHERE id={$id} LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể xóa thông báo: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,'MARKETING_NOTIFICATION_DELETED','Đã xóa thông báo '.$found[0]['title'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_notification','entity_id'=>$id,'severity'=>'warning','status_code'=>200));
            jsonResponse(array('success'=>true,'message'=>'Đã xóa thông báo khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function notificationAudience($segmentId)
    {
        if($segmentId<=0)return array('label'=>'Tất cả khách hàng đang hoạt động','count'=>(int)$this->scalar("SELECT COUNT(*) FROM users WHERE role='customer' AND status='active'"));
        $rows=$this->rows("SELECT id,name,criteria_json,status FROM marketing_customer_segments WHERE id=".(int)$segmentId." LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_customer_segments`
        if(!$rows||$rows[0]['status']!=='active')jsonResponse(array('success'=>false,'message'=>'Nhóm khách hàng không tồn tại hoặc đã ngừng sử dụng.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $criteria=$this->segmentCriteria(isset($rows[0]['criteria_json'])?$rows[0]['criteria_json']:'');
        return array('label'=>$rows[0]['name'],'count'=>count($this->segmentMembers($criteria,0)));
    }

    private function segmentCriteria($value)
    {
        if(is_array($value))$raw=$value;else{$raw=json_decode(trim((string)$value),true);if(!is_array($raw))$raw=array();}
        $memberships=array();$inputMemberships=isset($raw['memberships'])?$raw['memberships']:(isset($raw['membership'])?$raw['membership']:array());if(!is_array($inputMemberships))$inputMemberships=array($inputMemberships);
        foreach($inputMemberships as $membership){$membership=strtoupper(trim((string)$membership));if(in_array($membership,array('STANDARD','SILVER','GOLD','VIP','PLATINUM'),true)&&!in_array($membership,$memberships,true))$memberships[]=$membership;}
        $status=isset($raw['customer_status'])?$raw['customer_status']:(isset($raw['status'])?$raw['status']:'all');if(!in_array($status,array('all','active','inactive'),true))$status='all';
        $minPoints=max(0,isset($raw['min_points'])?(int)$raw['min_points']:0);$maxPoints=max(0,isset($raw['max_points'])?(int)$raw['max_points']:0);if($maxPoints>0&&$maxPoints<$minPoints)$maxPoints=$minPoints;
        return array('customer_status'=>$status,'memberships'=>$memberships,'min_points'=>$minPoints,'max_points'=>$maxPoints,'min_orders'=>max(0,isset($raw['min_orders'])?(int)$raw['min_orders']:0),'min_spend'=>max(0,isset($raw['min_spend'])?(float)$raw['min_spend']:0),'inactive_days'=>max(0,isset($raw['inactive_days'])?(int)$raw['inactive_days']:0));
    }

    private function segmentMembers($criteria,$limit)
    {
        $where=array("u.role='customer'");
        if($criteria['customer_status']!=='all')$where[]="u.status='".$this->db->real_escape_string($criteria['customer_status'])."'";
        if(count($criteria['memberships'])){$escaped=array();foreach($criteria['memberships'] as $membership)$escaped[]="'".$this->db->real_escape_string($membership)."'";$where[]='UPPER(u.membership_level) IN ('.implode(',',$escaped).')';}
        if($criteria['min_points']>0)$where[]='u.points>='.(int)$criteria['min_points'];if($criteria['max_points']>0)$where[]='u.points<='.(int)$criteria['max_points'];
        if($criteria['min_orders']>0)$where[]='COALESCE(o.order_count,0)>='.(int)$criteria['min_orders'];if($criteria['min_spend']>0)$where[]='COALESCE(o.total_spend,0)>='.(float)$criteria['min_spend'];
        if($criteria['inactive_days']>0)$where[]='DATEDIFF(CURDATE(),DATE(COALESCE(o.last_order_at,u.last_login,u.created_at)))>='.(int)$criteria['inactive_days'];
        $limitSql=$limit>0?' LIMIT '.(int)$limit:'';
        return $this->rows("SELECT u.id,u.full_name,u.email,u.phone,u.status,u.membership_level,u.points,u.last_login,u.created_at,COALESCE(o.order_count,0) order_count,COALESCE(o.total_spend,0) total_spend,o.last_order_at FROM users u LEFT JOIN (SELECT customer_id,COUNT(*) order_count,COALESCE(SUM(total_amount),0) total_spend,MAX(created_at) last_order_at FROM orders WHERE status='PAID' GROUP BY customer_id) o ON o.customer_id=u.id WHERE ".implode(' AND ',$where)." ORDER BY COALESCE(o.total_spend,0) DESC,u.points DESC,u.id DESC{$limitSql}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
    }

    private function campaigns()
    {
        global $requestMethod;
        $user = requireAdmin();
        $actorId = (int)$user['id'];
        if ($requestMethod === 'GET') {
            $where = array('1=1');
            $status = isset($_GET['status']) ? trim((string)$_GET['status']) : 'all';
            $allowed = array('draft','planned','running','paused','completed');
            if (in_array($status,$allowed,true)) $where[] = "c.status='".$this->db->real_escape_string($status)."'";
            if (!empty($_GET['q'])) {
                $q=$this->db->real_escape_string(trim((string)$_GET['q']));
                $where[]="(c.campaign_code LIKE '%{$q}%' OR c.name LIKE '%{$q}%' OR c.objective LIKE '%{$q}%' OR m.title LIKE '%{$q}%')";
            }
            $rows=$this->rows("SELECT c.*,m.title movie_title,m.poster_url movie_poster,u.full_name owner_name,
                CASE WHEN c.impressions>0 THEN ROUND(c.clicks*100/c.impressions,2) ELSE 0 END ctr,
                CASE WHEN c.clicks>0 THEN ROUND(c.conversions*100/c.clicks,2) ELSE 0 END conversion_rate
                FROM marketing_campaigns c LEFT JOIN movies m ON m.id=c.movie_id LEFT JOIN users u ON u.id=c.owner_id
                WHERE ".implode(' AND ',$where)." ORDER BY FIELD(c.status,'running','planned','paused','draft','completed'),c.start_date DESC,c.id DESC");
            $summary=array(
                'total'=>(int)$this->scalar('SELECT COUNT(*) FROM marketing_campaigns'),
                'running'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='running'"),
                'planned'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='planned'"),
                'draft'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='draft'"),
                'paused'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='paused'"),
                'completed'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='completed'"),
                'budget'=>(float)$this->scalar('SELECT COALESCE(SUM(budget),0) FROM marketing_campaigns'),
                'spent'=>(float)$this->scalar('SELECT COALESCE(SUM(spent_budget),0) FROM marketing_campaigns'),
                'reach'=>(int)$this->scalar('SELECT COALESCE(SUM(actual_reach),0) FROM marketing_campaigns')
            );
            $movies=$this->rows("SELECT id,title,movie_code,poster_url,status FROM movies WHERE status IN ('now_showing','coming_soon','NOW_SHOWING','COMING_SOON','special_showing') ORDER BY release_date DESC,title"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movies`
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('summary'=>$summary,'movies'=>$movies,'source'=>'aurora_db'))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($requestMethod === 'DELETE') {
            $id=isset($_GET['id'])?(int)$_GET['id']:0;
            $row=$this->rows("SELECT id,name,status,owner_id FROM marketing_campaigns WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_campaigns`
            if (!$row) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy chiến dịch.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if ($row[0]['status']!=='draft') jsonResponse(array('success'=>false,'message'=>'Chỉ được xóa chiến dịch đang ở trạng thái Bản nháp.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if (!$this->db->query("DELETE FROM marketing_campaigns WHERE id={$id} LIMIT 1")) jsonResponse(array('success'=>false,'message'=>'Không thể xóa chiến dịch: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            writeTmsAuditLog($this->db,'MARKETING_CAMPAIGN_DELETED','Đã xóa bản nháp chiến dịch '.$row[0]['name'].'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_campaign','entity_id'=>$id,'severity'=>'warning','status_code'=>200));
            jsonResponse(array('success'=>true,'message'=>'Đã xóa bản nháp chiến dịch khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($requestMethod !== 'POST' && $requestMethod !== 'PUT') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $input=requestJson();$id=isset($input['id'])?(int)$input['id']:0;
        $name=isset($input['name'])?trim((string)$input['name']):'';
        $code=isset($input['campaign_code'])?strtoupper(trim((string)$input['campaign_code'])):'';
        $objective=isset($input['objective'])?trim((string)$input['objective']):'';
        $description=isset($input['description'])?trim((string)$input['description']):'';
        $channel=isset($input['channel'])?trim((string)$input['channel']):'';
        $audience=isset($input['target_audience'])?trim((string)$input['target_audience']):'';
        $movieId=isset($input['movie_id'])?(int)$input['movie_id']:0;
        $budget=isset($input['budget'])?max(0,(float)$input['budget']):0;
        $spent=isset($input['spent_budget'])?max(0,(float)$input['spent_budget']):0;
        $expected=isset($input['expected_reach'])?max(0,(int)$input['expected_reach']):0;
        $actual=isset($input['actual_reach'])?max(0,(int)$input['actual_reach']):0;
        $impressions=isset($input['impressions'])?max(0,(int)$input['impressions']):0;
        $clicks=isset($input['clicks'])?max(0,(int)$input['clicks']):0;
        $conversions=isset($input['conversions'])?max(0,(int)$input['conversions']):0;
        $start=isset($input['start_date'])?trim((string)$input['start_date']):'';$end=isset($input['end_date'])?trim((string)$input['end_date']):'';
        $status=isset($input['status'])?trim((string)$input['status']):'draft';$statuses=array('draft','planned','running','paused','completed');
        if ($name===''||strlen($name)>180) jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập tên chiến dịch hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($code!==''&&!preg_match('/^[A-Z0-9_-]{3,40}$/',$code)) jsonResponse(array('success'=>false,'message'=>'Mã chiến dịch chỉ gồm chữ in hoa, số, gạch ngang hoặc gạch dưới.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($objective===''||$channel===''||$audience==='') jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập mục tiêu, kênh triển khai và đối tượng mục tiêu.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$end)||$end<$start) jsonResponse(array('success'=>false,'message'=>'Thời gian chiến dịch không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!in_array($status,$statuses,true)) jsonResponse(array('success'=>false,'message'=>'Trạng thái chiến dịch không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($spent>$budget) jsonResponse(array('success'=>false,'message'=>'Chi phí thực tế không được vượt ngân sách chiến dịch.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($clicks>$impressions) jsonResponse(array('success'=>false,'message'=>'Lượt nhấp không được lớn hơn lượt hiển thị.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($conversions>$clicks) jsonResponse(array('success'=>false,'message'=>'Lượt chuyển đổi không được lớn hơn lượt nhấp.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($movieId>0&&(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE id={$movieId}")!==1) jsonResponse(array('success'=>false,'message'=>'Phim được chọn không tồn tại trong aurora_db.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($code==='') $code='MKT-'.date('Ym').'-'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,6));
        $fields=array('campaign_code'=>$code,'name'=>$name,'objective'=>$objective,'description'=>$description,'channel'=>$channel,'target_audience'=>$audience,'movie_id'=>$movieId>0?$movieId:null,'budget'=>$budget,'spent_budget'=>$spent,'expected_reach'=>$expected,'actual_reach'=>$actual,'impressions'=>$impressions,'clicks'=>$clicks,'conversions'=>$conversions,'start_date'=>$start,'end_date'=>$end,'status'=>$status);
        $sets=array();foreach($fields as $key=>$value)$sets[]="`{$key}`=".($value===null?'NULL':"'".$this->db->real_escape_string((string)$value)."'");
        if ($id>0) {
            if ((int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE id={$id}")!==1) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy chiến dịch cần cập nhật.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $sql="UPDATE marketing_campaigns SET ".implode(',',$sets).",updated_at=NOW() WHERE id={$id}";
        } else $sql="INSERT INTO marketing_campaigns SET ".implode(',',$sets).",owner_id={$actorId},created_at=NOW(),updated_at=NOW()";
        if (!$this->db->query($sql)) {
            if ((int)$this->db->errno===1062) jsonResponse(array('success'=>false,'message'=>'Mã chiến dịch đã tồn tại. Vui lòng chọn mã khác.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            jsonResponse(array('success'=>false,'message'=>'Không thể lưu chiến dịch vào aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $savedId=$id>0?$id:(int)$this->db->insert_id;
        writeTmsAuditLog($this->db,$id>0?'MARKETING_CAMPAIGN_UPDATED':'MARKETING_CAMPAIGN_CREATED',($id>0?'Cập nhật':'Tạo').' chiến dịch '.$name.'.',array('user_id'=>$actorId,'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing','entity_type'=>'marketing_campaign','entity_id'=>$savedId,'severity'=>'success','status_code'=>200,'metadata'=>array('status'=>$status,'budget'=>$budget)));
        jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật chiến dịch trong aurora_db.':'Đã tạo chiến dịch mới trong aurora_db.','data'=>array('id'=>$savedId)), $id>0?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function logPromotionHistory($promotionId, $action, $from, $to, $user, $note)
    {
        $actorId=(int)$user['id'];
        $actorName=$this->db->real_escape_string((string)$user['full_name']);
        $actorRole=$this->db->real_escape_string(AdminController::normalizeRole($user['role']));
        $actionEsc=$this->db->real_escape_string($action);
        $fromSql=$from===null?'NULL':"'".$this->db->real_escape_string($from)."'";
        $toEsc=$this->db->real_escape_string($to);
        $noteEsc=$this->db->real_escape_string((string)$note);
        if(!$this->db->query("INSERT INTO marketing_promotion_history (promotion_id,action_name,from_status,to_status,actor_id,actor_name,actor_role,note,created_at) VALUES ({$promotionId},'{$actionEsc}',{$fromSql},'{$toEsc}',{$actorId},'{$actorName}','{$actorRole}','{$noteEsc}',NOW())")) { // Thêm bản ghi mới (INSERT) vào bảng `marketing_promotion_history`
            throw new Exception('Không thể ghi lịch sử chương trình khuyến mãi: '.$this->db->error);
        }
    }

    private function promotionReviewIssues($row)
    {
        $issues = array();
        if (trim((string)$row['description']) === '' && trim((string)$row['details']) === '') $issues[] = 'Bổ sung nội dung chương trình hiển thị cho khách hàng.';
        if (trim((string)$row['terms_text']) === '') $issues[] = 'Bổ sung điều kiện áp dụng.';
        if (empty($row['start_date']) || empty($row['end_date']) || $row['start_date'] === '0000-00-00' ||
            $row['end_date'] < $row['start_date'] || $row['end_date'] < date('Y-m-d')) {
            $issues[] = 'Cập nhật khoảng hiệu lực hợp lệ, có ngày kết thúc từ hôm nay trở đi.';
        }
        $type = !empty($row['benefit_type']) ? $row['benefit_type'] : $row['discount_type'];
        if (in_array($type,array('percent','amount'),true) &&
            ((float)$row['discount_value'] <= 0 || ($type === 'percent' && (float)$row['discount_value'] > 100))) {
            $issues[] = 'Nhập giá trị giảm giá hợp lệ.';
        }
        if ($type === 'gift_product' && ((int)$row['gift_product_id'] <= 0 || (int)$row['gift_quantity'] <= 0)) {
            $issues[] = 'Chọn sản phẩm tặng và số lượng quà.';
        }
        if ($type === 'buy_x_get_y' && ((int)$row['buy_quantity'] <= 0 || (int)$row['get_quantity'] <= 0)) {
            $issues[] = 'Nhập số lượng mua và số lượng tặng.';
        }
        return $issues;
    }

    private function promotions($reviewOnly = false)
    {
        global $requestMethod;
        $user=requireAdmin();
        $role=AdminController::normalizeRole($user['role']);
        $actorId=(int)$user['id'];
        $isAdmin=$role==='super_admin';
        $scope=$isAdmin?'1=1':"(p.created_by={$actorId} OR EXISTS(SELECT 1 FROM promotion_department_assignments pa_scope WHERE pa_scope.promotion_id=p.id AND pa_scope.recipient_role='marketing_manager'))";
        if ($reviewOnly && !$isAdmin) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xem hồ sơ duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        if($requestMethod==='GET') {
            $where=array($scope);
            $detailId = isset($_GET['view']) && $_GET['view'] === 'approval_detail' && isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if (isset($_GET['view']) && $_GET['view'] === 'approval_detail') {
                if (!$isAdmin) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được mở hồ sơ duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                if ($detailId <= 0) jsonResponse(array('success'=>false,'message'=>'Mã hồ sơ không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $where[] = 'p.id='.$detailId;
            }
            if(!empty($_GET['approval_status'])&&in_array($_GET['approval_status'],array('draft','pending_approval','approved','revision_requested'),true)) {
                $where[]="p.approval_status='".$this->db->real_escape_string($_GET['approval_status'])."'";
            }
            if(!empty($_GET['publication_status'])&&in_array($_GET['publication_status'],array('draft','published','paused','expired'),true)) {
                $where[]="p.publication_status='".$this->db->real_escape_string($_GET['publication_status'])."'";
            }
            if(!empty($_GET['q'])) {
                $q=$this->db->real_escape_string(trim((string)$_GET['q']));
                $where[]="(p.promotion_code LIKE '%{$q}%' OR p.name LIKE '%{$q}%' OR p.description LIKE '%{$q}%')";
            }
            $rows=$this->rows("SELECT p.*,creator.full_name creator_name,v.used_count voucher_used_count,v.status voucher_status,gift.name gift_product_name,gift.sku gift_product_sku,gift.unit gift_product_unit,gift.image_url gift_product_image,
                    COALESCE(deployment.theater_count,0) theater_count,
                    COALESCE(deployment.active_theater_count,0) active_theater_count,
                    COALESCE(deployment.pending_theater_count,0) pending_theater_count,
                    COALESCE(deployment.redemption_count,0) deployment_redemption_count,
                    COALESCE(assignment.assignment_count,0) assignment_count,COALESCE(assignment.completed_count,0) completed_assignment_count,
                    assignment.assignment_labels
                FROM marketing_promotions p
                LEFT JOIN users creator ON creator.id=p.created_by
                LEFT JOIN vouchers v ON v.id=p.voucher_id
                LEFT JOIN products gift ON gift.id=p.gift_product_id
                LEFT JOIN (
                    SELECT promotion_id,COUNT(*) theater_count,
                        SUM(CASE WHEN status='active' AND pos_enabled=1 THEN 1 ELSE 0 END) active_theater_count,
                        SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) pending_theater_count,
                        SUM(redemption_count) redemption_count
                    FROM promotion_theater_deployments GROUP BY promotion_id
                ) deployment ON deployment.promotion_id=p.id
                LEFT JOIN (SELECT promotion_id,COUNT(*) assignment_count,SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) completed_count,GROUP_CONCAT(DISTINCT recipient_label ORDER BY recipient_label SEPARATOR ', ') assignment_labels FROM promotion_department_assignments GROUP BY promotion_id) assignment ON assignment.promotion_id=p.id
                WHERE ".implode(' AND ',$where)."
                ORDER BY FIELD(p.approval_status,'pending_approval','revision_requested','draft','approved'),p.updated_at DESC,p.id DESC");
            if ($detailId > 0) {
                if (!$rows) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ khuyến mãi.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $detail = $rows[0];
                $detail['review_issues'] = $this->promotionReviewIssues($detail);
                $detail['history'] = $this->rows("SELECT id,action_name,from_status,to_status,actor_name,actor_role,note,created_at
                    FROM marketing_promotion_history WHERE promotion_id={$detailId} ORDER BY id DESC");
                $detail['assignments'] = $this->rows("SELECT pa.id,pa.recipient_label,pa.responsibility,pa.due_date,pa.status,
                    pa.assigned_by_name,pa.assigned_at,t.name theater_name
                    FROM promotion_department_assignments pa LEFT JOIN theaters t ON t.id=pa.theater_id
                    WHERE pa.promotion_id={$detailId} ORDER BY pa.id");
                $detail['deployments'] = $this->rows("SELECT d.id,t.name theater_name,d.status,d.pos_enabled,d.applies_to,
                    d.redemption_count,d.received_at,d.configured_at
                    FROM promotion_theater_deployments d INNER JOIN theaters t ON t.id=d.theater_id
                    WHERE d.promotion_id={$detailId} ORDER BY t.name,d.id");
                jsonResponse(array('success'=>true,'data'=>$detail)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $summaryWhere=$scope;
            $summary=array(
                'total'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere}"),
                'draft'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.approval_status='draft'"),
                'pending'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.approval_status='pending_approval'"),
                'approved'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.approval_status='approved'"),
                'revision'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.approval_status='revision_requested'"),
                'published'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.publication_status='published'"),
                'unpublished'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.publication_status='draft'"),
                'paused'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE {$summaryWhere} AND p.publication_status='paused'"),
                'active_theaters'=>(int)$this->scalar("SELECT COUNT(*) FROM promotion_theater_deployments d INNER JOIN marketing_promotions p ON p.id=d.promotion_id WHERE {$summaryWhere} AND d.status='active' AND d.pos_enabled=1"),
                'redemptions'=>(int)$this->scalar("SELECT COALESCE(SUM(d.redemption_count),0) FROM promotion_theater_deployments d INNER JOIN marketing_promotions p ON p.id=d.promotion_id WHERE {$summaryWhere}")
            );
            $history=array();
            if(!empty($_GET['id'])) {
                $id=(int)$_GET['id'];
                $allowed=(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions p WHERE p.id={$id} AND {$scope}");
                if(!$allowed) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy kế hoạch khuyến mãi.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $history=$this->rows("SELECT action_name,from_status,to_status,actor_name,actor_role,note,created_at FROM marketing_promotion_history WHERE promotion_id={$id} ORDER BY id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotion_history`
            }
            $giftProducts=$this->rows("SELECT id,sku,name,category,unit,image_url,status FROM products WHERE status='active' ORDER BY category,name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `products`
            $theaters=$this->rows("SELECT id,name FROM theaters ORDER BY name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
            $assignments=array();if(!empty($_GET['id'])){$id=(int)$_GET['id'];$assignments=$this->rows("SELECT id,recipient_role,recipient_label,theater_id,responsibility,due_date,status,assigned_by_name,assigned_at,accepted_at,completed_at FROM promotion_department_assignments WHERE promotion_id={$id} ORDER BY id");}
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('summary'=>$summary,'history'=>$history,'assignments'=>$assignments,'theaters'=>$theaters,'role'=>$role,'source'=>'aurora_db','gift_products'=>$giftProducts))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $input=requestJson();
        $operation=isset($input['operation'])?trim((string)$input['operation']):(isset($_GET['operation'])?trim((string)$_GET['operation']):'save');
        $id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);

        if ($reviewOnly && $operation !== 'review') jsonResponse(array('success'=>false,'message'=>'Chỉ hỗ trợ quyết định phê duyệt hồ sơ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($operation==='admin_save') {
            if(!$isAdmin)jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được lập và điều phối chương trình.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $name=isset($input['name'])?trim((string)$input['name']):'';$code=isset($input['promotion_code'])?strtoupper(trim((string)$input['promotion_code'])):'';
            $description=isset($input['description'])?trim((string)$input['description']):'';$terms=isset($input['terms_text'])?trim((string)$input['terms_text']):'';$objective=isset($input['admin_objective'])?trim((string)$input['admin_objective']):'';$coordination=isset($input['coordination_note'])?trim((string)$input['coordination_note']):'';
            $start=isset($input['start_date'])?trim((string)$input['start_date']):'';$end=isset($input['end_date'])?trim((string)$input['end_date']):'';$benefit=isset($input['benefit_type'])?trim((string)$input['benefit_type']):'percent';$discount=isset($input['discount_value'])?max(0,(float)$input['discount_value']):0;
            if($name===''||strlen($name)>180||$description===''||$terms===''||$objective==='')jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập đầy đủ tên, mô tả, mục tiêu và điều kiện chương trình.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($code==='')$code='CTKM-ADMIN-'.date('ymd').'-'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,4));if(!preg_match('/^[A-Z0-9_-]{3,40}$/',$code))jsonResponse(array('success'=>false,'message'=>'Mã CTKM không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($benefit,array('percent','amount','other'),true)||($benefit!=='other'&&$discount<=0))jsonResponse(array('success'=>false,'message'=>'Quyền lợi chương trình không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$end)||$end<$start)jsonResponse(array('success'=>false,'message'=>'Thời gian triển khai không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $assignments=isset($input['assignments'])&&is_array($input['assignments'])?$input['assignments']:array();if(!$assignments)jsonResponse(array('success'=>false,'message'=>'Hãy chọn ít nhất một bộ phận thực hiện.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $allowedRoles=array('marketing_manager'=>'Bộ phận Marketing','cinema_admin'=>'Quản lý rạp','supervisor'=>'Giám sát vận hành','accounting'=>'Kế toán','hr_manager'=>'Quản lý nhân sự');
            $actorName=$this->db->real_escape_string($user['full_name']);$fields=array('promotion_code'=>$code,'name'=>$name,'description'=>$description,'details'=>isset($input['details'])?trim((string)$input['details']):'','terms_text'=>$terms,'category'=>isset($input['category'])?(string)$input['category']:'ticket','audience'=>isset($input['audience'])?(string)$input['audience']:'all','badge_text'=>isset($input['badge_text'])?(string)$input['badge_text']:'ƯU ĐÃI AURORA','theme_color'=>isset($input['theme_color'])?(string)$input['theme_color']:'#D99A1B','benefit_type'=>$benefit,'discount_type'=>$benefit,'benefit_title'=>isset($input['benefit_title'])?(string)$input['benefit_title']:$name,'discount_value'=>$discount,'min_order_amount'=>isset($input['min_order_amount'])?max(0,(float)$input['min_order_amount']):0,'max_discount'=>isset($input['max_discount'])?max(0,(float)$input['max_discount']):0,'start_date'=>$start,'end_date'=>$end,'usage_limit'=>isset($input['usage_limit'])?max(0,(int)$input['usage_limit']):0,'source_type'=>'admin_plan','admin_objective'=>$objective,'coordination_note'=>$coordination);
            $sets=array();foreach($fields as $key=>$value)$sets[]="`{$key}`='".$this->db->real_escape_string((string)$value)."'";
            $this->db->query('START TRANSACTION');try{ // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                if($id>0){if(!(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions WHERE id={$id}"))throw new Exception('Chương trình không tồn tại.');if(!$this->db->query("UPDATE marketing_promotions SET ".implode(',',$sets).",approval_status='approved',reviewed_by='{$actorName}',reviewed_at=NOW(),updated_at=NOW() WHERE id={$id}"))throw new Exception($this->db->error);$savedId=$id;}else{if(!$this->db->query("INSERT INTO marketing_promotions SET ".implode(',',$sets).",approval_status='approved',publication_status='draft',status='inactive',created_by={$actorId},reviewed_by='{$actorName}',reviewed_at=NOW(),created_at=NOW(),updated_at=NOW()"))throw new Exception($this->db->error);$savedId=(int)$this->db->insert_id;}
                if(!$this->db->query("DELETE FROM promotion_department_assignments WHERE promotion_id={$savedId}"))throw new Exception($this->db->error); // Xóa bản ghi (DELETE) khỏi bảng `promotion_department_assignments`
                foreach($assignments as $assignment){$recipient=isset($assignment['recipient_role'])?(string)$assignment['recipient_role']:'';if(!isset($allowedRoles[$recipient]))throw new Exception('Bộ phận nhận việc không hợp lệ.');$theater=isset($assignment['theater_id'])?(int)$assignment['theater_id']:0;$responsibility=isset($assignment['responsibility'])?trim((string)$assignment['responsibility']):'';$due=isset($assignment['due_date'])&&preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$assignment['due_date'])?(string)$assignment['due_date']:$start;if($responsibility==='')throw new Exception('Nội dung phân công không được để trống.');$label=$allowedRoles[$recipient];if($recipient==='cinema_admin'&&$theater>0){$theaterName=(string)$this->scalar("SELECT name FROM theaters WHERE id={$theater} LIMIT 1");if($theaterName==='')throw new Exception('Rạp nhận việc không tồn tại.');$label.=' · '.$theaterName;}$r=$this->db->real_escape_string($recipient);$le=$this->db->real_escape_string($label);$re=$this->db->real_escape_string($responsibility);$theaterSql=$theater>0?(string)$theater:'NULL';if(!$this->db->query("INSERT INTO promotion_department_assignments(promotion_id,recipient_role,recipient_label,theater_id,responsibility,due_date,status,assigned_by,assigned_by_name,assigned_at) VALUES({$savedId},'{$r}','{$le}',{$theaterSql},'{$re}','{$due}','assigned',{$actorId},'{$actorName}',NOW())"))throw new Exception($this->db->error);}
                $this->logPromotionHistory($savedId,$id>0?'admin_updated':'admin_created',null,'approved',$user,'Quản lý tổng lập kế hoạch và phân công thực hiện.');$this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            }catch(Exception $error){$this->db->rollback();$message=(int)$this->db->errno===1062?'Mã chương trình đã tồn tại.':$error->getMessage();jsonResponse(array('success'=>false,'message'=>'Không thể lưu kế hoạch: '.$message),422);}jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật kế hoạch và phân công.':'Đã tạo kế hoạch CTKM và gửi đến các bộ phận.','data'=>array('id'=>$savedId)),201);
        }

        if($operation==='admin_delete') {
            if(!$isAdmin)jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xóa chương trình.'),403);$found=$this->rows("SELECT p.id,p.name,p.voucher_id,COALESCE(v.used_count,0) used_count FROM marketing_promotions p LEFT JOIN vouchers v ON v.id=p.voucher_id WHERE p.id={$id} LIMIT 1");if(!$found)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy chương trình.'),404);if((int)$found[0]['used_count']>0)jsonResponse(array('success'=>false,'message'=>'Chương trình đã phát sinh lượt sử dụng nên không thể xóa; hãy tạm dừng để bảo toàn lịch sử.'),409);$voucherId=(int)$found[0]['voucher_id'];$this->db->query('START TRANSACTION');try{if(!$this->db->query("DELETE FROM promotion_department_assignments WHERE promotion_id={$id}"))throw new Exception($this->db->error);if(!$this->db->query("DELETE FROM promotion_theater_deployments WHERE promotion_id={$id}"))throw new Exception($this->db->error);if(!$this->db->query("DELETE FROM marketing_promotion_history WHERE promotion_id={$id}"))throw new Exception($this->db->error);if(!$this->db->query("DELETE FROM marketing_promotions WHERE id={$id}"))throw new Exception($this->db->error);if($voucherId>0&&!$this->db->query("DELETE FROM vouchers WHERE id={$voucherId}"))throw new Exception($this->db->error);$this->db->commit();}catch(Exception $error){$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể xóa chương trình: '.$error->getMessage()),500);}jsonResponse(array('success'=>true,'message'=>'Đã xóa chương trình và dữ liệu phân công liên quan khỏi aurora_db.')); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        }

        if($requestMethod==='DELETE') {
            if($isAdmin) jsonResponse(array('success'=>false,'message'=>'Quản lý tổng không xóa hồ sơ Marketing trong quy trình phê duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $row=$this->rows("SELECT id,name,approval_status,created_by FROM marketing_promotions WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if(!$row||(int)$row[0]['created_by']!==$actorId) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy kế hoạch của bạn.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!in_array($row[0]['approval_status'],array('draft','revision_requested'),true)) jsonResponse(array('success'=>false,'message'=>'Chỉ được xóa hồ sơ nháp hoặc đang yêu cầu chỉnh sửa.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query("DELETE FROM marketing_promotions WHERE id={$id} LIMIT 1")) jsonResponse(array('success'=>false,'message'=>'Không thể xóa hồ sơ: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            jsonResponse(array('success'=>true,'message'=>'Đã xóa kế hoạch khuyến mãi khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if(!in_array($requestMethod,array('POST','PUT'),true)) jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        if(in_array($operation,array('submit','withdraw'),true)) {
            if($isAdmin) jsonResponse(array('success'=>false,'message'=>'Thao tác này dành cho Marketing.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $rows=$this->rows("SELECT id,name,approval_status,created_by FROM marketing_promotions WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if(!$rows||(int)$rows[0]['created_by']!==$actorId) jsonResponse(array('success'=>false,'message'=>'Hồ sơ không tồn tại hoặc không thuộc quyền của bạn.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $from=$rows[0]['approval_status'];
            if($operation==='submit') {
                if(!in_array($from,array('draft','revision_requested'),true)) jsonResponse(array('success'=>false,'message'=>'Hồ sơ hiện không thể gửi duyệt.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $actor=$this->db->real_escape_string($user['full_name']);
                $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                try {
                    if(!$this->db->query("UPDATE marketing_promotions SET approval_status='pending_approval',submitted_by='{$actor}',submitted_at=NOW(),review_note=NULL,updated_at=NOW() WHERE id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                    $this->logPromotionHistory($id,'submitted',$from,'pending_approval',$user,'Gửi kế hoạch đến Quản lý tổng phê duyệt.');
                    $this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
                } catch(Exception $e) {$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể gửi duyệt: '.$e->getMessage()),500);}
                jsonResponse(array('success'=>true,'message'=>'Đã gửi kế hoạch khuyến mãi đến Quản lý tổng.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            if($from!=='pending_approval') jsonResponse(array('success'=>false,'message'=>'Chỉ thu hồi được hồ sơ đang chờ duyệt.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            try {
                if(!$this->db->query("UPDATE marketing_promotions SET approval_status='draft',submitted_by=NULL,submitted_at=NULL,updated_at=NOW() WHERE id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                $this->logPromotionHistory($id,'withdrawn',$from,'draft',$user,'Marketing thu hồi kế hoạch.');
                $this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            } catch(Exception $e) {$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể thu hồi: '.$e->getMessage()),500);}
            jsonResponse(array('success'=>true,'message'=>'Đã thu hồi kế hoạch về bản nháp.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if($operation==='review') {
            if(!$isAdmin) jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được phê duyệt kế hoạch khuyến mãi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if (!$reviewOnly) {
                $permissions = new AdminController($this->db);
                $permissions->requireRbacPermission('vouchers','approve');
            }
            $decision=isset($input['decision'])?trim((string)$input['decision']):'';
            $note=isset($input['note'])&&is_string($input['note'])?trim($input['note']):'';
            if(!in_array($decision,array('approved','revision_requested'),true)) jsonResponse(array('success'=>false,'message'=>'Quyết định phê duyệt không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($decision==='revision_requested'&&$note==='') jsonResponse(array('success'=>false,'message'=>'Vui lòng ghi rõ nội dung Marketing cần chỉnh sửa.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!preg_match('/^[\x{0001}-\x{FFFF}]{0,1000}$/uD',$note)) jsonResponse(array('success'=>false,'message'=>'Ghi chú tối đa 1.000 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $rows=$this->rows("SELECT id,name,approval_status FROM marketing_promotions WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if(!$rows) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($rows[0]['approval_status']!=='pending_approval') jsonResponse(array('success'=>false,'message'=>'Hồ sơ không còn ở trạng thái chờ duyệt.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $actor=$this->db->real_escape_string($user['full_name']);$noteEsc=$this->db->real_escape_string($note);
            if(!$this->db->query('START TRANSACTION')) jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu giao dịch phê duyệt trong aurora_db: '.$this->db->error),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            try {
                $locked = $this->db->query("SELECT * FROM marketing_promotions WHERE id={$id} FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
                if (!$locked) throw new Exception($this->db->error);
                $current = $locked->fetch_assoc();
                if (!$current || $current['approval_status'] !== 'pending_approval' ||
                    (array_key_exists('expected_updated_at',$input) && $input['expected_updated_at'] !== $current['updated_at'])) {
                    $this->db->rollback(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                    jsonResponse(array('success'=>false,'message'=>'Hồ sơ đã thay đổi. Hãy tải lại trước khi quyết định.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $issues = $decision === 'approved' ? $this->promotionReviewIssues($current) : array();
                if ($issues) {
                    $this->db->rollback(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                    jsonResponse(array('success'=>false,'message'=>'Hồ sơ còn thiếu hoặc đã hết hạn. Hãy yêu cầu Marketing chỉnh sửa.','issues'=>$issues),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                if(!$this->db->query("UPDATE marketing_promotions SET approval_status='{$decision}',reviewed_by='{$actor}',reviewed_at=NOW(),review_note='{$noteEsc}',updated_at=NOW() WHERE id={$id} AND approval_status='pending_approval'")) throw new Exception('database:'.$this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                if($this->db->affected_rows!==1) {
                    $this->db->rollback(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                    jsonResponse(array('success'=>false,'message'=>'Hồ sơ vừa được xử lý ở một phiên khác. Vui lòng tải lại hàng đợi.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                }
                $this->logPromotionHistory($id,$decision==='approved'?'approved':'revision_requested','pending_approval',$decision,$user,$note);
                if ($decision === 'approved') {
                    $map=array('promotion_code'=>'code','name'=>'name','description'=>'short_description','details'=>'details','terms_text'=>'terms_text','category'=>'category','audience'=>'audience','badge_text'=>'badge_text','theme_color'=>'theme_color','image_url'=>'image_url','discount_type'=>'discount_type','benefit_type'=>'benefit_type','benefit_title'=>'benefit_title','benefit_description'=>'benefit_description','gift_product_id'=>'gift_product_id','gift_quantity'=>'gift_quantity','buy_quantity'=>'buy_quantity','get_quantity'=>'get_quantity','application_scope'=>'application_scope','redemption_instructions'=>'redemption_instructions','discount_value'=>'discount_value','min_order_amount'=>'min_order_amount','max_discount'=>'max_discount','usage_limit'=>'usage_limit','is_featured'=>'is_featured');
                    $intNullableCols=array('gift_product_id');
                    $voucher=array();foreach($map as $source=>$target)$voucher[$target]=isset($current[$source])?$current[$source]:null;
                    $voucher['starts_at']=$current['start_date'].' 00:00:00';$voucher['ends_at']=$current['end_date'].' 23:59:59';
                    $columns=array();$values=array();$updates=array();
                    foreach($voucher as $column=>$value){
                        $columns[]="`{$column}`";
                        if(in_array($column,$intNullableCols,true)&&($value===null||$value===''||(int)$value<=0)){
                            $values[]='NULL';
                        } else {
                            $values[]="'".$this->db->real_escape_string((string)$value)."'";
                        }
                        $updates[]="`{$column}`=VALUES(`{$column}`)";
                    }
                    $columns[]='status';$values[]="'active'";$updates[]="status='active'";
                    $columns[]='source_promotion_id';$values[]=(string)$id;$updates[]='source_promotion_id=VALUES(source_promotion_id)';
                    $pubSql="INSERT INTO vouchers (".implode(',',$columns).",created_at,updated_at) VALUES (".implode(',',$values).",NOW(),NOW()) ON DUPLICATE KEY UPDATE ".implode(',',$updates).",updated_at=NOW()";
                    if(!$this->db->query($pubSql)) throw new Exception('database:'.$this->db->error);
                    $voucherId=(int)$this->scalar("SELECT id FROM vouchers WHERE code='".$this->db->real_escape_string($current['promotion_code'])."' LIMIT 1");
                    if(!$this->db->query("UPDATE marketing_promotions SET publication_status='published',status='active',voucher_id={$voucherId},published_by='{$actor}',published_at=NOW(),updated_at=NOW() WHERE id={$id}")) throw new Exception('database:'.$this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                    if(!$this->db->query("INSERT INTO promotion_theater_deployments (promotion_id,voucher_id,theater_id,status,pos_button_color,created_at,updated_at)
                        SELECT {$id},{$voucherId},t.id,'pending','".$this->db->real_escape_string((string)$current['theme_color'])."',NOW(),NOW() FROM theaters t
                        ON DUPLICATE KEY UPDATE voucher_id=VALUES(voucher_id),updated_at=NOW()")) throw new Exception('database:'.$this->db->error);
                    $this->logPromotionHistory($id,'published','approved','published',$user,'Tự động phát hành chương trình lên Customer Website sau khi Quản lý tổng duyệt.');
                }
                if(!$this->db->commit()) throw new Exception('commit:'.$this->db->error); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            } catch(Exception $e) {
                $this->db->rollback(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                $detail=$e->getMessage();
                if(strpos($detail,'database:')===0) $detail=substr($detail,9);
                else if(strpos($detail,'commit:')===0) $detail=substr($detail,7);
                jsonResponse(array('success'=>false,'message'=>'Không thể lưu quyết định và lịch sử trong aurora_db: '.$detail),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            jsonResponse(array('success'=>true,'message'=>$decision==='approved'?'Đã phê duyệt và tự động phát hành chương trình lên trang Customer Website.':'Đã gửi yêu cầu chỉnh sửa cho Marketing.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if(in_array($operation,array('publish','pause'),true)) {
            if($isAdmin) jsonResponse(array('success'=>false,'message'=>'Việc phát hành thuộc bộ phận Marketing sau khi được duyệt.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $rows=$this->rows("SELECT * FROM marketing_promotions p WHERE p.id={$id} AND (p.created_by={$actorId} OR EXISTS(SELECT 1 FROM promotion_department_assignments pa WHERE pa.promotion_id=p.id AND pa.recipient_role='marketing_manager')) LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if(!$rows) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy chương trình của bạn.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $p=$rows[0];
            if($p['approval_status']!=='approved') jsonResponse(array('success'=>false,'message'=>'Chỉ được tạo chương trình sau khi Quản lý tổng phê duyệt kế hoạch.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($operation==='pause') {
                $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                try {
                    if(!empty($p['voucher_id'])&&!$this->db->query("UPDATE vouchers SET status='inactive',updated_at=NOW() WHERE id=".(int)$p['voucher_id'])) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `vouchers`
                    if(!$this->db->query("UPDATE marketing_promotions SET publication_status='paused',status='inactive',updated_at=NOW() WHERE id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                    if(!$this->db->query("UPDATE promotion_theater_deployments SET status='paused',pos_enabled=0,updated_at=NOW() WHERE promotion_id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `promotion_theater_deployments`
                    $this->logPromotionHistory($id,'paused','published','paused',$user,'Tạm dừng hiển thị trên Customer.');
                    $this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
                } catch(Exception $e) {$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể tạm dừng: '.$e->getMessage()),500);}
                jsonResponse(array('success'=>true,'message'=>'Đã tạm dừng chương trình trên trang Customer.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $map=array('promotion_code'=>'code','name'=>'name','description'=>'short_description','details'=>'details','terms_text'=>'terms_text','category'=>'category','audience'=>'audience','badge_text'=>'badge_text','theme_color'=>'theme_color','image_url'=>'image_url','discount_type'=>'discount_type','benefit_type'=>'benefit_type','benefit_title'=>'benefit_title','benefit_description'=>'benefit_description','gift_product_id'=>'gift_product_id','gift_quantity'=>'gift_quantity','buy_quantity'=>'buy_quantity','get_quantity'=>'get_quantity','application_scope'=>'application_scope','redemption_instructions'=>'redemption_instructions','discount_value'=>'discount_value','min_order_amount'=>'min_order_amount','max_discount'=>'max_discount','usage_limit'=>'usage_limit','is_featured'=>'is_featured');
            $intNullableCols=array('gift_product_id');
            $voucher=array();foreach($map as $source=>$target)$voucher[$target]=isset($p[$source])?$p[$source]:null;
            $voucher['starts_at']=$p['start_date'].' 00:00:00';$voucher['ends_at']=$p['end_date'].' 23:59:59';
            $columns=array();$values=array();$updates=array();
            foreach($voucher as $column=>$value){
                $columns[]="`{$column}`";
                if(in_array($column,$intNullableCols,true)&&($value===null||$value===''||(int)$value<=0)){
                    $values[]='NULL';
                } else {
                    $values[]="'".$this->db->real_escape_string((string)$value)."'";
                }
                $updates[]="`{$column}`=VALUES(`{$column}`)";
            }
            $columns[]='status';$values[]="'active'";$updates[]="status='active'";$columns[]='source_promotion_id';$values[]=(string)$id;$updates[]='source_promotion_id=VALUES(source_promotion_id)';
            $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            try {
                $sql="INSERT INTO vouchers (".implode(',',$columns).",created_at,updated_at) VALUES (".implode(',',$values).",NOW(),NOW()) ON DUPLICATE KEY UPDATE ".implode(',',$updates).",updated_at=NOW()";
                if(!$this->db->query($sql)) throw new Exception($this->db->error);
                $voucherId=(int)$this->scalar("SELECT id FROM vouchers WHERE code='".$this->db->real_escape_string($p['promotion_code'])."' LIMIT 1");
                $actor=$this->db->real_escape_string($user['full_name']);
                if(!$this->db->query("UPDATE marketing_promotions SET publication_status='published',status='active',voucher_id={$voucherId},published_by='{$actor}',published_at=NOW(),updated_at=NOW() WHERE id={$id}")) throw new Exception($this->db->error); // Cập nhật dữ liệu (UPDATE) trên bảng `marketing_promotions`
                if(!$this->db->query("INSERT INTO promotion_theater_deployments (promotion_id,voucher_id,theater_id,status,pos_button_color,created_at,updated_at)
                    SELECT {$id},{$voucherId},t.id,'pending','".$this->db->real_escape_string($p['theme_color'])."',NOW(),NOW() FROM theaters t
                    ON DUPLICATE KEY UPDATE voucher_id=VALUES(voucher_id),updated_at=NOW()")) throw new Exception($this->db->error);
                $this->logPromotionHistory($id,'published',$p['publication_status'],'published',$user,'Phát hành chương trình lên Customer Website.');
                $this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            } catch(Exception $e) {$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể phát hành: '.$e->getMessage()),500);}
            jsonResponse(array('success'=>true,'message'=>'Đã tạo chương trình và hiển thị trên trang Customer.','data'=>array('voucher_id'=>$voucherId))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if($operation!=='save') jsonResponse(array('success'=>false,'message'=>'Thao tác khuyến mãi không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($isAdmin) jsonResponse(array('success'=>false,'message'=>'Quản lý tổng chỉ xem và phê duyệt; Marketing là đơn vị lập kế hoạch.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $existing=null;
        if($id>0){$found=$this->rows("SELECT * FROM marketing_promotions WHERE id={$id} AND created_by={$actorId} LIMIT 1");if(!$found)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ của bạn.'),404);$existing=$found[0];if(!in_array($existing['approval_status'],array('draft','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Chỉ hồ sơ nháp hoặc bị yêu cầu sửa mới được cập nhật.'),409);}
        $name=isset($input['name'])?trim((string)$input['name']):'';$code=isset($input['promotion_code'])?strtoupper(trim((string)$input['promotion_code'])):'';
        $description=isset($input['description'])?trim((string)$input['description']):'';$details=isset($input['details'])?trim((string)$input['details']):'';$terms=isset($input['terms_text'])?trim((string)$input['terms_text']):'';
        $benefitType=isset($input['benefit_type'])?trim((string)$input['benefit_type']):(isset($input['discount_type'])?trim((string)$input['discount_type']):'percent');
        $allowedBenefitTypes=array('percent','amount','gift_product','buy_x_get_y','free_ticket','membership_bonus','other');
        if(!in_array($benefitType,$allowedBenefitTypes,true))jsonResponse(array('success'=>false,'message'=>'Loại quyền lợi chương trình không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $discountType=$benefitType;$discountValue=isset($input['discount_value'])?max(0,(float)$input['discount_value']):0;
        $benefitTitle=isset($input['benefit_title'])?trim((string)$input['benefit_title']):'';$benefitDescription=isset($input['benefit_description'])?trim((string)$input['benefit_description']):'';
        $giftProductId=isset($input['gift_product_id'])?(int)$input['gift_product_id']:0;$giftQuantity=isset($input['gift_quantity'])?max(0,(int)$input['gift_quantity']):0;$buyQuantity=isset($input['buy_quantity'])?max(0,(int)$input['buy_quantity']):0;$getQuantity=isset($input['get_quantity'])?max(0,(int)$input['get_quantity']):0;
        $applicationScope=isset($input['application_scope'])?trim((string)$input['application_scope']):'order';if(!in_array($applicationScope,array('order','ticket','combo','product','membership'),true))$applicationScope='order';
        $redemptionInstructions=isset($input['redemption_instructions'])?trim((string)$input['redemption_instructions']):'';
        $start=isset($input['start_date'])?trim((string)$input['start_date']):'';$end=isset($input['end_date'])?trim((string)$input['end_date']):'';
        if($name===''||strlen($name)>150)jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập tên chương trình hợp lệ (tối đa 150 ký tự).'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($code==='' )$code='CTKM-'.date('Ym').'-'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,5));
        if(!preg_match('/^[A-Z0-9_-]{3,40}$/',$code))jsonResponse(array('success'=>false,'message'=>'Mã CTKM chỉ gồm chữ in hoa, số, gạch ngang hoặc gạch dưới.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(in_array($benefitType,array('percent','amount'),true)&&($discountValue<=0||($benefitType==='percent'&&$discountValue>100)))jsonResponse(array('success'=>false,'message'=>'Giá trị giảm giá không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($benefitTitle===''||strlen($benefitTitle)>150)jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập tên quyền lợi rõ ràng (tối đa 150 ký tự).'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(in_array($benefitType,array('gift_product','buy_x_get_y'),true)){
            if($giftProductId<1||(int)$this->scalar("SELECT COUNT(*) FROM products WHERE id={$giftProductId} AND status='active'")!==1)jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn sản phẩm hoặc combo quà tặng đang hoạt động.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if($giftQuantity<1)$giftQuantity=1;if($benefitType==='buy_x_get_y'&&($buyQuantity<1||$getQuantity<1))jsonResponse(array('success'=>false,'message'=>'Chương trình mua X tặng Y cần số lượng mua và số lượng tặng lớn hơn 0.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }else{$giftProductId=0;$giftQuantity=0;$buyQuantity=0;$getQuantity=0;}
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$end)||$end<$start)jsonResponse(array('success'=>false,'message'=>'Thời gian áp dụng không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($description===''||$terms==='')jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập mô tả và điều kiện áp dụng.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $allowedCategories=array('ticket','combo','member','event');$category=isset($input['category'])&&in_array($input['category'],$allowedCategories,true)?$input['category']:'ticket';
        $allowedAudiences=array('all','member','silver','gold','platinum');$audience=isset($input['audience'])&&in_array($input['audience'],$allowedAudiences,true)?$input['audience']:'all';
        $fields=array('promotion_code'=>$code,'name'=>$name,'description'=>$description,'details'=>$details,'terms_text'=>$terms,'category'=>$category,'audience'=>$audience,'badge_text'=>isset($input['badge_text'])?trim((string)$input['badge_text']):'','theme_color'=>isset($input['theme_color'])?trim((string)$input['theme_color']):'#D99A1B','image_url'=>isset($input['image_url'])?trim((string)$input['image_url']):'','discount_type'=>$discountType,'benefit_type'=>$benefitType,'benefit_title'=>$benefitTitle,'benefit_description'=>$benefitDescription,'gift_product_id'=>$giftProductId>0?$giftProductId:null,'gift_quantity'=>$giftQuantity,'buy_quantity'=>$buyQuantity,'get_quantity'=>$getQuantity,'application_scope'=>$applicationScope,'redemption_instructions'=>$redemptionInstructions,'discount_value'=>$discountValue,'min_order_amount'=>isset($input['min_order_amount'])?max(0,(float)$input['min_order_amount']):0,'max_discount'=>in_array($benefitType,array('percent','amount'),true)&&isset($input['max_discount'])?max(0,(float)$input['max_discount']):0,'start_date'=>$start,'end_date'=>$end,'usage_limit'=>isset($input['usage_limit'])?max(0,(int)$input['usage_limit']):0,'is_featured'=>!empty($input['is_featured'])?1:0);
        $sets=array();foreach($fields as $key=>$value)$sets[]="`{$key}`='".$this->db->real_escape_string((string)$value)."'";
        $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        try {
            if($id>0){if(!$this->db->query("UPDATE marketing_promotions SET ".implode(',',$sets).",approval_status='draft',review_note=NULL,updated_at=NOW() WHERE id={$id}"))throw new Exception($this->db->error);$savedId=$id;$this->logPromotionHistory($id,'updated',$existing['approval_status'],'draft',$user,'Marketing cập nhật kế hoạch.');}
            else {if(!$this->db->query("INSERT INTO marketing_promotions SET ".implode(',',$sets).",approval_status='draft',publication_status='draft',status='inactive',created_by={$actorId},created_at=NOW(),updated_at=NOW()"))throw new Exception($this->db->error);$savedId=(int)$this->db->insert_id;$this->logPromotionHistory($savedId,'created',null,'draft',$user,'Tạo bản nháp kế hoạch khuyến mãi.');}
            if(!empty($fields['image_url'])){$imageEsc=$this->db->real_escape_string($fields['image_url']);$this->db->query("UPDATE promotion_media_assets SET promotion_id={$savedId} WHERE public_url='{$imageEsc}' AND uploaded_by={$actorId}");}
            $this->db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        } catch(Exception $e){$this->db->rollback();$message=(int)$this->db->errno===1062?'Mã CTKM đã tồn tại.':$e->getMessage();jsonResponse(array('success'=>false,'message'=>'Không thể lưu kế hoạch: '.$message),422);}
        jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật bản nháp trong aurora_db.':'Đã tạo bản nháp kế hoạch khuyến mãi.','data'=>array('id'=>$savedId)),$id>0?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function websiteContents()
    {
        global $requestMethod;
        $user=requireAdmin();
        $actorId=(int)$user['id'];
        $placements=$this->contentPlacements();
        if($requestMethod==='GET'){
            $where=array('1=1');
            if(!empty($_GET['placement'])){
                $placement=trim((string)$_GET['placement']);
                if(!isset($placements[$placement]))jsonResponse(array('success'=>false,'message'=>'Vị trí nội dung không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
                $where[]="placement_key='".$this->db->real_escape_string($placement)."'";
            }
            if(!empty($_GET['q'])){$q=$this->db->real_escape_string(trim((string)$_GET['q']));$where[]="(title LIKE '%{$q}%' OR summary LIKE '%{$q}%' OR body_text LIKE '%{$q}%')";}
            $rows=$this->rows("SELECT * FROM marketing_contents WHERE ".implode(' AND ',$where)." ORDER BY FIELD(placement_key,'home_hero','home_announcement','home_offer','home_ad_top','home_featured','home_ad_middle','home_ad_bottom'),sort_order,id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_contents`
            $summaryRows=$this->rows("SELECT placement_key,status,is_visible,starts_at,ends_at FROM marketing_contents"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_contents`
            $summary=array('total'=>0,'published'=>0,'scheduled'=>0,'draft'=>0,'visible_now'=>0);
            $cmsCounts=array();$liveCounts=array();
            $now=time();
            foreach($summaryRows as $row){
                $key=$row['placement_key'];$summary['total']++;$cmsCounts[$key]=isset($cmsCounts[$key])?$cmsCounts[$key]+1:1;
                if(isset($summary[$row['status']]))$summary[$row['status']]++;
                if($row['status']==='published'&&(int)$row['is_visible']===1&&(empty($row['starts_at'])||strtotime($row['starts_at'])<=$now)&&(empty($row['ends_at'])||strtotime($row['ends_at'])>=$now)){$summary['visible_now']++;$liveCounts[$key]=isset($liveCounts[$key])?$liveCounts[$key]+1:1;}
            }
            $fallbacks=array(
                'home_hero'=>array('count'=>min(4,(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='now_showing'")),'label'=>'phim từ danh mục'),
                'home_offer'=>array('count'=>min(1,(int)$this->scalar("SELECT COUNT(*) FROM vouchers WHERE status='active' AND (starts_at IS NULL OR starts_at<=NOW()) AND (ends_at IS NULL OR ends_at>=NOW())")),'label'=>'ưu đãi từ hệ thống'),
                'home_featured'=>array('count'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='now_showing'"),'label'=>'phim đang chiếu')
            );
            foreach($placements as $key=>$definition){
                $placements[$key]['cms_count']=isset($cmsCounts[$key])?(int)$cmsCounts[$key]:0;
                $placements[$key]['live_count']=isset($liveCounts[$key])?(int)$liveCounts[$key]:0;
                $placements[$key]['fallback_count']=isset($fallbacks[$key])?(int)$fallbacks[$key]['count']:0;
                $placements[$key]['fallback_label']=isset($fallbacks[$key])?$fallbacks[$key]['label']:'';
                $placements[$key]['display_source']=$placements[$key]['live_count']>0?'cms':($placements[$key]['fallback_count']>0?'aurora_db':'empty');
            }
            $systemComponents=array(
                array('key'=>'site_header','label'=>'Đầu trang & điều hướng','description'=>'Logo, chọn rạp, tài khoản và menu Customer','source'=>'Cấu hình hệ thống'),
                array('key'=>'member_rewards','label'=>'Aurora Rewards','description'=>'Hạng thành viên và điểm thưởng theo tài khoản','source'=>'aurora_db.users'),
                array('key'=>'quick_booking','label'=>'Tìm suất chiếu nhanh','description'=>'Rạp, phim, ngày chiếu và suất chiếu khả dụng','source'=>'aurora_db.showtimes'),
                array('key'=>'customer_benefits','label'=>'Tiện ích & cam kết','description'=>'Thông tin dịch vụ cố định của Aurora Cinema','source'=>'Cấu hình hệ thống')
            );
            jsonResponse(array('success'=>true,'data'=>$rows,'meta'=>array('summary'=>$summary,'placements'=>array_values($placements),'system_components'=>$systemComponents))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $input=requestJson();
        $operation=isset($_GET['operation'])?trim((string)$_GET['operation']):'';
        if($requestMethod==='PUT'&&$operation==='reorder'){
            $placement=isset($input['placement_key'])?trim((string)$input['placement_key']):'';
            $rawIds=isset($input['ids'])&&is_array($input['ids'])?$input['ids']:array();
            $ids=array_values(array_unique(array_filter(array_map('intval',$rawIds))));
            if(!isset($placements[$placement])||!$ids||count($ids)!==count($rawIds))jsonResponse(array('success'=>false,'message'=>'Danh sách sắp xếp không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $placementEsc=$this->db->real_escape_string($placement);
            $validCount=(int)$this->scalar("SELECT COUNT(*) FROM marketing_contents WHERE placement_key='{$placementEsc}' AND id IN (".implode(',',$ids).")");
            if($validCount!==count($ids))jsonResponse(array('success'=>false,'message'=>'Không thể sắp xếp nội dung thuộc vùng khác.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query('START TRANSACTION'))jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu cập nhật thứ tự.'),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            foreach($ids as $index=>$id){if(!$this->db->query("UPDATE marketing_contents SET sort_order=".($index+1).",updated_at=NOW() WHERE id={$id} AND placement_key='{$placementEsc}'")){$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể lưu thứ tự nội dung: '.$this->db->error),500);}}
            if(!$this->db->commit()){$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể hoàn tất cập nhật thứ tự.'),500);}
            jsonResponse(array('success'=>true,'message'=>'Đã lưu thứ tự hiển thị vào aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        if($requestMethod==='DELETE'){
            if($id<1)jsonResponse(array('success'=>false,'message'=>'Nội dung không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $existing=$this->rows("SELECT * FROM marketing_contents WHERE id={$id} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_contents`
            if(!$existing)jsonResponse(array('success'=>false,'message'=>'Nội dung không tồn tại.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            if(!$this->db->query('START TRANSACTION'))jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu thao tác xóa.'),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            if(!$this->logContentHistory($id,'deleted',$existing[0],$user)||!$this->db->query("DELETE FROM marketing_contents WHERE id={$id} LIMIT 1")){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể xóa nội dung: '.$error),500);}
            if(!$this->compactContentOrder($existing[0]['placement_key'])){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật lại thứ tự sau khi xóa: '.$error),500);}
            if(!$this->db->commit()){$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể hoàn tất thao tác xóa.'),500);}
            jsonResponse(array('success'=>true,'message'=>'Đã xóa nội dung khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($requestMethod!=='POST'&&$requestMethod!=='PUT')jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $title=isset($input['title'])?trim((string)$input['title']):'';
        $placement=isset($input['placement_key'])?trim((string)$input['placement_key']):'home_hero';
        $status=isset($input['status'])?trim((string)$input['status']):'draft';
        $allowedStatuses=array('draft','scheduled','published','archived');
        if($title===''||$this->contentLength($title)>200||!isset($placements[$placement])||!in_array($status,$allowedStatuses,true))jsonResponse(array('success'=>false,'message'=>'Tiêu đề, vị trí hoặc trạng thái không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $startsAt=$this->contentDate(isset($input['starts_at'])?$input['starts_at']:'','Thời gian bắt đầu');
        $endsAt=$this->contentDate(isset($input['ends_at'])?$input['ends_at']:'','Thời gian kết thúc');
        if($startsAt!==null&&$endsAt!==null&&strtotime($endsAt)<=strtotime($startsAt))jsonResponse(array('success'=>false,'message'=>'Thời gian kết thúc phải sau thời gian bắt đầu.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($status==='scheduled'&&$startsAt===null)jsonResponse(array('success'=>false,'message'=>'Nội dung lên lịch cần có thời gian bắt đầu.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $mediaUrl=isset($input['media_url'])?trim((string)$input['media_url']):'';
        $buttonUrl=isset($input['button_url'])?trim((string)$input['button_url']):'';
        if($mediaUrl!==''&&(!filter_var($mediaUrl,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($mediaUrl,PHP_URL_SCHEME)),array('http','https'),true)))jsonResponse(array('success'=>false,'message'=>'URL hình ảnh phải dùng http hoặc https hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($buttonUrl!==''&&!preg_match('#^/(?!/)#',$buttonUrl)&&!filter_var($buttonUrl,FILTER_VALIDATE_URL))jsonResponse(array('success'=>false,'message'=>'Liên kết nút phải là đường dẫn nội bộ bắt đầu bằng / hoặc URL http(s) hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($buttonUrl!==''&&filter_var($buttonUrl,FILTER_VALIDATE_URL)&&!in_array(strtolower(parse_url($buttonUrl,PHP_URL_SCHEME)),array('http','https'),true))jsonResponse(array('success'=>false,'message'=>'Liên kết nút chỉ hỗ trợ http hoặc https.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $contentType=$placement==='home_featured'?'featured_movie':($placement==='home_announcement'?'news':'banner');
        $fields=array(
            'title'=>$title,'content_type'=>$contentType,
            'placement_key'=>$placement,'placement'=>$this->contentPlacementLabel($placement),'eyebrow'=>isset($input['eyebrow'])?trim((string)$input['eyebrow']):'',
            'summary'=>isset($input['summary'])?trim((string)$input['summary']):'','body_text'=>isset($input['body_text'])?trim((string)$input['body_text']):'',
            'media_url'=>$mediaUrl,'alt_text'=>isset($input['alt_text'])?trim((string)$input['alt_text']):'',
            'button_label'=>isset($input['button_label'])?trim((string)$input['button_label']):'','button_url'=>$buttonUrl,
            'status'=>$status,'is_visible'=>!empty($input['is_visible'])?1:0,'starts_at'=>$startsAt,'ends_at'=>$endsAt,'publish_at'=>$startsAt
        );
        if($this->contentLength($fields['eyebrow'])>140||$this->contentLength($fields['button_label'])>80||$this->contentLength($fields['media_url'])>500||$this->contentLength($fields['button_url'])>500||$this->contentLength($fields['alt_text'])>255)jsonResponse(array('success'=>false,'message'=>'Một số trường vượt quá độ dài cho phép.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $existing=array();
        if($id>0){$existing=$this->rows("SELECT * FROM marketing_contents WHERE id={$id} LIMIT 1");if(!$existing)jsonResponse(array('success'=>false,'message'=>'Nội dung không tồn tại.'),404);}
        $placementEsc=$this->db->real_escape_string($placement);
        $limitWhere=$id>0?" AND id<>{$id}":'';
        if((int)$this->scalar("SELECT COUNT(*) FROM marketing_contents WHERE placement_key='{$placementEsc}'{$limitWhere}")>=(int)$placements[$placement]['max'])jsonResponse(array('success'=>false,'message'=>'Vùng “'.$placements[$placement]['label'].'” đã đạt tối đa '.$placements[$placement]['max'].' nội dung.'),409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $sets=array();foreach($fields as $key=>$value){$sets[]="`{$key}`=".($value===null?'NULL':"'".$this->db->real_escape_string((string)$value)."'");}
        if($status==='published'){$sets[]='published_at=COALESCE(published_at,NOW())';$sets[]="published_by='".$this->db->real_escape_string($user['full_name'])."'";}else{$sets[]='published_at=NULL';$sets[]='published_by=NULL';}
        if(!$this->db->query('START TRANSACTION'))jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu lưu nội dung.'),500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        if($id>0){
            $oldPlacement=$existing[0]['placement_key'];
            if($oldPlacement!==$placement){$next=(int)$this->scalar("SELECT COALESCE(MAX(sort_order),0)+1 FROM marketing_contents WHERE placement_key='{$placementEsc}'");$sets[]='sort_order='.$next;}
            if(!$this->db->query("UPDATE marketing_contents SET ".implode(',',$sets).",updated_at=NOW() WHERE id={$id}")){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật nội dung: '.$error),500);}
            if($oldPlacement!==$placement&&!$this->compactContentOrder($oldPlacement)){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật thứ tự vùng cũ: '.$error),500);}
            $savedId=$id;$action='updated';
        }else{
            $next=(int)$this->scalar("SELECT COALESCE(MAX(sort_order),0)+1 FROM marketing_contents WHERE placement_key='{$placementEsc}'");
            if(!$this->db->query("INSERT INTO marketing_contents SET ".implode(',',$sets).",sort_order={$next},created_by={$actorId},created_at=NOW(),updated_at=NOW()")){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể tạo nội dung: '.$error),500);}
            $savedId=(int)$this->db->insert_id;$action='created';
        }
        $saved=$this->rows("SELECT * FROM marketing_contents WHERE id={$savedId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_contents`
        if(!$this->logContentHistory($savedId,$action,$saved[0],$user)){$error=$this->db->error;$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể ghi lịch sử nội dung: '.$error),500);}
        if(!empty($fields['media_url'])){$url=$this->db->real_escape_string($fields['media_url']);$this->db->query("UPDATE marketing_content_assets SET content_id={$savedId} WHERE public_url='{$url}' AND uploaded_by={$actorId}");}
        if(!$this->db->commit()){$this->db->rollback();jsonResponse(array('success'=>false,'message'=>'Không thể hoàn tất lưu nội dung.'),500);}
        jsonResponse(array('success'=>true,'message'=>$id>0?'Đã cập nhật nội dung Customer Website.':'Đã tạo nội dung Customer Website.','data'=>$saved[0]),$id>0?200:201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function contentMedia()
    {
        global $requestMethod;
        if($requestMethod!=='POST')jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $user=requireAdmin();
        if(empty($_FILES['media'])||!is_uploaded_file($_FILES['media']['tmp_name']))jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn file ảnh.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $file=$_FILES['media'];
        if((int)$file['error']!==UPLOAD_ERR_OK|| (int)$file['size']>10*1024*1024)jsonResponse(array('success'=>false,'message'=>'Ảnh tải lên không hợp lệ hoặc vượt quá 10 MB.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $info=@getimagesize($file['tmp_name']);$types=array(IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png',IMAGETYPE_GIF=>'gif');if(defined('IMAGETYPE_WEBP'))$types[IMAGETYPE_WEBP]='webp';
        if(!$info||!isset($types[$info[2]]))jsonResponse(array('success'=>false,'message'=>'Chỉ hỗ trợ ảnh JPG, PNG, GIF hoặc WebP.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if((int)$info[0]<600||(int)$info[1]<250)jsonResponse(array('success'=>false,'message'=>'Ảnh cần có kích thước tối thiểu 600 × 250 px.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $directory=dirname(dirname(dirname(dirname(__FILE__)))).DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'website-content';
        if(!is_dir($directory)&&!@mkdir($directory,0775,true))jsonResponse(array('success'=>false,'message'=>'Không thể tạo thư mục lưu ảnh CMS.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $name='cms-'.date('Ymd-His').'-'.substr(sha1(uniqid((string)mt_rand(),true)),0,10).'.'.$types[$info[2]];
        if(!move_uploaded_file($file['tmp_name'],$directory.DIRECTORY_SEPARATOR.$name))jsonResponse(array('success'=>false,'message'=>'Không thể lưu ảnh tải lên.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $scheme=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'https':'http';$host=isset($_SERVER['HTTP_HOST'])?$_SERVER['HTTP_HOST']:'localhost';$script=isset($_SERVER['SCRIPT_NAME'])?str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])):'';
        $url=$scheme.'://'.$host.rtrim($script,'/').'/uploads/website-content/'.$name;$mime=isset($info['mime'])?$info['mime']:'image/'.$types[$info[2]];
        $original=$this->db->real_escape_string(basename($file['name']));$mimeEsc=$this->db->real_escape_string($mime);$urlEsc=$this->db->real_escape_string($url);$actorId=(int)$user['id'];
        $this->db->query("INSERT INTO marketing_content_assets(file_name,original_name,mime_type,file_size,public_url,uploaded_by,created_at) VALUES ('{$name}','{$original}','{$mimeEsc}',".(int)$file['size'].",'{$urlEsc}',{$actorId},NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `marketing_content_assets`
        jsonResponse(array('success'=>true,'message'=>'Đã tải ảnh lên thư viện aurora_db.','data'=>array('url'=>$url,'width'=>(int)$info[0],'height'=>(int)$info[1])),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function contentPlacements(){return array(
        'home_hero'=>array('key'=>'home_hero','label'=>'Hero trang chủ','description'=>'Banner lớn đầu trang Customer','max'=>5),
        'home_announcement'=>array('key'=>'home_announcement','label'=>'Thông báo trang chủ','description'=>'Thông điệp ngắn dưới khu vực nổi bật','max'=>3),
        'home_offer'=>array('key'=>'home_offer','label'=>'Thẻ ưu đãi','description'=>'Ưu đãi nổi bật cạnh Hero','max'=>1),
        'home_featured'=>array('key'=>'home_featured','label'=>'Khối phim nổi bật','description'=>'Tiêu đề và mô tả cho danh mục phim','max'=>1),
        'home_ad_top'=>array('key'=>'home_ad_top','label'=>'Quảng cáo đầu trang','description'=>'Banner quảng cáo dưới khu vực Hero','max'=>8),
        'home_ad_middle'=>array('key'=>'home_ad_middle','label'=>'Quảng cáo giữa trang','description'=>'Banner quảng cáo giữa đặt vé nhanh và danh mục phim','max'=>8),
        'home_ad_bottom'=>array('key'=>'home_ad_bottom','label'=>'Quảng cáo cuối trang','description'=>'Banner quảng cáo trước khu vực tiện ích','max'=>8)
    );}
    private function contentLength($value){return function_exists('mb_strlen')?mb_strlen((string)$value,'UTF-8'):strlen((string)$value);}
    private function contentDate($value,$label='Thời gian'){$value=trim((string)$value);if($value==='')return null;$normalized=str_replace('T',' ',$value);if(!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/',$normalized,$parts)||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])||(int)$parts[4]>23||(int)$parts[5]>59||(isset($parts[6])&&(int)$parts[6]>59))jsonResponse(array('success'=>false,'message'=>$label.' không hợp lệ.'),422);return sprintf('%04d-%02d-%02d %02d:%02d:%02d',(int)$parts[1],(int)$parts[2],(int)$parts[3],(int)$parts[4],(int)$parts[5],isset($parts[6])?(int)$parts[6]:0);}
    private function contentPlacementLabel($key){$labels=array('home_hero'=>'Hero trang chủ','home_announcement'=>'Thông báo trang chủ','home_offer'=>'Thẻ ưu đãi','home_featured'=>'Khối phim nổi bật','home_ad_top'=>'Quảng cáo đầu trang','home_ad_middle'=>'Quảng cáo giữa trang','home_ad_bottom'=>'Quảng cáo cuối trang');return isset($labels[$key])?$labels[$key]:$key;}
    private function compactContentOrder($placement){$placementEsc=$this->db->real_escape_string((string)$placement);$rows=$this->rows("SELECT id FROM marketing_contents WHERE placement_key='{$placementEsc}' ORDER BY sort_order,id");foreach($rows as $index=>$row){$id=(int)$row['id'];if(!$this->db->query("UPDATE marketing_contents SET sort_order=".($index+1)." WHERE id={$id}"))return false;}return true;}
    private function logContentHistory($id,$action,$snapshot,$user){$json=$this->db->real_escape_string(json_encode($snapshot));$name=$this->db->real_escape_string(isset($user['full_name'])?$user['full_name']:$user['username']);return(bool)$this->db->query("INSERT INTO marketing_content_history(content_id,action_name,snapshot_json,actor_id,actor_name,created_at) VALUES (".(int)$id.",'".$this->db->real_escape_string($action)."','{$json}',".(int)$user['id'].",'{$name}',NOW())");}

    private function listResource($definition)
    {
        $where = array('1=1');
        if (!empty($_GET['status'])) {
            $status = $this->db->real_escape_string(trim((string)$_GET['status']));
            $where[] = "status='{$status}'";
        }
        if (!empty($_GET['q'])) {
            $q = $this->db->real_escape_string(trim((string)$_GET['q']));
            $where[] = "(" . $definition['required'] . " LIKE '%{$q}%')";
        }
        $rows = $this->rows('SELECT * FROM ' . $definition['table'] . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC'); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        jsonResponse(array('success'=>true,'data'=>$rows)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function saveResource($definition)
    {
        $input = requestJson();
        $role = !empty($_SESSION['tms_user']['role']) ? AdminController::normalizeRole($_SESSION['tms_user']['role']) : '';
        if ($role === 'marketing_manager' && isset($input['approval_status']) && !in_array($input['approval_status'], array('draft','pending'), true)) {
            jsonResponse(array('success'=>false,'message'=>'Marketing chỉ được lưu nháp hoặc gửi chờ duyệt; quyết định phê duyệt thuộc Quản lý tổng.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $required = isset($input[$definition['required']]) ? trim((string)$input[$definition['required']]) : '';
        if ($required === '') jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập đầy đủ tên hoặc tiêu đề.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $values = array();
        foreach ($definition['fields'] as $field) {
            $value = isset($input[$field]) ? trim((string)$input[$field]) : '';
            if ($definition['code'] === $field && $value === '') $value = 'MKT-' . strtoupper(substr(sha1(uniqid((string)mt_rand(), true)), 0, 8));
            $values[$field] = $value;
        }
        $actorId = !empty($_SESSION['tms_user']['id']) ? (int)$_SESSION['tms_user']['id'] : 0;
        if ($id > 0) {
            $sets = array();
            foreach ($values as $field => $value) $sets[] = "`{$field}`='" . $this->db->real_escape_string($value) . "'";
            $sql = 'UPDATE ' . $definition['table'] . ' SET ' . implode(',', $sets) . ', updated_at=NOW() WHERE id=' . $id;
            if (!$this->db->query($sql)) jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật dữ liệu Marketing: '.$this->db->error), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            jsonResponse(array('success'=>true,'message'=>'Đã cập nhật dữ liệu Marketing trong aurora_db.','data'=>array('id'=>$id))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $columns = array(); $escaped = array();
        foreach ($values as $field => $value) { $columns[] = "`{$field}`"; $escaped[] = "'" . $this->db->real_escape_string($value) . "'"; }
        $ownerColumn = $definition['table'] === 'marketing_campaigns' ? 'owner_id' : 'created_by';
        $columns[] = $ownerColumn; $escaped[] = (string)$actorId;
        $sql = 'INSERT INTO ' . $definition['table'] . ' (' . implode(',', $columns) . ',created_at) VALUES (' . implode(',', $escaped) . ',NOW())';
        if (!$this->db->query($sql)) jsonResponse(array('success'=>false,'message'=>'Không thể tạo dữ liệu Marketing: '.$this->db->error), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        jsonResponse(array('success'=>true,'message'=>'Đã tạo dữ liệu Marketing trong aurora_db.','data'=>array('id'=>(int)$this->db->insert_id)), 201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function deleteResource($definition)
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) jsonResponse(array('success'=>false,'message'=>'Mã dữ liệu không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!$this->db->query('DELETE FROM ' . $definition['table'] . ' WHERE id=' . $id . ' LIMIT 1')) jsonResponse(array('success'=>false,'message'=>'Không thể xóa dữ liệu Marketing: '.$this->db->error), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        jsonResponse(array('success'=>true,'message'=>'Đã xóa dữ liệu Marketing khỏi aurora_db.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function movieCatalog()
    {
        global $requestMethod;
        $user=requireAdmin();
        if ($requestMethod !== 'GET') {
            $operation=isset($_GET['operation'])?trim((string)$_GET['operation']):'';
            if(($requestMethod==='POST'||$requestMethod==='PUT')&&$operation==='publish-approved')return $this->publishApprovedMovie();
            if($requestMethod==='PUT'&&$operation==='update')return $this->updateCatalogMovie();
            jsonResponse(array('success'=>false,'message'=>'Marketing được chỉnh sửa phim đã có; phim mới chỉ được thêm thông qua kế hoạch đã được Quản lý tổng duyệt.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if(!$this->db->query("UPDATE movies SET status=CASE WHEN release_date>CURDATE() THEN 'coming_soon' ELSE 'now_showing' END WHERE UPPER(status) IN ('COMING_SOON','NOW_SHOWING') AND release_date IS NOT NULL AND status<>CASE WHEN release_date>CURDATE() THEN 'coming_soon' ELSE 'now_showing' END"))jsonResponse(array('success'=>false,'message'=>'Không thể tự đồng bộ trạng thái phim theo ngày khởi chiếu trong aurora_db: '.$this->db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $where = "m.status<>'draft'";
        if (!empty($_GET['q'])) {
            $q = $this->db->real_escape_string(trim((string)$_GET['q']));
            $where .= " AND (m.title LIKE '%{$q}%' OR m.original_title LIKE '%{$q}%' OR m.movie_code LIKE '%{$q}%')";
        }
        if(!empty($_GET['status'])&&in_array($_GET['status'],array('coming_soon','now_showing','special_showing','ended','archived'),true))$where.=" AND m.status='".$this->db->real_escape_string($_GET['status'])."'";
        $ownerId=(int)$user['id'];
        // Marketing sees the same shared catalog as Quản lý tổng, but an edit
        // grant is scoped to movies that originated from this account's own
        // approved planning workflow.  The flag is calculated by the API so
        // hiding a button in the browser is never the security boundary.
        $data = $this->rows("SELECT m.id,m.movie_code,m.title,m.original_title,m.genre,m.duration_minutes,m.age_rating,m.director,m.cast,m.writer,m.producer,m.production_country,m.production_year,m.description,m.plot_details,m.original_language,m.localization_versions,m.format,m.release_date,m.expected_end_date,m.distributor,m.poster_url,m.banner_url,m.trailer_url,m.status,m.updated_at,
            CASE WHEN m.marketing_owner_id={$ownerId} OR EXISTS(SELECT 1 FROM movie_plans own_plan WHERE own_plan.movie_id=m.id AND own_plan.marketing_owner_id={$ownerId} AND own_plan.approval_status='approved') THEN 1 ELSE 0 END AS can_edit
            FROM movies m WHERE {$where} ORDER BY CASE m.status WHEN 'now_showing' THEN 0 WHEN 'special_showing' THEN 1 WHEN 'coming_soon' THEN 2 ELSE 3 END,m.release_date DESC,m.id DESC");
        // Return approved history as well as publishable drafts. Otherwise the
        // picker incorrectly reports an empty approval history after a movie
        // has already been published. Keep only the latest approved plan for
        // each movie and expose the real publish permission separately.
        $candidates=$this->rows("SELECT mp.id AS plan_id,mp.plan_code,mp.plan_name,mp.approved_at,mp.target_revenue,mp.target_tickets,mp.planned_theater_ids,m.id AS movie_id,m.movie_code,m.title,m.original_title,m.genre,m.duration_minutes,m.age_rating,m.format,m.release_date,m.poster_url,m.status AS movie_status,CASE WHEN m.status='draft' THEN 1 ELSE 0 END AS can_publish FROM movie_plans mp INNER JOIN movies m ON m.id=mp.movie_id WHERE mp.marketing_owner_id={$ownerId} AND mp.approval_status='approved' AND NOT EXISTS(SELECT 1 FROM movie_plans newer WHERE newer.movie_id=mp.movie_id AND newer.marketing_owner_id={$ownerId} AND newer.approval_status='approved' AND newer.id>mp.id) ORDER BY CASE WHEN m.status='draft' THEN 0 ELSE 1 END,mp.approved_at DESC,mp.id DESC");
        $eligibleCount=0;foreach($candidates as $candidate)if((int)$candidate['can_publish']===1)$eligibleCount++;
        jsonResponse(array('success'=>true,'data'=>$data,'meta'=>array('summary'=>array(
            'total'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status<>'draft'"),
            'now_showing'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='now_showing'"),
            'coming_soon'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='coming_soon'"),
            'special_showing'=>(int)$this->scalar("SELECT COUNT(*) FROM movies WHERE status='special_showing'"),
            'eligible'=>$eligibleCount,
            'approved_total'=>count($candidates)
        ),'approved_candidates'=>$candidates,'genres'=>$this->genreOptions(),'countries'=>$this->rows("SELECT id,iso_code,name_vi,name_en FROM movie_countries WHERE status='active' ORDER BY sort_order,name_vi"),'audio_languages'=>$this->movieLanguageOptions(),'subtitle_options'=>$this->movieSubtitleOptions(),'permissions'=>array(
            'can_view'=>true,'can_update_owned'=>true,'can_publish_approved'=>true,'can_create_direct'=>false,'can_import'=>false,'can_delete'=>false
        ))));
    }

    private function updateCatalogMovie()
    {
        $user=requireAdmin();
        if(AdminController::normalizeRole($user['role'])!=='marketing_manager')jsonResponse(array('success'=>false,'message'=>'Thao tác này chỉ dành cho bộ phận Marketing.'),403);
        $input=requestJson();
        $id=isset($_GET['id'])?(int)$_GET['id']:(isset($input['id'])?(int)$input['id']:0);
        if($id<=0)jsonResponse(array('success'=>false,'message'=>'Phim cần chỉnh sửa không hợp lệ.'),422);
        $existing=$this->rows("SELECT id,movie_code,status,marketing_owner_id FROM movies WHERE id={$id} LIMIT 1");
        if(!$existing)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy phim trong aurora_db.'),404);
        if($existing[0]['status']==='draft')jsonResponse(array('success'=>false,'message'=>'Phim bản nháp phải hoàn tất quy trình phê duyệt trước khi được chỉnh sửa tại Danh sách phim.'),409);
        $owned=(int)$existing[0]['marketing_owner_id']===(int)$user['id']||(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE movie_id={$id} AND marketing_owner_id=".(int)$user['id']." AND approval_status='approved'")>0;
        if(!$owned)jsonResponse(array('success'=>false,'message'=>'Bạn chỉ được chỉnh sửa phim do tài khoản Marketing này lập kế hoạch và đã được Quản lý tổng phê duyệt.'),403);

        $stringFields=array('title','original_title','genre','age_rating','director','cast','writer','producer','production_country','description','plot_details','original_language','localization_versions','format','release_date','expected_end_date','distributor','poster_url','banner_url','trailer_url','status');
        $movie=array();
        foreach($stringFields as $field)$movie[$field]=isset($input[$field])?trim((string)$input[$field]):'';
        $duration=isset($input['duration_minutes'])?filter_var($input['duration_minutes'],FILTER_VALIDATE_INT):false;
        $year=isset($input['production_year'])&&$input['production_year']!==''?filter_var($input['production_year'],FILTER_VALIDATE_INT):null;

        if($movie['title']===''||$movie['genre']===''||$movie['age_rating']===''||$movie['director']===''||$movie['cast']===''||$movie['production_country']===''||$movie['description']===''||$movie['original_language']===''||$movie['format']===''||$movie['release_date']===''||$movie['poster_url']==='')jsonResponse(array('success'=>false,'message'=>'Vui lòng hoàn thành đầy đủ các trường bắt buộc của hồ sơ phim.'),422);
        if(strlen($movie['genre'])>150)jsonResponse(array('success'=>false,'message'=>'Danh sách thể loại vượt quá độ dài cho phép.'),422);
        if($duration===false||$duration<1||$duration>600)jsonResponse(array('success'=>false,'message'=>'Thời lượng phim phải từ 1 đến 600 phút.'),422);
        if($year===false||($year!==null&&($year<1888||$year>2100)))jsonResponse(array('success'=>false,'message'=>'Năm sản xuất không hợp lệ.'),422);
        if(!in_array($movie['age_rating'],array('P','K','T13','T16','T18'),true))jsonResponse(array('success'=>false,'message'=>'Phân loại độ tuổi không hợp lệ.'),422);
        if(!in_array($movie['status'],array('now_showing','coming_soon','special_showing','ended'),true))jsonResponse(array('success'=>false,'message'=>'Trạng thái phim không hợp lệ.'),422);
        if(!$this->activeMovieCatalogValueExists('movie_audio_languages','name_vi',$movie['original_language']))jsonResponse(array('success'=>false,'message'=>'Ngôn ngữ âm thanh không thuộc danh mục đang sử dụng trong aurora_db.'),422);
        if($movie['localization_versions']!==''&&!$this->activeMovieCatalogValueExists('movie_subtitle_options','label_vi',$movie['localization_versions']))jsonResponse(array('success'=>false,'message'=>'Phụ đề không thuộc danh mục đang sử dụng trong aurora_db.'),422);
        if(!$this->validDate($movie['release_date'])||($movie['expected_end_date']!==''&&!$this->validDate($movie['expected_end_date'])))jsonResponse(array('success'=>false,'message'=>'Ngày phát hành không hợp lệ. Vui lòng nhập theo thứ tự ngày / tháng / năm.'),422);
        if($movie['expected_end_date']==='')$movie['expected_end_date']=$movie['release_date'];
        if($movie['expected_end_date']<$movie['release_date'])jsonResponse(array('success'=>false,'message'=>'Ngày kết thúc dự kiến phải từ ngày khởi chiếu trở đi.'),422);
        if(in_array($movie['status'],array('coming_soon','now_showing'),true))$movie['status']=$movie['release_date']<=(string)$this->scalar('SELECT CURDATE()')?'now_showing':'coming_soon';
        $countryEsc=$this->db->real_escape_string($movie['production_country']);
        if((int)$this->scalar("SELECT COUNT(*) FROM movie_countries WHERE name_vi='{$countryEsc}' AND status='active'")!==1)jsonResponse(array('success'=>false,'message'=>'Quốc gia sản xuất không thuộc danh mục đang sử dụng trong aurora_db.'),422);

        if($movie['original_title']==='')$movie['original_title']=$movie['title'];
        if($movie['writer']==='')$movie['writer']='Đang cập nhật';
        if($movie['producer']==='')$movie['producer']='Đang cập nhật';
        if($movie['plot_details']==='')$movie['plot_details']=$movie['description'];
        if($movie['localization_versions']==='')$movie['localization_versions']='Phụ đề Việt';
        if($movie['distributor']==='')$movie['distributor']='Đang cập nhật';

        $sets=array();
        foreach($stringFields as $field)$sets[]="`{$field}`='".$this->db->real_escape_string($movie[$field])."'";
        $sets[]='duration_minutes='.(int)$duration;
        $sets[]='production_year='.($year===null?'NULL':(int)$year);
        $sets[]='updated_at=NOW()';
        if(!$this->db->query("UPDATE movies SET ".implode(',',$sets)." WHERE id={$id} AND status<>'draft' LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật phim trong aurora_db: '.$this->db->error),500);
        if(function_exists('writeTmsAuditLog'))writeTmsAuditLog($this->db,'MARKETING_MOVIE_UPDATED','Marketing cập nhật phim '.$existing[0]['movie_code'].' trong kho phim dùng chung.',array('module'=>'marketing','entity_type'=>'movie','entity_id'=>(string)$id,'severity'=>'success','metadata'=>array('movie_code'=>$existing[0]['movie_code'],'scope'=>'owned_approved_movie')));
        jsonResponse(array('success'=>true,'message'=>'Marketing đã cập nhật thông tin phim trong aurora_db.','data'=>array('id'=>$id,'movie_code'=>$existing[0]['movie_code'])));
    }

    private function validDate($value)
    {
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',(string)$value,$parts))return false;
        return checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
    }

    private function moviePlans()
    {
        global $requestMethod;
        if ($requestMethod === 'GET') return $this->listMoviePlans(false);
        if ($requestMethod === 'POST') return $this->saveMoviePlan();
        if ($requestMethod === 'PUT') {
            $operation = isset($_GET['operation']) ? trim((string)$_GET['operation']) : '';
            if ($operation === 'submit') return $this->submitMoviePlan();
            if ($operation === 'withdraw') return $this->withdrawMoviePlan();
            if ($operation === 'publish-movie') return $this->publishApprovedMovie();
            return $this->saveMoviePlan();
        }
        if ($requestMethod === 'DELETE') return $this->deleteMoviePlan();
        jsonResponse(array('success'=>false,'message'=>'Phương thức kế hoạch phim không được hỗ trợ.'),405);
    }

    private function planApprovals()
    {
        global $requestMethod;
        $user = requireAdmin();
        if (AdminController::normalizeRole($user['role']) !== 'super_admin') {
            jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xem và quyết định phê duyệt kế hoạch Marketing.'),403);
        }
        if ($requestMethod === 'GET') return $this->listMoviePlans(true);
        if ($requestMethod === 'PUT') return $this->reviewMoviePlan();
        jsonResponse(array('success'=>false,'message'=>'Phương thức phê duyệt không được hỗ trợ.'),405);
    }

    private function listMoviePlans($adminView)
    {
        $user = requireAdmin();
        $where = $adminView ? "mp.marketing_owner_id IS NOT NULL" : "1=1";
        if (!$adminView && AdminController::normalizeRole($user['role']) === 'marketing_manager') {
            $where .= " AND (mp.marketing_owner_id=".(int)$user['id']." OR mp.marketing_owner_id IS NULL)";
        }
        if (!empty($_GET['q'])) {
            $q = $this->db->real_escape_string(trim((string)$_GET['q']));
            $where .= " AND (mp.plan_name LIKE '%{$q}%' OR mp.plan_code LIKE '%{$q}%' OR mp.movie_title LIKE '%{$q}%')";
        }
        if (!empty($_GET['approval_status']) && in_array($_GET['approval_status'], array('draft','pending_approval','approved','revision_requested'), true)) {
            $where .= " AND mp.approval_status='".$this->db->real_escape_string($_GET['approval_status'])."'";
        }
        if (!empty($_GET['month'])) $where .= ' AND mp.plan_month='.(int)$_GET['month'];
        if (!empty($_GET['year'])) $where .= ' AND mp.plan_year='.(int)$_GET['year'];
        $data = $this->rows("SELECT mp.*,m.movie_code,m.poster_url,m.banner_url,m.trailer_url,m.release_date,m.expected_end_date AS movie_expected_end_date,m.genre,m.original_title,m.duration_minutes,m.age_rating,m.director,m.cast,m.writer,m.producer,m.production_country,m.production_year,m.description,m.plot_details,m.distributor,m.original_language,m.localization_versions,m.marketing_owner_id AS movie_marketing_owner_id,m.status AS movie_catalog_status,
            (SELECT COUNT(*) FROM movie_allocations ma WHERE ma.plan_id=mp.id) allocation_count,
            (SELECT COUNT(*) FROM movie_allocations ma WHERE ma.plan_id=mp.id AND ma.status='pending') allocation_pending_count,
            (SELECT COUNT(*) FROM movie_allocations ma WHERE ma.plan_id=mp.id AND ma.status IN ('confirmed','deploying','active')) allocation_received_count,
            (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') FROM theaters t WHERE FIND_IN_SET(t.id,REPLACE(mp.planned_theater_ids,' ',''))) theater_names
            FROM movie_plans mp LEFT JOIN movies m ON m.id=mp.movie_id WHERE {$where}
            ORDER BY CASE mp.approval_status WHEN 'pending_approval' THEN 0 WHEN 'revision_requested' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END,mp.updated_at DESC,mp.id DESC");
        $reasonOptions=$this->moviePlanReasonOptions();
        $reasonLabels=array();foreach($reasonOptions as $option)$reasonLabels[$option['code']]=$option['label_vi'];
        foreach ($data as &$plan) {
            $plan['history'] = $this->rows("SELECT action_name,from_status,to_status,actor_name,actor_role,note,created_at FROM marketing_movie_plan_history WHERE plan_id=".(int)$plan['id']." ORDER BY id DESC");
            $plan['review_items'] = $this->rows("SELECT id,review_round,section_key,section_label,field_key,field_label,current_value,comment,status,created_by_name,created_at,resolved_at FROM marketing_movie_plan_review_items WHERE plan_id=".(int)$plan['id']." ORDER BY review_round DESC,id ASC");
            $plan['theater_ids'] = array_values(array_filter(array_map('intval', explode(',', (string)$plan['planned_theater_ids']))));
            $decodedReasons=json_decode((string)$plan['recommendation_reason_codes'],true);
            $validReasonCodes=array();$selectedReasonLabels=array();
            if(is_array($decodedReasons)){foreach($decodedReasons as $code){$code=trim((string)$code);if($code!==''&&isset($reasonLabels[$code])&&!in_array($code,$validReasonCodes,true)){$validReasonCodes[]=$code;$selectedReasonLabels[]=$reasonLabels[$code];}}}
            $plan['recommendation_reason_codes']=$validReasonCodes;
            $plan['recommendation_reason_labels']=$selectedReasonLabels;
            if(trim((string)$plan['recommendation_reason_detail'])===''&&trim((string)$plan['recommendation_reason'])!=='')$plan['recommendation_reason_detail']=$plan['recommendation_reason'];
        }
        unset($plan);
        $summaryWhere = $adminView ? 'marketing_owner_id IS NOT NULL' : '1=1';
        jsonResponse(array('success'=>true,'data'=>$data,'meta'=>array(
            'summary'=>array(
                'total'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE {$summaryWhere}"),
                'draft'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE {$summaryWhere} AND approval_status='draft'"),
                'pending'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE {$summaryWhere} AND approval_status='pending_approval'"),
                'approved'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE {$summaryWhere} AND approval_status='approved'"),
                'revision'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE {$summaryWhere} AND approval_status='revision_requested'")
            ),
            'movies'=>$this->rows("SELECT id,movie_code,title,original_title,genre,duration_minutes,age_rating,production_country,director,cast,description,format,original_language,localization_versions,release_date,expected_end_date,poster_url,banner_url,trailer_url,status,marketing_owner_id FROM movies WHERE status NOT IN ('draft','ended','archived') ORDER BY release_date DESC,title"),
            'genres'=>$this->genreOptions(),
            'countries'=>$this->rows("SELECT id,iso_code,name_vi,name_en FROM movie_countries WHERE status='active' ORDER BY sort_order,name_vi"),
            'audio_languages'=>$this->movieLanguageOptions(),
            'subtitle_options'=>$this->movieSubtitleOptions(),
            'reason_options'=>$reasonOptions,
            'theaters'=>$this->rows("SELECT t.id,t.name,t.city,(SELECT COUNT(*) FROM screens s WHERE s.theater_id=t.id) total_screens FROM theaters t ORDER BY t.name")
        )));
    }

    private function saveMoviePlan()
    {
        $user = requireAdmin();
        if (AdminController::normalizeRole($user['role']) !== 'marketing_manager') jsonResponse(array('success'=>false,'message'=>'Chỉ Bộ phận Marketing được lập và cập nhật đề xuất kế hoạch.'),403);
        $input = requestJson();
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $name = isset($input['plan_name']) ? trim((string)$input['plan_name']) : '';
        $start = isset($input['expected_start_date']) ? trim((string)$input['expected_start_date']) : '';
        $end = isset($input['expected_end_date']) ? trim((string)$input['expected_end_date']) : '';
        $revenue = isset($input['target_revenue']) ? (float)$input['target_revenue'] : 0;
        $screenings = isset($input['target_screenings_per_day']) ? (int)$input['target_screenings_per_day'] : 0;
        $targetTickets = isset($input['target_tickets']) ? (int)$input['target_tickets'] : 0;
        $priority = isset($input['priority_level']) && in_array($input['priority_level'], array('blockbuster','high','medium','low'), true) ? $input['priority_level'] : 'medium';
        $reasonCodes=array();if(isset($input['recommendation_reason_codes'])&&is_array($input['recommendation_reason_codes'])){foreach($input['recommendation_reason_codes'] as $value){$value=trim((string)$value);if($value!==''&&!in_array($value,$reasonCodes,true))$reasonCodes[]=$value;}}
        if(count($reasonCodes)>8)jsonResponse(array('success'=>false,'message'=>'Chỉ được chọn tối đa 8 lý do đề xuất.'),422);
        $reasonDetail=isset($input['recommendation_reason_detail'])?trim((string)$input['recommendation_reason_detail']):trim((string)(isset($input['recommendation_reason'])?$input['recommendation_reason']:''));
        $availableReasons=$this->moviePlanReasonOptions();$reasonMap=array();foreach($availableReasons as $option)$reasonMap[$option['code']]=$option['label_vi'];
        foreach($reasonCodes as $code)if(!isset($reasonMap[$code]))jsonResponse(array('success'=>false,'message'=>'Lý do đề xuất không thuộc danh mục đang hoạt động trong aurora_db.'),422);
        $reasonLabels=array();foreach($reasonCodes as $code)$reasonLabels[]=$reasonMap[$code];
        $reason=implode(', ',$reasonLabels).($reasonDetail!==''?((count($reasonLabels)?'. Chi tiết: ':'').$reasonDetail):'');
        $note = isset($input['note']) ? trim((string)$input['note']) : '';
        $campaignName = isset($input['campaign_name']) ? trim((string)$input['campaign_name']) : '';
        $marketingBudget = isset($input['marketing_budget']) ? max(0,(float)$input['marketing_budget']) : 0;
        $promotionProposed = !empty($input['promotion_proposed']) ? 1 : 0;
        $rights = isset($input['release_rights_status']) && in_array($input['release_rights_status'],array('pending_verification','verified','not_required'),true) ? $input['release_rights_status'] : 'pending_verification';
        $classification = isset($input['content_classification_status']) && in_array($input['content_classification_status'],array('pending_review','verified','supplement_required'),true) ? $input['content_classification_status'] : 'pending_review';
        $theaterIds = isset($input['theater_ids']) && is_array($input['theater_ids']) ? array_values(array_unique(array_filter(array_map('intval',$input['theater_ids'])))) : array();
        if ($name === '' || !$this->validDate($start) || !$this->validDate($end) || $start > $end || !$reasonCodes || $reasonDetail === '') jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn ít nhất một lý do và nhập nội dung chi tiết cho đề xuất.'),422);
        if ($revenue <= 0 || $screenings <= 0 || $targetTickets <= 0) jsonResponse(array('success'=>false,'message'=>'Doanh thu, số vé và số suất chiếu mục tiêu phải lớn hơn 0.'),422);
        if (!$theaterIds) jsonResponse(array('success'=>false,'message'=>'Vui lòng đề xuất ít nhất một rạp triển khai.'),422);
        $validTheaters = (int)$this->scalar('SELECT COUNT(*) FROM theaters WHERE id IN ('.implode(',',$theaterIds).')');
        if ($validTheaters !== count($theaterIds)) jsonResponse(array('success'=>false,'message'=>'Danh sách rạp đề xuất có dữ liệu không hợp lệ.'),422);
        $existing = array();
        if ($id > 0) {
            $existing = $this->rows("SELECT id,movie_id,approval_status,marketing_owner_id FROM movie_plans WHERE id={$id} LIMIT 1");
            if (!$existing || (int)$existing[0]['marketing_owner_id'] !== (int)$user['id']) jsonResponse(array('success'=>false,'message'=>'Bạn không có quyền sửa kế hoạch này.'),403);
            if (!in_array($existing[0]['approval_status'],array('draft','revision_requested'),true)) jsonResponse(array('success'=>false,'message'=>'Chỉ kế hoạch nháp hoặc bị yêu cầu chỉnh sửa mới được cập nhật.'),409);
        }
        $movieMode = isset($input['movie_mode']) ? trim((string)$input['movie_mode']) : 'existing';
        $movieId = isset($input['movie_id']) ? (int)$input['movie_id'] : 0;
        $profile = isset($input['movie_profile']) && is_array($input['movie_profile']) ? $input['movie_profile'] : array();
        $this->db->query('START TRANSACTION');
        if ($movieMode === 'new') {
            $movieFields = array('title','original_title','age_rating','production_country','director','cast','description','format','audio_language','subtitle','poster_url','banner_url','trailer_url');
            $movieValues = array(); foreach($movieFields as $field)$movieValues[$field]=isset($profile[$field])?trim((string)$profile[$field]):'';
            $rawGenres=isset($profile['genre'])?$profile['genre']:array();if(!is_array($rawGenres))$rawGenres=explode(',',(string)$rawGenres);$genres=array();foreach($rawGenres as $genre){$genre=trim((string)$genre);if($genre!==''&&!in_array($genre,$genres,true))$genres[]=$genre;if(count($genres)>=8)break;}$movieValues['genre']=implode(', ',$genres);
            $duration = isset($profile['duration_minutes']) ? (int)$profile['duration_minutes'] : 0;
            if ($movieValues['title']===''||$movieValues['genre']===''||strlen($movieValues['genre'])>150||$duration<=0||$duration>600||$movieValues['age_rating']===''||$movieValues['production_country']===''||$movieValues['director']===''||$movieValues['description']===''||$movieValues['format']===''||$movieValues['audio_language']==='') {$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Hồ sơ phim mới còn thiếu trường bắt buộc hoặc danh sách thể loại vượt quá giới hạn.'),422);}
            if(!$this->activeMovieCatalogValueExists('movie_audio_languages','name_vi',$movieValues['audio_language'])||!$this->activeMovieCatalogValueExists('movie_subtitle_options','label_vi',$movieValues['subtitle'])){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Ngôn ngữ âm thanh hoặc phụ đề không thuộc danh mục đang sử dụng trong aurora_db.'),422);}
            $countryEsc=$this->db->real_escape_string($movieValues['production_country']);
            if((int)$this->scalar("SELECT COUNT(*) FROM movie_countries WHERE name_vi='{$countryEsc}' AND status='active'")!==1){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Quốc gia sản xuất không thuộc danh mục đang sử dụng trong aurora_db.'),422);}
            $safe=array();foreach($movieValues as $key=>$value)$safe[$key]=$this->db->real_escape_string($value);
            $ownedMovie = $movieId>0 ? $this->rows("SELECT id FROM movies WHERE id={$movieId} AND marketing_owner_id=".(int)$user['id']." AND status='draft' LIMIT 1") : array();
            if ($ownedMovie) {
                $movieSql="UPDATE movies SET title='{$safe['title']}',original_title='{$safe['original_title']}',genre='{$safe['genre']}',duration_minutes={$duration},age_rating='{$safe['age_rating']}',production_country='{$safe['production_country']}',director='{$safe['director']}',cast='{$safe['cast']}',description='{$safe['description']}',plot_details='{$safe['description']}',format='{$safe['format']}',original_language='{$safe['audio_language']}',localization_versions='{$safe['subtitle']}',poster_url='{$safe['poster_url']}',banner_url='{$safe['banner_url']}',trailer_url='{$safe['trailer_url']}',release_date='".$this->db->real_escape_string($start)."',expected_end_date='".$this->db->real_escape_string($end)."',updated_at=NOW() WHERE id={$movieId}";
                if(!$this->db->query($movieSql)){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật hồ sơ phim: '.$this->db->error),500);}
            } else {
                $movieCode='MKT-MOV-'.date('Y').'-'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,7));$movieCode=$this->db->real_escape_string($movieCode);
                $movieSql="INSERT INTO movies(movie_code,title,original_title,genre,duration_minutes,age_rating,director,cast,production_country,production_year,description,plot_details,original_language,localization_versions,format,release_date,expected_end_date,poster_url,banner_url,trailer_url,status,is_hot,marketing_owner_id,created_at,updated_at) VALUES('{$movieCode}','{$safe['title']}','{$safe['original_title']}','{$safe['genre']}',{$duration},'{$safe['age_rating']}','{$safe['director']}','{$safe['cast']}','{$safe['production_country']}',".(int)substr($start,0,4).",'{$safe['description']}','{$safe['description']}','{$safe['audio_language']}','{$safe['subtitle']}','{$safe['format']}','".$this->db->real_escape_string($start)."','".$this->db->real_escape_string($end)."','{$safe['poster_url']}','{$safe['banner_url']}','{$safe['trailer_url']}','draft',0,".(int)$user['id'].",NOW(),NOW())";
                if(!$this->db->query($movieSql)){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể tạo hồ sơ phim mới: '.$this->db->error),500);}$movieId=(int)$this->db->insert_id;
            }
        } elseif ($movieId > 0 && $profile) {
            // Khi Marketing chọn phim trong kho, toàn bộ hồ sơ được frontend nạp
            // lại vào movie_profile. Những thay đổi trong wizard sẽ ghi đè đúng
            // bản ghi movies hiện hữu, còn các cột không xuất hiện trong wizard
            // (biên kịch, nhà sản xuất...) được giữ nguyên.
            $catalogMovie=$this->rows("SELECT id,status FROM movies WHERE id={$movieId} AND status NOT IN ('draft','archived') LIMIT 1");
            if(!$catalogMovie){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Phim được chọn không còn khả dụng trong kho phim.'),422);}
            $movieFields=array('title','original_title','age_rating','production_country','director','cast','description','format','audio_language','subtitle','poster_url','banner_url','trailer_url');
            $movieValues=array();foreach($movieFields as $field)$movieValues[$field]=isset($profile[$field])?trim((string)$profile[$field]):'';
            $rawGenres=isset($profile['genre'])?$profile['genre']:array();if(!is_array($rawGenres))$rawGenres=explode(',',(string)$rawGenres);$genres=array();foreach($rawGenres as $genre){$genre=trim((string)$genre);if($genre!==''&&!in_array($genre,$genres,true))$genres[]=$genre;if(count($genres)>=8)break;}$movieValues['genre']=implode(', ',$genres);
            $duration=isset($profile['duration_minutes'])?(int)$profile['duration_minutes']:0;
            if($movieValues['title']===''||$movieValues['genre']===''||strlen($movieValues['genre'])>150||$duration<=0||$duration>600||$movieValues['age_rating']===''||$movieValues['production_country']===''||$movieValues['director']===''||$movieValues['description']===''||$movieValues['format']===''||$movieValues['audio_language']===''){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Thông tin phim trong kho còn thiếu trường bắt buộc. Vui lòng kiểm tra lại hồ sơ đã nạp.'),422);}
            if(!$this->activeMovieCatalogValueExists('movie_audio_languages','name_vi',$movieValues['audio_language'])||!$this->activeMovieCatalogValueExists('movie_subtitle_options','label_vi',$movieValues['subtitle'])){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Ngôn ngữ âm thanh hoặc phụ đề không thuộc danh mục đang sử dụng trong aurora_db.'),422);}
            $countryEsc=$this->db->real_escape_string($movieValues['production_country']);
            if((int)$this->scalar("SELECT COUNT(*) FROM movie_countries WHERE name_vi='{$countryEsc}' AND status='active'")!==1){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Quốc gia sản xuất không thuộc danh mục đang sử dụng trong aurora_db.'),422);}
            $safe=array();foreach($movieValues as $key=>$value)$safe[$key]=$this->db->real_escape_string($value);
            $movieSql="UPDATE movies SET title='{$safe['title']}',original_title='{$safe['original_title']}',genre='{$safe['genre']}',duration_minutes={$duration},age_rating='{$safe['age_rating']}',production_country='{$safe['production_country']}',director='{$safe['director']}',cast='{$safe['cast']}',description='{$safe['description']}',format='{$safe['format']}',original_language='{$safe['audio_language']}',localization_versions='{$safe['subtitle']}',poster_url='{$safe['poster_url']}',banner_url='{$safe['banner_url']}',trailer_url='{$safe['trailer_url']}',release_date='".$this->db->real_escape_string($start)."',expected_end_date='".$this->db->real_escape_string($end)."',updated_at=NOW() WHERE id={$movieId} AND status NOT IN ('draft','archived') LIMIT 1";
            if(!$this->db->query($movieSql)){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể ghi đè thông tin phim đã chọn trong aurora_db: '.$this->db->error),500);}
        }
        $movieRows = $this->rows("SELECT id,title,format FROM movies WHERE id={$movieId} LIMIT 1");
        if (!$movieRows) {$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn phim hợp lệ trong kho phim.'),422);}
        $movie = $movieRows[0];
        $month = (int)substr($start,5,2); $year = (int)substr($start,0,4);
        $planCode = isset($input['plan_code']) && trim($input['plan_code']) !== '' ? trim($input['plan_code']) : 'MKT-PLAN-'.$year.'-'.strtoupper(substr(sha1(uniqid((string)mt_rand(),true)),0,6));
        $values = array(
            'plan_code'=>$planCode,'plan_name'=>$name,'plan_month'=>$month,'plan_year'=>$year,'movie_id'=>$movieId,
            'movie_title'=>$movie['title'],'format'=>$movie['format'],'expected_start_date'=>$start,'expected_end_date'=>$end,
            'target_revenue'=>$revenue,'target_screenings_per_day'=>$screenings,'target_tickets'=>$targetTickets,'priority_level'=>$priority,'recommendation_reason'=>$reason,'recommendation_reason_codes'=>json_encode($reasonCodes),'recommendation_reason_detail'=>$reasonDetail,'note'=>$note,
            'campaign_name'=>$campaignName,'marketing_budget'=>$marketingBudget,'promotion_proposed'=>$promotionProposed,'release_rights_status'=>$rights,'content_classification_status'=>$classification,
            'planned_theater_ids'=>implode(',',$theaterIds)
        );
        if ($id > 0) {
            $sets=array(); foreach($values as $key=>$value)$sets[]="`{$key}`='".$this->db->real_escape_string((string)$value)."'";
            if (!$this->db->query("UPDATE movie_plans SET ".implode(',',$sets).",approval_status='draft',approval_note=NULL,updated_by='".$this->db->real_escape_string($user['full_name'])."',updated_at=NOW() WHERE id={$id}")) {$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật kế hoạch: '.$this->db->error),500);}
            $oldMovieId=(int)$existing[0]['movie_id'];if($oldMovieId!==$movieId&&(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE movie_id={$oldMovieId}")===0)$this->db->query("DELETE FROM movies WHERE id={$oldMovieId} AND marketing_owner_id=".(int)$user['id']." AND status='draft' LIMIT 1");
            $this->logPlanHistory($id,'updated',$existing[0]['approval_status'],'draft',$user,'Marketing cập nhật nội dung kế hoạch.');
            $this->db->query('COMMIT');
            jsonResponse(array('success'=>true,'message'=>'Đã cập nhật bản nháp kế hoạch trong aurora_db.','data'=>array('id'=>$id)));
        }
        $columns=array();$escaped=array();foreach($values as $key=>$value){$columns[]="`{$key}`";$escaped[]="'".$this->db->real_escape_string((string)$value)."'";}
        $actor=$this->db->real_escape_string($user['full_name']);
        $sql="INSERT INTO movie_plans (".implode(',',$columns).",status,created_by,created_at,approved_by,approved_at,updated_by,updated_at,marketing_owner_id,approval_status) VALUES (".implode(',',$escaped).",'draft','{$actor}',NOW(),'','1970-01-01 00:00:00','{$actor}',NOW(),".(int)$user['id'].",'draft')";
        if (!$this->db->query($sql)) {$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể tạo kế hoạch phim: '.$this->db->error),500);}
        $newId=(int)$this->db->insert_id;$this->logPlanHistory($newId,'created','', 'draft',$user,'Marketing tạo bản nháp kế hoạch.');
        $this->db->query('COMMIT');
        jsonResponse(array('success'=>true,'message'=>'Đã tạo bản nháp kế hoạch phim.','data'=>array('id'=>$newId)),201);
    }

    private function submitMoviePlan()
    {
        $user=requireAdmin(); if(AdminController::normalizeRole($user['role'])!=='marketing_manager')jsonResponse(array('success'=>false,'message'=>'Chỉ Marketing được gửi kế hoạch.'),403);
        $input=requestJson();$id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        $rows=$this->rows("SELECT approval_status,marketing_owner_id,planned_theater_ids FROM movie_plans WHERE id={$id} LIMIT 1");
        if(!$rows||(int)$rows[0]['marketing_owner_id']!==(int)$user['id'])jsonResponse(array('success'=>false,'message'=>'Kế hoạch không tồn tại hoặc không thuộc tài khoản này.'),404);
        if(!in_array($rows[0]['approval_status'],array('draft','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Kế hoạch hiện không thể gửi phê duyệt.'),409);
        if(trim((string)$rows[0]['planned_theater_ids'])==='')jsonResponse(array('success'=>false,'message'=>'Kế hoạch chưa có rạp đề xuất.'),422);
        $actor=$this->db->real_escape_string($user['full_name']);
        if(!$this->db->query("UPDATE movie_plans SET approval_status='pending_approval',submitted_by='{$actor}',submitted_at=NOW(),approval_note=NULL,updated_by='{$actor}',updated_at=NOW() WHERE id={$id}"))jsonResponse(array('success'=>false,'message'=>'Không thể gửi kế hoạch: '.$this->db->error),500);
        $this->db->query("UPDATE marketing_movie_plan_review_items SET status='resolved',resolved_at=NOW() WHERE plan_id={$id} AND status='open'");
        $this->logPlanHistory($id,'submitted',$rows[0]['approval_status'],'pending_approval',$user,'Gửi kế hoạch đến Quản lý tổng phê duyệt.');
        jsonResponse(array('success'=>true,'message'=>'Đã gửi kế hoạch đến Quản lý tổng. Bạn có thể theo dõi kết quả tại đây.'));
    }

    private function withdrawMoviePlan()
    {
        $user=requireAdmin();$input=requestJson();$id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        $rows=$this->rows("SELECT movie_id,approval_status,marketing_owner_id FROM movie_plans WHERE id={$id} LIMIT 1");
        if(!$rows||(int)$rows[0]['marketing_owner_id']!==(int)$user['id']||$rows[0]['approval_status']!=='pending_approval')jsonResponse(array('success'=>false,'message'=>'Chỉ có thể thu hồi kế hoạch đang chờ duyệt của bạn.'),409);
        $this->db->query("UPDATE movie_plans SET approval_status='draft',submitted_at=NULL,submitted_by=NULL,updated_at=NOW() WHERE id={$id}");
        $this->logPlanHistory($id,'withdrawn','pending_approval','draft',$user,'Marketing thu hồi để tiếp tục chỉnh sửa.');
        jsonResponse(array('success'=>true,'message'=>'Đã thu hồi kế hoạch về bản nháp.'));
    }

    private function deleteMoviePlan()
    {
        $user=requireAdmin();$id=isset($_GET['id'])?(int)$_GET['id']:0;
        $rows=$this->rows("SELECT movie_id,approval_status,marketing_owner_id FROM movie_plans WHERE id={$id} LIMIT 1");
        if(!$rows||(int)$rows[0]['marketing_owner_id']!==(int)$user['id'])jsonResponse(array('success'=>false,'message'=>'Kế hoạch không tồn tại hoặc không thuộc tài khoản này.'),404);
        if(!in_array($rows[0]['approval_status'],array('draft','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Không thể xóa kế hoạch đã gửi hoặc đã duyệt.'),409);
        $this->db->query("DELETE FROM marketing_movie_plan_review_items WHERE plan_id={$id}");
        $this->db->query("DELETE FROM marketing_movie_plan_history WHERE plan_id={$id}");
        $movieId=(int)$rows[0]['movie_id'];
        if(!$this->db->query("DELETE FROM movie_plans WHERE id={$id} LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể xóa kế hoạch: '.$this->db->error),500);
        if((int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE movie_id={$movieId}")===0)$this->db->query("DELETE FROM movies WHERE id={$movieId} AND marketing_owner_id=".(int)$user['id']." AND status='draft' LIMIT 1");
        jsonResponse(array('success'=>true,'message'=>'Đã xóa bản nháp kế hoạch phim.'));
    }

    private function reviewMoviePlan()
    {
        $user=requireAdmin();if(AdminController::normalizeRole($user['role'])!=='super_admin')jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được phê duyệt.'),403);
        $input=requestJson();$id=isset($input['id'])?(int)$input['id']:0;$decision=isset($input['decision'])?trim($input['decision']):'';$note=isset($input['note'])?trim($input['note']):'';$rawReviewItems=isset($input['review_items'])&&is_array($input['review_items'])?$input['review_items']:array();$requestedTheaterIds=isset($input['theater_ids'])&&is_array($input['theater_ids'])?array_values(array_unique(array_filter(array_map('intval',$input['theater_ids'])))):array();$reviewItems=array();
        $reviewTaxonomy=array(
            'movie'=>array('label'=>'Thông tin phim','fields'=>array('title'=>'Tên phim','original_title'=>'Tên phim gốc','genre'=>'Thể loại','age_rating'=>'Phân loại độ tuổi','duration'=>'Thời lượng','director'=>'Đạo diễn','cast'=>'Diễn viên','production_country'=>'Quốc gia sản xuất','description'=>'Tóm tắt nội dung')),
            'release'=>array('label'=>'Phát hành và phiên bản','fields'=>array('format'=>'Định dạng chiếu','language'=>'Ngôn ngữ âm thanh','subtitles'=>'Phụ đề / lồng tiếng','distributor'=>'Nhà phát hành','release_date'=>'Ngày khởi chiếu','end_date'=>'Ngày kết thúc dự kiến','rights'=>'Quyền phát hành','classification'=>'Kiểm tra phân loại','poster'=>'Poster','banner'=>'Banner','trailer'=>'Trailer')),
            'business'=>array('label'=>'Kế hoạch kinh doanh và quảng bá','fields'=>array('plan_name'=>'Tên kế hoạch','expected_period'=>'Thời gian phát hành dự kiến','target_revenue'=>'Doanh thu mục tiêu','target_tickets'=>'Mục tiêu vé bán','screenings'=>'Chỉ tiêu suất chiếu','priority'=>'Mức độ ưu tiên','campaign'=>'Chiến dịch quảng bá','budget'=>'Ngân sách Marketing','promotion'=>'Khuyến mãi đi kèm','reason'=>'Lý do đề xuất','note'=>'Ghi chú triển khai')),
            'theaters'=>array('label'=>'Rạp đề xuất triển khai','fields'=>array('theater_list'=>'Danh sách rạp đề xuất'))
        );
        $seenReviewFields=array();
        foreach($rawReviewItems as $item){
            $section=isset($item['section_key'])?trim((string)$item['section_key']):'';$field=isset($item['field_key'])?trim((string)$item['field_key']):'';$comment=isset($item['comment'])?trim((string)$item['comment']):'';$currentValue=isset($item['current_value'])?trim((string)$item['current_value']):'';$unique=$section.'.'.$field;
            if(!isset($reviewTaxonomy[$section])||!isset($reviewTaxonomy[$section]['fields'][$field])||isset($seenReviewFields[$unique]))continue;
            if($comment===''||strlen($comment)>3000)jsonResponse(array('success'=>false,'message'=>'Mỗi trường được chọn phải có nội dung yêu cầu chỉnh sửa từ 1 đến 3000 ký tự.'),422);
            if(strlen($currentValue)>2000)$currentValue=substr($currentValue,0,2000);
            $seenReviewFields[$unique]=true;$reviewItems[]=array('section_key'=>$section,'section_label'=>$reviewTaxonomy[$section]['label'],'field_key'=>$field,'field_label'=>$reviewTaxonomy[$section]['fields'][$field],'current_value'=>$currentValue,'comment'=>$comment);
        }
        if(!in_array($decision,array('approved','revision_requested'),true))jsonResponse(array('success'=>false,'message'=>'Quyết định phê duyệt không hợp lệ.'),422);
        if($decision==='revision_requested'&&!$reviewItems)jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn ít nhất một trường dữ liệu và nhập yêu cầu chỉnh sửa cụ thể.'),422);
        $rows=$this->rows("SELECT * FROM movie_plans WHERE id={$id} AND marketing_owner_id IS NOT NULL LIMIT 1");
        if(!$rows)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy kế hoạch Marketing.'),404);
        $plan=$rows[0];if($plan['approval_status']!=='pending_approval')jsonResponse(array('success'=>false,'message'=>'Kế hoạch không còn ở trạng thái chờ duyệt.'),409);
        if($decision==='approved'){
            $databaseDate=(string)$this->scalar('SELECT CURDATE()');
            if(!$this->validDate($plan['expected_start_date'])||!$this->validDate($plan['expected_end_date'])||$plan['expected_end_date']<$plan['expected_start_date']){
                jsonResponse(array('success'=>false,'message'=>'Không thể duyệt: thời gian triển khai của kế hoạch không hợp lệ. Hãy trả Marketing cập nhật lại ngày bắt đầu và kết thúc.'),422);
            }
            if($plan['expected_end_date']<$databaseDate){
                jsonResponse(array('success'=>false,'message'=>'Không thể duyệt kế hoạch đã hết hạn ngày '.date('d/m/Y',strtotime($plan['expected_end_date'])).'. Hãy yêu cầu Marketing cập nhật thời gian triển khai trước khi duyệt.'),422);
            }
            $plannedTheaterIds=$requestedTheaterIds;
            if(!$plannedTheaterIds)jsonResponse(array('success'=>false,'message'=>'Không thể duyệt: kế hoạch chưa chọn rạp triển khai.'),422);
            $validTheaterCount=(int)$this->scalar('SELECT COUNT(*) FROM theaters WHERE id IN ('.implode(',',$plannedTheaterIds).')');
            if($validTheaterCount!==count($plannedTheaterIds))jsonResponse(array('success'=>false,'message'=>'Không thể duyệt: danh sách rạp đề xuất có dữ liệu không còn tồn tại trong aurora_db.'),422);
        }
        $actor=$this->db->real_escape_string($user['full_name']);$noteEsc=$this->db->real_escape_string($note);$status=$decision==='approved'?'published':'draft';
        if($decision==='approved')$plan['planned_theater_ids']=implode(',',$plannedTheaterIds);
        if(!$this->db->query('START TRANSACTION'))jsonResponse(array('success'=>false,'message'=>'Không thể bắt đầu phê duyệt kế hoạch trong aurora_db: '.$this->db->error),500);
        // Giữ giá trị rỗng tương thích cả schema cũ (NOT NULL) và schema mới (NULL).
        $approvedBy=$decision==='approved'?"'{$actor}'":"''";$approvedAt=$decision==='approved'?'NOW()':"'1970-01-01 00:00:00'";
        $theaterScope=$decision==='approved'?",planned_theater_ids='".$this->db->real_escape_string($plan['planned_theater_ids'])."'":'';
        if(!$this->db->query("UPDATE movie_plans SET approval_status='{$decision}',status='{$status}',reviewed_by='{$actor}',reviewed_at=NOW(),approval_note='{$noteEsc}',approved_by={$approvedBy},approved_at={$approvedAt}{$theaterScope},updated_by='{$actor}',updated_at=NOW() WHERE id={$id} AND approval_status='pending_approval'")||$this->db->affected_rows!==1){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>$error!==''?'Không thể lưu quyết định: '.$error:'Kế hoạch vừa được xử lý ở một phiên khác. Vui lòng tải lại dữ liệu.'),409);}
        if($decision==='revision_requested'){
            $round=(int)$this->scalar("SELECT COALESCE(MAX(review_round),0)+1 FROM marketing_movie_plan_review_items WHERE plan_id={$id}");
            foreach($reviewItems as $item){
                $section=$this->db->real_escape_string($item['section_key']);$sectionLabel=$this->db->real_escape_string($item['section_label']);$field=$this->db->real_escape_string($item['field_key']);$label=$this->db->real_escape_string($item['field_label']);$currentValue=$this->db->real_escape_string($item['current_value']);$comment=$this->db->real_escape_string($item['comment']);
                if(!$this->db->query("INSERT INTO marketing_movie_plan_review_items(plan_id,review_round,section_key,section_label,field_key,field_label,current_value,comment,status,created_by,created_by_name,created_at) VALUES({$id},{$round},'{$section}','{$sectionLabel}','{$field}','{$label}','{$currentValue}','{$comment}','open',".(int)$user['id'].",'{$actor}',NOW())")){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể lưu nội dung phản hồi: '.$error),500);}
            }
        }
        $distributedCount=0;
        if($decision==='approved'){
            $distributedCount=$this->distributeApprovedPlan($plan);
            if($distributedCount===false){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể phân bổ kế hoạch đến Quản lý rạp: '.$error),500);}
            if($distributedCount!==count($plannedTheaterIds)){$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Phê duyệt đã được hoàn tác vì chưa phân bổ đủ đến tất cả rạp đề xuất.'),409);}
        }
        if(!$this->logPlanHistory($id,$decision==='approved'?'approved':'revision_requested','pending_approval',$decision,$user,$note)){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể ghi lịch sử phê duyệt: '.$error),500);}
        if(!$this->db->query('COMMIT')){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể hoàn tất phê duyệt trong aurora_db: '.$error),500);}
        jsonResponse(array('success'=>true,'message'=>$decision==='approved'?'Đã duyệt và tạo '.$distributedCount.' phân bổ chờ Quản lý rạp xác nhận.':'Đã gửi yêu cầu chỉnh sửa đến Marketing.','data'=>$decision==='approved'?array('plan_id'=>$id,'allocation_count'=>$distributedCount):array()));
    }

    private function publishApprovedMovie()
    {
        $user=requireAdmin();if(AdminController::normalizeRole($user['role'])!=='marketing_manager')jsonResponse(array('success'=>false,'message'=>'Chỉ Marketing được đưa phim đã duyệt vào danh sách phim.'),403);
        $input=requestJson();$id=isset($input['id'])?(int)$input['id']:(isset($_GET['id'])?(int)$_GET['id']:0);
        $rows=$this->rows("SELECT mp.id,mp.movie_id,mp.movie_title,mp.approval_status,mp.marketing_owner_id,m.status AS movie_status FROM movie_plans mp INNER JOIN movies m ON m.id=mp.movie_id WHERE mp.id={$id} LIMIT 1");
        if(!$rows||(int)$rows[0]['marketing_owner_id']!==(int)$user['id'])jsonResponse(array('success'=>false,'message'=>'Kế hoạch không tồn tại hoặc không thuộc tài khoản này.'),404);
        if($rows[0]['approval_status']!=='approved')jsonResponse(array('success'=>false,'message'=>'Chỉ được thêm phim vào danh sách sau khi Quản lý tổng phê duyệt kế hoạch.'),403);
        if($rows[0]['movie_status']!=='draft')jsonResponse(array('success'=>false,'message'=>'Phim này đã có trong Danh sách phim hoặc không còn ở trạng thái chờ công bố.'),409);
        $movieId=(int)$rows[0]['movie_id'];
        if(!$this->db->query("UPDATE movies SET status='coming_soon',updated_at=NOW() WHERE id={$movieId} AND status='draft' LIMIT 1"))jsonResponse(array('success'=>false,'message'=>'Không thể công bố phim trong aurora_db: '.$this->db->error),500);
        $this->logPlanHistory($id,'movie_published','approved','approved',$user,'Marketing đưa phim vào danh sách phim sắp chiếu sau phê duyệt.');
        jsonResponse(array('success'=>true,'message'=>'Đã thêm “'.$rows[0]['movie_title'].'” vào danh sách phim sắp chiếu.'));
    }

    private function distributeApprovedPlan($plan)
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',explode(',',(string)$plan['planned_theater_ids'])))));
        $distributed=0;
        foreach($ids as $theaterId){
            $theaters=$this->rows("SELECT id,name FROM theaters WHERE id={$theaterId} LIMIT 1");if(!$theaters)return false;$name=$this->db->real_escape_string($theaters[0]['name']);$title=$this->db->real_escape_string($plan['movie_title']);$format=$this->db->real_escape_string($plan['format']);
            $exists=(int)$this->scalar("SELECT id FROM movie_allocations WHERE plan_id=".(int)$plan['id']." AND theater_id={$theaterId} LIMIT 1");
            if($exists){if(!$this->db->query("UPDATE movie_allocations SET min_screenings_per_day=".(int)$plan['target_screenings_per_day'].",preferred_screen_types='{$format}',allocated_start_date='".$this->db->real_escape_string($plan['expected_start_date'])."',allocated_end_date='".$this->db->real_escape_string($plan['expected_end_date'])."',status='pending',confirmed_by='',confirmed_at=NOW() WHERE id={$exists}"))return false;}
            elseif(!$this->db->query("INSERT INTO movie_allocations(plan_id,movie_id,movie_title,theater_id,theater_name,min_screenings_per_day,preferred_screen_types,allocated_start_date,allocated_end_date,status,confirmed_by,confirmed_at) VALUES(".(int)$plan['id'].",".(int)$plan['movie_id'].",'{$title}',{$theaterId},'{$name}',".(int)$plan['target_screenings_per_day'].",'{$format}','".$this->db->real_escape_string($plan['expected_start_date'])."','".$this->db->real_escape_string($plan['expected_end_date'])."','pending','',NOW())"))return false;
            $distributed++;
        }
        return $distributed;
    }

    private function logPlanHistory($planId,$action,$from,$to,$user,$note)
    {
        $values=array($action,$from,$to,$user['full_name'],AdminController::normalizeRole($user['role']),$note);$safe=array();foreach($values as $value)$safe[]=$this->db->real_escape_string((string)$value);
        return $this->db->query("INSERT INTO marketing_movie_plan_history(plan_id,action_name,from_status,to_status,actor_id,actor_name,actor_role,note,created_at) VALUES(".(int)$planId.",'{$safe[0]}','{$safe[1]}','{$safe[2]}',".(int)$user['id'].",'{$safe[3]}','{$safe[4]}','{$safe[5]}',NOW())");
    }

    private function dashboard()
    {
        $data = array(
            'generated_at'=>date('Y-m-d H:i:s'),
            'campaigns_total'=>(int)$this->scalar('SELECT COUNT(*) FROM marketing_campaigns'),
            'campaigns_running'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='running'"),
            'campaigns_planned'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='planned'"),
            'campaigns_completed'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status='completed'"),
            'budget_total'=>(float)$this->scalar('SELECT COALESCE(SUM(budget),0) FROM marketing_campaigns'),
            'budget_active'=>(float)$this->scalar("SELECT COALESCE(SUM(budget),0) FROM marketing_campaigns WHERE status IN ('planned','running')"),
            'promotions_pending'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions WHERE approval_status='pending_approval'"),
            'promotions_active'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_promotions WHERE status='active'"),
            'active_vouchers'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers WHERE status='active'"),
            'voucher_plans_pending'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers WHERE approval_status='pending_approval'"),
            'voucher_plans_revision'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_vouchers WHERE approval_status='revision_requested'"),
            'voucher_quantity'=>(int)$this->scalar('SELECT COALESCE(SUM(quantity),0) FROM marketing_vouchers'),
            'voucher_redemptions'=>(int)$this->scalar('SELECT COALESCE(SUM(used_count),0) FROM marketing_vouchers'),
            'published_contents'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_contents WHERE status='published'"),
            'scheduled_notifications'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_notifications WHERE status='scheduled'"),
            'customer_segments'=>(int)$this->scalar("SELECT COUNT(*) FROM marketing_customer_segments WHERE status='active'"),
            'customers_total'=>(int)$this->scalar("SELECT COUNT(*) FROM users WHERE role='customer'"),
            'movie_plans_pending'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE marketing_owner_id IS NOT NULL AND approval_status='pending_approval'"),
            'movie_plans_revision'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE marketing_owner_id IS NOT NULL AND approval_status='revision_requested'"),
            'movie_plans_approved'=>(int)$this->scalar("SELECT COUNT(*) FROM movie_plans WHERE marketing_owner_id IS NOT NULL AND approval_status='approved'"),
            'recent_campaigns'=>$this->rows('SELECT id,campaign_code,name,channel,budget,start_date,end_date,status FROM marketing_campaigns ORDER BY COALESCE(updated_at,created_at) DESC,id DESC LIMIT 6'),
            'upcoming_contents'=>$this->rows("SELECT id,title,placement,publish_at,status FROM marketing_contents WHERE status IN ('scheduled','published') AND (publish_at IS NULL OR publish_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)) ORDER BY publish_at ASC LIMIT 5"),
            'channel_breakdown'=>$this->rows("SELECT channel,COUNT(*) campaign_count,COALESCE(SUM(budget),0) budget FROM marketing_campaigns GROUP BY channel ORDER BY budget DESC")
        );
        jsonResponse(array('success'=>true,'data'=>$data));
    }

    private function reports()
    {
        global $requestMethod;
        $user = requireAdmin();
        if ($requestMethod === 'POST') {
            $input = requestJson();
            $format = isset($input['format']) ? strtolower(trim((string)$input['format'])) : '';
            if (!in_array($format,array('excel','pdf','csv','print'),true)) jsonResponse(array('success'=>false,'message'=>'Định dạng xuất báo cáo không hợp lệ.'),422);
            writeTmsAuditLog($this->db,'MARKETING_REPORT_EXPORTED','Đã xuất báo cáo Marketing.',array(
                'user_id'=>(int)$user['id'],'username'=>$user['username'],'role'=>$user['role'],'module'=>'marketing',
                'entity_type'=>'marketing_report','severity'=>'info','status_code'=>200,
                'metadata'=>array('format'=>$format,'report'=>isset($input['report'])?$input['report']:'overview','from'=>isset($input['from'])?$input['from']:'','to'=>isset($input['to'])?$input['to']:'','rows'=>isset($input['rows'])?(int)$input['rows']:0)
            ));
            jsonResponse(array('success'=>true,'message'=>'Đã ghi nhận lần xuất báo cáo.'));
        }
        if ($requestMethod !== 'GET') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405);

        $defaultFrom=date('Y-m-d',strtotime('-90 days'));
        $from=$this->reportDate(isset($_GET['from'])?$_GET['from']:'',$defaultFrom);
        $to=$this->reportDate(isset($_GET['to'])?$_GET['to']:'',date('Y-m-d'));
        if($from>$to){$swap=$from;$from=$to;$to=$swap;}
        $status=isset($_GET['status'])?trim((string)$_GET['status']):'all';
        if(!in_array($status,array('all','draft','planned','running','paused','completed'),true))$status='all';
        $channel=isset($_GET['channel'])?trim((string)$_GET['channel']):'all';
        if(strlen($channel)>80)$channel=substr($channel,0,80);
        $report=isset($_GET['report'])?trim((string)$_GET['report']):'overview';
        $reportKeys=array('overview','campaigns','budgets','channels','engagement','conversions','vouchers','notifications');
        if(!in_array($report,$reportKeys,true))$report='overview';
        $reportCatalog=array(
            array('key'=>'overview','number'=>'01','group'=>'Tổng quan Marketing','title'=>'Tổng quan hiệu quả','accessible'=>true),
            array('key'=>'campaigns','number'=>'02','group'=>'Chiến dịch','title'=>'Hiệu quả chiến dịch','accessible'=>true),
            array('key'=>'budgets','number'=>'03','group'=>'Chiến dịch','title'=>'Ngân sách & chi phí','accessible'=>true),
            array('key'=>'channels','number'=>'04','group'=>'Kênh & tương tác','title'=>'Hiệu suất theo kênh','accessible'=>true),
            array('key'=>'engagement','number'=>'05','group'=>'Kênh & tương tác','title'=>'Tiếp cận & tương tác','accessible'=>true),
            array('key'=>'conversions','number'=>'06','group'=>'Chuyển đổi','title'=>'Chuyển đổi chiến dịch','accessible'=>true),
            array('key'=>'vouchers','number'=>'07','group'=>'Chuyển đổi','title'=>'Hiệu suất voucher','accessible'=>true),
            array('key'=>'notifications','number'=>'08','group'=>'Truyền thông','title'=>'Thông báo Marketing','accessible'=>true)
        );
        $fromEsc=$this->db->real_escape_string($from);$toEsc=$this->db->real_escape_string($to);
        $period="COALESCE(c.start_date,DATE(c.created_at))<='{$toEsc}' AND COALESCE(c.end_date,c.start_date,DATE(c.created_at))>='{$fromEsc}'";
        $where=array($period);
        if($status!=='all')$where[]="c.status='".$this->db->real_escape_string($status)."'";
        if($channel!=='all'&&$channel!=='')$where[]="c.channel='".$this->db->real_escape_string($channel)."'";
        $whereSql=implode(' AND ',$where);

        $summaryRows=$this->rows("SELECT COUNT(*) campaigns,COALESCE(SUM(c.budget),0) total_budget,COALESCE(SUM(c.spent_budget),0) total_spent,
            COALESCE(SUM(c.expected_reach),0) expected_reach,COALESCE(SUM(c.actual_reach),0) actual_reach,
            COALESCE(SUM(c.impressions),0) impressions,COALESCE(SUM(c.clicks),0) clicks,COALESCE(SUM(c.conversions),0) conversions,
            SUM(IF(c.status='running',1,0)) running,SUM(IF(c.status='completed',1,0)) completed
            FROM marketing_campaigns c WHERE {$whereSql}");
        $summary=$summaryRows[0];
        $budget=(float)$summary['total_budget'];$spent=(float)$summary['total_spent'];$impressions=(int)$summary['impressions'];$clicks=(int)$summary['clicks'];$conversions=(int)$summary['conversions'];
        $summary['campaigns']=(int)$summary['campaigns'];$summary['total_budget']=$budget;$summary['total_spent']=$spent;
        $summary['expected_reach']=(int)$summary['expected_reach'];$summary['actual_reach']=(int)$summary['actual_reach'];
        $summary['impressions']=$impressions;$summary['clicks']=$clicks;$summary['conversions']=$conversions;
        $summary['running']=(int)$summary['running'];$summary['completed']=(int)$summary['completed'];
        $summary['budget_utilization']=$budget>0?round($spent*100/$budget,2):0;
        $summary['ctr']=$impressions>0?round($clicks*100/$impressions,2):0;
        $summary['conversion_rate']=$clicks>0?round($conversions*100/$clicks,2):0;
        $summary['cost_per_conversion']=$conversions>0?round($spent/$conversions,0):0;
        $summary['notifications_sent']=(int)$this->scalar("SELECT COALESCE(SUM(sent_count),0) FROM marketing_notifications WHERE DATE(COALESCE(scheduled_at,created_at)) BETWEEN '{$fromEsc}' AND '{$toEsc}' AND status='sent'");
        $summary['voucher_usage']=(int)$this->scalar("SELECT COALESCE(SUM(used_count),0) FROM marketing_vouchers WHERE COALESCE(start_date,DATE(created_at))<='{$toEsc}' AND COALESCE(end_date,start_date,DATE(created_at))>='{$fromEsc}'");

        $campaigns=$this->rows("SELECT c.id,c.campaign_code,c.name,c.objective,c.channel,c.status,c.start_date,c.end_date,c.budget,c.spent_budget,
            c.expected_reach,c.actual_reach,c.impressions,c.clicks,c.conversions,m.title movie_title,
            CASE WHEN c.budget>0 THEN ROUND(c.spent_budget*100/c.budget,2) ELSE 0 END budget_utilization,
            CASE WHEN c.impressions>0 THEN ROUND(c.clicks*100/c.impressions,2) ELSE 0 END ctr,
            CASE WHEN c.clicks>0 THEN ROUND(c.conversions*100/c.clicks,2) ELSE 0 END conversion_rate
            FROM marketing_campaigns c LEFT JOIN movies m ON m.id=c.movie_id WHERE {$whereSql}
            ORDER BY FIELD(c.status,'running','planned','paused','completed','draft'),COALESCE(c.start_date,DATE(c.created_at)) DESC,c.id DESC");
        foreach($campaigns as $key=>$row){
            $campaigns[$key]['id']=(int)$row['id'];$campaigns[$key]['budget']=(float)$row['budget'];$campaigns[$key]['spent_budget']=(float)$row['spent_budget'];
            $campaigns[$key]['expected_reach']=(int)$row['expected_reach'];$campaigns[$key]['actual_reach']=(int)$row['actual_reach'];$campaigns[$key]['impressions']=(int)$row['impressions'];
            $campaigns[$key]['clicks']=(int)$row['clicks'];$campaigns[$key]['conversions']=(int)$row['conversions'];
            $campaigns[$key]['budget_utilization']=(float)$row['budget_utilization'];$campaigns[$key]['ctr']=(float)$row['ctr'];$campaigns[$key]['conversion_rate']=(float)$row['conversion_rate'];
        }

        $monthly=$this->rows("SELECT DATE_FORMAT(COALESCE(c.start_date,DATE(c.created_at)),'%Y-%m') month,COUNT(*) campaign_count,
            COALESCE(SUM(c.budget),0) budget,COALESCE(SUM(c.spent_budget),0) spent,COALESCE(SUM(c.actual_reach),0) reach,
            COALESCE(SUM(c.conversions),0) conversions FROM marketing_campaigns c WHERE {$whereSql}
            GROUP BY DATE_FORMAT(COALESCE(c.start_date,DATE(c.created_at)),'%Y-%m') ORDER BY month ASC");
        $channels=$this->rows("SELECT c.channel,COUNT(*) campaign_count,COALESCE(SUM(c.budget),0) budget,COALESCE(SUM(c.spent_budget),0) spent,
            COALESCE(SUM(c.actual_reach),0) reach,COALESCE(SUM(c.impressions),0) impressions,COALESCE(SUM(c.clicks),0) clicks,COALESCE(SUM(c.conversions),0) conversions,
            CASE WHEN SUM(c.impressions)>0 THEN ROUND(SUM(c.clicks)*100/SUM(c.impressions),2) ELSE 0 END ctr,
            CASE WHEN SUM(c.clicks)>0 THEN ROUND(SUM(c.conversions)*100/SUM(c.clicks),2) ELSE 0 END conversion_rate
            FROM marketing_campaigns c WHERE {$whereSql} GROUP BY c.channel ORDER BY budget DESC,c.channel");
        $statuses=$this->rows("SELECT c.status,COUNT(*) campaign_count,COALESCE(SUM(c.budget),0) budget FROM marketing_campaigns c WHERE {$whereSql} GROUP BY c.status ORDER BY FIELD(c.status,'running','planned','paused','completed','draft')");
        $vouchers=$this->rows("SELECT voucher_code,name,status,quantity,used_count,start_date,end_date,
            CASE WHEN quantity>0 THEN ROUND(used_count*100/quantity,2) ELSE 0 END redemption_rate
            FROM marketing_vouchers WHERE COALESCE(start_date,DATE(created_at))<='{$toEsc}' AND COALESCE(end_date,start_date,DATE(created_at))>='{$fromEsc}' ORDER BY used_count DESC,id DESC");
        $notifications=$this->rows("SELECT id,title,channel,audience,scheduled_at,sent_count,status
            FROM marketing_notifications WHERE DATE(COALESCE(scheduled_at,created_at)) BETWEEN '{$fromEsc}' AND '{$toEsc}'
            ORDER BY COALESCE(scheduled_at,created_at) DESC,id DESC");
        foreach($notifications as $key=>$row){$notifications[$key]['id']=(int)$row['id'];$notifications[$key]['sent_count']=(int)$row['sent_count'];}
        $channelOptions=$this->rows("SELECT DISTINCT channel FROM marketing_campaigns WHERE channel IS NOT NULL AND TRIM(channel)<>'' ORDER BY channel");
        $reportTitle='Tổng quan hiệu quả Marketing';
        foreach($reportCatalog as $catalogItem){if($catalogItem['key']===$report){$reportTitle=$catalogItem['title'];break;}}
        $dayCount=(int)floor((strtotime($to)-strtotime($from))/86400)+1;
        jsonResponse(array('success'=>true,'data'=>array(
            'generated_at'=>date('Y-m-d H:i:s'),'selected_report'=>$report,'report_catalog'=>$reportCatalog,
            'filters'=>array('from'=>$from,'to'=>$to,'status'=>$status,'channel'=>$channel,'day_count'=>$dayCount),
            'scope'=>array('department'=>'Marketing','data_source'=>'aurora_db'),
            'summary'=>$summary,'monthly'=>$monthly,'channels'=>$channels,'statuses'=>$statuses,'campaigns'=>$campaigns,'vouchers'=>$vouchers,'notifications'=>$notifications,
            'channel_options'=>$channelOptions,
            'export_meta'=>array('report_code'=>'MKT-'.strtoupper($report).'-'.date('Ymd-His'),'report_title'=>$reportTitle,'generated_by'=>$user['full_name'],'data_source'=>'aurora_db','timezone'=>'Asia/Ho_Chi_Minh','currency'=>'VND')
        )));
    }

    private function supportTickets()
    {
        global $requestMethod;
        $user = requireAdmin();
        $role = AdminController::normalizeRole($user['role']);
        if (!in_array($role, array('marketing_manager', 'super_admin'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Chức năng phản hồi hỗ trợ khách hàng chỉ dành cho Bộ phận Marketing hoặc Quản lý tổng.'), 403);
        }

        // Ensure customer support tables and reply columns exist
        $this->db->query("CREATE TABLE IF NOT EXISTS customer_support_categories (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            category_code VARCHAR(30) NOT NULL UNIQUE,
            category_name VARCHAR(100) NOT NULL,
            description VARCHAR(255) NOT NULL DEFAULT '',
            icon_name VARCHAR(40) NOT NULL DEFAULT 'help',
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->db->query("CREATE TABLE IF NOT EXISTS customer_support_tickets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ticket_code VARCHAR(24) NOT NULL UNIQUE,
            user_id BIGINT UNSIGNED NULL,
            session_key VARCHAR(128) NOT NULL DEFAULT '',
            full_name VARCHAR(120) NOT NULL,
            email VARCHAR(150) NOT NULL,
            phone VARCHAR(30) NOT NULL DEFAULT '',
            category_code VARCHAR(30) NOT NULL,
            subject VARCHAR(180) NOT NULL,
            message_text TEXT NOT NULL,
            reply_text TEXT NULL,
            replied_by VARCHAR(120) NULL,
            replied_at DATETIME NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'NEW',
            priority VARCHAR(20) NOT NULL DEFAULT 'NORMAL',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_support_ticket_user (user_id,created_at),
            KEY idx_support_ticket_status (status,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        if (!$this->columnExists('customer_support_tickets', 'reply_text')) {
            $this->db->query("ALTER TABLE customer_support_tickets ADD COLUMN reply_text TEXT NULL AFTER message_text");
        }
        if (!$this->columnExists('customer_support_tickets', 'replied_by')) {
            $this->db->query("ALTER TABLE customer_support_tickets ADD COLUMN replied_by VARCHAR(120) NULL AFTER reply_text");
        }
        if (!$this->columnExists('customer_support_tickets', 'replied_at')) {
            $this->db->query("ALTER TABLE customer_support_tickets ADD COLUMN replied_at DATETIME NULL AFTER replied_by");
        }

        if ($requestMethod === 'GET') {
            $statusFilter = isset($_GET['status']) ? strtoupper(trim((string) $_GET['status'])) : '';
            $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
            $where = array('1=1');
            if ($statusFilter !== '' && $statusFilter !== 'ALL' && in_array($statusFilter, array('NEW', 'IN_PROGRESS', 'REPLIED', 'RESOLVED', 'CLOSED'), true)) {
                $where[] = "t.status='" . $this->db->real_escape_string($statusFilter) . "'";
            }
            if ($q !== '') {
                $qEsc = $this->db->real_escape_string($q);
                $where[] = "(t.ticket_code LIKE '%{$qEsc}%' OR t.full_name LIKE '%{$qEsc}%' OR t.email LIKE '%{$qEsc}%' OR t.phone LIKE '%{$qEsc}%' OR t.subject LIKE '%{$qEsc}%' OR t.message_text LIKE '%{$qEsc}%')";
            }
            $whereSql = implode(' AND ', $where);
            $tickets = $this->rows("SELECT t.id, t.ticket_code, t.user_id, t.full_name, t.email, t.phone, t.category_code,
                    COALESCE(c.category_name, t.category_code) AS category_name,
                    t.subject, t.message_text, t.reply_text, t.replied_by, t.replied_at,
                    t.status, t.priority, t.created_at, t.updated_at
                FROM customer_support_tickets t
                LEFT JOIN customer_support_categories c ON c.category_code = t.category_code
                WHERE {$whereSql}
                ORDER BY FIELD(t.status,'NEW','IN_PROGRESS','REPLIED','RESOLVED','CLOSED'), t.created_at DESC, t.id DESC
                LIMIT 200");
            foreach ($tickets as $idx => $row) {
                $tickets[$idx]['id'] = (int) $row['id'];
                $tickets[$idx]['user_id'] = $row['user_id'] !== null ? (int) $row['user_id'] : null;
            }
            $summaryRows = $this->rows("SELECT status, COUNT(*) total FROM customer_support_tickets GROUP BY status");
            $summary = array('total' => 0, 'new' => 0, 'in_progress' => 0, 'replied' => 0, 'resolved' => 0);
            foreach ($summaryRows as $sr) {
                $cnt = (int) $sr['total'];
                $summary['total'] += $cnt;
                $st = strtoupper((string) $sr['status']);
                if ($st === 'NEW') $summary['new'] += $cnt;
                elseif ($st === 'IN_PROGRESS') $summary['in_progress'] += $cnt;
                elseif ($st === 'REPLIED') $summary['replied'] += $cnt;
                elseif ($st === 'RESOLVED' || $st === 'CLOSED') $summary['resolved'] += $cnt;
            }
            jsonResponse(array('success' => true, 'data' => $tickets, 'summary' => $summary));
        }

        if ($requestMethod === 'POST' || $requestMethod === 'PUT') {
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body)) $body = array();
            $id = isset($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
            $replyText = isset($body['reply_text']) ? trim((string) $body['reply_text']) : '';
            $nextStatus = isset($body['status']) ? strtoupper(trim((string) $body['status'])) : 'REPLIED';
            if ($id <= 0) {
                jsonResponse(array('success' => false, 'message' => 'Thiếu mã yêu cầu hỗ trợ cần phản hồi.'), 422);
            }
            if (!in_array($nextStatus, array('NEW', 'IN_PROGRESS', 'REPLIED', 'RESOLVED', 'CLOSED'), true)) {
                $nextStatus = 'REPLIED';
            }
            if ($replyText === '' && in_array($nextStatus, array('REPLIED', 'RESOLVED'), true)) {
                jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập nội dung phản hồi gửi đến khách hàng.'), 422);
            }
            $actorName = trim(isset($user['full_name']) && $user['full_name'] !== '' ? (string) $user['full_name'] : (isset($user['username']) ? (string) $user['username'] : 'Bộ phận Marketing'));
            $replyEsc = $this->db->real_escape_string($replyText);
            $actorEsc = $this->db->real_escape_string($actorName);
            $statusEsc = $this->db->real_escape_string($nextStatus);

            if ($replyText !== '') {
                $ok = $this->db->query("UPDATE customer_support_tickets SET reply_text='{$replyEsc}', replied_by='{$actorEsc}', replied_at=NOW(), status='{$statusEsc}', updated_at=NOW() WHERE id={$id} LIMIT 1");
            } else {
                $ok = $this->db->query("UPDATE customer_support_tickets SET status='{$statusEsc}', updated_at=NOW() WHERE id={$id} LIMIT 1");
            }
            if (!$ok) {
                jsonResponse(array('success' => false, 'message' => 'Không thể lưu phản hồi hỗ trợ: ' . $this->db->error), 500);
            }
            // Mark related TMS notification as expired so Marketing bell count updates cleanly
            $notifCheck = $this->db->query("SHOW TABLES LIKE 'tms_notifications'");
            if ($notifCheck && $notifCheck->num_rows > 0 && in_array($nextStatus, array('REPLIED', 'RESOLVED', 'CLOSED'), true)) {
                $this->db->query("UPDATE tms_notifications SET expires_at=NOW() WHERE entity_type='customer_support_ticket' AND entity_id={$id} AND expires_at IS NULL");
            }
            jsonResponse(array('success' => true, 'message' => 'Đã gửi phản hồi hỗ trợ đến khách hàng thành công.'));
        }

        jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405);
    }

    private function reportDate($value,$fallback)
    {
        $value=trim((string)$value);if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return $fallback;
        $parts=explode('-',$value);return checkdate((int)$parts[1],(int)$parts[2],(int)$parts[0])?$value:$fallback;
    }
}
