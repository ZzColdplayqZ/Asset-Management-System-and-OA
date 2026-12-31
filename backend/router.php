<?php
/**
 * 本机开发用路由脚本（PHP 内置服务器）：
 *   php -S 127.0.0.1:8765 -t <仓库根目录> backend/router.php
 * 作用：静态文件直接返回；/backend/index.php 交给 API；/backend 下其余 php/配置/数据一律拒绝。
 */

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = urldecode($uri === null ? '/' : $uri);

// 与 Nginx 部署一致：根路径统一进入内网 IP 免登入口
if ($path === '/' || $path === '/index.html') {
    header('Cache-Control: no-store');
    header('Location: /backend/index.php?action=auth.ip_entry');
    return true;
}

if ($path === '/backend/index.php') {
    require __DIR__ . '/index.php';
    return true;
}

if (strpos($path, '/backend/') === 0) {
    $real = realpath(__DIR__ . substr($path, strlen('/backend')));
    $backendDir = realpath(__DIR__);
    if ($real === false || $backendDir === false || strpos($real, $backendDir) !== 0 || is_dir($real)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
        return true;
    }
    if ($path !== '/backend/index.php' && !in_array(pathinfo($real, PATHINFO_EXTENSION), array('css', 'js', 'png', 'jpg', 'svg'), true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
        return true;
    }
}

return false;
