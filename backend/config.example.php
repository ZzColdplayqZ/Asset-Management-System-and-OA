<?php
/**
 * 复制为 backend/config.php 并按实际环境修改（config.php 已被 .gitignore 忽略，不会提交）。
 * 也可以通过环境变量 AMS_DB_HOST / AMS_DB_PORT / AMS_DB_NAME / AMS_DB_USER / AMS_DB_PASS 覆盖。
 */
return array(
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => 'asset_oa',
    'db_user' => 'asset_oa',
    'db_pass' => '请填写数据库密码',
    // 附件上传目录（需可写），默认 backend/storage/uploads
    // 'upload_dir' => '/www/wwwroot/192.168.1.87/backend/storage/uploads',
    'max_upload_bytes' => 20 * 1024 * 1024,
);
