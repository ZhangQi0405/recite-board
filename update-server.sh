#!/usr/bin/env bash
set -euo pipefail
umask 077

# 只更新程序文件，不覆盖配置、备份或数据库。
readonly release_url='https://github.com/ZhangQi0405/recite-board/releases/latest/download'
readonly asset='recite-board.tar.gz'
readonly files=(index.html api.php)

fail() { printf '%s\n' "$*" >&2; exit 1; }
archive=''
if [[ $# == 3 && $2 == --offline && -n $3 ]]; then
  archive=$3
  [[ -f "$archive" && -r "$archive" ]] || fail "找不到或无法读取离线发布包：$archive"
  [[ -f "$archive.sha256" && -r "$archive.sha256" ]] || fail "请将同版本校验文件放到发布包旁：$archive.sha256"
elif [[ $# != 1 ]]; then
  fail '用法：bash update-server.sh /站点根目录 [--offline /路径/recite-board.tar.gz]'
fi
if [[ -z "$archive" ]]; then
  command -v curl >/dev/null || fail '在线更新需要 curl，或使用 --offline 加载本地发布包。'
fi
for cmd in tar sha256sum php flock stat cmp; do
  command -v "$cmd" >/dev/null || fail "缺少命令：$cmd"
done
site=$(cd -- "$1" && pwd -P) || fail '站点目录不存在或无法访问。'
[[ "$site" != / ]] || fail '不能以系统根目录作为更新目录。'
for file in "${files[@]}"; do
  [[ -f "$site/$file" && ! -L "$site/$file" ]] || fail "不是已安装的站点，缺少普通文件：$file"
done
[[ -f "$site/recite-config.php" && ! -L "$site/recite-config.php" ]] || \
  fail '请先在 Web 服务器禁止外部访问配置文件，再把 recite-config.php 放到站点目录，详见部署说明。'

# 更新锁与回退副本都在站点根目录之外。
parent=$(dirname -- "$site")
store="$parent/.$(basename -- "$site")-recite-updates"
[[ ! -L "$store" ]] || fail '更新目录不能是符号链接。'
mkdir -p -- "$store"
[[ ! -L "$store/update.lock" ]] || fail '更新锁不能是符号链接。'
exec 9>"$store/update.lock"
flock -n 9 || fail '已有更新正在运行，请稍后再试。'
[[ "$(stat -c %d -- "$store")" == "$(stat -c %d -- "$site")" ]] || fail '更新目录与站点不在同一文件系统，无法安全替换。'

work=$(mktemp -d "$store/work.XXXXXX")
backup=''
changed=()
finished=0
cleanup() {
  result=$?
  trap - EXIT
  if (( !finished )) && [[ -n "$backup" ]]; then
    for file in "${changed[@]}"; do
      if ! cp -p -- "$backup/$file" "$work/rollback" || ! mv -fT -- "$work/rollback" "$site/$file"; then
        printf '无法自动恢复 %s，请从 %s 手动恢复。\n' "$file" "$backup" >&2
      fi
    done
  fi
  rm -rf -- "$work" || true
  exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

download() {
  curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' \
    --connect-timeout 10 --max-time 120 --retry 2 --output "$2" "$release_url/$1"
}
if [[ -n "$archive" ]]; then
  printf '正在读取离线发布包…\n'
  cp -- "$archive" "$work/$asset"
  cp -- "$archive.sha256" "$work/$asset.sha256"
else
  printf '正在下载最新正式版…\n'
  download "$asset" "$work/$asset" && download "$asset.sha256" "$work/$asset.sha256" ||
    fail '下载失败。可从正式发布页下载程序包与校验文件，上传后使用 --offline 更新。'
fi
expected=$(<"$work/$asset.sha256")
expected=${expected%$'\r'}
[[ "$expected" =~ ^[0-9a-f]{64}$ ]] || fail '发布包校验文件格式有误。'
actual=$(sha256sum -- "$work/$asset")
[[ "${actual%% *}" == "$expected" ]] || fail '发布包校验失败，未更新任何文件。'

# 只将预期文件解包至临时目录，不按压缩包路径写盘。
for file in "${files[@]}"; do
  cp -p -- "$site/$file" "$work/$file"
  tar -xOzf "$work/$asset" -- "$file" > "$work/$file"
  [[ -s "$work/$file" ]] || fail "发布包缺少有效文件：$file"
done
php -n -l "$work/api.php"
if cmp -s -- "$site/index.html" "$work/index.html" && cmp -s -- "$site/api.php" "$work/api.php"; then
  finished=1
  printf '已是最新版本，无需更新。\n'
  exit 0
fi

backup=$(mktemp -d "$store/backup-$(date +%Y%m%d-%H%M%S).XXXXXX")
for file in "${files[@]}"; do cp -p -- "$site/$file" "$backup/$file"; done
for file in "${files[@]}"; do
  changed+=("$file")
  mv -fT -- "$work/$file" "$site/$file"
done
finished=1
printf '更新成功。未更改配置或数据库。\n回退副本：%s\n' "$backup"
