<?php
/**
 * AMS·OA API 入口。
 * 用法：backend/index.php?action=<动作>，POST 请求体为 JSON（上传接口为 multipart/form-data）。
 *
 * GET  action=state                读取整域状态（成员/模板/审批/员工 OA 单/资产/配置/会话）
 * GET  action=health               健康检查
 * GET  action=uploads.get&id=      下载附件
 * GET  action=auth.me              当前登录用户
 * GET  action=auth.portal_login&ticket=...   Portal 票据换会话并跳转员工主页
 * GET  action=auth.logout          退出登录
 * POST action=auth.portal_ticket   {username}  Portal 认证成功后签发一次性票据
 * POST action=members.save         {members:[...]}
 * POST action=templates.save       {templates:[...]}
 * POST action=approvals.save       {approvals:[...]}
 * POST action=assets.save          {assets:[...]}
 * POST action=config.save          {config:{...}}
 * POST action=requests.create      {type,subject,asset,date,attachments:[...]}
 * POST action=uploads.create       multipart: file
 */

@ini_set('display_errors', '0');
error_reporting(E_ALL);
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/Store.php';

$amsCfg = ams_config();

/* ---- 统一登录入口：直接访问服务器 IP 等非规范主机名时跳转到 canonical_host，保证同一浏览器共用登录 Cookie ---- */
$amsCanonicalHost = strtolower(trim((string) (isset($amsCfg['canonical_host']) ? $amsCfg['canonical_host'] : '')));
if ($amsCanonicalHost !== '' && !empty($_SERVER['HTTP_HOST'])) {
    $amsReqHostRaw = strtolower(trim((string) $_SERVER['HTTP_HOST']));
    $amsReqHostOnly = preg_replace('/:\d+$/', '', $amsReqHostRaw);
    $amsReqPort = '';
    if (preg_match('/:(\d+)$/', $amsReqHostRaw, $amsPortMatch)) {
        $amsReqPort = (string) $amsPortMatch[1];
    }
    $amsIsLoopback = in_array($amsReqHostOnly, array('127.0.0.1', 'localhost', '::1', '[::1]'), true);
    if ($amsReqHostOnly !== '' && !$amsIsLoopback && $amsReqHostOnly !== $amsCanonicalHost) {
        $amsReqScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $amsPortPart = ($amsReqPort !== '' && $amsReqPort !== '80' && $amsReqPort !== '443') ? (':' . $amsReqPort) : '';
        $amsReqUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        header('Cache-Control: no-store');
        header('Location: ' . $amsReqScheme . '://' . $amsCanonicalHost . $amsPortPart . $amsReqUri, true, 302);
        exit;
    }
}

/* ---- CORS（Portal 页面可能位于设备域名或独立 Portal 站点，与 AMS 不同源） ---- */
$amsOrigin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
$allowOrigins = array_filter(array_map('trim', explode(',', (string) $amsCfg['portal_origin'])));
if ($amsOrigin !== '' && (in_array('*', $allowOrigins, true) || in_array($amsOrigin, $allowOrigins, true))) {
    header('Access-Control-Allow-Origin: ' . (in_array('*', $allowOrigins, true) ? '*' : $amsOrigin));
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Vary: Origin');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** 当前请求来源 IP（真实部署在 Nginx/同机 PHP-FPM 后时 REMOTE_ADDR 即客户端 IP）。 */
function ams_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $cfg = ams_config();
    // 本地开发/测试：config.php 设置 dev_test_ip=true 时，本机请求可通过 ams_dev_ip Cookie 模拟客户端 IP
    if (!empty($cfg['dev_test_ip']) && in_array($ip, array('127.0.0.1', '::1'), true)) {
        $fake = isset($_COOKIE['ams_dev_ip']) ? (string) $_COOKIE['ams_dev_ip'] : '';
        if (filter_var($fake, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = $fake;
        }
    }
    return Store::normalizeClientIp($ip);
}

/** 当前会话成员（Cookie 中的 session_id 查库，过期/离职返回 null）。 */
function ams_current_member($store)
{
    $cfg = ams_config();
    $cookieName = $cfg['session_cookie'];
    $sid = isset($_COOKIE[$cookieName]) ? (string) $_COOKIE[$cookieName] : '';
    return $store->getSessionMember($sid);
}

/** 写入非会话标记 Cookie（不传 TTL 时为浏览器会话级 Cookie）。 */
function ams_set_flag_cookie($name, $value, $ttl = 0)
{
    $expires = $ttl > 0 ? time() + (int) $ttl : 0;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    if (PHP_VERSION_ID >= 70300) {
        setcookie($name, (string) $value, array(
            'expires' => $expires,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ));
    } else {
        setcookie($name, (string) $value, $expires, '/', '', $secure, true);
    }
    $_COOKIE[$name] = (string) $value;
}

function ams_clear_flag_cookie($name)
{
    if (PHP_VERSION_ID >= 70300) {
        setcookie($name, '', array('expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax'));
    } else {
        setcookie($name, '', time() - 3600, '/');
    }
    unset($_COOKIE[$name]);
}

/** 当前 IP 未在 Portal 在线表时的跳转地址（按 IP 网段规则，无匹配用默认地址，再回退 config portal_login_url）。 */
function ams_effective_portal_login_url($store, $cfg)
{
    $url = $store->portalLoginRedirectUrlForIp(ams_client_ip());
    if ($url === '') {
        $url = (string) $cfg['portal_login_url'];
    }
    return $url;
}

/** 由当前网段对应的 Portal 服务器基地址推导登录/改密提交地址（logon.cgi）。 */
function ams_portal_logon_url($portalUrl)
{
    $url = trim((string) $portalUrl);
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return '';
    }
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['host'])) {
        return '';
    }
    $scheme = isset($p['scheme']) ? strtolower((string) $p['scheme']) : 'http';
    $base = $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    $path = isset($p['path']) ? (string) $p['path'] : '/';
    if (preg_match('/\.(?:htm|html|cgi|jsp|php)$/i', $path)) {
        $path = preg_replace('#/[^/]*$#', '/', $path);
    }
    if ($path === '' || substr($path, -1) !== '/') {
        $path .= '/';
    }
    return $base . $path . 'logon.cgi';
}

