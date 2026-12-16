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
