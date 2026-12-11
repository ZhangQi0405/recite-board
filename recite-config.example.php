<?php

// 先在 Web 服务器禁止访问配置文件，再复制为同目录的 recite-config.php。
if (!defined('RECITE_CONFIG_ACCESS')) {
    http_response_code(404);
    exit;
}

return [
    'db_dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=YOUR_DATABASE;charset=utf8mb4',
    'db_user' => 'YOUR_DATABASE_USER',
    'db_password' => '',
    'edit_password_hash' => '',
    // 仅供本机测试；正式网站保留 false 并启用 HTTPS。
    'allow_http' => false,
];