/** 后端访问目标 Portal 服务器（POST application/x-www-form-urlencoded）。 */
function ams_http_post_form($url, $postData, $timeout = 10)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_HTTPHEADER => array('Content-Type: application/x-www-form-urlencoded'),
            CURLOPT_CONNECTTIMEOUT => min(5, (int) $timeout),
            CURLOPT_TIMEOUT => (int) $timeout,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
        ));
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false) {
            return array('ok' => false, 'error' => $err !== '' ? $err : 'curl 请求失败');
        }
        return array('ok' => true, 'status' => $code, 'body' => (string) $body);
    }
    $ctx = stream_context_create(array(
        'http' => array(
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $postData,
            'timeout' => (int) $timeout,
            'ignore_errors' => true,
        ),
        'ssl' => array('verify_peer' => false, 'verify_peer_name' => false),
    ));
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return array('ok' => false, 'error' => '无法连接目标服务器');
    }
    return array('ok' => true, 'status' => 0, 'body' => (string) $body);
}

/** 强制登录（auth_required 开启时）。 */
function ams_require_login($store)
{
    $cfg = ams_config();
    $member = ams_current_member($store);
    if ($cfg['auth_required'] && !$member) {
        throw new ApiError('未登录或会话已过期', 401);
    }
    return $member;
}

/** 强制登录并校验角色权限点（RBAC）：无权限返回 403。 */
function ams_require_permission($store, $permission)
{
    $member = ams_require_login($store);
    if (!Store::memberHasPermission($member, $permission)) {
        throw new ApiError('无权限执行该操作：需要管理员角色（' . $permission . '）', 403);
    }
    return $member;
}

function ams_set_session_cookie($sid, $ttl)
{
    $cfg = ams_config();
    $cookieName = $cfg['session_cookie'];
    if (PHP_VERSION_ID >= 70300) {
        setcookie($cookieName, $sid, array(
            'expires' => time() + $ttl,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            // 内网 HTTP 部署时不加 secure；启用 HTTPS 后可打开
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        ));
    } else {
        setcookie($cookieName, $sid, time() + $ttl, '/', '', false, true);
    }
}

function ams_clear_session_cookie()
{
    $cfg = ams_config();
    $cookieName = $cfg['session_cookie'];
    if (PHP_VERSION_ID >= 70300) {
        setcookie($cookieName, '', array('expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax'));
    } else {
        setcookie($cookieName, '', time() - 3600, '/');
    }
}

/** 登录成功后的跳转目标：只允许站点内的相对路径，防开放重定向。 */
function ams_safe_next($next, $default)
{
    $next = trim((string) $next);
    if ($next === '' || strpos($next, "\n") !== false || strpos($next, "\r") !== false) {
        return $default;
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $next) || strpos($next, '//') === 0 || strpos($next, '\\') !== false) {
        return $default;
    }
    if (strpos($next, '/') !== 0) {
        return $default;
    }
    return $next;
}

