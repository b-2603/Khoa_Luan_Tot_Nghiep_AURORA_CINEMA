<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/backend/app/Models/PosUser.php
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\Models;

class PosUser // Lớp Controller/Service xử lý nghiệp vụ: PosUser
{
    public int $id;
    public string $username;
    public string $passwordHash;
    public string $fullName;
    public string $role;
    public string $status;

    public function __construct(int $id, string $username, string $passwordHash, string $fullName, string $role, string $status)
    {
        $this->id = $id;
        $this->username = $username;
        $this->passwordHash = $passwordHash;
        $this->fullName = $fullName;
        $this->role = $role;
        $this->status = $status;
    }
}
