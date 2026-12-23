<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/backend/app/Models/User.php
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable // Lớp Controller/Service xử lý nghiệp vụ: User
{
    use HasFactory;

    protected $fillable = [
        'staff_code',
        'name',
        'email',
        'password',
        'google_id',
        'facebook_id',
        'avatar',
        'role',
        'department',
        'phone',
        'join_date',
        'status',
        'performance_score'
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];
}
