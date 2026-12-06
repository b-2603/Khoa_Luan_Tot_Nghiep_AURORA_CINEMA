<?php
/**
 * AURORA CINEMA - Cau hinh tap trung khi trien khai len Shared Hosting (cPanel)
 *
 * Huong dan:
 * 1. Sao chep file nay thanh "hosting-config.php" trong cung thu muc goc (public_html/).
 * 2. Dien thong tin MySQL do cPanel cap (Host thuong la localhost, User/DB co tien to cPanel).
 * 3. Ca 4 phan he Backend (Customer, POS, TMS, EMS) se tu dong doc file nay.
 */
return array(
    'db' => array(
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'aurora_db',
        'username' => 'root',
        'password' => '',
    ),
    // De trong '' de tu dong nhan theo ten mien dang truy cap (vd: https://tenmien.vn)
    'site_url' => '',
);

