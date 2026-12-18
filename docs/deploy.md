# 部署说明（Ubuntu 24 + 宝塔 Nginx + PHP + MySQL + frp 内网穿透）

> 当前实际链路：公网 `http://121.40.174.152:18082` → 阿里云入口机 frps → 内网服务器 frpc → 宝塔 Nginx（`/www/wwwroot/192.168.1.87`）→ 静态页面 + `/backend/index.php`（PHP-FPM）→ MySQL。

## 一、访问地址

- 员工工作台：`http://121.40.174.152:18082/prototype/index.html`
- 管理员控制台：`http://121.40.174.152:18082/prototype/admin.html`
- 员工资产检索：`http://121.40.174.152:18082/prototype/assets.html`
- 流程图与路线图：`http://121.40.174.152:18082/docs/`
- 后端健康检查：`http://121.40.174.152:18082/backend/index.php?action=health`

> 早期 `listen 80` + VS Code SFTP（`.vscode/sftp.json`）的方式已被「Git 部署 + frp + 18082」取代；`deploy/nginx/asset-oa.conf` 已更新为 18082 的等价参考配置。

## 二、代码部署（Git）

```bash
# 内网服务器上（首次或更新）
cd /www/wwwroot/192.168.1.87
git pull   # 仓库直接克隆/更新到该目录；目录结构：prototype/ docs/ backend/
```

- 宝塔站点 `192.168.1.87` 的根目录即 `/www/wwwroot/192.168.1.87`，监听 `18082`。
- 公网访问由 frp 转发：入口机 frps 监听 `18082`，内网 frpc 配置 `[asset-oa]`（type=tcp，local_port=18082，remote_port=18082）。
- 入口机需放行 `18082/tcp`（`ufw allow 18082/tcp && ufw reload`），阿里云安全组入方向放行 TCP `18082/18082`。

## 三、后端部署（PHP + MySQL）

### 1. 一键脚本（推荐）

在服务器站点目录执行（需 root，宝塔环境）：

```bash
cd /www/wwwroot/192.168.1.87
sudo DB_ROOT_PASS='MySQL root 密码' bash deploy/deploy-backend.sh
```

脚本会：
1. 检测 PHP CLI（优先 `/www/server/php/*/bin/php`）与 `pdo_mysql`；
2. 首次部署时创建数据库 `asset_oa` 与账号 `asset_oa`（随机密码），生成 `backend/config.php`；
3. 执行 `backend/seed.php` 建表并写入演示数据（已有数据的表不会覆盖，`FORCE_SEED=1` 才覆盖）；
4. 设置 `backend/storage/uploads` 为 `www` 可写（附件上传目录）；
5. 请求 `http://127.0.0.1:18082/backend/index.php?action=health` 自检。

### 2. Nginx 启用 PHP-FPM

宝塔站点配置中需让 `/backend/index.php` 由 PHP 执行：
- 宝塔「网站 → 192.168.1.87 → 设置 → PHP 版本」选择一个已安装的 PHP（7.4+，建议 8.x），站点配置会自动带 `include enable-php-XX.conf;`，`/backend/index.php` 即可访问；
- 同时在站点配置中禁止访问后端内部文件（参考 `deploy/nginx/asset-oa.conf`）：

```nginx
location ~ ^/backend/(src|storage)/ { deny all; return 404; }
location ~ ^/backend/(router\.php|seed\.php|seed-data\.php|config\.php|config\.example\.php|schema\.sql)$ { deny all; return 404; }
location ~* \.(md|sh|ps1|sql|ini|log)$ { deny all; return 404; }
```

- `nginx -t` 通过后重载 Nginx（宝塔「重载配置」或 `/etc/init.d/nginx reload`）。
- 若自检返回的不是 JSON（例如 404 或下载了 PHP 源码），说明 PHP-FPM 尚未接管 `/backend/index.php`，请检查上面的 PHP 版本/include。

### 3. 手动方式（脚本不可用时）

```bash
mysql -uroot -p < backend/schema.sql          # 建库建表（库名 asset_oa）
cp backend/config.example.php backend/config.php   # 修改 db_user / db_pass
/usr/bin/php backend/seed.php                 # 或宝塔 PHP：/www/server/php/82/bin/php backend/seed.php
chown -R www:www backend/storage/uploads && chmod 775 backend/storage/uploads
```

