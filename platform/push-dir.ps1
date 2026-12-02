# Push a local directory to the server as a tarball and unpack it in place (rsync-like, deletes nothing).
#   .\push-dir.ps1 -Local overlay      -Remote /opt/jdy2/overlay
#   .\push-dir.ps1 -Local ai-service   -Remote /opt/jdy2/ai-service -Exclude vendor,node_modules,.env,storage,.git
# Only /opt/jdy2/ or /tmp/jdy2-* remote paths are allowed (red line: never touch the 5173 instance).
# The tarball is written to %TEMP% only; nothing is written to C:\ outside %TEMP%.
param(
  [Parameter(Mandatory=$true)][string]$Local,
  [Parameter(Mandatory=$true)][string]$Remote,
  [string[]]$Exclude = @(),
  [switch]$Mirror,        # rsync --delete inside the target (still never touches anything outside $Remote)
  [int]$Retries = 4
)
$ErrorActionPreference = 'Stop'
if ($Remote -notmatch '^(/opt/jdy2/|/tmp/jdy2-)') { throw "RED LINE: remote path must be under /opt/jdy2/ or /tmp/jdy2-*, refused: $Remote" }
$h = 'root@114.66.45.215'
if (-not (Test-Path $Local -PathType Container)) { throw "local dir missing: $Local" }
$Local = (Resolve-Path $Local).Path
$name = Split-Path $Local -Leaf
$stamp = Get-Date -Format 'yyyyMMddHHmmss'
$tgz = Join-Path $env:TEMP "jdy2-push-$name-$stamp.tgz"
$remoteTgz = "/tmp/jdy2-push-$name-$stamp.tgz"

$args = @('-czf', $tgz, '-C', (Split-Path $Local -Parent))
foreach ($e in @('.git', '.DS_Store', 'Thumbs.db') + $Exclude) { $args += "--exclude=$name/$e"; $args += "--exclude=$e" }
$args += $name
& tar @args
if ($LASTEXITCODE -ne 0) { throw "tar failed" }
$size = [Math]::Round((Get-Item $tgz).Length / 1MB, 2)
Write-Host "tarball $tgz ($size MB)"

$md5 = (Get-FileHash $tgz -Algorithm MD5).Hash.ToLower()
$del = if ($Mirror) { '--delete' } else { '' }
$excl = ($Exclude | ForEach-Object { "--exclude='$_'" }) -join ' '
$cmd = "set -e; echo '$md5  $remoteTgz' | md5sum -c --quiet && rm -rf /tmp/jdy2-unpack-$stamp && mkdir -p /tmp/jdy2-unpack-$stamp '$Remote' && tar -xzf '$remoteTgz' -C /tmp/jdy2-unpack-$stamp && rsync -a $del $excl /tmp/jdy2-unpack-$stamp/$name/ '$Remote'/ && rm -rf /tmp/jdy2-unpack-$stamp '$remoteTgz' && echo PUSHED-$md5 && find '$Remote' -type f | wc -l"

for ($i = 1; $i -le $Retries; $i++) {
  $ErrorActionPreference = 'Continue'
  scp -o ConnectTimeout=20 -q $tgz "${h}:$remoteTgz" 2>&1 | Out-Null
  $out = (ssh -o ConnectTimeout=20 -o ServerAliveInterval=15 $h "( $cmd ) 2>&1" 2>&1 | Out-String)
  if ($out -match "PUSHED-$md5") { Write-Output $out; Remove-Item $tgz -Force; exit 0 }
  Write-Output "RETRY $i : $($out.Substring(0, [Math]::Min(300, $out.Length)))"
  Start-Sleep -Seconds 3
}
Remove-Item $tgz -Force -ErrorAction SilentlyContinue
exit 1
