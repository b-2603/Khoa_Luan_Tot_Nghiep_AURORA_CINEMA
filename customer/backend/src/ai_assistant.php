<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/backend/src/ai_assistant.php
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, booking_seats, showtimes, movies, cinemas, theaters, screens, seats
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

// Aurora customer assistant. This file is loaded by public/api.php and keeps
// all assistant state in aurora_db. No external AI key or seed catalogue is
// required: recommendations are built from the live movie/showtime tables.

function aurora_ai_log_db_failure($context, $db) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_log_db_failure()
    if (!function_exists('error_log')) return;
    $errno = isset($db->errno) ? (int)$db->errno : 0;
    error_log('[Aurora assistant] '.$context.' failed (database errno '.$errno.').');
}

function aurora_ai_text_length($value) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_text_length()
    $value = (string)$value;
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function aurora_ai_json_for_storage($value, $maxBytes) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_json_for_storage()
    $json = json_encode($value);
    if (!is_string($json) || strlen($json) > (int)$maxBytes) return false;
    return $json;
}

function aurora_ai_database_encoding($db) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_database_encoding()
    static $encoding = null;
    if ($encoding !== null) return $encoding;
    $supportsUtf8mb4 = false;
    $result = $db->query("SHOW CHARACTER SET LIKE 'utf8mb4'");
    if ($result) {
        $supportsUtf8mb4 = $result->num_rows > 0;
        $result->free();
    }
    $encoding = $supportsUtf8mb4
        ? array('charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci')
        : array('charset'=>'utf8','collation'=>'utf8_unicode_ci');
    return $encoding;
}

function aurora_ai_ensure_utf8mb4_table($db, $table) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_ensure_utf8mb4_table()
    if (!preg_match('/^[a-z0-9_]+$/', $table)) return false;
    $encoding = aurora_ai_database_encoding($db);
    $safeTable = $db->real_escape_string($table);
    $status = $db->query("SELECT TABLE_COLLATION AS Collation FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$safeTable}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `information_schema`
    if (!$status || !($row = $status->fetch_assoc())) return false;
    $collation = isset($row['Collation']) ? strtolower((string)$row['Collation']) : '';
    if ($collation === strtolower($encoding['collation'])) return true;
    return (bool)$db->query("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET {$encoding['charset']} COLLATE {$encoding['collation']}");
}

function aurora_ai_ensure_client_message_schema($db) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_ensure_client_message_schema()
    $columns = $db->query("SHOW COLUMNS FROM customer_ai_messages LIKE 'client_message_id'");
    if (!$columns) return false;
    if (!$columns->num_rows && !$db->query("ALTER TABLE customer_ai_messages ADD COLUMN client_message_id VARCHAR(80) NULL AFTER conversation_id")) return false;

    $indexes = $db->query('SHOW INDEX FROM customer_ai_messages');
    if (!$indexes) return false;
    $hasIndex = false;
    while ($index = $indexes->fetch_assoc()) {
        if (isset($index['Key_name']) && $index['Key_name'] === 'uq_ai_message_client') { $hasIndex = true; break; }
    }
    if (!$hasIndex && !$db->query('ALTER TABLE customer_ai_messages ADD UNIQUE KEY uq_ai_message_client (conversation_id,sender,client_message_id)')) return false;
    return true;
}

function aurora_ai_ensure_schema($db) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_ensure_schema()
    $encoding = aurora_ai_database_encoding($db);$charset=$encoding['charset'];$collation=$encoding['collation'];
    if (method_exists($db, 'set_charset')) $db->set_charset($charset);
    $queries = array(
        "CREATE TABLE IF NOT EXISTS customer_ai_profiles (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            onboarding_status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
            onboarding_step TINYINT UNSIGNED NOT NULL DEFAULT 0,
            preferred_genres VARCHAR(255) NULL,
            first_seen_at DATETIME NOT NULL,
            last_seen_at DATETIME NOT NULL,
            onboarding_completed_at DATETIME NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_ai_profile_onboarding (onboarding_status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}",
        "CREATE TABLE IF NOT EXISTS customer_ai_conversations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            conversation_key VARCHAR(64) NOT NULL,
            session_key VARCHAR(128) NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            language VARCHAR(5) NOT NULL DEFAULT 'vi',
            status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            last_message_at DATETIME NULL,
            UNIQUE KEY uq_ai_conversation_key (conversation_key),
            KEY idx_ai_conversation_user (user_id, updated_at),
            KEY idx_ai_conversation_session (session_key, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}",
        "CREATE TABLE IF NOT EXISTS customer_ai_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            conversation_id BIGINT UNSIGNED NOT NULL,
            client_message_id VARCHAR(80) NULL,
            sender VARCHAR(20) NOT NULL,
            message_text TEXT NOT NULL,
            intent VARCHAR(50) NULL,
            metadata_json TEXT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_ai_message_client (conversation_id, sender, client_message_id),
            KEY idx_ai_message_conversation (conversation_id, id),
            KEY idx_ai_message_intent (intent, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}",
        "CREATE TABLE IF NOT EXISTS customer_ai_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            session_key VARCHAR(128) NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(40) NOT NULL,
            step_key VARCHAR(60) NULL,
            metadata_json TEXT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_ai_event_user (user_id, created_at),
            KEY idx_ai_event_type (event_type, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}"
    );
    foreach ($queries as $query) if (!$db->query($query)) return false;
    if (!aurora_ai_ensure_client_message_schema($db)) return false;
    $tables = array('customer_ai_profiles','customer_ai_conversations','customer_ai_messages','customer_ai_events');
    foreach ($tables as $table) if (!aurora_ai_ensure_utf8mb4_table($db, $table)) return false;
    return true;
}

function aurora_mascot_ensure_schema($db) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_ensure_schema()
    $encoding = aurora_ai_database_encoding($db);$charset=$encoding['charset'];$collation=$encoding['collation'];
    if (method_exists($db, 'set_charset')) $db->set_charset($charset);
    $queries = array(
        "CREATE TABLE IF NOT EXISTS mascot_3d_config (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            config_key VARCHAR(60) NOT NULL,
            config_value TEXT NOT NULL,
            label VARCHAR(120) NOT NULL,
            updated_by BIGINT UNSIGNED NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_mascot_config_key (config_key)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}",
        "CREATE TABLE IF NOT EXISTS mascot_3d_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            session_key VARCHAR(128) NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(50) NOT NULL,
            expression VARCHAR(30) NULL,
            pose VARCHAR(30) NULL,
            page_context VARCHAR(80) NULL,
            metadata_json TEXT NULL,
            ip_hash CHAR(64) NULL,
            created_at DATETIME NOT NULL,
            KEY idx_mascot_event_user (user_id, created_at),
            KEY idx_mascot_event_type (event_type, created_at),
            KEY idx_mascot_event_session (session_key, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}",
        "CREATE TABLE IF NOT EXISTS mascot_3d_daily_stats (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            stat_date DATE NOT NULL,
            total_interactions INT UNSIGNED NOT NULL DEFAULT 0,
            unique_users INT UNSIGNED NOT NULL DEFAULT 0,
            chat_opens INT UNSIGNED NOT NULL DEFAULT 0,
            most_popular_expression VARCHAR(30) NULL,
            most_popular_pose VARCHAR(30) NULL,
            avg_session_duration_sec DECIMAL(8,2) NULL,
            computed_at DATETIME NOT NULL,
            UNIQUE KEY uq_mascot_stat_date (stat_date)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}"
    );
    foreach ($queries as $query) if (!$db->query($query)) return false;
    $tables = array('mascot_3d_config','mascot_3d_events','mascot_3d_daily_stats');
    foreach ($tables as $table) if (!aurora_ai_ensure_utf8mb4_table($db, $table)) return false;
    $now=$db->real_escape_string(aurora_vietnam_now());
    $seed="INSERT IGNORE INTO mascot_3d_config(config_key,config_value,label,updated_at) VALUES
        ('body_color','#F7D25E','Màu thân vàng Aurora','{$now}'),
        ('accent_color','#0F1B3D','Màu xanh navy nhận diện','{$now}'),
        ('cheek_color','#FFB8C6','Màu má hồng','{$now}'),
        ('eye_color','#1A1A3A','Màu mắt','{$now}'),
        ('scarf_color','#0F1B3D','Màu khăn choàng phim','{$now}'),
        ('film_color','#2C3E6A','Màu cuộn phim','{$now}'),
        ('mascot_name','Aurora','Tên linh vật','{$now}'),
        ('mascot_slogan','Cùng bạn tận hưởng mọi khoảnh khắc điện ảnh!','Slogan linh vật','{$now}'),
        ('idle_animation','float','Chuyển động khi nghỉ','{$now}'),
        ('enable_shadow','1','Hiển thị bóng đổ','{$now}'),
        ('enable_particles','1','Hiển thị hạt sáng','{$now}'),
        ('scale_factor','1.0','Tỷ lệ kích thước','{$now}'),
        ('ambient_light','0.6','Cường độ ánh sáng','{$now}'),
        ('point_light_x','5','Vị trí X đèn điểm','{$now}'),
        ('point_light_y','10','Vị trí Y đèn điểm','{$now}'),
        ('point_light_z','8','Vị trí Z đèn điểm','{$now}'),
        ('engine','AURORA_CINEMATIC_RIG_V3','Bộ máy chuyển động','{$now}'),
        ('engine_version','3.0.0','Phiên bản bộ máy','{$now}'),
        ('asset_root','/assets/aurora-assistant','Thư mục tài nguyên','{$now}'),
        ('asset_version','3','Phiên bản tài nguyên','{$now}'),
        ('config_schema_version','2','Phiên bản cấu hình','{$now}')";
    return (bool)$db->query($seed);
}

function aurora_mascot_config_payload($db) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_config_payload()
    $config=array();
    $rows=$db->query('SELECT config_key,config_value FROM mascot_3d_config ORDER BY id'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `mascot_3d_config`
    if($rows)while($row=$rows->fetch_assoc())$config[$row['config_key']]=$row['config_value'];
    // Stable public metadata is additive; existing flat snake_case config keys remain unchanged.
    if(!isset($config['engine']))$config['engine']='AURORA_CINEMATIC_RIG_V3';
    if(!isset($config['engine_version']))$config['engine_version']='3.0.0';
    if(!isset($config['asset_root']))$config['asset_root']='/assets/aurora-assistant';
    if(!isset($config['asset_version']))$config['asset_version']='3';
    if(!isset($config['config_schema_version']))$config['config_schema_version']='2';
    return $config;
}

function aurora_mascot_require_admin($db) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_require_admin()
    $sessionUser=isset($_SESSION['tms_user'])&&is_array($_SESSION['tms_user'])?$_SESSION['tms_user']:array();
    $userId=isset($sessionUser['id'])?(int)$sessionUser['id']:aurora_user_id();
    if($userId<1)aurora_response(array('message'=>'Vui lòng đăng nhập tài khoản quản trị TMS.'),401);
    $row=$db->query('SELECT id,role,status FROM users WHERE id='.(int)$userId.' LIMIT 1'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
    $user=$row?$row->fetch_assoc():null;
    if(!$user||$user['status']!=='active'||!in_array($user['role'],array('super_admin','admin'),true))aurora_response(array('message'=>'Chỉ Admin Tổng được truy cập chức năng quản trị linh vật.'),403);
    return (int)$user['id'];
}

function aurora_mascot_clean_enum($value, $allowed, $maxLength) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_clean_enum()
    $value = strtolower(trim((string)$value));
    if ($value === '') return '';
    if (aurora_ai_text_length($value) > (int)$maxLength || !in_array($value, $allowed, true)) return false;
    return $value;
}

function aurora_mascot_clean_context($value, $maxLength) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_clean_context()
    $value = trim((string)$value);
    if ($value === '') return '';
    if (aurora_ai_text_length($value) > (int)$maxLength) return false;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/\-]*$/', $value)) return false;
    return $value;
}

function aurora_mascot_payload_is_valid($body) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_payload_is_valid()
    return is_array($body) && aurora_ai_json_for_storage($body, 4096) !== false;
}

function aurora_mascot_take_event_rate_slot() { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_take_event_rate_slot()
    $now = time();
    $windowSeconds = 60;
    $limit = 60;
    $state = isset($_SESSION['aurora_mascot_event_rate']) && is_array($_SESSION['aurora_mascot_event_rate'])
        ? $_SESSION['aurora_mascot_event_rate'] : array();
    $startedAt = isset($state['started_at']) ? (int)$state['started_at'] : 0;
    $count = isset($state['count']) ? (int)$state['count'] : 0;
    if ($startedAt <= 0 || ($now - $startedAt) >= $windowSeconds || ($now - $startedAt) < 0) {
        $startedAt = $now;
        $count = 0;
    }
    if ($count >= $limit) return false;
    $_SESSION['aurora_mascot_event_rate'] = array('started_at'=>$startedAt,'count'=>$count+1);
    return true;
}

function aurora_mascot_log_event($db,$userId,$eventType,$expression,$pose,$pageContext,$metadata) { // Hàm Backend xử lý nghiệp vụ: aurora_mascot_log_event()
    $session=$db->real_escape_string(aurora_ai_session_key());
    $type=$db->real_escape_string(aurora_ai_clean_text(strtoupper($eventType),50));
    $expression=$db->real_escape_string(aurora_ai_clean_text($expression,30));
    $pose=$db->real_escape_string(aurora_ai_clean_text($pose,30));
    $page=$db->real_escape_string(aurora_ai_clean_text($pageContext,80));
    $jsonValue=aurora_ai_json_for_storage($metadata,4096);
    if($jsonValue===false)return false;
    $json=$db->real_escape_string($jsonValue);
    $ip=isset($_SERVER['REMOTE_ADDR'])?(string)$_SERVER['REMOTE_ADDR']:'';
    $ipHash=$db->real_escape_string(hash('sha256','aurora-mascot|'.$ip));
    $now=$db->real_escape_string(aurora_vietnam_now());
    return $db->query("INSERT INTO mascot_3d_events(session_key,user_id,event_type,expression,pose,page_context,metadata_json,ip_hash,created_at) VALUES('{$session}',".($userId>0?(int)$userId:'NULL').",'{$type}','{$expression}','{$pose}','{$page}','{$json}','{$ipHash}','{$now}')"); // Thêm bản ghi mới (INSERT) vào bảng `mascot_3d_events`
}

function aurora_ai_session_key() { // Hàm Backend xử lý nghiệp vụ: aurora_ai_session_key()
    $id = session_id();
    return $id !== '' ? substr($id, 0, 128) : 'guest';
}

function aurora_ai_clean_text($value, $maxLength) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_clean_text()
    $value = trim((string)$value);
    if (function_exists('mb_substr')) return mb_substr($value, 0, $maxLength, 'UTF-8');
    return substr($value, 0, $maxLength);
}

function aurora_ai_lower($value) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_lower()
    return function_exists('mb_strtolower') ? mb_strtolower((string)$value, 'UTF-8') : strtolower((string)$value);
}

function aurora_ai_search_text($value) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_search_text()
    $value=aurora_ai_lower($value);
    $value=strtr($value,array(
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'
    ));
    $value=preg_replace('/[^a-z0-9]+/',' ',$value);
    return trim(preg_replace('/\s+/',' ',$value));
}

function aurora_ai_has_any($text, $needles) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_has_any()
    foreach ($needles as $needle) if (strpos($text, $needle) !== false) return true;
    return false;
}

function aurora_ai_date_bounds($date) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_date_bounds()
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) return false;
    $parts=explode('-', $date);
    if (!checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) return false;
    $start=new DateTime($date.' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh'));
    $end=clone $start;
    $end->modify('+1 day');
    return array($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'));
}

function aurora_ai_showtime_date($message) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_showtime_date()
    $zone=new DateTimeZone('Asia/Ho_Chi_Minh');
    $today=new DateTime(aurora_vietnam_now(), $zone);
    $search=aurora_ai_search_text($message);
    if (aurora_ai_has_any($search, array('ngay mai','tomorrow'))) {
        $today->modify('+1 day');
        return $today->format('Y-m-d');
    }
    if (aurora_ai_has_any($search, array('hom nay','today'))) return $today->format('Y-m-d');
    if (!preg_match('/\b(\d{1,2})[\/.-](\d{1,2})(?:[\/.-](\d{2,4}))?\b/', (string)$message, $matches)) return null;
    $day=(int)$matches[1];
    $month=(int)$matches[2];
    $year=isset($matches[3])?(int)$matches[3]:(int)$today->format('Y');
    if (isset($matches[3]) && $year<100) $year+=($year>=70?1900:2000);
    if (!checkdate($month, $day, $year)) return null;
    $date=sprintf('%04d-%02d-%02d', $year, $month, $day);
    if (!isset($matches[3]) && $date<$today->format('Y-m-d')) $date=sprintf('%04d-%02d-%02d', $year+1, $month, $day);
    return $date;
}

function aurora_ai_room_availability($db,$message) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_room_availability()
    $search=aurora_ai_search_text($message);
    if(!preg_match('/\b(?:phong|room|screen)(?:\s+chieu)?(?:\s+so)?\s*0*(\d{1,2})\b/',$search,$roomMatch))return array('status'=>'NEED_ROOM');
    $roomNumber=(int)$roomMatch[1];
    $theaterSearch=preg_replace('/\bquan\s+(\d+)\b/','q$1',$search);
    $theaterSearch=preg_replace('/\bq\s+(\d+)\b/','q$1',$theaterSearch);
    $hasTheaterHint=preg_match('/\b(?:aurora|quan\s+\d+|q\s*\d+|landmark|rap|cinema|theater)\b/',$search)===1;
    if(function_exists('aurora_ensure_seat_holds')&&!aurora_ensure_seat_holds($db)){
        aurora_ai_log_db_failure('assistant room seat-hold schema',$db);
        aurora_response(array('message'=>'Không thể kiểm tra tình trạng ghế lúc này.'),500);
    }
    if(function_exists('aurora_ensure_showtime_seat_locks')&&!aurora_ensure_showtime_seat_locks($db)){
        aurora_ai_log_db_failure('assistant room seat-lock schema',$db);
        aurora_response(array('message'=>'Không thể kiểm tra tình trạng ghế lúc này.'),500);
    }
    $screenResult=$db->query('SELECT s.id,s.name screen_name,s.total_seats,t.name theater_name FROM screens s INNER JOIN theaters t ON t.id=s.theater_id ORDER BY t.name,s.name'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
    if(!$screenResult){
        aurora_ai_log_db_failure('assistant room lookup',$db);
        aurora_response(array('message'=>'Không thể tra cứu phòng chiếu lúc này.'),500);
    }
    $roomMatches=array();$locatedMatches=array();
    while($screen=$screenResult->fetch_assoc()){
        $screenName=aurora_ai_search_text($screen['screen_name']);
        if(!preg_match('/\b(?:phong|room|screen)(?:\s+so)?\s*0*(\d{1,2})\b/',$screenName,$screenMatch)||(int)$screenMatch[1]!==$roomNumber)continue;
        $screen['id']=(int)$screen['id'];$screen['total_seats']=(int)$screen['total_seats'];
        $roomMatches[]=$screen;
        $theaterName=aurora_ai_search_text($screen['theater_name']);
        $theaterName=preg_replace('/\bquan\s+(\d+)\b/','q$1',$theaterName);
        $theaterName=preg_replace('/\bq\s+(\d+)\b/','q$1',$theaterName);
        if($theaterName!==''&&strpos($theaterSearch,$theaterName)!==false)$locatedMatches[]=$screen;
    }
    $screenResult->free();
    if($hasTheaterHint)$roomMatches=$locatedMatches;
    if(!count($roomMatches))return array('status'=>'NOT_FOUND','roomNumber'=>$roomNumber);
    if(count($roomMatches)>1){
        $options=array();
        foreach($roomMatches as $screen)$options[]=$screen['theater_name'].' - '.$screen['screen_name'];
        return array('status'=>'AMBIGUOUS','roomNumber'=>$roomNumber,'options'=>$options);
    }
    $screen=$roomMatches[0];
    $now=$db->real_escape_string(aurora_vietnam_now());$screenId=(int)$screen['id'];
    $sql="SELECT st.id,st.starts_at,m.title movie_title,
        (SELECT COUNT(*) FROM seats room_seat WHERE room_seat.screen_id=s.id) total_seats,
        (SELECT COUNT(*) FROM seats room_seat WHERE room_seat.screen_id=s.id
            AND NOT EXISTS (SELECT 1 FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE bs.seat_id=room_seat.id AND b.showtime_id=st.id AND b.status NOT IN ('CANCELLED','EXPIRED'))
            AND NOT EXISTS (SELECT 1 FROM seat_holds h WHERE h.seat_id=room_seat.id AND h.showtime_id=st.id AND h.expires_at > '".$now."')
            AND NOT EXISTS (SELECT 1 FROM tms_showtime_seat_locks sl WHERE sl.seat_id=room_seat.id AND sl.showtime_id=st.id)) available_seats
        FROM showtimes st INNER JOIN screens s ON s.id=st.screen_id INNER JOIN movies m ON m.id=st.movie_id
        WHERE st.screen_id={$screenId} AND st.status='OPEN' AND st.starts_at > '".$now."' ORDER BY st.starts_at LIMIT 1";
    $showtimeResult=$db->query($sql);
    if(!$showtimeResult){
        aurora_ai_log_db_failure('assistant room availability query',$db);
        aurora_response(array('message'=>'Không thể kiểm tra số ghế còn trống lúc này.'),500);
    }
    if(!$showtimeResult->num_rows)return array('status'=>'NO_SHOWTIME','screenName'=>$screen['screen_name'],'theaterName'=>$screen['theater_name'],'totalSeats'=>$screen['total_seats']);
    $showtime=$showtimeResult->fetch_assoc();$showtimeResult->free();
    $totalSeats=(int)$showtime['total_seats'];
    if($totalSeats<1)return array('status'=>'MISSING_SEAT_MAP','screenName'=>$screen['screen_name'],'theaterName'=>$screen['theater_name']);
    return array('status'=>'AVAILABLE','screenName'=>$screen['screen_name'],'theaterName'=>$screen['theater_name'],'totalSeats'=>$totalSeats,'availableSeats'=>(int)$showtime['available_seats'],'startsAt'=>$showtime['starts_at'],'movieTitle'=>$showtime['movie_title']);
}

