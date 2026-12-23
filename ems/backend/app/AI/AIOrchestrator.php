<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/backend/app/AI/AIOrchestrator.php
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, showtimes, movies, movie_plans, theaters, screens, seats, vouchers
 * - Dịch vụ / Thư viện tích hợp: Google Gemini AI (RAG)
 */

namespace App\AI;

use App\AI\Contracts\AITool;
use PDO;
use Throwable;

/**
 * AI ORCHESTRATOR v2
 *  - Memory: lưu hội thoại + bộ nhớ thực thể (phim / suất / phòng / booking đang nói tới)
 *  - RBAC: vai trò lấy từ DB, tool bị chặn nếu vượt quyền, ghi log 'denied'
 *  - Tool loop (OpenAI function calling, tối đa 5 vòng) + Autonomous Engine khi offline
 *  - Hành động nguy hiểm (hủy vé) phải qua 2 bước: chuẩn bị -> người dùng xác nhận -> thực thi + audit log
 */
class AIOrchestrator // Lớp Controller/Service xử lý nghiệp vụ: AIOrchestrator
{
    /** @var AITool[] */
    protected array $tools = [];
    protected PDO $pdo;
    protected string $defaultApiKey;
    protected string $geminiModel;
    protected array $ctx = [];
    protected array $trace = [];
    protected ?array $movies = null;

    public function __construct(PDO $pdo, string $defaultApiKey = '', string $geminiModel = 'gemini-flash-latest')
    {
        $this->pdo = $pdo;
        $this->defaultApiKey = $defaultApiKey;
        $this->geminiModel = $geminiModel ?: 'gemini-flash-latest';
    }

    public function registerTool(AITool $tool): self
    {
        $this->tools[$tool->name()] = $tool;
        return $this;
    }

    public function getTools(): array { return $this->tools; }

