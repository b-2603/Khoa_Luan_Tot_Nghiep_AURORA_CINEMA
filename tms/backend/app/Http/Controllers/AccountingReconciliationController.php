<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/AccountingReconciliationController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, showtimes, movies, theaters, screens, seats, pos_shifts, payments
 * - Dịch vụ / Thư viện tích hợp: Cổng thanh toán VNPAY (HMAC)
 */

class AccountingReconciliationController // Lớp Controller/Service xử lý nghiệp vụ: AccountingReconciliationController
{
    private $db;
    private $theaterId;
    private $theaterExpression;
    private $orders;
    private $methods = array('CASH', 'CARD', 'TRANSFER', 'QR_VNPAY');

    public function __construct($db, $theaterId, $theaterExpression)
    {
        $this->db = $db;
        $this->theaterId = $theaterId;
        $this->theaterExpression = $theaterExpression;
        $this->orders = 'orders o LEFT JOIN bookings b ON b.id=o.booking_id
            LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id LEFT JOIN pos_users pu ON pu.id=o.cashier_id';
    }

    private function ensureSchema()
    {
        $this->query("CREATE TABLE IF NOT EXISTS tms_payment_reconciliations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            theater_id BIGINT UNSIGNED NOT NULL,
            business_date DATE NOT NULL,
            payment_method VARCHAR(30) NOT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            system_count INT UNSIGNED NOT NULL DEFAULT 0,
            system_amount DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            actual_amount DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            reference_code VARCHAR(120) NOT NULL DEFAULT '',
            note VARCHAR(500) NOT NULL DEFAULT '',
            recorded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            recorder_name VARCHAR(120) NOT NULL DEFAULT '',
            recorded_at DATETIME NOT NULL,
            UNIQUE KEY uq_reconcile_rev (theater_id, business_date, payment_method, revision),
            KEY idx_reconcile_theater_date (theater_id, business_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $this->query("CREATE TABLE IF NOT EXISTS payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NOT NULL,
            method VARCHAR(20) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            reference_code VARCHAR(80) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            INDEX idx_payments_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    }

    public function handle($method, $actor)
    {
        try {
            $this->ensureSchema();
            if ($method === 'POST') $this->record($actor);
            $view = isset($_GET['view']) ? $_GET['view'] : 'transactions';
            if ($view === 'transactions') $this->transactions();
            if (in_array($view, array('payments','payment-detail','payment-entry'), true)) {
                $date = $this->dateParam($_GET, 'date', date('Y-m-d'));
                if ($view === 'payment-detail') $this->paymentDetail($date, $this->paymentMethod($_GET));
                if ($view === 'payment-entry') $this->paymentEntry($date, $this->paymentMethod($_GET));
                $this->paymentSummary($date);
            }
            $this->fail('Chế độ đối soát không hợp lệ.', 400);
        } catch (Exception $error) {
            $status = (int)$error->getCode();
            if ($status >= 400 && $status < 500) $this->fail($error->getMessage(), $status);
            error_log($error->getMessage());
            $this->fail('Không thể xử lý dữ liệu đối soát.', 500);
        }
    }

    private function fail($message, $status)
    {
        jsonResponse(array('success'=>false,'message'=>$message), $status); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function query($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) throw new Exception($this->db->error);
        return $result;
    }

    private function rows($sql)
    {
        $result = $this->query($sql);
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        return $rows;
    }

    private function row($sql)
    {
        $result = $this->query($sql);
        return $result->fetch_assoc();
    }

    private function dateParam($input, $key, $default)
    {
        $value = isset($input[$key]) ? $input[$key] : $default;
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) ||
            (int)$parts[1] < 1000 || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new Exception('Ngày đối soát không hợp lệ.', 400);
        }
        return $value;
    }

    private function paymentMethod($input)
    {
        $value = isset($input['method']) && is_string($input['method']) ? strtoupper(trim($input['method'])) : '';
        if (!preg_match('/^[A-Z0-9_-]{1,20}$/D', $value)) throw new Exception('Phương thức thanh toán không hợp lệ.', 400);
        return $value;
    }

    private function theaterName()
    {
        $row = $this->row("SELECT name FROM theaters WHERE id={$this->theaterId}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `theaters`
        return $row ? $row['name'] : '';
    }

    private function pagination($total, $key = 'page')
    {
        $size = 20;
        $pages = max(1, (int)ceil($total/$size));
        $page = isset($_GET[$key]) ? max(1, min($pages, (int)$_GET[$key])) : 1;
        return array('total'=>(int)$total,'page'=>$page,'pages'=>$pages,'offset'=>($page-1)*$size,'size'=>$size);
    }

    private function transactions()
    {
        $scope = "{$this->theaterExpression}={$this->theaterId}";
        if (isset($_GET['order_id'])) {
            $id = (int)$_GET['order_id'];
            $order = $this->row("SELECT o.id,o.order_code,o.status,o.channel,o.payment_method,o.total_amount,o.created_at
                FROM {$this->orders} WHERE {$scope} AND o.id={$id}");
            if (!$order) throw new Exception('Không tìm thấy giao dịch trong phạm vi rạp.', 404);
            $order['payments'] = $this->rows("SELECT id,method,amount,reference_code,created_at FROM payments WHERE order_id={$id} ORDER BY id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `payments`
            jsonResponse(array('success'=>true,'data'=>$order)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }

        $from = $this->dateParam($_GET, 'from', date('Y-m-01'));
        $to = $this->dateParam($_GET, 'to', date('Y-m-d'));
        if ($from > $to) throw new Exception('Từ ngày phải trước hoặc bằng đến ngày.', 400);
        $where = "{$scope} AND o.created_at BETWEEN '{$from} 00:00:00' AND '{$to} 23:59:59'
            AND (o.status IN ('PAID','REFUNDED','CANCELLED') OR EXISTS (SELECT 1 FROM payments p WHERE p.order_id=o.id))";
        if (isset($_GET['q']) && is_string($_GET['q']) && trim($_GET['q']) !== '') {
            $text = $this->db->real_escape_string(strtr(trim($_GET['q']), array('!'=>'!!','%'=>'!%','_'=>'!_')));
            $where .= " AND (o.order_code LIKE '%{$text}%' ESCAPE '!' OR EXISTS (
                SELECT 1 FROM payments pr WHERE pr.order_id=o.id AND pr.reference_code LIKE '%{$text}%' ESCAPE '!'))";
        }
        $orders = "SELECT o.id,o.order_code,o.status,o.payment_method,o.channel,o.total_amount,o.created_at,
            (SELECT COUNT(*) FROM payments p WHERE p.order_id=o.id) payment_count,
            (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.order_id=o.id) payment_amount,
            (SELECT COUNT(*) FROM payments p WHERE p.order_id=o.id AND UPPER(TRIM(p.method))<>UPPER(TRIM(o.payment_method))) method_mismatches
            FROM {$this->orders} WHERE {$where}";
        $comparison = "SELECT d.*,d.payment_amount-d.total_amount difference,CASE
            WHEN d.status IN ('CANCELLED','REFUNDED') THEN 'adjusted'
            WHEN d.status<>'PAID' THEN 'unconfirmed'
            WHEN d.payment_count=0 THEN 'missing'
            WHEN d.payment_amount<>d.total_amount OR d.method_mismatches>0 THEN 'mismatch'
            ELSE 'matched' END result FROM ({$orders}) d";
        $filter = isset($_GET['result']) ? $_GET['result'] : 'all';
        $allowed = array('matched','missing','mismatch','adjusted','unconfirmed');
        $whereResult = in_array($filter,$allowed,true) ? " WHERE result='{$filter}'" : '';
        $total = $this->row("SELECT COUNT(*) total,COALESCE(SUM(total_amount),0) order_amount,
            COALESCE(SUM(payment_amount),0) payment_amount,COALESCE(SUM(result IN ('missing','mismatch','unconfirmed')),0) issues
            FROM ({$comparison}) r{$whereResult}");
        $page = $this->pagination($total['total']);
        $data = $this->rows("SELECT * FROM ({$comparison}) r{$whereResult} ORDER BY created_at DESC,id DESC LIMIT {$page['offset']},{$page['size']}"); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        jsonResponse(array('success'=>true,'data'=>$data,'meta'=>array_merge($total,$page,array('theater_name'=>$this->theaterName())))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function paymentSource($date = null, $joins = '')
    {
        $source = " FROM {$this->orders} INNER JOIN payments p ON p.order_id=o.id {$joins}
            WHERE {$this->theaterExpression}={$this->theaterId}";
        return $date === null ? $source : $source." AND p.created_at BETWEEN '{$date} 00:00:00' AND '{$date} 23:59:59'";
    }

    private function snapshotScope($date)
    {
        return "theater_id={$this->theaterId} AND business_date='{$date}'";
    }

    private function paymentSummary($date)
    {
        $source = $this->paymentSource();
        $recent = $this->rows("SELECT activity_day,SUM(payment_count) payment_count,SUM(system_amount) system_amount
            FROM (
                SELECT DATE(p.created_at) activity_day,COUNT(*) payment_count,SUM(p.amount) system_amount
                {$source} GROUP BY DATE(p.created_at)
                UNION ALL
                SELECT business_date activity_day,0 payment_count,0 system_amount
                FROM tms_payment_reconciliations WHERE theater_id={$this->theaterId} GROUP BY business_date
            ) activity WHERE activity_day<=CURDATE() GROUP BY activity_day ORDER BY activity_day DESC LIMIT 12");
        jsonResponse(array('success'=>true,'data'=>array_values($this->paymentChannels($date)),
            'meta'=>array('theater_name'=>$this->theaterName(),'date'=>$date,'recent_days'=>$recent)));
    }

    private function paymentChannels($date)
    {
        $source = $this->paymentSource($date);
        $scope = $this->snapshotScope($date);
        $data = array();
        foreach ($this->methods as $method) {
            $data[$method] = array('method'=>$method,'system_count'=>0,'system_amount'=>'0.00','latest'=>null);
        }
        foreach ($this->rows("SELECT UPPER(TRIM(p.method)) method,COUNT(*) system_count,SUM(p.amount) system_amount
                {$source} GROUP BY UPPER(TRIM(p.method))") as $row) {
            $data[$row['method']] = array_merge($row,array('latest'=>null));
        }
        $latest = $this->rows("SELECT r.*,r.actual_amount-r.system_amount difference FROM tms_payment_reconciliations r INNER JOIN
            (SELECT payment_method,MAX(revision) revision FROM tms_payment_reconciliations WHERE {$scope} GROUP BY payment_method) x
            ON r.payment_method=x.payment_method AND r.revision=x.revision WHERE r.theater_id={$this->theaterId} AND r.business_date='{$date}'");
        foreach ($latest as $row) {
            $method = $row['payment_method'];
            if (!isset($data[$method])) $data[$method] = array('method'=>$method,'system_count'=>0,'system_amount'=>'0.00');
            $data[$method]['latest'] = $row;
        }
        foreach ($data as $method => $row) {
            $last = $row['latest'];
            $data[$method]['stale'] = $last && ((int)$last['system_count'] !== (int)$row['system_count'] ||
                $this->decimal($last['system_amount']) !== $this->decimal($row['system_amount']));
        }
        return $data;
    }

    private function paymentDetail($date, $method)
    {
        $channels = $this->paymentChannels($date);
        if (!isset($channels[$method])) throw new Exception('Không tìm thấy phương thức trong ngày đã chọn.',404);
        $source = $this->paymentSource($date)." AND UPPER(TRIM(p.method))='{$method}'";
        $scope = $this->snapshotScope($date)." AND payment_method='{$method}'";
        $total = $this->row("SELECT COUNT(*) total {$source}"); // Truy vấn đọc dữ liệu (SELECT) từ CSDL aurora_db
        $page = $this->pagination($total['total']);
        $historyTotal = $this->row("SELECT COUNT(*) total FROM tms_payment_reconciliations WHERE {$scope}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_payment_reconciliations`
        $historyPage = $this->pagination($historyTotal['total'], 'history_page');
        $history = $this->rows("SELECT *,actual_amount-system_amount difference FROM tms_payment_reconciliations
            WHERE {$scope} ORDER BY revision DESC LIMIT {$historyPage['offset']},{$historyPage['size']}");
        $payments = $this->rows("SELECT p.id,p.amount,p.reference_code,p.created_at,o.order_code,o.status
            {$source} ORDER BY p.created_at DESC,p.id DESC LIMIT {$page['offset']},{$page['size']}");
        jsonResponse(array('success'=>true,'data'=>array('payments'=>$payments,'history'=>$history,'summary'=>$channels[$method]),
            'meta'=>array_merge($page,array('theater_name'=>$this->theaterName())),'history_meta'=>$historyPage));
    }

    private function paymentEntry($date, $method)
    {
        $paymentId = isset($_GET['payment_id']) && is_string($_GET['payment_id']) ? $_GET['payment_id'] : '';
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $paymentId)) throw new Exception('Mã khoản thanh toán không hợp lệ.',400);
        $source = $this->paymentSource($date, "LEFT JOIN movies m ON m.id=st.movie_id
            LEFT JOIN users buyer ON buyer.id=IF(o.customer_id>0,o.customer_id,b.user_id) AND buyer.role='customer'");
        $entry = $this->row("SELECT p.id,p.method,p.amount,p.reference_code,p.created_at,
            o.id order_id,o.order_code,o.status,o.channel,o.payment_method order_method,o.created_at order_created_at,
            o.subtotal,o.discount_amount,o.total_amount,o.amount_received,o.change_amount,
            buyer.full_name customer_name,pu.full_name cashier_name,ps.counter,o.pos_shift_id,
            b.booking_code,sc.name screen_name,st.starts_at,m.title movie_title
            {$source} AND p.id={$paymentId} AND UPPER(TRIM(p.method))='{$method}' LIMIT 1");
        if (!$entry) throw new Exception('Không tìm thấy khoản thanh toán trong ngày, phương thức và rạp đã chọn.',404);
        $orderId = $entry['order_id'];
        $entry['items'] = $this->rows("SELECT oi.id,oi.item_type,oi.item_code,oi.item_name,oi.quantity,oi.unit_price,
            oi.quantity*oi.unit_price line_amount,CONCAT(s.seat_row,s.seat_number) seat_label
            FROM order_items oi LEFT JOIN seats s ON s.id=oi.seat_id WHERE oi.order_id={$orderId} ORDER BY oi.id");
        $entry['payment_totals'] = $this->row("SELECT COUNT(*) payment_count,COALESCE(SUM(amount),0.00) payment_amount
            FROM payments WHERE order_id={$orderId}");
        $reference = $this->db->real_escape_string($entry['reference_code']);
        $entry['provider'] = $reference === '' ? null : $this->row("SELECT provider,provider_transaction_no,bank_code,paid_at
            FROM online_payment_transactions WHERE order_id={$orderId} AND txn_ref='{$reference}' AND status='PAID' LIMIT 1");
        jsonResponse(array('success'=>true,'data'=>$entry)); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function record($actor)
    {
        $input = requestJson();
        $date = $this->dateParam($input, 'date', '');
        if ($date > date('Y-m-d')) throw new Exception('Không thể ghi đối soát cho ngày trong tương lai.', 400);
        $method = $this->paymentMethod($input);
        $amount = isset($input['actual_amount']) && is_string($input['actual_amount']) ? $input['actual_amount'] : '';
        $reference = isset($input['reference_code']) && is_string($input['reference_code']) ? trim($input['reference_code']) : '';
        $note = isset($input['note']) && is_string($input['note']) ? trim($input['note']) : '';
        if (!preg_match('/^\d{1,14}(\.\d{1,2})?$/D', $amount) ||
            !preg_match('/^[^\x00-\x1F]{1,120}$/uD', $reference) || !preg_match('/^.{0,500}$/usD', $note)) {
            throw new Exception('Nhập số tiền thực tế hợp lệ, mã chứng từ và ghi chú tối đa 500 ký tự.', 400);
        }
        $revision = isset($input['revision']) ? (int)$input['revision'] : -1;
        $expected = isset($input['system_amount']) && is_string($input['system_amount']) ? $input['system_amount'] : '';
        $count = isset($input['system_count']) ? (int)$input['system_count'] : -1;
        $scope = $this->snapshotScope($date)." AND payment_method='{$method}'";

        $this->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        try {
            $this->row("SELECT id FROM theaters WHERE id={$this->theaterId} FOR UPDATE"); // Khóa mức hàng (Row-level Lock FOR UPDATE) chống 2 giao dịch tranh chấp cùng lúc
            $current = $this->row("SELECT revision FROM tms_payment_reconciliations WHERE {$scope} ORDER BY revision DESC LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `tms_payment_reconciliations`
            $source = $this->paymentSource($date)." AND UPPER(TRIM(p.method))='{$method}'";
            $system = $this->row("SELECT COUNT(*) system_count,COALESCE(SUM(p.amount),0.00) system_amount,
                CAST(CAST({$amount} AS DECIMAL(16,2))-COALESCE(SUM(p.amount),0.00) AS DECIMAL(17,2)) difference {$source}");
            $currentRevision = $current ? (int)$current['revision'] : 0;
            if ($revision !== $currentRevision || $count !== (int)$system['system_count'] ||
                !preg_match('/^-?\d+(\.\d{1,2})?$/D', $expected) ||
                $this->decimal($expected) !== $this->decimal($system['system_amount'])) {
                throw new Exception('Số liệu hoặc phiên bản vừa thay đổi. Hãy tải lại trước khi ghi.', 409);
            }
            if (!in_array($method,$this->methods,true) && !$current && $count === 0) {
                throw new Exception('Phương thức này chưa có dữ liệu thanh toán.', 400);
            }
            if ($this->decimal($system['difference']) !== '0.00' && $note === '') {
                throw new Exception('Vui lòng ghi rõ nguyên nhân khi số tiền có chênh lệch.', 400);
            }
            $next = $currentRevision+1;
            $systemAmount = $system['system_amount'];
            $referenceSql = $this->db->real_escape_string($reference);
            $noteSql = $this->db->real_escape_string($note);
            $actorId = (int)$actor['id'];
            $name = $this->db->real_escape_string($actor['full_name']);
            $username = $this->db->real_escape_string($actor['username']);
            $ip = $this->db->real_escape_string(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
            $this->query("INSERT INTO tms_payment_reconciliations
                (theater_id,business_date,payment_method,revision,system_count,system_amount,actual_amount,reference_code,note,recorded_by,recorder_name,recorded_at)
                VALUES ({$this->theaterId},'{$date}','{$method}',{$next},{$count},{$systemAmount},{$amount},'{$referenceSql}','{$noteSql}',{$actorId},'{$name}',NOW())");
            $id = (int)$this->db->insert_id;
            $details = $this->db->real_escape_string($date.' | '.$method.' | '.$next.' | '.$systemAmount.' | '.$amount);
            $this->query("INSERT INTO audit_logs (user_id,username,role,action,module,entity_type,entity_id,details,ip_address)
                VALUES ({$actorId},'{$username}','accounting','PAYMENT_RECONCILIATION_RECORDED','transactions_refunds','payment_reconciliation','{$id}','{$details}','{$ip}')");
            $this->query('COMMIT'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        } catch (Exception $error) {
            $this->db->query('ROLLBACK'); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
            throw $error;
        }
        jsonResponse(array('success'=>true,'message'=>'Đã lưu số liệu đối soát.','data'=>array('id'=>$id,'revision'=>$next)),201); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function decimal($value)
    {
        $parts = explode('.', (string)$value, 2);
        $whole = ltrim($parts[0], '0');
        return ($whole === '' || $whole === '-0' ? '0' : $whole).'.'.(isset($parts[1]) ? str_pad($parts[1],2,'0') : '00');
    }
}