function aurora_ai_detect($message) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_detect()
    $text = aurora_ai_search_text($message);
    $genres = array(
        'Hành động' => array('hanh dong','action','sieu anh hung'),
        'Kinh dị' => array('kinh di','horror','ma ','rung ron'),
        'Hoạt hình' => array('hoat hinh','animation','anime','thieu nhi'),
        'Hài' => array('phim hai','comedy','vui nhon'),
        'Tình cảm' => array('tinh cam','romance','lang man'),
        'Gia đình' => array('gia dinh','family'),
        'Khoa học viễn tưởng' => array('vien tuong','sci fi','khoa hoc')
    );
    $genre = '';
    foreach ($genres as $name => $keywords) if (aurora_ai_has_any($text, $keywords)) { $genre = $name; break; }
    if (aurora_ai_has_any($text,array('ma ve','ma dat ve','trang thai don','don ve','booking code'))) return array('intent'=>'BOOKING_STATUS','genre'=>$genre);
    if (aurora_ai_has_any($text,array('hoan tien','huy ve','doi ve','doi ghe','bi tru tien','chua co ve','co huy duoc','cancel','refund'))) return array('intent'=>'POLICY_CANCEL','genre'=>$genre);
    if (aurora_ai_has_any($text,array('bao nhieu ghe','so ghe','ghe trong','ghe con','cho trong','suc chua','room capacity','seat capacity','available seats','seats left','how many seats'))) return array('intent'=>'ROOM_AVAILABILITY','genre'=>$genre);
    if (aurora_ai_has_any($text,array('bap nuoc','combo','do an','nuoc ngot','bap rang','popcorn','an uong','thuc an','do uong','f b'))) return array('intent'=>'CONCESSION','genre'=>$genre);
    if (aurora_ai_has_any($text,array('vietqr','sepay','vnpay','chuyen khoan','quet ma','momo','giu ghe','thanh toan','in ve','ve dien tu','ve qr'))) return array('intent'=>'PAYMENT','genre'=>$genre);
    if (aurora_ai_has_any($text,array('do tuoi','t13','t16','t18','tre em','phan loai tuoi','bao nhieu tuoi','age rating'))) return array('intent'=>'AGE_POLICY','genre'=>$genre);
    if (aurora_ai_has_any($text,array('suat chieu','lich chieu','showtime','may gio','chieu luc','chieu vao','se chieu','chieu ngay','phong chieu','phong nao','room','screen','ngay mai','hom nay','tomorrow','today'))) return array('intent'=>'SHOWTIME','genre'=>$genre);
    if (aurora_ai_has_any($text,array('gioi thieu phim','gioi thieu ve phim','noi dung phim','thong tin phim','phim nay','about movie'))) return array('intent'=>'MOVIE_INFO','genre'=>$genre);
    if (aurora_ai_has_any($text,array('gia ve','ticket price','bao nhieu tien','gia bao nhieu'))) return array('intent'=>'TICKET_PRICE','genre'=>$genre);
    if (aurora_ai_has_any($text,array('uu dai','khuyen mai','voucher','promotion','ma giam','giam gia'))) return array('intent'=>'PROMOTION','genre'=>$genre);
    if (aurora_ai_has_any($text,array('thanh vien','diem thuong','membership','tich diem','hang the','vvip'))) return array('intent'=>'MEMBERSHIP','genre'=>$genre);
    if ($genre !== '' || aurora_ai_has_any($text,array('phim gi','goi y phim','tu van phim','recommend','xem gi','phim hay','phim dang chieu','phim sap chieu','phim dac biet','co phim','danh sach phim','phim moi','phim hot','hen ho','nguoi yeu','cuoi tuan'))) return array('intent'=>'MOVIE_RECOMMENDATION','genre'=>$genre);
    if (strpos(' '.$text.' ',' rap ')!==false || aurora_ai_has_any($text,array('dia chi rap','rap o dau','cum rap','rap nao','chi nhanh','mo cua','gio mo cua','theater','cinema'))) return array('intent'=>'THEATER','genre'=>$genre);
    if (aurora_ai_has_any($text,array('ghe','seat','vi tri dep'))) return array('intent'=>'SEAT','genre'=>$genre);
    if (aurora_ai_has_any($text,array('dat ve','booking','mua ve','cach dat'))) return array('intent'=>'BOOKING','genre'=>$genre);
    if (preg_match('/^(xin chao|hello|hi|chao ban|chao|alo)(\s|$|[!,.])/',$text)) return array('intent'=>'GREETING','genre'=>$genre);
    if (aurora_ai_has_any($text,array('ho tro','lien he','khieu nai','phan anh','nhan vien','hotline'))) return array('intent'=>'SUPPORT','genre'=>$genre);
    return array('intent'=>'FALLBACK','genre'=>$genre);
}

function aurora_ai_movie_showtimes($db,$movieId,$limit,$date='') { // Hàm Backend xử lý nghiệp vụ: aurora_ai_movie_showtimes()
    $limit=max(1,min(8,(int)$limit));$nowValue=aurora_vietnam_now();$now=$db->real_escape_string($nowValue);$items=array();
    $timeFilter="st.starts_at>'{$now}'";
    if($date!==''){
        $bounds=aurora_ai_date_bounds($date);
        if($bounds===false)return array();
        $start=$date===substr($nowValue,0,10)?$now:$db->real_escape_string($bounds[0]);
        $end=$db->real_escape_string($bounds[1]);
        $timeFilter="st.starts_at>='{$start}' AND st.starts_at<'{$end}'";
    }
    $result=$db->query("SELECT st.id,st.starts_at,st.ticket_price,sc.name screen_name,t.id theater_id,t.name theater_name,t.address theater_address FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN theaters t ON t.id=sc.theater_id WHERE st.movie_id=".(int)$movieId." AND UPPER(COALESCE(st.status,''))='OPEN' AND {$timeFilter} ORDER BY st.starts_at ASC LIMIT {$limit}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
    if($result)while($row=$result->fetch_assoc())$items[]=array('id'=>(int)$row['id'],'startsAt'=>$row['starts_at'],'price'=>(float)$row['ticket_price'],'screenName'=>$row['screen_name'],'theaterId'=>(int)$row['theater_id'],'theaterName'=>$row['theater_name'],'theaterAddress'=>$row['theater_address']);
    return $items;
}

function aurora_ai_find_movie($db,$message) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_find_movie() — hỗ trợ tìm gần đúng (fuzzy) kể cả gõ thiếu tên hoặc sai chính tả (VD: "avarta" -> "Avatar")
    $messageSearch=aurora_ai_search_text($message);if($messageSearch==='')return null;
    $stop=array('phim','xem','chieu','lich','suat','ve','cho','hoi','cua','nay','kia','hom','ngay','mai','co','khong','luc','may','gio','tai','rap','dau','thong','tin','gioi','thieu','noi','dung','ban','minh','toi','muon','dat','mua','bao','nhieu','tien','gia','phong','ghe','con','trong','the','nao','hay','dang','sap','dac','biet','voi','mot','hai','nam','sau','bay','tam','chin','muoi','qua','lam','nha','nhe','nhi','tu','van','goi','duoc','thi','nhung','cac','chua','sang','trua','toi','dem','vi','tri','dep');
    $qTokens=array();
    foreach(explode(' ',$messageSearch) as $qt){
        if(strlen($qt)>=3&&!in_array($qt,$stop,true))$qTokens[]=$qt;
    }
    $nowFind=$db->real_escape_string(aurora_vietnam_now());
    $result=$db->query("SELECT id,title,description,duration_minutes,age_rating,format,genre,poster_url,status,release_date,is_hot FROM movies WHERE UPPER(COALESCE(status,'')) NOT IN ('ENDED','LOCKED') AND (UPPER(COALESCE(status,'')) NOT IN ('','DRAFT') OR EXISTS (SELECT 1 FROM showtimes st WHERE st.movie_id=movies.id AND UPPER(COALESCE(st.status,''))='OPEN' AND st.starts_at>'{$nowFind}')) ORDER BY CHAR_LENGTH(title) DESC,id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movies` (bao gồm cả phim đã mở suất chiếu OPEN)
    $best=null;$bestScore=0;
    if($result)while($row=$result->fetch_assoc()){
        $title=aurora_ai_search_text($row['title']);$score=0;
        if($title!==''&&strpos($messageSearch,$title)!==false){
            $score=120+strlen($title);
        } elseif(count($qTokens)) {
            $tTokens=array();
            foreach(explode(' ',$title) as $tt){
                if(strlen($tt)>=3&&!in_array($tt,$stop,true))$tTokens[]=$tt;
            }
            $matchedTitleTokens=array();
            foreach($qTokens as $qt){
                $bestTokenScore=0;$bestTT='';
                foreach($tTokens as $tt){
                    if(isset($matchedTitleTokens[$tt]))continue;
                    if($qt===$tt){
                        $s=12+strlen($tt);
                        if($s>$bestTokenScore){$bestTokenScore=$s;$bestTT=$tt;}
                    } elseif(strlen($qt)>=4&&strpos($tt,$qt)===0){
                        $s=9+strlen($qt);
                        if($s>$bestTokenScore){$bestTokenScore=$s;$bestTT=$tt;}
                    } elseif(strlen($qt)>=4&&strlen($tt)>=4){
                        $dist=levenshtein($qt,$tt);
                        $maxDist=(strlen($qt)>=6&&strlen($tt)>=6)?2:1;
                        // Bắt lỗi đảo chữ cái cạnh nhau (VD: avarta <-> avatar, vemon <-> venom)
                        if($dist<=2&&strlen($qt)===strlen($tt)&&strlen($qt)>=5){
                            $a=str_split($qt);$b=str_split($tt);sort($a);sort($b);
                            if($a===$b)$dist=1;
                        }
                        if($dist<=$maxDist){
                            $s=13-($dist*3);
                            if($s>$bestTokenScore){$bestTokenScore=$s;$bestTT=$tt;}
                        }
                    }
                }
                if($bestTokenScore>0){$score+=$bestTokenScore;$matchedTitleTokens[$bestTT]=true;}
            }
        }
        if($score>$bestScore&&$score>=8){$best=$row;$bestScore=$score;}
    }
    if(!$best)return null;
    $now=$db->real_escape_string(aurora_vietnam_now());$id=(int)$best['id'];
    $summary=$db->query("SELECT COUNT(*) upcoming_showtime_count,MIN(starts_at) next_showtime,MIN(ticket_price) min_ticket_price FROM showtimes WHERE movie_id={$id} AND status='OPEN' AND starts_at>'{$now}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
    $stats=$summary?$summary->fetch_assoc():array('upcoming_showtime_count'=>0,'next_showtime'=>null,'min_ticket_price'=>null);
    $best['upcoming_showtime_count']=(int)$stats['upcoming_showtime_count'];$best['next_showtime']=$stats['next_showtime'];$best['min_ticket_price']=$stats['min_ticket_price'];
    $theaterResult=$db->query("SELECT COUNT(DISTINCT sc.theater_id) total FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.movie_id={$id} AND st.status='OPEN' AND st.starts_at>'{$now}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
    $theaterStats=$theaterResult?$theaterResult->fetch_assoc():array('total'=>0);$best['theater_count']=(int)$theaterStats['total'];
    $payload=aurora_ai_movie_payload($best);$payload['nextShowtimes']=aurora_ai_movie_showtimes($db,$id,4);return $payload;
}

function aurora_ai_faq_match($db,$message) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_faq_match()
    $search=aurora_ai_search_text($message);$tokens=explode(' ',$search);$stop=array('toi','minh','ban','cho','hoi','cach','lam','the','nao','la','gi','duoc','khong','ve');$best=null;$bestScore=0;
    $result=$db->query("SELECT category_code,question,answer_text FROM customer_support_faqs WHERE is_active=1 ORDER BY sort_order,id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_support_faqs`
    if($result)while($row=$result->fetch_assoc()){$candidate=aurora_ai_search_text($row['question'].' '.$row['answer_text']);$score=0;foreach($tokens as $token){if(strlen($token)<3||in_array($token,$stop,true))continue;if(strpos($candidate,$token)!==false)$score+=strlen($token)>=6?3:1;}if($score>$bestScore){$best=$row;$bestScore=$score;}}
    return $bestScore>=2?$best:null;
}

function aurora_ai_movie_payload($row) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_movie_payload()
    return array(
        'id'=>(int)$row['id'], 'title'=>$row['title'], 'description'=>$row['description'],
        'durationMinutes'=>(int)$row['duration_minutes'], 'ageRating'=>aurora_age_rating($row['age_rating']),
        'format'=>$row['format'], 'genre'=>$row['genre'], 'posterUrl'=>$row['poster_url'],
        'status'=>strtoupper(trim((string)$row['status'])), 'releaseDate'=>$row['release_date'],
        'isHot'=>(bool)$row['is_hot'], 'upcomingShowtimeCount'=>(int)$row['upcoming_showtime_count'],
        'nextShowtime'=>$row['next_showtime'],
        'minTicketPrice'=>$row['min_ticket_price'] !== null ? (float)$row['min_ticket_price'] : null,
        'theaterCount'=>(int)$row['theater_count']
    );
}

function aurora_ai_recommendations($db, $genre, $userId) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_recommendations()
    if ($genre === '' && $userId > 0) {
        $history = $db->query("SELECT m.genre,COUNT(*) AS total FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN movies m ON m.id=st.movie_id WHERE b.user_id=".(int)$userId." AND b.status IN ('PAID','CONFIRMED','COMPLETED') AND m.genre IS NOT NULL AND m.genre<>'' GROUP BY m.genre ORDER BY total DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `bookings`
        if ($history && ($historyRow=$history->fetch_assoc())) $genre = $historyRow['genre'];
    }
    $now = $db->real_escape_string(aurora_vietnam_now());
    $where = "UPPER(COALESCE(m.status,'')) NOT IN ('ENDED','LOCKED') AND (UPPER(COALESCE(m.status,'')) IN ('NOW_SHOWING','SPECIAL_SHOWING','COMING_SOON') OR EXISTS (SELECT 1 FROM showtimes st WHERE st.movie_id=m.id AND UPPER(COALESCE(st.status,''))='OPEN' AND st.starts_at>'{$now}'))";
    if ($genre !== '') $where .= " AND LOWER(m.genre) LIKE '%".$db->real_escape_string(aurora_ai_lower($genre))."%'";
    $sql = "SELECT m.id,m.title,m.description,m.duration_minutes,m.age_rating,m.format,m.genre,m.poster_url,m.status,m.release_date,m.is_hot,
        (SELECT COUNT(*) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>'{$now}') AS upcoming_showtime_count,
        (SELECT MIN(st.starts_at) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>'{$now}') AS next_showtime,
        (SELECT MIN(st.ticket_price) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>'{$now}') AS min_ticket_price,
        (SELECT COUNT(DISTINCT s.theater_id) FROM showtimes st INNER JOIN screens s ON s.id=st.screen_id WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>'{$now}') AS theater_count
        FROM movies m WHERE {$where} ORDER BY (upcoming_showtime_count>0) DESC,m.is_hot DESC,m.release_date DESC,m.id DESC LIMIT 3";
    $result = $db->query($sql);
    // If a requested genre has no current movie, still offer the best live titles.
    if ((!$result || !$result->num_rows) && $genre !== '') return aurora_ai_recommendations($db, '', $userId);
    $items = array();
    if ($result) while ($row=$result->fetch_assoc()) { $item=aurora_ai_movie_payload($row);$item['nextShowtimes']=aurora_ai_movie_showtimes($db,$item['id'],3);$items[]=$item; }
    return $items;
}

function aurora_ai_recommendations_for_date($db,$date,$movieId=0) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_recommendations_for_date()
    $bounds=aurora_ai_date_bounds($date);
    if($bounds===false)return array();
    $nowValue=aurora_vietnam_now();
    $start=$date===substr($nowValue,0,10)?$db->real_escape_string($nowValue):$db->real_escape_string($bounds[0]);
    $end=$db->real_escape_string($bounds[1]);
    $movieFilter=(int)$movieId>0?' AND m.id='.(int)$movieId:'';
    $sql="SELECT m.id,m.title,m.description,m.duration_minutes,m.age_rating,m.format,m.genre,m.poster_url,m.status,m.release_date,m.is_hot,
        (SELECT COUNT(*) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}') AS upcoming_showtime_count,
        (SELECT MIN(st.starts_at) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}') AS next_showtime,
        (SELECT MIN(st.ticket_price) FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}') AS min_ticket_price,
        (SELECT COUNT(DISTINCT sc.theater_id) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}') AS theater_count
        FROM movies m WHERE UPPER(COALESCE(m.status,'')) NOT IN ('ENDED','LOCKED') AND EXISTS (SELECT 1 FROM showtimes st WHERE st.movie_id=m.id AND UPPER(COALESCE(st.status,''))='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}'){$movieFilter}
        ORDER BY next_showtime ASC,m.is_hot DESC,m.title ASC LIMIT 50";
    $result=$db->query($sql);
    if(!$result){aurora_ai_log_db_failure('assistant requested-date showtimes query',$db);aurora_response(array('message'=>'Không thể tải lịch chiếu cho ngày bạn chọn.'),500);}
    $items=array();
    while($row=$result->fetch_assoc()){$item=aurora_ai_movie_payload($row);$item['nextShowtimes']=aurora_ai_movie_showtimes($db,$item['id'],8,$date);$items[]=$item;}
    return $items;
}

function aurora_ai_gemini_rag_reply($db, $message, $language) { // Gọi Gemini AI kết hợp dữ liệu sống (RAG) từ aurora_db cho các câu hỏi tự nhiên
    if (!function_exists('curl_init')) return null;
    $apiKey = function_exists('aurora_env') ? trim((string)aurora_env('GEMINI_API_KEY', '')) : '';
    if ($apiKey === '') return null;
    $model = function_exists('aurora_env') ? trim((string)aurora_env('GEMINI_MODEL', 'gemini-flash-lite-latest')) : 'gemini-flash-lite-latest';

    // 1. Lấy ngữ cảnh sống từ aurora_db (chỉ lấy phim đang mở, rạp, giá vé, combo, voucher)
    $movies = array();
    $mRes = $db->query("SELECT title, genre, duration_minutes, age_rating, format, status FROM movies WHERE UPPER(COALESCE(status,'')) NOT IN ('','ENDED','LOCKED','DRAFT') ORDER BY is_hot DESC, id DESC LIMIT 12");
    if ($mRes) while ($r = $mRes->fetch_assoc()) $movies[] = $r['title'].' ('.$r['genre'].', '.$r['duration_minutes'].'p, '.$r['age_rating'].', '.$r['format'].', '.$r['status'].')';

    $theaters = array();
    $tRes = $db->query("SELECT name, address FROM theaters ORDER BY id ASC LIMIT 8");
    if ($tRes) while ($r = $tRes->fetch_assoc()) $theaters[] = $r['name'].' ('.$r['address'].')';

    $combos = array();
    $cRes = $db->query("SELECT name, price FROM products WHERE status='active' ORDER BY price ASC LIMIT 6");
    if ($cRes) while ($r = $cRes->fetch_assoc()) $combos[] = $r['name'].': '.number_format((float)$r['price'],0,',','.').'đ';

    $sysPrompt = "Bạn là Trợ lý AI Aurora của hệ thống rạp chiếu phim AURORA CINEMA. "
        . "Chỉ trả lời dựa trên dữ liệu thực tế bên dưới, tuyệt đối không bịa tên phim, lịch chiếu hay giá vé. "
        . "Trả lời ngắn gọn, thân thiện, rõ ràng (2–4 câu) bằng " . ($language === 'en' ? 'tiếng Anh' : 'tiếng Việt') . ".\n"
        . "- Phim đang mở trên hệ thống: " . (count($movies) ? implode('; ', $movies) : 'Đang cập nhật') . "\n"
        . "- Cụm rạp Aurora: " . (count($theaters) ? implode('; ', $theaters) : 'Đang cập nhật') . "\n"
        . "- Bắp nước / Combo: " . (count($combos) ? implode('; ', $combos) : 'Có bán tại quầy và khi đặt vé online') . "\n"
        . "- Chính sách chuẩn: Giữ ghế tạm 10 phút khi thanh toán (ACID chống trùng ghế); hỗ trợ VietQR động – SePay (tự động xác nhận qua MB Bank) và VNPAY; vé điện tử QR gửi về Email & mục Vé của tôi (quét trực tiếp vào rạp, không cần in giấy); vé đã thanh toán online không hỗ trợ tự hủy trực tuyến (nếu gặp sự cố giao dịch vui lòng gửi yêu cầu tại Trung tâm hỗ trợ để Kế toán đối soát); phân loại độ tuổi P (mọi lứa tuổi), K (dưới 13 cần người giám hộ), T13/T16/T18.";

    $payload = array(
        'systemInstruction' => array('parts' => array(array('text' => $sysPrompt))),
        'contents' => array(array('role' => 'user', 'parts' => array(array('text' => $message)))),
        'generationConfig' => array('temperature' => 0.35, 'maxOutputTokens' => 350)
    );
    $models = array_values(array_unique(array($model, 'gemini-flash-lite-latest', 'gemini-flash-latest')));
    foreach ($models as $mName) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($mName) . ':generateContent?key=' . urlencode($apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)
        ));
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $resp) {
            $d = json_decode($resp, true);
            $txt = isset($d['candidates'][0]['content']['parts'][0]['text']) ? trim((string)$d['candidates'][0]['content']['parts'][0]['text']) : '';
            if ($txt !== '') return $txt;
        }
    }
    return null;
}

