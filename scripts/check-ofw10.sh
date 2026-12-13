#!/usr/bin/env bash
# Compatibility experiment: never modify the caller's composer.json or vendor directory.
set -euo pipefail

root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
ofw_ref=f29369d1ab2c3032c2801755b9d95e1bf92ab67a
if [[ $# -gt 2 ]]; then
    echo 'Usage: check-ofw10.sh [php-cli] [composer-php-file]' >&2
    exit 2
fi
php_bin=$(command -v "${1:-php}") || { echo 'PHP CLI binary not found.' >&2; exit 2; }
php_bin=$(realpath -- "$php_bin")
composer_file=${2:-}
if [[ -z "$composer_file" ]]; then
    composer_file=$(command -v composer) || { echo 'Composer not found; pass its PHP file/PHAR.' >&2; exit 2; }
fi
composer_file=$(realpath -- "$composer_file")
[[ -f "$composer_file" && -r "$composer_file" ]] || { echo 'Pass a readable Composer PHP file/PHAR.' >&2; exit 2; }
if ! git -C "$root" diff --quiet HEAD --; then
    echo 'Commit tracked changes before running the compatibility check.' >&2
    exit 1
fi
"$php_bin" -r 'if (PHP_VERSION_ID < 80600 || PHP_SAPI !== "cli") { fwrite(STDERR, "Use PHP 8.6 CLI or newer for the OFW 10 experiment.\n"); exit(1); }'
command -v python3 >/dev/null
# A caller-provided Composer file or vendor path must not escape this isolated directory.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR COMPOSER_ROOT_VERSION COMPOSER_NO_DEV COMPOSER_IGNORE_PLATFORM_REQ COMPOSER_IGNORE_PLATFORM_REQS
composer_version=$("$php_bin" "$composer_file" --no-ansi --version) || { echo 'Composer version check failed.' >&2; exit 2; }
if ! grep -Eq '^Composer version 2\.' <<< "$composer_version"; then
    echo 'Expected Composer 2 PHP file/PHAR, not a shell wrapper. In Plesk, pass the actual composer.phar as the second argument.' >&2
    exit 2
fi
work=$(mktemp -d "${TMPDIR:-/tmp}/ofw-ws-compat.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/plugin"
plugin_ref=$(git -C "$root" rev-parse HEAD)
echo "Plugin commit: $plugin_ref"
echo "OFW development commit: $ofw_ref"
"$php_bin" -v
printf '%s\n' "$composer_version"
git -C "$root" archive HEAD | tar -xf - -C "$work/plugin"
git clone --quiet --single-branch --branch 10.x-dev https://github.com/osumionline/framework.git "$work/framework"
git -C "$work/framework" checkout --quiet --detach "$ofw_ref"
[[ $(git -C "$work/framework" rev-parse HEAD) == "$ofw_ref" ]]
cd "$work/plugin"
# The branch still declares 9.12.1. Override its version ONLY in this temporary
# path repository, not in OFW or in the real plugin metadata.
python3 - <<'PY'
import json
from pathlib import Path
p = Path('composer.json')
data = json.loads(p.read_text())
data['require']['osumionline/framework'] = '10.0.0-dev'
data['repositories'] = [{
    'type': 'path', 'url': '../framework',
    'options': {'symlink': False, 'reference': 'auto',
                'versions': {'osumionline/framework': '10.0.0-dev'}}
}]
p.write_text(json.dumps(data, indent=2) + '\n')
PY
"$php_bin" "$composer_file" update --no-interaction --prefer-dist --no-progress --no-plugins --no-scripts
[[ -s composer.lock ]] || { echo 'Composer did not create a lock file.' >&2; exit 1; }
"$php_bin" "$composer_file" check-platform-reqs --no-plugins --no-interaction
"$php_bin" "$composer_file" show osumionline/framework
"$php_bin" "$composer_file" show cboden/ratchet
"$php_bin" "$composer_file" show ratchet/rfc6455
"$php_bin" "$composer_file" show phpunit/phpunit
# Do not accept a fallback to the published framework or an unexpected revision.
"$php_bin" -r 'require "vendor/autoload.php"; $p="osumionline/framework"; $ref=Composer\InstalledVersions::getReference($p); if ($ref !== $argv[1]) { fwrite(STDERR,"Unexpected OFW source reference: ".($ref ?? "null")."\n"); exit(1); } echo "Verified OFW reference: $ref\n";' "$ofw_ref"
# composer.json's test script is phpunit. Use the selected CLI explicitly,
# including PHPUnit's generated Composer proxy, rather than a system PHP.
"$php_bin" vendor/bin/phpunit
printf '\nOFW DEVELOPMENT COMPATIBILITY CHECK PASSED\n'
