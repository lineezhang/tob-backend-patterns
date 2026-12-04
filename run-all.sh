#!/usr/bin/env bash
#
# 依次运行全部 demo 的用例与演示脚本。
# - 本机有 php 时直接跑；
# - 没有 php 时用 Docker 容器跑（默认使用本机已有的 7.4 镜像）。
#
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# 默认使用官方镜像。本机已有其他 PHP 7.4 镜像时可用 PHP_IMAGE 覆盖：
#   PHP_IMAGE=my-registry/php:7.4 bash run-all.sh
IMAGE="${PHP_IMAGE:-php:7.4-cli}"
DEMOS=(query-dsl mini-workflow rule-engine-lite dataperm-guard)

failed=0

run_one() {
    local dir="$1"
    local script="$2"

    if command -v php >/dev/null 2>&1; then
        ( cd "$ROOT/$dir" && php "$script" )
    else
        docker run --rm -v "$ROOT/$dir":/app -w /app "$IMAGE" php "$script"
    fi
}

for dir in "${DEMOS[@]}"; do
    echo
    echo "################################################################"
    echo "# $dir"
    echo "################################################################"

    for script in tests.php demo.php; do
        echo
        echo "--- $dir/$script ---"
        run_one "$dir" "$script"
        status=$?
        if [ "$status" -ne 0 ]; then
            echo "!! $dir/$script 退出码 $status"
            failed=1
        fi
    done
done

echo
if [ "$failed" -eq 0 ]; then
    echo "全部通过"
else
    echo "存在失败"
fi

exit "$failed"
