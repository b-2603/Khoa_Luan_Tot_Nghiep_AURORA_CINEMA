<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Support/Database.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

class Database // Lớp Controller/Service xử lý nghiệp vụ: Database
{
    private static $connection = null;

    public static function connect()
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $config = require __DIR__ . '/../../config/app.php';
        $dbConfig = $config['db'];
        $timezone = isset($config['timezone']) ? $config['timezone'] : 'Asia/Ho_Chi_Minh';
        if (!date_default_timezone_set($timezone)) {
            throw new Exception('Múi giờ TMS không hợp lệ: ' . $timezone);
        }
        $dbTimezone = isset($config['db_timezone']) ? $config['db_timezone'] : '+07:00';
        if (!preg_match('/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $dbTimezone)) {
            throw new Exception('Múi giờ MySQL TMS không hợp lệ.');
        }

        $hostingCfgFile = dirname(dirname(dirname(dirname(__FILE__)))) . DIRECTORY_SEPARATOR . 'hosting-config.php';
        $hostingCfg = is_file($hostingCfgFile) ? (require $hostingCfgFile) : array();
        $hostingDb = (is_array($hostingCfg) && isset($hostingCfg['db']) && is_array($hostingCfg['db'])) ? $hostingCfg['db'] : array();

        $host = isset($hostingDb['host']) ? (string) $hostingDb['host'] : (isset($_ENV['DB_HOST']) ? $_ENV['DB_HOST'] : $dbConfig['host']);
        $port = isset($hostingDb['port']) ? (int) $hostingDb['port'] : (isset($_ENV['DB_PORT']) ? (int) $_ENV['DB_PORT'] : $dbConfig['port']);
        $database = isset($hostingDb['database']) ? (string) $hostingDb['database'] : (isset($_ENV['DB_DATABASE']) ? $_ENV['DB_DATABASE'] : $dbConfig['database']);
        $username = isset($hostingDb['username']) ? (string) $hostingDb['username'] : (isset($_ENV['DB_USERNAME']) ? $_ENV['DB_USERNAME'] : $dbConfig['username']);
        $password = array_key_exists('password', $hostingDb) ? (string) $hostingDb['password'] : (isset($_ENV['DB_PASSWORD']) ? $_ENV['DB_PASSWORD'] : $dbConfig['password']);

        $mysqli = @new mysqli($host, $username, $password, $database, $port);

        if ($mysqli->connect_error) {
            // Thử kết nối tạo database nếu database chưa tồn tại
            $rootConn = @new mysqli($host, $username, $password, '', $port);
            if (!$rootConn->connect_error) {
                $rootConn->query("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8 COLLATE utf8_unicode_ci");
                $rootConn->close();
                $mysqli = @new mysqli($host, $username, $password, $database, $port);
            }
        }

        if ($mysqli->connect_error) {
            throw new Exception('Không thể kết nối MySQL TMS: ' . $mysqli->connect_error);
        }

        $mysqli->set_charset('utf8');
        if (!$mysqli->query("SET time_zone = '" . $dbTimezone . "'")) {
            throw new Exception('Không thể đặt múi giờ MySQL cho TMS: ' . $mysqli->error);
        }
        self::$connection = $mysqli;

        return self::$connection;
    }
}
