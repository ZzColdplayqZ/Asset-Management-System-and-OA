<?php
/**
 * 初始化数据库并写入演示数据。
 *
 * 用法（仅命令行）：
 *   php backend/seed.php --fresh        # 重建所有表并写入 seed-data.php 的演示数据
 *   php backend/seed.php                # 仅给空表写入演示数据（已有数据的表跳过）
 *   php backend/seed.php --force        # 不重建表，但覆盖写入演示数据
 *
 * 数据库连接读取 backend/config.php 或环境变量 AMS_DB_HOST / AMS_DB_PORT / AMS_DB_NAME / AMS_DB_USER / AMS_DB_PASS。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'seed.php 只能在命令行运行';
    exit(1);
}

require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/Store.php';

$args = isset($argv) ? $argv : array();
$fresh = in_array('--fresh', $args, true);
$force = in_array('--force', $args, true);
$cfg = ams_config();

function seed_run_schema($cfg)
{
    $sql = file_get_contents(AMS_BACKEND_DIR . '/schema.sql');
    if ($sql === false) {
        fwrite(STDERR, "无法读取 schema.sql\n");
        exit(1);
    }
    $lines = preg_split('/\r\n|\r|\n/', $sql);
    $clean = array();
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $clean[] = $line;
    }
    $statements = array_filter(array_map('trim', explode(';', implode("\n", $clean))), function ($s) {
        return $s !== '';
    });
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';port=' . $cfg['db_port'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    foreach ($statements as $stmt) {
        $pdo->exec($stmt);
    }
    return $pdo;
}

if ($fresh) {
    seed_run_schema($cfg);
    echo "[schema] 已按 schema.sql 重建全部表\n";
}

$pdo = ams_db();

if (!$fresh) {
    // 表不存在时自动建表
    try {
        $pdo->query('SELECT 1 FROM members LIMIT 1');
    } catch (Exception $e) {
        seed_run_schema($cfg);
        $pdo = ams_db();
        echo "[schema] 检测到表结构不存在，已按 schema.sql 初始化\n";
    }
}

$seed = require __DIR__ . '/seed-data.php';
$store = new Store($pdo);

function seed_table_count($pdo, $table)
{
    try {
        return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

$domains = array(
    'members' => array('table' => 'members', 'apply' => function ($store, $rows) { $store->saveMembers($rows); }),
    'templates' => array('table' => 'oa_templates', 'apply' => function ($store, $rows) { $store->saveTemplates($rows); }),
    'approvals' => array('table' => 'oa_requests', 'apply' => function ($store, $rows) { $store->saveApprovals($rows); }),
    'tickets' => array('table' => 'oa_requests', 'apply' => function ($store, $rows) { $store->saveTickets($rows); }),
    'assets' => array('table' => 'assets', 'apply' => function ($store, $rows) { $store->saveAssets($rows); }),
    'config' => array('table' => 'app_settings', 'apply' => function ($store, $rows) { $store->saveConfig($rows); }),
);

foreach ($domains as $name => $meta) {
    $count = seed_table_count($pdo, $meta['table']);
    $shouldRun = $force || $fresh || $count === 0;
    if ($name === 'tickets') {
        $ticketCount = (int) $pdo->query('SELECT COUNT(*) FROM oa_requests WHERE visible_in_approvals = 0')->fetchColumn();
        $shouldRun = $force || $fresh || $ticketCount === 0;
    }
    if ($name === 'config') {
        $shouldRun = true; // 配置写入使用 upsert，重复执行安全
    }
    if (!$shouldRun) {
        echo "[seed] {$name}: 已有数据，跳过（共 {$count} 行）\n";
        continue;
    }
    if (!isset($seed[$name])) {
        continue;
    }
    call_user_func($meta['apply'], $store, $seed[$name]);
    echo "[seed] {$name}: 已写入 " . count($seed[$name]) . " 条\n";
}

// 已发布模板生成版本快照
try {
    $rows = $pdo->query("SELECT * FROM oa_templates WHERE status = 'published'")->fetchAll();
    $ver = $pdo->prepare('INSERT INTO oa_template_versions (template_id, version, name, description, status, fields_json, flow_json) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE published_at = published_at');
    foreach ($rows as $r) {
        $ver->execute(array($r['id'], $r['version'], $r['name'], $r['description'], $r['status'], $r['fields_json'], $r['flow_json']));
    }
} catch (Exception $e) {
    // 忽略版本快照失败
}

echo "[done] 数据库 {$cfg['db_name']} 初始化完成\n";
