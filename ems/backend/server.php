<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/backend/server.php
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: promotions, users, ems_users, ems_courses, ems_quizzes, ems_certificates, ems_attendances, payrolls
 * - Dịch vụ / Thư viện tích hợp: Google Gemini AI (RAG), VietQR – SePay
 */
/**
 * ==============================================================================
 * AURORA CINEMAS EMS - RESTful API Server Engine (PHP & MySQL Database Backend)
 * Khóa luận tốt nghiệp: Quản lý rạp chiếu phim AURORA CINEMAS tích hợp AI
 * Tương thích trực tiếp với XAMPP / MariaDB / CSDL aurora_db (bảng ems_*)
 * ==============================================================================
 */

// 1. CORS Headers
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Auth-Token');
header('Content-Type: application/json; charset=UTF-8');
date_default_timezone_set('Asia/Ho_Chi_Minh');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 2. Load .env config
$envPath = __DIR__ . '/.env';
$env = [];
if (file_exists($envPath)) {
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (strpos($line, '=') !== false) {
            [$key, $val] = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            $val = trim($val, "\"'");
            $env[$key] = $val;
        }
    }
}

$hostingCfgFile = dirname(__DIR__, 2) . '/hosting-config.php';
$hostingCfg = is_file($hostingCfgFile) ? (require $hostingCfgFile) : [];
$hostingDb = (is_array($hostingCfg) && isset($hostingCfg['db']) && is_array($hostingCfg['db'])) ? $hostingCfg['db'] : [];

$dbHost = (string)($hostingDb['host'] ?? ($env['DB_HOST'] ?? '127.0.0.1'));
// =========================================================================
// [BẢO VỆ] ĐỌC CẤU HÌNH CSDL & API KEY TỪ TỆP .env (KHÔNG LỘ RA FRONTEND)
// - Kết nối chung cơ sở dữ liệu MySQL 'aurora_db' với Customer, TMS và POS
// - Đọc GEMINI_API_KEY & GEMINI_MODEL phục vụ Trợ lý Aurora AI (RAG), AI soạn đề, AI nhận xét KPI
// =========================================================================
$dbPort = (string)($hostingDb['port'] ?? ($env['DB_PORT'] ?? '3306'));
$dbName = (string)($hostingDb['database'] ?? ($env['DB_DATABASE'] ?? 'aurora_db'));
$dbUser = (string)($hostingDb['username'] ?? ($env['DB_USERNAME'] ?? 'root'));
$dbPass = (string)(array_key_exists('password', $hostingDb) ? $hostingDb['password'] : ($env['DB_PASSWORD'] ?? ''));
$openAiKey = $env['OPENAI_API_KEY'] ?? '';
$geminiApiKey = $env['GEMINI_API_KEY'] ?? '';
$geminiModel = $env['GEMINI_MODEL'] ?? 'gemini-flash-latest';
$defaultAiKey = $geminiApiKey !== '' ? $geminiApiKey : $openAiKey;

