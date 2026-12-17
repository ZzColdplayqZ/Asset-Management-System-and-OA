#!/usr/bin/env bash
# AMS·OA 后端（PHP + MySQL）部署脚本 —— 在 Ubuntu 24 / 宝塔面板内网服务器上以 root 执行
#
# 用法：
#   sudo bash deploy/deploy-backend.sh
# 可选环境变量：
#   SITE_ROOT=/www/wwwroot/192.168.1.87  站点根目录（含 prototype/ docs/ backend/）
#   DB_NAME=asset_oa  DB_USER=asset_oa  DB_PASS=<自动生成或指定>
#   DB_HOST=127.0.0.1 DB_PORT=3306
#   DB_ROOT_USER=root DB_ROOT_PASS=<MySQL root 密码；不填则尝试无密码连接>
#   FORCE_SEED=1   清空业务表并重新写入演示数据（谨慎）
#
# 脚本做的事：
#   1) 检测 PHP CLI 与 pdo_mysql 扩展
#   2) 首次部署时创建数据库/账号并生成 backend/config.php
#   3) 运行 backend/seed.php 建表并写入演示数据（已有数据的表不会覆盖）
#   4) 修正 backend/storage/uploads 写权限
#   5) 本机自检 /backend/index.php?action=health 并给出 Nginx/PHP-FPM 配置提示
set -euo pipefail

if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
  echo "请以 root 身份执行：sudo bash deploy/deploy-backend.sh"
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
SITE_ROOT="${SITE_ROOT:-/www/wwwroot/192.168.1.87}"
BACKEND_DIR="${SITE_ROOT}/backend"
DB_NAME="${DB_NAME:-asset_oa}"
DB_USER="${DB_USER:-asset_oa}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_ROOT_USER="${DB_ROOT_USER:-root}"
FORCE_SEED="${FORCE_SEED:-0}"

echo "==> 仓库目录：${REPO_ROOT}"
echo "==> 站点目录：${SITE_ROOT}"

if [[ ! -d "${SITE_ROOT}" ]]; then
  echo "站点目录不存在：${SITE_ROOT}（请确认代码已部署到宝塔站点根目录，或通过 SITE_ROOT=... 指定）"
  exit 1
fi

# 同步 backend/ 到站点目录（如果脚本是在仓库克隆目录里执行）
if [[ "${REPO_ROOT}/backend" != "${BACKEND_DIR}" ]]; then
  echo "==> 同步 backend/ 到 ${BACKEND_DIR}"
  mkdir -p "${BACKEND_DIR}"
  cp -a "${REPO_ROOT}/backend/." "${BACKEND_DIR}/"
fi

if [[ ! -f "${BACKEND_DIR}/index.php" ]]; then
  echo "未找到 ${BACKEND_DIR}/index.php，请先把代码部署到站点目录"
  exit 1
fi

# 1. 查找 PHP CLI（优先宝塔自带 PHP）
PHP_BIN="$(ls -1d /www/server/php/*/bin/php 2>/dev/null | sort -V | tail -1 || true)"
if [[ -z "${PHP_BIN}" ]]; then
  PHP_BIN="$(command -v php || true)"
fi
if [[ -z "${PHP_BIN}" ]]; then
  echo "未找到 PHP CLI。请先在宝塔「软件商店」安装 PHP（如 PHP 8.2）后重试。"
  exit 1
fi
echo "==> PHP CLI：${PHP_BIN}（$(${PHP_BIN} -v | head -1)）"
if ! "${PHP_BIN}" -m | grep -qi '^pdo_mysql$'; then
  echo "PHP 缺少 pdo_mysql 扩展，请在宝塔中确认已安装 PHP 的 mysql 扩展。"
  exit 1
fi

