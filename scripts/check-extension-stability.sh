#!/usr/bin/env bash
# Bounded, sequential, loopback-only stability workloads against the local candidate.
set -euo pipefail

if [[ $# -lt 1 || $# -gt 2 ]]; then
    echo 'Usage: check-extension-stability.sh <new-output-directory> [php-cli]' >&2
    exit 2
fi
root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
output=$(realpath -m -- "$1")
php_bin=$(command -v "${2:-php}") || { echo 'PHP CLI binary not found.' >&2; exit 2; }
php_bin=$(realpath -- "$php_bin")
[[ ! -e "$output" && ! -L "$output" ]] || { echo 'Output already exists; choose a fresh directory.' >&2; exit 2; }
command -v python3 >/dev/null
cd "$root"
git diff --quiet HEAD -- || { echo 'Commit tracked changes first.' >&2; exit 1; }
ref=$(git rev-parse HEAD)
[[ -f vendor/autoload.php && -s composer.lock ]] || { echo 'Install candidate dependencies first.' >&2; exit 1; }
"$php_bin" -r 'if (PHP_VERSION_ID < 80600 || PHP_SAPI !== "cli" || PHP_OS_FAMILY !== "Linux" || PHP_INT_SIZE !== 8 || !function_exists("pcntl_signal") || !gc_enabled()) { fwrite(STDERR, "Use 64-bit Linux PHP >=8.6 CLI with pcntl and natural GC enabled.\n"); exit(1); } require "vendor/autoload.php"; if (Composer\InstalledVersions::getPrettyVersion("osumionline/framework") !== "9.12.1") { fwrite(STDERR, "Use OFW 9.12.1 for this stability check.\n"); exit(1); }'
fd_limit=$(ulimit -n)
[[ "$fd_limit" == unlimited || "$fd_limit" -ge 1024 ]] || { echo 'Need at least 1024 file descriptors for 500 peers; do not alter global limits.' >&2; exit 2; }
lock_sha=$(sha256sum composer.lock | cut -d ' ' -f1)
mkdir -p -- "$(dirname "$output")"
mkdir -- "$output"
runner="$root/benchmarks/run.py"
run() {
    local name=$1
    shift
    echo "Stability profile: $name" >&2
    python3 -u "$runner" --php "$php_bin" --extension-profile combined --comparison-input \
        "$@" --output "$output/$name.json"
}
run idle --connections 0 --idle-seconds 60 --probe-ms 0
run soak-100 --connections 100 --soak-cycles 5 --soak-seconds 75 --idle-seconds 5 --soak-interval 5 --probe-ms 100
run soak-500 --connections 500 --soak-cycles 3 --soak-seconds 75 --idle-seconds 5 --soak-interval 5 --probe-ms 100
run churn-natural --connections 10 --soak-cycles 20 --soak-seconds 10 --idle-seconds 2 --soak-interval 5 --probe-ms 0
run churn-explicit-gc --connections 10 --soak-cycles 20 --soak-seconds 10 --idle-seconds 2 --soak-interval 5 --probe-ms 0 --soak-gc
python3 "$root/benchmarks/summarize-extension-stability.py" "$output" "$root" "$ref" "$lock_sha"
printf '\nEXTENSION STABILITY CHECK COMPLETED\nResults: %s\n' "$output"