数据库连接也可用环境变量覆盖：`AMS_DB_HOST / AMS_DB_PORT / AMS_DB_NAME / AMS_DB_USER / AMS_DB_PASS`。

## 四、后端目录与数据表

```
backend/
  index.php              API 入口（?action=state / members.save / templates.save / approvals.save /
                         assets.save / config.save / requests.create / uploads.create / uploads.get / health）
  src/bootstrap.php      配置、PDO、JSON 辅助
  src/Store.php          数据存取层（组织、OA 模板与版本、审批单、资产与历史、配置、附件）
  schema.sql             全部数据表 DDL
  seed.php               建表 + 种子数据脚本（CLI）
  seed-data.php          初始演示数据
  config.example.php     数据库配置模板（复制为 config.php，已在 .gitignore 中忽略）
  router.php             PHP 内置服务器本地开发路由
  storage/uploads/       附件上传目录（不提交仓库）
```

数据表：`members` / `member_roles` / `oa_templates` / `oa_template_versions` / `oa_requests` / `oa_request_logs` / `assets` / `asset_history` / `asset_custom_fields` / `asset_field_overrides` / `app_settings` / `attachments`。

## 四、Portal 认证 → AMS·OA 自动登录（H3C 自定义 Portal 页面）

流程：内网终端被 H3C 设备重定向到自定义 Portal 页 → 用户提交账号密码给设备 `logon.cgi` 完成网络准入 → 设备跳 `logonSuccess.htm` → 页面用 Portal 账号向 AMS 申请一次性票据（`auth.portal_ticket`）→ 跳 `auth.portal_login` → AMS 核验票据（一次性/60 秒/IP 绑定）+ 设备在线表核验 + 按 `members.portal_account` 匹配成员 → 写会话并跳转 `/prototype/index.html`，顶栏与数据随登录人变化。

- 改造后的 Portal 页面：`deploy/portal/`（`logon.htm`、`logonFail.htm`、`logonSuccess.htm`，GBK 编码，其余沿用 H3C 默认模板）。部署与修改点见 `deploy/portal/README.md`，上线前必须把 `logonSuccess.htm` 中的 `AMS_API` 改为真实 AMS 地址。
- 后端配置（`backend/config.php`）：`auth_required => true`、`portal_origin`、`portal_login_url`、`portal_online_file`（`{"客户端IP":"Portal账号"}`，由定时脚本从 H3C 查询 / Radius 计费 / syslog 生成）、`portal_ticket_ttl`、`session_ttl`。
- 成员 `portal_account`（拼音/Portal 账号）与 `phone`（入职手机号）字段：可在 `backend/seed-data.php` 初始化，或在管理员端「组织管理 → 编辑角色」对话框维护（重名/重复手机号校验）。
- Portal 登录页（`deploy/portal/logon.htm`）在「账户」上方新增「入职手机号」输入栏 `PtPhone`，认证成功后 `logonSuccess.htm` 把 `{username, phone}` 一起提交换取票据；AMS 按 **入职手机号优先定位成员并校验用户名一致 → 拼音（Portal 账号）精确 → 姓名 → 拼音自动匹配** 识别成员，手机号/拼音不匹配时拒绝登录并提示。
- 管理员模式入口仅对拥有「系统管理员」或「资产管理员」角色的登录用户显示，非管理员访问 `admin.html` 会被重定向回员工工作台（前端会话角色判定）。
- 资产导入（CSV/TSV/JSON/XLSX）按「使用人」姓名匹配组织成员：姓名唯一时直接把资产「归属团队」更新为该成员部门；存在同名成员时弹出对话框选择要绑定的成员后更新归属团队；组织内无该姓名则保留导入的归属团队。
- 组织管理支持勾选成员批量**改部门/移动、改角色、删除**；支持「下载导入模板」（CSV：姓名,拼音,手机号,部门）与「导入成员」，按 **手机号 → 姓名 → 拼音** 的优先级自动覆盖已有成员，未匹配则新增成员（员工角色）。
- 账号 ↔ 姓名自动匹配（`backend/src/PortalMatcher.php`）：① Portal 账号精确匹配 → ② 姓名完全相同 → ③ 姓名拼音匹配（无声调全拼，含多音字、ü→lv/lu，去掉账号 @域名/分隔符/结尾数字；完整拼音优先，其次姓名首字母缩写），字典 `backend/data/pinyin.json` 由 pinyin-pro 离线生成；唯一命中自动回填 `portal_account`，多个候选报错并提示管理员手动绑定；资产「使用人」中无成员记录的人按拼音唯一命中会自动补建成员（员工角色）。
- `auth_required` 默认 true（Portal 认证为 AMS·OA 唯一认证方式，飞书认证已取消）；既有线上 `backend/config.php` 需补充 `portal_origin` / `portal_login_url` / `portal_online_file` 等配置并重载 PHP（改 config.php 即生效，无需重启）。
- 新增表：`portal_tickets`、`sessions`；未登录且 `auth_required=true` 时 `state` 不返回业务数据，写接口返回 401，页面自动跳 `prototype/login.html`。
- **已有数据库增量升级**（不要用 `seed.php --fresh`，会清空业务数据）：`mysql -u asset_oa -p asset_oa < backend/migrations/20261217_portal_sso.sql`（新增 `members.portal_account`、两张表，并按姓名回填示例账号，按实际账号修改 UPDATE 语句）。
- 升级后执行 `php backend/seed.php`（无参数）可确保表结构存在，但不会覆盖已有数据。
- 本地模拟（PHP + MariaDB + 模拟 H3C Portal 服务 + 两个测试域名 `portal.local` / `ams.oa.local` 指向 127.0.0.1）：验证了「Portal 认证成功 → 域名跳转 → 员工主页自动登录绑定账号（李明）」、刷新保持登录、ticket 重放拒绝、未绑定账号与在线核验失败提示、退出后 401。模拟脚本不在仓库中（临时验证工具），流程与接口以本文件及 `deploy/portal/README.md` 为准。

