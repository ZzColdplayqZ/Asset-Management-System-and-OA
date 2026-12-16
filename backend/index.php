<?php
/**
 * AMS·OA API 入口。
 * 用法：backend/index.php?action=<动作>，POST 请求体为 JSON（上传接口为 multipart/form-data）。
 *
 * GET  action=state            读取整域状态（成员/模板/审批/员工 OA 单/资产/配置）
 * GET  action=health           健康检查
 * GET  action=uploads.get&id=  下载附件
 * POST action=members.save     {members:[...]}
 * POST action=templates.save   {templates:[...]}
 * POST action=approvals.save   {approvals:[...]}
 * POST action=assets.save      {assets:[...]}
 * POST action=config.save      {config:{...}}
 * POST action=requests.create  {type,subject,asset,date,attachments:[...]}
 * POST action=uploads.create   multipart: file
 */

@ini_set('display_errors', '0');
error_reporting(E_ALL);
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/Store.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $action = isset($_GET['action']) ? (string) $_GET['action'] : '';
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
    $store = new Store(ams_db());

    switch ($action) {
        case 'health':
            $store->fetchMembers();
            ams_json_out(array('ok' => true, 'db' => true, 'php' => PHP_VERSION));
            break;

        case 'state':
            ams_json_out($store->state());
            break;

        case 'members.save':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveMembers(isset($body['members']) ? $body['members'] : array()));
            break;

        case 'templates.save':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveTemplates(isset($body['templates']) ? $body['templates'] : array()));
            break;

        case 'approvals.save':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveApprovals(isset($body['approvals']) ? $body['approvals'] : array()));
            break;

        case 'assets.save':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveAssets(isset($body['assets']) ? $body['assets'] : array()));
            break;

        case 'config.save':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveConfig(isset($body['config']) ? $body['config'] : array()));
            break;

        case 'requests.create':
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true, 'ticket' => $store->createRequest($body)));
            break;

        case 'uploads.create':
            if (!isset($_FILES['file'])) {
                throw new ApiError('缺少上传文件字段 file');
            }
            ams_json_out(array('ok' => true, 'file' => $store->saveAttachment($_FILES['file'])));
            break;

        case 'uploads.get':
            $store->getAttachment(isset($_GET['id']) ? $_GET['id'] : '');
            break;

        default:
            throw new ApiError('未知的 action：' . $action, 404);
    }
} catch (ApiError $e) {
    ams_json_out(array('ok' => false, 'error' => $e->getMessage()), $e->status);
} catch (PDOException $e) {
    error_log('[AMS API] PDO: ' . $e->getMessage());
    ams_json_out(array('ok' => false, 'error' => '数据库操作失败：' . $e->getMessage()), 500);
} catch (Throwable $e) {
    error_log('[AMS API] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    ams_json_out(array('ok' => false, 'error' => '服务器内部错误：' . $e->getMessage()), 500);
}