function aurora_ai_showtime_hour($message) { // Trích xuất giờ chiếu khách mong muốn (VD: "09:00", "9h", "20h30", "8h tối" -> 20:00, "9 giờ" -> khớp cả 09:00 & 21:00)
    $raw = (string)$message;
    $search = aurora_ai_search_text($raw);
    $h = null; $min = 0; $period = '';
    if (preg_match('/\b(\d{1,2}):(\d{2})(?:\s*(sáng|trưa|chiều|tối|đêm|sang|trua|chieu|toi|dem|pm|am))?\b/iu', $raw, $mc)) {
        $h = (int)$mc[1];
        $min = (int)$mc[2];
        $period = isset($mc[3]) ? aurora_ai_search_text($mc[3]) : '';
    } elseif (preg_match('/\b(\d{1,2})\s*(?:h|gio)\s*(\d{2})?\s*(sang|trua|chieu|toi|dem|pm|am)?\b/', (string)$search, $m)) {
        $h = (int)$m[1];
        $min = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 0;
        $period = isset($m[3]) ? $m[3] : '';
    }
    if ($h !== null && $h >= 0 && $h <= 23 && $min >= 0 && $min <= 59) {
        $ambiguous = false;
        $altTotalMinutes = null;
        if (in_array($period, array('chieu', 'toi', 'dem', 'pm'), true) && $h >= 1 && $h <= 11) {
            $h += 12;
        } elseif ($period === 'am' && $h === 12) {
            $h = 0;
        } elseif ($period === '' && $h >= 1 && $h <= 11 && strpos($raw, sprintf('%02d:', $h)) === false) {
            $ambiguous = true;
            $altTotalMinutes = ($h + 12) * 60 + $min;
        }
        return array(
            'hour' => $h,
            'minute' => $min,
            'totalMinutes' => $h * 60 + $min,
            'ambiguous' => $ambiguous,
            'altTotalMinutes' => $altTotalMinutes,
            'label' => $ambiguous ? sprintf('%02d:%02d / %02d:%02d', $h, $min, $h + 12, $min) : sprintf('%02d:%02d', $h, $min)
        );
    }
    return null;
}

function aurora_ai_extract_theater($db, $message) { // Nhận diện cụm rạp khách nêu trong câu hỏi (VD: "Aurora Q1", "Quận 1", "Landmark")
    $search = aurora_ai_search_text($message);
    if ($search === '') return null;
    $normSearch = preg_replace('/\bquan\s+(\d+)\b/', 'q$1', $search);
    $normSearch = preg_replace('/\bq\s+(\d+)\b/', 'q$1', $normSearch);
    $res = $db->query("SELECT id, name, address FROM theaters ORDER BY CHAR_LENGTH(name) DESC, id ASC");
    if (!$res) return null;
    while ($row = $res->fetch_assoc()) {
        $tName = aurora_ai_search_text($row['name']);
        $tNorm = preg_replace('/\bquan\s+(\d+)\b/', 'q$1', $tName);
        $tNorm = preg_replace('/\bq\s+(\d+)\b/', 'q$1', $tNorm);
        $short = trim(preg_replace('/\baurora\b/', '', $tNorm));
        if (($tNorm !== '' && strpos($normSearch, $tNorm) !== false) || ($short !== '' && strlen($short) >= 2 && strpos(' '.$normSearch.' ', ' '.$short.' ') !== false)) {
            return array('id' => (int)$row['id'], 'name' => $row['name'], 'address' => $row['address']);
        }
    }
    return null;
}

function aurora_ai_extract_seats($message) { // Trích xuất mã ghế cụ thể (VD: E5, D4), số lượng và sở thích vị trí (vị trí đẹp, VIP, ghế đôi, thường, giữa)
    $labels = array();
    if (preg_match_all('/(?<![\p{L}\d])([A-P])(0?[1-9]|1[0-9]|2[0-4])(?![\p{L}\d:])/iu', (string)$message, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $lbl = strtoupper($m[1]) . (int)$m[2];
            if (!in_array($lbl, $labels, true)) $labels[] = $lbl;
        }
    }
    $count = count($labels);
    $search = aurora_ai_search_text($message);
    if ($count === 0 && preg_match('/\b([1-8])\s*(?:ghe|ve|cho|nguoi|ban|dua)\b/', $search, $cm)) {
        $count = (int)$cm[1];
    }
    $preference = '';
    if (aurora_ai_has_any($search, array('ghe doi', 'couple', 'cap doi', 'double'))) {
        $preference = 'COUPLE';
    } elseif (aurora_ai_has_any($search, array('ghe vip', 'vip'))) {
        $preference = 'VIP';
    } elseif (aurora_ai_has_any($search, array('ghe thuong', 'standard', 'tiet kiem', 'gia re'))) {
        $preference = 'STANDARD';
    } elseif (aurora_ai_has_any($search, array('hang dau', 'gan man hinh', 'phia truoc'))) {
        $preference = 'FRONT';
    } elseif (aurora_ai_has_any($search, array('hang cuoi', 'phia sau', 'sat tuong'))) {
        $preference = 'BACK';
    } elseif (aurora_ai_has_any($search, array('vi tri dep', 'ghe dep', 'cho dep', 'cho ngoi dep', 'view dep', 'dep nhat', 'ghe giua', 'giua phong', 'trung tam', 'vi tri tot', 'ngoi dep', 'best seat'))) {
        $preference = 'BEST';
    }
    if ($count === 0 && $preference !== '') {
        $count = ($preference === 'COUPLE' || aurora_ai_has_any($search, array('di doi', 'nguoi yeu', '2 nguoi', 'hai nguoi'))) ? 2 : 1;
    }
    return array('labels' => array_slice($labels, 0, 8), 'count' => $count, 'preference' => $preference);
}

function aurora_ai_concessions($db) { // Lấy danh mục combo bắp nước chuẩn khớp 100% với trang BookingPage (ưu tiên aurora_concession_catalog)
    $list = array();
    if (function_exists('aurora_concession_catalog')) {
        foreach (aurora_concession_catalog($db) as $sku => $item) {
            $list[] = array(
                'id' => (string)$sku,
                'name' => (string)$item['name'],
                'price' => (float)$item['price'],
                'description' => isset($item['description']) ? (string)$item['description'] : ''
            );
        }
    }
    if (!count($list)) {
        $res = $db->query("SELECT id, name, price, COALESCE(description,'') description FROM products WHERE status='active' ORDER BY price ASC, id ASC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $list[] = array('id' => (string)$row['id'], 'name' => (string)$row['name'], 'price' => (float)$row['price'], 'description' => (string)$row['description']);
            }
        }
    }
    return $list;
}

function aurora_ai_extract_combo($db, $message) { // Tìm combo bắp nước khớp với yêu cầu đặt thêm của khách (bỏ qua nếu chỉ đang hỏi "có combo gì")
    $search = aurora_ai_search_text($message);
    if (!aurora_ai_has_any($search, array('combo', 'bap', 'nuoc', 'sweet', 'solo', 'family', 'popcorn', 'pepsi', 'coca'))) return null;
    $isJustAskingList = aurora_ai_has_any($search, array('co combo gi', 'combo gi', 'co nhung combo', 'menu combo', 'danh sach combo', 'xem combo', 'hoi combo', 'bap nuoc co gi', 'co bap nuoc gi', 'gia combo', 'combo bao nhieu'))
        && !aurora_ai_has_any($search, array('them ', 'lay ', 'chon ', 'dat ', 'mua ', 'cho them', 'kem ', 'voi 1 ', 'voi 2 '));
    if ($isJustAskingList) return null;

    $catalog = aurora_ai_concessions($db);
    if (!count($catalog)) return null;
    $best = null; $bestScore = 0; $fallback = $catalog[0];
    foreach ($catalog as $item) {
        $nameSearch = aurora_ai_search_text($item['name']);
        $score = 0;
        if ($nameSearch !== '' && strpos($search, $nameSearch) !== false) $score = 100 + strlen($nameSearch);
        else {
            foreach (explode(' ', $nameSearch) as $tok) {
                if (strlen($tok) >= 3 && $tok !== 'combo' && strpos(' '.$search.' ', ' '.$tok.' ') !== false) $score += 10 + strlen($tok);
            }
        }
        if ($score > $bestScore) { $best = $item; $bestScore = $score; }
    }
    $explicitOrder = aurora_ai_has_any($search, array('them', 'lay', 'chon', 'dat', 'mua', 'kem', 'bap nuoc'));
    $picked = $bestScore > 0 ? $best : ($explicitOrder ? $fallback : null);
    if (!$picked) return null;
    $qty = 1;
    if (preg_match('/\b([1-5])\s*(?:combo|phan|ly|bap|suat)\b/', $search, $qm)) $qty = (int)$qm[1];
    return array('id' => (string)$picked['id'], 'name' => $picked['name'], 'price' => (float)$picked['price'], 'quantity' => $qty);
}

function aurora_ai_seat_unit_price($seatType, $basePrice, $rules) { // Tính giá vé thật theo loại ghế (STANDARD / VIP / COUPLE)
    $t = strtoupper(trim((string)$seatType));
    if ($t === 'DOUBLE') $t = 'COUPLE';
    if (is_array($rules) && isset($rules[$t]) && (float)$rules[$t] > 0) return (float)$rules[$t];
    $base = (float)$basePrice;
    if ($t === 'VIP') return $base > 0 ? $base + 15000 : 105000;
    if ($t === 'COUPLE') return $base > 0 ? $base * 2 : 180000;
    return $base > 0 ? $base : 90000;
}

function aurora_ai_showtime_seat_summary($db, $showtimeId) { // Đếm ghế trống thực tế, phân loại STANDARD/VIP/COUPLE kèm giá thật 100% khớp trang thanh toán
    $stId = (int)$showtimeId;
    $now = $db->real_escape_string(aurora_vietnam_now());
    $sessionEsc = $db->real_escape_string(session_id());
    $rules = function_exists('aurora_seat_price_rules') ? aurora_seat_price_rules($db) : array();
    $basePrice = 0;
    $startsAt = aurora_vietnam_now();
    $stRes = $db->query("SELECT ticket_price, starts_at FROM showtimes WHERE id={$stId} LIMIT 1");
    if ($stRes && ($stRow = $stRes->fetch_assoc())) {
        $basePrice = (float)$stRow['ticket_price'];
        $startsAt = (string)$stRow['starts_at'];
    }
    $seatPricing = function_exists('aurora_showtime_seat_pricing')
        ? aurora_showtime_seat_pricing($db, $stId, $startsAt, $basePrice, $rules)
        : array('STANDARD' => $basePrice > 0 ? $basePrice : 90000, 'VIP' => $basePrice > 0 ? $basePrice : 90000, 'COUPLE' => $basePrice > 0 ? $basePrice * 2 : 180000);

    $sql = "SELECT s.id, s.seat_row, s.seat_number, s.seat_type,
        (NOT EXISTS (SELECT 1 FROM booking_seats bs INNER JOIN bookings b ON b.id=bs.booking_id WHERE bs.seat_id=s.id AND b.showtime_id=st.id AND b.status NOT IN ('CANCELLED','EXPIRED'))
         AND NOT EXISTS (SELECT 1 FROM seat_holds h WHERE h.seat_id=s.id AND h.showtime_id=st.id AND h.expires_at > '{$now}' AND h.session_key <> '{$sessionEsc}')
         AND NOT EXISTS (SELECT 1 FROM tms_showtime_seat_locks sl WHERE sl.seat_id=s.id AND sl.showtime_id=st.id)) AS is_avail
        FROM showtimes st INNER JOIN seats s ON s.screen_id=st.screen_id
        WHERE st.id={$stId} ORDER BY s.seat_row ASC, s.seat_number ASC";
    $res = $db->query($sql);
    $total = 0; $availLabels = array(); $availSeats = array(); $byLabel = array(); $centerLabels = array();
    $allSeatsCompact = array();
    $maxCol = 10; $rowsSet = array();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $total++;
            $rChar = strtoupper(trim((string)$row['seat_row']));
            $cNum = (int)$row['seat_number'];
            if ($cNum > $maxCol) $maxCol = $cNum;
            $rowsSet[$rChar] = true;
            $sType = strtoupper(trim((string)$row['seat_type']));
            if ($sType === 'DOUBLE') $sType = 'COUPLE';
            $price = function_exists('aurora_resolved_seat_price')
                ? aurora_resolved_seat_price($sType, $seatPricing)
                : (isset($seatPricing[$sType]) ? (float)$seatPricing[$sType] : (float)$seatPricing['STANDARD']);
            $isAvail = (int)$row['is_avail'] === 1 ? 1 : 0;
            $shortType = $sType === 'VIP' ? 'V' : ($sType === 'COUPLE' ? 'C' : 'S');
            $allSeatsCompact[] = array('i' => (int)$row['id'], 'r' => $rChar, 'n' => $cNum, 't' => $shortType, 'a' => $isAvail, 'p' => (int)round($price));
            if ($isAvail === 1) {
                $lbl = $rChar . $cNum;
                $seatObj = array('id' => (int)$row['id'], 'label' => $lbl, 'row' => $rChar, 'num' => $cNum, 'type' => $sType, 'price' => $price);
                $availLabels[] = $lbl;
                $availSeats[] = $seatObj;
                $byLabel[$lbl] = $seatObj;
                if (in_array($rChar, array('D','E','F','G'), true) && $cNum >= 4 && $cNum <= 9) {
                    $centerLabels[] = $lbl;
                }
            }
        }
    }
    return array(
        'total' => $total,
        'maxCol' => $maxCol,
        'rowCount' => count($rowsSet),
        'pricing' => $seatPricing,
        'availableCount' => count($availLabels),
        'availableLabels' => $availLabels,
        'availableSeats' => $availSeats,
        'allSeatsCompact' => $allSeatsCompact,
        'byLabel' => $byLabel,
        'suggestedLabels' => count($centerLabels) ? array_slice($centerLabels, 0, 6) : array_slice($availLabels, 0, 6)
    );
}

function aurora_ai_pick_seats($seatSum, $seatReq) { // Chọn ghế trống tối ưu (liền kề nhau, đúng hạng VIP/COUPLE/STANDARD hoặc vị trí đẹp giữa phòng)
    $chosen = array();
    $unavailable = array();
    if (count($seatReq['labels']) > 0) {
        foreach ($seatReq['labels'] as $lbl) {
            if (isset($seatSum['byLabel'][$lbl])) $chosen[] = $seatSum['byLabel'][$lbl];
            else $unavailable[] = $lbl;
        }
        return array('seats' => $chosen, 'unavailable' => $unavailable, 'note' => '');
    }
    $count = max(1, (int)$seatReq['count']);
    $pref = isset($seatReq['preference']) ? $seatReq['preference'] : 'BEST';
    $pool = $seatSum['availableSeats'];
    if (!count($pool)) return array('seats' => array(), 'unavailable' => array(), 'note' => '');

    $note = '';
    if (in_array($pref, array('VIP', 'COUPLE', 'STANDARD'), true)) {
        $filtered = array_values(array_filter($pool, function($s) use ($pref) { return $s['type'] === $pref; }));
        if (count($filtered) >= $count) {
            $pool = $filtered;
        } elseif (count($filtered) > 0) {
            $pool = $filtered;
            $count = count($filtered);
        } else {
            $note = 'Hạng ghế '.$pref.' hiện đã hết, mình đã chọn vị trí đẹp nhất còn trống thay thế.';
        }
    }

    // Gom theo từng hàng để ưu tiên chọn các ghế ngồi LIỀN KỀ nhau gần trung tâm
    $byRow = array();
    foreach ($pool as $s) $byRow[$s['row']][] = $s;
    $centerCol = ($seatSum['maxCol'] + 1) / 2.0;
    $bestRowChars = array('E' => 0, 'F' => 0.4, 'D' => 0.7, 'G' => 1.0, 'C' => 1.8, 'H' => 1.9, 'B' => 2.8, 'I' => 2.9, 'A' => 4.0, 'J' => 4.0);
    if ($pref === 'FRONT') $bestRowChars = array('A' => 0, 'B' => 0.5, 'C' => 1.0, 'D' => 2.0, 'E' => 3.0);
    elseif ($pref === 'BACK') $bestRowChars = array('J' => 0, 'I' => 0.3, 'H' => 0.6, 'G' => 1.2, 'F' => 2.0);

    $bestGroup = null;
    $bestScore = 999999;
    foreach ($byRow as $rChar => $rowSeats) {
        usort($rowSeats, function($a, $b) { return $a['num'] - $b['num']; });
        $n = count($rowSeats);
        for ($i = 0; $i <= $n - $count; $i++) {
            $contiguous = true;
            $colDistSum = 0;
            $vipBonus = 0;
            for ($k = 0; $k < $count; $k++) {
                if ($k > 0 && $rowSeats[$i + $k]['num'] !== $rowSeats[$i + $k - 1]['num'] + 1) { $contiguous = false; break; }
                $colDistSum += abs($rowSeats[$i + $k]['num'] - $centerCol);
                if ($pref === 'BEST' && $rowSeats[$i + $k]['type'] === 'VIP') $vipBonus -= 0.6;
            }
            if (!$contiguous) continue;
            $rowPenalty = isset($bestRowChars[$rChar]) ? $bestRowChars[$rChar] : 3.5;
            $score = ($rowPenalty * 3.0) + ($colDistSum / $count) + $vipBonus;
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestGroup = array_slice($rowSeats, $i, $count);
            }
        }
    }
    if ($bestGroup !== null) return array('seats' => $bestGroup, 'unavailable' => array(), 'note' => $note);
    return array('seats' => array_slice($pool, 0, min($count, count($pool))), 'unavailable' => array(), 'note' => $note);
}