### 超级管理员（跳过 Portal 认证）

- 登录页（`/prototype/login.html`）底部「超级管理员登录」表单：默认账号 `admin`，密码 `admin123`（首次请求自动写入 `app_settings.super_admin`，密码为 bcrypt）。
- 登录账号不进入 `members` 表，因此「组织管理」中不可见，但拥有全部角色与权限；仅内网/演示环境使用，正式上线前请通过 `backend/config.php` 的 `super_admin_username` / `super_admin_password`（或环境变量 `AMS_SUPER_ADMIN` / `AMS_SUPER_ADMIN_PASSWORD`）修改默认密码（已生成的 app_settings 记录不会被自动覆盖，修改后需同步更新该记录）。

## 五、本地开发联调（Windows）

本机需要 PHP + MySQL/MariaDB（任意 7.4+ / 8.x，启用 `pdo_mysql`）：

```bash
# 1) 启动 MySQL（或用已有 MariaDB/MySQL），设置连接环境变量
export AMS_DB_HOST=127.0.0.1 AMS_DB_PORT=3306 AMS_DB_USER=root AMS_DB_PASS=
php backend/seed.php --fresh        # 重建表并写入演示数据

# 2) 启动 PHP 内置服务器（同时提供静态页面与 API）
php -S 127.0.0.1:8766 -t . backend/router.php
```

打开 `http://127.0.0.1:8766/prototype/{index,assets,admin}.html`。后端不可用时（例如仅用静态服务器预览 `prototype/`），页面会自动回退到内置演示数据（localStorage / 内存），功能仍可演示但不会落库。

## 六、注意事项

- 不要将 `backend/config.php`、数据库密码、frp token 提交到 Git（`.gitignore` 已忽略）。
- 管理员端（`admin.html`）的改动通过 `prototype/api.js` 自动同步到 MySQL；员工端（`index.html` / `assets.html`）从后端读取资产、OA 单与配置，发起的申请与上传的附件写入 `oa_requests` / `attachments`。
- 登录方式：飞书 OAuth 因涉及组织过多已标记不可行；当前实现了 H3C Portal 认证 → AMS 一次性票据自动登录（`auth.portal_*`，`auth_required` 默认关闭以兼容线上），RBAC 角色校验尚未细化到各接口（仅校验已登录）。
- 仅按链接分发时，开启 `auth_required` 后未登录用户看不到业务数据；关掉则恢复为演示模式。
- 升级 HTTPS 需有域名后按 certbot 配置，并同步调整 frp 与安全组。
