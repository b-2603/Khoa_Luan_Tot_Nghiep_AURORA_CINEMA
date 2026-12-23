<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/public/api.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: movies, movie_plans, cinemas, theaters, screens, seats, promotions, vouchers
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
if (function_exists('mysqli_report') && defined('MYSQLI_REPORT_OFF')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Keep the TMS server-side session across page reloads for eight hours.
// This project also supports legacy WAMP/PHP installations where
// session_status() and the array cookie API are not available.
$sessionActive = function_exists('session_status') ? session_status() === 2 : isset($_SESSION);
if (!$sessionActive) {
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off';
    // Use a new cookie name to isolate the corrected TMS session from the
    // legacy cookie that may still point at a different account in browsers.
    session_name('aurora_tms_session_v2');
    if (version_compare(PHP_VERSION, '7.3.0', '>=')) {
        session_set_cookie_params(array('lifetime' => 28800, 'path' => '/', 'secure' => $isHttps, 'httponly' => true, 'samesite' => 'Lax'));
    } else {
        ini_set('session.cookie_httponly', '1');
        session_set_cookie_params(28800, '/', '', $isHttps, true);
    }
    ini_set('session.gc_maxlifetime', '28800');
    session_start();
}
// The old name is never read again. Expire its root-scoped copy so it cannot
// participate in any later request to the TMS API.
setcookie('aurora_tms_session', '', time() - 3600, '/');
header('Content-Type: application/json; charset=utf-8');

$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
$allowed = array(
    'http://localhost:5173', 'http://localhost:5174', 'http://localhost:5175', 'http://localhost:5176', 'http://localhost:3000',
    'http://127.0.0.1:5173', 'http://127.0.0.1:5174', 'http://127.0.0.1:5175', 'http://127.0.0.1:5176', 'http://127.0.0.1:3000'
);

$serverHost = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST'])) : '';
$originHost = $origin !== '' ? strtolower((string)parse_url($origin, PHP_URL_HOST)) : '';
if (in_array($origin, $allowed, true) || ($originHost !== '' && $serverHost !== '' && $originHost === $serverHost)) {
    header('Access-Control-Allow-Origin: ' . $origin);
}

header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-TMS-User');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

$requestMethod = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if ($requestMethod === 'OPTIONS') {
    header('HTTP/1.1 204 No Content');
    exit;
}

function tmsHostingOrigin() { // Hàm Backend xử lý nghiệp vụ: tmsHostingOrigin()
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $scheme = $https ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST']) : 'localhost';
    return $scheme . '://' . $host;
}

function tmsRewriteLocalAssetUrls($value) { // Hàm Backend xử lý nghiệp vụ: tmsRewriteLocalAssetUrls()
    $hostOnly = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST'])) : 'localhost';
    if ($hostOnly === '' || $hostOnly === 'localhost' || $hostOnly === '127.0.0.1') {
        return $value;
    }
    if (is_string($value)) {
        return preg_replace('#^https?://localhost(?::\d+)?/AURORA(?:%20| )CINEMA/#i', tmsHostingOrigin() . '/', $value);
    }
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $value[$k] = tmsRewriteLocalAssetUrls($v);
        }
    }
    return $value;
}

