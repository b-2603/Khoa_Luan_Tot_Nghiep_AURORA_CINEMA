<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: pos/backend/app/Support/Database.php
 * - Thuộc: Phân hệ POS (Bán vé, Bắp nước tại quầy, VietQR–SePay & Đổi vé QR) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\Support;

use mysqli;
use RuntimeException;

class Database // Lớp Controller/Service xử lý nghiệp vụ: Database
{
    public static function connect(): mysqli
    {
        $hostingCfgFile = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'hosting-config.php';
        $hostingCfg = is_file($hostingCfgFile) ? (require $hostingCfgFile) : [];
        $hostingDb = (is_array($hostingCfg) && isset($hostingCfg['db']) && is_array($hostingCfg['db'])) ? $hostingCfg['db'] : [];

        $host = (string) ($hostingDb['host'] ?? ($_ENV['DB_HOST'] ?? '127.0.0.1'));
        $port = (int) ($hostingDb['port'] ?? ($_ENV['DB_PORT'] ?? 3306));
        $database = (string) ($hostingDb['database'] ?? ($_ENV['DB_DATABASE'] ?? 'aurora_db'));
        $username = (string) ($hostingDb['username'] ?? ($_ENV['DB_USERNAME'] ?? 'root'));
        $password = (string) (array_key_exists('password', $hostingDb) ? $hostingDb['password'] : ($_ENV['DB_PASSWORD'] ?? ''));

        $connection = new mysqli($host, $username, $password, $database, $port);

        if ($connection->connect_error) {
            throw new RuntimeException('Không thể kết nối MySQL: ' . $connection->connect_error);
        }

        $connection->set_charset('utf8');

        return $connection;
    }
}