function aurora_ai_last_context($db, $conversationId) { // Đọc lại toàn bộ bản nháp đặt vé (bookingDraft) hoặc phim/suất gần nhất trong hội thoại
    $cid = (int)$conversationId;
    if ($cid <= 0) return array('movie' => null, 'showtime' => null, 'bookingDraft' => null);
    $res = $db->query("SELECT metadata_json FROM customer_ai_messages WHERE conversation_id={$cid} AND sender='ASSISTANT' AND metadata_json IS NOT NULL ORDER BY id DESC LIMIT 6");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $meta = json_decode((string)$row['metadata_json'], true);
            if (!is_array($meta)) continue;
            if (!empty($meta['bookingDraft']) && is_array($meta['bookingDraft']) && !empty($meta['bookingDraft']['movie']['id'])) {
                $draft = $meta['bookingDraft'];
                return array(
                    'movie' => $draft['movie'],
                    'showtime' => isset($draft['showtime']) ? $draft['showtime'] : null,
                    'bookingDraft' => $draft
                );
            }
            if (!empty($meta['actions']) && is_array($meta['actions'])) {
                foreach ($meta['actions'] as $act) {
                    if (isset($act['type']) && in_array($act['type'], array('PREFILL_BOOKING', 'CONFIRM_AND_PAY'), true) && !empty($act['payload']['movie'])) {
                        return array('movie' => $act['payload']['movie'], 'showtime' => isset($act['payload']['showtime']) ? $act['payload']['showtime'] : null, 'bookingDraft' => null);
                    }
                }
            }
            if (!empty($meta['recommendations']) && is_array($meta['recommendations']) && !empty($meta['recommendations'][0]['id'])) {
                $m = $meta['recommendations'][0];
                $st = !empty($m['nextShowtimes'][0]) ? $m['nextShowtimes'][0] : null;
                return array('movie' => $m, 'showtime' => $st, 'bookingDraft' => null);
            }
        }
    }
    return array('movie' => null, 'showtime' => null, 'bookingDraft' => null);
}

function aurora_ai_is_confirm_message($message) { // Nhận diện khách xác nhận chốt đơn & chuyển thanh toán
    $s = aurora_ai_search_text($message);
    if ($s === '') return false;
    if (preg_match('/^(chot|chot don|chot luon|chot nhe|chot nha|ok|oke|okay|okie|dong y|xac nhan|duoc|duoc do|dat luon|dat di|thanh toan|thanh toan luon|chuyen thanh toan|chuyen qua thanh toan|yes|confirm|proceed)(\s|$)/', $s)) return true;
    return aurora_ai_has_any($s, array('chot don nay', 'xac nhan chot', 'xac nhan dat', 'chuyen sang thanh toan', 'chuyen qua thanh toan', 'thanh toan ngay', 'chot thanh toan', 'dong y dat'));
}

function aurora_ai_is_clear_combo_message($message) { // Nhận diện khách bỏ qua / không muốn lấy combo
    $s = aurora_ai_search_text($message);
    if (preg_match('/^(bo qua|khong|ko|khong can|khong lay|ko lay|thoi|bo qua combo|skip|no)(\s|$)/', $s)) return true;
    return aurora_ai_has_any($s, array('khong lay combo', 'ko lay combo', 'bo combo', 'huy combo', 'khong them combo', 'khong can combo', 'khong mua bap', 'bo qua combo', 'khong chon combo'));
}

function aurora_ai_seat_choice_actions($seatSum) { // Tạo 3-4 nút chọn ghế nhanh theo ghế trống thực tế của suất chiếu
    $actions = array();
    $p1 = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => 1, 'preference' => 'VIP'));
    if (count($p1['seats']) === 1) {
        $s = $p1['seats'][0];
        $actions[] = array('type' => 'SEND_PROMPT', 'label' => '💺 1 ghế '.$s['type'].' đẹp ('.$s['label'].' · '.number_format($s['price'],0,',','.').'đ)', 'prompt' => 'Chọn ghế '.$s['label']);
    }
    $p2 = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => 2, 'preference' => 'VIP'));
    if (count($p2['seats']) === 2) {
        $lbls = $p2['seats'][0]['label'].', '.$p2['seats'][1]['label'];
        $tot = $p2['seats'][0]['price'] + $p2['seats'][1]['price'];
        $actions[] = array('type' => 'SEND_PROMPT', 'label' => '💺 2 ghế VIP giữa ('.$lbls.' · '.number_format($tot,0,',','.').'đ)', 'prompt' => 'Chọn ghế '.$lbls);
    }
    $p3 = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => 2, 'preference' => 'STANDARD'));
    if (count($p3['seats']) === 2) {
        $lbls = $p3['seats'][0]['label'].', '.$p3['seats'][1]['label'];
        $tot = $p3['seats'][0]['price'] + $p3['seats'][1]['price'];
        $actions[] = array('type' => 'SEND_PROMPT', 'label' => '💺 2 ghế Thường ('.$lbls.' · '.number_format($tot,0,',','.').'đ)', 'prompt' => 'Chọn ghế '.$lbls);
    }
    $p4 = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => 1, 'preference' => 'COUPLE'));
    if (count($p4['seats']) >= 1 && $p4['seats'][0]['type'] === 'COUPLE') {
        $s = $p4['seats'][0];
        $actions[] = array('type' => 'SEND_PROMPT', 'label' => '💑 1 ghế Đôi ('.$s['label'].' · '.number_format($s['price'],0,',','.').'đ)', 'prompt' => 'Chọn ghế '.$s['label']);
    }
    return array_slice($actions, 0, 4);
}

function aurora_ai_combo_choice_actions($db) { // Tạo nút chọn combo nhanh + nút Bỏ qua combo
    $catalog = aurora_ai_concessions($db);
    $actions = array();
    foreach (array_slice($catalog, 0, 3) as $c) {
        $actions[] = array(
            'type' => 'SEND_PROMPT',
            'label' => '🍿 +1 '.$c['name'].' ('.number_format($c['price'],0,',','.').'đ)',
            'prompt' => 'Thêm 1 '.$c['name']
        );
    }
    $actions[] = array('type' => 'SEND_PROMPT', 'label' => '⏭️ Bỏ qua (không lấy combo)', 'prompt' => 'Bỏ qua combo');
    return $actions;
}

function aurora_ai_format_draft_recap($draft, $extraIntro = '', $vi = true) { // Tạo bản tổng hợp chi tiết đơn đặt vé để AI hỏi lại khách xác nhận trước khi thanh toán
    $movieTitle = $draft['movie']['title'];
    $st = $draft['showtime'];
    $tLbl = date('H:i \n\g\à\y d/m/Y', strtotime($st['startsAt']));
    $seatLabels = isset($draft['seatLabels']) ? $draft['seatLabels'] : array();
    $ticketTotal = isset($draft['ticketTotal']) ? (float)$draft['ticketTotal'] : 0;
    $combos = isset($draft['combos']) && is_array($draft['combos']) ? $draft['combos'] : array();
    $comboTotal = isset($draft['comboTotal']) ? (float)$draft['comboTotal'] : 0;
    $grandTotal = $ticketTotal + $comboTotal;
    $seatDesc = count($seatLabels) ? implode(', ', $seatLabels) . (!empty($draft['seatTypeNote']) ? ' ('.$draft['seatTypeNote'].')' : '') : 'Chưa chọn ghế';

    $lines = array();
    if ($extraIntro !== '') $lines[] = $extraIntro;
    $lines[] = '📋 TÓM TẮT YÊU CẦU ĐẶT VÉ CỦA BẠN:';
    $lines[] = '• Phim: ' . $movieTitle;
    $lines[] = '• Rạp & Phòng: ' . $st['theaterName'] . ' — ' . $st['screenName'];
    $lines[] = '• Suất chiếu: ' . $tLbl;
    $lines[] = '• Ghế đã chọn: ' . $seatDesc . ' (' . number_format($ticketTotal, 0, ',', '.') . 'đ)';
    if (count($combos)) {
        $cTexts = array();
        foreach ($combos as $c) $cTexts[] = $c['name'] . ' × ' . (int)$c['quantity'] . ' (' . number_format((float)$c['price'] * (int)$c['quantity'], 0, ',', '.') . 'đ)';
        $lines[] = '• Combo bắp nước: ' . implode(', ', $cTexts);
    } else {
        $lines[] = '• Combo bắp nước: Chưa thêm (bạn có thể nhắn "có combo gì?" hoặc "thêm 1 combo..." nếu muốn)';
    }
    $lines[] = '• Tổng cộng tạm tính: ' . number_format($grandTotal, 0, ',', '.') . 'đ';
    $lines[] = '👉 Bạn xác nhận chốt toàn bộ thông tin trên chứ? Nhắn "Chốt" hoặc bấm nút bên dưới để mình giữ ghế và chuyển thẳng sang thanh toán nhận vé điện tử ngay!';
    return implode("\n", $lines);
}

function aurora_ai_draft_actions($draft, $vi = true) { // Tạo cặp nút thao tác: Xác nhận chốt & Thanh toán ngay + Xem/đổi ghế
    $combos = isset($draft['combos']) && is_array($draft['combos']) ? $draft['combos'] : array();
    $firstCombo = count($combos) ? $combos[0] : null;
    $payloadPay = array(
        'movie' => $draft['movie'],
        'showtime' => $draft['showtime'],
        'seatLabels' => isset($draft['seatLabels']) ? $draft['seatLabels'] : array(),
        'combos' => $combos,
        'comboId' => $firstCombo ? $firstCombo['id'] : '',
        'comboName' => $firstCombo ? $firstCombo['name'] : '',
        'comboQty' => $firstCombo ? (int)$firstCombo['quantity'] : 0,
        'autoProceedToPayment' => true
    );
    $payloadEdit = $payloadPay;
    $payloadEdit['autoProceedToPayment'] = false;
    return array(
        array('type' => 'CONFIRM_AND_PAY', 'label' => $vi ? '✅ Xác nhận chốt & Thanh toán ngay' : '✅ Confirm & Pay now', 'payload' => $payloadPay),
        array('type' => 'PREFILL_BOOKING', 'label' => $vi ? '✏️ Xem / đổi ghế trên sơ đồ' : '✏️ Review seat map', 'payload' => $payloadEdit)
    );
}

function aurora_ai_explicit_movie_query($message) { // Phát hiện khách có gõ tên phim cụ thể sau từ "phim ..." hay không (để không nhầm sang phim ở câu chat trước)
    $search = aurora_ai_search_text($message);
    if (!preg_match('/\bphim\s+(.+)$/', $search, $m)) return '';
    $tail = trim($m[1]);
    // Cắt phần thời gian / câu hỏi phía sau tên phim
    $tail = preg_replace('/\b(?:hom nay|ngay mai|chieu|luc|vao|may gio|co suat|suat chieu|lich chieu|con ghe|gia ve|o rap|tai rap|khong|nhe|nha|giup|voi|duoc|bao nhieu)\b.*$/', '', $tail);
    $tail = trim($tail);
    $generic = array('gi','nao','hay','moi','hot','dang','sap','dac biet','nay','do','kia','hanh dong','kinh di','hoat hinh','hai','tinh cam','gia dinh','vien tuong','chieu rap');
    if ($tail === '' || in_array($tail, $generic, true)) return '';
    // Bỏ qua nếu toàn bộ chỉ là stop-word
    $words = array_filter(explode(' ', $tail), function($w) use ($generic) { return strlen($w) >= 2 && !in_array($w, $generic, true); });
    return count($words) ? $tail : '';
}