try {
    $action = isset($_GET['action']) ? (string) $_GET['action'] : '';
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
    $store = new Store(ams_db());
    $authRequired = (bool) $amsCfg['auth_required'];

    switch ($action) {
        case 'health':
            $store->fetchMembers();
            ams_json_out(array('ok' => true, 'db' => true, 'php' => PHP_VERSION));
            break;

        case 'state':
            // 默认每 refreshInterval 分钟（默认 60）到期自动刷新一次 Portal 在线表
            try {
                $store->portalAutoRefreshIfDue();
            } catch (Exception $e) {
                // 自动刷新失败不影响页面状态读取
            }
            $member = ams_current_member($store);
            $portalLoginUrl = ams_effective_portal_login_url($store, $amsCfg);
            $portalLogonUrl = ams_portal_logon_url($portalLoginUrl);
            if ($authRequired && !$member) {
                // 未登录时不返回业务数据，只告知前端去登录页
                ams_json_out(array(
                    'ok' => true,
                    'authRequired' => true,
                    'session' => null,
                    'portalLoginUrl' => $portalLoginUrl,
                    'portalLogonUrl' => $portalLogonUrl,
                ));
            }
            $state = $store->state($member, $authRequired, isset($_GET['view']) && $_GET['view'] === 'employee');
            $state['portalLoginUrl'] = $portalLoginUrl;
            $state['portalLogonUrl'] = $portalLogonUrl;
            ams_json_out($state);
            break;

        /* ---------- 登录认证 ---------- */

        case 'auth.me':
            $member = ams_current_member($store);
            if (!$member) {
                ams_json_out(array('ok' => false, 'error' => '未登录', 'authRequired' => $authRequired), 401);
            }
            ams_json_out(array('ok' => true, 'user' => Store::stripMemberSecret($member)));
            break;

        case 'auth.local_login':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 登录', 405);
            }
            $body = ams_read_json_body();
            $username = isset($body['username']) ? trim((string) $body['username']) : '';
            $password = isset($body['password']) ? (string) $body['password'] : '';
            $admin = $store->verifySuperAdmin($username, $password);
            if (!$admin) {
                throw new ApiError('账号或密码错误', 401);
            }
            $clientIp = ams_client_ip();
            $sid = $store->createSession($admin, 'admin', $clientIp);
            ams_set_session_cookie($sid, (int) $amsCfg['session_ttl']);
            ams_clear_flag_cookie('ams_ip_deny_user');
            ams_clear_flag_cookie('ams_ip_suppress');
            ams_json_out(array('ok' => true, 'user' => $admin));
            break;

        case 'auth.portal_ticket':
            $body = ams_read_json_body();
            $username = isset($body['username']) ? trim((string) $body['username']) : '';
            $phone = isset($body['phone']) ? trim((string) $body['phone']) : '';
            $clientIp = ams_client_ip();
            $ticket = $store->createPortalTicket($username, $clientIp, $phone);
            // 调用方（Portal 成功页）据此拼装 auth.portal_login 地址
            $basePath = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])) : '/backend';
            $ticket['loginUrl'] = rtrim($basePath, '/') . '/index.php?action=auth.portal_login&ticket=' . rawurlencode($ticket['ticket']);
            ams_json_out(array('ok' => true) + $ticket);
            break;

        case 'auth.portal_login':
            $ticketValue = isset($_GET['ticket']) ? (string) $_GET['ticket'] : '';
            $next = ams_safe_next(isset($_GET['next']) ? $_GET['next'] : '', '../prototype/index.html');
            $clientIp = ams_client_ip();
            try {
                // 通过 Portal 认证成功回跳时触发一次在线表更新（按最小间隔节流），再核验在线记录并直接进入主页
                $store->refreshPortalOnlineTable(false, 'portal');
                $cred = $store->consumePortalTicket($ticketValue, $clientIp);
                $username = $cred['username'];
                $phone = $cred['phone'];
                if (!$store->verifyPortalOnline($clientIp, $username, $phone)) {
                    throw new ApiError('Portal 设备在线记录中未找到该账号（' . $username . '），请重新连接网络完成 Portal 认证', 403);
                }
                $resolved = $store->resolvePortalMember($username, $phone);
                $member = $resolved['member'];
                if ($member['status'] === '离职') {
                    throw new ApiError('账号「' . $username . '」已离职，无法登录', 403);
                }
                $sid = $store->createSession($member, $username, $clientIp);
                ams_set_session_cookie($sid, (int) $amsCfg['session_ttl']);
                ams_clear_flag_cookie('ams_ip_deny_user');
                ams_clear_flag_cookie('ams_ip_suppress');
                header('Cache-Control: no-store');
                header('Location: ' . $next);
                exit;
            } catch (ApiError $e) {
                header('Cache-Control: no-store');
                $errNext = ams_safe_next(isset($_GET['next']) ? $_GET['next'] : '', '../prototype/index.html');
                header('Location: ../prototype/login.html?error=' . rawurlencode($e->getMessage()) . '&next=' . rawurlencode($errNext));
                exit;
            }
            break;

        case 'auth.logout':
            $cookieName = $amsCfg['session_cookie'];
            if (isset($_COOKIE[$cookieName])) {
                $store->deleteSession((string) $_COOKIE[$cookieName]);
            }
            ams_clear_session_cookie();
            ams_clear_flag_cookie('ams_ip_deny_user');
            // 退出后本浏览器本次会话不再立即自动 IP 免登（重新进入入口 retry=1 或重新 Portal 登录后清除）
            ams_set_flag_cookie('ams_ip_suppress', '1');
            header('Cache-Control: no-store');
            header('Location: ../prototype/login.html?logout=1');
            exit;

        /* ---------- 内网 IP 匹配 Portal 在线表免登 ---------- */

        case 'auth.ip_entry':
            $nextRaw = isset($_GET['next']) ? (string) $_GET['next'] : '/prototype/index.html';
            $next = ams_safe_next($nextRaw, '/prototype/index.html');
            $member = ams_current_member($store);
            if ($member) {
                header('Cache-Control: no-store');
                header('Location: ' . (strpos($next, '../') === 0 ? $next : $next));
                exit;
            }
            $retry = isset($_GET['retry']) && (string) $_GET['retry'] === '1';
            if ($retry) {
                ams_clear_flag_cookie('ams_ip_deny_user');
                ams_clear_flag_cookie('ams_ip_suppress');
            }
            if (!$retry && !empty($_COOKIE['ams_ip_suppress'])) {
                header('Cache-Control: no-store');
                header('Location: ../prototype/login.html?suppressed=1&next=' . rawurlencode($next));
                exit;
            }
            $clientIp = ams_client_ip();
            // 在线表超过刷新间隔（默认 60 分钟）时才自动采集刷新一次
            $store->portalAutoRefreshIfDue();
            $online = $store->portalOnlineUserByIp($clientIp, true);
            if (!$online) {
                // 不再跳转外部 Portal 页面：统一回到 AMS 登录页使用集成 Portal 登录表单
                $redirect = '../prototype/login.html?portal_required=1&next=' . rawurlencode($next);
                if (ams_effective_portal_login_url($store, $amsCfg) === '') {
                    $redirect = '../prototype/login.html?no_portal_rule=1&next=' . rawurlencode($next);
                }
                header('Cache-Control: no-store');
                header('Location: ' . $redirect);
                exit;
            }
            $portalUser = trim((string) $online['user']);
            $denyUser = isset($_COOKIE['ams_ip_deny_user']) ? rawurldecode((string) $_COOKIE['ams_ip_deny_user']) : '';
            if (!$retry && $denyUser !== '' && strcasecmp($denyUser, $portalUser) === 0) {
                header('Cache-Control: no-store');
                header('Location: ../prototype/login.html?ipdenied=1&next=' . rawurlencode($next));
                exit;
            }
            $lookup = $store->findExistingMemberByPortalUsername($portalUser);
            if ($lookup['matchedBy'] === 'ambiguous' || $lookup['matchedBy'] === 'password_mismatch') {
                // 同网络账号/同名多成员需用密码区分：转到登录页输入网络账号和密码（已在线时会先断开再重新认证）
                header('Cache-Control: no-store');
                header('Location: ../prototype/login.html?multi_account=1&next=' . rawurlencode($next));
                exit;
            }
            $memberUid = ($lookup['member'] && $lookup['member']['status'] !== '离职') ? (string) $lookup['member']['uid'] : '';
            $token = $store->createIpLoginToken($portalUser, $memberUid, $clientIp, $next);
            header('Cache-Control: no-store');
            header('Location: ../prototype/ip-confirm.html?token=' . rawurlencode($token));
            exit;

        case 'auth.ip_candidate':
            $token = isset($_GET['token']) ? (string) $_GET['token'] : '';
            $clientIp = ams_client_ip();
            try {
                $row = $store->getIpLoginToken($token, $clientIp);
            } catch (ApiError $e) {
                ams_json_out(array('ok' => false, 'error' => $e->getMessage(), 'expired' => true), 401);
            }
            $online = $store->portalOnlineUserByIp($clientIp, true);
            if (!$online || strcasecmp((string) $online['user'], (string) $row['portal_user']) !== 0) {
                ams_json_out(array('ok' => false, 'error' => 'Portal 登录状态已变化，请重新进入', 'expired' => true), 409);
            }
            $lookup = $store->findExistingMemberByPortalUsername((string) $row['portal_user']);
            $member = $lookup['member'];
            $bound = ($member && $member['status'] !== '离职');
            $notice = '';
            if (!$bound) {
                if ($lookup['matchedBy'] === 'ambiguous' || $lookup['matchedBy'] === 'password_mismatch') {
                    $notice = '网络账号「' . $row['portal_user'] . '」对应多个 AMS 成员，请返回登录页输入网络账号和密码登录以区分；如仍无法登录请联系管理员在「组织管理」中配置密码';
                } elseif ($member && $member['status'] === '离职') {
                    $notice = '网络账号「' . $row['portal_user'] . '」绑定的成员已离职，请联系管理员';
                } else {
                    $notice = '网络成功登录，账号「' . $row['portal_user'] . '」未绑定 AMS 成员，如需绑定请联系网络管理员。';
                }
            }
            ams_json_out(array(
                'ok' => true,
                'status' => $bound ? 'confirm' : 'unbound',
                'token' => $row['token'],
                'portalAccount' => (string) $row['portal_user'],
                'displayName' => $bound ? Store::maskPersonName($member['name']) : '',
                'dept' => $bound && isset($member['dept']) ? (string) $member['dept'] : '',
                'title' => $bound && isset($member['title']) ? (string) $member['title'] : '',
                'notice' => $notice,
            ));
            break;

        case 'auth.ip_confirm':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 确认登录', 405);
            }
            $body = ams_read_json_body();
            $token = isset($body['token']) ? (string) $body['token'] : '';
            $clientIp = ams_client_ip();
            $row = $store->consumeIpLoginToken($token, $clientIp);
            $online = $store->portalOnlineUserByIp($clientIp, true);
            if (!$online || strcasecmp((string) $online['user'], (string) $row['portal_user']) !== 0) {
                throw new ApiError('Portal 登录状态已变化，请重新进入', 409);
            }
            $lookup = $store->findExistingMemberByPortalUsername((string) $row['portal_user']);
            $member = $lookup['member'];
            if (!$member) {
                if ($lookup['matchedBy'] === 'ambiguous' || $lookup['matchedBy'] === 'password_mismatch') {
                    throw new ApiError('网络账号「' . $row['portal_user'] . '」对应多个 AMS 成员，请返回登录页输入网络账号和密码登录以区分；如仍无法登录请联系管理员在「组织管理」中配置密码', 403);
                }
                throw new ApiError('网络成功登录，账号「' . $row['portal_user'] . '」未绑定 AMS 成员，如需绑定请联系网络管理员。', 403);
            }
            if ($member['status'] === '离职') {
                throw new ApiError('账号「' . $row['portal_user'] . '」对应成员已离职，无法登录', 403);
            }
            $sid = $store->createSession($member, (string) $row['portal_user'], $clientIp);
            ams_set_session_cookie($sid, (int) $amsCfg['session_ttl']);
            ams_clear_flag_cookie('ams_ip_deny_user');
            ams_clear_flag_cookie('ams_ip_suppress');
            $next = ams_safe_next(isset($row['next_url']) ? (string) $row['next_url'] : '', '/prototype/index.html');
            ams_json_out(array('ok' => true, 'next' => $next, 'user' => Store::stripMemberSecret($member)));
            break;

        case 'auth.ip_reject':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 提交', 405);
            }
            $body = ams_read_json_body();
            $token = isset($body['token']) ? (string) $body['token'] : '';
            $clientIp = ams_client_ip();
            $row = $store->consumeIpLoginToken($token, $clientIp);
            ams_set_flag_cookie('ams_ip_deny_user', rawurlencode((string) $row['portal_user']));
            ams_clear_flag_cookie('ams_ip_suppress');
            $next = ams_safe_next(isset($row['next_url']) ? (string) $row['next_url'] : '', '/prototype/index.html');
            $redirect = '../prototype/login.html?ipdenied=1&next=' . rawurlencode($next);
            ams_json_out(array('ok' => true, 'redirect' => $redirect, 'portalAccount' => (string) $row['portal_user']));
            break;

        case 'auth.portal_login_precheck':
            // 登录页提交密码前先检测当前设备是否已通过 Portal 在线；force=1 时强制刷新在线表（用于确认已断开原网络认证）
            $clientIp = ams_client_ip();
            $forceCheck = isset($_GET['force']) && (string) $_GET['force'] === '1';
            if ($forceCheck) {
                $refreshCheck = $store->refreshPortalOnlineTable(true);
                if (empty($refreshCheck['ok'])) {
                    ams_json_out(array('ok' => false, 'error' => '无法刷新 Portal 在线表：' . (isset($refreshCheck['error']) ? (string) $refreshCheck['error'] : 'SSH 采集失败')), 502);
                }
            } else {
                try {
                    $store->portalAutoRefreshIfDue();
                } catch (Exception $e) {
                    // 自动刷新失败时仍按现有在线表判断
                }
            }
            $onlinePre = $store->portalOnlineUserByIp($clientIp, true);
            $portalLoginUrl = ams_effective_portal_login_url($store, $amsCfg);
            ams_json_out(array(
                'ok' => true,
                'online' => (bool) $onlinePre,
                'portalAccount' => $onlinePre ? trim((string) $onlinePre['user']) : '',
                'portalLoginUrl' => $portalLoginUrl,
                'portalLogonUrl' => ams_portal_logon_url($portalLoginUrl),
            ));
            break;

        case 'auth.portal_direct_login':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 登录', 405);
            }
            $body = ams_read_json_body();
            $username = isset($body['username']) ? trim((string) $body['username']) : '';
            $password = isset($body['password']) ? Store::normPassword($body['password']) : '';
            if ($username === '') {
                throw new ApiError('请输入网络账号', 400);
            }
            $next = ams_safe_next(isset($body['next']) ? (string) $body['next'] : '', '/prototype/index.html');
            $clientIp = ams_client_ip();
            // 登录前已在在线表中的设备不能用密码二次校验（防火墙对已在线 IP 的任意密码提交都会保持在线），直接拒绝
            $preOnline = $store->portalOnlineUserByIp($clientIp, false);
            if ($preOnline) {
                $preUser = trim((string) $preOnline['user']);
                if (strcasecmp($preUser, $username) === 0) {
                    throw new ApiError('当前设备已通过网络账号「' . $preUser . '」在线，无需输入密码登录；请重新打开 AMS 入口在登录人确认页进入，或先在防火墙断开网络认证后再使用密码登录', 409);
                }
                throw new ApiError('当前设备已通过网络账号「' . $preUser . '」在线，请使用该账号登录或先在防火墙断开原网络认证', 409);
            }
            // 浏览器已向当前网段对应的 Portal 服务器提交认证，这里强制刷新在线表并核验本机 IP 是否在线
            $refresh = $store->refreshPortalOnlineTable(true);
            if (empty($refresh['ok'])) {
                $errMsg = isset($refresh['error']) ? (string) $refresh['error'] : 'SSH 采集失败';
                throw new ApiError('无法刷新 Portal 在线表：' . $errMsg, 502);
            }
            $online = $store->portalOnlineUserByIp($clientIp, true);
            if (!$online) {
                throw new ApiError('网络认证失败：请检查网络账号和密码是否正确', 401);
            }
            $onlineUser = trim((string) $online['user']);
            if (strcasecmp($onlineUser, $username) !== 0) {
                throw new ApiError('当前设备已通过网络账号「' . $onlineUser . '」在线，请使用该账号登录或先在防火墙断开原网络认证', 409);
            }
            if ($password === '') {
                throw new ApiError('请输入网络密码', 400);
            }
            // 同名/同网络账号多成员：用后端保存的密码与本次登录密码比对区分
            $lookup = $store->findExistingMemberByPortalUsername($username, $password);
            $member = $lookup['member'];
            if (!$member) {
                if ($lookup['matchedBy'] === 'password_mismatch') {
                    throw new ApiError('网络账号「' . $username . '」对应多个 AMS 成员，当前密码未匹配到任何已登记密码，请联系管理员在「组织管理」中配置密码后再登录', 403);
                }
                if ($lookup['matchedBy'] === 'ambiguous') {
                    throw new ApiError('网络账号「' . $username . '」匹配到多个 AMS 成员，请联系管理员在「组织管理」中配置密码以区分', 403);
                }
                // 网络认证已成功（设备已上线可使用网络），仅未绑定 AMS 成员：不建立 AMS 会话、不退出网络认证，前端据此提示联系网络管理员
                ams_json_out(array(
                    'ok' => false,
                    'unbound' => true,
                    'networkLoggedIn' => true,
                    'portalAccount' => $username,
                    'error' => '网络成功登录，账号「' . $username . '」未绑定 AMS 成员，如需绑定请联系网络管理员。',
                ));
            }
            if ($member['status'] === '离职') {
                throw new ApiError('账号「' . $username . '」对应成员已离职，无法登录', 403);
            }
            // 每次登录成功后更新该成员保存的 Portal 密码（后续重复账号据此区分）
            $updated = $store->saveMemberPassword($member['uid'], $password);
            if ($updated) {
                $member = $updated;
            }
            $sid = $store->createSession($member, $username, $clientIp);
            ams_set_session_cookie($sid, (int) $amsCfg['session_ttl']);
            ams_clear_flag_cookie('ams_ip_deny_user');
            ams_clear_flag_cookie('ams_ip_suppress');
            ams_json_out(array('ok' => true, 'next' => $next, 'user' => Store::stripMemberSecret($member)));
            break;

        case 'auth.portal_change_password':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 提交', 405);
            }
            $body = ams_read_json_body();
            $username = isset($body['username']) ? trim((string) $body['username']) : '';
            $oldPassword = isset($body['oldPassword']) ? (string) $body['oldPassword'] : '';
            $newPassword = isset($body['newPassword']) ? (string) $body['newPassword'] : '';
            $confirmPassword = isset($body['confirmPassword']) ? (string) $body['confirmPassword'] : '';
            if ($username === '' || $oldPassword === '' || $newPassword === '' || $confirmPassword === '') {
                throw new ApiError('请填写完整的账号、原密码和新密码', 400);
            }
            if ($newPassword !== $confirmPassword) {
                throw new ApiError('两次输入的新密码不一致', 400);
            }
            if (strlen($username) > 253 || strlen($oldPassword) > 63 || strlen($newPassword) > 63 || strlen($confirmPassword) > 63) {
                throw new ApiError('账号或密码长度超出防火墙限制', 400);
            }
            $clientIp = ams_client_ip();
            $portalUrl = ams_effective_portal_login_url($store, $amsCfg);
            $logonUrl = ams_portal_logon_url($portalUrl);
            if ($logonUrl === '') {
                throw new ApiError('当前 IP 网段未配置对应的 Portal 认证服务器，请联系管理员在「07 系统配置」中添加网段规则或默认地址', 400);
            }
            $toGbk = function ($v) {
                if (preg_match('/[^\x00-\x7F]/', $v)) {
                    if (function_exists('mb_convert_encoding')) {
                        $conv = @mb_convert_encoding($v, 'GBK', 'UTF-8');
                        if (is_string($conv)) {
                            return $conv;
                        }
                    } elseif (function_exists('iconv')) {
                        $conv = @iconv('UTF-8', 'GBK//IGNORE', $v);
                        if (is_string($conv)) {
                            return $conv;
                        }
                    }
                }
                return $v;
            };
            $postData = http_build_query(array(
                'PtUser' => $toGbk($username),
                'PtOldPwd' => $toGbk($oldPassword),
                'PtNewPwd' => $toGbk($newPassword),
                'PtReNewPwd' => $toGbk($confirmPassword),
                'PtButton' => 'Modify',
                'PtIsJson' => 'True',
            ));
            $resp = ams_http_post_form($logonUrl, $postData, 10);
            if (empty($resp['ok'])) {
                throw new ApiError('无法连接目标 Portal 认证服务器：' . (isset($resp['error']) ? $resp['error'] : '请求失败'), 502);
            }
            $raw = isset($resp['body']) ? (string) $resp['body'] : '';
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                $conv = false;
                if (function_exists('mb_convert_encoding')) {
                    $conv = @mb_convert_encoding($raw, 'UTF-8', 'GBK');
                } elseif (function_exists('iconv')) {
                    $conv = @iconv('GBK', 'UTF-8//IGNORE', $raw);
                }
                if (is_string($conv)) {
                    $data = json_decode($conv, true);
                }
            }
            if (!is_array($data)) {
                if ((strpos($raw, 'modifyFail') === false) && (strpos($raw, 'modifySuccess') !== false || strpos($raw, '修改成功') !== false)) {
                    ams_json_out(array('ok' => true, 'message' => '密码修改成功，请使用新密码登录'));
                }
                throw new ApiError('密码修改失败（目标 Portal 服务器未返回可识别的结果，请到 Portal 页面确认）', 400);
            }
            $errCode = isset($data['errCode']) ? (string) $data['errCode'] : '0';
            $redirect = isset($data['redirect']) ? (string) $data['redirect'] : '';
            $errInfo = isset($data['errInfo']) ? trim((string) $data['errInfo']) : '';
            $success = ($errCode === '0' || $errCode === '') || (stripos($redirect, 'modifySuccess') !== false);
            if (!$success && $redirect !== '' && stripos($redirect, 'modifyFail') === false && $errInfo === '') {
                $success = true;
            }
            if (!$success) {
                $msg = $errInfo !== '' ? $errInfo : '密码修改失败，请检查原密码或新密码是否符合防火墙密码策略';
                throw new ApiError($msg, 400);
            }
            ams_json_out(array('ok' => true, 'message' => '密码修改成功，请使用新密码登录'));
            break;

        case 'portal.refresh':
            ams_require_permission($store, 'config.manage');
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 刷新在线表', 405);
            }
            $refresh = $store->refreshPortalOnlineTable(true);
            ams_json_out(array('ok' => true, 'refresh' => $refresh, 'status' => $store->portalOnlineStatus()));
            break;

        /* ---------- 业务数据（写入前校验登录） ---------- */

        /* ---------- 开发路线图进度（docs/index.html，跨用户共享） ---------- */

        case 'roadmap.get':
            $progress = $store->getSetting('roadmap_progress');
            ams_json_out(array('ok' => true, 'progress' => is_array($progress) ? $progress : new stdClass()));
            break;

        case 'roadmap.save':
            ams_require_permission($store, 'roadmap.manage');
            $body = ams_read_json_body();
            $progress = isset($body['progress']) && is_array($body['progress']) ? $body['progress'] : array();
            $clean = array();
            foreach (array('p0', 'p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7') as $pid) {
                if (isset($progress[$pid]) && is_numeric($progress[$pid])) {
                    $clean[$pid] = max(0, min(100, (int) round($progress[$pid])));
                }
            }
            $store->setSetting('roadmap_progress', $clean);
            ams_json_out(array('ok' => true, 'progress' => $clean));
            break;

        case 'members.save':
            ams_require_permission($store, 'org.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveMembers(isset($body['members']) ? $body['members'] : array()));
            break;

        case 'templates.save':
            ams_require_permission($store, 'oa.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveTemplates(isset($body['templates']) ? $body['templates'] : array()));
            break;

        case 'approvals.save':
            ams_require_permission($store, 'approvals.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveApprovals(isset($body['approvals']) ? $body['approvals'] : array()));
            break;

        case 'assets.save':
            ams_require_permission($store, 'assets.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveAssets(isset($body['assets']) ? $body['assets'] : array()));
            break;

        case 'config.save':
            ams_require_permission($store, 'config.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveConfig(isset($body['config']) ? $body['config'] : array()));
            break;

        case 'data_forms.save':
            ams_require_permission($store, 'dataForms.manage');
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true) + $store->saveDataForms(isset($body['dataForms']) ? $body['dataForms'] : array()));
            break;

        case 'config.export':
            // 导出所有配置（审批配置、数据表单配置、资产字段/可见性/组织/角色/Portal 配置、组织成员）
            ams_require_permission($store, 'config.manage');
            ams_json_out(array('ok' => true) + $store->exportAllConfig());
            break;

        case 'config.import':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 导入配置', 405);
            }
            ams_require_permission($store, 'config.manage');
            $body = ams_read_json_body();
            $payload = (isset($body['config']) && is_array($body['config'])) ? $body['config'] : $body;
            ams_json_out(array('ok' => true) + $store->importAllConfig($payload));
            break;

        case 'backup.export':
            // 备份所有数据（全部业务与配置表原始行）
            ams_require_permission($store, 'config.manage');
            ams_json_out(array('ok' => true) + $store->exportAllData());
            break;

        case 'data.clear':
            if ($method !== 'POST') {
                throw new ApiError('请使用 POST 清除数据', 405);
            }
            ams_require_permission($store, 'config.manage');
            $body = ams_read_json_body();
            if (!isset($body['confirm']) || (string) $body['confirm'] !== 'CLEAR_ALL') {
                throw new ApiError('请确认清除所有数据操作', 400);
            }
            $clearMember = ams_current_member($store);
            $keepSid = '';
            if ($clearMember && !empty($clearMember['superAdmin']) && isset($_COOKIE[$amsCfg['session_cookie']])) {
                $keepSid = (string) $_COOKIE[$amsCfg['session_cookie']];
            }
            ams_json_out(array('ok' => true) + $store->clearAllData($keepSid));
            break;

        case 'requests.create':
            $createMember = ams_require_login($store);
            $body = ams_read_json_body();
            ams_json_out(array('ok' => true, 'ticket' => $store->createRequest($body, $createMember)));
            break;

        case 'requests.poll':
            $pollMember = ams_require_login($store);
            $pollIsAdmin = Store::memberIsAdmin($pollMember);
            // 前端每 5 秒轮询一次，在线表到期（默认每 60 分钟）时自动触发一次刷新
            try {
                $store->portalAutoRefreshIfDue();
            } catch (Exception $e) {
                // 自动刷新失败不影响轮询
            }
            ams_json_out(array(
                'ok' => true,
                'approvals' => $store->fetchRequests(true, $pollMember),
                'permissions' => $pollIsAdmin ? $store->fetchPermissionRecords() : array(),
                'assetLoans' => $pollIsAdmin ? $store->fetchAssetLoanRecords() : array(),
                'dataForms' => $pollIsAdmin ? $store->fetchDataForms() : array(),
                'session' => Store::stripMemberSecret($pollMember),
                'serverTime' => date('Y-m-d H:i:s'),
            ));
            break;

        case 'requests.cc_comment':
            ams_require_login($store);
            $body = ams_read_json_body();
            $ccMember = ams_current_member($store);
            $actor = $ccMember && isset($ccMember['name']) && $ccMember['name'] !== ''
                ? (string) $ccMember['name']
                : (isset($body['actor']) ? trim((string) $body['actor']) : '');
            $res = $store->addCcComment(
                isset($body['id']) ? (string) $body['id'] : '',
                $actor,
                isset($body['comment']) ? (string) $body['comment'] : '',
                $ccMember
            );
            ams_json_out(array('ok' => true) + $res);
            break;

        case 'requests.cc_read':
            ams_require_login($store);
            $body = ams_read_json_body();
            $ccMember = ams_current_member($store);
            $actor = $ccMember && isset($ccMember['name']) && $ccMember['name'] !== ''
                ? (string) $ccMember['name']
                : (isset($body['actor']) ? trim((string) $body['actor']) : '');
            $res = $store->markCcRead(
                isset($body['id']) ? (string) $body['id'] : '',
                $actor,
                isset($body['comment']) ? (string) $body['comment'] : '',
                $ccMember
            );
            ams_json_out(array('ok' => true) + $res);
            break;

        case 'requests.cancel':
            $cancelMember = ams_require_login($store);
            $body = ams_read_json_body();
            $res = $store->cancelRequest(isset($body['id']) ? (string) $body['id'] : '', $cancelMember);
            ams_json_out(array('ok' => true) + $res);
            break;

        case 'requests.decide':
            $actorMember = ams_require_login($store);
            $body = ams_read_json_body();
            $actor = $actorMember && isset($actorMember['name']) && $actorMember['name'] !== ''
                ? (string) $actorMember['name']
                : (isset($body['actor']) && trim((string) $body['actor']) !== '' ? trim((string) $body['actor']) : '周子健');
            $res = $store->decideRequest(
                isset($body['id']) ? (string) $body['id'] : '',
                isset($body['action']) ? (string) $body['action'] : 'approve',
                $actor,
                isset($body['comment']) ? (string) $body['comment'] : '',
                isset($body['assetOps']) && is_array($body['assetOps']) ? $body['assetOps'] : array(),
                !empty($actorMember['superAdmin']),
                Store::memberIsAdmin($actorMember)
            );
            ams_json_out(array('ok' => true) + $res);
            break;

        case 'requests.forward':
            $forwardMember = ams_require_login($store);
            $body = ams_read_json_body();
            $res = $store->forwardRequest(
                isset($body['id']) ? (string) $body['id'] : '',
                isset($body['to']) ? (string) $body['to'] : '',
                $forwardMember && isset($forwardMember['name']) ? (string) $forwardMember['name'] : '',
                isset($body['comment']) ? (string) $body['comment'] : '',
                !empty($forwardMember['superAdmin']),
                Store::memberIsAdmin($forwardMember)
            );
            ams_json_out(array('ok' => true) + $res);
            break;

        case 'uploads.create':
            ams_require_login($store);
            if (!isset($_FILES['file'])) {
                throw new ApiError('缺少上传文件字段 file');
            }
            ams_json_out(array('ok' => true, 'file' => $store->saveAttachment($_FILES['file'])));
            break;

        case 'uploads.get':
            ams_require_login($store);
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
