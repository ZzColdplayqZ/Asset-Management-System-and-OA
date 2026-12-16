# 部署说明（Ubuntu 24 + Nginx 1.25.3 + SFTP 实时上传）

- 服务器：`121.40.174.152`，系统 Ubuntu 24，Nginx 1.25.3
- 站点根目录：`/www/wwwroot/asset-oa`
- 访问地址（HTTP，80 端口）：
  - 员工工作台 `http://121.40.174.152/prototype/index.html`
  - 管理员控制台 `http://121.40.174.152/prototype/admin.html`
  - 员工资产检索 `http://121.40.174.152/prototype/assets.html`
  - 流程图与路线图 `http://121.40.174.152/docs/`
  - 根路径 `/` 会自动跳转到员工工作台

## 一、服务器初始化（一次性）

1. 将代码上传到服务器（首次可用 `scp` / `git clone`）：
   ```bash
   # 在本地项目目录执行（首次同步用 scp，之后由 VS Code 保存自动上传）
   scp -r prototype docs deploy root@121.40.174.152:/www/wwwroot/asset-oa/
   ```
2. 登录服务器，执行站点初始化脚本（自动写入 Nginx 配置、重载、放行 80 端口）：
   ```bash
   ssh root@121.40.174.152
   cd /www/wwwroot/asset-oa
   bash deploy/server-setup.sh
   ```
   脚本会：
   - 若未安装 nginx 则通过 `apt` 安装（已安装 1.25.3 则跳过）
   - 把 `deploy/nginx/asset-oa.conf` 安装到 `/etc/nginx/sites-available/asset-oa.conf` 并软链到 `sites-enabled`
   - 移除 Ubuntu 默认占位站点（避免抢占 80）
   - `nginx -t` 校验后重载
   - 放行 80 端口（ufw）

3. 确认安全组 / 防火墙已放行 `80` 端口（阿里云/腾讯云控制台安全组）。

## 二、配置 SSH 免密登录（推荐）

本地 PowerShell 执行（需要输入一次服务器 root 密码）：

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows-ssh-key.ps1
```

会在本机生成 `~/.ssh/id_ed25519`，并把公钥追加到服务器 `/root/.ssh/authorized_keys`，最后打印 `SSH key login OK`。

> 如果不想用密钥、改用密码登录：编辑 `.vscode/sftp.json`，删除 `privateKeyPath`，新增 `"password": "你的密码"`。**不要把密码提交到 GitHub**（提交前检查 `git diff`）。

## 三、VS Code 保存即上传（方式 A）

1. VS Code 安装扩展 **SFTP**（作者 liximomo / 常用 `sftp` 插件均可识别 `sftp.json`）。
2. 仓库已自带 `.vscode/sftp.json`，内容如下（已指向服务器与站点目录）：
   ```json
   {
     "name": "asset-oa",
     "host": "121.40.174.152",
     "port": 22,
     "username": "root",
     "remotePath": "/www/wwwroot/asset-oa",
     "protocol": "sftp",
     "privateKeyPath": "C:/Users/周子健/.ssh/id_ed25519",
     "uploadOnSave": true,
     "watcher": { "files": "**/*.{html,css,js,json,md}", "autoUpload": true, "autoDelete": false },
     "ignore": [".git", ".vscode", "**/.DS_Store", "**/node_modules", "**/*.log"]
   }
   ```
3. 在 VS Code 打开项目文件夹，保存任意 `prototype/*.html` 或 `docs/*.html` 即自动上传覆盖服务器文件；`watcher` 开启后监听目录变更自动上传。
4. 首次可右键左侧文件 → **SFTP: Upload** 全量上传一次（也可以 `SFTP: Sync Local -> Remote`）。

## 四、实时生效说明

- Nginx 配置对 `.html / .js / .css` 设置了 `Cache-Control: no-cache, no-store, must-revalidate`，上传后刷新浏览器即可看到新版本，不需要重启 Nginx。
- 图片缓存 7 天；如需立即更新图片，可改名或强刷（Ctrl+F5）。
- `.git`、`.vscode`、`deploy/`、`.md/.sh/.ps1/.json` 请求在 Nginx 中禁止外部访问（返回 404）。

## 五、升级 HTTPS（可选，后续做）

1. 有域名后修改 `deploy/nginx/asset-oa.conf` 的 `server_name` 为域名并重新上传。
2. 在服务器执行：
   ```bash
   apt-get install -y certbot python3-certbot-nginx
   certbot --nginx -d your.domain.com --redirect
   ```
3. 安全组放行 443 端口。

## 六、注意事项

- 当前为**前端静态原型**：登录、权限、审批、数据均为演示（localStorage），不要直接对外当生产系统使用；正式上线前需接入飞书登录与后端接口。
- 不要将私钥、密码、`.env` 等敏感文件提交到 Git；`.gitignore` 已忽略 `.vscode/sftp.local.json`、`*.pem`、`.env`。
- 如果服务器已经通过宝塔面板管理 Nginx，站点配置文件仍放在 `/etc/nginx/sites-available/`（宝塔一般也会扫描）或直接在宝塔「网站 → 配置」中粘贴 `deploy/nginx/asset-oa.conf` 的 `server` 块内容。
