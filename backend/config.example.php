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

    // ---- Portal 认证 → AMS 登录 ----
    // 开启后：除 auth.* 外的接口都要求有效会话；未登录访问页面跳 prototype/login.html
    'auth_required' => true,
    // Portal 页面来源（允许跨域调用 auth.portal_ticket），多个用逗号分隔，* 表示任意（生产建议写具体 Portal 地址）
    'portal_origin' => 'http://portal.example.com',
    // 登录页“前往 Portal 认证”按钮地址（填写自定义后的 Portal 登录页 logon.htm 地址）
    'portal_login_url' => 'http://portal.example.com/logon.htm',
    // Portal 设备在线表文件：{"客户端IP":"Portal账号"}；生产由定时脚本从 H3C 设备查询/Radius 计费日志生成
    // 'portal_online_file' => '/www/wwwroot/192.168.1.87/backend/storage/portal_online.json',
    'portal_ticket_ttl' => 60,
    'session_cookie' => 'ams_session',
    'session_ttl' => 28800,
    // 统一访问主机名（如 'auth.qlcs.com'）：访问服务器 IP 等其他主机名时自动跳转到该主机名，两个地址共用同一登录状态；留空关闭（本地开发/回环地址始终不跳转）
    'canonical_host' => '',
    // 本地无 Portal 设备模拟时可设为 true 跳过在线表核验（生产必须保持 false）
    'portal_skip_online_check' => false,
);
