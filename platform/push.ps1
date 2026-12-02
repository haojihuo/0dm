# Push a local script/config to the server (LF, no BOM), optionally run it.
#   .\push.ps1 -Local server\01-prepare.sh -Remote /opt/jdy2/bin/01-prepare.sh [-Run] [-ScriptArgs "..."]
# Only /opt/jdy2/ or /tmp/jdy2-* remote paths are allowed (red line: never touch the 5173 instance).
param(
  [Parameter(Mandatory=$true)][string]$Local,
  [Parameter(Mandatory=$true)][string]$Remote,
  [switch]$Run,
  [string]$ScriptArgs = "",
  [int]$Retries = 6
)
$ErrorActionPreference = 'Continue'
if ($Remote -notmatch '^(/opt/jdy2/|/tmp/jdy2-)') { throw "RED LINE: remote path must be under /opt/jdy2/ or /tmp/jdy2-*, refused: $Remote" }
$h = 'root@114.66.45.215'
if (-not (Test-Path $Local)) { throw "local file missing: $Local" }; $Local = (Resolve-Path $Local).Path
$bytes = [IO.File]::ReadAllBytes($Local)
$text  = [Text.Encoding]::UTF8.GetString($bytes).TrimStart([char]0xFEFF).Replace("`r`n","`n").Replace("`r","`n")
$clean = [Text.Encoding]::UTF8.GetBytes($text)
$b64   = [Convert]::ToBase64String($clean)
$md5   = ([Security.Cryptography.MD5]::Create().ComputeHash($clean) | ForEach-Object { $_.ToString('x2') }) -join ''
$dir   = Split-Path $Remote -Parent
$dir   = $dir.Replace('\','/')
$cmd   = "mkdir -p '$dir' && base64 -di > '$Remote' && md5sum '$Remote'"
# .sh 一律给执行位：cron 直接执行 /opt/jdy2/bin/update.sh，丢了 +x 就是每天「Permission denied」（2026-10-17 ~ 10-20 真发生过）
if ($Remote -match '\.sh$') { $cmd += " && chmod 755 '$Remote'" }
if ($Run) { $cmd += " && bash '$Remote' $ScriptArgs" }
for ($i = 1; $i -le $Retries; $i++) {
  try { $out = ($b64 | ssh -o ConnectTimeout=20 -o ServerAliveInterval=15 $h "( $cmd ) 2>&1" 2>&1 | Out-String) } catch { $out = $_.Exception.Message }
  if ($out -match $md5) { Write-Output $out; exit 0 }
  Write-Output "RETRY $i : $($out.Substring(0, [Math]::Min(300, $out.Length)))"
  Start-Sleep -Seconds 3
}
exit 1