// 3. Connect MySQL via PDO
try {
    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
    ]);
    // Dọn dẹp tài khoản rác tạo ngẫu nhiên trong quá trình thử nghiệm
    $pdo->exec("DELETE FROM ems_users WHERE staff_code LIKE 'khach%' OR email LIKE 'khach%' OR name = 'Nhân viên Rạp Phim'"); // Xóa bản ghi (DELETE) khỏi bảng `ems_users`
    // Việt hóa chức danh tiếng Anh còn sót trong tài khoản mẫu đã lưu trên máy chủ.
    $pdo->exec("UPDATE ems_users SET name = REPLACE(name, ' (Training Manager)', ' (Quản lý Đào tạo)') WHERE name LIKE '%Training Manager%'"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    // Đồng bộ mật khẩu mặc định 8888 cho các hash khởi tạo mẫu đã biết.
    // Hash p2gw... bị đóng gói nhầm cho tài khoản mẫu của nhân viên #6,
    // nên tài khoản chưa từng đổi mật khẩu vẫn không đăng nhập được bằng 8888.
    $defaultHash = password_hash('8888', PASSWORD_BCRYPT); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
    $pdo->exec("UPDATE ems_users SET password = '{$defaultHash}' WHERE password = '' OR password IS NULL OR password LIKE '%4Auid%' OR password = '\$2y\$10\$p2gwXLLcx308JRBAwNr7VemdWPpBJyYe56VQi6m2.CuPgvtCUtCH6'"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    // Tất cả mã nhân viên đều là số điện thoại (SĐT)
    try {
        $pdo->exec("UPDATE ems_users SET staff_code = phone WHERE phone IS NOT NULL AND phone != '' AND staff_code != phone"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    } catch (Exception $e) {}
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Không thể kết nối CSDL MySQL: ' . $e->getMessage(),
        'hint' => 'Hãy đảm bảo MySQL trong XAMPP đang ở trạng thái Start và database aurora_db đã được import.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 4. Request Parse
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$rawInput = file_get_contents('php://input');
$body = json_decode($rawInput, true) ?: [];

// Strip subfolder base path (for Apache .htaccess hosting, e.g. /ems/backend) and API prefix
$cleanUri = rtrim($uri, '/');
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$scriptDir = rtrim($scriptDir, '/');
if ($scriptDir !== '' && $scriptDir !== '/' && strpos($cleanUri, $scriptDir) === 0) {
    $cleanUri = substr($cleanUri, strlen($scriptDir));
    if ($cleanUri === false) $cleanUri = '';
}
if (strpos($cleanUri, '/api/v1') === 0) {
    $route = substr($cleanUri, 7); // strip '/api/v1'
} elseif (strpos($cleanUri, '/api') === 0) {
    $route = substr($cleanUri, 4); // strip '/api'
} else {
    $route = $cleanUri;
}
if ($route === '') $route = '/';

function jsonResponse($data, $code = 200) { // Hàm Backend xử lý nghiệp vụ: jsonResponse()
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    exit;
}

function verifyUserPassword($inputPass, $hashedPass) { // Hàm Backend xử lý nghiệp vụ: verifyUserPassword()
    if ($inputPass === '' || $inputPass === null) return false;
    if (empty($hashedPass) && $inputPass === '8888') return true;
    if (password_verify($inputPass, (string)$hashedPass)) return true; // Đối chiếu mật khẩu người dùng nhập với chuỗi băm Bcrypt lưu trong CSDL
    if ((string)$inputPass === (string)$hashedPass) return true;
    return false;
}

// ==============================================================================
// 5. API ROUTES
// ==============================================================================

// Health Check / System Status
if ($route === '/health' || $route === '/') {
    $stmt = $pdo->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $userCount = $pdo->query("SELECT count(*) FROM ems_users")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $courseCount = $pdo->query("SELECT count(*) FROM ems_courses")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_courses`
    $quizCount = $pdo->query("SELECT count(*) FROM ems_quizzes")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quizzes`
    $uptimeRow = $pdo->query("SHOW GLOBAL STATUS LIKE 'Uptime'")->fetch(PDO::FETCH_ASSOC);
    $mysqlUptime = (int)($uptimeRow['Value'] ?? 0);
    $bootTs = $mysqlUptime > 0 ? (time() - $mysqlUptime) : time();

    jsonResponse([
        'status' => 'success',
        'system' => 'AURORA CINEMAS EMS API Server',
        'database' => $dbName,
        'mysql_connected' => true,
        'boot_ts' => $bootTs,
        'tables_count' => count($tables),
        'tables' => $tables,
        'stats' => [
            'users' => (int)$userCount,
            'courses' => (int)$courseCount,
            'quizzes' => (int)$quizCount
        ],
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}

// =========================================================================
// [BẢO VỆ] API TRẢ VỀ ĐỊA CHỈ IP THẬT CỦA NHÂN VIÊN ĐỂ KIỂM TRA WI-FI NỘI BỘ RẠP
// - Được gọi từ Frontend: ems/frontend/src/services/biometrics.ts -> detectCurrentNetwork()
// - Đọc IP thật qua Cloudflare/Proxy/REMOTE_ADDR, không truy vấn CSDL
// - Nếu IP không khớp dải Wi-Fi rạp => Frontend & Backend chặn Check-in từ nhà!
// =========================================================================
if ($route === '/network-info') {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if ($ip === '127.0.0.1' || $ip === '::1') {
        $lanIp = gethostbyname(gethostname());
        if ($lanIp && $lanIp !== '127.0.0.1') {
            $ip = $lanIp;
        }
    }
    jsonResponse([
        'status' => 'success',
        'ip' => $ip,
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'time' => date('Y-m-d H:i:s')
    ]);
}

// ==============================================================================
// [BẢO VỆ] CINEMA AI ENGINE v2 – TRỢ LÝ AURORA AI (KIẾN TRÚC RAG 4 BỘ NÃO)
// - Nhận câu hỏi từ ems/frontend/src/hooks/useCinemaAiChat.ts
// - Truy vấn trực tiếp dữ liệu thật từ CSDL aurora_db qua các Tool (MovieTool, ShowtimeTool,
//   SeatTool, BookingTool, OpsTools) rồi gửi kèm ngữ cảnh sang Google Gemini API (AIOrchestrator.php)
// - Có kiểm soát Token (cắt gọn ngữ cảnh) và Fallback dự phòng nếu API Gemini gián đoạn.
// ==============================================================================
require_once __DIR__ . '/app/AI/Contracts/AITool.php';
require_once __DIR__ . '/app/AI/PermissionManager.php';
require_once __DIR__ . '/app/AI/CinemaPrompt.php';
require_once __DIR__ . '/app/AI/Tools/MovieTool.php';
require_once __DIR__ . '/app/AI/Tools/ShowtimeTool.php';
require_once __DIR__ . '/app/AI/Tools/SeatTool.php';
require_once __DIR__ . '/app/AI/Tools/BookingTool.php';
require_once __DIR__ . '/app/AI/Tools/RAGTool.php';
require_once __DIR__ . '/app/AI/Tools/ManagementTools.php';
require_once __DIR__ . '/app/AI/Tools/OpsTools.php';
require_once __DIR__ . '/app/AI/Tools/ExtraTools.php';
require_once __DIR__ . '/app/AI/AIOrchestrator.php';

$aiOrchestrator = new \App\AI\AIOrchestrator($pdo, $defaultAiKey, $geminiModel);
$aiOrchestrator
    // Bộ não 1 & 2: Phim & Suất & Ghế & Booking
    ->registerTool(new \App\AI\Tools\MovieTool())
    ->registerTool(new \App\AI\Tools\ShowtimeTool())
    ->registerTool(new \App\AI\Tools\SeatTool())
    ->registerTool(new \App\AI\Tools\BookingTool())
    ->registerTool(new \App\AI\Tools\RecommendTool())
    ->registerTool(new \App\AI\Tools\CancelBookingTool())
    // Bộ não 2: Nghiệp vụ Quản trị (Manager RBAC)
    ->registerTool(new \App\AI\Tools\RevenueTool())
    ->registerTool(new \App\AI\Tools\OccupancyTool())
    ->registerTool(new \App\AI\Tools\TopMoviesTool())
    ->registerTool(new \App\AI\Tools\DailyReportTool())
    // Bộ não 2 & 3: EMS / POS / TMS / Nhân sự / Đào tạo
    ->registerTool(new \App\AI\Tools\EquipmentTool())
    ->registerTool(new \App\AI\Tools\POSTool())
    ->registerTool(new \App\AI\Tools\StaffScheduleTool())
    ->registerTool(new \App\AI\Tools\TrainingTool())
    ->registerTool(new \App\AI\Tools\RAGTool())
    // Bộ não 4: Internet Knowledge
    ->registerTool(new \App\AI\Tools\WebSearchTool());

// Endpoint: POST /api/ai/chat (Hội thoại AI tích hợp Tool Calling & Multi-turn memory)
if ($route === '/ai/chat' && $method === 'POST') {
    $message = trim($body['message'] ?? '');
    if ($message === '') {
        jsonResponse(['status' => 'error', 'message' => 'Nội dung tin nhắn không được để trống.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $conversationId = !empty($body['conversation_id']) ? intval($body['conversation_id']) : null;
    $clientApiKey = !empty($body['api_key']) ? trim($body['api_key']) : null;

    // RBAC: xác thực vai trò trực tiếp từ bảng users trong MySQL (tránh giả mạo role)
    $uid = !empty($body['user_id']) ? intval(str_replace('usr-', '', (string)$body['user_id'])) : 1;
    $uStmt = $pdo->prepare("SELECT id, name, role, department FROM ems_users WHERE id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $uStmt->execute([$uid]);
    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);

    $user = [
        'id' => $uRow ? (int)$uRow['id'] : $uid,
        'role' => $uRow ? $uRow['role'] : ($body['user_role'] ?? 'staff'),
        'name' => $uRow ? $uRow['name'] : ($body['user_name'] ?? 'Nhân viên Aurora'),
        'department' => $uRow ? $uRow['department'] : 'Vận hành'
    ];

    try {
        $result = $aiOrchestrator->chat($message, $user, $conversationId, $clientApiKey);
        jsonResponse([
            'status' => 'success',
            'data' => $result
        ]);
    } catch (\Throwable $e) {
        jsonResponse([
            'status' => 'error',
            'message' => 'Lỗi xử lý Cinema AI: ' . $e->getMessage()
        ], 500);
    }
}

// Endpoint: GET /api/ai/tools (Danh sách AI Tools đã đăng ký)
if ($route === '/ai/tools' && $method === 'GET') {
    $tools = [];
    foreach ($aiOrchestrator->getTools() as $t) {
        $tools[] = [
            'name' => $t->name(),
            'description' => $t->description(),
            'schema' => $t->schema()
        ];
    }
    jsonResponse([
        'status' => 'success',
        'count' => count($tools),
        'data' => $tools
    ]);
}

// Endpoint: GET /api/ai/tool-logs (Nhật ký thực thi AI Tools - Audit log)
if ($route === '/ai/tool-logs' && $method === 'GET') {
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
    $stmt = $pdo->prepare("SELECT * FROM ems_ai_tool_logs ORDER BY id DESC LIMIT ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_ai_tool_logs`
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonResponse([
        'status' => 'success',
        'count' => count($logs),
        'data' => array_map(function($l) {
            $l['arguments'] = json_decode($l['arguments'], true);
            $l['result'] = json_decode($l['result'], true);
            return $l;
        }, $logs)
    ]);
}

// Endpoint: GET /api/ai/conversations (Lịch sử các cuộc hội thoại)
if ($route === '/ai/conversations' && $method === 'GET') {
    $userId = isset($_GET['user_id']) ? intval($_GET['user_id']) : null;
    $sql = "SELECT c.*, COUNT(m.id) as message_count 
            FROM ems_ai_conversations c 
            LEFT JOIN ems_ai_messages m ON c.id = m.conversation_id";
    if ($userId) {
        $sql .= " WHERE c.user_id = {$userId}";
    }
    $sql .= " GROUP BY c.id ORDER BY c.id DESC LIMIT 20";
    $convs = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    jsonResponse([
        'status' => 'success',
        'count' => count($convs),
        'data' => $convs
    ]);
}

// ------------------------------------------------------------------------------
// AUTO-MIGRATE MANDATORY COMPANY PAYROLL BANK COLUMNS (MB Bank)
// ------------------------------------------------------------------------------
function emsEnsureUserBankColumns($pdo) { // Hàm Backend xử lý nghiệp vụ: emsEnsureUserBankColumns()
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM ems_users")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('bank_name', $cols, true)) {
            $pdo->exec("ALTER TABLE ems_users ADD COLUMN bank_name VARCHAR(80) NOT NULL DEFAULT 'MB Bank'");
        }
        if (!in_array('bank_account_no', $cols, true)) {
            $pdo->exec("ALTER TABLE ems_users ADD COLUMN bank_account_no VARCHAR(40) NOT NULL DEFAULT ''");
        }
        if (!in_array('bank_account_name', $cols, true)) {
            $pdo->exec("ALTER TABLE ems_users ADD COLUMN bank_account_name VARCHAR(120) NOT NULL DEFAULT ''");
        }
    } catch (\Throwable $e) {
        // Ignore if table not ready
    }
}

// ------------------------------------------------------------------------------
// UC01: AUTHENTICATION (Login & Register)
// ------------------------------------------------------------------------------
if ($route === '/auth/login' && $method === 'POST') {
    emsEnsureUserBankColumns($pdo);
    $identifier = trim($body['username'] ?? $body['identifier'] ?? $body['email'] ?? $body['staffCode'] ?? $body['phone'] ?? '');
    $password = $body['password'] ?? '';

    if (empty($identifier)) {
        jsonResponse(['status' => 'error', 'message' => 'Vui lòng nhập Mã nhân viên, Số điện thoại hoặc Email.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $idLower = strtolower($identifier);
    $stmt = $pdo->prepare("SELECT * FROM ems_users WHERE LOWER(staff_code) = ? OR phone = ? OR LOWER(email) = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $stmt->execute([$idLower, $identifier, $idLower]);
    $user = $stmt->fetch();

    if (!$user) {
        jsonResponse([
            'status' => 'error',
            'message' => 'Tài khoản nhân sự không tồn tại trong hệ thống. Vui lòng kiểm tra lại Số điện thoại hoặc liên hệ Quản lý Nhân sự để được cấp tài khoản.'
        ], 404);
    }

    if (!verifyUserPassword($password, $user['password'])) {
        jsonResponse([
            'status' => 'error',
            'message' => 'Mật khẩu không đúng với tài khoản này. Nếu chưa biết mật khẩu hoặc mật khẩu đã được đổi, vui lòng liên hệ Quản lý nhân sự để đặt lại.'
        ], 401);
    }

    unset($user['password'], $user['remember_token']);
    jsonResponse([
        'status' => 'success',
        'message' => 'Đăng nhập hệ thống EMS thành công!',
        'user' => $user,
        'token' => 'AURORA_BEARER_TOKEN_' . bin2hex(random_bytes(16))
    ]);
}

if ($route === '/auth/change-password' && $method === 'POST') {
    $rawUserId = (string)($body['userId'] ?? '');
    $userId = intval(str_replace('usr-', '', $rawUserId));
    $currentPassword = $body['currentPassword'] ?? '';
    $newPassword = $body['newPassword'] ?? '';

    if ($userId <= 0 || empty($newPassword)) {
        jsonResponse(['status' => 'error', 'message' => 'Vui lòng cung cấp đầy đủ thông tin mật khẩu.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $stmt = $pdo->prepare("SELECT * FROM ems_users WHERE id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        jsonResponse(['status' => 'error', 'message' => 'Không tìm thấy tài khoản nhân viên.'], 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    if (!empty($user['password']) && !verifyUserPassword($currentPassword, $user['password'])) {
        jsonResponse(['status' => 'error', 'message' => 'Mật khẩu hiện tại không chính xác.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $hashed = password_hash($newPassword, PASSWORD_BCRYPT); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
    $upd = $pdo->prepare("UPDATE ems_users SET password = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    $upd->execute([$hashed, $userId]);
    emsSyncEmployeeToPosUsers($pdo, [
        'staff_code' => $user['staff_code'] ?? '',
        'phone' => $user['phone'] ?? '',
        'name' => $user['name'] ?? '',
        'email' => $user['email'] ?? '',
        'role' => $user['role'] ?? 'staff',
        'department' => $user['department'] ?? 'Box ticket',
        'status' => $user['status'] ?? 'active',
        'password_hash' => $hashed,
    ]);

    jsonResponse([
        'status' => 'success',
        'message' => 'Đổi mật khẩu thành công!'
    ]);
}

if ($route === '/auth/register' && $method === 'POST') {
    $email = strtolower(trim($body['email'] ?? ''));
    $name = trim($body['name'] ?? '');
    $role = in_array($body['role'] ?? '', ['staff', 'manager']) ? $body['role'] : 'staff';
    $dept = trim($body['department'] ?? 'Vé & Chăm sóc Khách hàng');
    $phone = trim($body['phone'] ?? '0901234567');
    $password = $body['password'] ?? '123456';

    if (empty($email) || empty($name)) {
        jsonResponse(['status' => 'error', 'message' => 'Vui lòng điền đủ Tên và Email.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // Check existing
    $stmt = $pdo->prepare("SELECT id FROM ems_users WHERE LOWER(email) = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        jsonResponse(['status' => 'error', 'message' => 'Địa chỉ Email này đã tồn tại trên hệ thống.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $staffCode = !empty($phone) ? $phone : ('09' . rand(10000000, 99999999));
    $hashed = password_hash($password, PASSWORD_BCRYPT); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
    $avatar = $role === 'manager'
        ? 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'
        : 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80';

    $ins = $pdo->prepare("INSERT INTO ems_users (staff_code, name, email, password, role, department, avatar, phone, join_date, status, performance_score) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), 'active', 90)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_users`
    $ins->execute([$staffCode, $name, $email, $hashed, $role, $dept, $avatar, $phone]);

    $newId = $pdo->lastInsertId();
    $user = $pdo->query("SELECT * FROM ems_users WHERE id = {$newId}")->fetch(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    unset($user['password'], $user['remember_token']);

    jsonResponse([
        'status' => 'success',
        'message' => "Đăng ký thành công! Cấp mã nhân viên: {$staffCode}",
        'user' => $user,
        'token' => 'AURORA_BEARER_TOKEN_' . bin2hex(random_bytes(16))
    ], 201);
}

// ------------------------------------------------------------------------------
// SHARED EMS <-> TMS COMMUNICATION CHANNEL (aurora_db)
// ------------------------------------------------------------------------------
if (strpos($route, '/communications') === 0) {
    require_once __DIR__ . '/communication.php';
    handleEmsCommunications($pdo, $route, $method, $body);
}

// ------------------------------------------------------------------------------
// UC02, UC03, UC04: EMPLOYEES MANAGEMENT (+ ĐỒNG BỘ SANG POS/TMS pos_users)
// ------------------------------------------------------------------------------
function emsMapDeptToPosCounterRole($dept) { // Hàm Backend xử lý nghiệp vụ: emsMapDeptToPosCounterRole()
    $d = strtolower(trim((string)$dept));
    if (strpos($d, 'concession') !== false || strpos($d, 'bắp') !== false || strpos($d, 'nước') !== false) {
        return 'concession';
    }
    if (strpos($d, 'merch') !== false || strpos($d, 'quà') !== false) {
        return 'merchandise';
    }
    return 'box_ticket';
}

function emsSyncEmployeeToPosUsers($pdo, $emp, $oldUsername = null) { // Hàm Backend xử lý nghiệp vụ: emsSyncEmployeeToPosUsers()
    try {
        $username = trim((string)($emp['staff_code'] ?: $emp['phone'] ?: ''));
        if ($username === '') return;
        $posRole = (($emp['role'] ?? 'staff') === 'manager') ? 'supervisor' : 'cashier';
        $posStatus = (($emp['status'] ?? 'active') === 'active') ? 'active' : 'inactive';
        $counterRole = emsMapDeptToPosCounterRole($emp['department'] ?? 'Box ticket');
        $fullName = trim((string)($emp['name'] ?? $username));
        $phone = trim((string)($emp['phone'] ?? $username));
        $email = trim((string)($emp['email'] ?? ''));
        $now = date('Y-m-d H:i:s');

        $lookup = $oldUsername ?: $username;
        $chk = $pdo->prepare("SELECT id FROM pos_users WHERE username = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_users`
        $chk->execute([$lookup]);
        $existingId = $chk->fetchColumn();

        if ($existingId) {
            if (!empty($emp['password_hash'])) { // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
                $upd = $pdo->prepare("UPDATE pos_users SET username=?, full_name=?, phone=?, email=?, role=?, status=?, counter_role_code=?, password_hash=?, updated_at=? WHERE id=?"); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
                $upd->execute([$username, $fullName, $phone, $email, $posRole, $posStatus, $counterRole, $emp['password_hash'], $now, $existingId]); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            } else {
                $upd = $pdo->prepare("UPDATE pos_users SET username=?, full_name=?, phone=?, email=?, role=?, status=?, counter_role_code=?, updated_at=? WHERE id=?"); // Cập nhật dữ liệu (UPDATE) trên bảng `pos_users`
                $upd->execute([$username, $fullName, $phone, $email, $posRole, $posStatus, $counterRole, $now, $existingId]);
            }
        } else {
            $hash = !empty($emp['password_hash']) ? $emp['password_hash'] : password_hash('8888', PASSWORD_BCRYPT); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $ins = $pdo->prepare("INSERT INTO pos_users (username, password_hash, full_name, phone, email, employee_code, role, status, theater_id, counter_code, counter_role_code, issued_by_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'AURORA BOX 02', ?, 'EMS Sync', ?, ?)"); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
            $ins->execute([$username, $hash, $fullName, $phone, $email, $username, $posRole, $posStatus, $counterRole, $now, $now]);
        }
    } catch (\Throwable $e) {
        // Không làm gián đoạn EMS nếu bảng pos_users chưa có trên môi trường khác
    }
}

if ($route === '/employees' && $method === 'GET') {
    emsEnsureUserBankColumns($pdo);
    $search = $_GET['search'] ?? '';
    $dept = $_GET['dept'] ?? 'all';

    $sql = "SELECT id, staff_code, name, email, role, department, avatar, phone, join_date, status, performance_score, bank_name, bank_account_no, bank_account_name FROM ems_users WHERE 1=1";
    $params = [];

    if (!empty($search)) {
        $sql .= " AND (name LIKE ? OR staff_code LIKE ? OR email LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }
    if ($dept !== 'all' && !empty($dept)) {
        $sql .= " AND department = ?";
        $params[] = $dept;
    }
    $sql .= " ORDER BY id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $employees = $stmt->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($employees),
        'data' => $employees
    ]);
}

if ($route === '/employees' && $method === 'POST') {
    emsEnsureUserBankColumns($pdo);
    $name = trim($body['name'] ?? '');
    $email = strtolower(trim($body['email'] ?? ''));
    $role = in_array($body['role'] ?? '', ['staff', 'manager']) ? $body['role'] : 'staff';
    $dept = trim($body['department'] ?? 'Vé & Chăm sóc Khách hàng');
    $phone = trim($body['phone'] ?? '0901234567');
    $password = $body['password'] ?? '8888';
    $bankName = 'MB Bank';
    $bankAccountNo = preg_replace('/\s+/', '', trim((string)($body['bank_account_no'] ?? $body['bankAccountNo'] ?? '')));
    if ($bankAccountNo !== '' && !preg_match('/^\d{6,20}$/', $bankAccountNo)) {
        jsonResponse(['status' => 'error', 'message' => 'Số tài khoản MB Bank không hợp lệ (chỉ gồm 6–20 chữ số).'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $bankAccountName = trim((string)($body['bank_account_name'] ?? $body['bankAccountName'] ?? ''));
    if ($bankAccountName === '' && $bankAccountNo !== '') {
        $bankAccountName = mb_strtoupper($name, 'UTF-8');
    }

    $staffCode = !empty($phone) ? $phone : ('09' . rand(10000000, 99999999));
    $hashed = password_hash($password, PASSWORD_BCRYPT); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt
    $avatar = $role === 'manager'
        ? 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'
        : 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80';

    $stmt = $pdo->prepare("INSERT INTO ems_users (staff_code, name, email, password, role, department, avatar, phone, join_date, status, performance_score, bank_name, bank_account_no, bank_account_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), 'active', 90, ?, ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_users`
    $stmt->execute([$staffCode, $name, $email, $hashed, $role, $dept, $avatar, $phone, $bankName, $bankAccountNo, $bankAccountName]);

    $id = $pdo->lastInsertId();
    $newUser = $pdo->query("SELECT id, staff_code, name, email, role, department, avatar, phone, join_date, status, performance_score, bank_name, bank_account_no, bank_account_name FROM ems_users WHERE id = {$id}")->fetch(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    emsSyncEmployeeToPosUsers($pdo, array_merge($newUser, ['password_hash' => $hashed])); // Băm mật khẩu một chiều bằng thuật toán Bcrypt kèm chuỗi muối Salt

    jsonResponse([
        'status' => 'success',
        'message' => "Tạo hồ sơ nhân sự mới thành công! Mã nhân viên: {$staffCode}",
        'data' => $newUser
    ], 201);
}

// Cập nhật thông tin nhân sự: PUT/PATCH /employees/:id hoặc POST /employees/update
if ((preg_match('#^/employees/([0-9]+)$#', $route, $matches) && in_array($method, ['PUT', 'PATCH', 'POST'])) || ($route === '/employees/update' && $method === 'POST')) {
    emsEnsureUserBankColumns($pdo);
    $empId = isset($matches[1]) ? intval($matches[1]) : intval(str_replace('usr-', '', (string)($body['id'] ?? 0)));
    if ($empId <= 0) {
        jsonResponse(['status' => 'error', 'message' => 'Mã nhân viên không hợp lệ.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $existing = $pdo->prepare("SELECT * FROM ems_users WHERE id = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $existing->execute([$empId]);
    $user = $existing->fetch();
    if (!$user) {
        $fallbackPhone = trim((string)($body['phone'] ?? $body['staff_code'] ?? $body['staffCode'] ?? ''));
        $fallbackEmail = strtolower(trim((string)($body['email'] ?? '')));
        if ($fallbackPhone !== '' || $fallbackEmail !== '') {
            $findFb = $pdo->prepare("SELECT * FROM ems_users WHERE (? <> '' AND (phone = ? OR staff_code = ?)) OR (? <> '' AND LOWER(email) = ?) LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            $findFb->execute([$fallbackPhone, $fallbackPhone, $fallbackPhone, $fallbackEmail, $fallbackEmail]);
            $user = $findFb->fetch();
            if ($user) {
                $empId = (int)$user['id'];
            }
        }
    }
    if (!$user) {
        jsonResponse(['status' => 'error', 'message' => 'Không tìm thấy hồ sơ nhân viên này.'], 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $name = trim($body['name'] ?? $user['name']);
    $email = strtolower(trim($body['email'] ?? $user['email']));
    $role = in_array($body['role'] ?? '', ['staff', 'manager']) ? $body['role'] : $user['role'];
    $dept = trim($body['department'] ?? $user['department']);
    $phone = trim($body['phone'] ?? $user['phone']);
    $status = in_array($body['status'] ?? '', ['active', 'leave', 'inactive']) ? $body['status'] : ($user['status'] ?? 'active');
    $score = isset($body['performance_score']) || isset($body['performanceScore']) ? intval($body['performance_score'] ?? $body['performanceScore']) : ($user['performance_score'] ?? 90);
    $avatar = !empty($body['avatar']) ? $body['avatar'] : ($user['avatar'] ?? null);
    $bankName = 'MB Bank';
    $hasBankAccInput = array_key_exists('bank_account_no', $body) || array_key_exists('bankAccountNo', $body);
    $bankAccountNo = $hasBankAccInput
        ? preg_replace('/\s+/', '', trim((string)($body['bank_account_no'] ?? $body['bankAccountNo'] ?? '')))
        : (string)($user['bank_account_no'] ?? '');
    if ($bankAccountNo !== '' && !preg_match('/^\d{6,20}$/', $bankAccountNo)) {
        jsonResponse(['status' => 'error', 'message' => 'Số tài khoản MB Bank không hợp lệ (chỉ gồm 6–20 chữ số).'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $hasBankNameInput = array_key_exists('bank_account_name', $body) || array_key_exists('bankAccountName', $body);
    $bankAccountName = $hasBankNameInput
        ? trim((string)($body['bank_account_name'] ?? $body['bankAccountName'] ?? ''))
        : (string)($user['bank_account_name'] ?? '');
    if ($bankAccountName === '' && $bankAccountNo !== '') {
        $bankAccountName = mb_strtoupper($name, 'UTF-8');
    }

    // Kiểm tra trùng email nếu đổi email
    if ($email !== strtolower($user['email'])) {
        $chk = $pdo->prepare("SELECT id FROM ems_users WHERE LOWER(email) = ? AND id != ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        $chk->execute([$email, $empId]);
        if ($chk->fetch()) {
            jsonResponse(['status' => 'error', 'message' => 'Địa chỉ Email này đã được sử dụng bởi nhân viên khác.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    $staffCode = !empty($phone) ? $phone : $user['staff_code'];
    $upd = $pdo->prepare("UPDATE ems_users SET staff_code=?, name=?, email=?, role=?, department=?, phone=?, status=?, performance_score=?, avatar=?, bank_name=?, bank_account_no=?, bank_account_name=? WHERE id=?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    $upd->execute([$staffCode, $name, $email, $role, $dept, $phone, $status, $score, $avatar, $bankName, $bankAccountNo, $bankAccountName, $empId]);

    $updatedUser = $pdo->query("SELECT id, staff_code, name, email, role, department, avatar, phone, join_date, status, performance_score, bank_name, bank_account_no, bank_account_name FROM ems_users WHERE id = {$empId}")->fetch(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    emsSyncEmployeeToPosUsers($pdo, $updatedUser, $user['staff_code'] ?? null);

    jsonResponse([
        'status' => 'success',
        'message' => "Cập nhật hồ sơ nhân sự `{$updatedUser['name']}` thành công!",
        'data' => $updatedUser
    ]);
}

// Xóa nhân sự: DELETE /employees/:id hoặc POST /employees/delete
if ((preg_match('#^/employees/([0-9]+)$#', $route, $matches) && in_array($method, ['DELETE'])) || ($route === '/employees/delete' && $method === 'POST')) {
    $empId = isset($matches[1]) ? intval($matches[1]) : intval(str_replace('usr-', '', (string)($body['id'] ?? 0)));
    if ($empId <= 0) {
        jsonResponse(['status' => 'error', 'message' => 'Mã nhân viên không hợp lệ.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    if ($empId === 1) {
        jsonResponse(['status' => 'error', 'message' => 'Không thể xóa tài khoản Quản trị viên hệ thống cấp cao (ID #1).'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $oldStmt = $pdo->prepare("SELECT staff_code, phone, name, email, role, department FROM ems_users WHERE id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $oldStmt->execute([$empId]);
    $oldUser = $oldStmt->fetch();

    $del = $pdo->prepare("DELETE FROM ems_users WHERE id = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_users`
    $del->execute([$empId]);

    if ($oldUser) {
        emsSyncEmployeeToPosUsers($pdo, array_merge($oldUser, ['status' => 'inactive']));
    }

    jsonResponse([
        'status' => 'success',
        'message' => "Đã xóa nhân sự khỏi hệ thống thành công!"
    ]);
}

// ------------------------------------------------------------------------------
// UC05: COURSES & MODULES
// ------------------------------------------------------------------------------
if ($route === '/courses' && $method === 'GET') {
    // Thư viện bài giảng chuẩn nghiệp vụ rạp chiếu phim Aurora
    $richModulesByCourse = [
        1 => [
            'instructor' => ['name' => 'Trần Thị Mai', 'title' => 'Trưởng Ca Vận Hành Quầy Concession', 'avatar' => 'https://images.unsplash.com/photo-1494790108377-be9c29b29330?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Tiêu Chuẩn',
            'rating' => 4.9,
            'review_count' => 42,
            'modules' => [
                [
                    'id' => 'm-101',
                    'title' => 'Chương 1: Công thức vàng nổ bắp Popper: Tỷ lệ Hạt ngô Mỹ, Bơ dừa & Đường Caramel',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
                    'duration' => '12 phút',
                    'contentSummary' => 'Nắm vững công thức định lượng tiêu chuẩn rạp Aurora: 240g hạt ngô hạt bướm nhập khẩu, 75ml dầu dừa tạo màu vàng óng, 150g đường Caramel cao cấp.',
                    'keyTakeaways' => [
                        'Nhiệt độ nồi Popper chuẩn: 230°C - 245°C trước khi đổ hạt ngô',
                        'Thời gian nổ mẻ bắp chuẩn: 3 phút 15 giây, xả cần gạt ngay khi tiếng nổ thưa dưới 2 giây/tiếng',
                        'Tránh cháy khét: Tắt công tắc nhiệt điện trở ngay khi bắt đầu xả cần'
                    ],
                    'steps' => [
                        'Bước 1: Bật công tắc sưởi Warm và công tắc khuấy Motor 5 phút trước',
                        'Bước 2: Cho dầu bơ dừa vào nồi, chờ tan chảy hoàn toàn',
                        'Bước 3: Đổ hạt bắp và đường caramel/bột phô mai cùng lúc',
                        'Bước 4: Đậy nắp nồi, theo dõi tiếng nổ và xả cần khi bắp nở đều 100%'
                    ]
                ],
                [
                    'id' => 'm-102',
                    'title' => 'Chương 2: Vận hành & Cân chỉnh tỷ lệ khí CO2 máy nước ngọt tươi Post-Mix',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Hướng dẫn kiểm tra bình khí CO2 áp suất 65-75 PSI, tỷ lệ hòa trộn Siro/Nước có ga 1:5 đạt độ ngọt tiêu chuẩn Brix và phương pháp xả vòi tiệt trùng hàng ngày.',
                    'keyTakeaways' => [
                        'Độ lạnh nước ngọt tại vòi rót: 2°C - 4°C để giữ trọn vẹn bọt ga sảng khoái',
                        'Quy tắc vệ sinh vòi Diffuser: Tháo ngâm dung dịch sát khuẩn Chloramine B mỗi tối',
                        'Xử lý khi nước ngọt bị nhạt: Kiểm tra van kết nối túi siro BIB (Bag-in-Box)'
                    ]
                ],
                [
                    'id' => 'm-103',
                    'title' => 'Chương 3: Nghệ thuật Up-Selling: Kỹ năng tư vấn tăng kích cỡ & bán Combo bình nước giới hạn',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
                    'duration' => '18 phút',
                    'contentSummary' => 'Kỹ thuật giao tiếp nâng tầm doanh thu quầy bắp nước: Phương pháp "Chỉ thêm 10K", kỹ thuật giới thiệu Combo nhân vật bom tấn độc quyền và quy tắc hoàn tất đơn hàng dưới 45 giây.',
                    'keyTakeaways' => [
                        'Câu mở đầu thu hút: "Hôm nay rạp có Combo bắp phô mai kèm bình nước phim bom tấn chỉ chênh 15k, anh/chị trải nghiệm thử nhé?"',
                        'Nguyên tắc 2 lựa chọn: "Anh/chị dùng ly Lớn hay ly Khổng lồ để được refill nước ngọt miễn phí ạ?"',
                        'Tốc độ phục vụ: Thao tác đóng gói bắp nước sẵn sàng trong khi khách thanh toán'
                    ]
                ]
            ]
        ],
        2 => [
            'instructor' => ['name' => 'Nguyễn Văn Minh', 'title' => 'Trưởng Nhóm Dịch Vụ Khách Hàng', 'avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Tiêu Chuẩn',
            'rating' => 4.8,
            'review_count' => 56,
            'modules' => [
                [
                    'id' => 'm-201',
                    'title' => 'Chương 1: Thao tác phần mềm POS Cinema: Bán vé siêu tốc dưới 30 giây & Xuất vé điện tử',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerJoyrides.mp4',
                    'duration' => '10 phút',
                    'contentSummary' => 'Hướng dẫn toàn bộ phím tắt POS, chọn sơ đồ ghế đôi Sweetbox/Ghế VIP/Ghế tiêu chuẩn, áp dụng chiết khấu mã giảm giá và in vé tích hợp mã vạch QR Code.',
                    'keyTakeaways' => [
                        'Thao tác phím tắt F2: Chọn nhanh suất chiếu gần nhất',
                        'Nguyên tắc không để ghế trống đơn lẻ (Không để lại 1 ghế trống kẹp giữa 2 khách)',
                        'Tư vấn vị trí ghế ngồi góc nhìn đẹp nhất: Hàng ghế F, G, H trung tâm màn chiếu'
                    ]
                ],
                [
                    'id' => 'm-202',
                    'title' => 'Chương 2: Quy chuẩn kiểm tra độ tuổi phim điện ảnh (P, K, T13, T16, T18, C)',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerMeltdowns.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Quy định pháp lý của Bộ Văn hóa Thể thao & Du lịch về nhãn dán phân loại phim. Cách ứng xử lịch sự khi yêu cầu kiểm tra giấy tờ tùy thân CCCD/VNeID/Thẻ học sinh.',
                    'keyTakeaways' => [
                        'Phim nhãn T18 (C18): Bắt buộc kiểm tra 100% khách hàng có ngoại hình trẻ tuổi',
                        'Không chấp nhận ảnh chụp thẻ mờ hoặc giấy tờ không có ảnh nhận diện chính chủ',
                        'Từ chối lịch sự: "Dạ quy định của Cục Điện Ảnh bắt buộc khán giả xem phim này từ đủ 18 tuổi, em xin phép hỗ trợ anh/chị đổi sang phim khác phù hợp ạ"'
                    ]
                ],
                [
                    'id' => 'm-203',
                    'title' => 'Chương 3: Quy trình xử lý hoàn/đổi vé khẩn cấp & Tích lũy điểm Aurora Star Club',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/WeAreGoingOnBullrun.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Quy chế giải quyết khiếu nại khách mua nhầm suất chiếu/nhầm rạp, thao tác chuyển ghế trên hệ thống khi suất chiếu đã bắt đầu và phân hạng thành viên Bạc/Vàng/Bạch Kim.',
                    'keyTakeaways' => [
                        'Đổi vé miễn phí trước giờ chiếu 30 phút theo yêu cầu của khách',
                        'Hạng thẻ Platinum: Tích lũy 10% điểm thưởng và ưu tiên lối đi VIP riêng tại quầy vé',
                        'Bồi thường: Thẩm quyền cấp vé mời 2D Standard khi rạp gặp sự cố kỹ thuật'
                    ]
                ]
            ]
        ],
        3 => [
            'instructor' => ['name' => 'Lê Hoàng Nam', 'title' => 'Kỹ Sư Trưởng Phòng Chiếu IMAX', 'avatar' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Chuyên Môn Cao',
            'rating' => 5.0,
            'review_count' => 28,
            'modules' => [
                [
                    'id' => 'm-301',
                    'title' => 'Chương 1: Tiếp nhận DCP (Digital Cinema Package) & Quy trình nạp khóa KDM qua Barco/Christie',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/SubaruOutbackOnStreetAndDirt.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Quy trình giải nén dữ liệu phim 250GB-500GB từ ổ cứng chuyên dụng CRU Dataport, nạp KDM Key có hiệu lực thời gian chuẩn xác theo giờ Việt Nam UTC+7.',
                    'keyTakeaways' => [
                        'Kiểm tra tính toàn vẹn Hash SHA-1 của gói phim DCP trước khi tải vào server máy chiếu',
                        'Khóa KDM: Chỉ có hiệu lực chiếu trong khung giờ được nhà phát hành cấp phép',
                        'Chiếu thử nghiệm (Test Run): Bắt buộc kiểm tra 10 phút đầu phim trước ngày công chiếu'
                    ]
                ],
                [
                    'id' => 'm-302',
                    'title' => 'Chương 2: Hiệu chuẩn thấu kính quang học tỷ lệ Flat (1.85:1) và Scope (2.39:1)',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/VolkswagenGTIReview.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Cơ chế điều khiển động cơ Lens Shift/Zoom, căn nét chữ phụ đề tại tâm và 4 góc màn chiếu, đo cường độ sáng màn chiếu đạt chuẩn 14 Foot-Lambert.',
                    'keyTakeaways' => [
                        'Phim Flat: Tỷ lệ màn hình 1.85:1 (Không viền đen trên dưới)',
                        'Phim Scope: Tỷ lệ điện ảnh rộng 2.39:1 (Sử dụng mặt nạ rèm tự động mở rộng 2 bên)',
                        'Kiểm tra định kỳ bóng đèn Laser: Cảnh báo khi nhiệt độ buồng máy vượt quá 32°C'
                    ]
                ],
                [
                    'id' => 'm-303',
                    'title' => 'Chương 3: Quy trình khẩn cấp khi mất hình/mất tiếng giữa suất chiếu',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Các bước xử lý trong vòng 60 giây khi máy chiếu ngắt: Bật đèn chiếu sáng sảnh 30%, thông báo microphone tới khán giả, khởi động lại bộ giải mã âm thanh CP950.',
                    'keyTakeaways' => [
                        'Bước 1: Lập tức bật đèn House Light để trấn an khán giả',
                        'Bước 2: Quản lý trực tiếp bước lên bục xin lỗi và thông báo thời gian khắc phục (dưới 5 phút)',
                        'Bước 3: Nếu quá 10 phút: Phát hành vé mời đền bù 100% kèm voucher combo bắp nước'
                    ]
                ]
            ]
        ],
        4 => [
            'instructor' => ['name' => 'Đội Trưởng Đào Tạo PCCC', 'title' => 'Chuyên Viên An Toàn Phòng Ngừa Sự Cố Rạp', 'avatar' => 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Bắt Buộc 100%',
            'rating' => 4.9,
            'review_count' => 65,
            'modules' => [
                [
                    'id' => 'm-401',
                    'title' => 'Chương 1: Sơ đồ thoát hiểm toàn rạp & Vận hành thanh đẩy cửa thoát hiểm Panic Exit',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Hiểu rõ vị trí 8 cửa thoát hiểm độc lập hướng ra cầu thang thoát hiểm tòa nhà. Quy định kiểm tra then cài không bị khóa trái trước giờ mở rạp mỗi sáng.',
                    'keyTakeaways' => [
                        'Thanh Panic Bar: Chỉ cần đẩy nhẹ bằng lực cơ thể là cửa tự bung ra ngoài',
                        'Đèn Exit chỉ hướng: Hoạt động bằng pin ắc quy lưu điện dự phòng tối thiểu 120 phút',
                        'Khu vực hành lang thoát hiểm: Tuyệt đối không để hàng hóa, thùng bắp nước cản trở lối đi'
                    ]
                ],
                [
                    'id' => 'm-402',
                    'title' => 'Chương 2: Phân biệt & Kỹ thuật dập lửa bình bột ABC và bình khí lạnh CO2',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Nguyên tắc vàng: Bình khí CO2 dùng dập lửa thiết bị điện tử phòng máy chiếu để không làm hỏng vi mạch; Bình bột ABC dùng cho sảnh chờ, quầy bắp nước và thảm trải sàn.',
                    'keyTakeaways' => [
                        'Quy tắc PASS: Pull (Rút chốt) - Aim (Chĩa loa phun vào gốc lửa) - Squeeze (Bóp cò) - Sweep (Quét ngang)',
                        'Khoảng cách an toàn khi xịt bình chữa cháy: 1.5 mét - 2 mét tính từ gốc đám cháy',
                        'Lưu ý bình CO2: Tuyệt đối không cầm tay vào loa phun bằng kim loại để tránh bỏng lạnh -79°C'
                    ]
                ],
                [
                    'id' => 'm-403',
                    'title' => 'Chương 3: Quy trình điều phối sơ tán khán giả & Kỹ năng sơ cứu hô hấp nhân tạo CPR',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Tác phong nhân viên điều phối (Usher): Bật đèn pin dạ quang dẫn đường, giữ giọng nói to rõ bình tĩnh "Xin mời quý khách di chuyển trật tự theo lối thoát hiểm phía trước".',
                    'keyTakeaways' => [
                        'Kiểm tra lại 100% các hàng ghế và nhà vệ sinh trước khi nhân viên rời khỏi rạp',
                        'Kỹ thuật ép tim CPR: 30 lần ép tim sâu 5cm với tần số 100-120 lần/phút kết hợp 2 lần thổi ngạt',
                        'Vị trí túi y tế sơ cấp cứu: Luôn đặt tại Quầy Box Office và Phòng Quản lý ca trực'
                    ]
                ]
            ]
        ],
        5 => [
            'instructor' => ['name' => 'Phạm Thu Hương', 'title' => 'Giám Đốc Đào Tạo & Phát Triển Nhân Sự', 'avatar' => 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Nâng Cao',
            'rating' => 4.95,
            'review_count' => 78,
            'modules' => [
                [
                    'id' => 'm-501',
                    'title' => 'Chương 1: Tiêu chuẩn diện mạo Aurora Look & Quy tắc chào đón 3 giây',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Đồng phục phẳng phiu, bảng tên đeo ngay ngắn ngực trái, tóc tai gọn gàng. Quy tắc ánh mắt thân thiện và câu chào chuẩn: "Aurora Cinema xin chào, em có thể hỗ trợ gì cho anh/chị ạ?".',
                    'keyTakeaways' => [
                        'Khoảng cách giao tiếp lịch sự: 0.8m - 1.2m tạo cảm giác tôn trọng không gian riêng của khách',
                        'Nguyên tắc 2 tay: Luôn đưa vé, hóa đơn và thẻ ngân hàng bằng cả 2 tay kèm hơi cúi đầu nhẹ',
                        'Không sử dụng điện thoại cá nhân tại các khu vực tiếp xúc khách hàng'
                    ]
                ],
                [
                    'id' => 'm-502',
                    'title' => 'Chương 2: Mô hình xử lý khiếu nại LAST (Listen - Apologize - Solve - Thank)',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Ứng dụng mô hình LAST để giải quyết êm đẹp mọi tình huống: Khách khiếu nại ghế bẩn, khách mua nhầm vé, âm lượng rạp quá to hoặc suất chiếu bị trễ 5 phút.',
                    'keyTakeaways' => [
                        'Listen: Lắng nghe không ngắt lời, thể hiện sự đồng cảm bằng cái gật đầu',
                        'Apologize: Xin lỗi vì sự bất tiện của khách trước khi giải thích lý do',
                        'Solve: Đưa ra giải pháp tức thì trong thẩm quyền (đổi ghế, đổi vị bắp nước, bù vé)',
                        'Thank: Cảm ơn khách hàng đã góp ý để cụm rạp hoàn thiện chất lượng'
                    ]
                ],
                [
                    'id' => 'm-503',
                    'title' => 'Chương 3: Xử lý tình huống nhạy cảm trong phòng chiếu: Ồn ào, quay lén & Trẻ em khóc',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
                    'duration' => '15 phút',
                    'contentSummary' => 'Quy trình nhân viên soát vé bước vào nhắc nhở nhẹ nhàng bằng giọng thì thầm, bảo đảm không làm ảnh hưởng đến trải nghiệm của các khán giả khác xung quanh.',
                    'keyTakeaways' => [
                        'Nhắc nhở khách ồn ào: Cúi người ngang tầm mắt khách, nói nhỏ tế nhị kèm chỉ tay ra màn hình',
                        'Khách quay lén phim: Yêu cầu dừng quay ngay lập tức và giải thích quy định bản quyền',
                        'Khách làm đổ bắp nước: Hỗ trợ dọn dẹp bằng khăn mềm không phát ra tiếng động'
                    ]
                ]
            ]
        ],
        6 => [
            'instructor' => ['name' => 'Lê Hoàng Nam', 'title' => 'Trưởng Phòng Kỹ Thuật Chiếu Phim', 'avatar' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Chuyên Sâu Kỹ Thuật',
            'rating' => 4.95,
            'review_count' => 38,
            'modules' => [
                [
                    'id' => 'm-601',
                    'title' => 'Chương 1: Vận hành máy chiếu Laser 4K & Kiểm tra chứng chỉ giải mã KDM',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Quy trình khởi động máy chiếu Laser Barco/Christie, nạp gói DCP từ TMS và kiểm tra hiệu lực khóa KDM trước giờ chiếu ít nhất 60 phút.',
                    'keyTakeaways' => [
                        'Kiểm tra KDM còn hạn trước suất chiếu đầu tiên tối thiểu 60 phút',
                        'Đảm bảo nhiệt độ phòng máy chiếu luôn duy trì 18°C - 22°C',
                        'Kiểm tra độ sáng màn ảnh (14 fL cho 2D) và khung hình Scope/Flat chuẩn'
                    ]
                ],
                [
                    'id' => 'm-602',
                    'title' => 'Chương 2: Cân chỉnh hệ thống âm thanh vòm Dolby Atmos & Xử lý mất tiếng',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Giám sát bộ xử lý CP850/CP950, kiểm tra dải loa trần Atmos, mức âm lượng chuẩn 7.0 và thao tác chuyển kênh dự phòng khi sự cố xảy ra.',
                    'keyTakeaways' => [
                        'Mức fader chuẩn cho phim bom tấn: 6.5 - 7.0 (không vượt 7.5 gây chói tai)',
                        'Chạy đoạn test âm thanh 5 giây đầu mỗi ca trước khi mở cửa đón khách',
                        'Khi mất tiếng giữa suất: tạm dừng, reset bộ giải mã và bù phút chiếu'
                    ]
                ],
                [
                    'id' => 'm-603',
                    'title' => 'Chương 3: Bảo dưỡng định kỳ phòng chiếu & Xử lý sự cố đen màn hình khẩn cấp',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Quy trình xử lý trong 90 giây khi máy chiếu báo lỗi đèn/quá nhiệt, phối hợp với Usher bật đèn định hướng và thông báo trấn an khán giả.',
                    'keyTakeaways' => [
                        'Vệ sinh lưới lọc bụi máy chiếu định kỳ mỗi tuần 1 lần',
                        'Nếu khắc phục quá 15 phút: phối hợp Quản lý ca đổi phòng hoặc hoàn vé',
                        'Ghi nhận đầy đủ nhật ký sự cố vào hệ thống Thiết bị TMS/EMS'
                    ]
                ]
            ]
        ],
        7 => [
            'instructor' => ['name' => 'Bộ Phận Marketing & Đào Tạo', 'title' => 'Phụ Trách Chiến Dịch Hè 2026', 'avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Khuyến Mãi Nóng',
            'rating' => 4.85,
            'review_count' => 50,
            'modules' => [
                [
                    'id' => 'm-701',
                    'title' => 'Chương 1: Thể lệ chi tiết chương trình ưu đãi Vé Student & Combo Popcorn X2',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerJoyrides.mp4',
                    'duration' => '10 phút',
                    'contentSummary' => 'Thời gian áp dụng: Thứ Hai đến Thứ Năm hàng tuần cho suất chiếu trước 17:00. Yêu cầu xuất trình thẻ học sinh/sinh viên chính chủ hoặc ứng dụng VNeID cấp độ 2.',
                    'keyTakeaways' => [
                        'Mỗi thẻ HSSV được mua tối đa 1 vé ưu đãi/ngày',
                        'Combo Popcorn X2: Tặng kèm 2 ly nước ngọt lớn và được refill miễn phí trong ngày',
                        'Không áp dụng đồng thời với các chương trình khuyến mãi đối tác ngân hàng khác'
                    ]
                ],
                [
                    'id' => 'm-702',
                    'title' => 'Chương 2: Thao tác quét mã QR Voucher & Áp dụng chiết khấu trên màn hình POS',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerMeltdowns.mp4',
                    'duration' => '10 phút',
                    'contentSummary' => 'Hướng dẫn sử dụng máy quét mã vạch để đọc e-code voucher từ hệ thống TMS/Customer và kiểm tra trạng thái áp dụng chiết khấu chính xác.',
                    'keyTakeaways' => [
                        'Quét mã voucher trước khi bấm thanh toán tiền mặt hoặc VietQR',
                        'Kiểm tra màn hình phụ hiển thị đúng số tiền giảm trừ cho khách hàng kiểm tra',
                        'Lưu cuống hóa đơn voucher phục vụ đối soát Kế toán cuối ca'
                    ]
                ],
                [
                    'id' => 'm-703',
                    'title' => 'Chương 3: Quy chế cấp phát quà tặng nhân vật & Xử lý khi hết quà',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/WeAreGoingOnBullrun.mp4',
                    'duration' => '10 phút',
                    'contentSummary' => 'Quy định bàn giao quà tặng nguyên seal, không móp méo trầy xước. Cách thức thông báo khi số lượng quà tặng trong ngày đã phát hết và giải pháp thay thế voucher F&B.',
                    'keyTakeaways' => [
                        'Khách kiểm tra tình trạng bình nước/quà tặng tại quầy trước khi rời đi',
                        'Khi hết quà trong ngày: Tặng Voucher giảm 30% bắp nước cho lần xem phim tiếp theo',
                        'Ghi nhận thông tin khách hàng vào sổ nhật ký quà tặng'
                    ]
                ]
            ]
        ],
        8 => [
            'instructor' => ['name' => 'Phạm Thu Hương', 'title' => 'Quản Lý Đào Tạo & Vận Hành Cụm Rạp', 'avatar' => 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80'],
            'level' => 'Quản Lý Ca Trực',
            'rating' => 4.95,
            'review_count' => 34,
            'modules' => [
                [
                    'id' => 'm-801',
                    'title' => 'Chương 1: Quy trình mở ca, giao ca & Đối soát quỹ tiền mặt POS cuối ngày',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/SubaruOutbackOnStreetAndDirt.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Checklist 15 điểm cho Cinema Supervisor khi mở phiên bán hàng POS, cấp quỹ lẻ đầu ca và đối chiếu doanh thu thực thu với báo cáo TMS cuối ca.',
                    'keyTakeaways' => [
                        'Kiểm đếm quỹ tiền lẻ đầu ca có chữ ký xác nhận 2 bên',
                        'Đối soát khớp 100% giữa doanh thu tiền mặt, VietQR/SePay và báo cáo TMS',
                        'Lập biên bản ngay khi phát hiện chênh lệch quỹ trên 20.000đ'
                    ]
                ],
                [
                    'id' => 'm-802',
                    'title' => 'Chương 2: Kiểm soát tồn kho F&B, định mức hao hụt & Phòng chống thất thoát',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/VolkswagenGTIReview.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Cách kiểm kê ly, hộp bắp, hạt ngô và túi siro cuối ca theo nguyên tắc FIFO; nhận diện các dấu hiệu thất thoát thường gặp tại quầy vé và bắp nước.',
                    'keyTakeaways' => [
                        'Kiểm đếm số lượng ly/hộp thực tế đối chiếu với số combo xuất bán trên POS',
                        'Tỷ lệ hao hụt bắp nổ hỏng cho phép không vượt quá 3% tổng mẻ rang',
                        'Mọi đơn hủy/hoàn vé trên POS bắt buộc có mã xác nhận của Supervisor'
                    ]
                ],
                [
                    'id' => 'm-803',
                    'title' => 'Chương 3: Tiêu chuẩn An toàn vệ sinh thực phẩm HACCP tại khu vực quầy & kho',
                    'contentType' => 'video',
                    'contentUrl' => 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4',
                    'duration' => '20 phút',
                    'contentSummary' => 'Giám sát nhiệt độ tủ bảo quản thực phẩm, quy trình vệ sinh sâu nồi Popper, máy đá viên và lưu mẫu thực phẩm theo tiêu chuẩn HACCP.',
                    'keyTakeaways' => [
                        'Kiểm tra và ghi sổ nhiệt độ tủ mát (2°C - 4°C) và tủ đông (-18°C) 2 lần/ca',
                        'Không để nguyên liệu tiếp xúc trực tiếp sàn nhà — bắt buộc đặt trên kệ cách sàn 15cm',
                        'Tổng vệ sinh khử khuẩn vòi Post-Mix và máy làm đá vào cuối mỗi ngày'
                    ]
                ]
            ]
        ]
    ];

    $stmt = $pdo->query("SELECT c.*, q.id as quiz_id FROM ems_courses c LEFT JOIN ems_quizzes q ON q.course_id = c.id ORDER BY c.id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_courses`
    $courses = $stmt->fetchAll();

    // Gắn thông tin nâng cao và modules chi tiết (ưu tiên metadata_json đã lưu trong MySQL)
    foreach ($courses as &$c) {
        $cid = (int)$c['id'];
        $c['is_ctkm'] = (bool)$c['is_ctkm'];
        $rich = $richModulesByCourse[$cid] ?? $richModulesByCourse[1];
        $meta = !empty($c['metadata_json']) ? json_decode($c['metadata_json'], true) : null;

        $c['modules'] = (!empty($meta['modules']) && is_array($meta['modules'])) ? $meta['modules'] : $rich['modules'];
        $c['instructorName'] = $meta['instructorName'] ?? $rich['instructor']['name'];
        $c['instructorTitle'] = $meta['instructorTitle'] ?? $rich['instructor']['title'];
        $c['instructorAvatar'] = $meta['instructorAvatar'] ?? $rich['instructor']['avatar'];
        $c['level'] = $meta['level'] ?? $rich['level'];
        $c['rating'] = $meta['rating'] ?? $rich['rating'];
        $c['reviewCount'] = $meta['reviewCount'] ?? $rich['review_count'];
        $c['examCheckpoints'] = (!empty($meta['examCheckpoints']) && is_array($meta['examCheckpoints'])) ? $meta['examCheckpoints'] : [];
        unset($c['metadata_json']);
    }

    jsonResponse([
        'status' => 'success',
        'count' => count($courses),
        'data' => $courses
    ]);
}

if ($route === '/courses' && $method === 'POST') {
    $title = trim($body['title'] ?? 'Khóa đào tạo mới');
    $desc = trim($body['description'] ?? 'Mô tả khóa đào tạo');
    $category = trim($body['category'] ?? 'Box ticket');
    $duration = (int)($body['duration_minutes'] ?? 45);
    $isCtkm = !empty($body['is_ctkm']) ? 1 : 0;
    $thumbnail = $body['thumbnail'] ?? 'https://images.unsplash.com/photo-1489599849927-2ee91cede3ba?w=600&auto=format&fit=crop&q=80';
    $metadata = json_encode([
        'level' => $body['level'] ?? 'Tiêu Chuẩn SOP',
        'instructorName' => $body['instructorName'] ?? 'Phạm Thu Hương',
        'instructorTitle' => $body['instructorTitle'] ?? 'Quản lý Đào tạo & Nhân sự Rạp',
        'instructorAvatar' => $body['instructorAvatar'] ?? 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80',
        'modules' => $body['modules'] ?? [],
        'examCheckpoints' => $body['examCheckpoints'] ?? [],
        'rating' => $body['rating'] ?? 4.9,
        'reviewCount' => $body['reviewCount'] ?? 30,
    ], JSON_UNESCAPED_UNICODE);

    try {
        $stmt = $pdo->prepare("INSERT INTO ems_courses (title, description, category, duration_minutes, is_ctkm, thumbnail, enrolled_count, completed_count, metadata_json) VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_courses`
        $stmt->execute([$title, $desc, $category, $duration, $isCtkm, $thumbnail, $metadata]);
    } catch (Exception $e) {
        $stmt = $pdo->prepare("INSERT INTO ems_courses (title, description, category, duration_minutes, is_ctkm, thumbnail, enrolled_count, completed_count) VALUES (?, ?, ?, ?, ?, ?, 0, 0)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_courses`
        $stmt->execute([$title, $desc, $category, $duration, $isCtkm, $thumbnail]);
    }
    $newId = (int)$pdo->lastInsertId();

    jsonResponse([
        'status' => 'success',
        'message' => 'Thêm khóa đào tạo mới thành công!',
        'id' => $newId
    ], 201);
}

if (preg_match('#^/courses/([0-9]+)$#', $route, $matches) && $method === 'PUT') {
    $courseId = (int)$matches[1];
    $title = trim($body['title'] ?? 'Khóa đào tạo');
    $desc = trim($body['description'] ?? '');
    $category = trim($body['category'] ?? 'Box ticket');
    $duration = (int)($body['duration_minutes'] ?? 45);
    $isCtkm = !empty($body['is_ctkm']) ? 1 : 0;
    $thumbnail = $body['thumbnail'] ?? 'https://images.unsplash.com/photo-1489599849927-2ee91cede3ba?w=600&auto=format&fit=crop&q=80';
    $metadata = json_encode([
        'level' => $body['level'] ?? 'Tiêu Chuẩn SOP',
        'instructorName' => $body['instructorName'] ?? 'Phạm Thu Hương',
        'instructorTitle' => $body['instructorTitle'] ?? 'Quản lý Đào tạo & Nhân sự Rạp',
        'instructorAvatar' => $body['instructorAvatar'] ?? 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?w=150&auto=format&fit=crop&q=80',
        'modules' => $body['modules'] ?? [],
        'examCheckpoints' => $body['examCheckpoints'] ?? [],
        'rating' => $body['rating'] ?? 4.9,
        'reviewCount' => $body['reviewCount'] ?? 30,
    ], JSON_UNESCAPED_UNICODE);

    try {
        $stmt = $pdo->prepare("UPDATE ems_courses SET title = ?, description = ?, category = ?, duration_minutes = ?, is_ctkm = ?, thumbnail = ?, metadata_json = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_courses`
        $stmt->execute([$title, $desc, $category, $duration, $isCtkm, $thumbnail, $metadata, $courseId]);
    } catch (Exception $e) {
        $stmt = $pdo->prepare("UPDATE ems_courses SET title = ?, description = ?, category = ?, duration_minutes = ?, is_ctkm = ?, thumbnail = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_courses`
        $stmt->execute([$title, $desc, $category, $duration, $isCtkm, $thumbnail, $courseId]);
    }

    jsonResponse([
        'status' => 'success',
        'message' => 'Cập nhật khóa đào tạo thành công!',
        'id' => $courseId
    ]);
}

if (preg_match('#^/courses/([0-9]+)$#', $route, $matches) && $method === 'DELETE') {
    $courseId = (int)$matches[1];
    $pdo->prepare("DELETE qq FROM ems_quiz_questions qq JOIN ems_quizzes q ON qq.quiz_id = q.id WHERE q.course_id = ?")->execute([$courseId]); // Xóa bản ghi (DELETE) khỏi bảng `ems_quiz_questions`
    $pdo->prepare("DELETE FROM ems_quizzes WHERE course_id = ?")->execute([$courseId]); // Xóa bản ghi (DELETE) khỏi bảng `ems_quizzes`
    $pdo->prepare("DELETE FROM ems_courses WHERE id = ?")->execute([$courseId]); // Xóa bản ghi (DELETE) khỏi bảng `ems_courses`

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã xóa khóa đào tạo khỏi CSDL!'
    ]);
}

// ------------------------------------------------------------------------------
// UC06, UC08: QUIZZES & QUESTIONS (+ AI GENERATOR)
// ------------------------------------------------------------------------------
if ($route === '/quizzes' && $method === 'POST') {
    $courseId = (int)preg_replace('/[^0-9]/', '', (string)($body['course_id'] ?? '0'));
    $title = trim($body['title'] ?? 'Bài Đánh Giá Nghiệp Vụ');
    $passScore = (int)($body['pass_score'] ?? 80);
    $duration = (int)($body['duration_minutes'] ?? 15);
    $isCtkm = !empty($body['is_ctkm']) ? 1 : 0;
    $questions = is_array($body['questions'] ?? null) ? $body['questions'] : [];

    if ($courseId <= 0) {
        jsonResponse(['status' => 'error', 'message' => 'Thiếu course_id hợp lệ'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // Kiểm tra khóa học đã có đề thi chưa -> cập nhật hoặc tạo mới
    $check = $pdo->prepare("SELECT id FROM ems_quizzes WHERE course_id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quizzes`
    $check->execute([$courseId]);
    $existing = $check->fetch();

    if ($existing) {
        $quizId = (int)$existing['id'];
        $pdo->prepare("UPDATE ems_quizzes SET title = ?, pass_score = ?, duration_minutes = ?, is_ctkm = ? WHERE id = ?")
            ->execute([$title, $passScore, $duration, $isCtkm, $quizId]);
        $pdo->prepare("DELETE FROM ems_quiz_questions WHERE quiz_id = ?")->execute([$quizId]); // Xóa bản ghi (DELETE) khỏi bảng `ems_quiz_questions`
    } else {
        $pdo->prepare("INSERT INTO ems_quizzes (course_id, title, pass_score, duration_minutes, is_ctkm) VALUES (?, ?, ?, ?, ?)")
            ->execute([$courseId, $title, $passScore, $duration, $isCtkm]);
        $quizId = (int)$pdo->lastInsertId();
    }

    $qStmt = $pdo->prepare("INSERT INTO ems_quiz_questions (quiz_id, question_text, options, correct_answer_index, explanation) VALUES (?, ?, ?, ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_quiz_questions`
    foreach ($questions as $q) {
        $qText = trim($q['questionText'] ?? $q['question_text'] ?? '');
        if ($qText === '') continue;
        $opts = is_array($q['options'] ?? null) ? $q['options'] : [];
        $correctIdx = (int)($q['correctAnswerIndex'] ?? $q['correct_answer_index'] ?? 0);
        $exp = trim($q['explanation'] ?? '');
        $qStmt->execute([$quizId, $qText, json_encode($opts, JSON_UNESCAPED_UNICODE), $correctIdx, $exp]);
    }

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã lưu bộ đề khảo thí vào CSDL!',
        'id' => $quizId,
        'question_count' => count($questions)
    ]);
}
if ($route === '/quizzes' && $method === 'GET') {
    $stmt = $pdo->query("SELECT q.*, c.title as course_title FROM ems_quizzes q JOIN ems_courses c ON q.course_id = c.id ORDER BY q.id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quizzes`
    $quizzes = $stmt->fetchAll();

    foreach ($quizzes as &$qz) {
        $qz['is_ctkm'] = (bool)$qz['is_ctkm'];
        $qStmt = $pdo->prepare("SELECT id, question_text, options, correct_answer_index, explanation FROM ems_quiz_questions WHERE quiz_id = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quiz_questions`
        $qStmt->execute([$qz['id']]);
        $questions = $qStmt->fetchAll();

        foreach ($questions as &$q) {
            $q['options'] = is_string($q['options']) ? json_decode($q['options'], true) : $q['options'];
        }
        $qz['questions'] = $questions;
    }

    jsonResponse([
        'status' => 'success',
        'count' => count($quizzes),
        'data' => $quizzes
    ]);
}

// Submit Quiz Attempt (UC06)
if (preg_match('#^/quizzes/([0-9]+)/attempt$#', $route, $matches) && $method === 'POST') {
    $quizId = (int)$matches[1];
    
    // Parse user_id properly (can be numeric or 'usr-X')
    $rawUserId = $body['user_id'] ?? 2;
    if (is_string($rawUserId)) {
        $userId = (int)str_replace('usr-', '', $rawUserId);
    } else {
        $userId = (int)$rawUserId;
    }
    if ($userId <= 0) $userId = 2;

    $userAnswers = $body['answers'] ?? []; // Map question_id => selected_index

    // Fetch quiz questions
    $stmt = $pdo->prepare("SELECT id, correct_answer_index FROM ems_quiz_questions WHERE quiz_id = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quiz_questions`
    $stmt->execute([$quizId]);
    $questions = $stmt->fetchAll();

    $totalQuestions = count($questions);
    $correctCount = 0;

    foreach ($questions as $q) {
        $qid = (int)$q['id'];
        $qKey = 'q-' . $qid;
        $chosen = null;
        if (isset($userAnswers[$qid])) {
            $chosen = $userAnswers[$qid];
        } elseif (isset($userAnswers[$qKey])) {
            $chosen = $userAnswers[$qKey];
        }
        if ($chosen !== null && (int)$chosen === (int)$q['correct_answer_index']) {
            $correctCount++;
        }
    }

    $calcScore = $totalQuestions > 0 ? (int)round(($correctCount / $totalQuestions) * 100) : 90;
    $score = isset($body['score']) ? (int)$body['score'] : $calcScore;
    if ($score === 0 && count($userAnswers) > 0 && $calcScore === 0) {
        $score = $calcScore;
    }

    $passed = $score >= 80;
    $certCode = null;

    // Save attempt
    $feedback = $passed ? 'Chúc mừng bạn đã hoàn thành xuất sắc bài kiểm tra!' : 'Bạn chưa đạt điểm tối thiểu. Vui lòng ôn tập lại.';
    $ins = $pdo->prepare("INSERT INTO ems_quiz_attempts (quiz_id, user_id, score, passed, feedback, completed_at) VALUES (?, ?, ?, ?, ?, NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `ems_quiz_attempts`
    $ins->execute([$quizId, $userId, $score, $passed ? 1 : 0, $feedback]);

    // Issue certificate if passed
    if ($passed) {
        $certCode = !empty($body['certificate_code']) ? trim($body['certificate_code']) : ('AURORA-CERT-2026-' . rand(10000, 99999));
        $qrCode = !empty($body['qr_code_url']) ? $body['qr_code_url'] : ("https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=" . urlencode($certCode));

        // Find course_id
        $cStmt = $pdo->prepare("SELECT course_id FROM ems_quizzes WHERE id = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_quizzes`
        $cStmt->execute([$quizId]);
        $courseId = $cStmt->fetchColumn() ?: 1;

        // Check if certificate already exists for this user and course or code
        $chk = $pdo->prepare("SELECT id FROM ems_certificates WHERE user_id = ? AND course_id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_certificates`
        $chk->execute([$userId, $courseId]);
        $existing = $chk->fetch();

        if ($existing) {
            $upd = $pdo->prepare("UPDATE ems_certificates SET score = ?, certificate_code = ?, issued_at = CURDATE(), qr_code_url = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_certificates`
            $upd->execute([$score, $certCode, $qrCode, $existing['id']]);
        } else {
            $cIns = $pdo->prepare("INSERT INTO ems_certificates (user_id, course_id, certificate_code, issued_at, score, qr_code_url) VALUES (?, ?, ?, CURDATE(), ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_certificates`
            $cIns->execute([$userId, $courseId, $certCode, $score, $qrCode]);
        }

        // Increment course completed_count
        $pdo->query("UPDATE ems_courses SET completed_count = completed_count + 1 WHERE id = {$courseId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_courses`
    }

    jsonResponse([
        'status' => 'success',
        'score' => $score,
        'passed' => $passed,
        'certificate_issued' => $passed,
        'certificate_code' => $certCode,
        'message' => $feedback
    ]);
}

// Helper to call Gemini API (ưu tiên key thật trong .env) + fallback Pollinations
function callOpenAiIntegratedModel($messages, $timeout = 20, $maxOutputTokens = 1600, $allowFallback = true, $jsonResponse = false) { // Hàm Backend xử lý nghiệp vụ: callOpenAiIntegratedModel()
    global $geminiApiKey, $geminiModel;
    if (!empty($geminiApiKey)) {
        $sysText = '';
        $contents = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            $txt = (string)($m['content'] ?? '');
            if ($role === 'system') {
                $sysText .= ($sysText !== '' ? "\n" : '') . $txt;
            } else {
                $contents[] = [
                    'role' => $role === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => $txt]],
                ];
            }
        }
        $payload = [
            'contents' => $contents ?: [['role' => 'user', 'parts' => [['text' => 'Xin chào']]]],
            'generationConfig' => ['temperature' => 0.5, 'maxOutputTokens' => max(256, min(12000, (int)$maxOutputTokens))],
        ];
        if ($jsonResponse) $payload['generationConfig']['responseMimeType'] = 'application/json';
        if ($sysText !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $sysText]]];
        }
        $models = array_values(array_unique([$geminiModel ?: 'gemini-3.5-flash-lite', 'gemini-3.5-flash-lite', 'gemini-flash-lite-latest', 'gemini-flash-latest']));
        foreach ($models as $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($geminiApiKey);
            $ch = curl_init($url); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
            $resp = curl_exec($ch); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && $resp) {
                $d = json_decode($resp, true);
                $text = $d['candidates'][0]['content']['parts'][0]['text'] ?? null;
                if (is_string($text) && trim($text) !== '') return trim($text);
            }
        }
    }

    if (!$allowFallback) return null;

    $payload = [
        'messages' => $messages,
        'model' => 'openai'
    ];
    $ch = curl_init('https://text.pollinations.ai/'); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $resp = curl_exec($ch); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
    $err = curl_error($ch);
    curl_close($ch);

    if (!$err && !empty($resp)) {
        return $resp;
    }
    return null;
}

// Generate quiz questions with Gemini. Never silently substitute a shorter static quiz.
if ($route === '/quizzes/generate-ai' && $method === 'POST') {
    $topicPrompt = trim((string)($body['topic_prompt'] ?? 'Quy tr?nh ph?c v? b?p n??c r?p phim'));
    $courseId = (int)($body['course_id'] ?? 1);
    $questionCount = max(1, min(100, (int)($body['question_count'] ?? 3)));
    if ($topicPrompt === '') jsonResponse(['status' => 'error', 'message' => 'Vui l?ng nh?p ch? ?? ho?c n?i dung c?n t?o c?u h?i.'], 400); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

    // Generate in batches so large custom counts do not get cut off by model output limits.
    $generatedQuestions = [];
    $seenQuestionTexts = [];
    $batchSize = 20;
    while (count($generatedQuestions) < $questionCount) {
        $batchCount = min($batchSize, $questionCount - count($generatedQuestions));
        $existingStems = array_slice(array_column($generatedQuestions, 'question_text'), -20);
        $avoidText = $existingStems ? "\nAvoid repeating these earlier questions: " . implode(' | ', $existingStems) : '';
        $systemPrompt = "You are a Vietnamese multiple-choice quiz author. Create EXACTLY {$batchCount} new, distinct questions based on the topic supplied. Do not invent internal policies when no source is given. Each question must have exactly four options, one correct answer, and a short explanation. Return only JSON: {\"questions\":[{\"question_text\":\"...\",\"options\":[\"...\",\"...\",\"...\",\"...\"],\"correct_answer_index\":0,\"explanation\":\"...\"}]}. The answer index is 0 to 3.";
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => "Create exactly {$batchCount} different questions in Vietnamese. Topic/source: {$topicPrompt}{$avoidText}"]
        ];
        $batchQuestions = [];
        $lastCount = 0;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $raw = callOpenAiIntegratedModel($messages, 60, min(12000, max(4000, $batchCount * 700)), false, true);
            $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim((string)$raw));
            $parsed = json_decode($clean, true);
            if (!is_array($parsed)) {
                if (preg_match('/\{.*\}/s', $clean, $match)) $parsed = json_decode($match[0], true);
                if (!is_array($parsed) && preg_match('/\[.*\]/s', $clean, $match)) $parsed = json_decode($match[0], true);
            }
            $items = is_array($parsed) ? ($parsed['questions'] ?? $parsed['data'] ?? $parsed) : [];
            $valid = [];
            $seenInResponse = $seenQuestionTexts;
            if (is_array($items)) foreach ($items as $item) {
                if (!is_array($item)) continue;
                $text = trim((string)($item['question_text'] ?? $item['questionText'] ?? ''));
                $normalizedText = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
                $normalizedText = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalizedText));
                if ($text === '' || in_array($normalizedText, $seenInResponse, true)) continue;
                $options = $item['options'] ?? [];
                $answer = $item['correct_answer_index'] ?? $item['correctAnswerIndex'] ?? null;
                if (!is_array($options) || count($options) !== 4 || !is_numeric($answer) || (int)$answer < 0 || (int)$answer > 3) continue;
                $options = array_map(static fn($option) => trim((string)$option), array_values($options));
                if (count(array_filter($options, static fn($option) => $option !== '')) !== 4) continue;
                $valid[] = ['question_text' => $text, 'options' => $options, 'correct_answer_index' => (int)$answer, 'explanation' => trim((string)($item['explanation'] ?? ''))];
                $seenInResponse[] = $normalizedText;
            }
            $batchQuestions = array_slice($valid, 0, $batchCount);
            $lastCount = count($batchQuestions);
            if ($lastCount === $batchCount) break;
            $messages[] = ['role' => 'assistant', 'content' => (string)$raw];
            $messages[] = ['role' => 'user', 'content' => "The previous response contained {$lastCount} valid questions. Regenerate exactly {$batchCount} complete, distinct questions and return only the required JSON."];
        }
        if ($lastCount !== $batchCount) {
            $completed = count($generatedQuestions) + $lastCount;
            jsonResponse(['status' => 'error', 'message' => "Gemini generated only {$completed}/{$questionCount} valid questions. The quiz was not saved; please retry or request fewer questions."], 502); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $generatedQuestions = array_merge($generatedQuestions, $batchQuestions);
        foreach ($batchQuestions as $question) {
            $normalizedText = function_exists('mb_strtolower') ? mb_strtolower($question['question_text'], 'UTF-8') : strtolower($question['question_text']);
            $seenQuestionTexts[] = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalizedText));
        }
    }

    if (!empty($body['save_to_db'])) {
        $qTitle = "Ki?m Tra Nghi?p V? AI: " . $topicPrompt;
        $qIns = $pdo->prepare("INSERT INTO ems_quizzes (course_id, title, pass_score, duration_minutes, is_ctkm) VALUES (?, ?, 80, 15, 1)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_quizzes`
        $qIns->execute([$courseId, $qTitle]);
        $newQuizId = $pdo->lastInsertId();
        $itemIns = $pdo->prepare("INSERT INTO ems_quiz_questions (quiz_id, question_text, options, correct_answer_index, explanation) VALUES (?, ?, ?, ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_quiz_questions`
        foreach ($generatedQuestions as $gq) {
            $itemIns->execute([$newQuizId, $gq['question_text'], json_encode($gq['options'], JSON_UNESCAPED_UNICODE), $gq['correct_answer_index'], $gq['explanation']]);
        }
    }

    jsonResponse(['status' => 'success', 'message' => 'Gemini đã tạo đủ câu hỏi thành công.', 'topic' => $topicPrompt, 'ai_powered' => true, 'model' => 'Gemini', 'data' => $generatedQuestions]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// General AI Chatbot Endpoint (Hỏi gì cũng biết như ChatGPT, hoàn toàn tự động 100%)
if ($route === '/ai/chat' && $method === 'POST') {
    $userQuery = trim($body['query'] ?? 'Xin chào');
    $persona = $body['persona'] ?? 'general';
    $role = $body['role'] ?? 'staff';

    $personaDescriptions = [
        'general' => 'Bạn là Siêu Trợ Lý AI Điều Hành Toàn Năng (Aurora Copilot Pro) của Cụm Rạp Chiếu Phim Aurora Cinemas. Bạn thông minh xuất chúng, hiểu biết mọi lĩnh vực như ChatGPT, vừa am hiểu tường tận nghiệp vụ rạp phim, vừa sẵn sàng trả lời bất kỳ câu hỏi nào từ chuyên môn đến đời sống.',
        'concession' => 'Bạn là Chuyên Gia Pha Chế & Vận Hành Quầy Bắp Nước F&B (Concession Master) của Rạp Chiếu Phim Aurora Cinemas.',
        'boxoffice' => 'Bạn là Trưởng Nhóm Bán Vé Box Office & Dịch Vụ Khách Hàng Rạp Phim Aurora Cinemas.',
        'projection' => 'Bạn là Kỹ Sư Trưởng Phòng Chiếu Phim Kỹ Thuật Số Laser 4K, IMAX & Dolby Atmos.',
        'hr' => 'Bạn là Cố Vấn Nhân Sự, Phân Ca Làm Việc & Khảo Thí Đào Tạo Rạp Phim Aurora Cinemas.'
    ];

    $personaPrompt = $personaDescriptions[$persona] ?? $personaDescriptions['general'];

    $systemInstruction = "{$personaPrompt}
Bạn đang trò chuyện với: " . ($role === 'manager' ? 'Quản lý Rạp Phim' : 'Nhân viên Cụm Rạp') . ".
Quy tắc trả lời:
- Luôn trả lời bằng tiếng Việt lịch sự, thân thiện, thông thái và chuẩn xác 100%.
- Định dạng Markdown đẹp mắt: dùng gạch đầu dòng, in đậm các điểm mấu chốt, dùng biểu tượng cảm xúc (emoji) trực quan.
- Có thể giải đáp mọi chủ đề như ChatGPT (từ quy trình nghiệp vụ rạp, kỹ thuật, tình huống khẩn cấp, cho đến giải toán, viết code, tư vấn đời sống, kỹ năng mềm...).";

    $messages = [
        ['role' => 'system', 'content' => $systemInstruction],
        ['role' => 'user', 'content' => $userQuery]
    ];

    $aiReply = callOpenAiIntegratedModel($messages, 15);

    if (!$aiReply) {
        $aiReply = "Tôi đã ghi nhận câu hỏi của bạn về: \"{$userQuery}\". Hiện tại hệ thống đang kết nối dữ liệu SOP rạp phim. Bạn có thể kiểm tra thêm tài liệu tại mục Khóa Học Nghiệp Vụ hoặc gửi lại câu hỏi nhé!";
    }

    jsonResponse([
        'status' => 'success',
        'reply' => $aiReply,
        'model' => 'OpenAI GPT-4o Integrated Engine'
    ]);
}

// ------------------------------------------------------------------------------
// UC07: ELECTRONIC CERTIFICATES
// ------------------------------------------------------------------------------
if ($route === '/certificates' && $method === 'GET') {
    $rawUserId = $_GET['user_id'] ?? null;
    $userId = $rawUserId ? (int)str_replace('usr-', '', $rawUserId) : null;

    $sql = "SELECT cert.id, cert.certificate_code, cert.issued_at, cert.score, cert.qr_code_url, u.id as user_id, u.name as user_name, COALESCE(NULLIF(u.phone, ''), u.staff_code) as user_staff_code, u.phone as user_phone, c.id as course_id, c.title as course_title FROM ems_certificates cert JOIN ems_users u ON cert.user_id = u.id JOIN ems_courses c ON cert.course_id = c.id WHERE 1=1";
    $params = [];
    if ($userId) {
        $sql .= " AND cert.user_id = ?";
        $params[] = $userId;
    }
    $sql .= " ORDER BY cert.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $certs = $stmt->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($certs),
        'data' => $certs
    ]);
}

// Create or Sync Certificate (UC07)
if ($route === '/certificates' && $method === 'POST') {
    $rawUserId = $body['user_id'] ?? 2;
    $userId = is_string($rawUserId) ? (int)str_replace('usr-', '', $rawUserId) : (int)$rawUserId;
    if ($userId <= 0) $userId = 2;

    $rawCourseId = $body['course_id'] ?? 1;
    $courseId = is_string($rawCourseId) ? (int)str_replace('crs-', '', $rawCourseId) : (int)$rawCourseId;
    if ($courseId <= 0) $courseId = 1;

    $certCode = !empty($body['certificate_code']) ? trim($body['certificate_code']) : ('AURORA-CERT-2026-' . rand(10000, 99999));
    $score = (int)($body['score'] ?? 95);
    $issuedAt = !empty($body['issued_at']) ? $body['issued_at'] : date('Y-m-d');
    $qrCode = !empty($body['qr_code_url']) ? $body['qr_code_url'] : ("https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=" . urlencode($certCode));

    // Check if certificate exists with certCode or (user_id, course_id)
    $chk = $pdo->prepare("SELECT id FROM ems_certificates WHERE certificate_code = ? OR (user_id = ? AND course_id = ?) LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_certificates`
    $chk->execute([$certCode, $userId, $courseId]);
    $existing = $chk->fetch();

    if ($existing) {
        $upd = $pdo->prepare("UPDATE ems_certificates SET user_id = ?, course_id = ?, score = ?, issued_at = ?, qr_code_url = ?, certificate_code = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_certificates`
        $upd->execute([$userId, $courseId, $score, $issuedAt, $qrCode, $certCode, $existing['id']]);
        $certId = (int)$existing['id'];
    } else {
        $ins = $pdo->prepare("INSERT INTO ems_certificates (user_id, course_id, certificate_code, issued_at, score, qr_code_url) VALUES (?, ?, ?, ?, ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_certificates`
        $ins->execute([$userId, $courseId, $certCode, $issuedAt, $score, $qrCode]);
        $certId = (int)$pdo->lastInsertId();
    }

    // Increment completed_count of course
    $pdo->query("UPDATE ems_courses SET completed_count = completed_count + 1 WHERE id = {$courseId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_courses`

    jsonResponse([
        'status' => 'success',
        'message' => 'Lưu và phát hành chứng chỉ điện tử thành công!',
        'id' => $certId,
        'certificate_code' => $certCode
    ], 201);
}

// ------------------------------------------------------------------------------
// UC09, UC10, UC11: SHIFTS & WORK SCHEDULES (ĐĂNG KÝ NGUYỆN VỌNG & XẾP LỊCH AI)
// ------------------------------------------------------------------------------
if ($route === '/shifts' && $method === 'GET') {
    $stmt = $pdo->query("SELECT * FROM ems_shifts ORDER BY id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shifts`
    $shifts = $stmt->fetchAll();
    jsonResponse(['status' => 'success', 'data' => $shifts]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// 1. Lấy danh sách nguyện vọng đăng ký ca (UC09, UC11)
if ($route === '/shifts/registrations' && $method === 'GET') {
    $userId = $_GET['user_id'] ?? null;
    $date = $_GET['date'] ?? null;
    $status = $_GET['status'] ?? null;

    $sql = "SELECT sr.id, sr.user_id, sr.shift_id, sr.date, sr.status, sr.created_at,
                   u.name as user_name, u.staff_code, u.department, u.avatar as user_avatar,
                   s.name as shift_name, s.code as shift_code, s.start_time, s.end_time, s.color as shift_color
            FROM ems_shift_registrations sr
            JOIN ems_users u ON sr.user_id = u.id
            JOIN ems_shifts s ON sr.shift_id = s.id
            WHERE 1=1";
    $params = [];

    if ($userId) {
        $sql .= " AND sr.user_id = ?";
        $params[] = $userId;
    }
    if ($date) {
        $sql .= " AND sr.date = ?";
        $params[] = $date;
    }
    if ($status) {
        $sql .= " AND sr.status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY sr.date ASC, sr.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $regs = $stmt->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($regs),
        'data' => $regs
    ]);
}

// 2. Nhân viên Đăng ký ca làm việc (UC09)
if ($route === '/shifts/register' && $method === 'POST') {
    $userId = (int)($body['user_id'] ?? 2);
    $shiftId = (int)($body['shift_id'] ?? 1);
    $date = $body['date'] ?? date('Y-m-d', strtotime('+1 day'));
    $force = !empty($body['force_override']);

    // Quy định: Chỉ mở cổng đăng ký từ Thứ 3 đến Thứ 5 hàng tuần
    $dayOfWeek = (int)date('w'); // 0: CN, 1: T2, 2: T3, 3: T4, 4: T5, 5: T6, 6: T7
    if (!$force && ($dayOfWeek < 2 || $dayOfWeek > 4)) {
        jsonResponse([
            'status' => 'error',
            'message' => 'Cổng đăng ký ca làm việc đã đóng! Nhân viên chỉ được phép đăng ký từ Thứ 3 đến hết Thứ 5 hàng tuần để Quản lý chốt lịch tuần.'
        ], 403);
    }

    // Kiểm tra xem đã đăng ký chưa
    $chk = $pdo->prepare("SELECT id, status FROM ems_shift_registrations WHERE user_id = ? AND shift_id = ? AND date = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_registrations`
    $chk->execute([$userId, $shiftId, $date]);
    $existing = $chk->fetch();

    if ($existing) {
        jsonResponse([
            'status' => 'success',
            'message' => 'Bạn đã đăng ký ca làm việc này từ trước.',
            'id' => (int)$existing['id'],
            'registration_status' => $existing['status']
        ]);
    }

    $stmt = $pdo->prepare("INSERT INTO ems_shift_registrations (user_id, shift_id, date, status) VALUES (?, ?, ?, 'pending')"); // Thêm bản ghi mới (INSERT) vào bảng `ems_shift_registrations`
    $stmt->execute([$userId, $shiftId, $date]);
    $newId = (int)$pdo->lastInsertId();

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã ghi nhận nguyện vọng đăng ký ca làm việc thành công! Hệ thống đang chờ Quản lý & AI phê duyệt xếp ca.',
        'id' => $newId,
        'registration_status' => 'pending'
    ], 201);
}

// 3. Nhân viên Hủy nguyện vọng đăng ký ca (UC09)
if ($route === '/shifts/register/cancel' && $method === 'POST') {
    $userId = (int)($body['user_id'] ?? 2);
    $shiftId = (int)($body['shift_id'] ?? 1);
    $date = $body['date'] ?? '';
    $force = !empty($body['force_override']);

    // Quy định: Sau Thứ 5 không được hủy/chỉnh sửa
    $dayOfWeek = (int)date('w');
    if (!$force && ($dayOfWeek < 2 || $dayOfWeek > 4)) {
        jsonResponse([
            'status' => 'error',
            'message' => 'Cổng đăng ký ca làm việc đã đóng! Sau Thứ 5 hàng tuần, nhân viên không thể thay đổi hoặc hủy ca đã đăng ký.'
        ], 403);
    }

    $stmt = $pdo->prepare("DELETE FROM ems_shift_registrations WHERE user_id = ? AND shift_id = ? AND date = ? AND status = 'pending'"); // Xóa bản ghi (DELETE) khỏi bảng `ems_shift_registrations`
    $stmt->execute([$userId, $shiftId, $date]);
    $deleted = $stmt->rowCount();

    jsonResponse([
        'status' => 'success',
        'message' => $deleted > 0 ? 'Đã hủy nguyện vọng ca làm việc thành công!' : 'Không tìm thấy nguyện vọng đăng ký phù hợp để hủy.',
        'deleted_count' => $deleted
    ]);
}

// Hủy đăng ký theo ID
if (preg_match('#^/shifts/registrations/([0-9]+)$#', $route, $matches) && $method === 'DELETE') {
    $regId = (int)$matches[1];
    $stmt = $pdo->prepare("DELETE FROM ems_shift_registrations WHERE id = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_shift_registrations`
    $stmt->execute([$regId]);

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã xóa nguyện vọng đăng ký ca thành công!'
    ]);
}

// 3.1. Quản lý Duyệt từng Nguyện vọng Đăng ký ca (Approve Single Registration)
if (preg_match('#^/shifts/registrations/([0-9]+)/approve$#', $route, $matches) && $method === 'POST') {
    $regId = (int)$matches[1];
    $location = $body['location'] ?? null;
    $managerName = $body['manager_name'] ?? 'Phạm Thu Hương (Quản lý Đào tạo)';

    // Tìm thông tin đăng ký ca
    $stmt = $pdo->prepare("SELECT sr.*, u.name as user_name, u.department, s.name as shift_name FROM ems_shift_registrations sr JOIN ems_users u ON sr.user_id = u.id JOIN ems_shifts s ON sr.shift_id = s.id WHERE sr.id = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_registrations`
    $stmt->execute([$regId]);
    $reg = $stmt->fetch();

    if (!$reg) {
        jsonResponse(['status' => 'error', 'message' => 'Không tìm thấy nguyện vọng đăng ký ca này.'], 404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    // Cập nhật trạng thái thành approved
    $upd = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'approved' WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`
    $upd->execute([$regId]);

    // Gán vị trí trực rạp theo bộ phận nếu chưa có
    if (!$location) {
        if (str_contains($reg['department'], 'Bắp') || str_contains($reg['department'], 'Concession')) {
            $location = 'Cụm Rạp 1 - Quầy Bắp Nước Concession';
        } elseif (str_contains($reg['department'], 'Vé')) {
            $location = 'Cụm Rạp 1 - Quầy Vé Box Office';
        } elseif (str_contains($reg['department'], 'Kỹ thuật')) {
            $location = 'Phòng Máy Chiếu & Kỹ Thuật IMAX';
        } else {
            $location = 'Soát Vé & Điều Phối Phòng Chiếu 1-4';
        }
    }

    // Đưa vào bảng work_schedules (Lịch làm việc chính thức)
    // Xóa lịch cũ của user trong ngày này nếu có
    $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE user_id = ? AND date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
    $del->execute([$reg['user_id'], $reg['date']]);

    $ins = $pdo->prepare("INSERT INTO ems_work_schedules (user_id, shift_id, date, location, status, assigned_by) VALUES (?, ?, ?, ?, 'assigned', ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_work_schedules`
    $ins->execute([$reg['user_id'], $reg['shift_id'], $reg['date'], $location, $managerName]);

    jsonResponse([
        'status' => 'success',
        'message' => "Đã duyệt nguyện vọng ca {$reg['shift_name']} ngày {$reg['date']} của {$reg['user_name']} thành công!",
        'registration_id' => $regId,
        'user_name' => $reg['user_name'],
        'date' => $reg['date'],
        'shift_name' => $reg['shift_name'],
        'location' => $location
    ]);
}

// 3.2. Quản lý Từ chối Nguyện vọng Đăng ký ca (Reject Single Registration)
if (preg_match('#^/shifts/registrations/([0-9]+)/reject$#', $route, $matches) && $method === 'POST') {
    $regId = (int)$matches[1];
    $reason = $body['reason'] ?? 'Ca trực đã đủ định biên nhân sự theo quy định rạp.';

    $stmt = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'rejected' WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`
    $stmt->execute([$regId]);

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã từ chối nguyện vọng đăng ký ca làm việc này.'
    ]);
}

// 3.3. Quản lý Duyệt toàn bộ Nguyện vọng Đang Chờ (Approve All Pending Registrations)
if ($route === '/shifts/registrations/approve-all' && $method === 'POST') {
    $targetDate = $body['date'] ?? null;
    $managerName = $body['manager_name'] ?? 'Phạm Thu Hương (Quản lý Đào tạo & Nhân sự)';

    $sql = "SELECT sr.*, u.name as user_name, u.department, s.name as shift_name 
            FROM ems_shift_registrations sr 
            JOIN ems_users u ON sr.user_id = u.id 
            JOIN ems_shifts s ON sr.shift_id = s.id 
            WHERE sr.status = 'pending'";
    $params = [];
    if ($targetDate) {
        $sql .= " AND sr.date = ?";
        $params[] = $targetDate;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $pendingList = $stmt->fetchAll();

    $approvedCount = 0;
    foreach ($pendingList as $p) {
        // Cập nhật approved
        $pdo->prepare("UPDATE ems_shift_registrations SET status = 'approved' WHERE id = ?")->execute([$p['id']]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`

        // Vị trí rạp
        $loc = 'Cụm Rạp 1 - Quầy Vé Box Office';
        if (str_contains($p['department'], 'Bắp')) $loc = 'Cụm Rạp 1 - Quầy Bắp Nước Concession';
        elseif (str_contains($p['department'], 'Kỹ thuật')) $loc = 'Phòng Máy Chiếu & Kỹ Thuật IMAX';
        elseif (str_contains($p['department'], 'Vé')) $loc = 'Cụm Rạp 1 - Quầy Vé Box Office';

        // Ghi vào work_schedules
        $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE user_id = ? AND date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
        $del->execute([$p['user_id'], $p['date']]);

        $ins = $pdo->prepare("INSERT INTO ems_work_schedules (user_id, shift_id, date, location, status, assigned_by) VALUES (?, ?, ?, ?, 'assigned', ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_work_schedules`
        $ins->execute([$p['user_id'], $p['shift_id'], $p['date'], $loc, $managerName]);
        $approvedCount++;
    }

    jsonResponse([
        'status' => 'success',
        'message' => "Đã duyệt nhanh toàn bộ {$approvedCount} nguyện vọng đăng ký ca làm việc thành công!",
        'approved_count' => $approvedCount
    ]);
}

// 4. Lấy Lịch làm việc chính thức (UC10, UC11)
if ($route === '/schedules' && $method === 'GET') {
    $userId = $_GET['user_id'] ?? null;
    $date = $_GET['date'] ?? null;

    $sql = "SELECT ws.id, ws.date, ws.location, ws.status, ws.assigned_by,
                   u.id as user_id, u.name as user_name, u.staff_code, u.department, u.avatar as user_avatar,
                   s.id as shift_id, s.name as shift_name, s.code as shift_code, s.start_time, s.end_time, s.color as shift_color
            FROM ems_work_schedules ws
            JOIN ems_users u ON ws.user_id = u.id
            JOIN ems_shifts s ON ws.shift_id = s.id
            WHERE 1=1";
    $params = [];

    if ($userId) {
        $sql .= " AND ws.user_id = ?";
        $params[] = $userId;
    }
    if ($date) {
        $sql .= " AND ws.date = ?";
        $params[] = $date;
    }
    $sql .= " ORDER BY ws.date DESC, ws.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $schedules = $stmt->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($schedules),
        'data' => $schedules
    ]);
}

// 5. AI Auto Scheduler - Xếp ca tự động KẾT NỐI CHẶT CHẼ với Nguyện Vọng Đăng Ký (UC09 -> UC11)
// Hỗ trợ xếp 1 ngày hoặc cả tuần (dates array), kèm Seed xoay tua để mỗi lần bấm phân công lại sẽ đổi phương án mới
if ($route === '/shifts/auto-schedule' && $method === 'POST') {
    $datesInput = $body['dates'] ?? null;
    $targetDateInput = $body['date'] ?? null;

    if (!empty($datesInput) && is_array($datesInput)) {
        $datesToSchedule = $datesInput;
    } elseif (!empty($targetDateInput)) {
        $datesToSchedule = [$targetDateInput];
    } else {
        $datesToSchedule = [date('Y-m-d', strtotime('+1 day'))];
    }

    $seed = (int)($body['seed'] ?? ($body['iteration'] ?? time()));

    $users = $pdo->query("SELECT id, name, staff_code, department FROM ems_users WHERE role = 'staff' AND status = 'active' ORDER BY id ASC")->fetchAll(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
    $shifts = $pdo->query("SELECT id, name, code FROM ems_shifts ORDER BY id ASC")->fetchAll(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shifts`
    $shiftsById = [];
    foreach ($shifts as $s) {
        $shiftsById[$s['id']] = $s;
    }

    $departmentLocationMap = [
        'Vé & Chăm sóc Khách hàng' => [
            'Cụm Rạp 1 - Quầy Vé Box Office',
            'Quầy Vé Tầng 2 & Khách Đoàn',
            'Quầy Chăm Sóc Khách Hàng VIP'
        ],
        'Bắp nước & Quầy Concession' => [
            'Cụm Rạp 1 - Quầy Bắp Nước Concession',
            'Quầy Bắp Nước Tầng 2',
            'Quầy Popcorn & Pha Chế Nhanh'
        ],
        'Kỹ thuật Phim & Âm thanh' => [
            'Phòng Máy Chiếu & Kỹ Thuật IMAX',
            'Phòng Điều Khiển Âm Thanh Dolby Atmos',
            'Kỹ Thuật Máy Chiếu Laser 1-4'
        ],
    ];
    $defaultLocations = [
        'Cụm Rạp 1 - Quầy Vé Box Office',
        'Cụm Rạp 1 - Quầy Bắp Nước Concession',
        'Soát Vé & Điều Phối Phòng Chiếu 1-4',
        'Phòng Máy Chiếu & Kỹ Thuật IMAX'
    ];

    $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
    $ins = $pdo->prepare("INSERT INTO ems_work_schedules (user_id, shift_id, date, location, status, assigned_by) VALUES (?, ?, ?, ?, 'assigned', ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_work_schedules`
    $updApproved = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'approved' WHERE user_id = ? AND shift_id = ? AND date = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`
    $updRejected = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'rejected' WHERE user_id = ? AND shift_id != ? AND date = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`

    $allCreatedSchedules = [];
    $totalMatchedCount = 0;
    $totalRegistrationsFound = 0;

    // Lưu ca của ngày trước đó để tránh xếp ca Đêm hôm nay -> ca Sáng ngày mai
    $lastDayShifts = [];

    foreach ($datesToSchedule as $dayIndex => $targetDate) {
        // Lấy toàn bộ nguyện vọng đăng ký vào ngày này
        $regStmt = $pdo->prepare("SELECT user_id, shift_id FROM ems_shift_registrations WHERE date = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_registrations`
        $regStmt->execute([$targetDate]);
        $registrations = $regStmt->fetchAll();

        $userPreferences = [];
        foreach ($registrations as $r) {
            $uid = (int)$r['user_id'];
            if (!isset($userPreferences[$uid])) $userPreferences[$uid] = [];
            $userPreferences[$uid][] = (int)$r['shift_id'];
        }
        $totalRegistrationsFound += count($userPreferences);

        // Xóa lịch cũ của ngày này để phân bổ lại
        $del->execute([$targetDate]);

        // Xoay tua thứ tự nhân viên theo seed và dayIndex để mỗi lần chạy hoặc mỗi ngày có sự luân phiên công bằng
        $userCount = max(1, count($users));
        $rotationOffset = (abs($seed) + $dayIndex) % $userCount;
        $dayUsers = array_merge(array_slice($users, $rotationOffset), array_slice($users, 0, $rotationOffset));

        $shiftLoad = [];
        foreach ($shifts as $s) {
            $shiftLoad[$s['id']] = 0;
        }

        foreach ($dayUsers as $idx => $u) {
            $uid = (int)$u['id'];
            $chosenShiftId = null;
            $reason = '';

            // Nếu nhân viên có đăng ký nguyện vọng:
            if (isset($userPreferences[$uid]) && count($userPreferences[$uid]) > 0) {
                // Xoay vòng trong danh sách nguyện vọng nếu nhân viên đăng ký nhiều ca hoặc khi bấm tối ưu lại
                $prefList = $userPreferences[$uid];
                $prefIdx = (abs($seed) + $dayIndex) % count($prefList);
                $chosenShiftId = $prefList[$prefIdx];
                $shiftName = $shiftsById[$chosenShiftId]['name'] ?? 'Ca Tiêu Chuẩn';
                $reason = "Khớp nguyện vọng đăng ký của {$u['name']} ({$shiftName})";
                $totalMatchedCount++;
            } else {
                // Nhân viên chưa đăng ký -> AI tự động điều phối cân bằng tải
                // Tìm ca có số người ít nhất hiện tại
                $minLoad = min($shiftLoad);
                $candidateShifts = array_keys(array_filter($shiftLoad, function($v) use ($minLoad) { return $v === $minLoad; }));

                // Quy tắc nghỉ ngơi: nếu hôm qua làm ca Đêm (id 3) thì ưu tiên né ca Sáng (id 1) hôm nay
                $yesterdayShift = $lastDayShifts[$uid] ?? null;
                if ($yesterdayShift === 3 && in_array(2, $candidateShifts)) {
                    $chosenShiftId = 2; // Gán ca Chiều
                } else {
                    $pickIdx = (abs($seed) + $dayIndex + $idx) % count($candidateShifts);
                    $chosenShiftId = $candidateShifts[$pickIdx];
                }

                $shiftName = $shiftsById[$chosenShiftId]['name'] ?? 'Ca Tiêu Chuẩn';
                $reason = "AI tự động phân ca {$shiftName} (Phương án cân bằng tải #" . (abs($seed) % 99 + 1) . ")";
            }

            $shiftLoad[$chosenShiftId]++;
            $lastDayShifts[$uid] = $chosenShiftId;

            // Xác định vị trí phân công, luân chuyển linh hoạt giữa các quầy của bộ phận
            $deptLocs = $departmentLocationMap[$u['department']] ?? $defaultLocations;
            $locIdx = (abs($seed) + $dayIndex + $idx) % count($deptLocs);
            $loc = $deptLocs[$locIdx];

            // Lưu lịch làm việc chính thức
            $assignedBy = 'Smart AI Scheduler (Tự Động)';
            $ins->execute([$uid, $chosenShiftId, $targetDate, $loc, $assignedBy]);
            $scheduleId = (int)$pdo->lastInsertId();

            $updApproved->execute([$uid, $chosenShiftId, $targetDate]);
            $updRejected->execute([$uid, $chosenShiftId, $targetDate]);

            $allCreatedSchedules[] = [
                'id' => $scheduleId,
                'user_id' => $uid,
                'user_name' => $u['name'],
                'staff_code' => $u['staff_code'],
                'shift_id' => $chosenShiftId,
                'shift_name' => $shiftsById[$chosenShiftId]['name'] ?? '',
                'date' => $targetDate,
                'location' => $loc,
                'is_matched_preference' => isset($userPreferences[$uid]),
                'reason' => $reason
            ];
        }
    }

    $totalSlots = count($allCreatedSchedules);
    $satisfactionRate = $totalRegistrationsFound > 0 
        ? round(($totalMatchedCount / $totalRegistrationsFound) * 100) 
        : 100;

    jsonResponse([
        'status' => 'success',
        'message' => count($datesToSchedule) > 1 
            ? "Đã hoàn tất phân ca AI cho toàn bộ " . count($datesToSchedule) . " ngày trong tuần!"
            : "Trợ lý AI đã phân ca tối ưu cho ngày {$datesToSchedule[0]}!",
        'dates' => $datesToSchedule,
        'total_staff' => count($users),
        'total_schedules' => $totalSlots,
        'registrations_found' => $totalRegistrationsFound,
        'matched_preferences' => $totalMatchedCount,
        'satisfaction_rate' => $satisfactionRate . '%',
        'seed_used' => $seed,
        'schedules' => $allCreatedSchedules
    ]);
}

// 5.1. Quản lý Tinh chỉnh / Phân công Thủ công 1 ca làm việc (Manual Assignment / Override)
if ($route === '/schedules/assign' && $method === 'POST') {
    $userId = (int)str_replace('usr-', '', (string)($body['user_id'] ?? 2));
    $shiftId = (int)str_replace('shift-', '', (string)($body['shift_id'] ?? 1));
    $date = $body['date'] ?? date('Y-m-d');
    $location = $body['location'] ?? 'Cụm Rạp 1 - Quầy Vé Box Office';
    $managerName = $body['manager_name'] ?? 'Quản lý Phạm Thu Hương (Đã Tinh Chỉnh Thủ Công)';

    // Xóa lịch cũ của user trong ngày này nếu có (chống trùng ca)
    $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE user_id = ? AND date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
    $del->execute([$userId, $date]);

    if ($shiftId > 0) {
        $ins = $pdo->prepare("INSERT INTO ems_work_schedules (user_id, shift_id, date, location, status, assigned_by) VALUES (?, ?, ?, ?, 'assigned', ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_work_schedules`
        $ins->execute([$userId, $shiftId, $date, $location, $managerName]);
        $newId = (int)$pdo->lastInsertId();

        // Đồng thời cập nhật đăng ký ca thành approved
        $upd = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'approved' WHERE user_id = ? AND shift_id = ? AND date = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`
        $upd->execute([$userId, $shiftId, $date]);

        jsonResponse([
            'status' => 'success',
            'id' => $newId,
            'message' => 'Đã lưu phân công ca làm việc thành công!'
        ]);
    } else {
        // Cho nghỉ ca ngày này
        jsonResponse([
            'status' => 'success',
            'message' => 'Đã chuyển nhân sự sang trạng thái Nghỉ ca trong ngày này!'
        ]);
    }
}

// 5.2. Quản lý Hủy / Xóa 1 ca phân công
if ($route === '/schedules/delete' && $method === 'POST') {
    $userId = (int)str_replace('usr-', '', (string)($body['user_id'] ?? 2));
    $date = $body['date'] ?? null;
    $id = isset($body['id']) ? (int)str_replace('sch-', '', (string)$body['id']) : null;

    if ($id) {
        $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE id = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
        $del->execute([$id]);
    } elseif ($date && $userId) {
        $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE user_id = ? AND date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
        $del->execute([$userId, $date]);
    }

    jsonResponse(['status' => 'success', 'message' => 'Đã hủy ca phân công!']); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// 6. Quản lý Xuất bản / Lưu Lịch làm việc Chính thức (UC11 -> UC10)
if ($route === '/schedules/publish' && $method === 'POST') {
    $schedules = $body['schedules'] ?? [];
    $targetDate = $body['date'] ?? null;
    $replaceDates = isset($body['replace_dates']) && is_array($body['replace_dates']) ? $body['replace_dates'] : [];
    $managerName = $body['manager_name'] ?? 'Phạm Thu Hương (Quản lý Đào tạo & Nhân sự)';

    if (!empty($replaceDates)) {
        $delDate = $pdo->prepare("DELETE FROM ems_work_schedules WHERE date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
        foreach ($replaceDates as $rd) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$rd)) {
                $delDate->execute([(string)$rd]);
            }
        }
    } elseif ($targetDate) {
        $del = $pdo->prepare("DELETE FROM ems_work_schedules WHERE date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
        $del->execute([$targetDate]);
    }

    if (!empty($schedules) && is_array($schedules)) {
        $ins = $pdo->prepare("INSERT INTO ems_work_schedules (user_id, shift_id, date, location, status, assigned_by) VALUES (?, ?, ?, ?, 'assigned', ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_work_schedules`
        $updApproved = $pdo->prepare("UPDATE ems_shift_registrations SET status = 'approved' WHERE user_id = ? AND shift_id = ? AND date = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_shift_registrations`

        foreach ($schedules as $s) {
            $uid = (int)($s['user_id'] ?? str_replace('usr-', '', $s['userId'] ?? '2'));
            $shiftId = (int)($s['shift_id'] ?? str_replace('shift-', '', $s['shiftId'] ?? '1'));
            $sDate = $s['date'] ?? $targetDate ?? date('Y-m-d');
            $loc = $s['location'] ?? 'Cụm Rạp 1 - Quầy Vé';

            // Xóa lịch cũ trùng ngày của user nếu chưa xóa theo targetDate/replace_dates
            if (!$targetDate && empty($replaceDates)) {
                $delUser = $pdo->prepare("DELETE FROM ems_work_schedules WHERE user_id = ? AND date = ?"); // Xóa bản ghi (DELETE) khỏi bảng `ems_work_schedules`
                $delUser->execute([$uid, $sDate]);
            }

            $ins->execute([$uid, $shiftId, $sDate, $loc, $managerName]);
            $updApproved->execute([$uid, $shiftId, $sDate]);
        }
    }

    jsonResponse([
        'status' => 'success',
        'message' => "Lịch làm việc đã được xuất bản chính thức tới toàn bộ nhân viên rạp!",
        'published_count' => count($schedules)
    ]);
}

// ------------------------------------------------------------------------------
// UC12: ATTENDANCE TRACKING (Chấm công & Nhật ký)
// ------------------------------------------------------------------------------
if ($route === '/attendances' && $method === 'GET') {
    $sql = "SELECT a.id, a.date, a.check_in, a.check_out, a.status, a.hours_worked, a.note, u.id as user_id, u.name as user_name, u.staff_code FROM ems_attendances a JOIN ems_users u ON a.user_id = u.id ORDER BY a.date DESC, a.id DESC";
    $attendances = $pdo->query($sql)->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($attendances),
        'data' => $attendances
    ]);
}

if ($route === '/attendances' && $method === 'POST') {
    $rawUserId = $body['user_id'] ?? 2;
    $userId = (int)str_replace('usr-', '', (string)$rawUserId);
    if ($userId <= 0) $userId = 2;
    $date = $body['date'] ?? date('Y-m-d');
    $checkIn = !empty($body['check_in']) ? $body['check_in'] : null;
    $checkOut = !empty($body['check_out']) ? $body['check_out'] : null;
    $status = in_array($body['status'] ?? '', ['on_time', 'late', 'early_leave', 'absent']) ? $body['status'] : 'on_time';
    $hoursWorked = (float)($body['hours_worked'] ?? 8.0);
    $note = $body['note'] ?? '';

    // Check if record exists for this user and date
    $stmt = $pdo->prepare("SELECT id FROM ems_attendances WHERE user_id = ? AND date = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
    $stmt->execute([$userId, $date]);
    $existing = $stmt->fetch();

    if ($existing) {
        $up = $pdo->prepare("UPDATE ems_attendances SET check_in = COALESCE(?, check_in), check_out = ?, status = ?, hours_worked = ?, note = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_attendances`
        $up->execute([$checkIn, $checkOut, $status, $hoursWorked, $note, $existing['id']]);
        $recordId = $existing['id'];
    } else {
        $ins = $pdo->prepare("INSERT INTO ems_attendances (user_id, date, check_in, check_out, status, hours_worked, note) VALUES (?, ?, ?, ?, ?, ?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_attendances`
        $ins->execute([$userId, $date, $checkIn, $checkOut, $status, $hoursWorked, $note]);
        $recordId = $pdo->lastInsertId();
    }

    jsonResponse([
        'status' => 'success',
        'message' => 'Lưu dữ liệu chấm công thành công',
        'id' => $recordId
    ], 200);
}

if ($route === '/attendances/check-in' && $method === 'POST') {
    $userId = (int)($body['user_id'] ?? 2);
    $time = date('H:i:s');
    $date = date('Y-m-d');

    // Check if record exists for today
    $stmt = $pdo->prepare("SELECT id, check_in FROM ems_attendances WHERE user_id = ? AND date = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
    $stmt->execute([$userId, $date]);
    $existing = $stmt->fetch();

    if ($existing) {
        $up = $pdo->prepare("UPDATE ems_attendances SET check_out = ?, hours_worked = 8.0 WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_attendances`
        $up->execute([$time, $existing['id']]);
        jsonResponse([
            'status' => 'success',
            'action' => 'check_out',
            'message' => "Điểm danh Check-Out ca làm thành công lúc {$time}!"
        ]);
    } else {
        $ins = $pdo->prepare("INSERT INTO ems_attendances (user_id, date, check_in, status, hours_worked) VALUES (?, ?, ?, 'on_time', 8.0)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_attendances`
        $ins->execute([$userId, $date, $time]);
        jsonResponse([
            'status' => 'success',
            'action' => 'check_in',
            'message' => "Điểm danh Check-In bắt đầu ca làm việc thành công lúc {$time}!"
        ], 201);
    }
}


// ------------------------------------------------------------------------------
// UC13: ATTENDANCE EXCEPTIONS (Xử lý giải trình đi muộn, đơn nghỉ phép, đổi ca)
// ------------------------------------------------------------------------------
if ($route === '/attendance-exceptions' && $method === 'GET') {
    $sql = "SELECT ae.*, u.name as user_name, u.staff_code FROM ems_attendance_exceptions ae JOIN ems_users u ON ae.user_id = u.id ORDER BY ae.id DESC";
    $exceptions = $pdo->query($sql)->fetchAll();

    jsonResponse([
        'status' => 'success',
        'count' => count($exceptions),
        'data' => $exceptions
    ]);
}

if ($route === '/attendance-exceptions' && $method === 'POST') {
    $userId = (int)($body['user_id'] ?? 2);
    $type = $body['type'] ?? 'late_justification';
    $typeTitle = $body['type_title'] ?? 'Giải trình Đi Muộn';
    $reason = trim($body['reason'] ?? 'Giải trình sự cố phát sinh');
    $targetDate = $body['target_date'] ?? date('Y-m-d');
    $proof = $body['proof_image'] ?? null;

    $stmt = $pdo->prepare("INSERT INTO ems_attendance_exceptions (user_id, type, type_title, reason, target_date, proof_image, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')"); // Thêm bản ghi mới (INSERT) vào bảng `ems_attendance_exceptions`
    $stmt->execute([$userId, $type, $typeTitle, $reason, $targetDate, $proof]);

    jsonResponse([
        'status' => 'success',
        'message' => 'Đã gửi đơn giải trình / yêu cầu chấm công tới Quản lý Đào tạo!',
        'id' => $pdo->lastInsertId()
    ], 201);
}

// Approve or Reject exception
if (preg_match('#^/attendance-exceptions/([0-9]+)/action$#', $route, $matches) && $method === 'POST') {
    $id = (int)$matches[1];
    $action = $body['action'] ?? 'approved'; // 'approved' or 'rejected'
    $reviewer = $body['reviewer'] ?? 'Phạm Thu Hương (Manager)';
    $comment = $body['comment'] ?? ($action === 'approved' ? 'Chấp thuận đơn.' : 'Từ chối đơn.');

    $stmt = $pdo->prepare("UPDATE ems_attendance_exceptions SET status = ?, reviewed_by = ?, review_comment = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_attendance_exceptions`
    $stmt->execute([$action, $reviewer, $comment, $id]);

    jsonResponse([
        'status' => 'success',
        'message' => ($action === 'approved' ? 'Đã phê duyệt' : 'Đã từ chối') . ' đơn xử lý chấm công thành công!'
    ]);
}

// ------------------------------------------------------------------------------
// PAYROLL SYNC (EMS MANAGER <-> AURORA_DB <-> TMS ACCOUNTING)
// ------------------------------------------------------------------------------
function emsEnsureMonthlyPayrollsTable($pdo) { // Hàm Backend xử lý nghiệp vụ: emsEnsureMonthlyPayrollsTable()
    $pdo->exec("CREATE TABLE IF NOT EXISTS ems_monthly_payrolls (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        month_key VARCHAR(7) NOT NULL,
        user_id VARCHAR(64) NOT NULL,
        staff_code VARCHAR(40) NOT NULL DEFAULT '',
        user_name VARCHAR(160) NOT NULL DEFAULT '',
        department VARCHAR(120) NOT NULL DEFAULT '',
        total_shifts INT NOT NULL DEFAULT 0,
        total_hours DECIMAL(8,1) NOT NULL DEFAULT 0,
        hourly_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        base_wage DECIMAL(14,2) NOT NULL DEFAULT 0,
        premium_and_ot DECIMAL(14,2) NOT NULL DEFAULT 0,
        allowances_and_bonuses DECIMAL(14,2) NOT NULL DEFAULT 0,
        total_penalties DECIMAL(14,2) NOT NULL DEFAULT 0,
        manual_bonus DECIMAL(14,2) NOT NULL DEFAULT 0,
        manual_deduction DECIMAL(14,2) NOT NULL DEFAULT 0,
        net_wage DECIMAL(14,2) NOT NULL DEFAULT 0,
        status VARCHAR(24) NOT NULL DEFAULT 'draft',
        submitted_by VARCHAR(140) NULL,
        submitted_at DATETIME NULL,
        paid_by VARCHAR(140) NULL,
        paid_at DATETIME NULL,
        payment_note VARCHAR(255) NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_ems_payroll_month_user (month_key, user_id),
        KEY idx_ems_payroll_month_status (month_key, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if ($route === '/payrolls' && $method === 'GET') {
    emsEnsureMonthlyPayrollsTable($pdo);
    emsEnsureUserBankColumns($pdo);
    $month = isset($_GET['month']) ? trim((string)$_GET['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $stmt = $pdo->prepare("SELECT * FROM ems_monthly_payrolls WHERE month_key = ? ORDER BY user_name ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
    $stmt->execute([$month]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $usersById = [];
    $usersByCode = [];
    try {
        foreach ($pdo->query("SELECT id, staff_code, phone, bank_name, bank_account_no, bank_account_name FROM ems_users")->fetchAll(PDO::FETCH_ASSOC) as $u) { // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            $usersById[(string)(int)$u['id']] = $u;
            if (!empty($u['staff_code'])) $usersByCode[trim((string)$u['staff_code'])] = $u;
            if (!empty($u['phone'])) $usersByCode[trim((string)$u['phone'])] = $u;
        }
    } catch (\Throwable $e) {}

    foreach ($rows as &$r) {
        $rawUid = preg_replace('/^usr-/', '', trim((string)($r['user_id'] ?? '')));
        $sc = trim((string)($r['staff_code'] ?? ''));
        $mu = ($rawUid !== '' && isset($usersById[$rawUid]))
            ? $usersById[$rawUid]
            : (($sc !== '' && isset($usersByCode[$sc])) ? $usersByCode[$sc] : null);
        $r['bank_name'] = ($mu && !empty($mu['bank_name'])) ? $mu['bank_name'] : 'MB Bank';
        $r['bank_account_no'] = $mu ? (string)($mu['bank_account_no'] ?? '') : '';
        $r['bank_account_name'] = $mu ? (string)($mu['bank_account_name'] ?? '') : '';
    }
    unset($r);

    jsonResponse(['status' => 'success', 'month' => $month, 'data' => $rows]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/payrolls/sync' && $method === 'POST') {
    try {
        emsEnsureMonthlyPayrollsTable($pdo);
        $month = isset($body['month']) ? trim((string)$body['month']) : date('Y-m');
        $items = isset($body['items']) && is_array($body['items']) ? $body['items'] : [];
        $submittedBy = isset($body['submitted_by']) ? trim((string)$body['submitted_by']) : 'Quản lý EMS';
        if (!preg_match('/^\d{4}-\d{2}$/', $month) || count($items) === 0) {
            jsonResponse(['status' => 'error', 'message' => 'Dữ liệu bảng lương không hợp lệ.'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $now = date('Y-m-d H:i:s');
        $sql = "INSERT INTO ems_monthly_payrolls (
                    month_key, user_id, staff_code, user_name, department,
                    total_shifts, total_hours, hourly_rate, base_wage, premium_and_ot,
                    allowances_and_bonuses, total_penalties, manual_bonus, manual_deduction,
                    net_wage, status, submitted_by, submitted_at, updated_at
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    staff_code = VALUES(staff_code),
                    user_name = VALUES(user_name),
                    department = VALUES(department),
                    total_shifts = VALUES(total_shifts),
                    total_hours = VALUES(total_hours),
                    hourly_rate = VALUES(hourly_rate),
                    base_wage = VALUES(base_wage),
                    premium_and_ot = VALUES(premium_and_ot),
                    allowances_and_bonuses = VALUES(allowances_and_bonuses),
                    total_penalties = VALUES(total_penalties),
                    manual_bonus = VALUES(manual_bonus),
                    manual_deduction = VALUES(manual_deduction),
                    net_wage = VALUES(net_wage),
                    status = CASE WHEN status = 'paid' THEN 'paid' ELSE VALUES(status) END,
                    submitted_by = VALUES(submitted_by),
                    submitted_at = COALESCE(submitted_at, VALUES(submitted_at)),
                    updated_at = VALUES(updated_at)";
        $stmt = $pdo->prepare($sql);
        $count = 0;

        // Chuẩn hóa user_id về id thật trong ems_users (tránh trùng dòng do id tạm trên trình duyệt)
        $dbUsersById = [];
        $dbUsersByCode = [];
        foreach ($pdo->query("SELECT id, name, staff_code, phone FROM ems_users")->fetchAll(PDO::FETCH_ASSOC) as $u) { // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            $dbUsersById[(string)(int)$u['id']] = $u;
            if (!empty($u['staff_code'])) $dbUsersByCode[trim((string)$u['staff_code'])] = $u;
            if (!empty($u['phone'])) $dbUsersByCode[trim((string)$u['phone'])] = $u;
        }
        $cleanupStmt = $pdo->prepare("DELETE FROM ems_monthly_payrolls WHERE month_key = ? AND staff_code = ? AND user_id <> ? AND status <> 'paid'"); // Xóa bản ghi (DELETE) khỏi bảng `ems_monthly_payrolls`
        // Dọn các dòng lương rác từ tài khoản ảo cũ "Nhân Viên (SĐT)" chưa chi trả
        $pdo->prepare("DELETE FROM ems_monthly_payrolls WHERE month_key = ? AND user_name LIKE 'Nhân Viên (%' AND status <> 'paid'")->execute([$month]); // Xóa bản ghi (DELETE) khỏi bảng `ems_monthly_payrolls`
        $processedNet = [];

        foreach ($items as $it) {
            $uid = trim((string)($it['userId'] ?? $it['user_id'] ?? ''));
            if ($uid === '') continue;
            $sc = trim((string)($it['staffCode'] ?? ''));
            $rawUid = preg_replace('/^usr-/', '', $uid);
            $dbUser = isset($dbUsersById[$rawUid]) ? $dbUsersById[$rawUid] : ($sc !== '' && isset($dbUsersByCode[$sc]) ? $dbUsersByCode[$sc] : null);
            $userName = (string)($it['userName'] ?? '');
            if (!$dbUser && preg_match('/^Nhân\s*Viên\s*\(/iu', trim($userName))) {
                continue;
            }
            if ($dbUser) {
                $uid = 'usr-' . (int)$dbUser['id'];
                $sc = trim((string)($dbUser['staff_code'] ?: $dbUser['phone'] ?: $sc));
                if (trim((string)$dbUser['name']) !== '') $userName = (string)$dbUser['name'];
            }
            $status = in_array(($it['status'] ?? 'draft'), ['draft', 'approved', 'paid'], true) ? $it['status'] : 'draft';
            $netCandidate = (float)($it['totalNetWage'] ?? 0);
            if (isset($processedNet[$uid]) && $processedNet[$uid] >= $netCandidate) {
                continue;
            }
            $processedNet[$uid] = $netCandidate;
            $stmt->execute([
                $month,
                $uid,
                $sc,
                $userName,
                (string)($it['department'] ?? ''),
                (int)($it['totalShifts'] ?? 0),
                (float)($it['totalHours'] ?? 0),
                (float)($it['hourlyRate'] ?? 0),
                (float)($it['baseWageTotal'] ?? 0),
                (float)($it['premiumAndOt'] ?? 0),
                (float)($it['totalAllowancesAndBonuses'] ?? 0),
                (float)($it['totalPenalties'] ?? 0),
                (float)($it['manualBonus'] ?? 0),
                (float)($it['manualDeduction'] ?? 0),
                (float)($it['totalNetWage'] ?? 0),
                $status,
                $submittedBy,
                $now,
                $now
            ]);
            if ($sc !== '') {
                $cleanupStmt->execute([$month, $sc, $uid]);
            }
            $count++;
        }
        jsonResponse(['status' => 'success', 'synced' => $count, 'month' => $month]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    } catch (\Throwable $e) {
        jsonResponse(['status' => 'error', 'message' => 'Lỗi đồng bộ bảng lương MySQL: ' . $e->getMessage()], 500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
}

// ------------------------------------------------------------------------------
// MONTHLY SHIFT PLANNER: GATE, AVAILABILITIES & SWAPS (Đồng bộ MySQL aurora_db)
// ------------------------------------------------------------------------------
function emsEnsurePlannerTables($pdo) { // Hàm Backend xử lý nghiệp vụ: emsEnsurePlannerTables()
    $pdo->exec("CREATE TABLE IF NOT EXISTS ems_planner_settings (
        setting_key VARCHAR(64) PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL,
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ems_shift_availabilities (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id VARCHAR(64) NOT NULL,
        user_name VARCHAR(160) NOT NULL DEFAULT '',
        month_key VARCHAR(7) NOT NULL,
        weekly_json TEXT NOT NULL,
        blocked_dates_json TEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_ems_av_user_month (user_id, month_key),
        KEY idx_ems_av_month (month_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ems_shift_swaps (
        id INT AUTO_INCREMENT PRIMARY KEY,
        swap_key VARCHAR(80) NOT NULL UNIQUE,
        schedule_id VARCHAR(120) NOT NULL DEFAULT '',
        date DATE NOT NULL,
        shift_id VARCHAR(32) NOT NULL,
        shift_name VARCHAR(120) NOT NULL DEFAULT '',
        from_user_id VARCHAR(64) NOT NULL,
        from_user_name VARCHAR(160) NOT NULL DEFAULT '',
        reason TEXT NOT NULL,
        candidate_ids_json TEXT NOT NULL,
        declined_ids_json TEXT NOT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'waiting',
        accepted_by_id VARCHAR(64) NULL,
        accepted_by_name VARCHAR(160) NULL,
        escalate_reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        KEY idx_ems_swap_date_status (date, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if ($route === '/planner/gate' && $method === 'GET') {
    emsEnsurePlannerTables($pdo);
    $stmt = $pdo->prepare("SELECT setting_value FROM ems_planner_settings WHERE setting_key = 'registration_gate_status' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_planner_settings`
    $stmt->execute();
    $val = $stmt->fetchColumn();
    $status = $val === 'locked' ? 'locked' : 'open';
    jsonResponse(['status' => 'success', 'gate' => $status]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/planner/gate' && $method === 'POST') {
    emsEnsurePlannerTables($pdo);
    $gate = (($body['gate'] ?? 'open') === 'locked') ? 'locked' : 'open';
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT INTO ems_planner_settings (setting_key, setting_value, updated_at) VALUES ('registration_gate_status', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_planner_settings`
    $stmt->execute([$gate, $now]);
    jsonResponse(['status' => 'success', 'gate' => $gate]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/planner/availabilities' && $method === 'GET') {
    emsEnsurePlannerTables($pdo);
    $rows = $pdo->query("SELECT user_id, user_name, month_key, weekly_json, blocked_dates_json, updated_at FROM ems_shift_availabilities ORDER BY month_key DESC, user_name ASC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_availabilities`
    $data = array_map(function($r) {
        return [
            'userId' => $r['user_id'],
            'userName' => $r['user_name'],
            'month' => $r['month_key'],
            'weekly' => json_decode($r['weekly_json'], true) ?: new \stdClass(),
            'blockedDates' => json_decode($r['blocked_dates_json'], true) ?: [],
            'updatedAt' => $r['updated_at'],
        ];
    }, $rows);
    jsonResponse(['status' => 'success', 'data' => $data]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/planner/availabilities' && $method === 'POST') {
    emsEnsurePlannerTables($pdo);
    $userId = trim((string)($body['userId'] ?? ''));
    $userName = trim((string)($body['userName'] ?? ''));
    $month = trim((string)($body['month'] ?? ''));
    $weekly = $body['weekly'] ?? [];
    $blocked = isset($body['blockedDates']) && is_array($body['blockedDates']) ? $body['blockedDates'] : [];

    if ($userId === '' || !preg_match('/^\d{4}-\d{2}$/', $month)) {
        jsonResponse(['status' => 'error', 'message' => 'Thiếu mã nhân viên hoặc tháng không hợp lệ.'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT INTO ems_shift_availabilities (user_id, user_name, month_key, weekly_json, blocked_dates_json, updated_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            user_name = VALUES(user_name),
            weekly_json = VALUES(weekly_json),
            blocked_dates_json = VALUES(blocked_dates_json),
            updated_at = VALUES(updated_at)");
    $stmt->execute([
        $userId,
        $userName,
        $month,
        json_encode($weekly, JSON_UNESCAPED_UNICODE),
        json_encode(array_values($blocked), JSON_UNESCAPED_UNICODE),
        $now,
    ]);
    jsonResponse(['status' => 'success', 'updatedAt' => $now]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/planner/swaps' && $method === 'GET') {
    emsEnsurePlannerTables($pdo);
    $rows = $pdo->query("SELECT * FROM ems_shift_swaps ORDER BY created_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_swaps`
    $data = array_map(function($r) {
        return [
            'id' => $r['swap_key'],
            'scheduleId' => $r['schedule_id'],
            'date' => $r['date'],
            'shiftId' => $r['shift_id'],
            'shiftName' => $r['shift_name'],
            'fromUserId' => $r['from_user_id'],
            'fromUserName' => $r['from_user_name'],
            'reason' => $r['reason'],
            'candidateIds' => json_decode($r['candidate_ids_json'], true) ?: [],
            'declinedIds' => json_decode($r['declined_ids_json'], true) ?: [],
            'status' => $r['status'],
            'acceptedById' => $r['accepted_by_id'] ?: null,
            'acceptedByName' => $r['accepted_by_name'] ?: null,
            'escalateReason' => $r['escalate_reason'] ?: null,
            'createdAt' => $r['created_at'],
        ];
    }, $rows);
    jsonResponse(['status' => 'success', 'data' => $data]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/planner/swaps' && $method === 'POST') {
    emsEnsurePlannerTables($pdo);
    $swapKey = trim((string)($body['id'] ?? ''));
    $date = trim((string)($body['date'] ?? ''));
    $shiftId = trim((string)($body['shiftId'] ?? ''));
    $fromUserId = trim((string)($body['fromUserId'] ?? ''));
    if ($swapKey === '' || $date === '' || $shiftId === '' || $fromUserId === '') {
        jsonResponse(['status' => 'error', 'message' => 'Thiếu thông tin yêu cầu đổi ca.'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $now = date('Y-m-d H:i:s');
    $createdAt = !empty($body['createdAt']) ? date('Y-m-d H:i:s', strtotime((string)$body['createdAt'])) : $now;
    $status = in_array(($body['status'] ?? 'waiting'), ['waiting', 'accepted', 'escalated', 'cancelled'], true) ? $body['status'] : 'waiting';

    $stmt = $pdo->prepare("INSERT INTO ems_shift_swaps (
            swap_key, schedule_id, date, shift_id, shift_name,
            from_user_id, from_user_name, reason, candidate_ids_json, declined_ids_json,
            status, accepted_by_id, accepted_by_name, escalate_reason, created_at, updated_at
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            candidate_ids_json = VALUES(candidate_ids_json),
            declined_ids_json = VALUES(declined_ids_json),
            status = VALUES(status),
            accepted_by_id = VALUES(accepted_by_id),
            accepted_by_name = VALUES(accepted_by_name),
            escalate_reason = VALUES(escalate_reason),
            updated_at = VALUES(updated_at)");
    $stmt->execute([
        $swapKey,
        (string)($body['scheduleId'] ?? ''),
        $date,
        $shiftId,
        (string)($body['shiftName'] ?? ''),
        $fromUserId,
        (string)($body['fromUserName'] ?? ''),
        (string)($body['reason'] ?? ''),
        json_encode(is_array($body['candidateIds'] ?? null) ? array_values($body['candidateIds']) : [], JSON_UNESCAPED_UNICODE),
        json_encode(is_array($body['declinedIds'] ?? null) ? array_values($body['declinedIds']) : [], JSON_UNESCAPED_UNICODE),
        $status,
        !empty($body['acceptedById']) ? (string)$body['acceptedById'] : null,
        !empty($body['acceptedByName']) ? (string)$body['acceptedByName'] : null,
        !empty($body['escalateReason']) ? (string)$body['escalateReason'] : null,
        $createdAt,
        $now,
    ]);
    jsonResponse(['status' => 'success', 'id' => $swapKey]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// ------------------------------------------------------------------------------
// INTERNAL CHAT MESSAGES (Đồng bộ MySQL aurora_db)
// ------------------------------------------------------------------------------
function emsEnsureChatTable($pdo) { // Hàm Backend xử lý nghiệp vụ: emsEnsureChatTable()
    $pdo->exec("CREATE TABLE IF NOT EXISTS ems_chat_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        msg_key VARCHAR(80) NOT NULL UNIQUE,
        thread_staff_id VARCHAR(64) NOT NULL,
        sender_id VARCHAR(64) NOT NULL,
        sender_name VARCHAR(160) NOT NULL DEFAULT '',
        sender_role VARCHAR(24) NOT NULL DEFAULT 'staff',
        payload_json LONGTEXT NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        KEY idx_ems_chat_thread (thread_staff_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if ($route === '/chat/messages' && $method === 'GET') {
    emsEnsureChatTable($pdo);
    $rows = $pdo->query("SELECT payload_json FROM ems_chat_messages ORDER BY created_at ASC, id ASC LIMIT 500")->fetchAll(PDO::FETCH_COLUMN); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_chat_messages`
    $data = [];
    foreach ($rows as $raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) $data[] = $decoded;
    }
    jsonResponse(['status' => 'success', 'data' => $data]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/chat/messages' && $method === 'POST') {
    emsEnsureChatTable($pdo);
    $msgKey = trim((string)($body['id'] ?? ''));
    $threadId = trim((string)($body['threadStaffId'] ?? ''));
    $senderId = trim((string)($body['senderId'] ?? ''));
    if ($msgKey === '' || $threadId === '' || $senderId === '') {
        jsonResponse(['status' => 'error', 'message' => 'Thiếu dữ liệu tin nhắn.'], 422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
    $now = date('Y-m-d H:i:s');
    $createdAt = !empty($body['createdAt']) ? date('Y-m-d H:i:s', strtotime((string)$body['createdAt'])) : $now;
    $stmt = $pdo->prepare("INSERT INTO ems_chat_messages (msg_key, thread_staff_id, sender_id, sender_name, sender_role, payload_json, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            payload_json = VALUES(payload_json),
            updated_at = VALUES(updated_at)");
    $stmt->execute([
        $msgKey,
        $threadId,
        $senderId,
        (string)($body['senderName'] ?? ''),
        (string)($body['senderRole'] ?? 'staff'),
        json_encode($body, JSON_UNESCAPED_UNICODE),
        $createdAt,
        $now,
    ]);
    jsonResponse(['status' => 'success', 'id' => $msgKey]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// ------------------------------------------------------------------------------
// CROSS-SYSTEM INTEGRATION: LIVE PROMOTIONS FROM TMS / CUSTOMER / POS
// ------------------------------------------------------------------------------
if ($route === '/integrations/live-promotions' && $method === 'GET') {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM marketing_promotions")->fetchAll(PDO::FETCH_COLUMN);
        $hasCol = function ($c) use ($cols) { return in_array($c, $cols, true); };

        $selectParts = [
            'id',
            'promotion_code',
            'name',
            'discount_type',
            'discount_value',
            'start_date',
            'end_date',
            $hasCol('description') ? 'description' : "'' AS description",
            $hasCol('badge_text') ? 'badge_text' : "'' AS badge_text",
            $hasCol('category') ? 'category' : "'CTKM' AS category",
            $hasCol('approval_status') ? 'approval_status' : "'approved' AS approval_status",
            'status',
            $hasCol('publication_status') ? 'publication_status' : "'published' AS publication_status",
        ];

        $whereParts = ["status = 'active'"];
        if ($hasCol('approval_status')) $whereParts[] = "approval_status = 'approved'";
        if ($hasCol('publication_status')) $whereParts[] = "publication_status = 'published'";

        $sql = "SELECT " . implode(', ', $selectParts) . "
                FROM marketing_promotions
                WHERE " . implode(' OR ', $whereParts) . "
                ORDER BY id DESC
                LIMIT 24";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        // Kiểm tra CTKM nào đã được Quản lý Đào tạo soạn bài học trong ems_courses
        $courseTitles = [];
        try {
            foreach ($pdo->query("SELECT id, title FROM ems_courses")->fetchAll(PDO::FETCH_ASSOC) as $cr) { // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_courses`
                $courseTitles[] = ['id' => (int)$cr['id'], 'title' => mb_strtolower((string)$cr['title'], 'UTF-8')];
            }
        } catch (\Throwable $e) {}

        foreach ($rows as &$r) {
            $codeLow = mb_strtolower(trim((string)($r['promotion_code'] ?? '')), 'UTF-8');
            $nameLow = mb_strtolower(trim((string)($r['name'] ?? '')), 'UTF-8');
            $matchedCourseId = null;
            foreach ($courseTitles as $ct) {
                if (($codeLow !== '' && mb_strpos($ct['title'], $codeLow) !== false) ||
                    ($nameLow !== '' && mb_strpos($ct['title'], $nameLow) !== false)) {
                    $matchedCourseId = 'crs-' . $ct['id'];
                    break;
                }
            }
            $r['has_training_course'] = $matchedCourseId !== null;
            $r['training_course_id'] = $matchedCourseId;
        }
        unset($r);

        jsonResponse(['status' => 'success', 'data' => $rows]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    } catch (\Throwable $e) {
        jsonResponse(['status' => 'success', 'data' => []]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
}

// ------------------------------------------------------------------------------
// KPI RANKING: TỔNG HỢP CHUYÊN CẦN (EMS) + ĐÀO TẠO (EMS) + DOANH SỐ (POS)
// ------------------------------------------------------------------------------
function emsComputeKpiRanking($pdo, $month) { // Hàm Backend xử lý nghiệp vụ: emsComputeKpiRanking()
    $staffRows = $pdo->query("SELECT id, staff_code, name, department, avatar, phone, performance_score FROM ems_users WHERE role = 'staff' AND status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`

    // 1. Chấm công trong tháng (fallback sang toàn bộ nếu tháng chọn chưa có bản ghi)
    $attStmt = $pdo->prepare("SELECT user_id, COUNT(*) AS total_shifts, SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) AS late_count, SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) AS absent_count, COALESCE(SUM(hours_worked), 0) AS total_hours FROM ems_attendances WHERE DATE_FORMAT(date, '%Y-%m') = ? GROUP BY user_id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
    $attStmt->execute([$month]);
    $attMap = [];
    foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $attMap[(int)$a['user_id']] = $a;
    }

    // 2. Chứng chỉ đạt được
    $certMap = [];
    try {
        foreach ($pdo->query("SELECT user_id, COUNT(*) AS cert_count FROM ems_certificates GROUP BY user_id") as $c) { // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_certificates`
            $certMap[(int)$c['user_id']] = (int)$c['cert_count'];
        }
    } catch (\Throwable $e) {}

    // 3. Doanh số POS thực tế (nối pos_users.username <-> ems_users.staff_code / phone)
    $posSalesByUser = [];
    try {
        $posStmt = $pdo->prepare("SELECT pu.username, pu.phone, COUNT(o.id) AS order_count, COALESCE(SUM(o.total_amount), 0) AS revenue
            FROM orders o
            JOIN pos_users pu ON pu.id = o.cashier_id
            WHERE UPPER(o.channel) = 'POS' AND UPPER(o.status) = 'PAID' AND DATE_FORMAT(o.created_at, '%Y-%m') = ?
            GROUP BY pu.id, pu.username, pu.phone");
        $posStmt->execute([$month]);
        foreach ($posStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $info = ['orders' => (int)$p['order_count'], 'revenue' => (float)$p['revenue']];
            if (!empty($p['username'])) $posSalesByUser[strtolower(trim($p['username']))] = $info;
            if (!empty($p['phone'])) $posSalesByUser[strtolower(trim($p['phone']))] = $info;
        }
    } catch (\Throwable $e) {}

    $ranking = [];
    foreach ($staffRows as $s) {
        $uid = (int)$s['id'];
        $att = $attMap[$uid] ?? ['total_shifts' => 0, 'late_count' => 0, 'absent_count' => 0, 'total_hours' => 0];
        $shifts = (int)$att['total_shifts'];
        $late = (int)$att['late_count'];
        $absent = (int)$att['absent_count'];
        $certs = $certMap[$uid] ?? 0;

        $codeKey = strtolower(trim((string)$s['staff_code']));
        $phoneKey = strtolower(trim((string)$s['phone']));
        $posInfo = $posSalesByUser[$codeKey] ?? $posSalesByUser[$phoneKey] ?? ['orders' => 0, 'revenue' => 0.0];

        // Điểm Chuyên cần (tối đa 40)
        $attendanceScore = max(0, 40 - ($late * 4) - ($absent * 8));

        // Điểm Đào tạo & Chứng chỉ (tối đa 30)
        $trainingScore = min(30, 12 + ($certs * 9));

        // Điểm Doanh số POS / Vận hành ca (tối đa 30)
        $posRevenue = (float)$posInfo['revenue'];
        if ($posRevenue > 0) {
            $opsScore = min(30, (int)round(15 + min(15, ($posRevenue / 3000000) * 15)));
        } else {
            $opsScore = min(30, 15 + min(15, (int)round($shifts * 2.5)));
        }

        $totalScore = min(100, $attendanceScore + $trainingScore + $opsScore);
        $grade = $totalScore >= 90 ? 'S' : ($totalScore >= 80 ? 'A' : ($totalScore >= 65 ? 'B' : 'C'));

        $ranking[] = [
            'userId' => 'usr-' . $uid,
            'numericId' => $uid,
            'staffCode' => $s['staff_code'],
            'name' => $s['name'],
            'department' => $s['department'],
            'avatar' => $s['avatar'],
            'totalShifts' => $shifts,
            'lateCount' => $late,
            'absentCount' => $absent,
            'certCount' => $certs,
            'posOrders' => (int)$posInfo['orders'],
            'posRevenue' => (int)round($posRevenue),
            'attendanceScore' => $attendanceScore,
            'trainingScore' => $trainingScore,
            'opsScore' => $opsScore,
            'totalScore' => $totalScore,
            'grade' => $grade,
        ];
    }

    usort($ranking, function($a, $b) {
        if ($b['totalScore'] !== $a['totalScore']) return $b['totalScore'] - $a['totalScore'];
        if ($b['posRevenue'] !== $a['posRevenue']) return $b['posRevenue'] - $a['posRevenue'];
        return strcmp($a['name'], $b['name']);
    });

    return $ranking;
}

if ($route === '/kpi/ranking' && $method === 'GET') {
    $month = isset($_GET['month']) ? trim((string)$_GET['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $ranking = emsComputeKpiRanking($pdo, $month);
    jsonResponse(['status' => 'success', 'month' => $month, 'data' => $ranking]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/kpi/sync-scores' && $method === 'POST') {
    $month = isset($body['month']) ? trim((string)$body['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $ranking = emsComputeKpiRanking($pdo, $month);
    $upd = $pdo->prepare("UPDATE ems_users SET performance_score = ? WHERE id = ?"); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_users`
    foreach ($ranking as $r) {
        $upd->execute([$r['totalScore'], $r['numericId']]);
    }
    jsonResponse(['status' => 'success', 'month' => $month, 'updated' => count($ranking), 'data' => $ranking]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/kpi/ai-review' && $method === 'POST') {
    $month = isset($body['month']) ? trim((string)$body['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $ranking = emsComputeKpiRanking($pdo, $month);
    $top5 = array_slice($ranking, 0, 5);
    $bottom3 = array_slice($ranking, -3);
    $summaryLines = [];
    foreach ($top5 as $r) {
        $summaryLines[] = "Top: {$r['name']} ({$r['department']}) - KPI {$r['totalScore']}/100 (Chuyên cần {$r['attendanceScore']}/40, Chứng chỉ {$r['certCount']}, Doanh số POS " . number_format($r['posRevenue'], 0, ',', '.') . "đ)";
    }
    foreach ($bottom3 as $r) {
        $summaryLines[] = "Cần lưu ý: {$r['name']} ({$r['department']}) - KPI {$r['totalScore']}/100 (Trễ {$r['lateCount']} lần, Chứng chỉ {$r['certCount']})";
    }
    $prompt = "Dữ liệu KPI kỳ {$month} của cụm rạp Aurora Cinema (" . count($ranking) . " nhân viên):\n" . implode("\n", $summaryLines) . "\n\nHãy viết bản nhận xét quản trị ngắn gọn (tối đa 4 gạch đầu dòng bằng tiếng Việt, không dùng bảng markdown): 1) Khen thưởng nhân sự nổi bật, 2) Điểm cần cải thiện về chuyên cần/đào tạo, 3) Đề xuất hành động cụ thể cho Quản lý rạp tháng tới.";
    $aiText = callOpenAiIntegratedModel([
        ['role' => 'system', 'content' => 'Bạn là Chuyên gia Quản trị Nhân sự Cụm Rạp Chiếu Phim Aurora Cinema. Trả lời súc tích, thực tế, đi thẳng vào trọng tâm.'],
        ['role' => 'user', 'content' => $prompt],
    ], 20);
    if (!$aiText) {
        $topName = $top5[0]['name'] ?? 'nhân sự dẫn đầu';
        $aiText = "• Ghi nhận thành tích nổi bật của {$topName} cùng nhóm dẫn đầu KPI kỳ {$month}.\n• Cần theo sát nhóm nhân sự có ít chứng chỉ đào tạo và nhắc nhở hoàn thành bài thi SOP.\n• Khuyến khích nhóm bán vé/bắp nước đẩy mạnh combo để tăng điểm doanh số POS.";
    }
    jsonResponse(['status' => 'success', 'month' => $month, 'review' => $aiText]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/ai/payroll-audit' && $method === 'POST') {
    $monthName = trim((string)($body['monthName'] ?? date('m/Y')));
    $totalEmployees = (int)($body['totalEmployees'] ?? 0);
    $totalFund = (float)($body['totalFund'] ?? 0);
    $totalHours = (float)($body['totalHours'] ?? 0);
    $totalPenalties = (float)($body['totalPenalties'] ?? 0);
    $totalOt = (float)($body['totalOt'] ?? 0);
    $topLines = is_array($body['highlights'] ?? null) ? implode("\n", $body['highlights']) : '';

    $prompt = "Bạn là Trợ lý Kiểm toán Quỹ lương Aurora Cinema.\nKỳ lương: {$monthName}\n- Tổng nhân sự: {$totalEmployees}\n- Tổng quỹ thực lãnh: " . number_format($totalFund, 0, ',', '.') . "đ\n- Tổng giờ công: {$totalHours}h (OT: {$totalOt}h)\n- Tổng phạt đi muộn: " . number_format($totalPenalties, 0, ',', '.') . "đ\nChi tiết nổi bật:\n{$topLines}\n\nHãy rà soát nhanh trước khi Quản lý gửi sang Kế toán TMS (tối đa 4 gạch đầu dòng ngắn gọn bằng tiếng Việt): 1) Nhận xét tổng quỹ & giờ công, 2) Cảnh báo bất thường nếu có (OT cao, phạt nhiều, chưa chốt), 3) Kết luận đã sẵn sàng gửi Kế toán TMS hay chưa.";
    $review = callOpenAiIntegratedModel([
        ['role' => 'system', 'content' => 'Trả lời cực kỳ súc tích, chuyên nghiệp như kiểm toán nội bộ rạp chiếu phim. Không dùng bảng markdown.'],
        ['role' => 'user', 'content' => $prompt],
    ], 20);
    if (!$review) {
        $review = "• Tổng quỹ lương {$monthName}: " . number_format($totalFund, 0, ',', '.') . "đ cho {$totalEmployees} nhân sự ({$totalHours}h).\n• Tổng phạt đi muộn: " . number_format($totalPenalties, 0, ',', '.') . "đ.\n• Số liệu hợp lệ, Quản lý có thể chốt và gửi sang Kế toán TMS.";
    }
    jsonResponse(['status' => 'success', 'audit' => $review]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/ai/exception-advice' && $method === 'POST') {
    $userId = (int)str_replace('usr-', '', (string)($body['userId'] ?? '0'));
    $userName = trim((string)($body['userName'] ?? 'Nhân viên'));
    $typeTitle = trim((string)($body['typeTitle'] ?? 'Đơn giải trình'));
    $targetDate = trim((string)($body['targetDate'] ?? ''));
    $reason = trim((string)($body['reason'] ?? ''));
    $hasProof = !empty($body['hasProof']);

    $lateCount30 = 0;
    $excCount30 = 0;
    if ($userId > 0) {
        try {
            $s1 = $pdo->prepare("SELECT COUNT(*) FROM ems_attendances WHERE user_id=? AND status='late' AND date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
            $s1->execute([$userId]);
            $lateCount30 = (int)$s1->fetchColumn();
            $s2 = $pdo->prepare("SELECT COUNT(*) FROM ems_attendance_exceptions WHERE user_id=? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendance_exceptions`
            $s2->execute([$userId]);
            $excCount30 = (int)$s2->fetchColumn();
        } catch (\Throwable $e) {}
    }

    $proofTxt = $hasProof ? 'CÓ ảnh chụp minh chứng đính kèm' : 'KHÔNG có ảnh minh chứng';
    $prompt = "Đánh giá đơn giải trình chấm công cho Quản lý rạp Aurora Cinema:\n- Nhân viên: {$userName}\n- Loại đơn: {$typeTitle} (ngày {$targetDate})\n- Lý do: \"{$reason}\"\n- Minh chứng: {$proofTxt}\n- Lịch sử 30 ngày gần nhất: đi muộn {$lateCount30} lần, gửi {$excCount30} đơn.\n\nHãy đưa ra gợi ý cực ngắn (3 dòng): 1) Khuyến nghị: NÊN DUYỆT hay CẦN XÁC MINH THÊM, 2) Lý do ngắn gọn dựa trên minh chứng & lịch sử, 3) Một câu phản hồi lịch sự mẫu cho Quản lý.";
    $advice = callOpenAiIntegratedModel([
        ['role' => 'system', 'content' => 'Bạn là Trợ lý Nhân sự Aurora Cinema. Đưa ra gợi ý công tâm, ngắn gọn 3 gạch đầu dòng bằng tiếng Việt.'],
        ['role' => 'user', 'content' => $prompt],
    ], 18);
    if (!$advice) {
        $rec = $hasProof ? 'NÊN DUYỆT' : 'CẦN XÁC MINH THÊM';
        $advice = "• Khuyến nghị: **{$rec}** ({$proofTxt}, 30 ngày qua đi muộn {$lateCount30} lần).\n• Lý do: \"{$reason}\".\n• Phản hồi mẫu: Đã tiếp nhận giải trình ngày {$targetDate}, Quản lý sẽ cập nhật trạng thái miễn trừ cho bạn.";
    }
    jsonResponse(['status' => 'success', 'advice' => $advice]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

if ($route === '/ai/chat-draft' && $method === 'POST') {
    $senderRole = trim((string)($body['senderRole'] ?? 'staff'));
    $senderName = trim((string)($body['senderName'] ?? ''));
    $topic = trim((string)($body['topic'] ?? ''));
    $recentText = trim((string)($body['recentContext'] ?? ''));
    $isGroup = !empty($body['isGroup']);

    $roleLabel = $senderRole === 'manager' ? 'Quản lý cụm rạp' : 'Nhân viên rạp';
    $targetLabel = $isGroup ? 'Nhóm chung toàn rạp' : ($senderRole === 'manager' ? 'nhân viên' : 'Quản lý');
    $prompt = "Hãy soạn giúp 1 tin nhắn ngắn gọn, lịch sự, tự nhiên (2-3 câu tiếng Việt, không kèm tiêu đề hay giải thích thừa) từ {$roleLabel} ({$senderName}) gửi cho {$targetLabel}."
        . ($topic !== '' ? "\nChủ đề: {$topic}" : '')
        . ($recentText !== '' ? "\nTin nhắn gần nhất trong cuộc trò chuyện: \"{$recentText}\"" : "\nMục đích: trao đổi công việc/lịch trực ngắn gọn.");

    $draft = callOpenAiIntegratedModel([
        ['role' => 'system', 'content' => 'Chỉ trả về đúng nội dung tin nhắn để người dùng gửi đi ngay, không thêm dấu ngoặc kép hay lời mở đầu.'],
        ['role' => 'user', 'content' => $prompt],
    ], 15);
    if (!$draft) {
        $draft = $senderRole === 'manager'
            ? 'Chào cả nhà, mọi người kiểm tra lịch trực tuần này và nhớ check-in đúng giờ nhé!'
            : 'Dạ em chào chị quản lý, em xin phép trao đổi nhanh về lịch ca trực của em ạ.';
    }
    jsonResponse(['status' => 'success', 'draft' => trim($draft, "\" \n\r")]); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
}

// Route not found
jsonResponse([
    'status' => 'error',
    'message' => "Không tìm thấy endpoint: [{$method}] {$route}",
    'available_routes' => [
        'GET /api/v1/health',
        'POST /api/v1/auth/login',
        'POST /api/v1/auth/register',
        'GET /api/v1/employees',
        'POST /api/v1/employees',
        'GET /api/v1/courses',
        'POST /api/v1/courses',
        'GET /api/v1/quizzes',
        'POST /api/v1/quizzes/{id}/attempt',
        'POST /api/v1/quizzes/generate-ai',
        'GET /api/v1/certificates',
        'GET /api/v1/shifts',
        'POST /api/v1/shifts/register',
        'GET /api/v1/schedules',
        'POST /api/v1/shifts/auto-schedule',
        'GET /api/v1/attendances',
        'POST /api/v1/attendances/check-in',
        'GET /api/v1/attendance-exceptions',
        'POST /api/v1/attendance-exceptions',
        'POST /api/v1/attendance-exceptions/{id}/action'
    ]
], 404);
