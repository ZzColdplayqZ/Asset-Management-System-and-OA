# H3C Portal 自定义页面（Portal 认证 → AMS·OA 自动登录）

基于新华三 H3C Portal 默认模板（`PortalWebServer`，中文页面）改造，文件编码保持 **GBK**。
把本目录的页面覆盖到 H3C 设备的自定义 Portal 页面上传包中（或按设备型号在「Portal → 自定义页面」上传）。

## 改动点

| 文件 | 改动 |
|---|---|
| `logon.htm` | 在「账户」上方新增「入职手机号」输入框 `PtPhone`（必填、11 位校验）；登录按钮下方新增「修改密码」按钮（与登录按钮同一样式，点击跳转 `modify.htm` 修改 Portal 密码页），并调整两按钮纵向排列避免与版权信息重叠；表单提交前把 `PtPhone` 与 `PtUser` 写入 `sessionStorage.ams_portal_phone / ams_portal_user`（`savePortalUser()`），认证仍提交给设备 `logon.cgi` |
| `logonFail.htm` | 同上，保证失败页重试时记住最新手机号与用户名，并修正 `action="logon.cgi "` 多余空格 |
| `logonSuccess.htm` | 认证成功后读取 `ams_portal_user` 与 `ams_portal_phone`，跨域 `POST <AMS>/backend/index.php?action=auth.portal_ticket`（`{username, phone}`）换取一次性票据，再 `location.replace` 到 `<AMS_LOGIN_URL>?ticket=...&next=/prototype/index.html`（即 `/prototype/login.html`）；`login.html` 检测到 `ticket` 后跳到 `auth.portal_login&ticket=...&next=...`，由 AMS 后端核验在线记录、匹配组织成员、建立会话并 302 到 `/prototype/index.html`；失败则回到 `login.html?error=...` 显示原因 |

其余文件（`common.css`、`background-logon.jpg`、`logo-red-small.png`、`js/`、`logoffSuccess.htm`、`online.htm`、`modify*.htm`、`Busy.htm`、`portal_pageinfo.txt`）沿用 H3C 默认模板，未改动。

## 部署前必须修改

`logonSuccess.htm` 里的两个变量（文件为 GBK 编码，用支持 GBK 的编辑器或 `sed` 修改后重新上传）：

```js
var AMS_API = 'http://121.40.174.152:18082/backend/index.php';        // AMS 后端 API 地址
var AMS_LOGIN_URL = 'http://121.40.174.152:18082/prototype/login.html'; // 登录落地页（认证成功后带 ticket 跳到该页并自动完成登录）
var AMS_NEXT = '/prototype/index.html';                                // 登录成功后跳转的站内路径
```

AMS 侧 `backend/config.php`（或环境变量）需配置：

```php
'auth_required' => true,
'portal_origin' => 'http://<Portal 页面所在地址>',   // 例如 http://192.168.1.1 或 http://portal.example.com；多个用逗号分隔
'portal_login_url' => 'http://<Portal 页面所在地址>/logon.htm',
// 设备在线表（由定时脚本从 H3C 查询或 RADIUS/syslog 生成）：{"客户端IP":"Portal账号"}
'portal_online_file' => '/www/wwwroot/192.168.1.87/backend/storage/portal_online.json',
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
