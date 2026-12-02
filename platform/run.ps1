# Run a bash snippet on the server via stdin (nothing written to disk), with retries.
#   .\run.ps1 -Cmd "ls /opt/jdy2"
#   .\run.ps1 -File server\xxx.sh
param(
  [string]$Cmd = "",
  [string]$File = "",
  [int]$Retries = 6
)
$ErrorActionPreference = 'Continue'
$h = 'root@114.66.45.215'
if ($File -ne "") { $File = (Resolve-Path $File).Path;
  $bytes = [IO.File]::ReadAllBytes($File)
  $Cmd = [Text.Encoding]::UTF8.GetString($bytes).TrimStart([char]0xFEFF).Replace("`r`n","`n").Replace("`r","`n")
}
if ($Cmd -eq "") { throw "need -Cmd or -File" }
$b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Cmd))
for ($i = 1; $i -le $Retries; $i++) {
  try { $out = ($b64 | ssh -o ConnectTimeout=20 -o ServerAliveInterval=15 $h "base64 -di | bash 2>&1" 2>&1 | Out-String) } catch { $out = $_.Exception.Message }
  if ($out -notmatch 'Connection closed by|Connection reset|Connection timed out|kex_exchange_identification') { Write-Output $out; exit 0 }
  Write-Output "RETRY $i"
  Start-Sleep -Seconds 3
}
exit 1


