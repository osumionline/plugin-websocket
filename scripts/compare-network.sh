#!/usr/bin/env bash
# Compare WebSocket network workloads on the published tag and committed candidate.
set -euo pipefail

if [[ $# -lt 1 || $# -gt 5 ]]; then
    echo 'Usage: compare-network.sh <new-output-directory> [php-cli] [composer-php-file] [max-connections:10|100|500] [standard|recheck]' >&2
    exit 2
fi
root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
output=$(realpath -m -- "$1")
php_bin=$(command -v "${2:-php}") || { echo 'PHP CLI binary not found.' >&2; exit 2; }
php_bin=$(realpath -- "$php_bin")
composer_file=${3:-}
if [[ -z "$composer_file" ]]; then
    composer_file=$(command -v composer) || { echo 'Composer not found; pass its PHP file/PHAR as third argument.' >&2; exit 2; }
fi
composer_file=$(realpath -- "$composer_file")
[[ -f "$composer_file" && -r "$composer_file" ]] || { echo 'Pass the Composer PHP executable or composer.phar.' >&2; exit 2; }
[[ ! -e "$output" && ! -L "$output" ]] || { echo 'Output already exists; choose a fresh directory.' >&2; exit 2; }
"$php_bin" -r 'if (PHP_VERSION_ID < 80500 || PHP_SAPI !== "cli" || PHP_OS_FAMILY !== "Linux" || PHP_INT_SIZE !== 8) { fwrite(STDERR, "Use 64-bit Linux PHP CLI >=8.5.\n"); exit(1); }'
command -v python3 >/dev/null
max_connections=${4:-500}
preset=${5:-standard}
[[ "$preset" == standard || "$preset" == recheck ]] || { echo 'Expected standard or recheck.' >&2; exit 2; }
[[ "$preset" != recheck || "$max_connections" == 500 ]] || { echo 'Recheck requires maximum 500 (profiles 10 and 500).' >&2; exit 2; }
[[ "$max_connections" =~ ^(10|100|500)$ ]] || { echo 'Maximum connections must be 10, 100 or 500.' >&2; exit 2; }
if [[ "$max_connections" == 500 ]]; then
    fd_limit=$(ulimit -n)
    [[ "$fd_limit" == unlimited || "$fd_limit" -ge 1024 ]] || { echo 'Need at least 1024 file descriptors for 500 peers; do not alter global limits.' >&2; exit 2; }
fi
composer_version=$("$php_bin" "$composer_file" --no-ansi --version) || { echo 'Composer version check failed.' >&2; exit 2; }
if ! grep -Eq '^Composer version 2\.' <<< "$composer_version"; then
    echo 'Expected Composer 2 PHP file/PHAR, not a shell wrapper. In Plesk, pass the actual composer.phar as the third argument.' >&2
    exit 2
fi
printf '%s\n' "$composer_version"

git -C "$root" diff --quiet HEAD -- || { echo 'Commit tracked changes first.' >&2; exit 1; }
baseline=$(git -C "$root" rev-parse 'v2.0.0^{commit}')
[[ "$baseline" == '89116250ed56def1b28b20a6ae66f0a523865573' ]] || { echo 'Unexpected v2.0.0 reference.' >&2; exit 1; }
candidate=$(git -C "$root" rev-parse HEAD)
[[ "$candidate" != "$baseline" ]] || { echo 'Candidate equals baseline.' >&2; exit 1; }

# Use disposable archives; never update the working checkout or its vendor/lock.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR COMPOSER_ROOT_VERSION COMPOSER_NO_DEV COMPOSER_IGNORE_PLATFORM_REQ COMPOSER_IGNORE_PLATFORM_REQS
work=$(mktemp -d "${TMPDIR:-/tmp}/ofw-ws-network.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
for name in baseline candidate; do
    mkdir "$work/$name"
    ref=$baseline
    [[ "$name" != candidate ]] || ref=$candidate
    git -C "$root" archive "$ref" | tar -xf - -C "$work/$name"
    [[ ! -e "$work/$name/vendor" && ! -e "$work/$name/composer.lock" ]] || { echo 'Unexpected tracked vendor or lock.' >&2; exit 1; }
done
# Fail explicitly if a later release changes dependency metadata. This comparison
# is intentionally defined for the identical composer.json of this development phase.
cmp -s "$work/baseline/composer.json" "$work/candidate/composer.json" || { echo 'Composer metadata differs; review comparison protocol first.' >&2; exit 1; }
# The exact same network fixture and runner are used against each installation.
# Login and native OFW counter fixtures must also be identical.
for fixture in tests/Fixtures/Network/LoginComponent.php tests/Fixtures/Ofw/CounterComponent.php tests/Fixtures/Ofw/CounterTemplate.json; do
    cmp -s "$work/baseline/$fixture" "$work/candidate/$fixture" || { echo "Fixture differs: $fixture" >&2; exit 1; }
done
for file in run.py server.php; do
    cp -- "$work/candidate/benchmarks/$file" "$work/baseline/benchmarks/$file"
done
(
    cd "$work/baseline"
    "$php_bin" "$composer_file" update --with osumionline/framework:9.12.1 --no-install --no-plugins --no-scripts --no-interaction --prefer-dist --no-progress
)
[[ -s "$work/baseline/composer.lock" ]] || { echo 'Composer did not create a lock file.' >&2; exit 1; }
cp "$work/baseline/composer.lock" "$work/candidate/composer.lock"
for name in baseline candidate; do
    (
        cd "$work/$name"
        "$php_bin" "$composer_file" install --no-plugins --no-scripts --no-interaction --prefer-dist --no-progress
        "$php_bin" "$composer_file" check-platform-reqs --no-plugins --no-interaction
    )
done
cmp -s "$work/baseline/composer.lock" "$work/candidate/composer.lock" || { echo 'Resolved locks differ.' >&2; exit 1; }

# Keep raw reports, with no overwrite; summary is produced only after validation.
mkdir -p -- "$(dirname "$output")"
mkdir -- "$output"
# Archives are intentionally not Git worktrees. Avoid discovering an enclosing repo.
export GIT_CEILING_DIRECTORIES="$work"
rounds=(1 2 3)
sizes=(0 1 10 100 500)
if [[ "$preset" == recheck ]]; then rounds=(1 2 3 4); sizes=(10 500); fi
for round in "${rounds[@]}"; do
    if [[ "$preset" == recheck ]]; then
        order=(baseline-legacy candidate-legacy)
        if (( round % 2 == 0 )); then order=(candidate-legacy baseline-legacy); fi
    else
        case "$round" in
            1) order=(baseline-legacy candidate-legacy candidate-combined) ;;
            2) order=(candidate-legacy candidate-combined baseline-legacy) ;;
            3) order=(candidate-combined baseline-legacy candidate-legacy) ;;
        esac
    fi
    for n in "${sizes[@]}"; do
        [[ "$n" -le "$max_connections" ]] || continue
        idle=3
        probe=100
        seconds=3
        cap=2000
        if [[ "$preset" == recheck ]]; then
            seconds=8
            if [[ "$n" == 10 ]]; then cap=40000; fi
        fi
        if [[ "$n" == 0 ]]; then idle=5; probe=0; fi
        for variant in "${order[@]}"; do
            name=${variant%-*}
            profile=${variant##*-}
            echo "Round $round: $variant, $n peers" >&2
            python3 -u "$work/$name/benchmarks/run.py" --php "$php_bin" --connections "$n" \
                --seconds "$seconds" --idle-seconds "$idle" --max-requests-per-peer "$cap" --fanout-rounds 100 \
                --probe-ms "$probe" --extension-profile "$profile" --comparison-input \
                --output "$output/$variant-$n-$round.json"
        done
    done
done
python3 "$work/candidate/benchmarks/summarize-network-comparison.py" \
    "$output" "$work" "$baseline" "$candidate" "$max_connections" "$preset"
printf '\nNETWORK COMPARISON COMPLETED\nResults: %s\n' "$output"