    // =====================================================================
    // CHAT
    // =====================================================================
    public function chat(string $message, array $user = [], ?int $conversationId = null, ?string $clientApiKey = null): array
    {
        $user['id'] = (int)($user['id'] ?? 0);
        $user['role'] = in_array($user['role'] ?? '', ['customer', 'staff', 'manager'], true) ? $user['role'] : 'staff';
        $apiKey = !empty($clientApiKey) ? $clientApiKey : $this->defaultApiKey;
        $this->trace = [];

        if ($conversationId) {
            $s = $this->pdo->prepare("SELECT id, context FROM ems_ai_conversations WHERE id=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_ai_conversations`
            $s->execute([$conversationId]);
            $row = $s->fetch(PDO::FETCH_ASSOC);
            if (!$row) $conversationId = null; else $this->ctx = json_decode($row['context'] ?? '[]', true) ?: [];
        }
        if (!$conversationId) {
            $this->ctx = [];
            $ins = $this->pdo->prepare("INSERT INTO ems_ai_conversations (user_id, title) VALUES (?, ?)"); // Thêm bản ghi mới (INSERT) vào bảng `ems_ai_conversations`
            $ins->execute([$user['id'] ?: null, mb_substr($message, 0, 80)]);
            $conversationId = (int)$this->pdo->lastInsertId();
        }
        $user['conversation_id'] = $conversationId;

        $this->pdo->prepare("INSERT INTO ems_ai_messages (conversation_id, role, content) VALUES (?, 'user', ?)")->execute([$conversationId, $message]); // Thêm bản ghi mới (INSERT) vào bảng `ems_ai_messages`

        $text = null;
        $source = 'aurora-smart-orchestrator';

        // 1) Xác nhận / từ chối hành động đang chờ
        $text = $this->handleConfirmation($message, $user, $conversationId);
        if ($text !== null) $source = 'confirmation-gate';

        // 2) LLM (Gemini hoặc OpenAI nếu có key) -> fallback engine nội bộ
        if ($text === null && $apiKey !== '') {
            try {
                if (stripos($apiKey, 'sk-') === 0) {
                    $text = $this->runWithOpenAI($message, $user, $apiKey, $conversationId);
                    if ($text !== '' && $text !== null) $source = 'openai-tool-calling'; else $text = null;
                } else {
                    $text = $this->runWithGemini($message, $user, $apiKey, $conversationId);
                    if ($text !== '' && $text !== null) $source = 'gemini-aurora-ai'; else $text = null;
                }
            } catch (Throwable $e) {
                $text = null;
                $this->trace = [];
            }
        }
        if ($text === null) {
            $text = $this->engine($message, $user, $conversationId);
        }

        $this->pdo->prepare("INSERT INTO ems_ai_messages (conversation_id, role, content) VALUES (?, 'assistant', ?)")->execute([$conversationId, $text]); // Thêm bản ghi mới (INSERT) vào bảng `ems_ai_messages`
        $this->pdo->prepare("UPDATE ems_ai_conversations SET context=? WHERE id=?")->execute([json_encode($this->ctx, JSON_UNESCAPED_UNICODE), $conversationId]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_ai_conversations`

        return [
            'conversation_id' => $conversationId,
            'message' => $text,
            'tool_calls' => $this->trace,
            'tools_used' => array_values(array_unique(array_column($this->trace, 'tool'))),
            'tools_count' => count($this->trace),
            'context' => $this->ctx,
            'role' => $user['role'],
            'source' => $source,
            'timestamp' => date('H:i d/m/Y'),
        ];
    }

    // =====================================================================
    // TOOL EXECUTION (RBAC + AUDIT LOG)
    // =====================================================================
    public function runTool(string $name, array $args, array $user, int $cid): array
    {
        $start = microtime(true);
        $status = 'success';
        if (!isset($this->tools[$name])) {
            $res = ['error' => true, 'message' => "Tool {$name} không tồn tại."];
            $status = 'error';
        } elseif (!PermissionManager::can($user['role'], $name)) {
            $res = ['error' => true, 'denied' => true, 'message' => PermissionManager::denyMessage($name)];
            $status = 'denied';
        } else {
            try {
                $res = $this->tools[$name]->execute($args, $user, $this->pdo);
            } catch (Throwable $e) {
                $res = ['error' => true, 'message' => 'Lỗi thực thi tool: ' . $e->getMessage()];
                $status = 'error';
            }
        }
        $ms = (int)((microtime(true) - $start) * 1000);
        $this->log($user['id'], $cid, $name, $args, $res, $status, $ms);
        $this->trace[] = ['tool' => $name, 'arguments' => $args, 'status' => $status, 'execution_time_ms' => $ms, 'result' => $res];
        if ($status === 'success') $this->remember($name, $args, $res);
        return $res;
    }

    protected function log(int $uid, int $cid, string $tool, array $args, array $res, string $status, int $ms): void
    {
        try {
            $this->pdo->prepare("INSERT INTO ems_ai_tool_logs (user_id, conversation_id, tool_name, arguments, result, status, execution_time_ms) VALUES (?,?,?,?,?,?,?)")
                ->execute([$uid ?: null, $cid, $tool, json_encode($args, JSON_UNESCAPED_UNICODE), json_encode($res, JSON_UNESCAPED_UNICODE), $status, $ms]);
        } catch (Throwable $e) { /* log lỗi không được làm hỏng luồng chính */ }
    }

    /** Ghi nhớ thực thể để hiểu "phim đó", "suất đó", "ghế đó" ở các câu sau */
    protected function remember(string $tool, array $args, array $res): void
    {
        switch ($tool) {
            case 'search_movies':
                if (($res['count'] ?? 0) === 1) $this->setMovie($res['movies'][0]['id'], $res['movies'][0]['title']);
                break;
            case 'get_showtimes':
                if (!empty($res['movie_id']) && !empty($res['showtimes'])) $this->setMovie($res['movie_id'], $res['showtimes'][0]['movie_title']);
                if (($res['count'] ?? 0) === 1) $this->setShowtime($res['showtimes'][0]);
                break;
            case 'get_available_seats':
                if (!empty($res['showtime_id'])) {
                    $this->ctx['showtime_id'] = $res['showtime_id'];
                    $this->ctx['movie_title'] = $res['movie'];
                    $this->ctx['room'] = $res['room'];
                    $this->ctx['showtime_time'] = substr($res['start_time'], 0, 5);
                }
                break;
            case 'get_booking':
                if (!empty($res['found'])) $this->ctx['booking_code'] = $res['booking_code'];
                break;
            case 'cancel_booking':
                if (!empty($args['booking_code'])) $this->ctx['booking_code'] = $args['booking_code'];
                break;
        }
    }

    protected function setMovie(int $id, string $title): void
    {
        if (($this->ctx['movie_id'] ?? null) !== $id) { unset($this->ctx['showtime_id'], $this->ctx['showtime_time'], $this->ctx['room']); }
        $this->ctx['movie_id'] = $id;
        $this->ctx['movie_title'] = $title;
    }

    protected function setShowtime(array $s): void
    {
        $this->ctx['showtime_id'] = $s['id'];
        $this->ctx['showtime_time'] = $s['start_time'];
        $this->ctx['room'] = $s['room'];
        $this->ctx['price'] = $s['price'];
    }

    // =====================================================================
    // CONFIRMATION GATE (hành động nguy hiểm)
    // =====================================================================
    protected function handleConfirmation(string $msg, array $user, int $cid): ?string
    {
        $lower = trim(mb_strtolower($msg));
        if (mb_strlen($lower) > 40) return null;
        $yes = (bool)preg_match('/^(xác nhận|xac nhan|đồng ý|dong y|ok|oke|yes|chắc chắn|duyệt|tiến hành)/u', $lower);
        $no = (bool)preg_match('/^(hủy bỏ|huỷ bỏ|không|thôi|no\b|bỏ qua|dừng|đừng)/u', $lower);
        if (!$yes && !$no) return null;

        $s = $this->pdo->prepare("SELECT * FROM ems_ai_pending_actions WHERE conversation_id=? AND status='pending' ORDER BY id DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_ai_pending_actions`
        $s->execute([$cid]);
        $p = $s->fetch(PDO::FETCH_ASSOC);
        if (!$p) return null;

        if (strtotime($p['expires_at']) < time()) {
            $this->pdo->prepare("UPDATE ems_ai_pending_actions SET status='expired' WHERE id=?")->execute([$p['id']]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_ai_pending_actions`
            return "⏱️ Yêu cầu **{$p['summary']}** đã hết hạn xác nhận (5 phút). Vui lòng yêu cầu lại nếu vẫn muốn thực hiện.";
        }
        if ((int)$p['user_id'] !== $user['id']) {
            return "🔒 Hành động này do người dùng khác khởi tạo, bạn không thể xác nhận.";
        }
        if ($no) {
            $this->pdo->prepare("UPDATE ems_ai_pending_actions SET status='cancelled' WHERE id=?")->execute([$p['id']]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_ai_pending_actions`
            $this->log($user['id'], $cid, $p['action'] . ':cancelled', json_decode($p['payload'], true) ?: [], ['summary' => $p['summary']], 'success', 0);
            return "✅ Đã **hủy bỏ** yêu cầu: {$p['summary']}. Không có dữ liệu nào bị thay đổi.";
        }

        // yes -> thực thi
        $payload = json_decode($p['payload'], true) ?: [];
        if ($p['action'] === 'cancel_booking') {
            try {
                $this->pdo->beginTransaction(); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
                $chk = $this->pdo->prepare("SELECT status FROM ems_bookings WHERE id=? FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
                $chk->execute([$payload['booking_id']]);
                if ($chk->fetchColumn() === 'cancelled') {
                    $this->pdo->rollBack(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                    return "ℹ️ Booking **{$payload['booking_code']}** đã được hủy trước đó.";
                }
                $this->pdo->prepare("UPDATE ems_bookings SET status='cancelled' WHERE id=?")->execute([$payload['booking_id']]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_bookings`
                $this->pdo->prepare("INSERT INTO ems_pos_transactions (code, type, item_name, quantity, amount, payment_method, status, staff_id) VALUES (?, 'refund', ?, 1, ?, 'refund', 'success', ?)")
                    ->execute(['RF' . date('ymdHis') . rand(10, 99), 'Hoàn vé ' . $payload['booking_code'], $payload['amount'], $user['id'] ?: null]);
                $this->pdo->prepare("UPDATE ems_ai_pending_actions SET status='confirmed' WHERE id=?")->execute([$p['id']]); // Cập nhật dữ liệu (UPDATE) trên bảng `ems_ai_pending_actions`
                $this->pdo->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
                return "❌ Không thể hủy booking: " . $e->getMessage();
            }
            $this->log($user['id'], $cid, 'cancel_booking:executed', $payload, ['summary' => $p['summary'], 'executed_by_role' => $user['role']], 'success', 0);
            return "✅ **ĐÃ HỦY BOOKING `{$payload['booking_code']}`**\n\n• Ghế của suất chiếu đã được **nhả lại** cho khách khác.\n• Đã tạo giao dịch hoàn tiền **" . $this->money($payload['amount']) . "** trên POS.\n• Hành động được ghi vào **Audit Log** (người thực hiện: {$user['role']} #{$user['id']}).\n\n💡 Hãy báo khách thời gian hoàn tiền theo phương thức thanh toán ban đầu.";
        }
        return "Không hỗ trợ hành động '{$p['action']}'.";
    }

    // =====================================================================
    // GEMINI AI (HỎI GÌ CŨNG BIẾT + NGỮ CẢNH DỮ LIỆU THẬT AURORA DB)
    // =====================================================================
    protected function buildLiveCinemaSnapshot(array $user, string $message = ''): string
    {
        $parts = [];
        $today = date('Y-m-d');
        $month = date('Y-m');
        $role = $user['role'] ?? 'staff';
        $uid = (int)($user['id'] ?? 0);
        $weekStart = date('Y-m-d', strtotime('monday this week'));
        $weekEnd = date('Y-m-d', strtotime('sunday this week'));

        // 1. Dữ liệu cá nhân của người đang hỏi (Số công tháng, chấm công hôm nay, lịch tuần này, bài test chưa làm)
        if ($uid > 0) {
            try {
                $attM = $this->pdo->prepare("SELECT COUNT(*) AS shifts, COALESCE(SUM(hours_worked), 0) AS hours, SUM(CASE WHEN status='late' THEN 1 ELSE 0 END) AS late_cnt FROM ems_attendances WHERE user_id=? AND DATE_FORMAT(date, '%Y-%m')=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
                $attM->execute([$uid, $month]);
                $am = $attM->fetch(PDO::FETCH_ASSOC);
                $hrs = round((float)($am['hours'] ?? 0), 1);
                $workDays = round($hrs / 8, 2);
                $shiftsCnt = (int)($am['shifts'] ?? 0);
                $lateCnt = (int)($am['late_cnt'] ?? 0);
                $parts[] = "Chấm công tháng {$month} của {$user['name']}: {$shiftsCnt} ca, tổng {$hrs} giờ = {$workDays} công chuẩn (quy đổi 8 giờ = 1 công, chuẩn tháng 26 công), đi muộn {$lateCnt} lần.";

                $attT = $this->pdo->prepare("SELECT check_in, check_out, status, hours_worked, note FROM ems_attendances WHERE user_id=? AND date=? ORDER BY id DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
                $attT->execute([$uid, $today]);
                $at = $attT->fetch(PDO::FETCH_ASSOC);
                if ($at && !empty($at['check_in'])) {
                    $ci = substr((string)$at['check_in'], 0, 5);
                    $co = !empty($at['check_out']) ? substr((string)$at['check_out'], 0, 5) : 'chưa check-out';
                    $parts[] = "Chấm công hôm nay ({$today}) của {$user['name']}: ĐÃ check-in lúc {$ci}, check-out: {$co}, trạng thái: {$at['status']}.";
                } else {
                    $parts[] = "Chấm công hôm nay ({$today}) của {$user['name']}: CHƯA check-in.";
                }
            } catch (Throwable $e) {}

            try {
                $sch = $this->pdo->prepare("SELECT w.date, sh.name AS shift_name, w.location FROM ems_work_schedules w JOIN ems_shifts sh ON sh.id=w.shift_id WHERE w.user_id=? AND w.date BETWEEN ? AND ? ORDER BY w.date ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_work_schedules`
                $sch->execute([$uid, $weekStart, $weekEnd]);
                $weekSch = $sch->fetchAll(PDO::FETCH_ASSOC);
                if ($weekSch) {
                    $sList = implode('; ', array_map(fn($r) => "{$r['date']} - {$r['shift_name']} ({$r['location']})", $weekSch));
                    $parts[] = "Lịch làm việc tuần này ({$weekStart} đến {$weekEnd}) của {$user['name']}: {$sList}.";
                } else {
                    $parts[] = "Lịch làm việc tuần này ({$weekStart} đến {$weekEnd}) của {$user['name']}: chưa có ca phân công trong tuần này.";
                }
            } catch (Throwable $e) {}

            try {
                $qRows = $this->pdo->prepare("SELECT q.id, q.title, c.title AS course_title,
                        (SELECT MAX(a.score) FROM ems_quiz_attempts a WHERE a.quiz_id = q.id AND a.user_id = ?) AS best_score,
                        (SELECT MAX(a.passed) FROM ems_quiz_attempts a WHERE a.quiz_id = q.id AND a.user_id = ?) AS is_passed
                    FROM ems_quizzes q
                    LEFT JOIN ems_courses c ON c.id = q.course_id
                    ORDER BY q.id ASC");
                $qRows->execute([$uid, $uid]);
                $notDone = [];
                $doneCnt = 0;
                foreach ($qRows->fetchAll(PDO::FETCH_ASSOC) as $qr) {
                    if ((int)($qr['is_passed'] ?? 0) === 1) {
                        $doneCnt++;
                    } else {
                        $statusTxt = $qr['best_score'] !== null ? "đã làm nhưng chưa đạt ({$qr['best_score']}đ)" : "chưa làm";
                        $notDone[] = "{$qr['title']}" . (!empty($qr['course_title']) ? " [Khóa: {$qr['course_title']}]" : '') . " ({$statusTxt})";
                    }
                }
                if ($notDone) {
                    $parts[] = "Bài test/kiểm tra CHƯA hoàn thành của {$user['name']} (đã đạt {$doneCnt} bài): " . implode('; ', $notDone) . ".";
                } else {
                    $parts[] = "Bài test/kiểm tra của {$user['name']}: đã hoàn thành và đạt toàn bộ {$doneCnt} bài test.";
                }
            } catch (Throwable $e) {}
        }

        // 2. TOÀN HỆ THỐNG AURORA CINEMA (CUSTOMER + POS + TMS + EMS từ aurora_db)
        // 2.1. Cụm rạp & Phòng chiếu (TMS)
        try {
            $theaters = $this->pdo->query("SELECT id, theater_code, name, city, address, opening_time, closing_time, total_screens, status FROM theaters ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
            if ($theaters) {
                $tList = implode('; ', array_map(fn($t) => "{$t['name']} ({$t['city']}, mã {$t['theater_code']}, mở " . substr((string)($t['opening_time'] ?? '08:00'), 0, 5) . "-" . substr((string)($t['closing_time'] ?? '23:30'), 0, 5) . ", {$t['total_screens']} phòng)", $theaters));
                $parts[] = "[TMS - CỤM RẠP] Tổng " . count($theaters) . " rạp: {$tList}.";
            }
            $scrRow = $this->pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_seats),0) AS seats, SUM(CASE WHEN status='active' THEN 1 ELSE 0 END) AS active_cnt FROM screens")->fetch(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
            $scrTypes = $this->pdo->query("SELECT COALESCE(screen_type,'2D') AS st, COUNT(*) AS cnt FROM screens GROUP BY screen_type")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `screens`
            if ($scrRow && (int)$scrRow['cnt'] > 0) {
                $stStr = implode(', ', array_map(fn($r) => "{$r['st']}: {$r['cnt']}", $scrTypes));
                $parts[] = "[TMS - PHÒNG CHIẾU] Tổng {$scrRow['cnt']} phòng ({$scrRow['active_cnt']} đang hoạt động, tổng {$scrRow['seats']} ghế; phân loại: {$stStr}).";
            }
        } catch (Throwable $e) {}

        // 2.2. Danh mục Phim & Suất chiếu hôm nay / sắp tới (Customer + TMS)
        try {
            $allMovies = $this->pdo->query("SELECT id, title, genre, duration_minutes, age_rating, format, status, is_hot, release_date FROM movies ORDER BY is_hot DESC, id ASC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movies`
            if ($allMovies) {
                $nowShowing = array_filter($allMovies, fn($m) => in_array(strtolower((string)$m['status']), ['now_showing', 'showing', 'active'], true));
                $comingSoon = array_filter($allMovies, fn($m) => in_array(strtolower((string)$m['status']), ['coming_soon', 'upcoming'], true));
                $nsStr = implode('; ', array_map(fn($m) => "{$m['title']} ({$m['duration_minutes']}p, {$m['age_rating']}, {$m['genre']}" . ((int)$m['is_hot'] ? ', HOT' : '') . ")", array_slice($nowShowing, 0, 15)));
                $csStr = implode('; ', array_map(fn($m) => "{$m['title']} (KC {$m['release_date']}, {$m['genre']})", array_slice($comingSoon, 0, 8)));
                $parts[] = "[CUSTOMER/TMS - PHIM] Tổng " . count($allMovies) . " phim. Đang chiếu (" . count($nowShowing) . "): " . ($nsStr ?: 'chưa có') . ($csStr ? ". Sắp chiếu (" . count($comingSoon) . "): {$csStr}" : '') . ".";

                // Nếu người dùng nhắc tới tên một bộ phim cụ thể -> truy vấn suất chiếu chi tiết của phim đó
                $msgLowerM = mb_strtolower($message);
                foreach ($allMovies as $mv) {
                    $mvTitle = mb_strtolower(trim((string)$mv['title']));
                    $shortKey = preg_split('/[:\-–(]/u', $mvTitle)[0] ?? $mvTitle;
                    $shortKey = trim($shortKey);
                    if (($mvTitle !== '' && mb_strpos($msgLowerM, $mvTitle) !== false) || (mb_strlen($shortKey) >= 4 && mb_strpos($msgLowerM, $shortKey) !== false)) {
                        $stMv = $this->pdo->prepare("SELECT DATE_FORMAT(st.starts_at, '%d/%m %H:%i') AS start_fmt, sc.name AS screen_name, th.name AS theater_name, st.ticket_price
                            FROM showtimes st
                            JOIN screens sc ON sc.id = st.screen_id
                            JOIN theaters th ON th.id = sc.theater_id
                            WHERE st.movie_id = ? AND st.status <> 'CANCELLED' AND DATE(st.starts_at) >= ?
                            ORDER BY st.starts_at ASC LIMIT 12");
                        $stMv->execute([(int)$mv['id'], $today]);
                        $mvSlots = $stMv->fetchAll(PDO::FETCH_ASSOC);
                        if ($mvSlots) {
                            $slotStr = implode('; ', array_map(fn($x) => "{$x['start_fmt']} ({$x['theater_name']} - {$x['screen_name']}, " . number_format((float)$x['ticket_price'], 0, ',', '.') . "đ)", $mvSlots));
                            $parts[] = "[LỊCH CHIẾU CHI TIẾT PHIM '{$mv['title']}'] {$slotStr}.";
                        } else {
                            $parts[] = "[LỊCH CHIẾU CHI TIẾT PHIM '{$mv['title']}'] Hiện chưa có suất chiếu nào từ {$today} trở đi.";
                        }
                        break;
                    }
                }
            }

            $stToday = $this->pdo->prepare("SELECT COUNT(*) AS cnt FROM showtimes WHERE status <> 'CANCELLED' AND DATE(starts_at) = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `showtimes`
            $stToday->execute([$today]);
            $stTodayCnt = (int)$stToday->fetchColumn();
            $stSample = $this->pdo->prepare("SELECT m.title, DATE_FORMAT(st.starts_at, '%H:%i') AS hm, sc.name AS screen_name, th.name AS theater_name, st.ticket_price
                FROM showtimes st
                JOIN movies m ON m.id = st.movie_id
                JOIN screens sc ON sc.id = st.screen_id
                JOIN theaters th ON th.id = sc.theater_id
                WHERE st.status <> 'CANCELLED' AND DATE(st.starts_at) = ?
                ORDER BY st.starts_at ASC LIMIT 10");
            $stSample->execute([$today]);
            $stList = $stSample->fetchAll(PDO::FETCH_ASSOC);
            if ($stTodayCnt > 0) {
                $sSummary = implode('; ', array_map(fn($x) => "{$x['hm']} {$x['title']} ({$x['theater_name']} - {$x['screen_name']}, " . number_format((float)$x['ticket_price'], 0, ',', '.') . "đ)", $stList));
                $parts[] = "[SUẤT CHIẾU HÔM NAY ({$today})] Tổng {$stTodayCnt} suất. Một số suất tiêu biểu: {$sSummary}.";
            } else {
                $parts[] = "[SUẤT CHIẾU HÔM NAY ({$today})] Hiện có 0 suất chiếu hôm nay.";
            }
        } catch (Throwable $e) {}

        // 2.3. Giá vé, Sản phẩm Bắp nước F&B, Voucher, CTKM & Thành viên (TMS + POS + Customer)
        try {
            $tt = $this->pdo->query("SELECT name, code, price FROM ticket_types WHERE status='active' ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ticket_types`
            if ($tt) {
                $ttStr = implode('; ', array_map(fn($x) => "{$x['name']}: " . number_format((float)$x['price'], 0, ',', '.') . "đ", $tt));
                $parts[] = "[GIÁ VÉ CHUẨN] {$ttStr} (áp dụng thêm bảng giá động theo khung giờ Sáng/Chuẩn/Tối và Ngày thường/Cuối tuần/Lễ).";
            }
        } catch (Throwable $e) {}

        try {
            $prods = $this->pdo->query("SELECT name, category, COALESCE(customer_price, price) AS sell_price, stock_quantity FROM products WHERE status='active' ORDER BY id ASC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `products`
            if ($prods) {
                $prStr = implode('; ', array_map(fn($x) => "{$x['name']} (" . number_format((float)$x['sell_price'], 0, ',', '.') . "đ, tồn {$x['stock_quantity']})", $prods));
                $parts[] = "[POS/CUSTOMER - BẮP NƯỚC & COMBO] {$prStr}.";
            }
        } catch (Throwable $e) {}

        try {
            $promos = $this->pdo->query("SELECT promotion_code, name, discount_type, discount_value FROM marketing_promotions WHERE status='active' OR publication_status='published' ORDER BY id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if ($promos) {
                $pList = implode('; ', array_map(fn($p) => "{$p['promotion_code']}: {$p['name']}", $promos));
                $parts[] = "[MARKETING - CTKM] {$pList}.";
            }
            $vouchers = $this->pdo->query("SELECT voucher_code, name, discount_type, discount_value, used_count, quantity, end_date FROM marketing_vouchers WHERE status='active' OR approval_status='approved' ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_vouchers`
            if ($vouchers) {
                $vList = implode('; ', array_map(fn($v) => "{$v['voucher_code']} ({$v['name']}, đã dùng {$v['used_count']}/{$v['quantity']}, HSD {$v['end_date']})", $vouchers));
                $parts[] = "[MARKETING - VOUCHER] {$vList}.";
            }
            $tiers = $this->pdo->query("SELECT tier_name, min_points FROM customer_membership_tiers WHERE is_active=1 ORDER BY sort_order ASC, min_points ASC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customer_membership_tiers`
            if ($tiers) {
                $tierStr = implode(' -> ', array_map(fn($t) => "{$t['tier_name']} ({$t['min_points']} điểm)", $tiers));
                $parts[] = "[KHÁCH HÀNG - HẠNG THÀNH VIÊN] {$tierStr}.";
            }
        } catch (Throwable $e) {}

        // 2.4. Doanh thu, Đơn hàng, Booking, Kế hoạch phim & Ca POS (TMS + POS + Customer)
        try {
            $ordAll = $this->pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS rev FROM orders WHERE status IN ('paid','completed','success')")->fetch(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `orders`
            $ordMon = $this->pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS rev FROM orders WHERE status IN ('paid','completed','success') AND DATE_FORMAT(created_at,'%Y-%m')=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `orders`
            $ordMon->execute([$month]);
            $om = $ordMon->fetch(PDO::FETCH_ASSOC);
            $ordDay = $this->pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS rev FROM orders WHERE status IN ('paid','completed','success') AND DATE(created_at)=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `orders`
            $ordDay->execute([$today]);
            $od = $ordDay->fetch(PDO::FETCH_ASSOC);
            $bkCnt = (int)$this->pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `bookings`
            $custCnt = (int)$this->pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `customers`
            $parts[] = "[DOANH THU & ĐƠN HÀNG TOÀN HỆ THỐNG] Hôm nay ({$today}): {$od['cnt']} đơn, " . number_format((float)$od['rev'], 0, ',', '.') . "đ | Tháng {$month}: {$om['cnt']} đơn, " . number_format((float)$om['rev'], 0, ',', '.') . "đ | Lũy kế: {$ordAll['cnt']} đơn, " . number_format((float)$ordAll['rev'], 0, ',', '.') . "đ | Tổng booking: {$bkCnt}, Tổng khách hàng: {$custCnt}.";
        } catch (Throwable $e) {}

        try {
            $posCounters = (int)$this->pdo->query("SELECT COUNT(*) FROM pos_counters WHERE status='active'")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_counters`
            $posOpen = (int)$this->pdo->query("SELECT COUNT(*) FROM pos_shifts WHERE status='open'")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_shifts`
            $posTotal = (int)$this->pdo->query("SELECT COUNT(*) FROM pos_shifts")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `pos_shifts`
            $parts[] = "[POS - QUẦY & CA BÁN HÀNG] {$posCounters} quầy POS đang hoạt động, hiện có {$posOpen} ca thu ngân đang mở (tổng {$posTotal} ca đã ghi nhận).";
        } catch (Throwable $e) {}

        try {
            $plans = $this->pdo->query("SELECT plan_code, movie_title, target_screenings_per_day, expected_start_date, expected_end_date, status FROM movie_plans WHERE status IN ('published','in_progress','approved') ORDER BY id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `movie_plans`
            if ($plans) {
                $plStr = implode('; ', array_map(fn($p) => "{$p['plan_code']}: {$p['movie_title']} ({$p['target_screenings_per_day']} suất/ngày, {$p['expected_start_date']}..{$p['expected_end_date']})", $plans));
                $parts[] = "[TMS - KẾ HOẠCH CHIẾU PHIM] {$plStr}.";
            }
        } catch (Throwable $e) {}

        // 2.5. Ban lãnh đạo, Tài khoản Quản trị toàn hệ thống & Danh bạ Nhân sự EMS
        try {
            $roleVi = [
                'super_admin' => 'Admin Tổng',
                'cinema_admin' => 'Admin Rạp',
                'accounting' => 'Kế toán',
                'marketing_manager' => 'Trưởng Marketing',
                'supervisor' => 'Giám sát rạp',
            ];
            $admins = $this->pdo->query("SELECT u.username, u.full_name, u.role, u.phone, t.name AS theater_name
                FROM users u LEFT JOIN theaters t ON t.id = u.theater_id
                WHERE u.role <> 'customer'
                ORDER BY FIELD(u.role,'super_admin','cinema_admin','accounting','marketing_manager','supervisor'), u.id ASC")->fetchAll(PDO::FETCH_ASSOC);
            if ($admins) {
                $admList = implode('; ', array_map(function($a) use ($roleVi) {
                    $rLabel = $roleVi[$a['role']] ?? $a['role'];
                    $th = !empty($a['theater_name']) ? " tại {$a['theater_name']}" : '';
                    $ph = !empty($a['phone']) ? ", SĐT {$a['phone']}" : '';
                    return "{$rLabel}: {$a['full_name']}{$th}{$ph}";
                }, $admins));
                $parts[] = "[BAN LÃNH ĐẠO & QUẢN TRỊ HỆ THỐNG] {$admList}.";
            }

            $emsManagers = $this->pdo->query("SELECT name, role, phone, department FROM ems_users WHERE role <> 'staff' AND status='active' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            if ($emsManagers) {
                $emList = implode('; ', array_map(fn($m) => "{$m['name']} ({$m['department']}, SĐT {$m['phone']})", $emsManagers));
                $parts[] = "[QUẢN LÝ ĐÀO TẠO & NHÂN SỰ (EMS)] {$emList}.";
            }

            $deptRows = $this->pdo->query("SELECT department, COUNT(*) AS cnt FROM ems_users WHERE role='staff' AND status='active' GROUP BY department")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            $totalStaff = array_sum(array_column($deptRows, 'cnt'));
            $deptStr = implode(', ', array_map(fn($r) => "{$r['department']}: {$r['cnt']}", $deptRows));
            $parts[] = "[EMS - NHÂN SỰ] {$totalStaff} nhân viên đang hoạt động ({$deptStr}).";

            $staffDir = $this->pdo->query("SELECT name, COALESCE(NULLIF(phone,''), staff_code) AS code, department FROM ems_users WHERE role='staff' AND status='active' ORDER BY id ASC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            if ($staffDir) {
                $sdStr = implode('; ', array_map(fn($s) => "{$s['name']} ({$s['code']} - {$s['department']})", $staffDir));
                $parts[] = "[DANH BẠ NHÂN VIÊN EMS] {$sdStr}.";
            }

            $courses = $this->pdo->query("SELECT title FROM ems_courses ORDER BY id ASC LIMIT 8")->fetchAll(PDO::FETCH_COLUMN); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_courses`
            if ($courses) {
                $parts[] = "[EMS - KHÓA ĐÀO TẠO] " . count($courses) . " khóa: " . implode('; ', $courses) . ".";
            }

            $swaps = $this->pdo->query("SELECT SUM(CASE WHEN status='waiting' THEN 1 ELSE 0 END) AS w, SUM(CASE WHEN status='escalated' THEN 1 ELSE 0 END) AS e FROM ems_shift_swaps")->fetch(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_shift_swaps`
            if ($swaps && ((int)$swaps['w'] > 0 || (int)$swaps['e'] > 0)) {
                $parts[] = "[EMS - ĐƠN BÁO BẬN / ĐỔI CA] Đang chờ đồng nghiệp nhận: " . (int)$swaps['w'] . ", cần Quản lý điều phối: " . (int)$swaps['e'] . ".";
            }

            $chatCnt = (int)$this->pdo->query("SELECT COUNT(*) FROM aurora_internal_messages")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
            $parts[] = "[KÊNH TRAO ĐỔI NỘI BỘ EMS ↔ TMS] Đang đồng bộ chung aurora_db ({$chatCnt} tin nhắn).";
        } catch (Throwable $e) {}

        try {
            $inc = $this->pdo->query("SELECT e.name, i.severity, i.description FROM ems_equipment_incidents i JOIN ems_equipment e ON e.id=i.equipment_id WHERE i.status <> 'resolved' LIMIT 5")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_equipment_incidents`
            if ($inc) {
                $iList = implode('; ', array_map(fn($i) => "[{$i['severity']}] {$i['name']}: {$i['description']}", $inc));
                $parts[] = "[THIẾT BỊ - SỰ CỐ ĐANG MỞ] {$iList}.";
            }
        } catch (Throwable $e) {}

        // 3. Quyền Quản lý: Tra cứu chấm công hôm nay & thông tin chi tiết của nhân viên được nhắc tên / mã NV
        if ($role === 'manager') {
            try {
                $todayAtt = $this->pdo->prepare("SELECT u.id, u.staff_code, u.name, u.department, a.check_in, a.check_out, a.status
                    FROM ems_attendances a JOIN ems_users u ON u.id = a.user_id
                    WHERE a.date = ? ORDER BY a.check_in ASC");
                $todayAtt->execute([$today]);
                $checkedInList = $todayAtt->fetchAll(PDO::FETCH_ASSOC);
                if ($checkedInList) {
                    $ciStr = implode('; ', array_map(fn($r) => "{$r['name']} (Mã {$r['staff_code']}): vào " . substr((string)$r['check_in'], 0, 5) . (!empty($r['check_out']) ? ", ra " . substr((string)$r['check_out'], 0, 5) : '') . " [{$r['status']}]", $checkedInList));
                    $parts[] = "Danh sách nhân viên ĐÃ check-in hôm nay ({$today}): {$ciStr}.";
                } else {
                    $parts[] = "Chấm công hôm nay ({$today}): hiện chưa có nhân viên nào check-in.";
                }

                // Nếu Quản lý nhắc tới tên hoặc mã/SĐT một nhân viên cụ thể trong câu hỏi -> lấy full profile nhân viên đó
                $allStaff = $this->pdo->query("SELECT id, staff_code, phone, name, department, performance_score FROM ems_users WHERE role='staff' AND status='active'")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
                $msgLower = mb_strtolower($message);
                $matchedStaff = null;
                foreach ($allStaff as $st) {
                    $sc = mb_strtolower(trim((string)$st['staff_code']));
                    $ph = mb_strtolower(trim((string)$st['phone']));
                    $nm = mb_strtolower(trim((string)$st['name']));
                    $nameParts = preg_split('/\s+/u', $nm);
                    $lastTwo = count($nameParts) >= 2 ? implode(' ', array_slice($nameParts, -2)) : $nm;
                    if (
                        ($sc !== '' && mb_strpos($msgLower, $sc) !== false) ||
                        ($ph !== '' && mb_strpos($msgLower, $ph) !== false) ||
                        ($nm !== '' && mb_strpos($msgLower, $nm) !== false) ||
                        (mb_strlen($lastTwo) >= 5 && mb_strpos($msgLower, $lastTwo) !== false)
                    ) {
                        $matchedStaff = $st;
                        break;
                    }
                }
                if ($matchedStaff) {
                    $tid = (int)$matchedStaff['id'];
                    $tAtt = $this->pdo->prepare("SELECT check_in, check_out, status, note FROM ems_attendances WHERE user_id=? AND date=? ORDER BY id DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
                    $tAtt->execute([$tid, $today]);
                    $ta = $tAtt->fetch(PDO::FETCH_ASSOC);
                    $tSch = $this->pdo->prepare("SELECT sh.name AS shift_name, w.location FROM ems_work_schedules w JOIN ems_shifts sh ON sh.id=w.shift_id WHERE w.user_id=? AND w.date=? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_work_schedules`
                    $tSch->execute([$tid, $today]);
                    $ts = $tSch->fetch(PDO::FETCH_ASSOC);
                    $tMon = $this->pdo->prepare("SELECT COUNT(*) AS shifts, COALESCE(SUM(hours_worked), 0) AS hours, SUM(CASE WHEN status='late' THEN 1 ELSE 0 END) AS late_cnt FROM ems_attendances WHERE user_id=? AND DATE_FORMAT(date, '%Y-%m')=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_attendances`
                    $tMon->execute([$tid, $month]);
                    $tm = $tMon->fetch(PDO::FETCH_ASSOC);
                    $tHrs = round((float)($tm['hours'] ?? 0), 1);
                    $tCong = round($tHrs / 8, 2);

                    $ciInfo = ($ta && !empty($ta['check_in']))
                        ? "ĐÃ check-in lúc " . substr((string)$ta['check_in'], 0, 5) . (!empty($ta['check_out']) ? ", check-out lúc " . substr((string)$ta['check_out'], 0, 5) : ", chưa check-out") . " (trạng thái: {$ta['status']})"
                        : "CHƯA check-in hôm nay";
                    $schInfo = $ts ? "Ca phân công hôm nay: {$ts['shift_name']} tại {$ts['location']}" : "Hôm nay không có ca phân công trong lịch";
                    $empCode = $matchedStaff['phone'] ?: $matchedStaff['staff_code'];
                    $parts[] = "TRA CỨU CHI TIẾT NHÂN VIÊN {$matchedStaff['name']} (Mã NV/SĐT: {$empCode}, Bộ phận: {$matchedStaff['department']}): {$ciInfo}. {$schInfo}. Tháng {$month}: {$tm['shifts']} ca, {$tHrs} giờ = {$tCong} công (8h/công), đi muộn {$tm['late_cnt']} lần, KPI {$matchedStaff['performance_score']}/100.";
                }
            } catch (Throwable $e) {}

            try {
                $top = $this->pdo->query("SELECT name, department, performance_score FROM ems_users WHERE role='staff' AND status='active' ORDER BY performance_score DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
                $tList = implode('; ', array_map(fn($t) => "{$t['name']} ({$t['department']}): {$t['performance_score']}/100", $top));
                $parts[] = "Top 5 KPI nhân viên: {$tList}.";
            } catch (Throwable $e) {}

            try {
                $prRows = $this->pdo->query("SELECT month_key, COUNT(*) AS cnt, COALESCE(SUM(net_wage),0) AS fund, SUM(CASE WHEN status='approved' THEN 1 ELSE 0 END) AS approved, SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) AS paid FROM ems_monthly_payrolls GROUP BY month_key ORDER BY month_key DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
                if ($prRows) {
                    $prStr = implode(' | ', array_map(fn($r) => "Kỳ {$r['month_key']}: {$r['cnt']} NV, tổng " . number_format((float)$r['fund'], 0, ',', '.') . "đ (chờ KT chi: {$r['approved']}, đã chi: {$r['paid']})", $prRows));
                    $parts[] = "[QUỸ LƯƠNG NHÂN SỰ EMS ↔ KẾ TOÁN TMS] {$prStr}.";
                }
            } catch (Throwable $e) {}

            try {
                $uRoles = $this->pdo->query("SELECT role, COUNT(*) AS cnt FROM users GROUP BY role ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
                if ($uRoles) {
                    $urStr = implode(', ', array_map(fn($r) => "{$r['role']}: {$r['cnt']}", $uRoles));
                    $parts[] = "[TÀI KHOẢN TOÀN HỆ THỐNG (bảng users)] {$urStr}.";
                }
            } catch (Throwable $e) {}
        }

        return implode("\n", $parts);
    }

    protected function runWithGemini(string $message, array $user, string $apiKey, int $cid): ?string
    {
        $snapshot = $this->buildLiveCinemaSnapshot($user, $message);
        $systemText = CinemaPrompt::system($user['role'], $this->ctx)
            . "\n\nCHẾ ĐỘ TRỢ LÝ TOÀN HỆ THỐNG AURORA OMNI-AI:\n"
            . "- Trả lời hoàn toàn bằng VĂN NÓI TIẾNG VIỆT TỰ NHIÊN, ngắn gọn, đi thẳng vào câu trả lời ngay từ câu đầu tiên (ví dụ hỏi 'admin tổng tên gì' -> 'Admin Tổng của hệ thống Aurora Cinema là anh Nguyễn Trần Thái Bảo, phụ trách tại cụm rạp Aurora Q1, số điện thoại liên hệ là 0328754062.').\n"
            . "- TUYỆT ĐỐI KHÔNG nhắc tên đăng nhập (username), KHÔNG nhắc tên bảng cơ sở dữ liệu (aurora_db, users, ems_users...), KHÔNG nhắc mã quyền tiếng Anh (super_admin, cinema_admin...), KHÔNG dùng dấu backtick `...` hay ký hiệu kỹ thuật.\n"
            . "- Bạn nắm toàn bộ dữ liệu thời gian thực của CẢ 4 PHÂN HỆ Aurora Cinema (Customer, POS, TMS, EMS), đồng thời trả lời được MỌI câu hỏi kiến thức tổng quát, điện ảnh, lập trình, đời sống bằng tiếng Việt.\n"
            . "- LƯU Ý QUAN TRỌNG: Mã nhân viên tại Aurora Cinema chính là Số điện thoại (SĐT) của nhân viên (ví dụ: 0395852972, 0901234567...). KHÔNG yêu cầu mã dạng AR-STAFF.\n"
            . "- Khi người dùng hỏi bất kỳ thông tin nào về hệ thống (phim, suất chiếu, cụm rạp, phòng chiếu, giá vé, bắp nước, khuyến mãi, voucher, hạng thành viên, kế hoạch chiếu phim, ca POS, doanh thu, quỹ lương, nhân sự, chấm công, lịch làm việc, đổi ca, đào tạo, kênh trao đổi nội bộ...), hãy trả lời trực tiếp, chính xác từ DỮ LIỆU THỜI GIAN THỰC dưới đây (không bịa số liệu):\n"
            . ($snapshot !== '' ? $snapshot : '(Chưa có số liệu bổ sung)');

        $h = $this->pdo->prepare("SELECT role, content FROM (SELECT id, role, content FROM ems_ai_messages WHERE conversation_id=? AND role IN ('user','assistant') ORDER BY id DESC LIMIT 10) x ORDER BY id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_ai_messages`
        $h->execute([$cid]);
        $contents = [];
        foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $contents[] = [
                'role' => $m['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => (string)$m['content']]],
            ];
        }
        if (empty($contents)) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => $message]]];
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemText]]],
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.6,
                'maxOutputTokens' => 2048,
            ],
        ];

        $models = array_values(array_unique([
            $this->geminiModel,
            'gemini-2.5-flash',
            'gemini-2.0-flash',
            'gemini-flash-latest',
            'gemini-flash-lite-latest',
        ]));
        foreach ($models as $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($apiKey);
            $ch = curl_init($url); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
            $res = curl_exec($ch); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && $res) {
                $data = json_decode($res, true);
                $reply = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
                if (is_string($reply) && trim($reply) !== '') {
                    return trim($reply);
                }
            }
        }
        return null;
    }

    // =====================================================================
    // OPENAI TOOL-CALLING LOOP
    // =====================================================================
    protected function runWithOpenAI(string $message, array $user, string $apiKey, int $cid): ?string
    {
        $allowed = PermissionManager::allowedTools($user['role']);
        $defs = [];
        foreach ($this->tools as $t) {
            if (!in_array($t->name(), $allowed, true)) continue;
            $defs[] = ['type' => 'function', 'function' => ['name' => $t->name(), 'description' => $t->description(), 'parameters' => $t->schema()]];
        }

        $h = $this->pdo->prepare("SELECT role, content FROM (SELECT id, role, content FROM ems_ai_messages WHERE conversation_id=? AND role IN ('user','assistant') ORDER BY id DESC LIMIT 8) x ORDER BY id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_ai_messages`
        $h->execute([$cid]);
        $messages = [['role' => 'system', 'content' => CinemaPrompt::system($user['role'], $this->ctx)]];
        foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $m) $messages[] = ['role' => $m['role'], 'content' => $m['content']];

        for ($loop = 0; $loop < 5; $loop++) {
            $payload = ['model' => 'gpt-4o-mini', 'messages' => $messages, 'temperature' => 0.3];
            if ($defs) { $payload['tools'] = $defs; $payload['tool_choice'] = 'auto'; }

            $ch = curl_init('https://api.openai.com/v1/chat/completions'); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
                CURLOPT_POSTFIELDS => json_encode($payload)]);
            $res = curl_exec($ch); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || !$res) throw new \Exception("OpenAI HTTP {$code}");

            $msg = json_decode($res, true)['choices'][0]['message'] ?? null;
            if (!$msg) return null;
            if (empty($msg['tool_calls'])) return $msg['content'] ?? null;

            $messages[] = $msg;
            foreach ($msg['tool_calls'] as $tc) {
                $args = json_decode($tc['function']['arguments'], true) ?: [];
                $result = $this->runTool($tc['function']['name'], $args, $user, $cid);
                $messages[] = ['role' => 'tool', 'tool_call_id' => $tc['id'], 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
            }
        }
        return null;
    }

    // =====================================================================
    // AUTONOMOUS ENGINE (offline) - router ý định + dùng bộ nhớ ngữ cảnh
    // =====================================================================
    protected function engine(string $msg, array $user, int $cid): string
    {
        $lower = mb_strtolower(trim($msg));
        $role = $user['role'];

        // ---- 0. Chào hỏi & Giao tiếp tự nhiên ----
        if (preg_match('/^(xin chào|chào bạn|chào ad|chào em|chào anh|chào chị|chào|hello|hi|hey|alo)\b/iu', $lower) || preg_match('/^(bạn là ai|bạn tên là gì|bạn tên gì|giới thiệu về bạn|bạn làm được gì)/iu', $lower)) {
            return $this->renderGreeting($role, $user['name'] ?? '');
        }
        if (preg_match('/^(cảm ơn|cam on|cám ơn|thanks|thank you|ok cảm ơn|tuyệt vời|oke cảm ơn)\b/iu', $lower)) {
            return "Dạ không có gì ạ! Rất vui được hỗ trợ bạn. Chúc bạn có những phút giây thật tuyệt vời tại **Aurora Cinemas**! 🍿🎬 Nếu cần hỗ trợ thêm thông tin nào khác, bạn cứ nhắn mình nhé!";
        }
        if (preg_match('/^(tạm biệt|bye|goodbye|hẹn gặp lại)\b/iu', $lower)) {
            return "Tạm biệt bạn! Chúc bạn một ngày tràn đầy năng lượng và niềm vui! Hẹn gặp lại bạn tại **Aurora Cinemas**! ✨";
        }

        // ---- thực thể ----
        $movie = $this->detectMovie($msg);
        if ($movie) $this->setMovie((int)$movie['id'], $movie['title']);
        $time = $this->detectTime($lower);
        $seatCodes = $this->detectSeats($msg);
        $date = $this->detectDate($lower);
        $period = preg_match('/hôm qua/u', $lower) ? 'yesterday' : (preg_match('/tuần|7 ngày/u', $lower) ? 'week' : 'today');

        // ---- 1. Bảng giá vé chung (Khi hỏi giá vé mà không chọn ghế/suất cụ thể) ----
        $asksGeneralPrice = preg_match('/(bảng giá|giá vé|vé bao nhiêu|giá xem phim|bao nhiêu một vé|mức giá|giá một vé|bao nhiêu tiền một vé|giá vé rạp)/iu', $lower);
        if ($asksGeneralPrice && empty($seatCodes) && empty($time) && !preg_match('/(phim đó|phim này|suất đó|ghế đó)/iu', $lower) && empty($movie)) {
            return $this->renderPriceTable();
        }

        // ---- 2. Menu Bắp Nước Concession F&B ----
        if (preg_match('/(bắp|popcorn|nước ngọt|combo|f&b|post-mix|bắp rang|bắp phô mai|bắp caramel|nước suối)/iu', $lower) && !preg_match('/(quy trình|công thức|vệ sinh|kỹ thuật|sự cố|hỏng)/iu', $lower)) {
            return $this->renderConcessionMenu();
        }

        // ---- 3. Mã định danh & Hủy vé / Tra cứu vé ----
        if (preg_match('/\b(BK[A-Z0-9\-]+|GEN-\d+-\d+)\b/i', $msg, $m)) {
            $code = strtoupper($m[1]);
            if (preg_match('/(hủy|huỷ|cancel)/u', $lower)) {
                return $this->renderCancel($this->runTool('cancel_booking', ['booking_code' => $code, 'reason' => 'Yêu cầu qua Cinema AI'], $user, $cid));
            }
            return $this->renderBooking($this->runTool('get_booking', ['booking_code' => $code], $user, $cid));
        }
        if (preg_match('/(hủy|huỷ)\s*(booking|vé|đơn)/u', $lower) && !empty($this->ctx['booking_code'])) {
            return $this->renderCancel($this->runTool('cancel_booking', ['booking_code' => $this->ctx['booking_code']], $user, $cid));
        }
        if (preg_match('/\bPOS\s?-?(\d+)\b/i', $msg, $m)) {
            return $this->renderPos($this->runTool('get_pos_transaction', ['code' => 'POS' . $m[1]], $user, $cid));
        }
        if (preg_match('/(giao dịch|thanh toán).*(lỗi|treo|pending|thất bại)|pos.*(lỗi|treo)/u', $lower)) {
            return $this->renderPos($this->runTool('get_pos_transaction', [], $user, $cid));
        }

        // ---- 4. Quản trị & Vận hành (Manager) ----
        if (preg_match('/(tình hình|báo cáo|tổng quan|tổng kết|vận hành).*(rạp|hôm nay|ngày|ca)|báo cáo/u', $lower)) {
            return $this->renderReport($this->runTool('generate_daily_report', [], $user, $cid));
        }
        if (preg_match('/(phim nào|top phim|phim).*(bán chạy|doanh thu cao|nhiều vé|hot nhất)|bán chạy nhất|doanh thu cao nhất/u', $lower)) {
            return $this->renderTop($this->runTool('get_top_movies', ['period' => $period], $user, $cid));
        }
        if (preg_match('/doanh thu|doanh số|bán được bao nhiêu|thu được bao nhiêu|combo bán/u', $lower)) {
            return $this->renderRevenue($this->runTool('get_revenue', ['period' => $period], $user, $cid));
        }
        if (preg_match('/lấp đầy|công suất|suất nào (vắng|đông|ế)|tỷ lệ ghế|vắng khách/u', $lower)) {
            return $this->renderOccupancy($this->runTool('get_occupancy', [], $user, $cid));
        }

        // ---- 5. EMS / TMS (Phòng chiếu & Thiết bị kỹ thuật) ----
        $room = preg_match('/\bP0?([1-5])\b/i', $msg, $rm) ? 'P0' . $rm[1] : '';
        $asksHow = preg_match('/(xử lý|quy trình|cách|làm sao|phải làm gì|hướng dẫn)/u', $lower);
        if ((preg_match('/(thiết bị|máy chiếu|âm thanh|điều hòa|máy lạnh|bảo trì|bảo dưỡng|chưa bắt đầu|không chiếu|sự cố)/u', $lower) || ($room && preg_match('/(lỗi|hỏng|hư|chưa|không)/u', $lower))) && !($asksHow && !$room)) {
            $args = [];
            if ($room) $args['room'] = $room;
            if (preg_match('/(lỗi|hỏng|hư|sự cố|đang)/u', $lower) && !$room) $args['only_issues'] = true;
            return $this->renderEquipment($this->runTool('get_equipment_status', $args, $user, $cid));
        }

        // ---- 6. Nhân sự, Lương, KPI, CTKM & Đào tạo ----
        if (preg_match('/(lương|quỹ lương|bảng lương|phiếu lương|chi trả|thực lãnh)/u', $lower)) {
            return $this->renderPayrollInsight($user);
        }
        if (preg_match('/(kpi|xếp hạng|hiệu suất|nhân viên xuất sắc|top nhân viên)/u', $lower)) {
            return $this->renderKpiInsight($user);
        }
        if (preg_match('/(bao nhiêu nhân viên|danh sách nhân viên|tổng nhân sự|nhân sự rạp|các bộ phận|nhân viên bộ phận)/u', $lower)) {
            return $this->renderStaffSummary();
        }
        if (preg_match('/(ctkm|khuyến mãi|voucher|ưu đãi|giảm giá|mã giảm)/u', $lower)) {
            return $this->renderLivePromotions();
        }
        if (preg_match('/(lịch làm|ca làm|ca trực|ai trực|phân ca|lịch trực|tôi làm ca)/u', $lower)) {
            $args = ['date' => $date];
            if (preg_match('/(nhân viên|bạn|anh|chị)\s+([A-ZÀ-Ỹ][\p{L}]+(?:\s+[A-ZÀ-Ỹ][\p{L}]+)*)/u', $msg, $nm)) $args['staff_name'] = $nm[2];
            return $this->renderSchedule($this->runTool('get_staff_schedule', $args, $user, $cid));
        }
        if (preg_match('/(chứng chỉ|đào tạo|khóa học|bài thi|bài kiểm tra|điểm thi|học xong)/u', $lower)) {
            return $this->renderTraining($this->runTool('get_training_progress', [], $user, $cid));
        }

        // ---- 7. Ghế / Giá vé suất / Chọn ghế (dùng bộ nhớ ngữ cảnh) ----
        $wantsSeat = preg_match('/(ghế|chỗ ngồi|còn chỗ|trống)/u', $lower);
        $wantsPrice = preg_match('/(giá|bao nhiêu tiền|tốn bao nhiêu|mất bao nhiêu)/u', $lower);
        $wantsPick = preg_match('/(chọn|đặt|giữ|lấy)\s+(ghế|giúp|cho)/u', $lower) || ($seatCodes && preg_match('/(chọn|đặt|giữ|lấy)/u', $lower));

        if ($wantsSeat || $wantsPrice || $wantsPick) {
            $st = $this->resolveShowtime($time, $lower);
            if (isset($st['ask'])) return $st['ask'];

            $args = ['showtime_id' => $st['id']];
            if ($seatCodes) $args['check_seats'] = $seatCodes;
            $r = $this->runTool('get_available_seats', $args, $user, $cid);
            if (!empty($r['error'])) return "⚠️ " . $r['message'];
            $this->ctx['price'] = $st['price'];
            return $this->renderSeats($r, $st, $seatCodes, (bool)$wantsPrice, (bool)$wantsPick);
        }

        // ---- 8. Suất chiếu & Lịch chiếu ----
        if (preg_match('/(suất|lịch chiếu|mấy giờ|chiếu lúc|giờ chiếu|khung giờ)/u', $lower) || ($movie && preg_match('/(hôm nay|ngày mai|tối mai|chiếu)/u', $lower))) {
            $args = ['date' => $date];
            $asksAll = preg_match('/(tất cả|các phim|những phim|toàn bộ|tổng quan|hôm nay chiếu gì|lịch chiếu hôm nay|lịch chiếu ngày mai)/u', $lower);
            if (!$asksAll) {
                if ($movie) {
                    $args['movie_id'] = (int)$movie['id'];
                } elseif (preg_match('/(phim đó|phim này|phim nãy|phim vừa nói)/u', $lower) && !empty($this->ctx['movie_id'])) {
                    $args['movie_id'] = $this->ctx['movie_id'];
                }
            }
            $r = $this->runTool('get_showtimes', $args, $user, $cid);
            return $this->renderShowtimes($r);
        }

        // ---- 9. Gợi ý phim ----
        if (preg_match('/(gợi ý|nên xem|đề xuất|giống|tương tự|thích .* xem|xem gì|phim nào hay|phim gì hay)/u', $lower)) {
            $args = [];
            if ($movie) $args['movie_title'] = $movie['title'];
            elseif (preg_match('/(thích|giống)\s+([\p{L}0-9: ]{3,40}?)(?:\s+(thì|nên|nhé|không|\?)|$|\?)/u', $msg, $mm)) $args['movie_title'] = trim($mm[2]);
            foreach (['kinh dị' => 'kinh dị', 'hành động' => 'hành động', 'tình cảm' => 'tình cảm', 'tâm lý' => 'tâm lý', 'viễn tưởng' => 'viễn tưởng', 'hài' => 'hài'] as $k => $g) {
                if (mb_strpos($lower, $k) !== false) { $args['genre'] = $g; break; }
            }
            return $this->renderRecommend($this->runTool('recommend_movies', $args, $user, $cid), $args);
        }

        // ---- 10. Thông tin phim trong DB (đạo diễn, diễn viên...) ----
        if ($movie) {
            $r = $this->runTool('search_movies', ['query' => $movie['title']], $user, $cid);
            return $this->renderMovies($r);
        }

        // ---- 11. SOP / Quy trình nghiệp vụ (RAG) ----
        if (preg_match('/(đổi vé|hoàn vé|hoàn tiền|quy trình|quy định|nội quy|sop|last|khiếu nại|độ tuổi|phân loại|cccd|vneid|kdm|xử lý|thế nào|làm sao|hướng dẫn|pos|tms|ems)/u', $lower)) {
            $r = $this->runTool('search_knowledge_base', ['query' => $msg], $user, $cid);
            if (($r['count'] ?? 0) > 0) return $this->renderKnowledge($r);
        }

        // ---- 12. Tra cứu Internet (Bộ não 4) ----
        if (preg_match('/(bao nhiêu tuổi|sinh năm|tiểu sử|là ai|oscar|giải thưởng|mới nhất|phim mới|tin tức|đánh giá|imdb|review|diễn viên|đạo diễn|doanh thu phòng vé|sắp chiếu)/u', $lower)) {
            $q = trim(preg_replace('/(bao nhiêu tuổi|hiện nay|hiện|là ai|mới nhất|cho tôi biết|tìm hiểu|thông tin về|thông tin|\?|đánh giá|tiểu sử|review)/u', ' ', $msg));
            $q = trim(preg_replace('/\s+/', ' ', $q));
            return $this->renderWeb($this->runTool('search_web', ['query' => $q !== '' ? $q : $msg], $user, $cid), $q);
        }

        // ---- 13. Tìm kiếm phim / Fallback thông minh ----
        $r = $this->runTool('search_movies', ['query' => $msg], $user, $cid);
        if (($r['count'] ?? 0) > 0 && preg_match('/(phim|xem|tìm|chiếu)/u', $lower)) return $this->renderMovies($r);
        return $this->help($role);
    }

    // =====================================================================
    // ENTITY HELPERS
    // =====================================================================
    protected function allMovies(): array
    {
        if ($this->movies === null) $this->movies = $this->pdo->query("SELECT id, title, original_title FROM ems_movies")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_movies`
        return $this->movies;
    }

    protected function renderStaffSummary(): string
    {
        $rows = $this->pdo->query("SELECT department, COUNT(*) AS cnt FROM ems_users WHERE role = 'staff' AND status = 'active' GROUP BY department ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        $total = 0;
        $lines = [];
        foreach ($rows as $r) {
            $c = (int)$r['cnt'];
            $total += $c;
            $lines[] = "• **{$r['department']}**: {$c} nhân viên";
        }
        $mgrs = (int)$this->pdo->query("SELECT COUNT(*) FROM ems_users WHERE role = 'manager' AND status = 'active'")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        return "👥 **TỔNG QUAN NHÂN SỰ AURORA CINEMA**\n\n• Tổng nhân viên đang hoạt động: **{$total} nhân viên** (+ {$mgrs} Quản lý).\n" . implode("\n", $lines) . "\n\n💡 Tất cả tài khoản nhân viên EMS đều đã đồng bộ sang hệ thống bán vé POS (`pos_users`).";
    }

    protected function renderPayrollInsight(array $user): string
    {
        $month = date('Y-m');
        $role = $user['role'] ?? 'staff';
        try {
            if ($role === 'manager') {
                $stmt = $this->pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(net_wage), 0) AS total_fund, SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) AS paid_cnt, SUM(CASE WHEN status='approved' THEN 1 ELSE 0 END) AS approved_cnt FROM ems_monthly_payrolls WHERE month_key = ?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
                $stmt->execute([$month]);
                $s = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$s || (int)$s['cnt'] === 0) {
                    return "💰 **QUỸ LƯƠNG KỲ {$month}**\n\n• Hiện chưa có bảng lương kỳ {$month} được đồng bộ sang Kế toán TMS.\n• Quản lý hãy vào mục **Chấm Công & Giải Trình → Bảng Lương Tháng** để rà soát và bấm **Gửi Kế Toán TMS** nhé!";
                }
                return "💰 **TỔNG QUAN QUỸ LƯƠNG KỲ {$month}**\n\n• Số nhân sự đã chốt/đồng bộ: **{$s['cnt']} người**\n• Tổng quỹ thực lãnh: **" . $this->money((float)$s['total_fund']) . "**\n• Trạng thái: **{$s['paid_cnt']} đã chi trả** • **{$s['approved_cnt']} đã chốt chờ Kế toán TMS chi**.\n\n💡 Kế toán TMS có thể xác nhận giải ngân trực tiếp tại mục **Quỹ lương nhân sự**.";
            }
            $uid = 'usr-' . (int)($user['id'] ?? 0);
            $stmt = $this->pdo->prepare("SELECT total_shifts, total_hours, net_wage, status, paid_at FROM ems_monthly_payrolls WHERE month_key = ? AND user_id = ? LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_monthly_payrolls`
            $stmt->execute([$month, $uid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return "💰 **PHIẾU LƯƠNG CÁ NHÂN KỲ {$month}**\n\n• Lương tháng {$month} của bạn đang ở trạng thái **tạm tính theo giờ thực tế**.\n• Bạn có thể mở mục **Chấm Công & Giải Trình → Phiếu Lương Của Tôi** để xem chi tiết từng ca và in phiếu lương.";
            }
            $stMap = ['draft' => 'Bản nháp', 'approved' => 'Quản lý đã chốt (chờ Kế toán chi)', 'paid' => 'Đã chi trả'];
            $stLabel = $stMap[$row['status']] ?? $row['status'];
            return "💰 **PHIẾU LƯƠNG CÁ NHÂN KỲ {$month}**\n\n• Tổng công: **{$row['total_shifts']} ca ({$row['total_hours']} giờ)**\n• Thực lãnh: **" . $this->money((float)$row['net_wage']) . "**\n• Trạng thái: **{$stLabel}**" . (!empty($row['paid_at']) ? " (lúc {$row['paid_at']})" : '') . ".";
        } catch (Throwable $e) {
            return "💰 Lương nhân sự được tính theo **giờ làm thực tế** (cộng phụ trội cuối tuần/lễ, ca đêm, OT, cơm ca và trừ phạt đi muộn nếu chưa có đơn miễn trừ). Bạn có thể xem chi tiết tại mục **Bảng Lương / Phiếu Lương**.";
        }
    }

    protected function renderKpiInsight(array $user): string
    {
        if (($user['role'] ?? 'staff') !== 'manager') {
            $uid = (int)($user['id'] ?? 0);
            $score = (int)$this->pdo->query("SELECT COALESCE(performance_score, 90) FROM ems_users WHERE id = {$uid}")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
            $certs = (int)$this->pdo->query("SELECT COUNT(*) FROM ems_certificates WHERE user_id = {$uid}")->fetchColumn(); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_certificates`
            return "🏆 **HIỆU SUẤT CÁ NHÂN CỦA BẠN**\n\n• Điểm hiệu suất hiện tại: **{$score}/100**\n• Số chứng chỉ đào tạo đã đạt: **{$certs} chứng chỉ**\n\n💡 Để giữ hạng S (≥ 90đ), bạn hãy đi làm đúng giờ, hoàn thành các khóa học SOP/CTKM và giữ doanh số POS ổn định nhé!";
        }
        $rows = $this->pdo->query("SELECT name, department, performance_score FROM ems_users WHERE role = 'staff' AND status = 'active' ORDER BY performance_score DESC, name ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        $lines = [];
        foreach ($rows as $i => $r) {
            $medal = $i === 0 ? '🥇' : ($i === 1 ? '🥈' : ($i === 2 ? '🥉' : '#' . ($i + 1)));
            $lines[] = "{$medal} **{$r['name']}** ({$r['department']}) — **{$r['performance_score']}/100**";
        }
        return "🏆 **TOP 5 HIỆU SUẤT KPI NHÂN VIÊN**\n\n" . implode("\n", $lines) . "\n\n💡 Xem bảng chi tiết Chuyên cần + Đào tạo + Doanh số POS đầy đủ ngay tại **Dashboard Quản lý → Bảng Xếp Hạng KPI Nhân Viên**.";
    }

    protected function renderLivePromotions(): string
    {
        try {
            $rows = $this->pdo->query("SELECT promotion_code, name, discount_type, discount_value, start_date, end_date FROM marketing_promotions WHERE status = 'active' OR publication_status = 'published' ORDER BY id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC); // Truy vấn đọc dữ liệu (SELECT) từ bảng `marketing_promotions`
            if (!$rows) {
                return "🎟️ **CHƯƠNG TRÌNH KHUYẾN MÃI (CTKM)**\n\n• Hiện chưa có CTKM nào đang mở trên hệ thống TMS / POS / Web Khách Hàng.";
            }
            $lines = [];
            foreach ($rows as $p) {
                $val = (float)$p['discount_value'];
                $disc = $val > 0 ? ($p['discount_type'] === 'percent' ? "-{$val}%" : '-' . $this->money($val)) : 'Ưu đãi đặc biệt';
                $lines[] = "• **`{$p['promotion_code']}`** — {$p['name']} (**{$disc}**)";
            }
            return "🎟️ **CTKM ĐANG CHẠY TRÊN TMS / POS / WEB KHÁCH HÀNG**\n\n" . implode("\n", $lines) . "\n\n💡 Nhân viên quầy vé & bắp nước nhớ tư vấn đúng mã ưu đãi này cho khách nhé!";
        } catch (Throwable $e) {
            return "🎟️ Hiện chưa tra cứu được danh sách CTKM từ TMS.";
        }
    }

    protected function detectMovie(string $msg): ?array
    {
        // Loại bỏ các từ chỉ thời gian mang nghĩa "ngày mai", "sáng mai", "mai chiếu", v.v. để không bị nhận diện nhầm thành phim "Mai"
        $clean = preg_replace('/(\bngày mai\b|\bsáng mai\b|\bchiều mai\b|\btối mai\b|\bmai sau\b|\bhôm mai\b|\bmai mốt\b|\bmai\s+(có|chiếu|rạp|mở|em|tôi|anh|mình|làm|đi|về|xem))\b/iu', ' ', $msg);
        $best = null; $bestLen = 0;
        foreach ($this->allMovies() as $m) {
            $aliases = [];
            foreach ([$m['title'], $m['original_title']] as $t) {
                if (!$t) continue;
                $aliases[] = $t;
                if (str_contains($t, ':')) $aliases[] = trim(explode(':', $t)[0]);
            }
            $first = explode(' ', (string)$m['original_title'])[0] ?? '';
            if (mb_strlen($first) >= 6) $aliases[] = $first;
            foreach (array_unique($aliases) as $a) {
                if (mb_strlen($a) < 3) continue;

                // Quy tắc an toàn đặc biệt cho phim ngắn như "Mai": chỉ khớp nếu người dùng nói rõ tên phim
                if (mb_strtolower($a) === 'mai') {
                    if (!preg_match('/(phim\s+mai|xem\s+mai|vé\s+mai|\bmai\s*\([0-9]{4}\)|mai\s+của\s+trấn\s+thành)/iu', $msg)) {
                        continue;
                    }
                }

                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($a, '/') . '(?![\p{L}\p{N}])/iu', $clean) && mb_strlen($a) > $bestLen) {
                    $best = $m; $bestLen = mb_strlen($a);
                }
            }
        }
        return $best;
    }

    protected function detectTime(string $lower): ?string
    {
        if (preg_match('/(?<!\d)([01]?\d|2[0-3])\s*(?::|h|giờ)\s*([0-5]\d)?(?!\d)/u', $lower, $m)) {
            return sprintf('%02d:%02d', $m[1], $m[2] ?? 0);
        }
        return null;
    }

    protected function detectSeats(string $msg): array
    {
        preg_match_all('/\b([A-G])\s?(\d{1,2})\b/', $msg, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) $out[] = strtoupper($x[1]) . intval($x[2]);
        return array_values(array_unique($out));
    }

    protected function detectDate(string $lower): string
    {
        if (preg_match('/(\bngày mai\b|\bsáng mai\b|\bchiều mai\b|\btối mai\b|\bmai sau\b|\bhôm sau\b|\bmai\b)/u', $lower)) return date('Y-m-d', strtotime('+1 day'));
        if (preg_match('/(\bhôm qua\b|\bhôm trc\b|\bhôm trước\b)/u', $lower)) return date('Y-m-d', strtotime('-1 day'));
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $lower, $m)) return $m[1];
        if (preg_match('/(\d{1,2})\/(\d{1,2})/', $lower, $m)) return date('Y') . sprintf('-%02d-%02d', $m[2], $m[1]);
        return date('Y-m-d');
    }

    /** Xác định suất chiếu đang nói tới từ giờ + phim trong bộ nhớ. Trả về row hoặc ['ask'=>...] */
    protected function resolveShowtime(?string $time, string $lower): array
    {
        $movieId = $this->ctx['movie_id'] ?? null;
        $band = preg_match('/tối/u', $lower) ? 'evening' : null;

        if ($time === null && $band === 'evening') $time = null;

        if ($time || $band) {
            $sql = "SELECT s.id, s.price, TIME_FORMAT(s.start_at,'%H:%i') t, r.name room, m.title, m.id mid FROM ems_showtimes s JOIN ems_rooms r ON r.id=s.room_id JOIN ems_movies m ON m.id=s.movie_id WHERE DATE(s.start_at)=CURDATE() AND s.status='active'";
            $p = [];
            if ($movieId) { $sql .= " AND s.movie_id=?"; $p[] = $movieId; }
            if ($time) { $sql .= " AND TIME_FORMAT(s.start_at,'%H:%i')=?"; $p[] = $time; }
            elseif ($band) { $sql .= " AND HOUR(s.start_at)>=19"; }
            $sql .= " ORDER BY s.start_at";
            $q = $this->pdo->prepare($sql); $q->execute($p);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) === 1 || ($rows && $movieId)) {
                $r = $rows[0];
                $this->setMovie((int)$r['mid'], $r['title']);
                $this->setShowtime(['id' => (int)$r['id'], 'start_time' => $r['t'], 'room' => $r['room'], 'price' => (float)$r['price']]);
                return ['id' => (int)$r['id'], 'price' => (float)$r['price'], 'time' => $r['t'], 'room' => $r['room'], 'movie' => $r['title']];
            }
            if (count($rows) > 1) {
                $l = array_map(fn($r) => "• **{$r['t']}** – {$r['title']} ({$r['room']})", $rows);
                return ['ask' => "Có nhiều phim chiếu lúc **" . ($time ?: 'tối') . "**, bạn muốn xem suất nào?\n\n" . implode("\n", $l) . "\n\n💡 Hãy nêu tên phim, ví dụ: *\"Suất " . ($time ?: '19:30') . " của {$rows[0]['title']} còn ghế không?\"*"];
            }
            return ['ask' => "Không có suất chiếu " . ($time ? "lúc **{$time}**" : 'buổi tối') . ($movieId ? " của **{$this->ctx['movie_title']}**" : '') . " hôm nay. Bạn có thể hỏi *\"Lịch chiếu hôm nay\"* để xem các giờ hiện có."];
        }

        if (!empty($this->ctx['showtime_id'])) {
            $q = $this->pdo->prepare("SELECT s.id, s.price, TIME_FORMAT(s.start_at,'%H:%i') t, r.name room, m.title FROM ems_showtimes s JOIN ems_rooms r ON r.id=s.room_id JOIN ems_movies m ON m.id=s.movie_id WHERE s.id=?"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_showtimes`
            $q->execute([$this->ctx['showtime_id']]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) return ['id' => (int)$r['id'], 'price' => (float)$r['price'], 'time' => $r['t'], 'room' => $r['room'], 'movie' => $r['title']];
        }
        if ($movieId) {
            return ['ask' => "Bạn muốn kiểm tra **suất nào** của **{$this->ctx['movie_title']}**? Hãy hỏi *\"{$this->ctx['movie_title']} hôm nay có suất nào?\"* hoặc nêu giờ cụ thể, ví dụ *\"suất 19:30\"*."];
        }
        return ['ask' => "Bạn muốn kiểm tra ghế của **phim nào**, **suất mấy giờ**? Ví dụ: *\"Avatar suất 19:30 còn ghế không?\"*"];
    }

    // =====================================================================
    // RENDERERS
    // =====================================================================
    protected function money($n): string { return number_format((float)$n, 0, ',', '.') . 'đ'; }

    protected function denied(array $r): ?string
    {
        return !empty($r['denied']) ? "🔒 **Từ chối truy cập (RBAC)**\n\n" . $r['message'] . "\n\n*Yêu cầu này đã được ghi vào nhật ký bảo mật (Audit Log).*" : null;
    }

    protected function renderGreeting(string $role, string $name = ''): string
    {
        $greetingName = $name ? " **{$name}**" : '';
        $roleTitle = match($role) {
            'manager' => 'Quản lý Cụm Rạp (Manager)',
            'staff' => 'Nhân viên Cụm Rạp (Staff)',
            default => 'Quý khách hàng'
        };
        return "👋 **Xin chào{$greetingName}!** Tôi là **Cinema AI** – Trợ lý điều hành thông minh của **AURORA CINEMAS** 🎬.\n\n"
             . "Vai trò hiện tại của bạn: **{$roleTitle}**.\n\n"
             . "💡 **Bạn có thể hỏi tôi bất kỳ nội dung nào:**\n"
             . "• 🎬 **Lịch chiếu & Suất:** *\"Hôm nay rạp chiếu những phim gì?\"*, *\"Avatar suất 19:30 còn ghế không?\"*\n"
             . "• 💵 **Giá vé & Combo:** *\"Giá vé bao nhiêu?\"*, *\"Menu bắp nước và combo hiện có?\"*\n"
             . "• 🎫 **Tra cứu vé & POS:** *\"Kiểm tra mã đặt vé BK20261006001\"*, *\"Giao dịch POS lỗi\"*\n"
             . "• 📚 **Quy trình & SOP:** *\"Quy trình đổi trả vé?\"*, *\"Quy định độ tuổi C18 kiểm tra thế nào?\"*\n"
             . ($role === 'manager' ? "• 📊 **Vận hành Quản lý:** *\"Báo cáo doanh thu hôm nay\"*, *\"Top phim bán chạy\"*, *\"Tỷ lệ lấp đầy phòng chiếu\"*\n" : "• 🗓️ **Ca làm việc:** *\"Lịch làm việc của tôi ngày mai\"*, *\"Tiến độ bài thi và chứng chỉ\"*\n");
    }

    protected function renderPriceTable(): string
    {
        return "🎟️ **BẢNG GIÁ VÉ NIÊM YẾT – CỤM RẠP AURORA CINEMAS**\n\n"
             . "• **Ghế Tiêu chuẩn (Standard 2D):** **95.000đ** *(Thứ 2 - Thứ 5)* | **105.000đ** *(Cuối tuần & Ngày lễ)*\n"
             . "• **Ghế VIP (Tầm nhìn trung tâm):** **115.000đ** / vé\n"
             . "• **Ghế Đôi Sweetbox (Dành cho 2 người):** **230.000đ** / cặp (tặng kèm bắp)\n"
             . "• **Ưu đãi Học sinh / Sinh viên / U22:** **65.000đ** / vé *(Xuất trình thẻ HSSV/VNeID)*\n"
             . "• **Phòng chiếu đặc biệt:**\n"
             . "   - Phòng Chiếu Laser 4K Dolby Atmos: **+20.000đ** / vé\n"
             . "   - Phòng Chiếu IMAX Laser: **145.000đ - 165.000đ** / vé\n\n"
             . "💡 *Bạn muốn xem suất chiếu hoặc kiểm tra ghế trống của phim nào? Hãy nhắn tên phim và khung giờ nhé!*";
    }

    protected function renderConcessionMenu(): string
    {
        return "🍿 **MENU BẮP NƯỚC & COMBO F&B – AURORA CONCESSION**\n\n"
             . "1. **Combo Solo (1 người):** 1 Bắp Rang Bơ (Size M) + 1 Nước Ngọt Tươi (Size L) → **85.000đ**\n"
             . "2. **Combo Couple (2 người):** 1 Bắp Rang Bơ (Size L) + 2 Nước Ngọt Tươi (Size L) → **119.000đ**\n"
             . "3. **Combo Family / Bom Tấn:** 2 Bắp Lớn + 3 Nước Ngọt + 1 Snack Khoai Tây → **169.000đ**\n\n"
             . "🍿 **Hương vị bắp:** Bắp Truyền Thống, Bắp Caramel Thượng Hạng (+15.000đ), Bắp Phô Mai Cheddar (+15.000đ).\n"
             . "🥤 **Nước giải khát Post-Mix:** Coca-Cola, Sprite, Fanta, Dasani (Refill miễn phí trong ngày với thẻ VIP).\n\n"
             . "💡 *Bạn có thể đặt trực tiếp tại Quầy Bắp Nước hoặc chọn thêm khi mua vé trên POS/Ứng dụng.*";
    }

    protected function renderBooking(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        if (empty($r['found'])) return "❌ " . ($r['message'] ?? 'Không tìm thấy booking.');
        return "🎫 **TRA CỨU ĐẶT VÉ**\n\n• **Mã:** `{$r['booking_code']}`\n• **Khách:** {$r['customer_name']} ({$r['customer_phone']})\n• **Trạng thái:** **{$r['status']}**\n• **Phim:** **{$r['movie']}** [{$r['age_rating']}]\n• **Phòng:** {$r['room']} ({$r['room_type']})\n• **Suất:** {$r['showtime']}\n• **Ghế ({$r['seat_count']}):** " . implode(', ', $r['seats']) . "\n• **Tổng tiền:** **{$r['total_amount']}**\n\n💡 Muốn hủy vé này, hãy nói: *\"Hủy booking {$r['booking_code']}\"* – tôi sẽ hỏi xác nhận trước khi thực hiện.";
    }

    protected function renderCancel(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        if (empty($r['found'])) return "❌ " . $r['message'];
        if (!empty($r['blocked'])) return "⛔ " . $r['message'];
        $w = $r['warning'] ? "\n⚠️ {$r['warning']}\n" : '';
        return "⚠️ **XÁC NHẬN HÀNH ĐỘNG QUAN TRỌNG**\n\nTôi sắp thực hiện: **{$r['summary']}**.\n{$w}\nHành động này sẽ **nhả ghế** và **tạo giao dịch hoàn tiền**, được ghi Audit Log.\n\n👉 Trả lời **\"xác nhận\"** để tiến hành, hoặc **\"hủy bỏ\"** để dừng. *(Hết hạn sau {$r['expires_in_minutes']} phút)*";
    }

    protected function renderPos(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        if (($r['mode'] ?? '') === 'problem_list') {
            if (!$r['transactions']) return "✅ Hôm nay không có giao dịch POS lỗi hoặc đang treo.";
            $o = "💳 **GIAO DỊCH POS LỖI / ĐANG TREO HÔM NAY**\n\n";
            foreach ($r['transactions'] as $t) $o .= "• `{$t['code']}` lúc {$t['t']} – {$t['item_name']} – **{$this->money($t['amount'])}** – *{$t['status']}*" . ($t['error_message'] ? " → {$t['error_message']}" : '') . "\n";
            return $o . "\n💡 Hỏi chi tiết từng mã, ví dụ: *\"Giao dịch POS125 bị lỗi gì?\"*";
        }
        if (empty($r['found'])) return "❌ " . $r['message'];
        $o = "💳 **GIAO DỊCH `{$r['code']}`**\n\n• **Loại:** {$r['type']} – {$r['item']} (x{$r['quantity']})\n• **Số tiền:** **{$this->money($r['amount'])}** ({$r['payment_method']})\n• **Trạng thái:** **{$r['status']}**\n• **Thời gian:** {$r['time']}" . ($r['staff'] ? " – NV: {$r['staff']}" : '') . "\n";
        if ($r['error_message']) $o .= "• **Lỗi:** {$r['error_message']}\n";
        return $o . "\n🛠️ **Hướng xử lý:** {$r['advice']}";
    }

    protected function renderReport(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        $t = $r['revenue'];
        $o = "📊 **BÁO CÁO VẬN HÀNH HÔM NAY ({$r['date']})**\n\n";
        $o .= "💰 **Doanh thu ròng:** **{$this->money($t['net_revenue'])}**\n   • Vé: {$this->money($t['ticket_revenue'])} ({$t['tickets_sold']} vé)\n   • Combo: {$this->money($t['combo_revenue'])} ({$t['combo_qty']} suất)\n   • Hoàn tiền: {$this->money($t['refunds'])}\n\n";
        $b = $r['occupancy']['bands'];
        $o .= "💺 **Tỷ lệ lấp đầy:** **{$r['occupancy']['overall']}%** (Sáng " . ($b['sang'] ?? '–') . "% · Chiều " . ($b['chieu'] ?? '–') . "% · Tối " . ($b['toi'] ?? '–') . "%)\n\n";
        if ($r['top_movies']) {
            $o .= "🏆 **Top phim:**\n";
            foreach ($r['top_movies'] as $i => $m) $o .= "   " . ($i + 1) . ". {$m['title']} – {$m['tickets']} vé – {$this->money($m['revenue'])}\n";
            $o .= "\n";
        }
        $o .= "🛠️ **Sự cố thiết bị đang mở:** " . count($r['incidents']) . " • 💳 **POS lỗi/treo:** {$r['pos_issues']}\n";
        foreach (array_slice($r['incidents'], 0, 3) as $i) $o .= "   • [{$i['severity']}] {$i['name']}: {$i['description']}\n";
        if ($r['insights']) {
            $o .= "\n🧠 **PHÂN TÍCH & ĐỀ XUẤT CỦA AI:**\n";
            foreach ($r['insights'] as $x) $o .= "   ➤ {$x}\n";
        }
        return $o;
    }

    protected function renderRevenue(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        $t = $r['total'];
        $o = "💰 **DOANH THU – {$r['label']}**\n\n• **Doanh thu ròng:** **{$this->money($t['net_revenue'])}**\n• Vé: {$this->money($t['ticket_revenue'])} ({$t['tickets_sold']} vé)\n• Combo bắp nước: {$this->money($t['combo_revenue'])} ({$t['combo_qty']} suất)\n• Hoàn tiền: {$this->money($t['refunds'])}\n";
        if (count($r['by_day']) > 1) {
            $o .= "\n📅 **Theo ngày:**\n";
            foreach ($r['by_day'] as $d2) $o .= "   • " . date('d/m', strtotime($d2['date'])) . ": **{$this->money($d2['net_revenue'])}**\n";
        }
        return $o;
    }

    protected function renderTop(array $r): string
    {
        if ($d = $this->denied($r)) return $d;
        if (empty($r['movies'])) return "Chưa có dữ liệu bán vé cho {$r['label']}.";
        $o = "🏆 **TOP PHIM – {$r['label']}**\n\n";
        foreach ($r['movies'] as $i => $m) $o .= ($i + 1) . ". **{$m['title']}** [{$m['age_rating']}] – {$m['tickets']} vé – **{$this->money($m['revenue'])}**\n";
        return $o . "\n💡 Gợi ý: ưu tiên thêm suất giờ vàng cho phim đứng đầu.";
    }

    protected function renderOccupancy(array $r): string
    {
        $b = $r['band_rates'];
        $o = "💺 **TỶ LỆ LẤP ĐẦY ({$r['date']})**\n\n• **Tổng:** **{$r['overall_rate']}%** ({$r['seats_sold']}/{$r['seats_capacity']} ghế)\n• Sáng: " . ($b['sang'] ?? '–') . "% · Chiều: " . ($b['chieu'] ?? '–') . "% · Tối: " . ($b['toi'] ?? '–') . "%\n\n📉 **Suất vắng nhất:**\n";
        foreach ($r['lowest'] as $s) $o .= "   • {$s['time']} – {$s['movie']} ({$s['room']}): **{$s['rate']}%**\n";
        $o .= "\n📈 **Suất đông nhất:**\n";
        foreach ($r['highest'] as $s) $o .= "   • {$s['time']} – {$s['movie']} ({$s['room']}): **{$s['rate']}%**\n";
        return $o;
    }

    protected function renderEquipment(array $r): string
    {
        if (empty($r['found'])) return "❌ " . $r['message'];
        $icon = ['operational' => '🟢', 'warning' => '🟡', 'fault' => '🔴', 'maintenance' => '🟠'];
        $o = "🛠️ **TÌNH TRẠNG THIẾT BỊ – {$r['room']}** ({$r['issues']}/{$r['total']} thiết bị có vấn đề)\n\n";
        foreach ($r['equipment'] as $e) {
            $o .= "{$icon[$e['status']]} **{$e['name']}** – *{$e['status']}*" . ($e['maintenance_due_soon'] ? " ⏰ bảo trì tới hạn {$e['next_maintenance']}" : '') . "\n";
            foreach ($e['open_incidents'] as $i) $o .= "     ↳ [{$i['severity']}] {$i['description']} (báo {$i['reported']}, {$i['status']})\n";
        }
        if (!empty($r['show_risk'])) {
            $o .= "\n🎯 **Kết luận TMS:** {$r['show_risk']}";
            if (!empty($r['showtimes_today'])) $o .= "\n   Suất hôm nay của phòng: " . implode(', ', array_map(fn($s) => "{$s['t']} {$s['title']}", $r['showtimes_today']));
        }
        return $o;
    }

    protected function renderSchedule(array $r): string
    {
        $o = "🗓️ **LỊCH PHÂN CA {$r['date']}** ({$r['scope']})\n\n";
        if (!$r['schedules']) return $o . "Chưa có lịch phân ca nào cho ngày này." . ($r['pending_registrations'] ? "\n📝 Có **{$r['pending_registrations']}** đăng ký nguyện vọng đang chờ duyệt." : '');
        foreach ($r['schedules'] as $s) $o .= "• **{$s['st']}–{$s['et']}** {$s['shift']} • {$s['name']} ({$s['department']}) → *{$s['location']}* [{$s['status']}]\n";
        if ($r['pending_registrations']) $o .= "\n📝 Có **{$r['pending_registrations']}** đăng ký nguyện vọng đang chờ duyệt.";
        return $o;
    }

    protected function renderTraining(array $r): string
    {
        if (isset($r['staff'])) {
            $o = "🎓 **TIẾN ĐỘ ĐÀO TẠO TOÀN BỘ NHÂN VIÊN**\n\n";
            foreach ($r['staff'] as $s) $o .= "• **{$s['name']}**: {$s['certs']} chứng chỉ · {$s['attempts']} lượt thi · điểm TB " . ($s['avg_score'] ?? '–') . "\n";
            return $o;
        }
        if (empty($r['found'])) return "❌ " . $r['message'];
        $o = "🎓 **TIẾN ĐỘ ĐÀO TẠO**\n\n🏆 **Chứng chỉ ({$this->cnt($r['certificates'])}/{$r['total_quizzes']} bài):**\n";
        foreach ($r['certificates'] as $c) $o .= "   • {$c['title']} – {$c['score']} điểm ({$c['issued_at']})\n";
        if (!$r['certificates']) $o .= "   Chưa có chứng chỉ nào.\n";
        $o .= "\n📝 **Lượt thi gần đây:**\n";
        foreach ($r['recent_attempts'] as $a) $o .= "   • {$a['title']}: {$a['score']} điểm – " . ($a['passed'] ? '✅ Đạt' : '❌ Chưa đạt') . " ({$a['d']})\n";
        if (!$r['recent_attempts']) $o .= "   Chưa có lượt thi nào.\n";
        return $o;
    }

    protected function cnt($a): int { return is_array($a) ? count($a) : 0; }

    protected function renderSeats(array $r, array $st, array $seatCodes, bool $price, bool $pick): string
    {
        $o = "💺 **SƠ ĐỒ GHẾ – {$r['movie']} lúc {$st['time']} ({$r['room']})**\n\n• **Còn trống:** **{$r['available_count']}/{$r['total_seats']}** ghế (lấp đầy {$r['occupancy_rate']})\n";
        if (!empty($r['recommended_center_seats'])) $o .= "• **Ghế trung tâm đẹp:** " . implode(', ', $r['recommended_center_seats']) . "\n";
        if ($seatCodes && !empty($r['seat_check'])) {
            $o .= "\n🔎 **Kiểm tra ghế bạn chọn:**\n";
            foreach ($r['seat_check'] as $c) {
                $o .= "   • **{$c['code']}** ({$c['type']}): " . ($c['available'] ? '✅ còn trống' : ($c['exists'] ? '❌ đã có người đặt' : '⚠️ không tồn tại trong phòng')) . "\n";
            }
        }
        if ($price) {
            $o .= "\n💵 **Giá vé suất này:** **{$this->money($st['price'])}/ghế**";
            if ($seatCodes && !empty($r['seat_check'])) $o .= " → " . count($r['seat_check']) . " ghế = **" . $this->money($st['price'] * count($r['seat_check'])) . "**";
            $o .= "\n";
        }
        if ($pick) $o .= "\n📌 *Hiện AI chỉ **kiểm tra** ghế (V1 chưa tự tạo booking để đảm bảo an toàn). Vui lòng hoàn tất đặt vé tại quầy POS hoặc ứng dụng.*";
        return $o;
    }

    protected function renderShowtimes(array $r): string
    {
        if (empty($r['count'])) {
            return "Chưa có suất chiếu nào " . ($r['date'] === date('Y-m-d') ? 'hôm nay' : 'ngày ' . date('d/m/Y', strtotime($r['date'])) . ' (lịch chưa được công bố)') . " cho yêu cầu này.";
        }
        $o = "🎬 **LỊCH CHIẾU " . ($r['date'] === date('Y-m-d') ? 'HÔM NAY' : date('d/m/Y', strtotime($r['date']))) . "**\n\n";
        foreach ($r['showtimes'] as $s) $o .= "• **{$s['start_time']}–{$s['end_time']}** | {$s['movie_title']} [{$s['age_rating']}] | {$s['room']} ({$s['room_type']}) | **{$this->money($s['price'])}**\n";
        return $o . "\n💡 Hỏi tiếp: *\"Suất 19:30 còn ghế không?\"* – tôi sẽ nhớ phim bạn đang quan tâm.";
    }

    protected function renderMovies(array $r): string
    {
        $o = "🎥 **THÔNG TIN PHIM**\n\n";
        foreach ($r['movies'] as $m) {
            $o .= "🎬 **{$m['title']}**" . ($m['original_title'] ? " ({$m['original_title']})" : '') . "\n• {$m['genre']} | {$m['duration']} phút | **{$m['age_rating']}**\n• Đạo diễn: {$m['director']} | {$m['country']}\n• Diễn viên: " . ($m['cast'] ?? '—') . "\n• {$m['description']}\n\n";
        }
        return $o . "💡 Hỏi tiếp: *\"Phim này hôm nay có suất nào?\"*";
    }

    protected function renderRecommend(array $r, array $args): string
    {
        if (empty($r['recommendations'])) return "Hiện chưa tìm được phim phù hợp" . (!empty($args['movie_title']) ? " với **{$args['movie_title']}**" : '') . " trong danh sách đang chiếu.";
        $head = $r['based_on'] ? "Nếu bạn thích **{$r['based_on']}**" : ($r['requested_genre'] ? "Phim thể loại **{$r['requested_genre']}**" : 'Phim đang chiếu');
        $o = "🍿 **GỢI Ý PHIM** – {$head}:\n\n";
        foreach ($r['recommendations'] as $i => $m) $o .= ($i + 1) . ". **{$m['title']}** [{$m['age_rating']}] – {$m['genre']} ({$m['duration']} phút)\n   ↳ *{$m['reason']}*\n";
        return $o . "\n💡 Muốn xem suất chiếu? Hãy hỏi *\"{$r['recommendations'][0]['title']} hôm nay có suất nào?\"*";
    }

    protected function renderKnowledge(array $r): string
    {
        $o = "📚 **QUY TRÌNH NỘI BỘ (RAG – tài liệu Aurora)**\n\n";
        foreach ($r['results'] as $x) $o .= "📘 *{$x['document']}* `{$x['category']}`\n👉 {$x['sop_text']}\n\n";
        return $o;
    }

    protected function renderWeb(array $r, string $q): string
    {
        if (empty($r['found'])) return "🌐 " . $r['message'] . "\n\nTôi chỉ có thể xác nhận thông tin có trong hệ thống rạp; với dữ liệu Internet bạn thử lại khi có kết nối nhé.";
        return "🌐 **TRA CỨU INTERNET** – {$r['title']}\n\n{$r['summary']}\n\n🔗 Nguồn: {$r['source']}" . (!empty($r['url']) ? " – {$r['url']}" : '') . "\n\n*{$r['note']}*";
    }

    protected function help(string $role): string
    {
        $o = "Xin chào! Tôi là **Cinema AI** của **AURORA CINEMAS** 🎬. Bạn đang đăng nhập với quyền **{$role}**. Tôi có thể:\n\n"
           . "🎬 **Phim:** thông tin, gợi ý (*\"Thích Interstellar nên xem gì?\"*), tra cứu Internet (*\"Christopher Nolan là ai?\"*)\n"
           . "🕒 **Suất & ghế:** *\"Avatar hôm nay có suất nào?\"* → *\"Suất 19:30 còn ghế không?\"* → *\"Chọn C10, giá bao nhiêu?\"* (tôi nhớ ngữ cảnh!)\n"
           . "🎫 **Vé & POS:** *\"Kiểm tra BK20261006001\"*, *\"Giao dịch POS125 bị lỗi gì?\"*, *\"Hủy booking …\"* (có xác nhận)\n"
           . "🛠️ **EMS/TMS:** *\"Phòng P03 có thiết bị nào lỗi?\"*, *\"Vì sao suất phòng P04 chưa chiếu?\"*\n"
           . "📚 **Quy trình SOP:** đổi/hoàn vé, xử lý sự cố, mô hình LAST…\n"
           . "🗓️ **Nhân sự & đào tạo:** lịch ca, chứng chỉ, kết quả thi\n";
        if ($role === 'manager') $o .= "📊 **Quản lý:** *\"Tình hình rạp hôm nay?\"*, doanh thu, top phim, suất vắng khách\n";
        return $o;
    }
}
