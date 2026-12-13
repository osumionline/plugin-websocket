#!/usr/bin/env bash
# Compare the published v2.0.0 and committed candidate with identical dependencies.
set -euo pipefail

if [[ $# -lt 1 || $# -gt 3 ]]; then
    echo 'Usage: compare-channel-delivery.sh <new-output-directory> [php-cli] [composer-php-file]' >&2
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
work=$(mktemp -d "${TMPDIR:-/tmp}/ofw-ws-delivery.XXXXXXXX")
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
runner="$work/candidate/benchmarks/channel-delivery.php"
[[ -f "$runner" ]] || { echo 'Missing candidate benchmark in committed archive.' >&2; exit 1; }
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

# Create output only after installation; a failed run leaves partial evidence but
# no summary/marker. Never overwrite an earlier run.
mkdir -p -- "$(dirname "$output")"
mkdir -- "$output"
for round in 1 2 3; do
    order=(baseline candidate)
    if [[ "$round" == 2 ]]; then order=(candidate baseline); fi
    for name in "${order[@]}"; do
        echo "Round $round: $name" >&2
        "$php_bin" "$runner" "$work/$name" > "$output/$name-$round.json.tmp"
        mv -- "$output/$name-$round.json.tmp" "$output/$name-$round.json"
    done
done
python3 - "$output" "$work" "$baseline" "$candidate" <<'PY'
import hashlib
import json
import pathlib
import statistics
import sys

output, work = map(pathlib.Path, sys.argv[1:3])
refs = dict(zip(('baseline', 'candidate'), sys.argv[3:5]))
lock = (work / 'baseline/composer.lock').read_bytes()
lock_data = json.loads(lock)
metadata = {
    'refs': refs,
    'lock_sha256': hashlib.sha256(lock).hexdigest(),
    'packages': {p['name']: {'version': p['version'], 'reference': p.get('source', {}).get('reference') or p.get('dist', {}).get('reference')}
                 for p in lock_data['packages'] + lock_data.get('packages-dev', [])},
    'runner_sha256': hashlib.sha256((work / 'candidate/benchmarks/channel-delivery.php').read_bytes()).hexdigest(),
    'rounds': 3,
    'sampling': 'median of three per-process medians, five samples per mode per process; all raw reports retained',
    'cases': {},
}
reports = {}
expected_cases = {f'{n}-{profile}' for n in (10, 100, 500) for profile in ('single', 'overlap')}
for name in refs:
    reports[name] = []
    sha = hashlib.sha256((work / name / 'src/OWebsocket.php').read_bytes()).hexdigest()
    for round_no in range(1, 4):
        report = json.loads((output / f'{name}-{round_no}.json').read_text())
        if report['facade_sha256'] != sha or report['plugin_errors'] != 0 or set(report['cases']) != expected_cases:
            raise RuntimeError(f'Unexpected benchmark report: {name}-{round_no}')
        if report['diagnostics_after_cleanup']['running'] or report['diagnostics_after_cleanup']['stopping'] or any(
            report['diagnostics_after_cleanup'][key] for key in ('connections', 'associated_connections', 'users', 'actions', 'timers', 'tcp_connections', 'upgraded_connections', 'awaiting_first_validation', 'channels', 'channel_memberships')
        ):
            raise RuntimeError(f'Leaked state: {name}-{round_no}')
        if report['has_detailed_api'] != (name == 'candidate') or report['has_contextual_api'] != (name == 'candidate'):
            raise RuntimeError(f'Unexpected API set: {name}-{round_no}')
        reports[name].append(report)
first = reports['baseline'][0]
for rs in reports.values():
    for report in rs:
        for field in ('php', 'php_binary', 'memory_limit', 'opcache_cli', 'dependencies', 'samples'):
            if report[field] != first[field]:
                raise RuntimeError(f'Incomparable benchmark environment: {field}')
metadata['environment'] = {field: first[field] for field in ('php', 'php_binary', 'memory_limit', 'opcache_cli', 'dependencies', 'samples')}
for case in sorted(expected_cases, key=lambda x: (int(x.split('-')[0]), x)):
    modes = {}
    for name, mode in (('baseline', 'legacy'), ('candidate', 'legacy'), ('candidate', 'detailed'), ('candidate', 'contextual')):
        observations = [r['cases'][case][mode] for r in reports[name]]
        medians = [v['median_us_per_batch'] for v in observations]
        if any(len(v['samples_us_per_batch']) != 5 or v['median_us_per_batch'] <= 0 for v in observations):
            raise RuntimeError(f'Invalid observations: {case}/{name}/{mode}')
        modes[f'{name}_{mode}'] = {'round_medians_us_per_batch': medians, 'median_us_per_batch': statistics.median(medians),
                                   'max_peak_delta_bytes': max(v['max_peak_delta_bytes'] for v in observations)}
    before = modes['baseline_legacy']['median_us_per_batch']
    after = modes['candidate_legacy']['median_us_per_batch']
    modes['legacy_time_delta_percent'] = 100 * (after / before - 1)
    metadata['cases'][case] = modes
with (output / 'summary.json').open('x') as out:
    json.dump(metadata, out, indent=2, allow_nan=False)
    out.write('\n')
PY
printf '\nCHANNEL DELIVERY COMPARISON COMPLETED\nResults: %s\n' "$output"