# 2. 生成 backend/config.php（不存在时）
if [[ ! -f "${BACKEND_DIR}/config.php" ]]; then
  DB_PASS="${DB_PASS:-$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20)}"
  echo "==> 首次部署：创建数据库 ${DB_NAME} 与账号 ${DB_USER}"
  MYSQL_BIN="$(command -v mysql || true)"
  [[ -z "${MYSQL_BIN}" && -x /www/server/mysql/bin/mysql ]] && MYSQL_BIN="/www/server/mysql/bin/mysql"
  if [[ -z "${MYSQL_BIN}" ]]; then
    echo "未找到 mysql 客户端，请先在宝塔数据库页面手动创建数据库 ${DB_NAME} 与同名账号，并手动编写 ${BACKEND_DIR}/config.php（参考 config.example.php）"
    exit 1
  fi
  MYSQL_ARGS=(-u"${DB_ROOT_USER}" -h127.0.0.1)
  [[ -n "${DB_ROOT_PASS:-}" ]] && MYSQL_ARGS+=(-p"${DB_ROOT_PASS}")
  if ! "${MYSQL_BIN}" "${MYSQL_ARGS[@]}" -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}'; CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;" 2>/tmp/ams-mysql-err; then
    echo "创建数据库失败：$(cat /tmp/ams-mysql-err)"
    echo "请设置正确的 DB_ROOT_PASS 后重试，或在宝塔数据库页面手动创建数据库 ${DB_NAME} 后再次执行（脚本不会覆盖已有 config.php）。"
    exit 1
  fi
  SAFE_PASS="$(printf '%s' "${DB_PASS}" | sed "s/'/\\\\'/g")"
  cat > "${BACKEND_DIR}/config.php" <<PHPEOF
<?php
return array(
    'db_host' => '${DB_HOST}',
    'db_port' => '${DB_PORT}',
    'db_name' => '${DB_NAME}',
    'db_user' => '${DB_USER}',
    'db_pass' => '${SAFE_PASS}',
    'upload_dir' => '${BACKEND_DIR}/storage/uploads',
    'max_upload_bytes' => 20 * 1024 * 1024,
    // Portal 认证模式（H3C Portal 自定义页面 deploy/portal/）
    'auth_required' => true,
    'portal_origin' => getenv('AMS_PORTAL_ORIGIN') !== false ? getenv('AMS_PORTAL_ORIGIN') : '*',
    'portal_login_url' => getenv('AMS_PORTAL_LOGIN_URL') !== false ? getenv('AMS_PORTAL_LOGIN_URL') : '',
    'portal_online_file' => '${BACKEND_DIR}/storage/portal_online.json',
    'portal_ticket_ttl' => 60,
    'session_cookie' => 'ams_session',
    'session_ttl' => 28800,
    'portal_skip_online_check' => false,
);
PHPEOF
  echo "==> 已生成 ${BACKEND_DIR}/config.php"
else
  echo "==> 已存在 ${BACKEND_DIR}/config.php，跳过数据库账号创建"
fi

# 3. 建表 + 演示数据
SEED_ARGS=()
[[ "${FORCE_SEED}" == "1" ]] && SEED_ARGS+=(--force)
echo "==> 初始化数据库表结构与演示数据"
(cd "${BACKEND_DIR}" && "${PHP_BIN}" seed.php "${SEED_ARGS[@]}")

# 4. 权限
mkdir -p "${BACKEND_DIR}/storage/uploads"
if id www >/dev/null 2>&1; then
  chown -R www:www "${BACKEND_DIR}/storage/uploads" "${BACKEND_DIR}/config.php" || true
else
  chown -R www-data:www-data "${BACKEND_DIR}/storage/uploads" "${BACKEND_DIR}/config.php" || true
fi
chmod 775 "${BACKEND_DIR}/storage/uploads"
chmod 640 "${BACKEND_DIR}/config.php"

# 5. 自检
PORT="${SITE_PORT:-18082}"
echo "==> 本机自检 http://127.0.0.1:${PORT}/backend/index.php?action=health"
HEALTH="$(curl -s --max-time 5 "http://127.0.0.1:${PORT}/backend/index.php?action=health" || true)"
if echo "${HEALTH}" | grep -q '"ok":true'; then
  echo "后端健康检查通过：${HEALTH}"
else
  echo "后端健康检查未通过（返回：${HEALTH:-空}）"
  echo "请确认："
  echo "  1) 宝塔站点 Nginx 配置中已启用 PHP（站点配置里包含 include enable-php-XX.conf; 或手动把 /backend/index.php 交给 php-fpm）；"
  echo "  2) 已重载 Nginx：nginx -t && /etc/init.d/nginx reload；"
  echo "  3) 参考 deploy/nginx/asset-oa.conf 中的 PHP 与禁用规则。"
fi

echo "==> 完成。访问入口："
echo "    http://121.40.174.152:${PORT}/prototype/index.html"
echo "    http://121.40.174.152:${PORT}/prototype/admin.html"
echo "    http://121.40.174.152:${PORT}/prototype/assets.html"
echo "    后端健康检查：http://121.40.174.152:${PORT}/backend/index.php?action=health"
