#!/bin/bash
# AMS·OA 服务器自动同步脚本（供 cron / 宝塔计划任务每分钟调用）
# 逻辑：拉取 origin/main 并强制对齐；只在有更新时才重置目录并修正属主，日志写入 /www/wwwroot/ams-autopull.log
set -u

SITE_ROOT="${SITE_ROOT:-/www/wwwroot/192.168.1.87}"
BRANCH="${BRANCH:-main}"
LOG="${LOG:-/www/wwwroot/ams-autopull.log}"
LOCK="/tmp/ams-autopull.lock"

if [ -f "$LOCK" ] && kill -0 "$(cat "$LOCK" 2>/dev/null)" 2>/dev/null; then
  exit 0
fi
echo $$ > "$LOCK"
trap 'rm -f "$LOCK"' EXIT

cd "$SITE_ROOT" || { echo "$(date '+%F %T') 目录不存在: $SITE_ROOT" >> "$LOG"; exit 1; }
git config --global --add safe.directory "$SITE_ROOT" 2>/dev/null || true
sudo -u www git config --global --add safe.directory "$SITE_ROOT" 2>/dev/null || true

BEFORE="$(git rev-parse HEAD 2>/dev/null)"
if ! git fetch -q origin "$BRANCH"; then
  echo "$(date '+%F %T') fetch 失败（网络或鉴权问题）" >> "$LOG"
  exit 1
fi
AFTER="$(git rev-parse "origin/$BRANCH" 2>/dev/null)"

if [ "$BEFORE" != "$AFTER" ]; then
  if git reset -q --hard "origin/$BRANCH"; then
    chown -R www:www "$SITE_ROOT" 2>/dev/null || true
    echo "$(date '+%F %T') 已更新 ${BEFORE:0:7} -> ${AFTER:0:7} $(git log --oneline -1)" >> "$LOG"
  else
    echo "$(date '+%F %T') reset 失败 ${BEFORE:0:7} -> ${AFTER:0:7}" >> "$LOG"
    exit 1
  fi
fi
exit 0
