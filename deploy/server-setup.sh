#!/usr/bin/env bash
# AMS·OA 服务器初始化脚本（Ubuntu 24 / Nginx 1.25.3）
# 用法：在服务器上以 root 执行：
#   bash deploy/server-setup.sh
# 作用：创建站点目录、写入 Nginx 站点配置、开启无缓存与入口跳转、重载 Nginx、放行 80 端口。
set -euo pipefail

SITE_ROOT="/www/wwwroot/asset-oa"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF_SRC="${SCRIPT_DIR}/nginx/asset-oa.conf"
SERVER_IP="121.40.174.152"

if [[ $EUID -ne 0 ]]; then
  echo "请以 root 身份执行：sudo bash deploy/server-setup.sh"
  exit 1
fi

if ! command -v nginx >/dev/null 2>&1; then
  echo "==> 未检测到 nginx，开始通过 apt 安装 ..."
  apt-get update -y
  apt-get install -y nginx
fi

echo "==> nginx 版本：$(nginx -v 2>&1)"
mkdir -p "${SITE_ROOT}"

if [[ -d /etc/nginx/sites-available && -d /etc/nginx/sites-enabled ]]; then
  install -m 0644 "${CONF_SRC}" /etc/nginx/sites-available/asset-oa.conf
  ln -sf /etc/nginx/sites-available/asset-oa.conf /etc/nginx/sites-enabled/asset-oa.conf
  # 移除 Ubuntu 默认占位站点，避免抢占 80 端口
  if [[ -L /etc/nginx/sites-enabled/default ]] || [[ -f /etc/nginx/sites-enabled/default ]]; then
    rm -f /etc/nginx/sites-enabled/default
    echo "==> 已移除默认站点 /etc/nginx/sites-enabled/default"
  fi
else
  install -m 0644 "${CONF_SRC}" /etc/nginx/conf.d/asset-oa.conf
fi

echo "==> 校验 nginx 配置 ..."
nginx -t

echo "==> 重载 nginx ..."
systemctl enable nginx >/dev/null 2>&1 || true
systemctl reload nginx || systemctl restart nginx

if command -v ufw >/dev/null 2>&1; then
  ufw allow 80/tcp >/dev/null || true
fi

echo "==> 完成。站点根目录：${SITE_ROOT}"
echo "    预览入口："
echo "      http://${SERVER_IP}/prototype/index.html   （员工工作台）"
echo "      http://${SERVER_IP}/prototype/admin.html   （管理员控制台）"
echo "      http://${SERVER_IP}/prototype/assets.html  （员工资产检索）"
echo "      http://${SERVER_IP}/docs/                  （流程图与路线图）"
