# H3C Portal 自定义页面（仅跳转 → auth.qlcs.com）

基于新华三 H3C Portal 默认模板（`PortalWebServer`）改造，文件编码保持 **GBK**。
所有页面均为**纯跳转页**：不做 Portal 登录或修改密码，仅自动跳转到 `http://auth.qlcs.com/`，由 AMS 登录页统一完成网络账号登录与修改密码。把 `H3C_Portal_AMSOA.zip` 上传/覆盖到 H3C 设备的自定义 Portal 页面即可（「Portal → 自定义页面」）。

## 改动点

- `logon.htm`、`logonFail.htm`、`logonSuccess.htm`、`modify.htm`、`online.htm`（以及压缩包内其余 `.htm` 页面）全部替换为同一跳转页：`<meta http-equiv="refresh" content="0;url=http://auth.qlcs.com/">` + `window.location.replace('http://auth.qlcs.com/')`，并保留手动点击链接兜底。
- 页面不再包含登录表单、`logon.cgi` 提交、`PtPhone` 手机号输入与修改密码表单；原有 CSS/JS/图片等模板资源文件保留在压缩包内以保持上传包结构完整。

## 跳转地址（固定）

```text
http://auth.qlcs.com/
```

AMS 根路径 `/` 会跳转到 `/backend/index.php?action=auth.ip_entry`（确认页/登录页）。`H3C_Portal_AMSOA.zip` 为完整上传包（15 个文件）。

> 注意：防火墙必须对未认证终端放行 `auth.qlcs.com`（Portal 免认证/白名单），否则未认证浏览器会被防火墙再次拦截回 Portal 页造成循环跳转。

AMS 侧 `backend/config.php`（或环境变量）需配置：

```php
'auth_required' => true,
'portal_origin' => 'http://<Portal 页面所在地址>',   // 例如 http://192.168.1.1 或 http://portal.example.com；多个用逗号分隔
'portal_login_url' => 'http://<Portal 页面所在地址>/logon.htm',
// 设备在线表（由定时脚本从 H3C 查询或 RADIUS/syslog 生成）：{"客户端IP":"Portal账号"}
'portal_online_file' => '/var/www/ams/backend/storage/portal_online.json',
```

并在「组织管理」中维护每位成员的 入职手机号（`members.phone`）与 拼音/Portal 账号（`members.portal_account`）。登录时 AMS 按「入职手机号优先定位成员并校验用户名一致 → 拼音/Portal 账号 → 姓名 → 拼音自动匹配」识别成员；也可用组织管理的模板批量导入。

## 后端接口说明（`backend/index.php`）

- `POST auth.portal_ticket`：`{username}` → 生成 60 秒有效、一次性、绑定来源 IP 的票据（`portal_tickets` 表）
- `GET auth.portal_login?ticket=&next=`：校验票据未被使用/未过期/IP 一致 → 核验 Portal 在线表（该 IP 当前在线账号 == 声明账号）→ 按 `portal_account` 匹配成员 → 写 `sessions` 表并种 `HttpOnly` Cookie `ams_session` → 302 到 `next`（默认 `/prototype/index.html`）
- 失败（ticket 无效/过期/重放、在线表无记录、账号未绑定成员、账号离职）→ 302 到 `/prototype/login.html?error=...`
- `GET auth.me`、`GET auth.logout`；开启 `auth_required` 后，未登录访问 `state` 只返回登录配置，写接口返回 401

## 安全注意

- `ticket` 只能使用一次、60 秒过期、绑定来源 IP；必须通过设备在线表核验后才建会话，否则可伪造用户名。
- Portal 页面与 AMS 不同源，因此靠参数传 ticket，不依赖 Cookie；密码不会出现在 URL 中（页面只传用户名）。
- 生产环境必须让 AMS 后端看到**客户端真实 IP**（内网直连或 Nginx `real_ip`），frp TCP 转发下后端看到的是 frpc IP，会导致 IP 绑定/在线核验失效。
- 启用 HTTPS 后 `ams_session` Cookie 自动带 `Secure`（代码按 `$_SERVER['HTTPS']` 判断）。
