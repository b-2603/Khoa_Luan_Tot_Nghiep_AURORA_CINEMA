<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/backend/public/vnpay_return.php
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Cổng thanh toán VNPAY (HMAC)
 */
$_GET['action'] = 'vnpay_return';
require __DIR__ . '/api.php';

