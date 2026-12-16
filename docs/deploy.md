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
- 登录 / 飞书 OAuth / RBAC 鉴权尚未接入，当前 API 无鉴权，仅适合内网/演示环境。
- 升级 HTTPS 需有域名后按 certbot 配置，并同步调整 frp 与安全组。
