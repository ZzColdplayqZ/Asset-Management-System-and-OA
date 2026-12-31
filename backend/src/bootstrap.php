<?php
/**
 * AMS·OA 后端公共引导：配置读取、PDO 连接、JSON 响应辅助。
 * 兼容 PHP 7.4+（宝塔常见环境）与 PHP 8.x。
 */

if (!defined('AMS_BACKEND_DIR')) {
    define('AMS_BACKEND_DIR', dirname(__DIR__));
}

class ApiError extends Exception
{
    public $status;

    public function __construct($message, $status = 400)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

function ams_config()
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $defaults = array(
        'db_host' => getenv('AMS_DB_HOST') !== false ? getenv('AMS_DB_HOST') : '127.0.0.1',
        'db_port' => getenv('AMS_DB_PORT') !== false ? getenv('AMS_DB_PORT') : '3306',
        'db_name' => getenv('AMS_DB_NAME') !== false ? getenv('AMS_DB_NAME') : 'asset_oa',
        'db_user' => getenv('AMS_DB_USER') !== false ? getenv('AMS_DB_USER') : 'root',
        'db_pass' => getenv('AMS_DB_PASS') !== false ? getenv('AMS_DB_PASS') : '',
        'upload_dir' => AMS_BACKEND_DIR . '/storage/uploads',
        'max_upload_bytes' => 20 * 1024 * 1024,
        // ---- Portal 认证 → AMS 登录 ----
        // AMS·OA 认证模式：Portal 认证（默认开启强制登录）。开启后除 auth.* 外的接口都要求有效会话；未登录访问页面跳 prototype/login.html
        'auth_required' => filter_var(getenv('AMS_AUTH_REQUIRED') !== false ? getenv('AMS_AUTH_REQUIRED') : 'true', FILTER_VALIDATE_BOOLEAN),
        // Portal 设备在线表（本地模拟用 JSON 文件；接入真实设备时改为设备查询/radius 日志维护的同一结构）
        'portal_online_file' => getenv('AMS_PORTAL_ONLINE_FILE') !== false ? getenv('AMS_PORTAL_ONLINE_FILE') : (AMS_BACKEND_DIR . '/storage/portal_online.json'),
        // 允许调用 auth.portal_ticket 的 Portal 页面来源（逗号分隔，* 表示任意）
        'portal_origin' => getenv('AMS_PORTAL_ORIGIN') !== false ? getenv('AMS_PORTAL_ORIGIN') : '*',
        // 登录页“前往 Portal 认证”按钮的地址
        'portal_login_url' => getenv('AMS_PORTAL_LOGIN_URL') !== false ? getenv('AMS_PORTAL_LOGIN_URL') : '',
        'portal_ticket_ttl' => 60,
        'session_cookie' => 'ams_session',
        'session_ttl' => 28800,
        // 统一访问主机名（如 auth.qlcs.com）：访问 IP 等其他主机名时由后端/静态页跳转到该主机名，保证登录 Cookie 共用；留空不限制
        'canonical_host' => getenv('AMS_CANONICAL_HOST') !== false ? getenv('AMS_CANONICAL_HOST') : '',
        // 超级管理员（跳过 Portal 认证直接登录，不在组织成员中显示；首次请求自动写入 app_settings.super_admin）
        'super_admin_username' => getenv('AMS_SUPER_ADMIN') !== false ? getenv('AMS_SUPER_ADMIN') : 'admin',
        'super_admin_password' => getenv('AMS_SUPER_ADMIN_PASSWORD') !== false ? getenv('AMS_SUPER_ADMIN_PASSWORD') : 'admin123',
        // 本地无 Portal 设备模拟时可设为 true 跳过在线表核验（生产环境保持 false）
        'portal_skip_online_check' => filter_var(getenv('AMS_PORTAL_SKIP_ONLINE_CHECK') !== false ? getenv('AMS_PORTAL_SKIP_ONLINE_CHECK') : 'false', FILTER_VALIDATE_BOOLEAN),
    );
    $file = AMS_BACKEND_DIR . '/config.php';
    if (is_file($file)) {
        $local = require $file;
        if (is_array($local)) {
            $defaults = array_merge($defaults, $local);
        }
    }
    $cfg = $defaults;
    return $cfg;
}

function ams_db()
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $cfg = ams_config();
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';port=' . $cfg['db_port'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ));
    } catch (PDOException $e) {
        throw new ApiError('数据库连接失败：' . $e->getMessage(), 503);
    }
    return $pdo;
}

function ams_json_out($data, $status = 200)
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ams_read_json_body()
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return array();
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('请求体不是合法的 JSON 对象');
    }
    return $data;
}

function ams_jdecode($text, $fallback = null)
{
    if ($text === null || $text === '') {
        return $fallback;
    }
    $data = json_decode($text, true);
    return is_array($data) ? $data : $fallback;
}

function ams_jencode($value)
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