function jsonResponse($payload, $status = 200) { // Hàm Backend xử lý nghiệp vụ: jsonResponse()
    if (function_exists('http_response_code')) {
        http_response_code((int)$status);
    } else if ($status === 204) header('HTTP/1.1 204 No Content');
    else if ($status === 400) header('HTTP/1.1 400 Bad Request');
    else if ($status === 401) header('HTTP/1.1 401 Unauthorized');
    else if ($status === 403) header('HTTP/1.1 403 Forbidden');
    else if ($status === 404) header('HTTP/1.1 404 Not Found');
    else if ($status === 409) header('HTTP/1.1 409 Conflict');
    else if ($status === 422) header('HTTP/1.1 422 Unprocessable Entity');
    else if ($status === 500) header('HTTP/1.1 500 Internal Server Error');
    else header('HTTP/1.1 ' . $status . ' OK');
    echo json_encode(tmsRewriteLocalAssetUrls($payload)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    exit;
}

function requestJson() { // Hàm Backend xử lý nghiệp vụ: requestJson()
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : (!empty($_POST) ? $_POST : array());
}

// Movie codes are system-generated at import time. The random suffix avoids
// sequence collisions while the database lookup guarantees uniqueness in
// aurora_db before the record is inserted.
function generateImportedMovieCode($db) { // Hàm Backend xử lý nghiệp vụ: generateImportedMovieCode()
    $year = date('Y');
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = 'AUR-' . $year . '-' . strtoupper(substr(sha1(uniqid((string)mt_rand(), true)), 0, 7));
        $escaped = $db->real_escape_string($code);
        $exists = $db->query("SELECT id FROM movies WHERE movie_code = '{$escaped}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movies`
        if (!$exists || !$exists->num_rows) return $code;
    }
    return 'AUR-' . $year . '-' . strtoupper(uniqid());
}

function requireAdmin() { // Hàm Backend xử lý nghiệp vụ: requireAdmin()
    global $db;
    if (empty($_SESSION['tms_user']['id'])) {
        jsonResponse(array('success' => false, 'message' => 'Vui lòng đăng nhập tài khoản quản trị TMS.'), 401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $userId = (int)$_SESSION['tms_user']['id'];
    $result = $db->query("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.theater_id,u.role,u.status,u.avatar_updated_at,IF(u.avatar_path IS NULL,0,1) AS has_avatar,t.name AS theater_name FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id = {$userId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
    if (!$result) {
        jsonResponse(array('success' => false, 'message' => 'Không thể xác minh trạng thái tài khoản trong aurora_db: ' . $db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $user = $result->fetch_assoc();
    if (!$user || $user['status'] !== 'active') {
        unset($_SESSION['tms_user']);
        clearTmsIdentity();
        jsonResponse(array('success' => false, 'message' => 'Tài khoản TMS đã bị khóa hoặc ngưng hoạt động. Vui lòng liên hệ quản trị viên.'), 401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $user['role'] = AdminController::normalizeRole($user['role']);
    if ($user['role'] === 'super_admin') {
        $user['theater_id'] = 0;
        $user['theater_name'] = 'Toàn hệ thống';
    }
    $_SESSION['tms_user'] = $user;
    return $user;
}

// PHP 5.2/WAMP sends a second Set-Cookie when the session id is regenerated.
// That races the original cookie in browsers, so keep the same id on legacy
// PHP after clearing its data. Newer PHP versions still get session fixation
// protection through regeneration.
function regenerateTmsSession() { // Hàm Backend xử lý nghiệp vụ: regenerateTmsSession()
    if (version_compare(PHP_VERSION, '5.3.0', '>=')) {
        session_regenerate_id(true);
    }
}

function passwordMatches($password, $hash) { // Hàm Backend xử lý nghiệp vụ: passwordMatches()
    $legacyPrefix = 'sha256:aurora-tms-local-2026:';
    if (strpos($hash, $legacyPrefix) === 0) {
        $expected = substr($hash, strlen($legacyPrefix));
        return hash('sha256', 'aurora-tms-local-2026:' . $password) === $expected;
    }
    if (function_exists('password_verify')) { // Đối chiếu mật khẩu người dùng nhập với chuỗi băm Bcrypt lưu trong CSDL
        return password_verify($password, $hash); // Đối chiếu mật khẩu người dùng nhập với chuỗi băm Bcrypt lưu trong CSDL
    }
    return crypt($password, $hash) === $hash;
}

// TMS và website customer dùng chung aurora_db (hoặc đọc hosting-config.php khi đưa lên host).
$tmsHostingCfgFile = dirname(dirname(dirname(dirname(__FILE__)))) . DIRECTORY_SEPARATOR . 'hosting-config.php';
$tmsHostingCfg = is_file($tmsHostingCfgFile) ? (require $tmsHostingCfgFile) : array();
$tmsHostingDb = (is_array($tmsHostingCfg) && isset($tmsHostingCfg['db']) && is_array($tmsHostingCfg['db'])) ? $tmsHostingCfg['db'] : array();
$tmsDbHost = isset($tmsHostingDb['host']) ? (string)$tmsHostingDb['host'] : '127.0.0.1';
$tmsDbUser = isset($tmsHostingDb['username']) ? (string)$tmsHostingDb['username'] : 'root';
$tmsDbPass = array_key_exists('password', $tmsHostingDb) ? (string)$tmsHostingDb['password'] : '';
$tmsDbName = isset($tmsHostingDb['database']) ? (string)$tmsHostingDb['database'] : 'aurora_db';
$tmsDbPort = isset($tmsHostingDb['port']) ? (int)$tmsHostingDb['port'] : 3306;
$db = @new mysqli($tmsDbHost, $tmsDbUser, $tmsDbPass, $tmsDbName, $tmsDbPort);

if ($db->connect_error) {
    jsonResponse(array('success' => false, 'message' => 'Không thể kết nối aurora_db: ' . $db->connect_error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

$db->set_charset('utf8');
@$db->query("SET SESSION sql_mode = REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', '')");
if (!$db->query("SET time_zone = '+07:00'")) {
    jsonResponse(array('success' => false, 'message' => 'Không thể đặt múi giờ Việt Nam cho kết nối aurora_db: ' . $db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

/** Upgrade audit_logs in place without deleting legacy history. */
function ensureTmsAuditLogSchema($db) { // Hàm Backend xử lý nghiệp vụ: ensureTmsAuditLogSchema()
    if (!$db->query("CREATE TABLE IF NOT EXISTS audit_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL, username VARCHAR(80) NOT NULL, role VARCHAR(40) NULL,
        action VARCHAR(80) NOT NULL, module VARCHAR(60) NULL, entity_type VARCHAR(80) NULL,
        entity_id VARCHAR(120) NULL, details TEXT NULL, severity VARCHAR(20) NOT NULL DEFAULT 'info',
        status_code SMALLINT UNSIGNED NULL, http_method VARCHAR(10) NULL, request_path VARCHAR(255) NULL,
        ip_address VARCHAR(45) NULL, user_agent VARCHAR(500) NULL, metadata_json TEXT NULL,
        event_hash CHAR(64) NULL, created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci")) return false;
    $tableCollation = $db->query("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_logs' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `information_schema`
    $tableCollationRow = $tableCollation ? $tableCollation->fetch_assoc() : null;
    if ($tableCollationRow && strtolower($tableCollationRow['TABLE_COLLATION']) !== 'utf8_general_ci') {
        if (!$db->query("ALTER TABLE audit_logs CONVERT TO CHARACTER SET utf8 COLLATE utf8_general_ci")) return false;
    }
    $columns = array(
        'user_id'=>"BIGINT UNSIGNED NULL AFTER id", 'role'=>"VARCHAR(40) NULL AFTER username",
        'module'=>"VARCHAR(60) NULL AFTER action", 'entity_type'=>"VARCHAR(80) NULL AFTER module",
        'entity_id'=>"VARCHAR(120) NULL AFTER entity_type", 'severity'=>"VARCHAR(20) NOT NULL DEFAULT 'info' AFTER details",
        'status_code'=>"SMALLINT UNSIGNED NULL AFTER severity", 'http_method'=>"VARCHAR(10) NULL AFTER status_code",
        'request_path'=>"VARCHAR(255) NULL AFTER http_method", 'user_agent'=>"VARCHAR(500) NULL AFTER ip_address",
        'metadata_json'=>"TEXT NULL AFTER user_agent", 'event_hash'=>"CHAR(64) NULL AFTER metadata_json"
    );
    foreach ($columns as $name => $definition) {
        $found = $db->query("SHOW COLUMNS FROM audit_logs LIKE '".$db->real_escape_string($name)."'");
        if ((!$found || $found->num_rows === 0) && !$db->query("ALTER TABLE audit_logs ADD COLUMN `{$name}` {$definition}")) return false;
    }
    $indexes = array('idx_audit_created'=>'created_at','idx_audit_action'=>'action','idx_audit_user'=>'username','idx_audit_module'=>'module');
    foreach ($indexes as $index => $column) {
        $found = $db->query("SHOW INDEX FROM audit_logs WHERE Key_name='".$db->real_escape_string($index)."'");
        if ((!$found || $found->num_rows === 0) && !$db->query("CREATE INDEX `{$index}` ON audit_logs (`{$column}`)")) return false;
    }
    return true;
}

/** Append one sanitized event to aurora_db. Passwords and session tokens are never accepted. */
function writeTmsAuditLog($db, $action, $details, $options = array()) { // Hàm Backend xử lý nghiệp vụ: writeTmsAuditLog()
    if (!ensureTmsAuditLogSchema($db)) return false;
    $sessionUser = !empty($_SESSION['tms_user']) ? $_SESSION['tms_user'] : array();
    $userId = isset($options['user_id']) ? (int)$options['user_id'] : (!empty($sessionUser['id']) ? (int)$sessionUser['id'] : 0);
    $username = isset($options['username']) ? trim((string)$options['username']) : (!empty($sessionUser['username']) ? $sessionUser['username'] : 'anonymous');
    $role = isset($options['role']) ? trim((string)$options['role']) : (!empty($sessionUser['role']) ? AdminController::normalizeRole($sessionUser['role']) : 'guest');
    $module = isset($options['module']) ? trim((string)$options['module']) : 'system';
    $entityType = isset($options['entity_type']) ? trim((string)$options['entity_type']) : '';
    $entityId = isset($options['entity_id']) ? trim((string)$options['entity_id']) : '';
    $severity = isset($options['severity']) && in_array($options['severity'], array('info','success','warning','error'), true) ? $options['severity'] : 'info';
    $statusCode = isset($options['status_code']) ? max(0, min(999, (int)$options['status_code'])) : 200;
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(substr($_SERVER['REQUEST_METHOD'], 0, 10)) : '';
    $path = isset($_SERVER['REQUEST_URI']) ? substr($_SERVER['REQUEST_URI'], 0, 255) : '';
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : '';
    $agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : '';
    $metadata = isset($options['metadata']) && is_array($options['metadata']) ? json_encode($options['metadata']) : '';
    $occurredAt = date('Y-m-d H:i:s');
    $hash = hash('sha256', $occurredAt.'|'.$userId.'|'.$username.'|'.$action.'|'.$details.'|'.$ip);
    $values = array($username,$role,$action,$module,$entityType,$entityId,$details,$severity,$method,$path,$ip,$agent,$metadata,$hash);
    foreach ($values as $key => $value) $values[$key] = $db->real_escape_string((string)$value);
    $userSql = $userId > 0 ? $userId : 'NULL'; $statusSql = $statusCode > 0 ? $statusCode : 'NULL';
    return (bool)$db->query("INSERT INTO audit_logs
      (user_id,username,role,action,module,entity_type,entity_id,details,severity,status_code,http_method,request_path,ip_address,user_agent,metadata_json,event_hash,created_at)
      VALUES ({$userSql},'{$values[0]}','{$values[1]}','{$values[2]}','{$values[3]}','{$values[4]}','{$values[5]}','{$values[6]}','{$values[7]}',{$statusSql},'{$values[8]}','{$values[9]}','{$values[10]}','{$values[11]}','{$values[12]}','{$values[13]}','{$occurredAt}')");
}

function ensureEmsPayrollPaymentColumns($db) { // Hàm Backend xử lý nghiệp vụ: ensureEmsPayrollPaymentColumns()
    $columns = array(
        'payment_reference' => 'VARCHAR(120) NULL',
        'payment_transfer_date' => 'DATE NULL',
        'payment_evidence_path' => 'VARCHAR(180) NULL',
        'payment_evidence_sha256' => 'CHAR(64) NULL',
    );
    foreach ($columns as $name => $definition) {
        $found = $db->query("SHOW COLUMNS FROM ems_monthly_payrolls LIKE '".$db->real_escape_string($name)."'");
        if ((!$found || $found->num_rows === 0) && !$db->query("ALTER TABLE ems_monthly_payrolls ADD COLUMN `{$name}` {$definition}")) return false;
    }
    return true;
}

function storeEmsPayrollPaymentEvidence($file) { // Hàm Backend xử lý nghiệp vụ: storeEmsPayrollPaymentEvidence()
    if (!is_array($file) || !isset($file['error']) || (int)$file['error'] !== UPLOAD_ERR_OK) {
        return array('success'=>false, 'message'=>'Đính kèm biên lai chuyển khoản thành công trước khi xác nhận.');
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return array('success'=>false, 'message'=>'Tệp biên lai tải lên không hợp lệ.');
    }
    if ((int)$file['size'] < 1 || (int)$file['size'] > 10 * 1024 * 1024) {
        return array('success'=>false, 'message'=>'Biên lai phải có dung lượng từ 1 byte đến 10 MB.');
    }
    if (!function_exists('finfo_open')) {
        return array('success'=>false, 'message'=>'Máy chủ chưa bật kiểm tra loại tệp an toàn cho biên lai.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if (!$finfo) return array('success'=>false, 'message'=>'Không thể kiểm tra loại tệp biên lai.');
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    $allowed = array(
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    );
    if (!isset($allowed[$mime])) {
        return array('success'=>false, 'message'=>'Biên lai chỉ nhận tệp PDF, JPG, PNG hoặc WEBP.');
    }
    $storageDir = dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence';
    if (!is_dir($storageDir) && !@mkdir($storageDir, 0750, true) && !is_dir($storageDir)) {
        return array('success'=>false, 'message'=>'Không thể tạo vùng lưu trữ riêng cho biên lai lương.');
    }
    $fileName = 'payroll-'.date('YmdHis').'-'.substr(sha1(uniqid((string)mt_rand(), true)), 0, 20).'.'.$allowed[$mime];
    $destination = $storageDir.DIRECTORY_SEPARATOR.$fileName;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return array('success'=>false, 'message'=>'Không thể lưu biên lai lương trên máy chủ.');
    }
    @chmod($destination, 0640);
    return array('success'=>true, 'path'=>$fileName, 'sha256'=>hash_file('sha256', $destination), 'mime'=>$mime);
}

function ensureTmsNotificationSchema($db) { // Hàm Backend xử lý nghiệp vụ: ensureTmsNotificationSchema()
    $notifications = $db->query("CREATE TABLE IF NOT EXISTS tms_notifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        notification_key VARCHAR(160) NOT NULL,
        category VARCHAR(40) NOT NULL DEFAULT 'system',
        severity VARCHAR(20) NOT NULL DEFAULT 'info',
        title VARCHAR(180) NOT NULL,
        message VARCHAR(600) NOT NULL,
        target_roles VARCHAR(255) NOT NULL DEFAULT 'all',
        target_user_id BIGINT UNSIGNED NULL,
        theater_id BIGINT UNSIGNED NULL,
        action_view VARCHAR(80) NULL,
        action_label VARCHAR(100) NULL,
        entity_type VARCHAR(60) NULL,
        entity_id BIGINT UNSIGNED NULL,
        created_by VARCHAR(120) NOT NULL DEFAULT 'Aurora System',
        created_at DATETIME NOT NULL,
        expires_at DATETIME NULL,
        UNIQUE KEY uq_tms_notification_key (notification_key),
        KEY idx_tms_notification_scope (target_user_id, theater_id, created_at),
        KEY idx_tms_notification_roles (target_roles),
        KEY idx_tms_notification_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    if (!$notifications) return false;

    return (bool)$db->query("CREATE TABLE IF NOT EXISTS tms_notification_receipts (
        notification_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        read_at DATETIME NULL,
        dismissed_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (notification_id, user_id),
        KEY idx_tms_notification_receipt_user (user_id, read_at, dismissed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

function tmsNotificationTableExists($db, $table) { // Hàm Backend xử lý nghiệp vụ: tmsNotificationTableExists()
    $safe = $db->real_escape_string($table);
    $result = $db->query("SHOW TABLES LIKE '{$safe}'");
    return $result && $result->num_rows > 0;
}

function tmsNotificationColumnExists($db, $table, $column) { // Hàm Backend xử lý nghiệp vụ: tmsNotificationColumnExists()
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $safeColumn = $db->real_escape_string($column);
    $result = $db->query("SHOW COLUMNS FROM {$safeTable} LIKE '{$safeColumn}'");
    return $result && $result->num_rows > 0;
}

// Convert outstanding operational work into durable, de-duplicated inbox
// records. Source rows stay authoritative; this function never creates demo
// requests and can safely run whenever the notification center refreshes.
function syncTmsOperationalNotifications($db) { // Hàm Backend xử lý nghiệp vụ: syncTmsOperationalNotifications()
    if (tmsNotificationColumnExists($db, 'marketing_vouchers', 'approval_status')) {
        $db->query("UPDATE tms_notifications SET action_view='voucher_plan_approvals',action_label='Xem hồ sơ voucher'
            WHERE entity_type='marketing_voucher_plan' AND target_roles='super_admin' AND action_view='promotion_approvals'");
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='marketing_voucher_plan' AND n.target_roles='super_admin' AND n.expires_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM marketing_vouchers v WHERE v.id=n.entity_id AND v.approval_status='pending_approval')");
    }
    if (tmsNotificationTableExists($db, 'refunds')) {
        // Legacy refund rows are no longer an approval queue. New requests are
        // sourced from tms_transaction_cases below.
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='refund' AND n.expires_at IS NULL");
    }

    if (tmsNotificationTableExists($db, 'tms_transaction_cases') && tmsNotificationTableExists($db, 'orders')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='transaction_case' AND n.notification_key LIKE 'transaction-case:%' AND n.expires_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM tms_transaction_cases tc WHERE tc.id=n.entity_id AND tc.case_type='refund' AND tc.status='pending')");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,theater_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('transaction-case:',tc.id),'refund','warning',
                   CONCAT('Yêu cầu hoàn tiền #',tc.id),
                   CONCAT('Giao dịch ',o.order_code,' chờ Kế toán duyệt · ',FORMAT(tc.amount,0),' đ · ',tc.requester_name),
                   'accounting',tc.theater_id,'transaction_center','Xem hồ sơ','transaction_case',tc.id,tc.requester_name,tc.created_at
            FROM tms_transaction_cases tc INNER JOIN orders o ON o.id=tc.order_id
            WHERE tc.case_type='refund' AND tc.status='pending'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),severity=VALUES(severity),target_roles=VALUES(target_roles),theater_id=VALUES(theater_id),action_view=VALUES(action_view),action_label=VALUES(action_label),expires_at=NULL");
    }

    if (tmsNotificationTableExists($db, 'transactions') && tmsNotificationColumnExists($db, 'transactions', 'cancel_requested')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='transaction' AND n.notification_key LIKE 'cancel-transaction:%' AND NOT EXISTS
            (SELECT 1 FROM transactions t WHERE t.id=n.entity_id AND t.cancel_requested=1)");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('cancel-transaction:',id),'transaction','critical','Yêu cầu hủy giao dịch',
                   CONCAT(transaction_code,' đang chờ phê duyệt · ',FORMAT(amount,0),' đ'),
                   'super_admin,supervisor,accounting','transactions','Kiểm tra giao dịch','transaction',id,'Aurora POS',COALESCE(updated_at,created_at,NOW())
            FROM transactions WHERE cancel_requested=1
            ON DUPLICATE KEY UPDATE message=VALUES(message),severity=VALUES(severity),target_roles=VALUES(target_roles),action_view=VALUES(action_view),expires_at=NULL");
    }

    if (tmsNotificationTableExists($db, 'movie_allocations')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='movie_allocation' AND NOT EXISTS
            (SELECT 1 FROM movie_allocations a WHERE a.id=n.entity_id AND a.status='pending')");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,theater_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('movie-allocation:',id),'movie_plan','info','Có kế hoạch phim mới cần tiếp nhận',
                   CONCAT(movie_title,' · ',allocated_start_date,' đến ',allocated_end_date),
                   'cinema_admin',theater_id,'movie_plan','Mở kế hoạch phim','movie_allocation',id,'Quản lý tổng',NOW()
            FROM movie_allocations WHERE status='pending'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),theater_id=VALUES(theater_id),action_view=VALUES(action_view),expires_at=NULL");
    }

    if (tmsNotificationTableExists($db, 'product_plan_theaters') && tmsNotificationTableExists($db, 'product_plans')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='product_plan_assignment' AND NOT EXISTS
            (SELECT 1 FROM product_plan_theaters pt WHERE pt.id=n.entity_id AND pt.status='sent')");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,theater_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('product-plan-assignment:',pt.id),'product_plan','info','Kế hoạch hàng hóa mới từ Quản lý tổng',
                   CONCAT(p.plan_code,' · ',p.title,' · áp dụng ',DATE_FORMAT(p.effective_date,'%d/%m/%Y')),
                   'cinema_admin',pt.theater_id,'products','Xem và xác nhận','product_plan_assignment',pt.id,
                   COALESCE(NULLIF(p.sent_by_name,''),'Quản lý tổng'),COALESCE(pt.sent_at,p.sent_at,NOW())
            FROM product_plan_theaters pt INNER JOIN product_plans p ON p.id=pt.plan_id
            WHERE pt.status='sent' AND p.status='sent'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),theater_id=VALUES(theater_id),action_view=VALUES(action_view),action_label=VALUES(action_label),expires_at=NULL");
    }

    // A product distribution grants a cinema the right to sell the selected
    // catalogue items. It is deliberately separate from the KPI plan above:
    // the assignment remains actionable until the cinema administrator has
    // acknowledged and synchronised it to the local POS inventory.
    if (tmsNotificationTableExists($db, 'product_distribution_theaters')
        && tmsNotificationTableExists($db, 'product_distributions')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='product_distribution_assignment' AND NOT EXISTS
            (SELECT 1 FROM product_distribution_theaters dt
             INNER JOIN product_distributions d ON d.id=dt.distribution_id
             WHERE dt.id=n.entity_id AND dt.status='published' AND d.status='published')");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,theater_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('product-distribution-assignment:',dt.id),'product_distribution','warning',
                   'Phân bố hàng hóa mới cần xác nhận',
                   CONCAT(d.distribution_code,' · ',d.title,' · ',
                          (SELECT COUNT(*) FROM product_distribution_items di WHERE di.distribution_id=d.id),' mặt hàng',
                          IF(COALESCE((SELECT SUM(di2.opening_stock) FROM product_distribution_items di2 WHERE di2.distribution_id=d.id),0)>0,
                             CONCAT(' · tồn đầu kỳ ',FORMAT((SELECT SUM(di3.opening_stock) FROM product_distribution_items di3 WHERE di3.distribution_id=d.id),0)),'')),
                   'cinema_admin',dt.theater_id,'products','Xem và xác nhận','product_distribution_assignment',dt.id,
                   COALESCE(NULLIF(d.published_by_name,''),'Quản lý tổng'),COALESCE(dt.published_at,d.published_at,NOW())
            FROM product_distribution_theaters dt
            INNER JOIN product_distributions d ON d.id=dt.distribution_id
            WHERE dt.status='published' AND d.status='published'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),severity=VALUES(severity),
                theater_id=VALUES(theater_id),action_view=VALUES(action_view),action_label=VALUES(action_label),
                created_by=VALUES(created_by),expires_at=NULL");
    }

    // Marketing movie-plan approvals are submitted in another TMS workspace,
    // but Quản lý tổng must receive them in the same durable inbox.  The
    // submission timestamp is part of the key so a revised and re-submitted
    // plan becomes a genuinely new unread notification.
    if (tmsNotificationTableExists($db, 'movie_plans')
        && tmsNotificationColumnExists($db, 'movie_plans', 'approval_status')
        && tmsNotificationColumnExists($db, 'movie_plans', 'marketing_owner_id')) {
        $db->query("UPDATE tms_notifications n SET n.expires_at=NOW()
            WHERE n.entity_type='marketing_movie_plan'
              AND n.category='marketing_approval'
              AND NOT EXISTS (
                  SELECT 1 FROM movie_plans mp
                  WHERE mp.id=n.entity_id
                    AND mp.approval_status='pending_approval'
                    AND n.notification_key=CONCAT('marketing-plan-approval:',mp.id,':',DATE_FORMAT(COALESCE(mp.submitted_at,mp.updated_at,mp.created_at),'%Y%m%d%H%i%s'))
              )");
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('marketing-plan-approval:',mp.id,':',DATE_FORMAT(COALESCE(mp.submitted_at,mp.updated_at,mp.created_at),'%Y%m%d%H%i%s')),
                   'marketing_approval','warning','Kế hoạch Marketing chờ phê duyệt',
                   CONCAT(COALESCE(NULLIF(mp.plan_code,''),CONCAT('KH-',mp.id)),' · ',COALESCE(NULLIF(mp.plan_name,''),mp.movie_title),' · ',COALESCE(mp.movie_title,'Chưa đặt tên')),
                   'super_admin','theater_plans','Xem và phê duyệt','marketing_movie_plan',mp.id,
                   COALESCE(NULLIF(mp.submitted_by,''),'Marketing'),COALESCE(mp.submitted_at,mp.updated_at,mp.created_at,NOW())
            FROM movie_plans mp
            WHERE mp.marketing_owner_id IS NOT NULL AND mp.approval_status='pending_approval'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),severity=VALUES(severity),target_roles=VALUES(target_roles),action_view=VALUES(action_view),action_label=VALUES(action_label),created_by=VALUES(created_by),expires_at=NULL");

        // Return the decision to the exact Marketing owner. These records are
        // generated only after a real review timestamp exists, avoiding demo
        // or historical draft data from creating noise.
        $db->query("INSERT INTO tms_notifications
            (notification_key,category,severity,title,message,target_roles,target_user_id,action_view,action_label,entity_type,entity_id,created_by,created_at)
            SELECT CONCAT('marketing-plan-result:',mp.id,':',DATE_FORMAT(mp.reviewed_at,'%Y%m%d%H%i%s')),
                   'marketing_result',IF(mp.approval_status='approved','success','warning'),
                   IF(mp.approval_status='approved','Kế hoạch đã được phê duyệt','Kế hoạch cần chỉnh sửa'),
                   CONCAT(COALESCE(NULLIF(mp.plan_code,''),CONCAT('KH-',mp.id)),' · ',COALESCE(NULLIF(mp.plan_name,''),mp.movie_title),
                          IF(mp.approval_status='revision_requested' AND COALESCE(mp.approval_note,'')<>'',CONCAT(' · ',mp.approval_note),'')),
                   'marketing_manager',mp.marketing_owner_id,'mkt-plans','Xem kết quả','marketing_movie_plan',mp.id,
                   COALESCE(NULLIF(mp.reviewed_by,''),'Quản lý tổng'),mp.reviewed_at
            FROM movie_plans mp
            WHERE mp.marketing_owner_id IS NOT NULL
              AND mp.approval_status IN ('approved','revision_requested')
              AND mp.reviewed_at IS NOT NULL
              AND mp.reviewed_at>'1970-01-02 00:00:00'
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),severity=VALUES(severity),target_user_id=VALUES(target_user_id),action_view=VALUES(action_view),action_label=VALUES(action_label),created_by=VALUES(created_by),expires_at=NULL");
    }
}

// Scope every cinema operator to one cinema.  This migration is intentionally
// here (before session restoration) so both a fresh login and an existing
// signed session receive the same theater_id from aurora_db.
$userTheaterColumn = $db->query("SHOW COLUMNS FROM users LIKE 'theater_id'");
if (!$userTheaterColumn || $userTheaterColumn->num_rows === 0) {
    $db->query("ALTER TABLE users ADD COLUMN theater_id BIGINT UNSIGNED NULL");
}
$profileAvatarColumns = array(
    'avatar_path' => "VARCHAR(255) NULL AFTER email",
    'avatar_mime' => "VARCHAR(80) NULL AFTER avatar_path",
    'avatar_updated_at' => "DATETIME NULL AFTER avatar_mime"
);
foreach ($profileAvatarColumns as $columnName => $columnDefinition) {
    $avatarColumn = $db->query("SHOW COLUMNS FROM users LIKE '".$db->real_escape_string($columnName)."'");
    if ((!$avatarColumn || $avatarColumn->num_rows === 0) && !$db->query("ALTER TABLE users ADD COLUMN `{$columnName}` {$columnDefinition}")) {
        jsonResponse(array('success'=>false,'message'=>'Không thể chuẩn bị dữ liệu ảnh đại diện trong aurora_db: '.$db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
}

// PHP 5.2 on WAMP can occasionally reuse an old session id. Keep a separate,
// signed TMS identity cookie so a reload always restores the account that most
// recently completed a TMS login. The cookie only contains an id and expiry;
// the active account is always re-read from aurora_db.
$tmsIdentitySecret = 'aurora-tms-identity-v1-9a3c71e5f2b4d8c6';
function setTmsIdentity($user) { // Hàm Backend xử lý nghiệp vụ: setTmsIdentity()
    global $tmsIdentitySecret;
    $id = isset($user['id']) ? (int)$user['id'] : 0;
    if ($id <= 0) return;
    $expires = time() + 28800;
    $payload = $id . '.' . $expires;
    $signature = hash_hmac('sha256', $payload, $tmsIdentitySecret); // Tính chữ ký điện tử bảo mật HMAC chống giả mạo tham số thanh toán
    setcookie('aurora_tms_identity', $payload . '.' . $signature, $expires, '/', '', !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off', true);
}
function clearTmsIdentity() { // Hàm Backend xử lý nghiệp vụ: clearTmsIdentity()
    setcookie('aurora_tms_identity', '', time() - 3600, '/');
}
function restoreTmsIdentity() { // Hàm Backend xử lý nghiệp vụ: restoreTmsIdentity()
    global $db, $tmsIdentitySecret;
    if (empty($_COOKIE['aurora_tms_identity'])) return;
    $parts = explode('.', $_COOKIE['aurora_tms_identity']);
    if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) return;
    $payload = $parts[0] . '.' . $parts[1];
    $expected = hash_hmac('sha256', $payload, $tmsIdentitySecret); // Tính chữ ký điện tử bảo mật HMAC chống giả mạo tham số thanh toán
    if ($parts[2] !== $expected || (int)$parts[1] < time()) { clearTmsIdentity(); return; }
    $userId = (int)$parts[0];
    $result = $db->query("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.theater_id,u.role,u.status,u.avatar_updated_at,IF(u.avatar_path IS NULL,0,1) AS has_avatar,t.name AS theater_name FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id = {$userId} AND u.status = 'active' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
    if (!$result || !($user = $result->fetch_assoc())) { clearTmsIdentity(); return; }
    // The signed identity is intentionally authoritative over a stale PHP
    // session. It is only issued after a successful credential check.
    $_SESSION['tms_user'] = $user;
}
restoreTmsIdentity();

require_once dirname(__FILE__) . '/../app/Http/Controllers/AdminController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/AuditLogController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/UserPreferencesController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/CommunicationController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/AttendanceController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/RevenueController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/ReportController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/PosDeviceController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/MarketingController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/PromotionDeploymentController.php';
require_once dirname(__FILE__) . '/../app/Http/Controllers/ProductPlanningController.php';
$controller = new AdminController($db);
$auditLogController = new AuditLogController($db);
$userPreferencesController = new UserPreferencesController($db);
$communicationController = new CommunicationController($db);
$attendanceController = new AttendanceController($db);
$revenueController = new RevenueController($db);
$reportController = new ReportController($db);
$posDeviceController = new PosDeviceController($db);
$marketingController = new MarketingController($db);
$promotionDeploymentController = new PromotionDeploymentController($db);
$productPlanningController = new ProductPlanningController($db);
$action = isset($_GET['action']) ? $_GET['action'] : 'health';

if ($action === 'user-preferences') {
    $userPreferencesController->handle($requestMethod);
}
if ($action === 'communications') {
    requireAdmin();
    $communicationController->handle($requestMethod);
}
if ($action === 'communication-file') {
    requireAdmin();
    $controller->requireRbacPermission('communications', 'view');
    $communicationController->download();
}
if ($action === 'ems-attendance') {
    requireAdmin();
    $controller->requireRbacPermission('attendance', 'view');
    $attendanceController->handle($requestMethod);
}

// Pricing is a dedicated, audited matrix rather than a generic CRUD list.
// Every consumer (TMS/POS/customer website) can therefore read the same
// day-type and time-slot price from aurora_db.
if ($action === 'ticket-pricing-policies') {
    if ($requestMethod === 'GET') $controller->ticketPricingPolicies();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->saveTicketPricingPolicy();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'theater-promotions') {
    $promotionDeploymentController->handle();
}

if ($action === 'promotion-image') {
    if($requestMethod!=='POST')jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $user=requireAdmin();$role=AdminController::normalizeRole($user['role']);
    if(!in_array($role,array('marketing_manager','super_admin'),true))jsonResponse(array('success'=>false,'message'=>'Bạn không có quyền tải ảnh chương trình khuyến mãi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    if(!isset($_FILES['image'])||!is_array($_FILES['image']))jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn ảnh chương trình.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $file=$_FILES['image'];if($file['error']!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']))jsonResponse(array('success'=>false,'message'=>'Không thể nhận tệp ảnh. Vui lòng thử lại.'),400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    if((int)$file['size']<1||(int)$file['size']>8*1024*1024)jsonResponse(array('success'=>false,'message'=>'Ảnh phải có dung lượng tối đa 8 MB.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $info=function_exists('getimagesize')?@getimagesize($file['tmp_name']):false;$mime=is_array($info)&&isset($info['mime'])?$info['mime']:'';
    $types=array('image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp');if(!isset($types[$mime]))jsonResponse(array('success'=>false,'message'=>'Ảnh phải là JPG, PNG hoặc WebP hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    if(is_array($info)&&((int)$info[0]<600||(int)$info[1]<300))jsonResponse(array('success'=>false,'message'=>'Ảnh cần có kích thước tối thiểu 600 × 300 px.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $directory=dirname(__FILE__).DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'promotions';if(!is_dir($directory)&&!mkdir($directory,0755,true)&&!is_dir($directory))jsonResponse(array('success'=>false,'message'=>'Không thể tạo thư mục ảnh CTKM.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $fileName='promotion-'.date('YmdHis').'-'.substr(sha1(uniqid((string)mt_rand(),true)),0,12).'.'.$types[$mime];$target=$directory.DIRECTORY_SEPARATOR.$fileName;
    if(!move_uploaded_file($file['tmp_name'],$target))jsonResponse(array('success'=>false,'message'=>'Không thể lưu ảnh chương trình trên máy chủ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $publicDirectory=str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']));$host=isset($_SERVER['HTTP_HOST'])&&preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/',$_SERVER['HTTP_HOST'])?$_SERVER['HTTP_HOST']:'localhost';$scheme=!empty($_SERVER['HTTPS'])&&strtolower($_SERVER['HTTPS'])!=='off'?'https':'http';$url=$scheme.'://'.$host.rtrim($publicDirectory,'/').'/uploads/promotions/'.rawurlencode($fileName);
    $original=$db->real_escape_string(substr((string)$file['name'],0,255));$fileEsc=$db->real_escape_string($fileName);$mimeEsc=$db->real_escape_string($mime);$urlEsc=$db->real_escape_string($url);$size=(int)$file['size'];$actor=(int)$user['id'];
    if(!$db->query("CREATE TABLE IF NOT EXISTS promotion_media_assets (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,promotion_id BIGINT UNSIGNED NULL,file_name VARCHAR(180) NOT NULL,original_name VARCHAR(255) NOT NULL,mime_type VARCHAR(80) NOT NULL,file_size INT UNSIGNED NOT NULL,public_url VARCHAR(500) NOT NULL,uploaded_by BIGINT UNSIGNED NULL,created_at DATETIME NOT NULL,KEY idx_promotion_media_promotion(promotion_id),KEY idx_promotion_media_uploader(uploaded_by,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci")||!$db->query("INSERT INTO promotion_media_assets(file_name,original_name,mime_type,file_size,public_url,uploaded_by,created_at) VALUES('{$fileEsc}','{$original}','{$mimeEsc}',{$size},'{$urlEsc}',{$actor},NOW())")){@unlink($target);jsonResponse(array('success'=>false,'message'=>'Không thể ghi nhận ảnh trong aurora_db.'),500);}
    jsonResponse(array('success'=>true,'message'=>'Đã tải ảnh chương trình và lưu vào thư viện aurora_db.','data'=>array('id'=>(int)$db->insert_id,'url'=>$url,'name'=>$fileName,'width'=>is_array($info)?(int)$info[0]:0,'height'=>is_array($info)?(int)$info[1]:0)),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'product-catalog-workflow') {
    $productPlanningController->handle('catalog', $requestMethod);
}
if ($action === 'product-product-image') {
    $productPlanningController->handle('media', $requestMethod);
}
if ($action === 'product-distributions') {
    $productPlanningController->handle('distributions', $requestMethod);
}
if ($action === 'product-plans') {
    $productPlanningController->handle('plans', $requestMethod);
}

if ($action === 'pos-staff') {
    $controller->posStaff();
}

if ($action === 'pos-counter-roles') {
    if ($requestMethod === 'GET') $controller->posCounterRoles();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'pos-counters') {
    if ($requestMethod === 'GET') $controller->posCounters();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'pos-staff-detail') {
    if ($requestMethod === 'GET') $controller->posStaffDetail();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'pos-sessions') {
    $controller->posSessions();
}

if ($action === 'pos-session-report') {
    $controller->posSessionReport();
}
if ($action === 'pos-session-report-export') {
    $controller->posSessionReportExport();
}

if ($action === 'pos-work-schedules') {
    $controller->posWorkSchedules();
}

// Accept media in small pieces so WAMP's upload_max_filesize never rejects a
// large trailer before PHP can handle it. The final file is validated again
// after all pieces are assembled.
if ($action === 'movie-media-chunk') {
    if ($requestMethod !== 'POST') jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 400);
    $user = requireAdmin();
    $role = AdminController::normalizeRole($user['role']);
    if (!in_array($role, array('super_admin', 'cinema_admin', 'marketing_manager'), true)) jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền tải media phim lên.'), 403);

    $kind = isset($_POST['kind']) ? $_POST['kind'] : '';
    $allowedMimeTypes = array(
        'poster' => array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'),
        'banner' => array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'),
        'trailer' => array('video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov')
    );
    $uploadId = isset($_POST['upload_id']) ? (string)$_POST['upload_id'] : '';
    $chunkIndex = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : -1;
    $chunkTotal = isset($_POST['chunk_total']) ? (int)$_POST['chunk_total'] : 0;
    $declaredSize = isset($_POST['file_size']) ? (int)$_POST['file_size'] : 0;
    if (!isset($allowedMimeTypes[$kind]) || !preg_match('/^[a-zA-Z0-9_-]{16,80}$/', $uploadId) || $chunkIndex < 0 || $chunkIndex >= $chunkTotal || $chunkTotal < 1 || $chunkTotal > 300 || $declaredSize < 1 || !isset($_FILES['chunk'])) jsonResponse(array('success' => false, 'message' => 'Dữ liệu tải tệp không hợp lệ.'), 400);

    $chunk = $_FILES['chunk'];
    if ($chunk['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($chunk['tmp_name'])) jsonResponse(array('success' => false, 'message' => 'Không thể nhận một phần của tệp. Vui lòng thử lại.'), 400);
    $maxBytes = $kind === 'trailer' ? 250 * 1024 * 1024 : 15 * 1024 * 1024;
    if ($declaredSize > $maxBytes) jsonResponse(array('success' => false, 'message' => 'Dung lượng tệp vượt quá giới hạn cho phép.'), 400);

    $baseDirectory = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'movies';
    $tempDirectory = $baseDirectory . DIRECTORY_SEPARATOR . '.chunks' . DIRECTORY_SEPARATOR . $uploadId;
    if (!is_dir($tempDirectory) && !mkdir($tempDirectory, 0755, true) && !is_dir($tempDirectory)) jsonResponse(array('success' => false, 'message' => 'Không thể chuẩn bị bộ nhớ tải tệp.'), 500);
    if (!move_uploaded_file($chunk['tmp_name'], $tempDirectory . DIRECTORY_SEPARATOR . $chunkIndex . '.part')) jsonResponse(array('success' => false, 'message' => 'Không thể lưu một phần của tệp.'), 500);
    if ($chunkIndex < $chunkTotal - 1) jsonResponse(array('success' => true, 'data' => array('complete' => false)));

    $assembledPath = $tempDirectory . DIRECTORY_SEPARATOR . 'assembled';
    $assembled = @fopen($assembledPath, 'wb');
    if (!$assembled) jsonResponse(array('success' => false, 'message' => 'Không thể ghép các phần của tệp.'), 500);
    for ($i = 0; $i < $chunkTotal; $i++) {
        $partPath = $tempDirectory . DIRECTORY_SEPARATOR . $i . '.part';
        if (!is_file($partPath)) { fclose($assembled); jsonResponse(array('success' => false, 'message' => 'Thiếu một phần của tệp. Vui lòng tải lại.'), 400); }
        $part = @fopen($partPath, 'rb');
        if (!$part) { fclose($assembled); jsonResponse(array('success' => false, 'message' => 'Không thể đọc một phần của tệp.'), 500); }
        stream_copy_to_stream($part, $assembled); fclose($part);
    }
    fclose($assembled);
    if ((int)filesize($assembledPath) !== $declaredSize) jsonResponse(array('success' => false, 'message' => 'Tệp tải lên không đầy đủ. Vui lòng thử lại.'), 400);
    $mimeInfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
    $mimeType = $mimeInfo ? finfo_file($mimeInfo, $assembledPath) : '';
    if ($mimeInfo) finfo_close($mimeInfo);
    // Older WAMP installations may report application/octet-stream for a
    // perfectly valid image after chunk assembly. Inspect image content first
    // and fall back to the original allowed extension only when necessary.
    if (($kind === 'poster' || $kind === 'banner') && function_exists('getimagesize')) {
        $imageInfo = @getimagesize($assembledPath);
        if (is_array($imageInfo) && !empty($imageInfo['mime'])) $mimeType = $imageInfo['mime'];
    }
    if (!isset($allowedMimeTypes[$kind][$mimeType])) {
        $originalExtension = strtolower(pathinfo(isset($chunk['name']) ? $chunk['name'] : '', PATHINFO_EXTENSION));
        $extensionMimeTypes = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime');
        if (isset($extensionMimeTypes[$originalExtension]) && isset($allowedMimeTypes[$kind][$extensionMimeTypes[$originalExtension]])) $mimeType = $extensionMimeTypes[$originalExtension];
    }
    if (!isset($allowedMimeTypes[$kind][$mimeType])) jsonResponse(array('success' => false, 'message' => $kind === 'trailer' ? 'Trailer phải là MP4, WebM hoặc MOV.' : 'Ảnh phải là JPG, PNG hoặc WebP.'), 400);
    $extension = $allowedMimeTypes[$kind][$mimeType];
    $fileName = 'movie-' . $kind . '-' . sha1(uniqid((string)mt_rand(), true)) . '.' . $extension;
    $targetPath = $baseDirectory . DIRECTORY_SEPARATOR . $fileName;
    if (!rename($assembledPath, $targetPath)) jsonResponse(array('success' => false, 'message' => 'Không thể lưu tệp vào thư viện media.'), 500);
    $chunkFiles = glob($tempDirectory . DIRECTORY_SEPARATOR . '*.part');
    if (!is_array($chunkFiles)) $chunkFiles = array();
    foreach ($chunkFiles as $partPath) @unlink($partPath);
    @rmdir($tempDirectory);
    $publicDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    $host = isset($_SERVER['HTTP_HOST']) && preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/', $_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $scheme = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
    jsonResponse(array('success' => true, 'data' => array('complete' => true, 'url' => $scheme . '://' . $host . rtrim($publicDirectory, '/') . '/uploads/movies/' . rawurlencode($fileName), 'name' => $fileName)), 201);
}

if ($action === 'movie-media') {
    if ($requestMethod !== 'POST') {
        jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 400);
    }
    $user = requireAdmin();
    $role = AdminController::normalizeRole($user['role']);
    if (!in_array($role, array('super_admin', 'cinema_admin', 'marketing_manager'), true)) {
        jsonResponse(array('success' => false, 'message' => 'Bạn không có quyền tải media phim lên.'), 403);
    }

    $kind = isset($_GET['kind']) ? $_GET['kind'] : '';
    $allowedMimeTypes = array(
        'poster' => array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'),
        'banner' => array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'),
        'trailer' => array('video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov')
    );
    if (!isset($allowedMimeTypes[$kind])) {
        jsonResponse(array('success' => false, 'message' => 'Loại media không hợp lệ.'), 400);
    }
    if (!isset($_FILES['media']) || !is_array($_FILES['media'])) {
        jsonResponse(array('success' => false, 'message' => 'Hãy chọn một tệp để tải lên.'), 400);
    }

    $file = $_FILES['media'];
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        jsonResponse(array('success' => false, 'message' => 'Tải tệp lên thất bại. Hãy thử tệp nhỏ hơn hoặc kiểm tra cấu hình upload của PHP.'), 400);
    }
    $maxBytes = $kind === 'trailer' ? 100 * 1024 * 1024 : 8 * 1024 * 1024;
    if ((int)$file['size'] <= 0 || (int)$file['size'] > $maxBytes) {
        $limit = $kind === 'trailer' ? '100 MB' : '8 MB';
        jsonResponse(array('success' => false, 'message' => 'Dung lượng tệp phải nhỏ hơn ' . $limit . '.'), 400);
    }
    $mimeType = '';
    if (function_exists('finfo_open')) {
        $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo ? finfo_file($fileInfo, $file['tmp_name']) : '';
        if ($fileInfo) finfo_close($fileInfo);
    }
    if ($mimeType === '' && function_exists('mime_content_type')) {
        $mimeType = mime_content_type($file['tmp_name']);
    }
    if ($mimeType === '' && !empty($file['type'])) {
        $mimeType = strtolower((string)$file['type']);
    }
    if ($mimeType === '' && !empty($file['name'])) {
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $extensionMap = array(
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime'
        );
        $mimeType = isset($extensionMap[$ext]) ? $extensionMap[$ext] : '';
    }
    if (!isset($allowedMimeTypes[$kind][$mimeType])) {
        jsonResponse(array('success' => false, 'message' => $kind === 'trailer' ? 'Trailer phải là MP4, WebM hoặc MOV.' : 'Ảnh phải có định dạng JPG, PNG hoặc WebP.'), 400);
    }

    $uploadDirectory = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'movies';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        jsonResponse(array('success' => false, 'message' => 'Không thể tạo thư mục lưu media trên máy chủ.'), 500);
    }
    $extension = $allowedMimeTypes[$kind][$mimeType];
    $fileName = 'movie-' . $kind . '-' . sha1(uniqid((string)mt_rand(), true)) . '.' . $extension;
    if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
        jsonResponse(array('success' => false, 'message' => 'Không thể lưu tệp vào thư mục media.'), 500);
    }
    $publicDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    $host = isset($_SERVER['HTTP_HOST']) && preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/', $_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $scheme = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
    $publicUrl = $scheme . '://' . $host . rtrim($publicDirectory, '/') . '/uploads/movies/' . rawurlencode($fileName);
    jsonResponse(array('success' => true, 'data' => array('url' => $publicUrl, 'name' => $fileName)), 201);
}

if ($action === 'health') {
    $resDb = $db->query('SELECT DATABASE()');
    $currentDb = 'unknown';
    if ($resDb) {
        $row = $resDb->fetch_row();
        if ($row && isset($row[0])) {
            $currentDb = $row[0];
        }
    }
    jsonResponse(array(
        'success' => true,
        'service' => 'aurora-tms',
        'database' => 'connected',
        'connected_database' => $currentDb,
        'roles_supported' => array('super_admin', 'cinema_admin', 'supervisor', 'accounting', 'marketing_manager'),
        'timestamp' => date('c')
    ));
}

if ($action === 'tables_info') {
    $tables = array();
    $q = $db->query("SHOW TABLES");
    if ($q) {
        while ($r = $q->fetch_row()) {
            $tables[] = $r[0];
        }
    }
    jsonResponse(array(
        'success' => true,
        'database' => $currentDb,
        'tables' => $tables
    ));
}

if ($action === 'login' && $requestMethod === 'POST') {
    $input = requestJson();
    $username = isset($input['username']) ? trim((string)$input['username']) : '';
    $password = isset($input['password']) ? (string)$input['password'] : '';

    if ($username === '' || $password === '') {
        writeTmsAuditLog($db, 'LOGIN_FAILED', 'Yêu cầu đăng nhập thiếu thông tin bắt buộc.', array('username'=>$username === '' ? 'anonymous' : $username,'role'=>'guest','module'=>'security','severity'=>'warning','status_code'=>400));
        jsonResponse(array('success' => false, 'message' => 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.'), 400);
    }

    $user = null;
    $stmt = $db->prepare('SELECT id, username, password_hash, full_name, phone, theater_id, role, status FROM users WHERE username = ? LIMIT 1');
    if (!$stmt) jsonResponse(array('success' => false, 'message' => 'Không thể chuẩn bị truy vấn đăng nhập trong aurora_db: ' . $db->error), 500);
    $stmt->bind_param('s', $username);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        jsonResponse(array('success' => false, 'message' => 'Không thể tra cứu tài khoản trong aurora_db: ' . $error), 500);
    }
    // get_result() requires mysqlnd, which is not bundled with the PHP 5.2
    // version used by the project's WAMP stack. Bind the selected columns
    // directly so login works on both the legacy runtime and modern PHP.
    $stmt->store_result();
    $id = $dbUsername = $passwordHash = $fullName = $phone = $theaterId = $role = $status = null;
    $stmt->bind_result($id, $dbUsername, $passwordHash, $fullName, $phone, $theaterId, $role, $status);
    if ($stmt->fetch()) {
        $user = array(
            'id' => $id,
            'username' => $dbUsername,
            'password_hash' => $passwordHash,
            'full_name' => $fullName,
            'phone' => $phone,
            'theater_id' => $theaterId,
            'role' => $role,
            'status' => $status
        );
    }
    $stmt->close();

    // Phone numbers can be shared by legacy staff records. Use the password
    // to disambiguate them, but only continue when exactly one account
    // matches. This keeps the documented phone-number login working without
    // ever selecting another account merely because it is active.
    if (!$user) {
        $stmt = $db->prepare('SELECT id, username, password_hash, full_name, phone, theater_id, role, status FROM users WHERE phone = ? ORDER BY id DESC'); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
        if (!$stmt) jsonResponse(array('success' => false, 'message' => 'Không thể chuẩn bị tra cứu số điện thoại trong aurora_db: ' . $db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $stmt->bind_param('s', $username);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            jsonResponse(array('success' => false, 'message' => 'Không thể tra cứu số điện thoại trong aurora_db: ' . $error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $stmt->store_result();
        $id = $dbUsername = $passwordHash = $fullName = $phone = $theaterId = $role = $status = null;
        $stmt->bind_result($id, $dbUsername, $passwordHash, $fullName, $phone, $theaterId, $role, $status);
        $matchedUsers = array();
        while ($stmt->fetch()) {
            $candidate = array(
                'id' => $id,
                'username' => $dbUsername,
                'password_hash' => $passwordHash,
                'full_name' => $fullName,
                'phone' => $phone,
                'theater_id' => $theaterId,
                'role' => $role,
                'status' => $status
            );
            if (passwordMatches($password, $passwordHash)) $matchedUsers[] = $candidate;
        }
        $stmt->close();
        if (count($matchedUsers) > 1) {
            // Ưu tiên tài khoản quản trị TMS chính thức, loại bỏ tài khoản đồng bộ POS (pos_*) hoặc customer trùng SĐT
            $tmsPrimary = array();
            foreach ($matchedUsers as $mUser) {
                $isPosShadow = strpos((string)$mUser['username'], 'pos_') === 0;
                $isCustomer = $mUser['role'] === 'customer';
                if (!$isPosShadow && !$isCustomer && $mUser['status'] === 'active') {
                    $tmsPrimary[] = $mUser;
                }
            }
            if (count($tmsPrimary) === 1) {
                $user = $tmsPrimary[0];
            } elseif (count($tmsPrimary) > 1) {
                $rolePriority = array('super_admin' => 1, 'director' => 1, 'cinema_admin' => 2, 'accounting' => 3, 'marketing_manager' => 4, 'supervisor' => 5);
                usort($tmsPrimary, function ($a, $b) use ($rolePriority) {
                    $pa = isset($rolePriority[$a['role']]) ? $rolePriority[$a['role']] : 99;
                    $pb = isset($rolePriority[$b['role']]) ? $rolePriority[$b['role']] : 99;
                    return $pa - $pb;
                });
                $user = $tmsPrimary[0];
            } else {
                jsonResponse(array('success' => false, 'message' => 'Thông tin đăng nhập khớp với nhiều tài khoản. Vui lòng dùng tên tài khoản TMS.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        if (!$user && count($matchedUsers) === 1) $user = $matchedUsers[0];
    }

    if ($user) {
        if (!passwordMatches($password, $user['password_hash'])) { // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            writeTmsAuditLog($db, 'LOGIN_FAILED', 'Đăng nhập thất bại do thông tin xác thực không đúng.', array('username'=>$user['username'],'user_id'=>$user['id'],'role'=>$user['role'],'module'=>'security','entity_type'=>'user','entity_id'=>$user['id'],'severity'=>'warning','status_code'=>401));
            jsonResponse(array('success' => false, 'message' => 'Tên đăng nhập hoặc mật khẩu không chính xác.'), 401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        if ($user['status'] !== 'active') {
            writeTmsAuditLog($db, 'LOGIN_BLOCKED', 'Tài khoản bị khóa hoặc ngưng hoạt động đã thử đăng nhập.', array('username'=>$user['username'],'user_id'=>$user['id'],'role'=>$user['role'],'module'=>'security','entity_type'=>'user','entity_id'=>$user['id'],'severity'=>'error','status_code'=>403));
            jsonResponse(array('success' => false, 'message' => 'Tài khoản nhân sự TMS đang bị khóa hoặc ngưng hoạt động.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $user['theater_name'] = '';
        $signedInTheaterId = isset($user['theater_id']) ? (int)$user['theater_id'] : 0;
        if ($signedInTheaterId > 0) {
            $theaterResult = $db->query('SELECT name FROM theaters WHERE id=' . $signedInTheaterId . ' LIMIT 1'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
            if ($theaterResult && ($theaterRow = $theaterResult->fetch_row())) {
                $user['theater_name'] = $theaterRow[0];
            }
            if ($theaterResult) $theaterResult->free();
        }

        if (!$db->query('UPDATE users SET last_login = NOW() WHERE id = ' . (int)$user['id'])) { // Cập nhật dữ liệu (UPDATE) trên bảng `users`
            jsonResponse(array('success' => false, 'message' => 'Không thể ghi nhận lần đăng nhập trong aurora_db: ' . $db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        unset($user['password_hash']); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
        $avatarResult = $db->query('SELECT avatar_updated_at,IF(avatar_path IS NULL,0,1) AS has_avatar FROM users WHERE id='.(int)$user['id'].' LIMIT 1'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        $avatarRow = $avatarResult ? $avatarResult->fetch_assoc() : null;
        $user['has_avatar'] = $avatarRow ? (bool)$avatarRow['has_avatar'] : false;
        $user['avatar_updated_at'] = $avatarRow ? $avatarRow['avatar_updated_at'] : null;

        $user['role'] = AdminController::normalizeRole($user['role']);
        if ($user['role'] === 'super_admin') {
            $user['theater_id'] = 0;
            $user['theater_name'] = 'Toàn hệ thống';
        }
        $roleDefs = AdminController::getRoleDefinitions();
        $user['role_info'] = isset($roleDefs[$user['role']]) ? $roleDefs[$user['role']] : array(
            'code' => $user['role'],
            'name' => $user['role'],
            'badge' => $user['role'],
            'color' => '#2563eb',
            'bg' => '#dbeafe'
        );

        $_SESSION = array();
        regenerateTmsSession();
        $_SESSION['tms_user'] = $user;
        setTmsIdentity($user);
        writeTmsAuditLog($db, 'LOGIN_SUCCESS', 'Đăng nhập TMS thành công.', array('user_id'=>$user['id'],'username'=>$user['username'],'role'=>$user['role'],'module'=>'security','entity_type'=>'session','severity'=>'success','status_code'=>200,'metadata'=>array('theater_id'=>(int)$user['theater_id'])));
        jsonResponse(array(
            'success' => true,
            'message' => 'Đăng nhập thành công với vai trò ' . $user['role_info']['name'],
            'data' => array('user' => $user)
        ));
    }

    // Every authenticated TMS account must exist in aurora_db. Creating a
    // temporary fallback user here used to leave the browser with no durable
    // server identity, allowing an old account session to reappear on F5.
    writeTmsAuditLog($db, 'LOGIN_FAILED', 'Đăng nhập thất bại do không tìm thấy tài khoản phù hợp.', array('username'=>$username,'role'=>'guest','module'=>'security','entity_type'=>'user','severity'=>'warning','status_code'=>401));
    jsonResponse(array('success' => false, 'message' => 'Tên đăng nhập hoặc mật khẩu không chính xác.'), 401); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'logout') {
    $logoutUser = !empty($_SESSION['tms_user']) ? $_SESSION['tms_user'] : array();
    if (!empty($logoutUser)) writeTmsAuditLog($db, 'LOGOUT', 'Đăng xuất TMS an toàn.', array('user_id'=>$logoutUser['id'],'username'=>$logoutUser['username'],'role'=>$logoutUser['role'],'module'=>'security','entity_type'=>'session','severity'=>'info','status_code'=>200));
    unset($_SESSION['tms_user']);
    if (session_id()) {
        session_destroy();
    }
    setcookie(session_name(), '', time() - 3600, '/');
    clearTmsIdentity();
    jsonResponse(array('success' => true, 'message' => 'Đã đăng xuất thành công khỏi TMS.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'me') {
    $user = requireAdmin();
    $roleDefs = AdminController::getRoleDefinitions();
    $user['role_info'] = isset($roleDefs[$user['role']]) ? $roleDefs[$user['role']] : null;
    jsonResponse(array('success' => true, 'data' => $user)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'account-avatar') {
    $sessionUser = requireAdmin();
    $currentUserId = (int)$sessionUser['id'];
    $avatarDirectory = dirname(dirname(dirname(__FILE__))) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profile-avatars';

    if ($requestMethod === 'GET') {
        $targetUserId = isset($_GET['id']) ? (int)$_GET['id'] : $currentUserId;
        $result = $db->query("SELECT avatar_path,avatar_mime,avatar_updated_at FROM users WHERE id={$targetUserId} AND status='active' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        $avatar = $result ? $result->fetch_assoc() : null;
        if (!$avatar || empty($avatar['avatar_path'])) jsonResponse(array('success'=>false,'message'=>'Tài khoản chưa có ảnh đại diện.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $safeName = basename($avatar['avatar_path']);
        $path = $avatarDirectory . DIRECTORY_SEPARATOR . $safeName;
        if (!is_file($path)) jsonResponse(array('success'=>false,'message'=>'Tệp ảnh đại diện không còn tồn tại.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=300');
        header('Content-Type: '.($avatar['avatar_mime'] ? $avatar['avatar_mime'] : 'image/jpeg'));
        header('Content-Length: '.filesize($path));
        header('Content-Disposition: inline; filename="avatar"');
        readfile($path);
        exit;
    }

    if ($requestMethod === 'POST') {
        $file = isset($_FILES['avatar']) ? $_FILES['avatar'] : null;
        if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) jsonResponse(array('success'=>false,'message'=>'Không nhận được tệp ảnh hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $size = isset($file['size']) ? (int)$file['size'] : 0;
        if ($size < 1 || $size > 5 * 1024 * 1024) jsonResponse(array('success'=>false,'message'=>'Ảnh đại diện phải nhỏ hơn 5 MB.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!$imageInfo || empty($imageInfo[0]) || empty($imageInfo[1])) jsonResponse(array('success'=>false,'message'=>'Tệp được chọn không phải là hình ảnh hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ((int)$imageInfo[0] < 64 || (int)$imageInfo[1] < 64 || (int)$imageInfo[0] > 5000 || (int)$imageInfo[1] > 5000) jsonResponse(array('success'=>false,'message'=>'Kích thước ảnh phải từ 64×64 đến 5000×5000 pixel.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $mime = isset($imageInfo['mime']) ? strtolower($imageInfo['mime']) : '';
        $extensions = array('image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp');
        if (!isset($extensions[$mime])) jsonResponse(array('success'=>false,'message'=>'Chỉ hỗ trợ ảnh JPG, PNG, GIF hoặc WebP.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if (!is_dir($avatarDirectory) && !mkdir($avatarDirectory, 0775, true)) jsonResponse(array('success'=>false,'message'=>'Không thể tạo thư mục lưu ảnh đại diện.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $random = function_exists('random_bytes') ? bin2hex(random_bytes(20)) : sha1(uniqid((string)mt_rand(), true).microtime());
        $storedName = 'tms-'.$currentUserId.'-'.$random.'.'.$extensions[$mime];
        $targetPath = $avatarDirectory . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($file['tmp_name'], $targetPath)) jsonResponse(array('success'=>false,'message'=>'Không thể lưu ảnh đại diện lên máy chủ.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $oldResult = $db->query("SELECT avatar_path FROM users WHERE id={$currentUserId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        $oldAvatar = $oldResult ? $oldResult->fetch_assoc() : null;
        $storedEsc = $db->real_escape_string($storedName);
        $mimeEsc = $db->real_escape_string($mime);
        if (!$db->query("UPDATE users SET avatar_path='{$storedEsc}',avatar_mime='{$mimeEsc}',avatar_updated_at=NOW(),updated_at=NOW() WHERE id={$currentUserId} AND status='active'")) { // Cập nhật dữ liệu (UPDATE) trên bảng `users`
            @unlink($targetPath);
            jsonResponse(array('success'=>false,'message'=>'Không thể ghi ảnh đại diện vào aurora_db: '.$db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if ($oldAvatar && !empty($oldAvatar['avatar_path']) && basename($oldAvatar['avatar_path']) !== $storedName) @unlink($avatarDirectory.DIRECTORY_SEPARATOR.basename($oldAvatar['avatar_path']));
        $updated = $db->query("SELECT avatar_updated_at FROM users WHERE id={$currentUserId} LIMIT 1")->fetch_assoc(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        writeTmsAuditLog($db,'PROFILE_AVATAR_UPDATED','Cập nhật ảnh đại diện tài khoản.',array('user_id'=>$currentUserId,'username'=>$sessionUser['username'],'role'=>$sessionUser['role'],'module'=>'account','entity_type'=>'user','entity_id'=>$currentUserId,'severity'=>'success','status_code'=>200));
        jsonResponse(array('success'=>true,'message'=>'Đã cập nhật ảnh đại diện.','data'=>array('has_avatar'=>true,'avatar_updated_at'=>$updated['avatar_updated_at']))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    if ($requestMethod === 'DELETE') {
        $result = $db->query("SELECT avatar_path FROM users WHERE id={$currentUserId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        $oldAvatar = $result ? $result->fetch_assoc() : null;
        if (!$db->query("UPDATE users SET avatar_path=NULL,avatar_mime=NULL,avatar_updated_at=NULL,updated_at=NOW() WHERE id={$currentUserId}")) jsonResponse(array('success'=>false,'message'=>'Không thể xóa ảnh đại diện trong aurora_db.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($oldAvatar && !empty($oldAvatar['avatar_path'])) @unlink($avatarDirectory.DIRECTORY_SEPARATOR.basename($oldAvatar['avatar_path']));
        writeTmsAuditLog($db,'PROFILE_AVATAR_REMOVED','Xóa ảnh đại diện tài khoản.',array('user_id'=>$currentUserId,'username'=>$sessionUser['username'],'role'=>$sessionUser['role'],'module'=>'account','entity_type'=>'user','entity_id'=>$currentUserId,'severity'=>'info','status_code'=>200));
        jsonResponse(array('success'=>true,'message'=>'Đã xóa ảnh đại diện.','data'=>array('has_avatar'=>false,'avatar_updated_at'=>null))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho ảnh đại diện.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'account-profile') {
    $sessionUser = requireAdmin();
    $userId = (int)$sessionUser['id'];

    if ($requestMethod === 'PUT') {
        $input = requestJson();
        $fullName = isset($input['full_name']) ? trim((string)$input['full_name']) : '';
        $email = isset($input['email']) ? trim((string)$input['email']) : '';
        $phone = isset($input['phone']) ? preg_replace('/[\s.\-]/', '', trim((string)$input['phone'])) : '';
        $currentPassword = isset($input['current_password']) ? (string)$input['current_password'] : '';
        $newPassword = isset($input['new_password']) ? (string)$input['new_password'] : '';

        if ($fullName === '' || strlen($fullName) > 120) jsonResponse(array('success'=>false,'message'=>'Họ và tên phải có từ 1 đến 120 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($email === '' || strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) jsonResponse(array('success'=>false,'message'=>'Email công việc không đúng định dạng.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($phone !== '' && !preg_match('/^(?:\+84|0)[0-9]{9,10}$/', $phone)) jsonResponse(array('success'=>false,'message'=>'Số điện thoại phải bắt đầu bằng 0 hoặc +84 và có độ dài hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($newPassword !== '' && strlen($newPassword) < 8) jsonResponse(array('success'=>false,'message'=>'Mật khẩu mới phải có ít nhất 8 ký tự.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $passwordSql = '';
        if ($newPassword !== '') {
            if ($currentPassword === '') jsonResponse(array('success'=>false,'message'=>'Vui lòng nhập mật khẩu hiện tại để đổi mật khẩu.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $passwordResult = $db->query("SELECT password_hash FROM users WHERE id={$userId} LIMIT 1"); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $passwordRow = $passwordResult ? $passwordResult->fetch_assoc() : null;
            if (!$passwordRow || !passwordMatches($currentPassword, $passwordRow['password_hash'])) { // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
                writeTmsAuditLog($db, 'PROFILE_PASSWORD_REJECTED', 'Đổi mật khẩu bị từ chối do mật khẩu hiện tại không đúng.', array('user_id'=>$userId,'username'=>$sessionUser['username'],'role'=>$sessionUser['role'],'module'=>'account','entity_type'=>'user','entity_id'=>$userId,'severity'=>'warning','status_code'=>422));
                jsonResponse(array('success'=>false,'message'=>'Mật khẩu hiện tại không chính xác.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $newHash = function_exists('password_hash') ? password_hash($newPassword, PASSWORD_BCRYPT) : crypt($newPassword); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $passwordSql = ", password_hash='".$db->real_escape_string($newHash)."'"; // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
        }

        $fullNameEsc = $db->real_escape_string($fullName);
        $emailEsc = $db->real_escape_string($email);
        $phoneEsc = $db->real_escape_string($phone);
        if (!$db->query("UPDATE users SET full_name='{$fullNameEsc}',email='{$emailEsc}',phone='{$phoneEsc}',updated_at=NOW(){$passwordSql} WHERE id={$userId} AND status='active'")) { // Cập nhật dữ liệu (UPDATE) trên bảng `users`
            jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật hồ sơ trong aurora_db: '.$db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        writeTmsAuditLog($db, 'PROFILE_UPDATED', $newPassword !== '' ? 'Cập nhật hồ sơ cá nhân và mật khẩu.' : 'Cập nhật hồ sơ cá nhân.', array('user_id'=>$userId,'username'=>$sessionUser['username'],'role'=>$sessionUser['role'],'module'=>'account','entity_type'=>'user','entity_id'=>$userId,'severity'=>'success','status_code'=>200,'metadata'=>array('password_changed'=>$newPassword !== '')));
    } else if ($requestMethod !== 'GET') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho hồ sơ tài khoản.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $profileResult = $db->query("SELECT u.id,u.username,u.full_name,u.email,u.phone,u.role,u.status,u.theater_id,u.last_login,u.created_at,u.updated_at,u.avatar_updated_at,IF(u.avatar_path IS NULL,0,1) AS has_avatar,t.name AS theater_name,t.address AS theater_address,t.city AS theater_city,'' AS theater_phone,(SELECT COUNT(*) FROM screens s WHERE s.theater_id=t.id) AS total_screens,'active' AS theater_status FROM users u LEFT JOIN theaters t ON t.id=u.theater_id WHERE u.id={$userId} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
    if (!$profileResult) jsonResponse(array('success'=>false,'message'=>'Không thể tải hồ sơ tài khoản từ aurora_db: '.$db->error),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $profile = $profileResult->fetch_assoc();
    if (!$profile) jsonResponse(array('success'=>false,'message'=>'Không tìm thấy hồ sơ tài khoản trong aurora_db.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $profile['id'] = (int)$profile['id'];
    $profile['theater_id'] = (int)$profile['theater_id'];
    $profile['total_screens'] = (int)$profile['total_screens'];
    $profile['has_avatar'] = (bool)$profile['has_avatar'];
    $profile['role'] = AdminController::normalizeRole($profile['role']);
    if ($profile['role'] === 'super_admin') {
        $theaterCountResult = $db->query("SELECT COUNT(*) FROM theaters"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        $screenCountResult = $db->query("SELECT COUNT(*) FROM screens"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
        $theaterCountRow = $theaterCountResult ? $theaterCountResult->fetch_row() : array(0);
        $screenCountRow = $screenCountResult ? $screenCountResult->fetch_row() : array(0);
        $profile['scope_mode'] = 'system';
        $profile['scope_name'] = 'Toàn hệ thống Aurora Cinema';
        $profile['theater_id'] = 0;
        $profile['theater_name'] = null;
        $profile['theater_address'] = null;
        $profile['theater_city'] = null;
        $profile['theater_phone'] = null;
        $profile['theater_status'] = null;
        $profile['total_theaters'] = isset($theaterCountRow[0]) ? (int)$theaterCountRow[0] : 0;
        $profile['total_screens'] = isset($screenCountRow[0]) ? (int)$screenCountRow[0] : 0;
    } else {
        $profile['scope_mode'] = 'theater';
        $profile['scope_name'] = !empty($profile['theater_name']) ? $profile['theater_name'] : 'Chưa được gán rạp';
        $profile['total_theaters'] = $profile['theater_id'] > 0 ? 1 : 0;
    }
    $roleDefs = AdminController::getRoleDefinitions();
    $profile['role_info'] = isset($roleDefs[$profile['role']]) ? $roleDefs[$profile['role']] : null;
    $profile['source'] = 'aurora_db';
    $_SESSION['tms_user'] = array_merge($_SESSION['tms_user'], array('full_name'=>$profile['full_name'],'phone'=>$profile['phone'],'email'=>$profile['email']));
    setTmsIdentity($_SESSION['tms_user']);
    jsonResponse(array('success'=>true,'message'=>$requestMethod === 'PUT' ? 'Đã cập nhật hồ sơ tài khoản trong aurora_db.' : 'Đã tải hồ sơ tài khoản từ aurora_db.','data'=>$profile)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'roles') {
    requireAdmin();
    jsonResponse(array('success' => true, 'roles' => array_values(AdminController::getRoleDefinitions()))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'notifications') {
    $user = requireAdmin();
    if (!ensureTmsNotificationSchema($db)) {
        jsonResponse(array('success' => false, 'message' => 'Không thể khởi tạo trung tâm thông báo trong aurora_db.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    syncTmsOperationalNotifications($db);

    $userId = (int)$user['id'];
    $role = $db->real_escape_string(AdminController::normalizeRole($user['role']));
    $theaterId = isset($user['theater_id']) ? (int)$user['theater_id'] : 0;
    $displayName = $db->real_escape_string(isset($user['full_name']) ? $user['full_name'] : $user['username']);
    $welcomeKey = $db->real_escape_string('tms-welcome:' . $userId);
    $db->query("INSERT IGNORE INTO tms_notifications
        (notification_key,category,severity,title,message,target_roles,target_user_id,action_view,action_label,created_by,created_at)
        VALUES ('{$welcomeKey}','system','success','Trung tâm thông báo đã sẵn sàng',
        'Xin chào {$displayName}. Các công việc cần xử lý sẽ được cập nhật tại đây theo đúng vai trò và phạm vi rạp.',
        'all',{$userId},'dashboard','Về tổng quan','Aurora System',NOW())");

    $scope = "(n.target_user_id={$userId} OR (n.target_user_id IS NULL AND (n.target_roles='all' OR FIND_IN_SET('{$role}',n.target_roles)>0)))";
    if (AdminController::normalizeRole($user['role']) === 'accounting' && $theaterId > 0) {
        $scope .= " AND (n.theater_id IS NULL OR n.theater_id={$theaterId})";
    }
    if ($role !== 'super_admin' && $theaterId > 0) {
        $scope .= " AND (n.theater_id IS NULL OR n.theater_id={$theaterId})";
    } else if ($role !== 'super_admin') {
        $scope .= " AND n.theater_id IS NULL";
    }
    $scope .= " AND (n.expires_at IS NULL OR n.expires_at>NOW())";

    if ($requestMethod === 'GET') {
        $filter = isset($_GET['filter']) ? (string)$_GET['filter'] : 'all';
        if (!in_array($filter, array('all','unread','actionable'), true)) $filter = 'all';
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 40;
        if ($limit < 1) $limit = 1;
        if ($limit > 100) $limit = 100;
        $filterCondition = '';
        if ($filter === 'unread') $filterCondition = ' AND r.read_at IS NULL';
        if ($filter === 'actionable') $filterCondition = " AND n.action_view IS NOT NULL AND n.entity_type IS NOT NULL";
        $result = $db->query("SELECT n.id,n.category,n.severity,n.title,n.message,n.theater_id,n.action_view,n.action_label,
                n.entity_type,n.entity_id,n.created_by,n.created_at,r.read_at
            FROM tms_notifications n
            LEFT JOIN tms_notification_receipts r ON r.notification_id=n.id AND r.user_id={$userId}
            WHERE {$scope} AND r.dismissed_at IS NULL{$filterCondition}
            ORDER BY (r.read_at IS NULL) DESC,n.created_at DESC,n.id DESC LIMIT {$limit}");
        if (!$result) jsonResponse(array('success' => false, 'message' => 'Không thể tải thông báo từ aurora_db: '.$db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $items = array();
        while ($row = $result->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['theater_id'] = $row['theater_id'] === null ? null : (int)$row['theater_id'];
            $row['entity_id'] = $row['entity_id'] === null ? null : (int)$row['entity_id'];
            $row['is_read'] = $row['read_at'] !== null;
            $items[] = $row;
        }
        $countResult = $db->query("SELECT
                SUM(IF(r.read_at IS NULL,1,0)) AS unread_count,
                SUM(IF(n.action_view IS NOT NULL AND n.entity_type IS NOT NULL,1,0)) AS actionable_count,
                SUM(IF(n.severity IN ('warning','critical') AND r.read_at IS NULL,1,0)) AS priority_count,
                COUNT(*) AS total_count
            FROM tms_notifications n
            LEFT JOIN tms_notification_receipts r ON r.notification_id=n.id AND r.user_id={$userId}
            WHERE {$scope} AND r.dismissed_at IS NULL");
        $countRow = $countResult ? $countResult->fetch_assoc() : array();
        jsonResponse(array('success' => true, 'data' => $items, 'summary' => array(
            'unread' => isset($countRow['unread_count']) ? (int)$countRow['unread_count'] : 0,
            'actionable' => isset($countRow['actionable_count']) ? (int)$countRow['actionable_count'] : 0,
            'priority' => isset($countRow['priority_count']) ? (int)$countRow['priority_count'] : 0,
            'total' => isset($countRow['total_count']) ? (int)$countRow['total_count'] : 0,
            'returned' => count($items), 'filter' => $filter,
            'source' => 'aurora_db', 'refreshed_at' => date('Y-m-d H:i:s')
        )));
    }

    if ($requestMethod === 'POST' || $requestMethod === 'PUT') {
        $input = requestJson();
        $operation = isset($input['operation']) ? (string)$input['operation'] : 'read';
        $notificationId = isset($input['notification_id']) ? (int)$input['notification_id'] : 0;
        if (!in_array($operation, array('read','read_all','dismiss'), true)) {
            jsonResponse(array('success' => false, 'message' => 'Thao tác thông báo không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if (($operation === 'read' || $operation === 'dismiss') && $notificationId < 1) {
            jsonResponse(array('success' => false, 'message' => 'Thiếu mã thông báo.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $idCondition = $operation === 'read_all' ? '' : ' AND n.id=' . $notificationId;
        $dismissedValue = $operation === 'dismiss' ? 'NOW()' : 'NULL';
        $sql = "INSERT INTO tms_notification_receipts (notification_id,user_id,read_at,dismissed_at,created_at,updated_at)
            SELECT n.id,{$userId},NOW(),{$dismissedValue},NOW(),NOW() FROM tms_notifications n
            WHERE {$scope}{$idCondition}
            ON DUPLICATE KEY UPDATE read_at=NOW(),dismissed_at=" . ($operation === 'dismiss' ? 'NOW()' : 'dismissed_at') . ",updated_at=NOW()";
        if (!$db->query($sql)) jsonResponse(array('success' => false, 'message' => 'Không thể cập nhật trạng thái thông báo: '.$db->error), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if ($operation !== 'read_all' && $db->affected_rows < 1) {
            jsonResponse(array('success' => false, 'message' => 'Thông báo không tồn tại hoặc không thuộc phạm vi của bạn.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success' => true, 'message' => $operation === 'dismiss' ? 'Đã ẩn thông báo.' : 'Đã cập nhật trạng thái đã đọc.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho thông báo.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'promotion-plan-approvals') {
    $user = requireAdmin();
    if (AdminController::normalizeRole($user['role']) !== 'super_admin') {
        jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được xử lý hồ sơ khuyến mãi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ($requestMethod !== 'GET' && $requestMethod !== 'PUT') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $controller->requireRbacPermission('vouchers', $requestMethod === 'GET' ? 'view' : 'approve');
    $marketingController->handle('promotion-approvals');
}

if ($action === 'voucher-plan-approvals') {
    $user = requireAdmin();
    if (AdminController::normalizeRole($user['role']) !== 'super_admin') {
        jsonResponse(array('success'=>false,'message'=>'Chỉ Quản lý tổng được truy cập hàng đợi duyệt voucher.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ($requestMethod !== 'GET' && $requestMethod !== 'PUT') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $controller->requireRbacPermission('vouchers', $requestMethod === 'GET' ? 'view' : 'approve');
    $marketingController->handle('voucher-plans');
}

if (strpos($action, 'marketing-') === 0) {
    $user = requireAdmin();
    if ($action === 'marketing-voucher-plans' && AdminController::normalizeRole($user['role']) === 'super_admin') {
        $controller->requireRbacPermission('vouchers', $requestMethod === 'GET' ? 'view' : 'approve');
    } else {
        $controller->requireRbacPermission('marketing', $requestMethod === 'GET' ? 'view' : 'update');
    }
    $marketingController->handle(substr($action, strlen('marketing-')));
}

if ($action === 'permissions') {
    requireAdmin();
    if ($requestMethod === 'GET') $controller->permissionMatrix();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->savePermissionMatrix();
    jsonResponse(array('success'=>false, 'message'=>'Phương thức không được hỗ trợ cho ma trận phân quyền.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'my-permissions') {
    if ($requestMethod === 'GET') $controller->myPermissions();
    jsonResponse(array('success'=>false, 'message'=>'Phương thức không được hỗ trợ cho quyền hiện tại.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'account-permissions') {
    requireAdmin();
    $controller->requireRbacPermission('users', $requestMethod === 'GET' ? 'view' : 'update');
    if ($requestMethod === 'GET') $controller->accountPermissions();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->saveAccountPermissions();
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho quyền tài khoản.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'account-theaters') {
    requireAdmin();
    if ($requestMethod === 'GET') {
        $controller->requireRbacPermission('users', 'view');
        $controller->accountTheaters();
    }
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho danh sách rạp cấp tài khoản.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'users') {
    requireAdmin();
    $userPermissionAction = $requestMethod === 'GET' ? 'view' : ($requestMethod === 'DELETE' || isset($_GET['delete']) ? 'delete' : (!empty($_GET['id']) ? 'update' : 'create'));
    $controller->requireRbacPermission('users', $userPermissionAction);
    if ($requestMethod === 'GET') {
        $controller->listUsers();
    }
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') {
        if (isset($_GET['delete']) || (isset($_GET['action_type']) && $_GET['action_type'] === 'delete')) {
            $controller->deleteUser();
        }
        $controller->saveUser();
    }
    if ($requestMethod === 'DELETE') {
        $controller->deleteUser();
    }
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho users.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'identity-directory') {
    requireAdmin();
    $controller->requireRbacPermission('users', 'view');
    if ($requestMethod === 'GET') $controller->identityDirectory();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho danh bạ tài khoản.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'cinema-customers') {
    requireAdmin();
    $controller->requireRbacPermission('customers', 'view');
    if ($requestMethod === 'GET') $controller->cinemaCustomers();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho danh sách khách hàng.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'customer-commerce-profile') {
    requireAdmin();
    $controller->requireRbacPermission('customers', 'view');
    if ($requestMethod === 'GET') $controller->customerCommerceProfile();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho hồ sơ khách hàng.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'cinema-booking-history') {
    requireAdmin();
    $controller->requireRbacPermission('booking_history', 'view');
    if ($requestMethod === 'GET') $controller->cinemaBookingHistory();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho lịch sử đặt vé.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'cinema-booking-detail') {
    requireAdmin();
    $controller->requireRbacPermission('booking_history', 'view');
    if ($requestMethod === 'GET') $controller->cinemaBookingDetail();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho chi tiết booking.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'identity-status') {
    requireAdmin();
    $controller->requireRbacPermission('users', 'update');
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateIdentityStatus();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho trạng thái tài khoản.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'customer-account-status') {
    requireAdmin();
    $controller->requireRbacPermission('customers', 'update');
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateCustomerStatus();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho trạng thái customer.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'accounting-dashboard') {
    requireAdmin();
    if ($requestMethod !== 'GET') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $controller->requireRbacPermission('dashboard', 'view');
    $controller->accountingDashboard();
}

if ($action === 'dashboard') {
    requireAdmin();
    $controller->requireRbacPermission('dashboard', false);
    $controller->dashboard();
}

if ($action === 'cinema-schedule-board') {
    requireAdmin();
    $controller->requireRbacPermission('schedules', 'view');
    if ($requestMethod === 'GET') $controller->cinemaScheduleBoard();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho bảng điều phối lịch chiếu.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'schedule-movies') {
    requireAdmin();
    $controller->requireRbacPermission('schedules', 'view');
    if ($requestMethod === 'GET') $controller->scheduleMovies();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho danh sách phim lập lịch.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'schedule-theaters') {
    requireAdmin();
    $controller->requireRbacPermission('schedules', 'view');
    if ($requestMethod === 'GET') $controller->scheduleTheaters();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho danh sách rạp lập lịch.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'schedule-availability') {
    if ($requestMethod === 'POST') {
        requireAdmin();
        $controller->requireRbacPermission('schedules', true);
        $controller->scheduleAvailability();
    }
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho kiểm tra khung giờ trống.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'schedule-auto') {
    if ($requestMethod === 'POST') {
        requireAdmin();
        $controller->requireRbacPermission('schedules', true);
        $controller->scheduleAuto();
    }
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho xếp lịch tự động.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'movie-plan-detail') {
    requireAdmin();
    $controller->requireRbacPermission('movies', $requestMethod === 'GET' ? 'view' : 'update');
    if ($requestMethod === 'GET') $controller->moviePlanDetail();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateMoviePlanTask();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho chi tiết kế hoạch.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'movie-plan-action') {
    requireAdmin();
    $controller->requireRbacPermission('movies', 'approve');
    if ($requestMethod === 'POST') $controller->executeMoviePlanAction();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho thao tác triển khai.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'movie-plan-screen-preparation') {
    requireAdmin();
    $controller->requireRbacPermission('movies', $requestMethod === 'GET' ? 'view' : 'update');
    if ($requestMethod === 'GET' || $requestMethod === 'POST') $controller->moviePlanScreenPreparation();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho chuẩn bị phòng chiếu.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'revenue') {
    $revenueController->index();
}

if ($action === 'transactions') {
    requireAdmin();
    $controller->requireRbacPermission('transactions_refunds', $requestMethod === 'GET' ? 'view' : 'create');
    if ($requestMethod === 'POST') {
        $controller->createTransaction();
    }
    $controller->transactions();
}

if ($action === 'refunds') {
    requireAdmin();
    $controller->requireRbacPermission('transactions_refunds', $requestMethod === 'GET' ? 'view' : ($requestMethod === 'PUT' ? 'approve' : 'create'));
    if ($requestMethod === 'GET') {
        $_GET['view'] = 'refund';
        $controller->transactionCenter();
    }
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateTransactionCenter();
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho hồ sơ hoàn tiền.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'accounting-reconciliation') {
    requireAdmin();
    if ($requestMethod !== 'GET' && $requestMethod !== 'POST') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $controller->requireRbacPermission('transactions_refunds', $requestMethod === 'POST' ? 'create' : 'view');
    $controller->accountingReconciliation($requestMethod);
}

if ($action === 'accounting-invoices') {
    requireAdmin();
    if ($requestMethod !== 'GET' && $requestMethod !== 'POST') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $controller->requireRbacPermission('transactions_refunds', $requestMethod === 'POST' ? 'create' : 'view');
    $controller->accountingInvoices($requestMethod);
}

if ($action === 'accounting-refunds') {
    $user = requireAdmin();
    $role = AdminController::normalizeRole($user['role']);
    if (!in_array($role,array('accounting','super_admin'),true)) {
        jsonResponse(array('success'=>false,'message'=>'Chức năng thực hiện hoàn tiền dành cho Kế toán.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ($requestMethod !== 'GET' && $requestMethod !== 'PUT') {
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho chức năng hoàn tiền.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $controller->requireRbacPermission('refund_execution', $requestMethod === 'GET' ? 'view' : 'approve');
    if ($requestMethod === 'GET') {
        $_GET['view'] = 'refund';
        $controller->transactionCenter();
    }
    $controller->updateTransactionCenter();
}

if ($action === 'transaction-center') {
    requireAdmin();
    $controller->requireRbacPermission('transactions_refunds', $requestMethod === 'GET' ? 'view' : ($requestMethod === 'POST' ? 'create' : 'approve'));
    if ($requestMethod === 'GET' && isset($_GET['order_id'])) {
        $controller->transactionCasePreview();
    }
    if ($requestMethod === 'GET') $controller->transactionCenter();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateTransactionCenter();
    jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ cho trung tâm giao dịch.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'seats') {
    $controller->seats();
}

if ($action === 'screen-seat-map') {
    requireAdmin();
    $controller->requireRbacPermission('screens', $requestMethod === 'GET' ? 'view' : 'update');
    if ($requestMethod === 'GET') $controller->screenSeatMap();
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') $controller->updateShowtimeSeatLocks();
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ cho sơ đồ ghế.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'cinema-system-overview' && $requestMethod === 'GET') {
    requireAdmin();
    $controller->requireRbacPermission('cinemas', 'view');
    $controller->cinemaSystemOverview();
}

if ($action === 'cinema-address-catalog' && $requestMethod === 'GET') {
    requireAdmin();
    $controller->requireRbacPermission('cinemas', 'view');
    $controller->cinemaAddressCatalog();
}

if ($action === 'cinema-system-theaters' && in_array($requestMethod, array('POST','PUT'), true)) {
    requireAdmin();
    $controller->requireRbacPermission('cinemas', $requestMethod === 'POST' ? 'create' : 'update');
    $controller->createCinemaTheater();
}

if ($action === 'cinema-system-screens' && $requestMethod === 'POST') {
    requireAdmin();
    $controller->requireRbacPermission('cinemas', 'create');
    $controller->createCinemaScreen();
}

if ($action === 'report' || $action === 'reports') {
    requireAdmin();
    if ($requestMethod !== 'GET') jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $controller->requireRbacPermission('reports', 'view');
    $reportController->index();
}

if ($action === 'report-export' && $requestMethod === 'POST') {
    requireAdmin();
    $controller->requireRbacPermission('reports', 'export');
    $reportController->logExport();
}

if ($action === 'ems-payroll-payment-evidence' && $requestMethod === 'GET') {
    requireAdmin();
    $controller->requireRbacPermission('payroll', 'view');
    $monthKey = isset($_GET['month']) ? trim((string)$_GET['month']) : '';
    $payrollId = isset($_GET['payrollId']) ? (int)$_GET['payrollId'] : 0;
    if (!preg_match('/^\d{4}-\d{2}$/', $monthKey) || $payrollId < 1 || !ensureEmsPayrollPaymentColumns($db)) {
        jsonResponse(array('success'=>false, 'message'=>'Thông tin chứng từ chi lương không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $monthEsc = $db->real_escape_string($monthKey);
    $result = $db->query("SELECT payment_evidence_path, payment_evidence_sha256 FROM ems_monthly_payrolls WHERE id={$payrollId} AND month_key='{$monthEsc}' AND status='paid' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
    $row = $result ? $result->fetch_assoc() : null;
    $fileName = $row ? basename((string)$row['payment_evidence_path']) : '';
    if ($fileName === '' || !preg_match('/^payroll-[A-Za-z0-9-]+\.(pdf|jpg|png|webp)$/i', $fileName)) {
        jsonResponse(array('success'=>false, 'message'=>'Không tìm thấy biên lai chi lương.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $evidencePath = dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence'.DIRECTORY_SEPARATOR.$fileName;
    if (!is_file($evidencePath)) jsonResponse(array('success'=>false, 'message'=>'Tệp biên lai không còn trên máy chủ.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $actualHash = hash_file('sha256', $evidencePath);
    if (!$actualHash || empty($row['payment_evidence_sha256']) || !hash_equals((string)$row['payment_evidence_sha256'], $actualHash)) {
        jsonResponse(array('success'=>false, 'message'=>'Biên lai không vượt qua kiểm tra toàn vẹn. Liên hệ quản trị hệ thống.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $mimeByExtension = array('pdf'=>'application/pdf', 'jpg'=>'image/jpeg', 'png'=>'image/png', 'webp'=>'image/webp');
    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    header('Content-Type: '.$mimeByExtension[$extension]);
    header('Content-Length: '.filesize($evidencePath));
    header('Content-Disposition: inline; filename="'.$fileName.'"');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    readfile($evidencePath);
    exit;
}

if ($action === 'ems-payrolls' && $requestMethod === 'GET') {
    requireAdmin();
    $controller->requireRbacPermission('payroll', 'view');
    $db->query("CREATE TABLE IF NOT EXISTS ems_monthly_payrolls (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        month_key VARCHAR(7) NOT NULL,
        user_id VARCHAR(64) NOT NULL,
        staff_code VARCHAR(40) NOT NULL DEFAULT '',
        user_name VARCHAR(160) NOT NULL,
        department VARCHAR(120) NOT NULL DEFAULT '',
        total_shifts INT NOT NULL DEFAULT 0,
        total_hours DECIMAL(8,1) NOT NULL DEFAULT 0.0,
        hourly_rate DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        base_wage DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        premium_and_ot DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        allowances_and_bonuses DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        total_penalties DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        manual_bonus DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        manual_deduction DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        net_wage DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        status VARCHAR(24) NOT NULL DEFAULT 'draft',
        submitted_by VARCHAR(140) NULL,
        submitted_at DATETIME NULL,
        paid_by VARCHAR(140) NULL,
        paid_at DATETIME NULL,
        payment_note VARCHAR(255) NULL,
        payment_reference VARCHAR(120) NULL,
        payment_transfer_date DATE NULL,
        payment_evidence_path VARCHAR(180) NULL,
        payment_evidence_sha256 CHAR(64) NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_month_user (month_key, user_id),
        KEY idx_month_status (month_key, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!ensureEmsPayrollPaymentColumns($db)) {
        jsonResponse(array('success'=>false, 'message'=>'Không thể cập nhật cấu trúc lưu chứng từ chi lương trong Aurora DB.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $availableMonths = array();
    $mRes = $db->query("SELECT DISTINCT month_key FROM ems_monthly_payrolls ORDER BY month_key DESC LIMIT 12"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
    if ($mRes) {
        while ($mr = $mRes->fetch_assoc()) {
            if (!empty($mr['month_key'])) $availableMonths[] = $mr['month_key'];
        }
    }

    // Đảm bảo ems_users có các cột tài khoản ngân hàng bắt buộc (MB Bank)
    $usersById = array();
    $usersByCode = array();
    $tblUsersChk = $db->query("SHOW TABLES LIKE 'ems_users'");
    if ($tblUsersChk && $tblUsersChk->num_rows > 0) {
        $colBankName = $db->query("SHOW COLUMNS FROM ems_users LIKE 'bank_name'");
        if ($colBankName && $colBankName->num_rows === 0) {
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_name VARCHAR(80) NOT NULL DEFAULT 'MB Bank'");
        }
        $colBankNo = $db->query("SHOW COLUMNS FROM ems_users LIKE 'bank_account_no'");
        if ($colBankNo && $colBankNo->num_rows === 0) {
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_account_no VARCHAR(40) NOT NULL DEFAULT ''");
        }
        $colBankHolder = $db->query("SHOW COLUMNS FROM ems_users LIKE 'bank_account_name'");
        if ($colBankHolder && $colBankHolder->num_rows === 0) {
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_account_name VARCHAR(120) NOT NULL DEFAULT ''");
        }
        $uRes = $db->query("SELECT id, name, staff_code, phone, department, bank_name, bank_account_no, bank_account_name FROM ems_users"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        if ($uRes) {
            while ($ur = $uRes->fetch_assoc()) {
                $uidKey = (string)(int)$ur['id'];
                $usersById[$uidKey] = $ur;
                $sc = trim((string)($ur['staff_code'] ?? ''));
                if ($sc !== '') $usersByCode[$sc] = $ur;
                $ph = trim((string)($ur['phone'] ?? ''));
                if ($ph !== '') $usersByCode[$ph] = $ur;
            }
        }
    }

    $monthKey = isset($_GET['month']) ? trim($_GET['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $monthKey)) {
        $monthKey = date('Y-m');
    }
    $monthEsc = $db->real_escape_string($monthKey);
    // Dọn tự động các dòng lương rác từ tài khoản ảo offline cũ "Nhân Viên (SĐT)" chưa chi trả
    @$db->query("DELETE FROM ems_monthly_payrolls WHERE month_key = '{$monthEsc}' AND user_name LIKE 'Nhân Viên (%' AND status <> 'paid' AND net_wage <= 0"); // Xóa bản ghi (DELETE) khỏi bảng `ems_monthly_payrolls`
    $res = $db->query(
        "SELECT * FROM ems_monthly_payrolls
         WHERE month_key = '{$monthEsc}'
         ORDER BY department ASC, user_name ASC"
    );
    $items = array();
    $totalFund = 0;
    $totalHours = 0.0;
    $approvedPendingPay = 0;
    $paidTotal = 0;
    $approvedCount = 0;
    $paidCount = 0;
    $draftCount = 0;
    $missingBankCount = 0;

    // Gộp các dòng lương trùng của cùng 1 nhân viên (do id tạm trên trình duyệt + id thật trong CSDL)
    $uniqueRows = array();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rawUid = preg_replace('/^usr-/', '', trim((string)($row['user_id'] ?? '')));
            $scKey = trim((string)($row['staff_code'] ?? ''));
            $mu = null;
            if ($rawUid !== '' && isset($usersById[$rawUid])) {
                $mu = $usersById[$rawUid];
            } elseif ($scKey !== '' && isset($usersByCode[$scKey])) {
                $mu = $usersByCode[$scKey];
            }
            $dedupKey = $mu ? ('u' . (int)$mu['id']) : ($scKey !== '' ? ('s' . $scKey) : ('r' . $rawUid));
            $isCanonical = $mu && $rawUid === (string)(int)$mu['id'];
            $row['__mu'] = $mu;
            $row['__canon'] = $isCanonical;
            if (!isset($uniqueRows[$dedupKey])) {
                $uniqueRows[$dedupKey] = $row;
                continue;
            }
            $cur = $uniqueRows[$dedupKey];
            $rank = function ($r) {
                $s = ($r['status'] === 'paid') ? 4 : 0;
                $s += !empty($r['__canon']) ? 2 : 0;
                $s += ((float)$r['net_wage'] > 0) ? 1 : 0;
                return $s;
            };
            if ($rank($row) > $rank($cur) || ($rank($row) === $rank($cur) && (float)$row['net_wage'] > (float)$cur['net_wage'])) {
                $uniqueRows[$dedupKey] = $row;
            }
        }
    }

    foreach ($uniqueRows as $row) {
        {
            $matchedUser = $row['__mu'];
            $bankName = $matchedUser && trim((string)($matchedUser['bank_name'] ?? '')) !== ''
                ? trim((string)$matchedUser['bank_name'])
                : 'MB Bank';
            $bankNo = $matchedUser ? trim((string)($matchedUser['bank_account_no'] ?? '')) : '';
            $bankHolder = $matchedUser ? trim((string)($matchedUser['bank_account_name'] ?? '')) : '';

            $net = (int)round((float)$row['net_wage']);
            $hrs = (float)$row['total_hours'];
            $st = $row['status'] ?: 'draft';
            if ($bankNo === '') {
                $missingBankCount++;
            }
            $totalFund += $net;
            $totalHours += $hrs;
            if ($st === 'paid') {
                $paidTotal += $net;
                $paidCount++;
            } elseif ($st === 'approved') {
                $approvedPendingPay += $net;
                $approvedCount++;
            } else {
                $draftCount++;
            }
            $items[] = array(
                'id' => (int)$row['id'],
                'monthKey' => $row['month_key'],
                'employeeId' => (string)$row['user_id'],
                'staffCode' => (string)$row['staff_code'],
                'employeeName' => ($matchedUser && trim((string)($matchedUser['name'] ?? '')) !== '') ? (string)$matchedUser['name'] : (string)$row['user_name'],
                'department' => (string)$row['department'],
                'bankName' => $bankName,
                'bankAccountNo' => $bankNo,
                'bankAccountName' => $bankHolder,
                'hourlyRate' => (int)round((float)$row['hourly_rate']),
                'totalShifts' => (int)$row['total_shifts'],
                'totalHours' => round($hrs, 2),
                'nightHours' => 0,
                'grossWage' => (int)round((float)$row['base_wage']),
                'nightAllowance' => (int)round((float)$row['premium_and_ot']),
                'perfectBonus' => (int)round((float)$row['allowances_and_bonuses']),
                'manualBonus' => (int)round((float)$row['manual_bonus']),
                'latePenalty' => (int)round((float)$row['total_penalties']),
                'manualDeduction' => (int)round((float)$row['manual_deduction']),
                'netPay' => $net,
                'status' => $st,
                'submittedBy' => $row['submitted_by'],
                'submittedAt' => $row['submitted_at'],
                'paidBy' => $row['paid_by'],
                'paidAt' => $row['paid_at'],
                'paymentNote' => $row['payment_note'],
                'paymentReference' => $row['payment_reference'],
                'paymentTransferDate' => $row['payment_transfer_date'],
                'paymentEvidenceAvailable' => !empty($row['payment_evidence_path']),
            );
        }
    }

    jsonResponse(array(
        'success' => true,
        'month' => $monthKey,
        'availableMonths' => $availableMonths,
        'summary' => array(
            'totalEmployees' => count($items),
            'totalFund' => $totalFund,
            'totalHours' => round($totalHours, 2),
            'approvedPendingPay' => $approvedPendingPay,
            'paidTotal' => $paidTotal,
            'draftCount' => $draftCount,
            'approvedCount' => $approvedCount,
            'paidCount' => $paidCount,
            'missingBankCount' => $missingBankCount,
        ),
        'items' => $items,
    ));
}

if ($action === 'ems-payroll-pay' && $requestMethod === 'POST') {
    requireAdmin();
    $controller->requireRbacPermission('payroll', 'approve');
    $body = requestJson();
    $monthKey = isset($body['month']) ? trim((string)$body['month']) : '';
    $employeeId = isset($body['employeeId']) ? trim((string)$body['employeeId']) : '';
    $payrollId = isset($body['payrollId']) ? (int)$body['payrollId'] : 0;
    $payAllApproved = !empty($body['payAllApproved']);
    $paymentNote = isset($body['paymentNote']) ? trim((string)$body['paymentNote']) : '';
    $paymentReference = isset($body['paymentReference']) ? trim((string)$body['paymentReference']) : '';
    $transferDate = isset($body['transferDate']) ? trim((string)$body['transferDate']) : '';
    $expectedAmount = isset($body['expectedAmount']) ? (int)$body['expectedAmount'] : 0;
    $expectedBankAccountNo = isset($body['bankAccountNo']) ? trim((string)$body['bankAccountNo']) : '';
    $batchManifestRaw = isset($body['batchManifest']) ? $body['batchManifest'] : array();
    $batchManifest = is_array($batchManifestRaw) ? $batchManifestRaw : json_decode((string)$batchManifestRaw, true);

    if (!preg_match('/^\d{4}-\d{2}$/', $monthKey)) {
        jsonResponse(array('success' => false, 'message' => 'Kỳ lương (YYYY-MM) không hợp lệ.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if (!ensureEmsPayrollPaymentColumns($db)) {
        jsonResponse(array('success'=>false, 'message'=>'Không thể cập nhật cấu trúc lưu chứng từ chi lương trong Aurora DB.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if (strlen($paymentReference) < 4 || strlen($paymentReference) > 120 || preg_match('/[\x00-\x1F\x7F]/', $paymentReference)) {
        jsonResponse(array('success'=>false, 'message'=>'Nhập mã giao dịch ngân hàng hợp lệ (4–120 ký tự).'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $parsedTransferDate = DateTime::createFromFormat('!Y-m-d', $transferDate);
    if (!$parsedTransferDate || $parsedTransferDate->format('Y-m-d') !== $transferDate || $transferDate > date('Y-m-d')) {
        jsonResponse(array('success'=>false, 'message'=>'Ngày chuyển khoản không hợp lệ hoặc nằm trong tương lai.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if (empty($_FILES['paymentEvidence'])) {
        jsonResponse(array('success'=>false, 'message'=>'Bắt buộc đính kèm biên lai ngân hàng trước khi ghi nhận đã chi.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $paidBy = !empty($user['full_name']) ? $user['full_name'] : $user['username'];
    $monthEsc = $db->real_escape_string($monthKey);
    $paidByEsc = $db->real_escape_string($paidBy);
    $noteEsc = $db->real_escape_string($paymentNote);
    $referenceEsc = $db->real_escape_string($paymentReference);
    $transferDateEsc = $db->real_escape_string($transferDate);
    $usedReference = $db->query("SELECT id FROM ems_monthly_payrolls WHERE payment_reference='{$referenceEsc}' AND status='paid' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
    if ($usedReference && $usedReference->num_rows > 0) {
        jsonResponse(array('success'=>false, 'message'=>'Mã giao dịch này đã được dùng để đối soát một kỳ lương khác.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // Đảm bảo ems_users có cột bank_account_no & lập map tra cứu an toàn (tránh lỗi collation khi JOIN)
    $usersById = array();
    $usersByCode = array();
    $tblUsersChk = $db->query("SHOW TABLES LIKE 'ems_users'");
    if ($tblUsersChk && $tblUsersChk->num_rows > 0) {
        $colBankNo = $db->query("SHOW COLUMNS FROM ems_users LIKE 'bank_account_no'");
        if ($colBankNo && $colBankNo->num_rows === 0) {
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_name VARCHAR(80) NOT NULL DEFAULT 'MB Bank'");
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_account_no VARCHAR(40) NOT NULL DEFAULT ''");
            @$db->query("ALTER TABLE ems_users ADD COLUMN bank_account_name VARCHAR(120) NOT NULL DEFAULT ''");
        }
        $uRes = $db->query("SELECT id, staff_code, phone, bank_account_no FROM ems_users"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        if ($uRes) {
            while ($ur = $uRes->fetch_assoc()) {
                $usersById[(string)(int)$ur['id']] = $ur;
                $sc = trim((string)($ur['staff_code'] ?? ''));
                if ($sc !== '') $usersByCode[$sc] = $ur;
                $ph = trim((string)($ur['phone'] ?? ''));
                if ($ph !== '') $usersByCode[$ph] = $ur;
            }
        }
    }

    if ($payAllApproved) {
        if (!is_array($batchManifest) || count($batchManifest) < 1) {
            jsonResponse(array('success'=>false, 'message'=>'Không tìm thấy danh sách lương đã xuất. Hãy tải lại file chi lương theo lô.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $pRes = $db->query("SELECT id, user_id, staff_code, status, net_wage FROM ems_monthly_payrolls WHERE month_key = '{$monthEsc}'"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
        if (!$pRes) jsonResponse(array('success'=>false, 'message'=>'Không thể tải danh sách lương cần đối soát.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $uniqueRows = array();
        while ($pr = $pRes->fetch_assoc()) {
            $rawUid = preg_replace('/^usr-/', '', trim((string)($pr['user_id'] ?? '')));
            $scKey = trim((string)($pr['staff_code'] ?? ''));
            $mu = ($rawUid !== '' && isset($usersById[$rawUid]))
                ? $usersById[$rawUid]
                : (($scKey !== '' && isset($usersByCode[$scKey])) ? $usersByCode[$scKey] : null);
            $dedupKey = $mu ? ('u'.(int)$mu['id']) : ($scKey !== '' ? ('s'.$scKey) : ('r'.$rawUid));
            $isCanonical = $mu && $rawUid === (string)(int)$mu['id'];
            $rank = (($pr['status'] === 'paid') ? 4 : 0) + ($isCanonical ? 2 : 0) + (((float)$pr['net_wage'] > 0) ? 1 : 0);
            $pr['__rank'] = $rank;
            if (!isset($uniqueRows[$dedupKey]) || $rank > $uniqueRows[$dedupKey]['__rank'] || ($rank === $uniqueRows[$dedupKey]['__rank'] && (float)$pr['net_wage'] > (float)$uniqueRows[$dedupKey]['net_wage'])) {
                $uniqueRows[$dedupKey] = $pr;
            }
        }

        $eligibleIds = array();
        $eligibleRows = array();
        $missingCount = 0;
        $zeroPayCount = 0;
        foreach ($uniqueRows as $pr) {
            if ($pr['status'] !== 'approved') continue;
            if ((float)$pr['net_wage'] <= 0) { $zeroPayCount++; continue; }
            $rawUid = preg_replace('/^usr-/', '', trim((string)($pr['user_id'] ?? '')));
            $scKey = trim((string)($pr['staff_code'] ?? ''));
            $mu = ($rawUid !== '' && isset($usersById[$rawUid]))
                ? $usersById[$rawUid]
                : (($scKey !== '' && isset($usersByCode[$scKey])) ? $usersByCode[$scKey] : null);
            $bankNo = $mu ? trim((string)($mu['bank_account_no'] ?? '')) : '';
            if ($bankNo !== '') {
                $payrollIdKey = (int)$pr['id'];
                $eligibleIds[] = $payrollIdKey;
                $eligibleRows[$payrollIdKey] = array(
                    'employeeId'=>(string)$pr['user_id'],
                    'bankAccountNo'=>$bankNo,
                    'amount'=>(int)round((float)$pr['net_wage']),
                );
            }
            else $missingCount++;
        }
        $manifestById = array();
        foreach ($batchManifest as $manifestRow) {
            if (!is_array($manifestRow)) jsonResponse(array('success'=>false, 'message'=>'Danh sách file chi lương không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $manifestId = isset($manifestRow['payrollId']) ? (int)$manifestRow['payrollId'] : 0;
            $manifestEmployeeId = isset($manifestRow['employeeId']) ? trim((string)$manifestRow['employeeId']) : '';
            $manifestBankNo = isset($manifestRow['bankAccountNo']) ? trim((string)$manifestRow['bankAccountNo']) : '';
            $manifestAmount = isset($manifestRow['amount']) ? (int)$manifestRow['amount'] : 0;
            if ($manifestId < 1 || $manifestEmployeeId === '' || $manifestBankNo === '' || $manifestAmount < 1 || isset($manifestById[$manifestId])) {
                jsonResponse(array('success'=>false, 'message'=>'Danh sách file chi lương không hợp lệ.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
            $manifestById[$manifestId] = array('employeeId'=>$manifestEmployeeId,'bankAccountNo'=>$manifestBankNo,'amount'=>$manifestAmount);
        }
        if (count($manifestById) !== count($eligibleRows)) {
            jsonResponse(array('success'=>false, 'message'=>'Danh sách lương đủ điều kiện đã thay đổi sau khi xuất file. Tải lại file trước khi xác nhận.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        foreach ($eligibleRows as $id => $actualRow) {
            if (!isset($manifestById[$id]) || $manifestById[$id]['employeeId'] !== $actualRow['employeeId'] || $manifestById[$id]['bankAccountNo'] !== $actualRow['bankAccountNo'] || $manifestById[$id]['amount'] !== $actualRow['amount']) {
                jsonResponse(array('success'=>false, 'message'=>'Số tiền hoặc tài khoản nhận đã thay đổi sau khi xuất file. Tải lại file và chuyển khoản theo dữ liệu mới.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            }
        }
        if (count($eligibleIds) === 0) {
            jsonResponse(array('success'=>false, 'updated'=>0, 'skippedMissingBank'=>$missingCount, 'message'=>'Không có phiếu lương đã chốt, có STK hợp lệ và thực lãnh lớn hơn 0 để xác nhận.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $evidence = storeEmsPayrollPaymentEvidence($_FILES['paymentEvidence']);
        if (empty($evidence['success'])) jsonResponse(array('success'=>false, 'message'=>$evidence['message']), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $evidencePathEsc = $db->real_escape_string($evidence['path']);
        $evidenceHashEsc = $db->real_escape_string($evidence['sha256']);
        $idList = implode(',', $eligibleIds);
        if (!$db->query('START TRANSACTION')) { // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            @unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence'.DIRECTORY_SEPARATOR.$evidence['path']);
            jsonResponse(array('success'=>false, 'message'=>'Không thể mở giao dịch cập nhật chi lương.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $sql = "UPDATE ems_monthly_payrolls
                SET status='paid', paid_by='{$paidByEsc}', paid_at=NOW(),
                    payment_note=IF('{$noteEsc}'<>'','{$noteEsc}',payment_note),
                    payment_reference='{$referenceEsc}', payment_transfer_date='{$transferDateEsc}',
                    payment_evidence_path='{$evidencePathEsc}', payment_evidence_sha256='{$evidenceHashEsc}'
                WHERE id IN ({$idList}) AND status='approved' AND net_wage>0";
        if (!$db->query($sql) || (int)$db->affected_rows !== count($eligibleIds)) {
            $db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
            @unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence'.DIRECTORY_SEPARATOR.$evidence['path']);
            jsonResponse(array('success'=>false, 'message'=>'Danh sách lương đã thay đổi. Tải lại bảng lương trước khi xác nhận lô.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $updatedCount = (int)$db->affected_rows;
        if (!$db->query('COMMIT')) { // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            $db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
            @unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence'.DIRECTORY_SEPARATOR.$evidence['path']);
            jsonResponse(array('success'=>false, 'message'=>'Không thể hoàn tất giao dịch chi lương.'), 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $details = "Kỳ {$monthKey}: xác nhận chuyển lô {$updatedCount} nhân sự, mã giao dịch {$paymentReference}, ngày {$transferDate}.";
        writeTmsAuditLog($db, 'PAYROLL_PAYMENT_BATCH_CONFIRMED', $details, array('module'=>'ems_payroll','entity_type'=>'monthly_payroll_batch','entity_id'=>$monthKey,'severity'=>'success','metadata'=>array('count'=>$updatedCount,'reference'=>$paymentReference,'transfer_date'=>$transferDate,'evidence_sha256'=>$evidence['sha256'])));
        $msg = "Đã đối soát và ghi nhận {$updatedCount} phiếu lương từ lô chuyển khoản {$paymentReference}.";
        if ($missingCount > 0) $msg .= " Bỏ qua {$missingCount} nhân sự chưa có STK MB Bank.";
        if ($zeroPayCount > 0) $msg .= " Bỏ qua {$zeroPayCount} phiếu có thực lãnh bằng 0.";
        jsonResponse(array('success'=>true,'updated'=>$updatedCount,'skippedMissingBank'=>$missingCount,'skippedZeroPay'=>$zeroPayCount,'paidBy'=>$paidBy,'message'=>$msg)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    if ($employeeId === '' || $payrollId < 1) {
        jsonResponse(array('success'=>false, 'message'=>'Thiếu mã phiếu lương cần đối soát.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ($expectedAmount < 1 || $expectedBankAccountNo === '') {
        jsonResponse(array('success'=>false, 'message'=>'Thiếu số tiền hoặc tài khoản nhận đã dùng khi tạo lệnh chuyển.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $empEsc = $db->real_escape_string($employeeId);
    $payroll = $db->query("SELECT id, user_name, user_id, staff_code, status, net_wage FROM ems_monthly_payrolls WHERE id={$payrollId} AND month_key='{$monthEsc}' AND user_id='{$empEsc}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
    if (!$payroll || !($payrollRow = $payroll->fetch_assoc())) {
        jsonResponse(array('success'=>false, 'message'=>'Không tìm thấy phiếu lương để xác nhận.'), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ($payrollRow['status'] !== 'approved') {
        jsonResponse(array('success'=>false, 'message'=>'Chỉ phiếu lương đã được EMS chốt mới được đối soát chi trả.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ((float)$payrollRow['net_wage'] <= 0) {
        jsonResponse(array('success'=>false, 'message'=>'Phiếu lương không có khoản thực lãnh cần chuyển.'), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $rawUid = preg_replace('/^usr-/', '', trim((string)$payrollRow['user_id']));
    $scKey = trim((string)$payrollRow['staff_code']);
    $matchedUser = ($rawUid !== '' && isset($usersById[$rawUid]))
        ? $usersById[$rawUid]
        : (($scKey !== '' && isset($usersByCode[$scKey])) ? $usersByCode[$scKey] : null);
    $currentBankAccountNo = $matchedUser ? trim((string)($matchedUser['bank_account_no'] ?? '')) : '';
    if ($currentBankAccountNo === '') {
        $empName = trim((string)$payrollRow['user_name']) ?: $employeeId;
        jsonResponse(array('success'=>false, 'message'=>"Nhân sự {$empName} chưa cập nhật số tài khoản MB Bank trong hồ sơ EMS."), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    if ((int)round((float)$payrollRow['net_wage']) !== $expectedAmount || $currentBankAccountNo !== $expectedBankAccountNo) {
        jsonResponse(array('success'=>false, 'message'=>'Số tiền hoặc tài khoản nhận đã thay đổi sau khi mở lệnh chuyển. Tải lại bảng lương và tạo lệnh mới.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $evidence = storeEmsPayrollPaymentEvidence($_FILES['paymentEvidence']);
    if (empty($evidence['success'])) jsonResponse(array('success'=>false, 'message'=>$evidence['message']), 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $evidencePathEsc = $db->real_escape_string($evidence['path']);
    $evidenceHashEsc = $db->real_escape_string($evidence['sha256']);
    $sql = "UPDATE ems_monthly_payrolls
            SET status='paid', paid_by='{$paidByEsc}', paid_at=NOW(),
                payment_note=IF('{$noteEsc}'<>'','{$noteEsc}',payment_note),
                payment_reference='{$referenceEsc}', payment_transfer_date='{$transferDateEsc}',
                payment_evidence_path='{$evidencePathEsc}', payment_evidence_sha256='{$evidenceHashEsc}'
            WHERE id={$payrollId} AND month_key='{$monthEsc}' AND user_id='{$empEsc}' AND status='approved' AND net_wage>0";
    if (!$db->query($sql) || (int)$db->affected_rows !== 1) {
        @unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'payroll-payment-evidence'.DIRECTORY_SEPARATOR.$evidence['path']);
        jsonResponse(array('success'=>false, 'message'=>'Phiếu lương vừa thay đổi. Tải lại bảng lương trước khi xác nhận.'), 409); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $details = "Kỳ {$monthKey}, phiếu {$payrollId}, nhân sự {$employeeId}, mã giao dịch {$paymentReference}, ngày {$transferDate}.";
    writeTmsAuditLog($db, 'PAYROLL_PAYMENT_CONFIRMED', $details, array('module'=>'ems_payroll','entity_type'=>'monthly_payroll','entity_id'=>(string)$payrollId,'severity'=>'success','metadata'=>array('reference'=>$paymentReference,'transfer_date'=>$transferDate,'evidence_sha256'=>$evidence['sha256'])));
    jsonResponse(array('success'=>true,'updated'=>1,'paidBy'=>$paidBy,'message'=>'Đã đối soát biên lai và ghi nhận chi trả lương về phiếu lương EMS.')); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'pos-devices') {
    requireAdmin();
    $controller->requireRbacPermission('pos_devices', $requestMethod === 'GET' ? 'view' : (!empty($_GET['id']) ? 'update' : 'create'));
    $posDeviceController->index();
}

if ($action === 'pos-device-heartbeat' && $requestMethod === 'POST') {
    $posDeviceController->heartbeat();
}

if ($action === 'audit-log-workspace') {
    requireAdmin();
    $controller->requireRbacPermission('audit_logs', 'view');
    if ($requestMethod === 'GET') $auditLogController->index();
    jsonResponse(array('success'=>false,'message'=>'Audit Log là nhật ký bất biến và chỉ hỗ trợ tra cứu.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'movies-import' && $requestMethod === 'POST') {
    $user = requireAdmin();
    $controller->requireRbacPermission('movies', 'create');
    if (AdminController::normalizeRole($user['role']) !== 'super_admin') jsonResponse(array('success' => false, 'message' => 'Chỉ Quản lý tổng được nhập danh sách phim.'), 403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $input = requestJson(); $rows = isset($input['movies']) && is_array($input['movies']) ? $input['movies'] : array();
    if (!$rows || count($rows) > 150) jsonResponse(array('success' => false, 'message' => 'File phải có từ 1 đến 150 dòng phim.'), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    $mode = isset($input['mode']) ? $input['mode'] : 'validate'; $errors = array(); $titles = array(); $validRows = array();
    $requiredFields = array('title'=>'Tên phim','original_title'=>'Tên phim gốc','genre'=>'Thể loại','duration_minutes'=>'Thời lượng','age_rating'=>'Độ tuổi','director'=>'Đạo diễn','cast'=>'Diễn viên','writer'=>'Biên kịch','producer'=>'Nhà sản xuất','production_country'=>'Quốc gia sản xuất','production_year'=>'Năm sản xuất','description'=>'Tóm tắt phim','plot_details'=>'Nội dung chi tiết','original_language'=>'Ngôn ngữ gốc','localization_versions'=>'Phiên bản phát hành','format'=>'Định dạng','release_date'=>'Ngày khởi chiếu','expected_end_date'=>'Ngày kết thúc dự kiến','distributor'=>'Nhà phát hành','poster_url'=>'Poster URL','banner_url'=>'Banner URL','trailer_url'=>'Trailer URL','status'=>'Trạng thái');
    foreach ($rows as $index => $row) {
        $line = $index + 2; $errorCount = count($errors); $title = trim(isset($row['title']) ? $row['title'] : ''); $duration = isset($row['duration_minutes']) ? (int)$row['duration_minutes'] : 0;
        foreach ($requiredFields as $field => $label) { $value = isset($row[$field]) ? trim((string)$row[$field]) : ''; if ($value === '' || ($field === 'production_year' && (int)$value <= 0)) $errors[] = array('row'=>$line,'field'=>$field,'message'=>'Thiếu dữ liệu: '.$label.'.'); }
        if ($duration < 1 || $duration > 600) $errors[] = array('row'=>$line,'field'=>'duration_minutes','message'=>'Thời lượng phải từ 1 đến 600 phút.');
        $year = isset($row['production_year']) ? (int)$row['production_year'] : 0; if ($year && ($year < 1888 || $year > 2100)) $errors[] = array('row'=>$line,'field'=>'production_year','message'=>'Năm sản xuất phải trong khoảng 1888–2100.');
        $normalizedTitle = strtolower($title); if ($title !== '' && isset($titles[$normalizedTitle])) $errors[] = array('row'=>$line,'field'=>'title','message'=>'Trùng tên phim với dòng '.$titles[$normalizedTitle].'.'); $titles[$normalizedTitle] = $line;
        if ($title !== '') { $exists = $db->prepare('SELECT id FROM movies WHERE title=? LIMIT 1'); $exists->bind_param('s', $title); $exists->execute(); $exists->store_result(); if ($exists->num_rows) $errors[] = array('row'=>$line,'field'=>'title','message'=>'Phim này đã có trong kho hệ thống.'); $exists->close(); }
        $release = trim(isset($row['release_date']) ? $row['release_date'] : ''); $end = trim(isset($row['expected_end_date']) ? $row['expected_end_date'] : '');
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $release)) $errors[] = array('row'=>$line,'field'=>'release_date','message'=>'Ngày khởi chiếu phải có dạng YYYY-MM-DD.');
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $end)) $errors[] = array('row'=>$line,'field'=>'expected_end_date','message'=>'Ngày kết thúc phải có dạng YYYY-MM-DD.');
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $release) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $end) && $end < $release) $errors[] = array('row'=>$line,'field'=>'expected_end_date','message'=>'Ngày kết thúc không được trước ngày khởi chiếu.');
        $status = strtoupper(trim(isset($row['status']) ? $row['status'] : '')); if (!in_array($status, array('COMING_SOON','NOW_SHOWING','SPECIAL_SHOWING','ENDED'))) $errors[] = array('row'=>$line,'field'=>'status','message'=>'Trạng thái phải là COMING_SOON, NOW_SHOWING, SPECIAL_SHOWING hoặc ENDED.');
        if ($errorCount === count($errors)) $validRows[] = $row;
    }
    if ($mode !== 'import' || count($errors)) jsonResponse(array('success' => true, 'message' => count($errors) ? 'File có lỗi cần chỉnh sửa.' : 'File hợp lệ, sẵn sàng tạo phim.', 'data' => array('valid' => !count($errors), 'total' => count($rows), 'valid_count' => count($validRows), 'errors' => $errors))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    // Revalidation above and this transaction make the import all-or-nothing:
    // a concurrent duplicate or database error can never leave a partial list.
    if (!$db->query('START TRANSACTION')) jsonResponse(array('success' => false, 'message' => 'Không thể bắt đầu phiên nhập dữ liệu.'), 500); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
    $added = 0;
    $stmt = $db->prepare("INSERT INTO movies (movie_code,title,original_title,genre,duration_minutes,age_rating,director,cast,writer,producer,production_country,production_year,description,plot_details,original_language,localization_versions,format,release_date,expected_end_date,distributor,poster_url,banner_url,trailer_url,status,is_hot,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NOW(),NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `movies`
    if (!$stmt) { $db->query('ROLLBACK'); jsonResponse(array('success' => false, 'message' => 'Không thể chuẩn bị nhập phim: '.$db->error), 500); }
    try {
        foreach ($validRows as $row) {
            $movieCode=generateImportedMovieCode($db); $title=trim($row['title']); $originalTitle=trim($row['original_title']); $genre=trim($row['genre']); $duration=(int)$row['duration_minutes']; $age=trim($row['age_rating']); $director=trim($row['director']); $cast=trim($row['cast']); $writer=trim($row['writer']); $producer=trim($row['producer']); $country=trim($row['production_country']); $year=(int)$row['production_year']; $description=trim($row['description']); $plot=trim($row['plot_details']); $language=trim($row['original_language']); $localization=trim($row['localization_versions']); $format=trim($row['format']); $release=trim($row['release_date']); $end=trim($row['expected_end_date']); $distributor=trim($row['distributor']); $poster=trim($row['poster_url']); $banner=trim($row['banner_url']); $trailer=trim($row['trailer_url']); $status=strtolower(trim($row['status']));
            $stmt->bind_param('ssssissssssissssssssssss', $movieCode,$title,$originalTitle,$genre,$duration,$age,$director,$cast,$writer,$producer,$country,$year,$description,$plot,$language,$localization,$format,$release,$end,$distributor,$poster,$banner,$trailer,$status);
            if (!$stmt->execute()) throw new Exception($stmt->errno === 1062 ? 'Mã phim hoặc tên phim đã tồn tại. Hãy kiểm tra lại tệp.' : $stmt->error);
            $added++;
        }
        $stmt->close();
        if (!$db->query('COMMIT')) throw new Exception('Không thể hoàn tất việc ghi dữ liệu vào aurora_db.'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
    } catch (Exception $e) {
        if ($stmt) $stmt->close();
        $db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
        jsonResponse(array('success' => false, 'message' => 'Chưa có phim nào được tạo: '.$e->getMessage()), 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    jsonResponse(array('success' => true, 'message' => 'Đã tạo thành công '.$added.' phim vào kho hệ thống.', 'data' => array('added' => $added))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($action === 'movie-management') {
    requireAdmin();
    $controller->requireRbacPermission('movies', $requestMethod === 'GET' ? 'view' : 'update');
    $controller->movieManagement();
}

if ($action === 'movies-sync' && $requestMethod === 'POST') {
    $user = requireAdmin();
    $controller->requireRbacPermission('movies', 'view');
    $controller->syncMovieCatalog($user);
}

if ($action === 'movies-toggle-lock' && $requestMethod === 'POST') {
    requireAdmin();
    $controller->requireRbacPermission('movies', 'update');
    $controller->toggleMovieLock();
}

$resources = array('movies', 'screens', 'schedules', 'staff', 'ticket-types', 'products', 'vouchers', 'customers', 'theaters', 'promotions', 'transactions', 'refunds', 'movie-allocations');
if (in_array($action, $resources, true)) {
    $rbacResourceKeys = array(
        'movies'=>'movies', 'screens'=>'screens', 'schedules'=>'schedules', 'staff'=>'staff',
        'ticket-types'=>'ticket_types', 'products'=>'products', 'vouchers'=>'vouchers',
        'promotions'=>'vouchers', 'customers'=>'customers', 'transactions'=>'transactions_refunds',
        'refunds'=>'transactions_refunds', 'theaters'=>'screens',
        'movie-allocations'=>'movies'
    );
    if (isset($rbacResourceKeys[$action])) {
        requireAdmin();
        $permissionAction = $requestMethod === 'GET' ? 'view' : ($requestMethod === 'DELETE' ? 'delete' : (!empty($_GET['id']) ? 'update' : 'create'));
        $controller->requireRbacPermission($rbacResourceKeys[$action], $permissionAction);
    }
    if ($requestMethod === 'GET') {
        $controller->listResource($action);
    }
    if ($requestMethod === 'POST' || $requestMethod === 'PUT') {
        $controller->save($action);
    }
    if ($requestMethod === 'DELETE') {
        $controller->delete($action);
    }
    jsonResponse(array('success' => false, 'message' => 'Phương thức không được hỗ trợ.'), 405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

jsonResponse(array('success' => false, 'message' => "Route '{$action}' không tồn tại."), 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
