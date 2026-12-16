# 在 Windows 本机生成 SSH 密钥，并把公钥追加到服务器 root 的 authorized_keys
# 用法（PowerShell，建议在项目根目录执行）：powershell -ExecutionPolicy Bypass -File deploy\windows-ssh-key.ps1
param(
  [string]$ServerIp = "121.40.174.152",
  [string]$KeyPath = "$env:USERPROFILE\.ssh\id_ed25519"
)

$ErrorActionPreference = "Stop"
$sshDir = Split-Path $KeyPath -Parent
if (!(Test-Path $sshDir)) { New-Item -ItemType Directory -Path $sshDir | Out-Null }

if (!(Test-Path $KeyPath)) {
  Write-Host "==> 生成本地 SSH 密钥：$KeyPath"
  ssh-keygen -t ed25519 -f $KeyPath -N '""' -C "asset-oa-deploy"
} else {
  Write-Host "==> 已存在密钥：$KeyPath"
}

$pubKey = Get-Content "$KeyPath.pub" -Raw
Write-Host "==> 公钥内容：`n$pubKey"

Write-Host "==> 正在把公钥追加到服务器 $ServerIp:/root/.ssh/authorized_keys（需要输入一次 root 密码）"
$remoteCmd = "mkdir -p /root/.ssh && chmod 700 /root/.ssh && touch /root/.ssh/authorized_keys && chmod 600 /root/.ssh/authorized_keys && grep -qxF '$($pubKey.Trim())' /root/.ssh/authorized_keys || echo '$($pubKey.Trim())' >> /root/.ssh/authorized_keys"
ssh -o StrictHostKeyChecking=accept-new "root@$ServerIp" $remoteCmd

Write-Host "`n==> 验证免密登录："
ssh "root@$ServerIp" "echo 'SSH key login OK' && hostname && nginx -v"
