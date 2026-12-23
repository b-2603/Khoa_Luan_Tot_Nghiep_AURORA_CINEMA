<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/backend/config/oauth.php
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: OAuth 2.0 (Google/Facebook)
 */

return [
    'frontend_url' => env('CUSTOMER_FRONTEND_URL', 'http://localhost:3000'),
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID', ''),
        'client_secret' => env('GOOGLE_CLIENT_SECRET', ''),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', 'http://localhost/AURORA%20CINEMA/customer/backend/public/api.php?action=oauth_callback&provider=google'),
    ],
    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID', ''),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET', ''),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v25.0'),
        'redirect_uri' => env('FACEBOOK_REDIRECT_URI', 'http://localhost/AURORA%20CINEMA/customer/backend/public/api.php?action=oauth_callback&provider=facebook'),
    ],
];
