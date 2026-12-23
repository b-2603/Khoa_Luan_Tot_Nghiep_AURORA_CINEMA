<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/AccountingDashboardController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, showtimes, theaters, screens, pos_shifts, payments, refunds
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

class AccountingDashboardController // Lớp Controller/Service xử lý nghiệp vụ: AccountingDashboardController
{
    private $db;
    private $theaterId;
    private $orders;
    private $scope;

    public function __construct($db, $theaterId, $theaterExpression)
    {
        $this->db = $db;
        $this->theaterId = $theaterId;
        $this->scope = "{$theaterExpression}={$theaterId}";
        $this->orders = 'FROM orders o LEFT JOIN bookings b ON b.id=o.booking_id
            LEFT JOIN showtimes st ON st.id=b.showtime_id LEFT JOIN screens sc ON sc.id=st.screen_id
            LEFT JOIN pos_shifts ps ON ps.id=o.pos_shift_id LEFT JOIN pos_users pu ON pu.id=o.cashier_id';
    }

    public function index()
    {
        $today = date('Y-m-d');
        $from = isset($_GET['from']) ? $_GET['from'] : date('Y-m-01');
        $to = isset($_GET['to']) ? $_GET['to'] : $today;
        if (!$this->validDate($from) || !$this->validDate($to) || $from > $to || $to > $today ||
            strtotime($to)-strtotime($from) > 365*86400) {
            jsonResponse(array('success'=>false,'message'=>'Chọn kỳ hợp lệ từ 1 đến 366 ngày, kết thúc tối đa hôm nay.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        $days = (int)round((strtotime($to)-strtotime($from))/86400)+1;
        try {
            $theater = $this->one("SELECT id,name FROM theaters WHERE id={$this->theaterId}");
            if (!$theater) jsonResponse(array('success'=>false,'message'=>'Rạp được phân công không còn tồn tại.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
            $sales = $this->sales($from,$to);
            $previous = $this->sales(date('Y-m-d',strtotime($from." -{$days} days")),date('Y-m-d',strtotime($from.' -1 day')));
            $paymentRange = $this->range('p.created_at',$from,$to);
            $paymentSource = "{$this->orders} INNER JOIN payments p ON p.order_id=o.id
                WHERE {$this->scope} AND {$paymentRange}";
            $receipts = $this->one("SELECT COUNT(*) receipt_count,COALESCE(SUM(p.amount),0.00) amount {$paymentSource}");
            $salesRange = $this->range('o.created_at',$from,$to);
            $period = $days <= 31 ? 'day' : 'month';
            $dateFormat = $period === 'day' ? '%Y-%m-%d' : '%Y-%m';
            $trend = $this->rows("SELECT bucket,SUM(sales_amount) sales_amount,SUM(receipt_amount) receipt_amount FROM (
                SELECT DATE_FORMAT(o.created_at,'{$dateFormat}') bucket,SUM(o.total_amount) sales_amount,0 receipt_amount
                {$this->orders} WHERE {$this->scope} AND {$salesRange} AND o.status IN ('PAID','REFUNDED') GROUP BY bucket
                UNION ALL
                SELECT DATE_FORMAT(p.created_at,'{$dateFormat}') bucket,0 sales_amount,SUM(p.amount) receipt_amount
                {$paymentSource} GROUP BY bucket
            ) d GROUP BY bucket ORDER BY bucket");
            $methods = $this->rows("SELECT UPPER(COALESCE(NULLIF(TRIM(p.method),''),'OTHER')) method,
                COUNT(*) receipt_count,SUM(p.amount) amount {$paymentSource} GROUP BY method ORDER BY amount DESC,method");
            $recent = $this->rows("SELECT p.id,p.reference_code,p.created_at,p.method,p.amount,o.order_code,o.channel,o.status order_status
                {$paymentSource} ORDER BY p.created_at DESC,p.id DESC LIMIT 8");
            $latest = $this->one("SELECT DATE(p.created_at) activity_date {$this->orders} INNER JOIN payments p ON p.order_id=o.id
                WHERE {$this->scope} AND p.created_at<='{$today} 23:59:59' ORDER BY p.created_at DESC,p.id DESC LIMIT 1");
            $cases = null;
            if ($this->hasTable('tms_transaction_cases')) {
                $caseScope = "theater_id={$this->theaterId}";
                $cases = $this->one("SELECT COUNT(CASE WHEN status='pending' THEN 1 END) pending_cases,
                    COUNT(CASE WHEN case_type='refund' AND status='approved' THEN 1 END) approved_refunds,
                    COALESCE(SUM(CASE WHEN case_type='refund' AND status='approved' THEN amount ELSE 0 END),0) approved_amount
                    FROM tms_transaction_cases WHERE {$caseScope}");
                $refundRange = $this->range('completed_at',$from,$to);
                $refund = $this->one("SELECT COUNT(*) refund_count,COALESCE(SUM(amount),0.00) amount
                    FROM tms_transaction_cases WHERE {$caseScope} AND case_type='refund' AND status='completed' AND {$refundRange}");
            } else {
                $refund = null;
            }
            $invoices = null;
            if ($this->hasTable('tms_accounting_invoices')) {
                $issuedRange = $this->range('issued_at',$from,$to);
                $invoices = $this->one("SELECT COUNT(*) issued,COALESCE(SUM(total_amount),0.00) amount FROM tms_accounting_invoices
                    WHERE theater_id={$this->theaterId} AND {$issuedRange}");
                $pending = $this->one("SELECT COUNT(*) pending {$this->orders}
                    LEFT JOIN tms_accounting_invoices i ON i.order_id=o.id
                    WHERE {$this->scope} AND o.status='PAID' AND i.id IS NULL AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id=o.id)");
                $invoices['pending'] = $pending['pending'];
            }
            $reconciliation = $this->reconciliation($paymentSource);
            jsonResponse(array('success'=>true,'data'=>array(
                'scope'=>$theater,'period'=>array('from'=>$from,'to'=>$to,'group_by'=>$period),
                'sales'=>$sales,'previous_sales'=>$previous,'receipts'=>$receipts,'refunds'=>$refund,'invoices'=>$invoices,
                'cases'=>$cases,'reconciliation'=>$reconciliation,'methods'=>$methods,'trend'=>$trend,'recent_payments'=>$recent,
                'last_payment_day'=>$latest ? $latest['activity_date'] : null,'generated_at'=>date('Y-m-d H:i:s')
            )));
        } catch (Exception $error) {
            error_log($error->getMessage());
            jsonResponse(array('success'=>false,'message'=>'Không thể tổng hợp dữ liệu tài chính từ aurora_db.'),500); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
    }

    private function sales($from,$to)
    {
        $range = $this->range('o.created_at',$from,$to);
        return $this->one("SELECT COUNT(*) order_count,COALESCE(SUM(o.total_amount),0.00) amount,
            COALESCE(SUM(o.discount_amount),0.00) discounts {$this->orders}
            WHERE {$this->scope} AND {$range} AND o.status IN ('PAID','REFUNDED')");
    }

    private function reconciliation($paymentSource)
    {
        if (!$this->hasTable('tms_payment_reconciliations')) return null;
        $needsReview = 'r.id IS NULL OR p.receipt_count<>r.system_count OR p.amount<>r.system_amount OR p.amount<>r.actual_amount';
        return $this->one("SELECT COUNT(*) total,
            COUNT(CASE WHEN {$needsReview} THEN 1 END) pending,
            MAX(CASE WHEN {$needsReview} THEN p.business_date END) last_pending_day
            FROM (SELECT DATE(p.created_at) business_date,UPPER(TRIM(p.method)) method,COUNT(*) receipt_count,SUM(p.amount) amount
                {$paymentSource} GROUP BY business_date,method) p
            LEFT JOIN tms_payment_reconciliations r ON r.id=(
                SELECT s.id FROM tms_payment_reconciliations s WHERE s.theater_id={$this->theaterId}
                    AND s.business_date=p.business_date AND s.payment_method=CONVERT(p.method USING utf8) COLLATE utf8_unicode_ci
                ORDER BY s.revision DESC LIMIT 1)");
    }

    private function range($column,$from,$to)
    {
        return "{$column} BETWEEN '{$from} 00:00:00' AND '{$to} 23:59:59'";
    }

    private function validDate($value)
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts) &&
            (int)$parts[1] >= 1001 && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
    }

    private function hasTable($name)
    {
        $name = $this->db->real_escape_string($name);
        return (bool)$this->one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$name}'");
    }

    private function query($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) throw new Exception($this->db->error);
        return $result;
    }

    private function one($sql)
    {
        $result = $this->query($sql);
        return $result->fetch_assoc();
    }

    private function rows($sql)
    {
        $result = $this->query($sql);
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        return $rows;
    }
}
