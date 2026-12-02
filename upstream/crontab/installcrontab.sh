#!/bin/bash
# 把当前项目生成的 cron 文件安装为生效定时任务。
# 仅接受本目录 crontab/ 下的数字文件名；安装前校验内容，拒绝换行注入与 shell 元字符。
# 默认写入 /var/spool/cron/root；若设置环境变量 CRONTAB_INSTALL_USER（且该用户存在），
# 则写入对应 spool（须配合 sudoers / 目录权限）。
set -euo pipefail
name="${1:-}"
if [[ ! "$name" =~ ^[0-9]+\.cron$ ]]; then
  echo "invalid cron name" >&2
  exit 1
fi
root="$(cd "$(dirname "$0")" && pwd)"
src="$root/crontab/$name"
if [[ ! -f "$src" ]]; then
  echo "cron file missing" >&2
  exit 1
fi

# 禁止 NUL（用 tr 计数，避免 grep 对二进制的歧义）
nul_count="$(tr -cd '\0' < "$src" | wc -c | tr -d ' ')"
if [[ "$nul_count" != "0" ]]; then
  echo "reject cron: contains NUL" >&2
  exit 1
fi

# 关闭 pathname 展开，避免时间字段 * 被展开成文件名
set -f
while IFS= read -r line || [[ -n "$line" ]]; do
  if [[ -z "$line" ]]; then
    continue
  fi
  if [[ "$line" =~ ^[[:space:]]*# ]]; then
    if [[ "$line" == *'`'* || "$line" == *'$('* ]]; then
      echo "reject cron comment: shell meta" >&2
      exit 1
    fi
    continue
  fi
  if [[ "$line" == *'`'* || "$line" == *'$('* || "$line" == *';'* ]]; then
    echo "reject cron line: shell meta" >&2
    exit 1
  fi
  # 读前五段
  rest="$line"
  for i in 1 2 3 4 5; do
    field="${rest%% *}"
    if [[ "$field" == "$rest" ]]; then
      echo "reject cron line: too few fields" >&2
      exit 1
    fi
    if [[ ! "$field" =~ ^[-0-9*/,]+$ ]]; then
      echo "reject cron line: bad schedule field [$field]" >&2
      exit 1
    fi
    rest="${rest#* }"
  done
  if [[ -z "$rest" ]]; then
    echo "reject cron line: missing command" >&2
    exit 1
  fi
done < "$src"
set +f

install_user="${CRONTAB_INSTALL_USER:-root}"
dest="/var/spool/cron/${install_user}"
if [[ ! -d "$(dirname "$dest")" && -d /var/spool/cron/crontabs ]]; then
  dest="/var/spool/cron/crontabs/${install_user}"
fi
cp -f "$src" "$dest"
chmod 600 "$dest"
if [[ "$install_user" != "root" ]]; then
  chown "$install_user:$install_user" "$dest" 2>/dev/null || chown "$install_user" "$dest" 2>/dev/null || true
fi
