<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/backend/app/Http/Controllers/Api/V1/HealthController.php
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\Http\Controllers\Api\V1;

class HealthController // Lớp Controller/Service xử lý nghiệp vụ: HealthController
{
    public function __construct(private readonly mixed $authService = null)
    {
    }

    public function index(): void
    {
        $response = [
            'success' => true,
            'message' => 'POS backend đang hoạt động.',
            'timestamp' => date('c'),
            'service' => 'aurora-pos',
        ];

        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        exit;
    }
}
