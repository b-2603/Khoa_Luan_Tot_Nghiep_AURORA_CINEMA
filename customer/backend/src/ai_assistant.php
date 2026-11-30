<?php

// Aurora customer assistant. This file is loaded by public/api.php and keeps
// all assistant state in aurora_db. No external AI key or seed catalogue is
// required: recommendations are built from the live movie/showtime tables.

function aurora_ai_log_db_failure($context, $db) {
    if (!function_exists('error_log')) return;
    $errno = isset($db->errno) ? (int)$db->errno : 0;
    error_log('[Aurora assistant] '.$context.' failed (database errno '.$errno.').');
}

function aurora_ai_text_length($value) {
    $value = (string)$value;
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function aurora_ai_json_for_storage($value, $maxBytes) {
    $json = json_encode($value);
    if (!is_string($json) || strlen($json) > (int)$maxBytes) return false;
    return $json;
}

function aurora_ai_database_encoding($db) {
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

function aurora_ai_ensure_utf8mb4_table($db, $table) {
    if (!preg_match('/^[a-z0-9_]+$/', $table)) return false;
    $encoding = aurora_ai_database_encoding($db);
    $safeTable = $db->real_escape_string($table);
    $status = $db->query("SELECT TABLE_COLLATION AS Collation FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$safeTable}' LIMIT 1");
    if (!$status || !($row = $status->fetch_assoc())) return false;
    $collation = isset($row['Collation']) ? strtolower((string)$row['Collation']) : '';
    if ($collation === strtolower($encoding['collation'])) return true;
    return (bool)$db->query("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET {$encoding['charset']} COLLATE {$encoding['collation']}");
}

function aurora_ai_ensure_client_message_schema($db) {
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

function aurora_ai_ensure_schema($db) {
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

function aurora_mascot_ensure_schema($db) {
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

function aurora_mascot_config_payload($db) {
    $config=array();
    $rows=$db->query('SELECT config_key,config_value FROM mascot_3d_config ORDER BY id');
    if($rows)while($row=$rows->fetch_assoc())$config[$row['config_key']]=$row['config_value'];
    // Stable public metadata is additive; existing flat snake_case config keys remain unchanged.
    if(!isset($config['engine']))$config['engine']='AURORA_CINEMATIC_RIG_V3';
    if(!isset($config['engine_version']))$config['engine_version']='3.0.0';
    if(!isset($config['asset_root']))$config['asset_root']='/assets/aurora-assistant';
    if(!isset($config['asset_version']))$config['asset_version']='3';
    if(!isset($config['config_schema_version']))$config['config_schema_version']='2';
    return $config;
}

function aurora_mascot_require_admin($db) {
    $sessionUser=isset($_SESSION['tms_user'])&&is_array($_SESSION['tms_user'])?$_SESSION['tms_user']:array();
    $userId=isset($sessionUser['id'])?(int)$sessionUser['id']:aurora_user_id();
    if($userId<1)aurora_response(array('message'=>'Vui lòng đăng nhập tài khoản quản trị TMS.'),401);
    $row=$db->query('SELECT id,role,status FROM users WHERE id='.(int)$userId.' LIMIT 1');
    $user=$row?$row->fetch_assoc():null;
    if(!$user||$user['status']!=='active'||!in_array($user['role'],array('super_admin','admin'),true))aurora_response(array('message'=>'Chỉ Admin Tổng được truy cập chức năng quản trị linh vật.'),403);
    return (int)$user['id'];
}

function aurora_mascot_clean_enum($value, $allowed, $maxLength) {
    $value = strtolower(trim((string)$value));
    if ($value === '') return '';
    if (aurora_ai_text_length($value) > (int)$maxLength || !in_array($value, $allowed, true)) return false;
    return $value;
}

function aurora_mascot_clean_context($value, $maxLength) {
    $value = trim((string)$value);
    if ($value === '') return '';
    if (aurora_ai_text_length($value) > (int)$maxLength) return false;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/\-]*$/', $value)) return false;
    return $value;
}

function aurora_mascot_payload_is_valid($body) {
    return is_array($body) && aurora_ai_json_for_storage($body, 4096) !== false;
}

function aurora_mascot_take_event_rate_slot() {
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

function aurora_mascot_log_event($db,$userId,$eventType,$expression,$pose,$pageContext,$metadata) {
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
    return $db->query("INSERT INTO mascot_3d_events(session_key,user_id,event_type,expression,pose,page_context,metadata_json,ip_hash,created_at) VALUES('{$session}',".($userId>0?(int)$userId:'NULL').",'{$type}','{$expression}','{$pose}','{$page}','{$json}','{$ipHash}','{$now}')");
}

function aurora_ai_session_key() {
    $id = session_id();
    return $id !== '' ? substr($id, 0, 128) : 'guest';
}

function aurora_ai_clean_text($value, $maxLength) {
    $value = trim((string)$value);
    if (function_exists('mb_substr')) return mb_substr($value, 0, $maxLength, 'UTF-8');
    return substr($value, 0, $maxLength);
}

function aurora_ai_lower($value) {
    return function_exists('mb_strtolower') ? mb_strtolower((string)$value, 'UTF-8') : strtolower((string)$value);
}

function aurora_ai_search_text($value) {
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

function aurora_ai_has_any($text, $needles) {
    foreach ($needles as $needle) if (strpos($text, $needle) !== false) return true;
    return false;
}

function aurora_ai_date_bounds($date) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) return false;
    $parts=explode('-', $date);
    if (!checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) return false;
    $start=new DateTime($date.' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh'));
    $end=clone $start;
    $end->modify('+1 day');
    return array($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'));
}

function aurora_ai_showtime_date($message) {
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

function aurora_ai_room_availability($db,$message) {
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
    $screenResult=$db->query('SELECT s.id,s.name screen_name,s.total_seats,t.name theater_name FROM screens s INNER JOIN theaters t ON t.id=s.theater_id ORDER BY t.name,s.name');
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

function aurora_ai_detect($message) {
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
    if (aurora_ai_has_any($text,array('hoan tien','huy ve','doi ve','doi ghe','bi tru tien','chua co ve'))) return array('intent'=>'FAQ','genre'=>$genre);
    if (strpos(' '.$text.' ',' rap ')!==false || aurora_ai_has_any($text,array('dia chi rap','rap o dau','cum rap','rap nao','theater','cinema'))) return array('intent'=>'THEATER','genre'=>$genre);
    if (aurora_ai_has_any($text,array('gioi thieu phim','gioi thieu ve phim','noi dung phim','thong tin phim','phim nay','about movie'))) return array('intent'=>'MOVIE_INFO','genre'=>$genre);
    if (preg_match('/^(xin chao|hello|hi|chao ban)(\s|$|[!,.])/',$text)) return array('intent'=>'GREETING','genre'=>$genre);
    if (aurora_ai_has_any($text, array('bao nhieu ghe','so ghe','ghe trong','ghe con','cho trong','suc chua','room capacity','seat capacity','available seats','seats left','how many seats'))) return array('intent'=>'ROOM_AVAILABILITY','genre'=>$genre);
    if (aurora_ai_has_any($text, array('suat chieu','lich chieu','showtime','may gio','chieu luc','chieu vao','se chieu','chieu ngay','phong chieu','phong nao','room','screen','ngay mai','hom nay','tomorrow','today'))) return array('intent'=>'SHOWTIME','genre'=>$genre);
    if (aurora_ai_has_any($text, array('gia ve','ticket price','bao nhieu tien','gia bao nhieu'))) return array('intent'=>'TICKET_PRICE','genre'=>$genre);
    if (aurora_ai_has_any($text, array('ghe','seat','vi tri dep'))) return array('intent'=>'SEAT','genre'=>$genre);
    if (aurora_ai_has_any($text, array('dat ve','booking','thanh toan','mua ve'))) return array('intent'=>'BOOKING','genre'=>$genre);
    if (aurora_ai_has_any($text, array('uu dai','khuyen mai','voucher','promotion','ma giam'))) return array('intent'=>'PROMOTION','genre'=>$genre);
    if (aurora_ai_has_any($text, array('thanh vien','diem','membership','tich diem','hang the'))) return array('intent'=>'MEMBERSHIP','genre'=>$genre);
    if ($genre !== '' || aurora_ai_has_any($text, array('phim gi','goi y phim','tu van phim','recommend','xem gi','phim hay'))) return array('intent'=>'MOVIE_RECOMMENDATION','genre'=>$genre);
    if (aurora_ai_has_any($text, array('ho tro','lien he','khieu nai','phan anh','nhan vien'))) return array('intent'=>'SUPPORT','genre'=>$genre);
    return array('intent'=>'FALLBACK','genre'=>$genre);
}

function aurora_ai_movie_showtimes($db,$movieId,$limit,$date='') {
    $limit=max(1,min(8,(int)$limit));$nowValue=aurora_vietnam_now();$now=$db->real_escape_string($nowValue);$items=array();
    $timeFilter="st.starts_at>'{$now}'";
    if($date!==''){
        $bounds=aurora_ai_date_bounds($date);
        if($bounds===false)return array();
        $start=$date===substr($nowValue,0,10)?$now:$db->real_escape_string($bounds[0]);
        $end=$db->real_escape_string($bounds[1]);
        $timeFilter="st.starts_at>='{$start}' AND st.starts_at<'{$end}'";
    }
    $result=$db->query("SELECT st.id,st.starts_at,st.ticket_price,sc.name screen_name,t.id theater_id,t.name theater_name,t.address theater_address FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id INNER JOIN theaters t ON t.id=sc.theater_id WHERE st.movie_id=".(int)$movieId." AND st.status='OPEN' AND {$timeFilter} ORDER BY st.starts_at ASC LIMIT {$limit}");
    if($result)while($row=$result->fetch_assoc())$items[]=array('id'=>(int)$row['id'],'startsAt'=>$row['starts_at'],'price'=>(float)$row['ticket_price'],'screenName'=>$row['screen_name'],'theaterId'=>(int)$row['theater_id'],'theaterName'=>$row['theater_name'],'theaterAddress'=>$row['theater_address']);
    return $items;
}

function aurora_ai_find_movie($db,$message) {
    $messageSearch=aurora_ai_search_text($message);if($messageSearch==='')return null;
    $result=$db->query("SELECT id,title,description,duration_minutes,age_rating,format,genre,poster_url,status,release_date,is_hot FROM movies ORDER BY CHAR_LENGTH(title) DESC,id DESC");
    $best=null;$bestScore=0;
    if($result)while($row=$result->fetch_assoc()){
        $title=aurora_ai_search_text($row['title']);$score=0;
        if($title!==''&&strpos($messageSearch,$title)!==false)$score=100+strlen($title);
        else { $tokens=explode(' ',$title);foreach($tokens as $token)if(strlen($token)>=4&&strpos(' '.$messageSearch.' ',' '.$token.' ')!==false)$score+=strlen($token); }
        if($score>$bestScore&&$score>=8){$best=$row;$bestScore=$score;}
    }
    if(!$best)return null;
    $now=$db->real_escape_string(aurora_vietnam_now());$id=(int)$best['id'];
    $summary=$db->query("SELECT COUNT(*) upcoming_showtime_count,MIN(starts_at) next_showtime,MIN(ticket_price) min_ticket_price FROM showtimes WHERE movie_id={$id} AND status='OPEN' AND starts_at>'{$now}'");
    $stats=$summary?$summary->fetch_assoc():array('upcoming_showtime_count'=>0,'next_showtime'=>null,'min_ticket_price'=>null);
    $best['upcoming_showtime_count']=(int)$stats['upcoming_showtime_count'];$best['next_showtime']=$stats['next_showtime'];$best['min_ticket_price']=$stats['min_ticket_price'];
    $theaterResult=$db->query("SELECT COUNT(DISTINCT sc.theater_id) total FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE st.movie_id={$id} AND st.status='OPEN' AND st.starts_at>'{$now}'");
    $theaterStats=$theaterResult?$theaterResult->fetch_assoc():array('total'=>0);$best['theater_count']=(int)$theaterStats['total'];
    $payload=aurora_ai_movie_payload($best);$payload['nextShowtimes']=aurora_ai_movie_showtimes($db,$id,4);return $payload;
}

function aurora_ai_faq_match($db,$message) {
    $search=aurora_ai_search_text($message);$tokens=explode(' ',$search);$stop=array('toi','minh','ban','cho','hoi','cach','lam','the','nao','la','gi','duoc','khong','ve');$best=null;$bestScore=0;
    $result=$db->query("SELECT category_code,question,answer_text FROM customer_support_faqs WHERE is_active=1 ORDER BY sort_order,id");
    if($result)while($row=$result->fetch_assoc()){$candidate=aurora_ai_search_text($row['question'].' '.$row['answer_text']);$score=0;foreach($tokens as $token){if(strlen($token)<3||in_array($token,$stop,true))continue;if(strpos($candidate,$token)!==false)$score+=strlen($token)>=6?3:1;}if($score>$bestScore){$best=$row;$bestScore=$score;}}
    return $bestScore>=2?$best:null;
}

function aurora_ai_movie_payload($row) {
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

function aurora_ai_recommendations($db, $genre, $userId) {
    if ($genre === '' && $userId > 0) {
        $history = $db->query("SELECT m.genre,COUNT(*) AS total FROM bookings b INNER JOIN showtimes st ON st.id=b.showtime_id INNER JOIN movies m ON m.id=st.movie_id WHERE b.user_id=".(int)$userId." AND b.status IN ('PAID','CONFIRMED','COMPLETED') AND m.genre IS NOT NULL AND m.genre<>'' GROUP BY m.genre ORDER BY total DESC LIMIT 1");
        if ($history && ($historyRow=$history->fetch_assoc())) $genre = $historyRow['genre'];
    }
    $now = $db->real_escape_string(aurora_vietnam_now());
    $where = "UPPER(m.status) IN ('NOW_SHOWING','SPECIAL_SHOWING','COMING_SOON')";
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

function aurora_ai_recommendations_for_date($db,$date,$movieId=0) {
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
        FROM movies m WHERE EXISTS (SELECT 1 FROM showtimes st WHERE st.movie_id=m.id AND st.status='OPEN' AND st.starts_at>='{$start}' AND st.starts_at<'{$end}'){$movieFilter}
        ORDER BY next_showtime ASC,m.is_hot DESC,m.title ASC LIMIT 50";
    $result=$db->query($sql);
    if(!$result){aurora_ai_log_db_failure('assistant requested-date showtimes query',$db);aurora_response(array('message'=>'Không thể tải lịch chiếu cho ngày bạn chọn.'),500);}
    $items=array();
    while($row=$result->fetch_assoc()){$item=aurora_ai_movie_payload($row);$item['nextShowtimes']=aurora_ai_movie_showtimes($db,$item['id'],8,$date);$items[]=$item;}
    return $items;
}

function aurora_ai_reply($db, $message, $language, $userId) {
    $detected = aurora_ai_detect($message); $intent=$detected['intent']; $genre=$detected['genre'];
    $matchedMovie=aurora_ai_find_movie($db,$message);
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
        $now=$db->real_escape_string(aurora_vietnam_now()); $price=$db->query("SELECT MIN(ticket_price) min_price,MAX(ticket_price) max_price FROM showtimes WHERE status='OPEN' AND starts_at>'{$now}'"); $min=0;$max=0;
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
        $now=$db->real_escape_string(aurora_vietnam_now());$offer=$db->query("SELECT code,name,discount_type,discount_value FROM vouchers WHERE status='active' AND starts_at<='{$now}' AND ends_at>='{$now}' AND (usage_limit=0 OR used_count<usage_limit) ORDER BY is_featured DESC,sort_order ASC,id DESC LIMIT 1");
        $featured=$offer?$offer->fetch_assoc():null;
        if($featured){$value=$featured['discount_type']==='percent'?number_format((float)$featured['discount_value'],0,',','.').'%':number_format((float)$featured['discount_value'],0,',','.').'đ';$reply=$vi?'Ưu đãi nổi bật hiện tại là “'.$featured['name'].'” (mã '.$featured['code'].', giảm '.$value.'). Bạn có thể xem điều kiện và áp dụng ở bước thanh toán.':'A featured offer is “'.$featured['name'].'” (code '.$featured['code'].', '.$value.' off). View its terms and apply it at checkout.';}else{$reply=$vi?'Hiện chưa có voucher nào còn hiệu lực. Bạn có thể mở trang Ưu đãi để theo dõi chương trình mới.':'There are no active vouchers right now. Open Offers to watch for new promotions.';}
        $actions[]=array('type'=>'OPEN_OFFERS','label'=>$vi?'Xem ưu đãi':'View offers');
    } elseif ($intent === 'MEMBERSHIP') {
        $pose='thanks'; $motion='heart';
        $reply=$vi?'Thành viên Aurora được tích điểm từ đơn vé đã thanh toán, theo dõi hạng thẻ và đổi quyền lợi trong trang tài khoản.':'Aurora members earn points from paid bookings and can track tier benefits in their account.';
        $actions[]=array('type'=>'OPEN_MEMBERSHIP','label'=>$vi?'Quyền lợi thành viên':'Membership benefits');
    } elseif ($intent === 'THEATER') {
        $pose='notify';$motion='announce';$now=$db->real_escape_string(aurora_vietnam_now());$result=$db->query("SELECT t.id,t.name,t.address,t.city,(SELECT COUNT(*) FROM showtimes st INNER JOIN screens sc ON sc.id=st.screen_id WHERE sc.theater_id=t.id AND st.status='OPEN' AND st.starts_at>'{$now}') upcoming FROM theaters t ORDER BY upcoming DESC,t.name LIMIT 5");$lines=array();if($result)while($row=$result->fetch_assoc())$lines[]=$row['name'].' — '.$row['address'].' ('.(int)$row['upcoming'].' suất sắp tới)';$reply=$vi?(count($lines)?"Các cụm rạp Aurora hiện có:\n• ".implode("\n• ",$lines):'Hiện chưa có dữ liệu cụm rạp.'):'Aurora cinemas: '.implode('; ',$lines);$actions[]=array('type'=>'OPEN_THEATERS','label'=>$vi?'Xem hệ thống rạp':'View cinemas');
    } elseif ($intent === 'FAQ') {
        $pose='advisor';$motion='point';$faq=aurora_ai_faq_match($db,$message);$reply=$faq?$faq['answer_text']:($vi?'Mình chưa tìm thấy câu trả lời chính xác trong trung tâm trợ giúp. Bạn có thể gửi yêu cầu để nhân viên Aurora kiểm tra trường hợp cụ thể.':'I could not find an exact answer in the help center. Please submit a support request.');$actions[]=array('type'=>$faq?'OPEN_SUPPORT':'OPEN_SUPPORT','label'=>$vi?'Xem trung tâm trợ giúp':'Open help center');
    } elseif ($intent === 'SUPPORT') {
        $pose='advisor'; $motion='point';
        $reply=$vi?'Mình có thể giải đáp nhanh tại đây. Với giao dịch cần kiểm tra, hãy mở Trung tâm hỗ trợ để gửi yêu cầu kèm thông tin đơn vé.':'I can answer quick questions here. For transaction checks, open Support and submit your booking details.';
        $actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Mở trung tâm hỗ trợ':'Open support');
    } else {
        $faq=aurora_ai_faq_match($db,$message);
        if($faq){$pose='advisor';$motion='point';$intent='FAQ';$reply=$faq['answer_text'];$actions[]=array('type'=>'OPEN_SUPPORT','label'=>$vi?'Xem thêm trợ giúp':'More help');}
        else {$pose='thinking'; $motion='think';$reply=$vi?'Mình chưa xác định được nội dung bạn cần. Bạn có thể nhập tên phim, hỏi “lịch chiếu Hành Tinh Cuối Cùng”, “rạp gần đây”, “giá vé”, “đổi ghế” hoặc gửi mã đặt vé để kiểm tra.':'I could not determine what you need. Try a movie title, showtimes, cinemas, prices, seat changes or a booking code.';}
    }
    return array('reply'=>$reply,'intent'=>$intent,'pose'=>$pose,'motion'=>$motion,'recommendations'=>$recommendations,'actions'=>$actions);
}

function aurora_ai_profile($db, $userId) {
    if ($userId <= 0) return null;
    $now=aurora_vietnam_now(); $result=$db->query('SELECT onboarding_status,onboarding_step,preferred_genres FROM customer_ai_profiles WHERE user_id='.(int)$userId.' LIMIT 1');
    if (!$result || !$result->num_rows) {
        // A missing profile means this customer has not seen the assistant tour yet.
        // This remains deterministic without relying on a deployment-date cutoff.
        $status='PENDING';
        $nowEsc=$db->real_escape_string($now); $db->query("INSERT INTO customer_ai_profiles(user_id,onboarding_status,onboarding_step,first_seen_at,last_seen_at,updated_at) VALUES(".(int)$userId.",'{$status}',0,'{$nowEsc}','{$nowEsc}','{$nowEsc}')");
        return array('status'=>$status,'step'=>0,'preferredGenres'=>'');
    }
    $row=$result->fetch_assoc(); $nowEsc=$db->real_escape_string($now); $db->query("UPDATE customer_ai_profiles SET last_seen_at='{$nowEsc}',updated_at='{$nowEsc}' WHERE user_id=".(int)$userId);
    return array('status'=>$row['onboarding_status'],'step'=>(int)$row['onboarding_step'],'preferredGenres'=>$row['preferred_genres']);
}

function aurora_ai_conversation($db, $userId, $language, $createIfMissing) {
    $session=$db->real_escape_string(aurora_ai_session_key()); $where=$userId>0?'user_id='.(int)$userId:"session_key='{$session}'";
    $result=$db->query("SELECT id,conversation_key FROM customer_ai_conversations WHERE {$where} AND status='ACTIVE' ORDER BY updated_at DESC LIMIT 1");
    if ($result && ($row=$result->fetch_assoc())) {
        if($userId>0)$db->query("UPDATE customer_ai_conversations SET session_key='{$session}',language='".$db->real_escape_string($language)."' WHERE id=".(int)$row['id']);
        return array('id'=>(int)$row['id'],'key'=>$row['conversation_key']);
    }
    // Preserve questions asked before login by attaching the active guest
    // conversation to the customer as soon as authentication succeeds.
    if ($userId > 0) {
        $guest=$db->query("SELECT id,conversation_key FROM customer_ai_conversations WHERE session_key='{$session}' AND user_id IS NULL AND status='ACTIVE' ORDER BY updated_at DESC LIMIT 1");
        if($guest&&($guestRow=$guest->fetch_assoc())){$id=(int)$guestRow['id'];$db->query("UPDATE customer_ai_conversations SET user_id=".(int)$userId.",language='".$db->real_escape_string($language)."' WHERE id={$id}");return array('id'=>$id,'key'=>$guestRow['conversation_key']);}
    }
    if (!$createIfMissing) return array('id'=>0,'key'=>'');
    $key='AIA'.strtoupper(substr(sha1(aurora_ai_session_key().microtime(true).mt_rand()),0,20)); $now=$db->real_escape_string(aurora_vietnam_now()); $lang=$db->real_escape_string($language);
    if(!$db->query("INSERT INTO customer_ai_conversations(conversation_key,session_key,user_id,language,status,created_at,updated_at) VALUES('".$db->real_escape_string($key)."','{$session}',".($userId>0?(int)$userId:'NULL').",'{$lang}','ACTIVE','{$now}','{$now}')"))return false;
    return array('id'=>(int)$db->insert_id,'key'=>$key);
}

function aurora_ai_log_event($db,$userId,$eventType,$stepKey,$metadata) {
    $jsonValue=aurora_ai_json_for_storage($metadata,4096);
    if($jsonValue===false)return false;
    $session=$db->real_escape_string(aurora_ai_session_key());$type=$db->real_escape_string(aurora_ai_clean_text($eventType,40));$step=$db->real_escape_string(aurora_ai_clean_text($stepKey,60));$json=$db->real_escape_string($jsonValue);$now=$db->real_escape_string(aurora_vietnam_now());
    return (bool)$db->query("INSERT INTO customer_ai_events(session_key,user_id,event_type,step_key,metadata_json,created_at) VALUES('{$session}',".($userId>0?(int)$userId:'NULL').",'{$type}','{$step}','{$json}','{$now}')");
}

function aurora_ai_message_payload($row) {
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
        'clientMessageId'=>isset($row['client_message_id'])&&$row['client_message_id']!==''?$row['client_message_id']:null,
        'createdAt'=>$row['created_at']
    );
}

function aurora_ai_find_client_message($db,$conversationId,$clientMessageId,$sender) {
    if($clientMessageId==='')return null;
    $client=$db->real_escape_string($clientMessageId);$senderSafe=$db->real_escape_string($sender);
    $result=$db->query("SELECT id,sender,message_text,intent,metadata_json,client_message_id,created_at FROM customer_ai_messages WHERE conversation_id=".(int)$conversationId." AND sender='{$senderSafe}' AND client_message_id='{$client}' ORDER BY id DESC LIMIT 1");
    return $result&&($row=$result->fetch_assoc())?$row:null;
}

function aurora_ai_handle($db, $resource) {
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
        $result=$db->query("SELECT COUNT(*) total_events_all_time,COUNT(DISTINCT COALESCE(CAST(user_id AS CHAR),CONCAT('guest:',session_key))) unique_users_all_time,SUM(CASE WHEN event_type='OPEN_CHAT' THEN 1 ELSE 0 END) total_chat_opens,SUM(CASE WHEN created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) THEN 1 ELSE 0 END) events_last_7d,SUM(CASE WHEN created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY) THEN 1 ELSE 0 END) events_today FROM mascot_3d_events");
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
        $messages=array();$rows=null;if((int)$conversation['id']>0)$rows=$db->query('SELECT id,sender,message_text,intent,metadata_json,client_message_id,created_at FROM customer_ai_messages WHERE conversation_id='.(int)$conversation['id'].' ORDER BY id DESC LIMIT 30');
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
    $rate=$db->query('SELECT COUNT(*) total FROM customer_ai_messages WHERE conversation_id='.(int)$conversation['id']." AND sender='USER' AND created_at>='{$hourAgo}'");
    if(!$rate){aurora_ai_log_db_failure('assistant rate-limit query',$db);aurora_response(array('message'=>'Không thể xử lý câu hỏi lúc này.'),500);}
    $rateRow=$rate->fetch_assoc();if($rateRow&&(int)$rateRow['total']>=40)aurora_response(array('message'=>'Bạn đã gửi nhiều câu hỏi. Vui lòng thử lại sau ít phút.'),429);

    $answer=aurora_ai_reply($db,$message,$language,$userId);
    $metadataValue=aurora_ai_json_for_storage(array('pose'=>$answer['pose'],'motion'=>$answer['motion'],'recommendations'=>$answer['recommendations'],'actions'=>$answer['actions']),60000);
    if($metadataValue===false)aurora_response(array('message'=>'Không thể chuẩn bị phản hồi trợ lý lúc này.'),500);
    $nowValue=aurora_vietnam_now();$now=$db->real_escape_string($nowValue);$text=$db->real_escape_string($message);
    $reply=$db->real_escape_string(aurora_ai_clean_text($answer['reply'],2000));$intent=$db->real_escape_string($answer['intent']);$metadata=$db->real_escape_string($metadataValue);$languageSafe=$db->real_escape_string($language);
    $clientSql=$clientMessageId!==''?"'".$db->real_escape_string($clientMessageId)."'":'NULL';
    if(!$db->autocommit(false)){aurora_ai_log_db_failure('assistant transaction start',$db);aurora_response(array('message'=>'Không thể lưu cuộc hội thoại lúc này.'),500);}
    try {
        if(!$db->query("INSERT INTO customer_ai_messages(conversation_id,client_message_id,sender,message_text,created_at) VALUES(".(int)$conversation['id'].",{$clientSql},'USER','{$text}','{$now}')"))throw new Exception('USER_MESSAGE_INSERT_FAILED');
        if(!$db->query("INSERT INTO customer_ai_messages(conversation_id,client_message_id,sender,message_text,intent,metadata_json,created_at) VALUES(".(int)$conversation['id'].",{$clientSql},'ASSISTANT','{$reply}','{$intent}','{$metadata}','{$now}')"))throw new Exception('ASSISTANT_MESSAGE_INSERT_FAILED');
        $messageId=(int)$db->insert_id;
        if(!$db->query("UPDATE customer_ai_conversations SET language='{$languageSafe}',updated_at='{$now}',last_message_at='{$now}' WHERE id=".(int)$conversation['id']))throw new Exception('CONVERSATION_UPDATE_FAILED');
        if(!$db->commit())throw new Exception('CONVERSATION_COMMIT_FAILED');
        $db->autocommit(true);
    } catch (Exception $exception) {
        aurora_ai_log_db_failure('assistant conversation transaction',$db);
        $db->rollback();$db->autocommit(true);
        if($clientMessageId!==''){
            $existingAssistantMessage=aurora_ai_find_client_message($db,$conversation['id'],$clientMessageId,'ASSISTANT');
            if($existingAssistantMessage)aurora_response(array('conversationKey'=>$conversation['key'],'message'=>aurora_ai_message_payload($existingAssistantMessage),'source'=>'aurora_db','idempotent'=>true),200);
        }
        aurora_response(array('message'=>'Không thể lưu cuộc hội thoại lúc này.'),500);
    }
    $messageRow=array('id'=>$messageId,'sender'=>'ASSISTANT','message_text'=>$answer['reply'],'intent'=>$answer['intent'],'metadata_json'=>$metadataValue,'client_message_id'=>$clientMessageId,'created_at'=>$nowValue);
    aurora_response(array('conversationKey'=>$conversation['key'],'message'=>aurora_ai_message_payload($messageRow),'source'=>'aurora_db','idempotent'=>false),200);
}