function aurora_ai_reply($db, $message, $language, $userId, $conversationId = 0) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_reply() — Trợ lý đặt vé AI toàn diện từ A->Z (tìm phim/suất/rạp/ghế đẹp, thêm combo, hỏi lại chốt đơn, chuyển thẳng thanh toán)
    $vi = $language !== 'en';
    $detected = aurora_ai_detect($message); $intent=$detected['intent']; $genre=$detected['genre'];
    $matchedMovie=aurora_ai_find_movie($db,$message);
    $explicitMovieName = !$matchedMovie ? aurora_ai_explicit_movie_query($message) : '';
    $requestedDate=aurora_ai_showtime_date($message);
    $requestedHour=aurora_ai_showtime_hour($message);
    $requestedTheater=aurora_ai_extract_theater($db,$message);
    $seatReq=aurora_ai_extract_seats($message);
    $comboReq=aurora_ai_extract_combo($db,$message);
    $clearCombo=aurora_ai_is_clear_combo_message($message);
    $isConfirm=aurora_ai_is_confirm_message($message);
    $lastCtx=aurora_ai_last_context($db,$conversationId);
    $activeDraft=isset($lastCtx['bookingDraft']) && is_array($lastCtx['bookingDraft']) ? $lastCtx['bookingDraft'] : null;

    // 1. NẾU KHÁCH XÁC NHẬN CHỐT ĐƠN ("chốt", "ok", "đồng ý", "thanh toán luôn") KHI ĐANG CÓ BẢN NHÁP HỢP LỆ
    if ($isConfirm && !$matchedMovie && $explicitMovieName === '' && $requestedHour === null && count($seatReq['labels']) === 0 && $seatReq['count'] === 0 && $comboReq === null && $activeDraft && !empty($activeDraft['movie']['id']) && !empty($activeDraft['showtime']['id'])) {
        $seatSum = aurora_ai_showtime_seat_summary($db, (int)$activeDraft['showtime']['id']);
        $draftLabels = isset($activeDraft['seatLabels']) && is_array($activeDraft['seatLabels']) ? $activeDraft['seatLabels'] : array();
        if (!count($draftLabels) && count($seatSum['availableSeats'])) {
            $autoPick = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => 1, 'preference' => 'BEST'));
            foreach ($autoPick['seats'] as $sObj) $draftLabels[] = $sObj['label'];
            $activeDraft['seatLabels'] = $draftLabels;
            $activeDraft['ticketTotal'] = array_reduce($autoPick['seats'], function($carry, $s) { return $carry + (float)$s['price']; }, 0);
        }
        // Kiểm tra lại ghế trống thời gian thực ngay trước khi chuyển thanh toán
        $stillOk = true;
        $lostSeats = array();
        foreach ($draftLabels as $lbl) {
            if (!isset($seatSum['byLabel'][$lbl])) { $stillOk = false; $lostSeats[] = $lbl; }
        }
        if (!$stillOk) {
            $replacement = aurora_ai_pick_seats($seatSum, array('labels' => array(), 'count' => max(1, count($draftLabels)), 'preference' => 'BEST'));
            $newLabels = array(); $newTotal = 0;
            foreach ($replacement['seats'] as $sObj) { $newLabels[] = $sObj['label']; $newTotal += (float)$sObj['price']; }
            $activeDraft['seatLabels'] = $newLabels;
            $activeDraft['ticketTotal'] = $newTotal;
            $activeDraft['stage'] = 'AWAITING_CONFIRM';
            $intro = '⚠️ Ghế '.implode(', ', $lostSeats).' vừa có khách khác giữ/đặt trước. Mình đã tự động đổi sang ghế đẹp liền kề còn trống là '.implode(', ', $newLabels).' cho bạn!';
            return array(
                'reply' => aurora_ai_format_draft_recap($activeDraft, $intro, $vi),
                'intent' => 'CONFIRM_RECAP',
                'pose' => 'notify',
                'motion' => 'announce',
                'recommendations' => array($activeDraft['movie']),
                'actions' => aurora_ai_draft_actions($activeDraft, $vi),
                'bookingDraft' => $activeDraft
            );
        }
        // Nếu AI chưa hỏi chốt lại bao giờ -> hỏi lại 1 lần; nếu đã ở trạng thái AWAITING_CONFIRM -> chuyển thẳng sang thanh toán!
        if (isset($activeDraft['stage']) && $activeDraft['stage'] === 'AWAITING_CONFIRM') {
            $activeDraft['stage'] = 'CONFIRMED';
            $reply = $vi
                ? '✅ Đã xác nhận chốt đơn thành công! Mình đang tự động giữ ghế ('.implode(', ', $activeDraft['seatLabels']).') và chuyển thẳng bạn sang bước Thanh toán để nhận vé điện tử QR ngay nhé...'
                : '✅ Confirmed! Holding your seats ('.implode(', ', $activeDraft['seatLabels']).') and taking you straight to payment for your e-ticket...';
            return array(
                'reply' => $reply,
                'intent' => 'CONFIRM_CHECKOUT',
                'pose' => 'thanks',
                'motion' => 'heart',
                'recommendations' => array($activeDraft['movie']),
                'actions' => aurora_ai_draft_actions($activeDraft, $vi),
                'bookingDraft' => $activeDraft,
                'autoExecuteAction' => true
            );
        }
        $activeDraft['stage'] = 'AWAITING_CONFIRM';
        return array(
            'reply' => aurora_ai_format_draft_recap($activeDraft, '', $vi),
            'intent' => 'CONFIRM_RECAP',
            'pose' => 'advisor',
            'motion' => 'point',
            'recommendations' => array($activeDraft['movie']),
            'actions' => aurora_ai_draft_actions($activeDraft, $vi),
            'bookingDraft' => $activeDraft
        );
    }

    // 2. NẾU KHÁCH BỎ QUA / KHÔNG LẤY COMBO KHI ĐANG CÓ BẢN NHÁP -> CHUYỂN THẲNG SANG BƯỚC TỔNG HỢP HỎI XÁC NHẬN CHỐT ĐƠN!
    if ($clearCombo && $activeDraft && !empty($activeDraft['movie']['id']) && !empty($activeDraft['showtime']['id'])) {
        $activeDraft['combos'] = array();
        $activeDraft['comboTotal'] = 0;
        $activeDraft['grandTotal'] = isset($activeDraft['ticketTotal']) ? (float)$activeDraft['ticketTotal'] : 0;
        $activeDraft['stage'] = 'AWAITING_CONFIRM';
        return array(
            'reply' => aurora_ai_format_draft_recap($activeDraft, '✅ Đã bỏ qua combo bắp nước! Mình xác nhận lại toàn bộ yêu cầu của bạn nhé:', $vi),
            'intent' => 'CONFIRM_RECAP',
            'pose' => 'advisor',
            'motion' => 'point',
            'recommendations' => array($activeDraft['movie']),
            'actions' => aurora_ai_draft_actions($activeDraft, $vi),
            'bookingDraft' => $activeDraft
        );
    }

    $msgSearch = aurora_ai_search_text($message);
    $isOpenMovieDiscovery = aurora_ai_has_any($msgSearch, array('co phim gi', 'phim gi', 'co phim nao', 'phim nao', 'nhung phim nao', 'xem gi', 'chieu phim gi', 'chieu phim nao', 'what movie', 'which movie'));
    $wantsBookOrPrefill = ($requestedHour !== null || count($seatReq['labels']) > 0 || $seatReq['count'] > 0 || $seatReq['preference'] !== '' || $comboReq !== null || $requestedTheater !== null || aurora_ai_has_any($msgSearch, array('dat phim','dat suat','chon ghe','chon san','set san','dat ngay','muon dat','dat ve','xem phim')));

    // 3. NẾU KHÁCH HỎI ĐÍCH DANH MỘT TÊN PHIM KHÔNG TỒN TẠI TRONG KHO PHIM ĐANG MỞ
    if (!$matchedMovie && $explicitMovieName !== '') {
        $recs = aurora_ai_recommendations($db, $genre, $userId);
        $reply = $vi
            ? 'Hiện tại hệ thống AURORA CINEMA không có phim “'.$explicitMovieName.'” đang mở bán. Dưới đây là các phim đang chiếu có sẵn suất chiếu thật để bạn chọn:'
            : 'AURORA CINEMA currently does not have “'.$explicitMovieName.'” on sale. Here are live movies currently showing:';
        return array(
            'reply' => $reply,
            'intent' => 'MOVIE_NOT_FOUND',
            'pose' => 'thinking',
            'motion' => 'think',
            'recommendations' => $recs,
            'actions' => array(array('type' => 'OPEN_MOVIES', 'label' => $vi ? 'Xem tất cả phim đang chiếu' : 'Browse all movies'))
        );
    }

    // 3B. NẾU KHÁCH HỎI MỞ THEO GIỜ/NGÀY ("suất 9h ngày mai có phim gì?", "tối nay 8h có phim nào?") -> TRA CỨU TẤT CẢ PHIM CÓ SUẤT ĐÚNG GIỜ ĐÓ, KHÔNG LẤY NHẦM PHIM CŨ!
    if (!$matchedMovie && ($isOpenMovieDiscovery || $requestedHour !== null) && ($requestedHour !== null || $requestedDate !== null) && count($seatReq['labels']) === 0 && $comboReq === null) {
        $targetDate = $requestedDate ? $requestedDate : substr(aurora_vietnam_now(), 0, 10);
        $dateLabel = date('d/m/Y', strtotime($targetDate));
        $dayMovies = aurora_ai_recommendations_for_date($db, $targetDate, 0);

        if ($requestedHour !== null) {
            $matchedMovies = array();
            $slotLines = array();
            $pickActions = array();
            foreach ($dayMovies as $dm) {
                $matchingSts = array();
                foreach ($dm['nextShowtimes'] as $st) {
                    if ($requestedTheater !== null && (int)$st['theaterId'] !== (int)$requestedTheater['id']) continue;
                    $ts = strtotime($st['startsAt']);
                    $stMin = (int)date('G', $ts) * 60 + (int)date('i', $ts);
                    $diff = abs($stMin - $requestedHour['totalMinutes']);
                    if (!empty($requestedHour['ambiguous']) && $requestedHour['altTotalMinutes'] !== null) {
                        $diffAlt = abs($stMin - $requestedHour['altTotalMinutes']);
                        if ($diffAlt < $diff) $diff = $diffAlt;
                    }
                    if ($diff <= 60) $matchingSts[] = $st;
                }
                if (count($matchingSts)) {
                    $dmCopy = $dm;
                    $dmCopy['nextShowtimes'] = $matchingSts;
                    $matchedMovies[] = $dmCopy;
                    $firstSt = $matchingSts[0];
                    $sum = aurora_ai_showtime_seat_summary($db, $firstSt['id']);
                    $tStr = date('H:i', strtotime($firstSt['startsAt']));
                    $slotLines[] = '“'.$dm['title'].'” — '.$tStr.' tại '.$firstSt['theaterName'].' ('.$firstSt['screenName'].', còn '.$sum['availableCount'].' ghế trống)';
                    if (count($pickActions) < 4) {
                        $pickActions[] = array(
                            'type' => 'SEND_PROMPT',
                            'label' => 'Đặt '.$dm['title'].' · '.$tStr,
                            'prompt' => 'Đặt phim '.$dm['title'].' ngày '.date('d/m', strtotime($firstSt['startsAt'])).' lúc '.$tStr
                        );
                    }
                }
            }
            if (count($matchedMovies)) {
                $reply = $vi
                    ? 'Ngày '.$dateLabel.' quanh khung '.$requestedHour['label'].' hiện có '.count($matchedMovies)." phim đang mở bán:\n• ".implode("\n• ", $slotLines)."\n👉 Bạn muốn xem phim nào để mình chọn sẵn ghế đẹp cho bạn?"
                    : 'On '.$dateLabel.' around '.$requestedHour['label'].', '.count($matchedMovies).' movies are available: '.implode('; ', $slotLines);
                return array('reply' => $reply, 'intent' => 'SHOWTIME', 'pose' => 'intro', 'motion' => 'clap', 'recommendations' => array_slice($matchedMovies, 0, 5), 'actions' => $pickActions);
            }
            // Không có phim nào đúng giờ đó -> báo rõ KHÔNG CÓ + gợi ý các suất khác trong ngày (nếu có)
            if (count($dayMovies)) {
                $otherLines = array();
                $otherActions = array();
                foreach (array_slice($dayMovies, 0, 4) as $dm) {
                    $times = array();
                    foreach (array_slice($dm['nextShowtimes'], 0, 3) as $st) $times[] = date('H:i', strtotime($st['startsAt'])).' ('.$st['theaterName'].')';
                    $otherLines[] = '“'.$dm['title'].'”: '.implode(', ', $times);
                    if (!empty($dm['nextShowtimes'][0])) {
                        $fSt = $dm['nextShowtimes'][0];
                        $otherActions[] = array(
                            'type' => 'SEND_PROMPT',
                            'label' => 'Chọn '.$dm['title'].' · '.date('H:i', strtotime($fSt['startsAt'])),
                            'prompt' => 'Đặt phim '.$dm['title'].' ngày '.date('d/m', strtotime($fSt['startsAt'])).' lúc '.date('H:i', strtotime($fSt['startsAt']))
                        );
                    }
                }
                $reply = $vi
                    ? 'Ngày '.$dateLabel.' hiện KHÔNG có phim nào chiếu lúc '.$requestedHour['label'].".\nTuy nhiên trong ngày ".$dateLabel." vẫn có các phim & khung giờ sau:\n• ".implode("\n• ", $otherLines)."\n👉 Bạn muốn chọn phim và suất nào để mình chọn ghế đẹp giúp bạn?"
                    : 'No movies are scheduled at '.$requestedHour['label'].' on '.$dateLabel.'. Other showtimes that day: '.implode('; ', $otherLines);
                return array('reply' => $reply, 'intent' => 'SHOWTIME', 'pose' => 'notify', 'motion' => 'announce', 'recommendations' => array_slice($dayMovies, 0, 4), 'actions' => $otherActions);
            }
            $upcoming = aurora_ai_recommendations($db, $genre, $userId);
            $reply = $vi
                ? 'Ngày '.$dateLabel.' hiện chưa có suất chiếu nào đang mở bán trên hệ thống (kể cả khung '.$requestedHour['label'].'). Bạn có thể tham khảo các phim đang có suất chiếu sắp tới bên dưới nhé!'
                : 'There are currently no open showtimes on '.$dateLabel.'. Here are upcoming movies on sale:';
            return array('reply' => $reply, 'intent' => 'SHOWTIME', 'pose' => 'thinking', 'motion' => 'think', 'recommendations' => $upcoming, 'actions' => array(array('type' => 'OPEN_SCHEDULE', 'label' => $vi ? 'Xem lịch chiếu các ngày khác' : 'Open schedule')));
        }
    }

    // 4. NẾU KHÁCH HỎI XEM MENU COMBO ("có combo gì?", "hỏi combo") -> TRẢ VỀ DANH SÁCH THẬT + NÚT THÊM NHANH VÀ GIỮ NGUYÊN BẢN NHÁP!
    if ($intent === 'CONCESSION' && $comboReq === null && !$matchedMovie && $requestedHour === null && count($seatReq['labels']) === 0 && $seatReq['count'] === 0) {
        $catalog = aurora_ai_concessions($db);
        $lines = array();
        $comboActions = array();
        foreach ($catalog as $c) {
            $desc = $c['description'] !== '' ? ' — '.$c['description'] : '';
            $lines[] = $c['name'].' ('.number_format($c['price'], 0, ',', '.').'đ)'.$desc;
            if (count($comboActions) < 4) {
                $comboActions[] = array(
                    'type' => 'SEND_PROMPT',
                    'label' => '+ Thêm '.$c['name'].' ('.number_format($c['price'],0,',','.').'đ)',
                    'prompt' => 'Thêm 1 '.$c['name']
                );
            }
        }
        $tail = $activeDraft
            ? "\n👉 Bạn muốn thêm combo nào vào đơn phim “".$activeDraft['movie']['title']."” đang chọn, hay nhắn \"Chốt\" để thanh toán ngay?"
            : "\n👉 Bạn có thể bấm nút bên dưới hoặc nhắn tên combo để mình thêm sẵn vào đơn đặt vé nhé!";
        if ($activeDraft) {
            $comboActions = array_merge($comboActions, array(aurora_ai_draft_actions($activeDraft, $vi)[0]));
        }
        $reply = $vi
            ? (count($lines) ? "🍿 Các combo bắp nước đang phục vụ tại AURORA CINEMA:\n• ".implode("\n• ", $lines).$tail : 'Hiện hệ thống đang cập nhật danh mục bắp nước tại quầy.')
            : (count($lines) ? "Available combos:\n• ".implode("\n• ", $lines) : 'Concessions are available at checkout.');
        return array(
            'reply' => $reply,
            'intent' => 'CONCESSION',
            'pose' => 'intro',
            'motion' => 'clap',
            'recommendations' => array(),
            'actions' => $comboActions,
            'bookingDraft' => $activeDraft
        );
    }

    // 5. NẾU KHÁCH ĐANG NỐI TIẾP HỘI THOẠI (CHỌN GIỜ / GHẾ / COMBO / RẠP) -> TỰ ĐỘNG NẠP NGỮ CẢNH PHIM TỪ BẢN NHÁP TRƯỚC (KHÔNG NẠP NẾU KHÁCH HỎI MỞ "CÓ PHIM GÌ")
    $isContinuingDraft = false;
    if (!$matchedMovie && !$isOpenMovieDiscovery && $wantsBookOrPrefill && !empty($lastCtx['movie']['id'])) {
        $ctxMovieId = (int)$lastCtx['movie']['id'];
        $mRes = $db->query("SELECT id,title,description,duration_minutes,age_rating,format,genre,poster_url,status,release_date,is_hot FROM movies WHERE id={$ctxMovieId} AND UPPER(COALESCE(status,'')) NOT IN ('','ENDED','LOCKED') LIMIT 1");
        if ($mRes && ($mRow = $mRes->fetch_assoc())) {
            $nowEsc = $db->real_escape_string(aurora_vietnam_now());
            $stStats = $db->query("SELECT COUNT(*) upcoming_showtime_count,MIN(starts_at) next_showtime,MIN(ticket_price) min_ticket_price FROM showtimes WHERE movie_id={$ctxMovieId} AND status='OPEN' AND starts_at>'{$nowEsc}'");
            $sRow = $stStats ? $stStats->fetch_assoc() : array('upcoming_showtime_count'=>0,'next_showtime'=>null,'min_ticket_price'=>null);
            $mRow['upcoming_showtime_count']=(int)$sRow['upcoming_showtime_count'];$mRow['next_showtime']=$sRow['next_showtime'];$mRow['min_ticket_price']=$sRow['min_ticket_price'];$mRow['theater_count']=1;
            $matchedMovie = aurora_ai_movie_payload($mRow);
            $matchedMovie['nextShowtimes'] = aurora_ai_movie_showtimes($db, $ctxMovieId, 8, $requestedDate ? $requestedDate : '');
            $isContinuingDraft = true;
        }
    }

    // 6. LUỒNG ĐẶT VÉ THÔNG MINH BẰNG AI (PHIM + NGÀY/GIỜ/RẠP + GHẾ ĐẸP/VIP/ĐÔI + COMBO + HỎI LẠI CHỐT ĐƠN)
    if ($matchedMovie && ($requestedHour !== null || $requestedDate !== null || count($seatReq['labels']) > 0 || $seatReq['count'] > 0 || $seatReq['preference'] !== '' || $comboReq !== null || $requestedTheater !== null || $wantsBookOrPrefill)) {
        $allSts = aurora_ai_movie_showtimes($db, (int)$matchedMovie['id'], 12, $requestedDate ? $requestedDate : '');
        if ($requestedTheater !== null && count($allSts)) {
            $filteredByTheater = array_values(array_filter($allSts, function($st) use ($requestedTheater) { return (int)$st['theaterId'] === (int)$requestedTheater['id']; }));
            if (count($filteredByTheater)) $allSts = $filteredByTheater;
        }
        $dateLabel = $requestedDate ? date('d/m/Y', strtotime($requestedDate)) : ($vi ? 'sắp tới' : 'upcoming');

        if (!count($allSts)) {
            // Kiểm tra xem phim có suất ở ngày khác không để tư vấn chính xác!
            $otherSts = $requestedDate ? aurora_ai_movie_showtimes($db, (int)$matchedMovie['id'], 4, '') : array();
            if (count($otherSts)) {
                $altDescs = array(); $altActions = array();
                foreach ($otherSts as $st) {
                    $sum = aurora_ai_showtime_seat_summary($db, $st['id']);
                    $tStr = date('H:i \n\g\à\y d/m', strtotime($st['startsAt']));
                    $altDescs[] = $tStr.' tại '.$st['theaterName'].' - '.$st['screenName'].' (còn '.$sum['availableCount'].' ghế trống)';
                    $altActions[] = array('type' => 'SEND_PROMPT', 'label' => 'Chọn suất '.date('H:i d/m', strtotime($st['startsAt'])), 'prompt' => 'Đặt phim '.$matchedMovie['title'].' ngày '.date('d/m', strtotime($st['startsAt'])).' lúc '.date('H:i', strtotime($st['startsAt'])));
                }
                $reply = 'Phim “'.$matchedMovie['title'].'” hiện KHÔNG có suất chiếu nào vào ngày '.$dateLabel.". Tuy nhiên phim có các suất gần nhất:\n• ".implode("\n• ", $altDescs)."\nBạn muốn chọn suất nào để mình chọn ghế đẹp giúp bạn?";
                $matchedMovie['nextShowtimes'] = $otherSts;
                return array('reply'=>$reply,'intent'=>'SHOWTIME','pose'=>'notify','motion'=>'announce','recommendations'=>array($matchedMovie),'actions'=>$altActions);
            }
            $reply = $vi
                ? 'Phim “'.$matchedMovie['title'].'” hiện chưa có suất chiếu nào đang mở bán '.($requestedDate ? 'ngày '.$dateLabel : 'trong thời gian tới').'. Bạn có thể mở lịch chiếu để xem các phim khác nhé!'
                : '“'.$matchedMovie['title'].'” currently has no open showtimes '.($requestedDate ? 'on '.$dateLabel : 'upcoming').'.';
            return array('reply'=>$reply,'intent'=>'SHOWTIME','pose'=>'thinking','motion'=>'think','recommendations'=>array($matchedMovie),'actions'=>array(array('type'=>'OPEN_SCHEDULE','label'=>$vi?'Xem lịch chiếu khác':'Open schedule')));
        }

        // Tìm suất chiếu khớp giờ khách hỏi (hỗ trợ cả giờ sáng & giờ tối khi khách chỉ nói "9 giờ")
        $pickedSt = null;
        $exactHourMatch = false;
        if ($requestedHour !== null) {
            $bestDiff = 99999;
            foreach ($allSts as $st) {
                $ts = strtotime($st['startsAt']);
                $stMin = (int)date('G', $ts) * 60 + (int)date('i', $ts);
                $diff = abs($stMin - $requestedHour['totalMinutes']);
                if (!empty($requestedHour['ambiguous']) && $requestedHour['altTotalMinutes'] !== null) {
                    $diffAlt = abs($stMin - $requestedHour['altTotalMinutes']);
                    if ($diffAlt < $diff) $diff = $diffAlt;
                }
                if ($diff < $bestDiff) { $bestDiff = $diff; $pickedSt = $st; }
            }
            if ($bestDiff <= 60) $exactHourMatch = true;
            else $pickedSt = null;
        } elseif ($activeDraft && !empty($activeDraft['showtime']['id']) && (int)$activeDraft['movie']['id'] === (int)$matchedMovie['id'] && $requestedDate === null && $requestedTheater === null) {
            foreach ($allSts as $st) if ((int)$st['id'] === (int)$activeDraft['showtime']['id']) { $pickedSt = $st; break; }
            if (!$pickedSt) $pickedSt = $allSts[0];
        } else {
            $pickedSt = $allSts[0];
        }

        // Nếu khách hỏi đúng 1 giờ nhưng KHÔNG có suất gần giờ đó -> báo rõ KHÔNG CÓ + liệt kê các suất thật kèm ghế đẹp có sẵn
        if ($requestedHour !== null && !$exactHourMatch) {
            $slotDescs = array(); $actions = array();
            foreach (array_slice($allSts, 0, 4) as $st) {
                $sum = aurora_ai_showtime_seat_summary($db, $st['id']);
                $tLbl = date('H:i', strtotime($st['startsAt']));
                $dLbl = date('d/m', strtotime($st['startsAt']));
                $priceTxt = (float)$st['price'] > 0 ? ', '.number_format($st['price'],0,',','.').'đ' : '';
                $bestPreview = count($sum['suggestedLabels']) ? ' · Ghế đẹp trống: '.implode(', ', array_slice($sum['suggestedLabels'], 0, 3)) : '';
                $slotDescs[] = $tLbl.' ngày '.$dLbl.' tại '.$st['theaterName'].' - '.$st['screenName'].' (còn '.$sum['availableCount'].'/'.$sum['total'].' ghế'.$priceTxt.$bestPreview.')';
                $actions[] = array(
                    'type' => 'SEND_PROMPT',
                    'label' => 'Chọn suất '.$tLbl.' ('.$st['theaterName'].')',
                    'prompt' => 'Đặt phim '.$matchedMovie['title'].' ngày '.date('d/m', strtotime($st['startsAt'])).' lúc '.$tLbl
                );
            }
            $reply = 'Phim “'.$matchedMovie['title'].'” có chiếu '.($requestedDate ? 'ngày '.$dateLabel : '').' nhưng KHÔNG có suất lúc '.$requestedHour['label'].".\nCác suất gần nhất đang mở bán:\n• ".implode("\n• ", $slotDescs)."\n👉 Bạn muốn chọn suất mấy giờ để mình giữ ghế đẹp cho bạn?";
            $matchedMovie['nextShowtimes'] = $allSts;
            return array('reply'=>$reply,'intent'=>'SHOWTIME','pose'=>'notify','motion'=>'announce','recommendations'=>array($matchedMovie),'actions'=>$actions);
        }

        // Đã khớp suất chiếu cụ thể -> áp dụng quy trình 4 bước tương tác tự nhiên:
        // Bước 1 (ASK_SEAT): Nếu chưa chọn ghế -> hỏi khách muốn đặt ghế nào + đưa nút chọn nhanh
        // Bước 2 (ASK_COMBO): Sau khi chọn ghế xong mà chưa hỏi combo -> hỏi có muốn thêm combo không + nút chọn/bỏ qua
        // Bước 3 (AWAITING_CONFIRM): Sau khi chọn/bỏ qua combo -> tổng hợp đầy đủ yêu cầu & hỏi xác nhận chốt
        // Bước 4 (CONFIRMED): Khách xác nhận -> giữ ghế ACID & chuyển thẳng sang thanh toán!
        $sameShowtimeDraft = ($activeDraft && !empty($activeDraft['showtime']['id']) && (int)$activeDraft['showtime']['id'] === (int)$pickedSt['id']);
        $seatSum = aurora_ai_showtime_seat_summary($db, $pickedSt['id']);

        $chosenSeatsObjs = array();
        $unavailableSeats = array();
        $seatPickNote = '';
        $hasNewSeatReq = (count($seatReq['labels']) > 0 || $seatReq['count'] > 0 || $seatReq['preference'] !== '');
        if ($hasNewSeatReq) {
            $pickedRes = aurora_ai_pick_seats($seatSum, $seatReq);
            $chosenSeatsObjs = $pickedRes['seats'];
            $unavailableSeats = $pickedRes['unavailable'];
            $seatPickNote = $pickedRes['note'];
        } elseif ($sameShowtimeDraft && !empty($activeDraft['seatLabels'])) {
            foreach ($activeDraft['seatLabels'] as $lbl) {
                if (isset($seatSum['byLabel'][$lbl])) $chosenSeatsObjs[] = $seatSum['byLabel'][$lbl];
            }
        }

        // BƯỚC 1: KHÁCH ĐÃ CHỌN PHIM & SUẤT NHƯNG CHƯA CHỌN GHẾ -> HỎI KHÁCH CHỌN GHẾ + HIỆN LỰA CHỌN NHANH!
        if (!count($chosenSeatsObjs)) {
            $tLbl = date('H:i \n\g\à\y d/m/Y', strtotime($pickedSt['startsAt']));
            $draftAskSeat = array(
                'movie' => $matchedMovie,
                'showtime' => $pickedSt,
                'seatLabels' => array(),
                'seatTypeNote' => '',
                'ticketTotal' => 0,
                'combos' => $comboReq !== null ? array($comboReq) : array(),
                'comboTotal' => $comboReq !== null ? (float)$comboReq['price'] * (int)$comboReq['quantity'] : 0,
                'grandTotal' => $comboReq !== null ? (float)$comboReq['price'] * (int)$comboReq['quantity'] : 0,
                'stage' => 'ASK_SEAT'
            );
            $pricing = isset($seatSum['pricing']) ? $seatSum['pricing'] : array();
            $priceHints = array();
            if (!empty($pricing['STANDARD'])) $priceHints[] = 'Thường '.number_format((float)$pricing['STANDARD'],0,',','.').'đ';
            if (!empty($pricing['VIP'])) $priceHints[] = 'VIP '.number_format((float)$pricing['VIP'],0,',','.').'đ';
            if (!empty($pricing['COUPLE'])) $priceHints[] = 'Đôi '.number_format((float)$pricing['COUPLE'],0,',','.').'đ';
            $reply = "✅ Có ngay suất phim “".$matchedMovie['title']."” lúc ".$tLbl." tại ".$pickedSt['theaterName']." (".$pickedSt['screenName'].") — còn ".$seatSum['availableCount']."/".$seatSum['total']." ghế trống"
                . (count($priceHints) ? " (".implode(' · ', $priceHints).")." : ".")
                . "\n💺 Chọn ghế trực tiếp trên sơ đồ phòng chiếu bên dưới (hoặc bấm chọn nhanh) để tiếp tục sang bước chọn combo nhé!";
            $matchedMovie['nextShowtimes'] = $allSts;
            return array(
                'reply' => $reply,
                'intent' => 'ASK_SEAT',
                'pose' => 'advisor',
                'motion' => 'point',
                'recommendations' => array(),
                'actions' => aurora_ai_seat_choice_actions($seatSum),
                'bookingDraft' => $draftAskSeat,
                'seatMap' => array(
                    'showtimeId' => (int)$pickedSt['id'],
                    'screenName' => $pickedSt['screenName'],
                    'theaterName' => $pickedSt['theaterName'],
                    'maxCol' => (int)$seatSum['maxCol'],
                    'seats' => $seatSum['allSeatsCompact']
                )
            );
        }

        $chosenLabels = array();
        $ticketTotal = 0;
        $seatTypesFound = array();
        foreach ($chosenSeatsObjs as $sObj) {
            $chosenLabels[] = $sObj['label'];
            $ticketTotal += (float)$sObj['price'];
            $tName = $sObj['type'] === 'VIP' ? 'VIP' : ($sObj['type'] === 'COUPLE' ? 'Ghế đôi' : 'Thường');
            if (!in_array($tName, $seatTypesFound, true)) $seatTypesFound[] = $tName;
        }
        $seatTypeNote = implode('/', $seatTypesFound) . ($seatReq['preference'] === 'BEST' ? ' — vị trí đẹp giữa phòng' : '');

        // Gộp combo (giữ combo cũ nếu đang cùng đơn + thêm combo mới khách vừa gọi)
        $draftCombos = ($sameShowtimeDraft && !empty($activeDraft['combos']) && is_array($activeDraft['combos'])) ? $activeDraft['combos'] : array();
        if ($comboReq !== null) {
            $merged = false;
            foreach ($draftCombos as &$dc) {
                if ((string)$dc['id'] === (string)$comboReq['id']) {
                    $dc['quantity'] = (int)$comboReq['quantity'];
                    $merged = true;
                    break;
                }
            }
            unset($dc);
            if (!$merged) $draftCombos[] = $comboReq;
        }
        $comboTotal = 0;
        foreach ($draftCombos as $dc) $comboTotal += (float)$dc['price'] * (int)$dc['quantity'];

        // BƯỚC 2: KHÁCH VỪA CHỌN GHẾ XONG VÀ CHƯA CHỌN COMBO -> HỎI TIẾP KHÁCH CÓ MUỐN THÊM COMBO KHÔNG (+ NÚT CHỌN / BỎ QUA)!
        $prevStage = ($sameShowtimeDraft && isset($activeDraft['stage'])) ? $activeDraft['stage'] : '';
        if ($hasNewSeatReq && $comboReq === null && !count($draftCombos) && $prevStage !== 'ASK_COMBO' && $prevStage !== 'AWAITING_CONFIRM') {
            $draftAskCombo = array(
                'movie' => $matchedMovie,
                'showtime' => $pickedSt,
                'seatLabels' => $chosenLabels,
                'seatTypeNote' => $seatTypeNote,
                'ticketTotal' => $ticketTotal,
                'combos' => array(),
                'comboTotal' => 0,
                'grandTotal' => $ticketTotal,
                'stage' => 'ASK_COMBO'
            );
            $catalog = aurora_ai_concessions($db);
            $cLines = array();
            foreach (array_slice($catalog, 0, 4) as $c) {
                $cLines[] = $c['name'].' ('.number_format($c['price'],0,',','.').'đ)';
            }
            $warn = count($unavailableSeats) ? "\n⚠️ Ghế ".implode(', ', $unavailableSeats)." đã có người đặt, mình chọn ghế trống đẹp gần nhất cho bạn." : "";
            $reply = "✅ Đã chọn ghế ".implode(', ', $chosenLabels)." (".$seatTypeNote." — ".number_format($ticketTotal,0,',','.')."đ) cho suất ".date('H:i d/m', strtotime($pickedSt['startsAt']))." phim “".$matchedMovie['title']."”.".$warn
                . "\n\n🍿 Bạn có muốn chọn thêm combo bắp nước không?"
                . (count($cLines) ? "\n• ".implode("\n• ", $cLines) : "")
                . "\n👉 Bấm chọn combo bên dưới hoặc bấm \"Bỏ qua\" để mình tổng hợp và chốt đơn thanh toán nhé!";
            $matchedMovie['nextShowtimes'] = $allSts;
            return array(
                'reply' => $reply,
                'intent' => 'ASK_COMBO',
                'pose' => 'intro',
                'motion' => 'clap',
                'recommendations' => array(),
                'actions' => aurora_ai_combo_choice_actions($db),
                'bookingDraft' => $draftAskCombo
            );
        }

        // BƯỚC 3: ĐÃ ĐỦ PHIM + SUẤT + GHẾ + COMBO (HOẶC ĐÃ CHỈNH SỬA) -> TỔNG HỢP LẠI YÊU CẦU & HỎI XÁC NHẬN CHỐT!
        $draft = array(
            'movie' => $matchedMovie,
            'showtime' => $pickedSt,
            'seatLabels' => $chosenLabels,
            'seatTypeNote' => $seatTypeNote,
            'ticketTotal' => $ticketTotal,
            'combos' => $draftCombos,
            'comboTotal' => $comboTotal,
            'grandTotal' => $ticketTotal + $comboTotal,
            'stage' => 'AWAITING_CONFIRM'
        );

        $introParts = array();
        if ($comboReq !== null) {
            $introParts[] = '🍿 Đã thêm '.$comboReq['name'].' × '.(int)$comboReq['quantity'].' vào đơn của bạn!';
        } else {
            $introParts[] = '✅ Đã cập nhật yêu cầu đặt vé phim “'.$matchedMovie['title'].'”!';
        }
        if (count($unavailableSeats)) {
            $introParts[] = '⚠️ Lưu ý: ghế '.implode(', ', $unavailableSeats).' đã có người đặt/giữ, mình đã chọn ghế trống đẹp gần nhất.';
        }
        if ($seatPickNote !== '') $introParts[] = $seatPickNote;

        $reply = aurora_ai_format_draft_recap($draft, implode("\n", $introParts), $vi);
        $actions = aurora_ai_draft_actions($draft, $vi);
        $matchedMovie['nextShowtimes'] = $allSts;
        return array(
            'reply' => $reply,
            'intent' => 'CONFIRM_RECAP',
            'pose' => 'advisor',
            'motion' => 'point',
            'recommendations' => array($matchedMovie),
            'actions' => $actions,
            'bookingDraft' => $draft
        );
    }

    if($matchedMovie&&$intent==='FALLBACK')$intent='MOVIE_INFO';
    $vi = $language !== 'en'; $recommendations=array(); $actions=array(); $pose='advisor'; $motion='point';
    if ($intent === 'GREETING') {
        $pose='wave'; $motion='wave';
        $reply=$vi?'Xin chào! Mình là Aurora. Mình có thể chọn phim theo sở thích, tìm suất chiếu, kiểm tra giá vé và hướng dẫn đặt ghế cho bạn.':'Hello! I am Aurora. I can recommend movies, find showtimes, check ticket prices and guide your booking.';
    } elseif ($intent === 'MOVIE_RECOMMENDATION') {
        $pose='intro'; $motion='clap';
        $recommendations=aurora_ai_recommendations($db,$genre,$userId);
        $reply=$recommendations?($vi?($genre!==''?'Mình đã chọn các phim '.$genre.' đáng xem nhất và còn suất chiếu trên hệ thống Aurora:':'Dựa trên phim đang chiếu và lịch chiếu thực tế, đây là những lựa chọn nổi bật cho bạn:'):'Based on Aurora’s live catalogue and showtimes, these are my top picks for you:'):($vi?'Hiện chưa có phim phù hợp đang mở bán. Bạn có thể mở danh sách phim để xem các tựa sắp chiếu.':'There are no matching movies on sale right now. Open the movie catalogue to see upcoming titles.');
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Xem tất cả phim':'Browse all movies');
    } elseif ($intent === 'ROOM_AVAILABILITY') {
        $pose='advisor';$motion='point';$room=aurora_ai_room_availability($db,$message);
        if($room['status']==='NEED_ROOM'){
            $reply=$vi?'Bạn cho mình biết số phòng chiếu và cụm rạp để kiểm tra chính xác nhé. Ví dụ: "Phòng 05 tại Aurora Q1 còn bao nhiêu ghế trong suất gần nhất?"':'Please provide the screen number and cinema, for example: "How many seats are left in Room 05 at Aurora Q1?"';
        }elseif($room['status']==='AMBIGUOUS'){
            $reply=$vi?'Mình tìm thấy nhiều phòng số '.$room['roomNumber'].': '.implode('; ',$room['options']).'. Bạn muốn kiểm tra cụm rạp nào?':'I found several Room '.$room['roomNumber'].' screens: '.implode('; ',$room['options']).'. Which cinema should I check?';
        }elseif($room['status']==='NOT_FOUND'){
            $reply=$vi?'Mình chưa tìm thấy phòng số '.$room['roomNumber'].' tại cụm rạp bạn nêu. Bạn kiểm tra lại tên rạp hoặc số phòng giúp mình nhé.':'I could not find Room '.$room['roomNumber'].' at the requested cinema. Please check the cinema name or room number.';
        }elseif($room['status']==='NO_SHOWTIME'){
            $reply=$vi?$room['screenName'].' tại '.$room['theaterName'].' có '.$room['totalSeats'].' ghế, nhưng hiện chưa có suất chiếu sắp tới mở bán để xác định số ghế trống.':$room['screenName'].' at '.$room['theaterName'].' has '.$room['totalSeats'].' seats, but no upcoming showtime is on sale to check availability.';
        }elseif($room['status']==='MISSING_SEAT_MAP'){
            $reply=$vi?'Mình chưa thể xác định sức chứa vì phòng chiếu chưa có sơ đồ ghế. Vui lòng liên hệ nhân viên Aurora để kiểm tra.':'I cannot determine capacity because this screen has no seat map. Please contact Aurora support.';
        }else{
            $showtimeLabel=date('H:i d/m/Y',strtotime($room['startsAt']));
            $reply=$vi?$room['screenName'].' tại '.$room['theaterName'].' có '.$room['totalSeats'].' ghế. Suất gần nhất lúc '.$showtimeLabel.' cho phim "'.$room['movieTitle'].'" còn '.$room['availableSeats'].' ghế có thể chọn. Số ghế trống thay đổi theo từng suất và đã loại trừ ghế đã đặt, đang giữ hoặc bị khóa.':$room['screenName'].' at '.$room['theaterName'].' has '.$room['totalSeats'].' seats. The next showtime, '.$room['movieTitle'].' at '.$showtimeLabel.', has '.$room['availableSeats'].' seats available. Availability varies by showtime and excludes booked, held and locked seats.';
        }
        $actions[]=array('type'=>'OPEN_SCHEDULE','label'=>$vi?'Mở lịch chiếu':'Open showtimes');
    } elseif ($intent === 'SHOWTIME') {
        $pose='notify'; $motion='announce';
        $asksRoom=aurora_ai_has_any(aurora_ai_search_text($message),array('phong chieu','phong nao','room','screen'));
        $requestedDate=aurora_ai_showtime_date($message);
        if($requestedDate!==null){
            $recommendations=aurora_ai_recommendations_for_date($db,$requestedDate,$matchedMovie?(int)$matchedMovie['id']:0);
            $dateLabel=date('d/m/Y',strtotime($requestedDate));
            if($recommendations){
                $movieCount=count($recommendations);
                if($matchedMovie){
                    $showtimeCount=(int)$recommendations[0]['upcomingShowtimeCount'];
                    $reply=$vi?'Phim “'.$recommendations[0]['title'].'” có '.$showtimeCount.' suất chiếu còn mở bán ngày '.$dateLabel.'. Mình hiển thị giờ chiếu, rạp và giá vé bên dưới.':'“'.$recommendations[0]['title'].'” has '.$showtimeCount.' showtimes on sale on '.$dateLabel.'. See times, cinemas and prices below.';
                }else{
                    $reply=$vi?'Ngày '.$dateLabel.' có lịch chiếu của '.$movieCount.' phim đang mở bán. Mình lấy danh sách và giờ chiếu trực tiếp từ Aurora:':'There are '.$movieCount.' movies with showtimes on sale on '.$dateLabel.'. Here is the live list from Aurora:';
                }
            }else{
                $reply=$matchedMovie?($vi?'Phim “'.$matchedMovie['title'].'” hiện không có suất chiếu mở bán ngày '.$dateLabel.'.':'“'.$matchedMovie['title'].'” has no showtimes on sale on '.$dateLabel.'.'):($vi?'Mình chưa tìm thấy phim có suất chiếu mở bán ngày '.$dateLabel.'.':'I could not find movies with showtimes on sale on '.$dateLabel.'.');
            }
        }else{
            $recommendations=$matchedMovie?array($matchedMovie):aurora_ai_recommendations($db,$genre,$userId);
            if($matchedMovie){
                $showtimes=$matchedMovie['nextShowtimes'];
                if(count($showtimes)){
                    if($asksRoom){
                        $roomLabels=array();
                        foreach(array_slice($showtimes,0,3) as $showtime){
                            $location=trim((string)$showtime['theaterName']);
                            $screen=trim((string)$showtime['screenName']);
                            if($screen!=='')$location.=', '.$screen;
                            if($location!==''&&!in_array($location,$roomLabels,true))$roomLabels[]=$location;
                        }
                        if($roomLabels){
                            $roomList=implode('; ',$roomLabels);
                            $reply=$vi?'Các suất gần nhất của phim "'.$matchedMovie['title'].'" đang chiếu tại: '.$roomList.'. Mình hiển thị giờ và giá từng suất bên dưới.':'The next showtimes for "'.$matchedMovie['title'].'" are in: '.$roomList.'. See each time and price below.';
                        }else{
                            $reply=$vi?'Mình chưa có thông tin phòng chiếu cho các suất gần nhất của phim "'.$matchedMovie['title'].'". Vui lòng chọn một suất bên dưới để xem chi tiết.':'I do not have room details for the next showtimes of "'.$matchedMovie['title'].'". Select a showtime below for details.';
                        }
                    }else{
                        $reply=$vi?'Mình đã tìm thấy '.count($showtimes).' suất gần nhất của "'.$matchedMovie['title'].'". Thời gian, phòng chiếu và giá được hiển thị bên dưới.':'I found the next '.count($showtimes).' sessions for "'.$matchedMovie['title'].'". Times, screens and prices are shown below.';
                    }
                }else{
                    $reply=$vi?'Phim "'.$matchedMovie['title'].'" hiện không có suất chiếu nào đang mở bán.':'"'.$matchedMovie['title'].'" has no showtimes on sale right now.';
                }
            }elseif($recommendations){
                $reply=$vi?'Mình đã kiểm tra lịch chiếu đang mở bán. Chọn một phim bên dưới hoặc mở lịch theo rạp để xem giờ chiếu chính xác.':'I checked the showtimes currently on sale. Pick a movie below or open the cinema schedule for exact times.';
            }else{
                $reply=$vi?'Hiện chưa có suất chiếu nào đang mở bán. Bạn hãy mở lịch chiếu để kiểm tra lại theo ngày và rạp.':'There are no showtimes on sale right now. Open the schedule to check another date or cinema.';
            }
        }
        $actions[]=array('type'=>'OPEN_SCHEDULE','label'=>$vi?'Mở lịch chiếu':'Open showtimes');
    } elseif ($intent === 'MOVIE_INFO') {
        $pose='intro';$motion='clap';
        if(!$matchedMovie){$recommendations=aurora_ai_recommendations($db,$genre,$userId);$reply=$vi?'Bạn muốn tìm hiểu phim nào? Mình gợi ý một vài phim nổi bật đang có trong kho Aurora bên dưới. Hãy chọn phim hoặc nhập tên phim để xem nội dung, độ tuổi và lịch chiếu.':'Which movie would you like to know about? Choose a live title below or type its name.';}
        else {$recommendations=array($matchedMovie);$price=$matchedMovie['minTicketPrice']!==null?number_format($matchedMovie['minTicketPrice'],0,',','.').'đ':'chưa mở bán';$reply=$vi?'“'.$matchedMovie['title'].'” — '.$matchedMovie['description'].' Thời lượng '.$matchedMovie['durationMinutes'].' phút, phân loại '.$matchedMovie['ageRating'].', định dạng '.$matchedMovie['format'].'. Giá suất gần nhất: '.$price.'.':'“'.$matchedMovie['title'].'” — '.$matchedMovie['description'].' Runtime: '.$matchedMovie['durationMinutes'].' minutes, rating '.$matchedMovie['ageRating'].', format '.$matchedMovie['format'].'.';}
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Khám phá phim':'Explore movies');
    } elseif ($intent === 'TICKET_PRICE') {
        $pose='advisor'; $motion='point';
        $now=$db->real_escape_string(aurora_vietnam_now()); $price=$db->query("SELECT MIN(ticket_price) min_price,MAX(ticket_price) max_price FROM showtimes WHERE status='OPEN' AND starts_at>'{$now}'"); $min=0;$max=0; // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
        if($price&&($row=$price->fetch_assoc())){$min=(float)$row['min_price'];$max=(float)$row['max_price'];}
        if($min<=0){$ticketPrice=$db->query("SELECT MIN(price) min_price,MAX(price) max_price FROM ticket_types WHERE status='active' AND price>0 AND UPPER(code) NOT LIKE '%TEST%'");if($ticketPrice&&($ticketRow=$ticketPrice->fetch_assoc())){$min=(float)$ticketRow['min_price'];$max=(float)$ticketRow['max_price'];}}
        $range=$min>0?number_format($min,0,',','.').'đ'.($max>$min?' - '.number_format($max,0,',','.').'đ':''):'';
        $reply=$vi?($range!==''?'Mức giá vé đang áp dụng trong aurora_db từ '.$range.'. Giá cuối cùng phụ thuộc loại vé, ghế, định dạng phim, ngày và khung giờ.':'Hiện chưa có chính sách giá hoạt động. Bạn có thể mở bảng giá để kiểm tra lại.') : ($range!==''?'Active ticket prices in aurora_db range from '.$range.'. Final prices depend on ticket type, seat, format, date and time.':'There is no active pricing policy right now.');
        $actions[]=array('type'=>'OPEN_PRICES','label'=>$vi?'Xem bảng giá':'View ticket prices');
    } elseif ($intent === 'SEAT') {
        $pose='thinking'; $motion='think';
        $reply=$vi?'Ghế giữa phòng, cách màn hình khoảng hai phần ba chiều dài thường cho góc nhìn và âm thanh cân bằng nhất. Khi đặt vé, sơ đồ sẽ hiển thị ghế thường, VIP, ghế đôi và ghế đã bán theo màu.':'Seats near the horizontal center, about two-thirds back, usually provide the most balanced view and sound.';
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Chọn phim và ghế':'Choose movie & seats');
    } elseif ($intent === 'BOOKING') {
        $pose='intro'; $motion='clap';
        $reply=$vi?'Bạn chọn Phim → suất chiếu → ghế → ưu đãi → phương thức thanh toán. Vé điện tử sẽ xuất hiện trong tài khoản sau khi thanh toán thành công.':'Choose Movie → showtime → seats → offer → payment. Your e-ticket appears in your account after successful payment.';
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Đặt vé ngay':'Book now');
    } elseif ($intent === 'BOOKING_STATUS') {
        $pose='advisor';$motion='point';$code='';
        if(preg_match('/\b(?:AUR|POS)-[A-Z0-9]{6,20}\b/i',$message,$matches))$code=strtoupper($matches[0]);
        if($userId<=0){$reply=$vi?'Để bảo vệ thông tin đơn vé, bạn vui lòng đăng nhập rồi gửi mã đặt vé (ví dụ AUR-XXXXXXXXXX).':'Please sign in and send your booking code so I can securely check its status.';$actions[]=array('type'=>'OPEN_MEMBERSHIP','label'=>$vi?'Đăng nhập tài khoản':'Sign in');}
        elseif($code===''){$reply=$vi?'Bạn hãy gửi mã đặt vé bắt đầu bằng AUR- hoặc POS-. Mình chỉ tra cứu đơn thuộc đúng tài khoản đang đăng nhập.':'Send the booking code beginning with AUR- or POS-. I only check bookings owned by your signed-in account.';$actions[]=array('type'=>'OPEN_BOOKINGS','label'=>$vi?'Xem vé của tôi':'My tickets');}
        else {$safe=$db->real_escape_string($code);$result=$db->query("SELECT b.booking_code,b.status,b.total_amount,st.starts_at,m.title,t.name theater_name FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN movies m ON m.id=st.movie_id INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN theaters t ON t.id=sc.theater_id WHERE b.booking_code='{$safe}' AND b.user_id=".(int)$userId.' LIMIT 1');$booking=$result?$result->fetch_assoc():null;if(!$booking)$reply=$vi?'Không tìm thấy mã '.$code.' trong tài khoản này. Vui lòng kiểm tra lại mã hoặc gửi yêu cầu hỗ trợ nếu giao dịch đã bị trừ tiền.':'I could not find '.$code.' in this account.';else{$labels=array('PENDING'=>'đang chờ thanh toán','PAID'=>'đã thanh toán','CANCELLED'=>'đã hủy','EXPIRED'=>'đã hết hạn');$status=isset($labels[$booking['status']])?$labels[$booking['status']]:$booking['status'];$reply=$vi?'Đơn '.$booking['booking_code'].' '.$status.'. Phim “'.$booking['title'].'”, rạp '.$booking['theater_name'].', giờ chiếu '.date('H:i d/m/Y',strtotime($booking['starts_at'])).', tổng tiền '.number_format((float)$booking['total_amount'],0,',','.').'đ.':'Booking '.$booking['booking_code'].' status: '.$booking['status'].'. “'.$booking['title'].'” at '.$booking['theater_name'].'.';}$actions[]=array('type'=>'OPEN_BOOKINGS','label'=>$vi?'Mở vé của tôi':'My tickets');}
    } elseif ($intent === 'PROMOTION') {
        $pose='notify'; $motion='announce';
        $now=$db->real_escape_string(aurora_vietnam_now());$offer=$db->query("SELECT code,name,discount_type,discount_value FROM vouchers WHERE status='active' AND starts_at<='{$now}' AND ends_at>='{$now}' AND (usage_limit=0 OR used_count<usage_limit) ORDER BY is_featured DESC,sort_order ASC,id DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `vouchers`
        $featured=$offer?$offer->fetch_assoc():null;
        if($featured){$value=$featured['discount_type']==='percent'?number_format((float)$featured['discount_value'],0,',','.').'%':number_format((float)$featured['discount_value'],0,',','.').'đ';$reply=$vi?'Ưu đãi nổi bật hiện tại là “'.$featured['name'].'” (mã '.$featured['code'].', giảm '.$value.'). Bạn có thể xem điều kiện và áp dụng ở bước thanh toán.':'A featured offer is “'.$featured['name'].'” (code '.$featured['code'].', '.$value.' off). View its terms and apply it at checkout.';}else{$reply=$vi?'Hiện chưa có voucher nào còn hiệu lực. Bạn có thể mở trang Ưu đãi để theo dõi chương trình mới.':'There are no active vouchers right now. Open Offers to watch for new promotions.';}
        $actions[]=array('type'=>'OPEN_OFFERS','label'=>$vi?'Xem ưu đãi':'View offers');
    } elseif ($intent === 'MEMBERSHIP') {
        $pose='thanks'; $motion='heart';
        $reply=$vi?'Thành viên Aurora được tích điểm từ đơn vé đã thanh toán, theo dõi hạng thẻ và đổi quyền lợi trong trang tài khoản.':'Aurora members earn points from paid bookings and can track tier benefits in their account.';
        $actions[]=array('type'=>'OPEN_MEMBERSHIP','label'=>$vi?'Quyền lợi thành viên':'Membership benefits');
    } elseif ($intent === 'THEATER') {
        $pose='notify';$motion='announce';$now=$db->real_escape_string(aurora_vietnam_now());$result=$db->query("SELECT t.id,t.name,t.address,t.city,(SELECT COUNT(*) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE sc.theater_id=t.id AND st.status='OPEN' AND st.starts_at>'{$now}') upcoming FROM theaters t ORDER BY upcoming DESC,t.name LIMIT 5");$lines=array();if($result)while($row=$result->fetch_assoc())$lines[]=$row['name'].' — '.$row['address'].' ('.(int)$row['upcoming'].' suất sắp tới)';$reply=$vi?(count($lines)?"Các cụm rạp Aurora hiện có:\n• ".implode("\n• ",$lines):'Hiện chưa có dữ liệu cụm rạp.'):'Aurora cinemas: '.implode('; ',$lines);$actions[]=array('type'=>'OPEN_THEATERS','label'=>$vi?'Xem hệ thống rạp':'View cinemas'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
    } elseif ($intent === 'POLICY_CANCEL') {
        $pose='advisor'; $motion='point';
        $faq=aurora_ai_faq_match($db,$message);
        $reply=$faq ? $faq['answer_text'] : ($vi
            ? 'Theo quy định của AURORA CINEMA, vé đã đặt và thanh toán trực tuyến không hỗ trợ tự hủy hoặc đổi suất trực tiếp trên website. Trường hợp bạn gặp sự cố giao dịch (đã chuyển khoản nhưng chưa nhận vé hoặc chuyển nhầm), vui lòng mở Trung tâm hỗ trợ và gửi kèm mã đơn (AUR-...) để bộ phận Kế toán đối soát và xử lý cho bạn nhé.'
            : 'Online paid tickets at AURORA CINEMA cannot be self-cancelled. If you experienced a payment issue, please submit a request in the Support Center with your booking code (AUR-...) for our Accounting team to verify.');
        $actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Gửi yêu cầu hỗ trợ':'Open support');
    } elseif ($intent === 'CONCESSION') {
        $pose='intro'; $motion='clap';
        $catalog=aurora_ai_concessions($db);
        $lines=array();
        foreach($catalog as $c){
            $lines[]=$c['name'].' ('.number_format((float)$c['price'],0,',','.').'đ)';
            if(count($actions)<4){
                $actions[]=array('type'=>'SEND_PROMPT','label'=>'🍿 +1 '.$c['name'].' ('.number_format((float)$c['price'],0,',','.').'đ)','prompt'=>'Thêm 1 '.$c['name']);
            }
        }
        if($activeDraft){
            $actions[]=array('type'=>'SEND_PROMPT','label'=>'⏭️ Bỏ qua (không lấy combo)','prompt'=>'Bỏ qua combo');
        }
        $reply=$vi
            ? (count($lines) ? "🍿 Các combo bắp nước đang phục vụ tại AURORA CINEMA:\n• ".implode("\n• ",$lines)."\n👉 Bấm chọn combo bên dưới để thêm ngay vào đơn đặt vé của bạn nhé!" : 'Bạn có thể chọn thêm combo bắp nước trực tiếp ở bước đặt vé hoặc mua tại quầy POS của rạp.')
            : (count($lines) ? 'Available combos: '.implode(', ',$lines).'. Tap a combo below to add it!' : 'Combos can be added during online booking.');
        if(!count($actions))$actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Đặt vé & combo':'Book tickets & combos');
    } elseif ($intent === 'PAYMENT') {
        $pose='advisor'; $motion='point';
        $reply=$vi
            ? 'AURORA CINEMA hỗ trợ thanh toán trực tuyến qua VietQR động (đối soát tự động 24/7 qua SePay – MB Bank) và cổng VNPAY. Khi xác nhận ghế, hệ thống giữ chỗ tối đa 10 phút; ngay sau khi thanh toán khớp số tiền và mã đơn, vé điện tử mã QR sẽ gửi về Email và mục Vé của tôi (bạn chỉ cần đưa mã QR khi vào rạp, không cần in vé giấy).'
            : 'AURORA CINEMA supports dynamic VietQR (auto-verified via SePay – MB Bank) and VNPAY. Seats are held for 10 minutes; once paid, your QR e-ticket is sent to your email and My Tickets.';
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Đặt vé ngay':'Book now');
    } elseif ($intent === 'AGE_POLICY') {
        $pose='advisor'; $motion='point';
        $reply=$vi
            ? "Quy định phân loại độ tuổi tại AURORA CINEMA:\n• P: Phổ biến cho mọi lứa tuổi.\n• K: Dưới 13 tuổi cần có cha mẹ/người giám hộ đi kèm.\n• T13 / T16 / T18: Dành cho khán giả từ đủ 13 / 16 / 18 tuổi trở lên (vui lòng mang CCCD/thẻ học sinh để đối chiếu khi vào rạp)."
            : 'Age ratings at AURORA CINEMA: P (All ages), K (Under 13 with guardian), T13 / T16 / T18 (Viewers aged 13 / 16 / 18 and above; ID required at entry).';
        $actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Xem danh mục phim':'Browse movies');
    } elseif ($intent === 'FAQ') {
        $pose='advisor';$motion='point';$faq=aurora_ai_faq_match($db,$message);$reply=$faq?$faq['answer_text']:($vi?'Mình chưa tìm thấy câu trả lời chính xác trong trung tâm trợ giúp. Bạn có thể gửi yêu cầu để nhân viên Aurora kiểm tra trường hợp cụ thể.':'I could not find an exact answer in the help center. Please submit a support request.');$actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Xem trung tâm trợ giúp':'Open help center');
    } elseif ($intent === 'SUPPORT') {
        $pose='advisor'; $motion='point';
        $reply=$vi?'Mình có thể giải đáp nhanh tại đây. Với giao dịch cần kiểm tra, hãy mở Trung tâm hỗ trợ để gửi yêu cầu kèm thông tin đơn vé.':'I can answer quick questions here. For transaction checks, open Support and submit your booking details.';
        $actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Mở trung tâm hỗ trợ':'Open support');
    } else {
        $faq=aurora_ai_faq_match($db,$message);
        if($faq){$pose='advisor';$motion='point';$intent='FAQ';$reply=$faq['answer_text'];$actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Xem thêm trợ giúp':'More help');}
        else {
            $ragReply=aurora_ai_gemini_rag_reply($db,$message,$language);
            if($ragReply!==null){$pose='advisor';$motion='point';$intent='GEMINI_RAG';$reply=$ragReply;$actions[]=array('type'=>'OPEN_MOVIES','label'=>$vi?'Xem phim đang chiếu':'Browse movies');}
            else {$pose='thinking'; $motion='think';$reply=$vi?'Mình có thể hỗ trợ bạn xem phim đang chiếu, lịch chiếu hôm nay/ngày mai, giá vé, combo bắp nước, thanh toán VietQR–SePay, quy định độ tuổi hoặc kiểm tra mã vé (AUR-...). Bạn muốn hỏi về nội dung nào nhé?':'I can help with movies on sale, showtimes, ticket prices, combos, VietQR–SePay payment, age ratings, or booking codes (AUR-...). What would you like to check?';}
        }
    }
    $res = array('reply'=>$reply,'intent'=>$intent,'pose'=>$pose,'motion'=>$motion,'recommendations'=>$recommendations,'actions'=>$actions);
    if ($activeDraft) $res['bookingDraft'] = $activeDraft;
    return $res;
}

function aurora_ai_profile($db, $userId) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_profile()
    if ($userId <= 0) return null;
    $now=aurora_vietnam_now(); $result=$db->query('SELECT onboarding_status,onboarding_step,preferred_genres FROM customer_ai_profiles WHERE user_id='.(int)$userId.' LIMIT 1'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_profiles`
    if (!$result || !$result->num_rows) {
        // A missing profile means this customer has not seen the assistant tour yet.
        // This remains deterministic without relying on a deployment-date cutoff.
        $status='PENDING';
        $nowEsc=$db->real_escape_string($now); $db->query("INSERT INTO customer_ai_profiles(user_id,onboarding_status,onboarding_step,first_seen_at,last_seen_at,updated_at) VALUES(".(int)$userId.",'{$status}',0,'{$nowEsc}','{$nowEsc}','{$nowEsc}')"); // Thêm bản ghi mới (INSERT) vào bảng `customer_ai_profiles`
        return array('status'=>$status,'step'=>0,'preferredGenres'=>'');
    }
    $row=$result->fetch_assoc(); $nowEsc=$db->real_escape_string($now); $db->query("UPDATE customer_ai_profiles SET last_seen_at='{$nowEsc}',updated_at='{$nowEsc}' WHERE user_id=".(int)$userId); // Cập nhật dữ liệu (UPDATE) trên bảng `customer_ai_profiles`
    return array('status'=>$row['onboarding_status'],'step'=>(int)$row['onboarding_step'],'preferredGenres'=>$row['preferred_genres']);
}

function aurora_ai_conversation($db, $userId, $language, $createIfMissing) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_conversation()
    $session=$db->real_escape_string(aurora_ai_session_key()); $where=$userId>0?'user_id='.(int)$userId:"session_key='{$session}'";
    $result=$db->query("SELECT id,conversation_key FROM customer_ai_conversations WHERE {$where} AND status='ACTIVE' ORDER BY updated_at DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_conversations`
    if ($result && ($row=$result->fetch_assoc())) {
        if($userId>0)$db->query("UPDATE customer_ai_conversations SET session_key='{$session}',language='".$db->real_escape_string($language)."' WHERE id=".(int)$row['id']); // Cập nhật dữ liệu (UPDATE) trên bảng `customer_ai_conversations`
        return array('id'=>(int)$row['id'],'key'=>$row['conversation_key']);
    }
    // Preserve questions asked before login by attaching the active guest
    // conversation to the customer as soon as authentication succeeds.
    if ($userId > 0) {
        $guest=$db->query("SELECT id,conversation_key FROM customer_ai_conversations WHERE session_key='{$session}' AND user_id IS NULL AND status='ACTIVE' ORDER BY updated_at DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_conversations`
        if($guest&&($guestRow=$guest->fetch_assoc())){$id=(int)$guestRow['id'];$db->query("UPDATE customer_ai_conversations SET user_id=".(int)$userId.",language='".$db->real_escape_string($language)."' WHERE id={$id}");return array('id'=>$id,'key'=>$guestRow['conversation_key']);}
    }
    if (!$createIfMissing) return array('id'=>0,'key'=>'');
    $key='AIA'.strtoupper(substr(sha1(aurora_ai_session_key().microtime(true).mt_rand()),0,20)); $now=$db->real_escape_string(aurora_vietnam_now()); $lang=$db->real_escape_string($language);
    if(!$db->query("INSERT INTO customer_ai_conversations(conversation_key,session_key,user_id,language,status,created_at,updated_at) VALUES('".$db->real_escape_string($key)."','{$session}',".($userId>0?(int)$userId:'NULL').",'{$lang}','ACTIVE','{$now}','{$now}')"))return false; // Thêm bản ghi mới (INSERT) vào bảng `customer_ai_conversations`
    return array('id'=>(int)$db->insert_id,'key'=>$key);
}

function aurora_ai_log_event($db,$userId,$eventType,$stepKey,$metadata) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_log_event()
    $jsonValue=aurora_ai_json_for_storage($metadata,4096);
    if($jsonValue===false)return false;
    $session=$db->real_escape_string(aurora_ai_session_key());$type=$db->real_escape_string(aurora_ai_clean_text($eventType,40));$step=$db->real_escape_string(aurora_ai_clean_text($stepKey,60));$json=$db->real_escape_string($jsonValue);$now=$db->real_escape_string(aurora_vietnam_now());
    return (bool)$db->query("INSERT INTO customer_ai_events(session_key,user_id,event_type,step_key,metadata_json,created_at) VALUES('{$session}',".($userId>0?(int)$userId:'NULL').",'{$type}','{$step}','{$json}','{$now}')"); // Thêm bản ghi mới (INSERT) vào bảng `customer_ai_events`
}

function aurora_ai_message_payload($row) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_message_payload()
    $meta=json_decode(isset($row['metadata_json'])?(string)$row['metadata_json']:'',true);
    if(!is_array($meta))$meta=array();
    return array(
        'id'=>(int)$row['id'],
        'sender'=>$row['sender'],
        'text'=>$row['message_text'],
        'intent'=>isset($row['intent'])?$row['intent']:null,
        'pose'=>isset($meta['pose'])?$meta['pose']:'advisor',
        'motion'=>isset($meta['motion'])?$meta['motion']:'point',
        'recommendations'=>isset($meta['recommendations'])&&is_array($meta['recommendations'])?$meta['recommendations']:array(),
        'actions'=>isset($meta['actions'])&&is_array($meta['actions'])?$meta['actions']:array(),
        'bookingDraft'=>isset($meta['bookingDraft'])&&is_array($meta['bookingDraft'])?$meta['bookingDraft']:null,
        'seatMap'=>isset($meta['seatMap'])&&is_array($meta['seatMap'])?$meta['seatMap']:null,
        'autoExecuteAction'=>!empty($meta['autoExecuteAction']),
        'clientMessageId'=>isset($row['client_message_id'])&&$row['client_message_id']!==''?$row['client_message_id']:null,
        'createdAt'=>$row['created_at']
    );
}

function aurora_ai_find_client_message($db,$conversationId,$clientMessageId,$sender) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_find_client_message()
    if($clientMessageId==='')return null;
    $client=$db->real_escape_string($clientMessageId);$senderSafe=$db->real_escape_string($sender);
    $result=$db->query("SELECT id,sender,message_text,intent,metadata_json,client_message_id,created_at FROM customer_ai_messages WHERE conversation_id=".(int)$conversationId." AND sender='{$senderSafe}' AND client_message_id='{$client}' ORDER BY id DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_messages`
    return $result&&($row=$result->fetch_assoc())?$row:null;
}

function aurora_ai_handle($db, $resource) { // Hàm Backend xử lý nghiệp vụ: aurora_ai_handle()
    $assistantResources=array('ai_assistant','ai_onboarding','ai_mascot_event');
    $mascotResources=array('mascot_config','mascot_event','mascot_stats');
    if (!in_array($resource,$assistantResources,true) && !in_array($resource,$mascotResources,true)) return;
    $verifiedAdminId=0;
    if($resource==='mascot_stats'||($resource==='mascot_config'&&$_SERVER['REQUEST_METHOD']==='POST'))$verifiedAdminId=aurora_mascot_require_admin($db);
    if (!aurora_ai_ensure_schema($db)) { aurora_ai_log_db_failure('assistant schema preparation',$db); aurora_response(array('message'=>'Không thể chuẩn bị dữ liệu trợ lý lúc này.'),500); }
    if (!aurora_mascot_ensure_schema($db)) { aurora_ai_log_db_failure('mascot schema preparation',$db); aurora_response(array('message'=>'Không thể chuẩn bị dữ liệu linh vật lúc này.'),500); }
    $userId=aurora_user_id(); $language=isset($_GET['language'])&&$_GET['language']==='en'?'en':'vi';
    if ($resource === 'mascot_config') {
        if($_SERVER['REQUEST_METHOD']==='GET')aurora_response(aurora_mascot_config_payload($db),200);
        aurora_method('POST');$adminId=$verifiedAdminId;$body=aurora_body();
        $allowed=array('body_color','accent_color','cheek_color','eye_color','scarf_color','film_color','mascot_name','mascot_slogan','idle_animation','enable_shadow','enable_particles','scale_factor','ambient_light','point_light_x','point_light_y','point_light_z');
        $colorKeys=array('body_color','accent_color','cheek_color','eye_color','scarf_color','film_color');
        $updated=array();$now=$db->real_escape_string(aurora_vietnam_now());
        foreach($allowed as $key){
            if(!array_key_exists($key,$body))continue;
            $value=aurora_ai_clean_text($body[$key],$key==='mascot_slogan'?180:80);
            if(in_array($key,$colorKeys,true)&&!preg_match('/^#[0-9A-Fa-f]{6}$/',$value))aurora_response(array('message'=>'Mã màu '.$key.' không hợp lệ.'),422);
            if(in_array($key,array('enable_shadow','enable_particles'),true))$value=($value==='1'||$value==='true')?'1':'0';
            if($key==='idle_animation'&&!in_array($value,array('float','bounce','sway'),true))aurora_response(array('message'=>'Kiểu chuyển động nghỉ không hợp lệ.'),422);
            if($key==='scale_factor')$value=(string)max(.75,min(1.35,(float)$value));
            if($key==='ambient_light')$value=(string)max(.2,min(1.2,(float)$value));
            if(in_array($key,array('point_light_x','point_light_y','point_light_z'),true))$value=(string)max(-50,min(50,(float)$value));
            if(($key==='mascot_name'||$key==='mascot_slogan')&&$value==='')aurora_response(array('message'=>'Tên và slogan linh vật không được để trống.'),422);
            $safeKey=$db->real_escape_string($key);$safeValue=$db->real_escape_string($value);
            if(!$db->query("UPDATE mascot_3d_config SET config_value='{$safeValue}',updated_by={$adminId},updated_at='{$now}' WHERE config_key='{$safeKey}'")){aurora_ai_log_db_failure('mascot config update',$db);aurora_response(array('message'=>'Không thể lưu cấu hình linh vật lúc này.'),500);}
            $updated[]=$key;
        }
        aurora_response(array('success'=>true,'updated'=>$updated,'config'=>aurora_mascot_config_payload($db),'source'=>'aurora_db'),200);
    }
    if ($resource === 'mascot_stats') {
        aurora_method('GET');
        $result=$db->query("SELECT COUNT(*) total_events_all_time,COUNT(DISTINCT COALESCE(CAST(user_id AS CHAR),CONCAT('guest:',session_key))) unique_users_all_time,SUM(CASE WHEN event_type='OPEN_CHAT' THEN 1 ELSE 0 END) total_chat_opens,SUM(CASE WHEN created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) THEN 1 ELSE 0 END) events_last_7d,SUM(CASE WHEN created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY) THEN 1 ELSE 0 END) events_today FROM mascot_3d_events"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `mascot_3d_events`
        if(!$result){aurora_ai_log_db_failure('mascot statistics query',$db);aurora_response(array('message'=>'Không thể tải thống kê linh vật lúc này.'),500);}
        $stats=$result->fetch_assoc();foreach($stats as $key=>$value)$stats[$key]=(int)$value;$stats['source']='aurora_db';aurora_response($stats,200);
    }
    if ($resource === 'mascot_event') {
        aurora_method('POST');$body=aurora_body();$eventType=isset($body['eventType'])?strtoupper(trim((string)$body['eventType'])):'';
        if(!aurora_mascot_payload_is_valid($body))aurora_response(array('message'=>'Dữ liệu sự kiện linh vật vượt quá giới hạn cho phép.'),422);
        $allowedEvents=array('CLICK','HOVER','EXPRESSION_CHANGE','POSE_CHANGE','OPEN_CHAT','CLOSE_CHAT','RUN_ACTION','OPEN_MOVIE','POSE_VIEW','IDLE_TIMEOUT');
        if(!in_array($eventType,$allowedEvents,true))aurora_response(array('message'=>'Sự kiện linh vật không hợp lệ.'),422);
        $allowedExpressions=array('happy','excited','curious','wink','love','surprised','focused','thinking','sad','announce');
        $allowedPoses=array('idle','wave','point','clap','think','heart','announce','bow','jump','spin','advisor','thinking','intro','notify','thanks');
        $expression=aurora_mascot_clean_enum(isset($body['expression'])?$body['expression']:'',$allowedExpressions,30);
        $pose=aurora_mascot_clean_enum(isset($body['pose'])?$body['pose']:'',$allowedPoses,30);
        $page=aurora_mascot_clean_context(isset($body['pageContext'])?$body['pageContext']:(isset($body['page'])?$body['page']:''),80);
        if($expression===false||$pose===false||$page===false)aurora_response(array('message'=>'Biểu cảm, tư thế hoặc ngữ cảnh trang không hợp lệ.'),422);
        if(!aurora_mascot_take_event_rate_slot()){header('Retry-After: 60');aurora_response(array('message'=>'Bạn đang gửi quá nhiều sự kiện linh vật. Vui lòng thử lại sau.'),429);}
        $body['eventType']=$eventType;$body['expression']=$expression;$body['pose']=$pose;$body['pageContext']=$page;
        if(!aurora_mascot_log_event($db,$userId,$eventType,$expression,$pose,$page,$body)){aurora_ai_log_db_failure('mascot event insert',$db);aurora_response(array('message'=>'Không thể lưu sự kiện linh vật lúc này.'),500);}
        aurora_response(array('success'=>true,'source'=>'aurora_db'),200);
    }
    if ($resource === 'ai_mascot_event') {
        aurora_method('POST'); $body=aurora_body();
        if(!aurora_mascot_payload_is_valid($body))aurora_response(array('message'=>'Dữ liệu sự kiện linh vật vượt quá giới hạn cho phép.'),422);
        $eventType=isset($body['eventType'])?strtoupper(trim((string)$body['eventType'])):'';
        $allowed=array('OPEN_CHAT','CLOSE_CHAT','RUN_ACTION','OPEN_MOVIE','POSE_VIEW','MESSAGE_HELPFUL','MESSAGE_UNHELPFUL');
        if(!in_array($eventType,$allowed,true))aurora_response(array('message'=>'Sự kiện linh vật không hợp lệ.'),422);
        $allowedExpressions=array('happy','excited','curious','wink','love','surprised','focused','thinking','sad','announce');
        $allowedPoses=array('idle','wave','point','clap','think','heart','announce','bow','jump','spin','advisor','thinking','intro','notify','thanks');
        $pose=aurora_mascot_clean_enum(isset($body['pose'])?$body['pose']:'',$allowedPoses,30);
        $expression=aurora_mascot_clean_enum(isset($body['expression'])?$body['expression']:'',$allowedExpressions,30);
        $trigger=aurora_mascot_clean_context(isset($body['trigger'])?$body['trigger']:'',60);
        $engine=aurora_mascot_clean_context(isset($body['engine'])?$body['engine']:'AURORA_CINEMATIC_RIG_V3',40);
        if($pose===false||$expression===false||$trigger===false||$engine===false)aurora_response(array('message'=>'Dữ liệu chuyển động linh vật không hợp lệ.'),422);
        if(!aurora_mascot_take_event_rate_slot()){header('Retry-After: 60');aurora_response(array('message'=>'Bạn đang gửi quá nhiều sự kiện linh vật. Vui lòng thử lại sau.'),429);}
        if(!aurora_ai_log_event($db,$userId,'MASCOT_'.$eventType,$pose,array('trigger'=>$trigger,'expression'=>$expression,'engine'=>$engine))){aurora_ai_log_db_failure('assistant mascot event insert',$db);aurora_response(array('message'=>'Không thể lưu sự kiện linh vật lúc này.'),500);}
        if(!aurora_mascot_log_event($db,$userId,$eventType,$expression,$pose,$trigger,array('engine'=>$engine))){aurora_ai_log_db_failure('mascot event mirror insert',$db);aurora_response(array('message'=>'Không thể lưu sự kiện linh vật lúc này.'),500);}
        aurora_response(array('ok'=>true,'source'=>'aurora_db'),200);
    }
    if ($resource === 'ai_onboarding') {
        aurora_method('POST'); $userId=aurora_require_customer($db,'Vui lòng đăng nhập để lưu tiến trình hướng dẫn.'); $body=aurora_body();
        if(!aurora_mascot_payload_is_valid($body))aurora_response(array('message'=>'Dữ liệu hướng dẫn vượt quá giới hạn cho phép.'),422);
        $operation=isset($body['operation'])?strtoupper(trim((string)$body['operation'])):'STEP';
        if(!in_array($operation,array('STEP','COMPLETE','SKIP'),true))aurora_response(array('message'=>'Thao tác hướng dẫn không hợp lệ.'),422);
        $step=isset($body['step'])?max(0,min(10,(int)$body['step'])):0;$stepKey=aurora_mascot_clean_context(isset($body['stepKey'])?$body['stepKey']:'',60);
        if($stepKey===false)aurora_response(array('message'=>'Mã bước hướng dẫn không hợp lệ.'),422);
        $profile=aurora_ai_profile($db,$userId); $now=$db->real_escape_string(aurora_vietnam_now());
        if($operation==='COMPLETE'||$operation==='SKIP'){$status=$operation==='COMPLETE'?'COMPLETED':'SKIPPED';$saved=$db->query("UPDATE customer_ai_profiles SET onboarding_status='{$status}',onboarding_step={$step},onboarding_completed_at='{$now}',updated_at='{$now}' WHERE user_id=".(int)$userId);}else{$saved=$db->query("UPDATE customer_ai_profiles SET onboarding_step={$step},updated_at='{$now}' WHERE user_id=".(int)$userId);}
        if(!$saved||!aurora_ai_log_event($db,$userId,'ONBOARDING_'.$operation,$stepKey,array('step'=>$step))){aurora_ai_log_db_failure('assistant onboarding update',$db);aurora_response(array('message'=>'Không thể lưu tiến trình hướng dẫn lúc này.'),500);}
        aurora_response(array('ok'=>true,'status'=>isset($status)?$status:$profile['status'],'step'=>$step),200);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') aurora_response(array('message'=>'Method Not Allowed'),405);
    $postBody=$_SERVER['REQUEST_METHOD']==='POST'?aurora_body():array();
    $profile=aurora_ai_profile($db,$userId); $conversation=aurora_ai_conversation($db,$userId,$language,$_SERVER['REQUEST_METHOD']==='POST');
    if(!is_array($conversation)||($_SERVER['REQUEST_METHOD']==='POST'&&empty($conversation['id']))){aurora_ai_log_db_failure('assistant conversation preparation',$db);aurora_response(array('message'=>'Không thể chuẩn bị cuộc hội thoại lúc này.'),500);}
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $messages=array();$rows=null;if((int)$conversation['id']>0)$rows=$db->query('SELECT id,sender,message_text,intent,metadata_json,client_message_id,created_at FROM customer_ai_messages WHERE conversation_id='.(int)$conversation['id'].' ORDER BY id DESC LIMIT 30'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_messages`
        if((int)$conversation['id']>0&&!$rows){aurora_ai_log_db_failure('assistant history query',$db);aurora_response(array('message'=>'Không thể tải lịch sử trợ lý lúc này.'),500);}
        if($rows)while($row=$rows->fetch_assoc())$messages[]=aurora_ai_message_payload($row);
        $messages=array_reverse($messages);
        aurora_response(array('conversationKey'=>$conversation['key'],'messages'=>$messages,'onboardingRequired'=>$profile!==null&&$profile['status']==='PENDING','onboardingStep'=>$profile!==null?(int)$profile['step']:0,'suggestions'=>$language==='en'?array('Recommend a movie','Upcoming showtimes','Aurora cinema locations','Check booking code'):array('Giới thiệu phim đang hot','Lịch chiếu sắp tới','Danh sách rạp Aurora','Kiểm tra mã đặt vé'),'capabilities'=>array('movies','showtimes','theaters','prices','offers','membership','booking_status','support_faq'),'source'=>'aurora_db'),200);
    }
    $body=$postBody;
    if(isset($body['operation'])&&strtoupper(trim((string)$body['operation']))==='RESET'){
        $now=$db->real_escape_string(aurora_vietnam_now());
        if(!$db->query("UPDATE customer_ai_conversations SET status='CLOSED',updated_at='{$now}' WHERE id=".(int)$conversation['id']." AND status='ACTIVE'")){aurora_ai_log_db_failure('assistant reset conversation',$db);aurora_response(array('message'=>'Không thể tạo cuộc trò chuyện mới lúc này.'),500);}
        aurora_ai_log_event($db,$userId,'CONVERSATION_RESET','new_chat',array('conversationKey'=>$conversation['key']));
        aurora_response(array('success'=>true,'source'=>'aurora_db'),200);
    }
    if(isset($body['language'])&&$body['language']==='en')$language='en'; $message=isset($body['message'])?aurora_ai_clean_text($body['message'],600):'';
    if($message==='')aurora_response(array('message'=>'Vui lòng nhập câu hỏi.'),422);
    $clientMessageId='';
    if(isset($body['clientMessageId'])&&trim((string)$body['clientMessageId'])!==''){
        $clientMessageId=trim((string)$body['clientMessageId']);
        if(aurora_ai_text_length($clientMessageId)>80||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,79}$/',$clientMessageId))aurora_response(array('message'=>'clientMessageId không hợp lệ.'),422);
    }
    if($clientMessageId!==''){
        $existingUserMessage=aurora_ai_find_client_message($db,$conversation['id'],$clientMessageId,'USER');
        if($existingUserMessage&&$existingUserMessage['message_text']!==$message)aurora_response(array('message'=>'clientMessageId đã được dùng cho một nội dung khác.'),409);
        $existingAssistantMessage=aurora_ai_find_client_message($db,$conversation['id'],$clientMessageId,'ASSISTANT');
        if($existingAssistantMessage)aurora_response(array('conversationKey'=>$conversation['key'],'message'=>aurora_ai_message_payload($existingAssistantMessage),'source'=>'aurora_db','idempotent'=>true),200);
        if($existingUserMessage)aurora_response(array('message'=>'Yêu cầu với clientMessageId này đang được xử lý. Vui lòng thử lại.'),409);
    }
    $hourAgo=$db->real_escape_string(date('Y-m-d H:i:s',strtotime(aurora_vietnam_now())-3600));
    $rate=$db->query('SELECT COUNT(*) total FROM customer_ai_messages WHERE conversation_id='.(int)$conversation['id']." AND sender='USER' AND created_at>='{$hourAgo}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_ai_messages`
    if(!$rate){aurora_ai_log_db_failure('assistant rate-limit query',$db);aurora_response(array('message'=>'Không thể xử lý câu hỏi lúc này.'),500);}
    $rateRow=$rate->fetch_assoc();if($rateRow&&(int)$rateRow['total']>=40)aurora_response(array('message'=>'Bạn đã gửi nhiều câu hỏi. Vui lòng thử lại sau ít phút.'),429);

    $answer=aurora_ai_reply($db,$message,$language,$userId,(int)$conversation['id']);
    $metadataPayload=array('pose'=>$answer['pose'],'motion'=>$answer['motion'],'recommendations'=>$answer['recommendations'],'actions'=>$answer['actions']);
    if(isset($answer['bookingDraft'])&&is_array($answer['bookingDraft']))$metadataPayload['bookingDraft']=$answer['bookingDraft'];
    if(isset($answer['seatMap'])&&is_array($answer['seatMap']))$metadataPayload['seatMap']=$answer['seatMap'];
    if(!empty($answer['autoExecuteAction']))$metadataPayload['autoExecuteAction']=true;
    $metadataValue=aurora_ai_json_for_storage($metadataPayload,60000);
    if($metadataValue===false)aurora_response(array('message'=>'Không thể chuẩn bị phản hồi trợ lý lúc này.'),500);
    $nowValue=aurora_vietnam_now();$now=$db->real_escape_string($nowValue);$text=$db->real_escape_string($message);
    $reply=$db->real_escape_string(aurora_ai_clean_text($answer['reply'],2000));$intent=$db->real_escape_string($answer['intent']);$metadata=$db->real_escape_string($metadataValue);$languageSafe=$db->real_escape_string($language);
    $clientSql=$clientMessageId!==''?"'".$db->real_escape_string($clientMessageId)."'":'NULL';
    if(!$db->autocommit(false)){aurora_ai_log_db_failure('assistant transaction start',$db);aurora_response(array('message'=>'Không thể lưu cuộc hội thoại lúc này.'),500);}
    try {
        if(!$db->query("INSERT INTO customer_ai_messages(conversation_id,client_message_id,sender,message_text,created_at) VALUES(".(int)$conversation['id'].",{$clientSql},'USER','{$text}','{$now}')"))throw new Exception('USER_MESSAGE_INSERT_FAILED'); // Thêm bản ghi mới (INSERT) vào bảng `customer_ai_messages`
        if(!$db->query("INSERT INTO customer_ai_messages(conversation_id,client_message_id,sender,message_text,intent,metadata_json,created_at) VALUES(".(int)$conversation['id'].",{$clientSql},'ASSISTANT','{$reply}','{$intent}','{$metadata}','{$now}')"))throw new Exception('ASSISTANT_MESSAGE_INSERT_FAILED'); // Thêm bản ghi mới (INSERT) vào bảng `customer_ai_messages`
        $messageId=(int)$db->insert_id;
        if(!$db->query("UPDATE customer_ai_conversations SET language='{$languageSafe}',updated_at='{$now}',last_message_at='{$now}' WHERE id=".(int)$conversation['id']))throw new Exception('CONVERSATION_UPDATE_FAILED'); // Cập nhật dữ liệu (UPDATE) trên bảng `customer_ai_conversations`
        if(!$db->commit())throw new Exception('CONVERSATION_COMMIT_FAILED'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        $db->autocommit(true);
    } catch (Exception $exception) {
        aurora_ai_log_db_failure('assistant conversation transaction',$db);
        $db->rollback();$db->autocommit(true); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
        if($clientMessageId!==''){
            $existingAssistantMessage=aurora_ai_find_client_message($db,$conversation['id'],$clientMessageId,'ASSISTANT');
            if($existingAssistantMessage)aurora_response(array('conversationKey'=>$conversation['key'],'message'=>aurora_ai_message_payload($existingAssistantMessage),'source'=>'aurora_db','idempotent'=>true),200);
        }
        aurora_response(array('message'=>'Không thể lưu cuộc hội thoại lúc này.'),500);
    }
    $messageRow=array('id'=>$messageId,'sender'=>'ASSISTANT','message_text'=>$answer['reply'],'intent'=>$answer['intent'],'metadata_json'=>$metadataValue,'client_message_id'=>$clientMessageId,'created_at'=>$nowValue);
    aurora_response(array('conversationKey'=>$conversation['key'],'message'=>aurora_ai_message_payload($messageRow),'source'=>'aurora_db','idempotent'=>false),200);
}
