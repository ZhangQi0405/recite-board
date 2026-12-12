#!/usr/bin/env bash
# 使用独立临时目录验证离线更新；不会读写实际站点配置。
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
site="$work/test site"
package="$work/recite-board.tar.gz"
mkdir "$site" "$work/bin"
printf 'previous page\n' > "$site/index.html"
printf '<?php return false;\n' > "$site/api.php"
printf 'test only\n' > "$site/recite-config.php"
# 离线模式绝不能尝试下载。
printf '#!/usr/bin/env bash\nexit 91\n' > "$work/bin/curl"
chmod +x "$work/bin/curl"
export PATH="$work/bin:$PATH"
tar -czf "$package" -- index.html api.php
if bash update-server.sh "$site" --offline "$package"; then exit 1; fi
printf '%064d\n' 0 > "$package.sha256"
if bash update-server.sh "$site" --offline "$package"; then exit 1; fi
[[ $(<"$site/index.html") == 'previous page' ]]
[[ $(<"$site/api.php") == '<?php return false;' ]]
sha256sum "$package" | cut -d ' ' -f 1 > "$package.sha256"
bash update-server.sh "$site" --offline "$package"
bash update-server.sh "$site" --offline "$package"
for file in index.html api.php; do cmp -- "$site/$file" "$file"; done
[[ $(<"$site/recite-config.php") == 'test only' ]]
backups=("$work/.test site-recite-updates/"backup-*)
[[ ${#backups[@]} == 1 && $(<"${backups[0]}/index.html") == 'previous page' ]]
printf '离线更新、校验拦截、配置保留、备份及重复执行测试通过。\n'
