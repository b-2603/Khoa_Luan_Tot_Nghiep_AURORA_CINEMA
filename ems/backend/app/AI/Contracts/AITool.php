<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/backend/app/AI/Contracts/AITool.php
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\AI\Contracts;

interface AITool
{
    public function name(): string;

    public function description(): string;

    public function schema(): array;

    public function execute(array $arguments, ?array $user = null, ?\PDO $pdo = null): array;
}
