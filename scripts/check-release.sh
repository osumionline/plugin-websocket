#!/usr/bin/env bash
# Validate the candidate or published package in disposable directories.
set -euo pipefail

version=2.1.0
package=osumionline/plugin-websocket
root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
usage() {
    echo 'Usage: check-release.sh candidate [php-cli] [composer-php-file]' >&2
    echo '       check-release.sh published <tag-commit-sha> [php-cli] [composer-php-file]' >&2
    exit 2
}
mode=${1:-candidate}
case "$mode" in
    candidate)
        [[ $# -le 3 ]] || usage
        git -C "$root" diff --quiet HEAD -- || { echo 'Commit tracked changes first.' >&2; exit 1; }
        ref=$(git -C "$root" rev-parse HEAD)
        php_arg=${2:-php}
        composer_arg=${3:-}
        ;;
    published)
        [[ $# -ge 2 && $# -le 4 && $2 =~ ^[0-9a-f]{40}$ ]] || usage
        ref=$2
        [[ $(git -C "$root" rev-parse "v$version^{commit}") == "$ref" ]] || { echo 'Local tag does not match expected commit.' >&2; exit 1; }
        php_arg=${3:-php}
        composer_arg=${4:-}
        ;;
    *) usage ;;
esac
php_bin=$(command -v "$php_arg") || { echo 'PHP CLI binary not found.' >&2; exit 2; }
php_bin=$(realpath -- "$php_bin")
if [[ -z "$composer_arg" ]]; then
    composer_arg=$(command -v composer) || { echo 'Composer not found; pass its PHP file/PHAR.' >&2; exit 2; }
fi
composer_file=$(realpath -- "$composer_arg")
[[ -f "$composer_file" && -r "$composer_file" ]] || { echo 'Pass a readable Composer PHP file/PHAR.' >&2; exit 2; }
"$php_bin" -r 'declare(strict_types=1); if (PHP_VERSION_ID < 80500 || PHP_SAPI !== "cli") { fwrite(STDERR, "Use PHP 8.5 CLI or newer.\n"); exit(1); }'
# Do not inherit alternate project paths or switches that bypass validation.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR COMPOSER_ROOT_VERSION COMPOSER_NO_DEV COMPOSER_IGNORE_PLATFORM_REQ COMPOSER_IGNORE_PLATFORM_REQS COMPOSER_NO_AUDIT COMPOSER_NO_BLOCKING COMPOSER_NO_SECURITY_BLOCKING
# Never execute dependency plugins or scripts in the validation environment.
composer_cmd=("$php_bin" "$composer_file" --no-plugins --no-scripts --no-interaction)
composer_version=$("${composer_cmd[@]}" --no-ansi --version) || { echo 'Composer version check failed.' >&2; exit 2; }
if ! grep -Eq '^Composer version 2\.' <<< "$composer_version"; then
    echo 'Expected Composer 2 PHP file/PHAR, not a shell wrapper. In Plesk, pass the actual composer.phar.' >&2
    exit 2
fi
work=$(mktemp -d "${TMPDIR:-/tmp}/ofw-ws-release.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
printf 'Mode: %s\nPackage: %s %s\nExpected commit: %s\n' "$mode" "$package" "$version" "$ref"
"$php_bin" -v
printf '%s\n' "$composer_version"
if [[ "$mode" == candidate ]]; then
    mkdir "$work/plugin"
    git -C "$root" archive "$ref" | tar -xf - -C "$work/plugin"
    cd "$work/plugin"
    [[ ! -e vendor && ! -e composer.lock ]] || { echo 'Unexpected tracked vendor or lock file.' >&2; exit 1; }
    "$php_bin" -r 'declare(strict_types=1); $c=json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR); if ($c["name"] !== $argv[1] || $c["version"] !== $argv[2]) { fwrite(STDERR, "Unexpected package name/version.\n"); exit(1); }' "$package" "$version"
    "${composer_cmd[@]}" validate --strict --no-check-lock --no-check-version
    "${composer_cmd[@]}" update --prefer-dist --no-progress
    [[ -s composer.lock ]] || { echo 'Composer did not create a lock file.' >&2; exit 1; }
    "${composer_cmd[@]}" check-platform-reqs
    "${composer_cmd[@]}" audit
    "${composer_cmd[@]}" show osumionline/framework
    "${composer_cmd[@]}" show cboden/ratchet
    "${composer_cmd[@]}" show ratchet/rfc6455
    "${composer_cmd[@]}" show phpunit/phpunit
    find src tests benchmarks -type f -name '*.php' -print0 | xargs -0 -r -n1 "$php_bin" -l
    "$php_bin" vendor/bin/phpunit
    # The lock is preserved; force a clean production-only vendor installation.
    rm -rf -- "$work/plugin/vendor"
    "${composer_cmd[@]}" install --no-dev --prefer-dist --no-progress
    "${composer_cmd[@]}" check-platform-reqs --no-dev
    "${composer_cmd[@]}" audit --no-dev
    "$php_bin" -r 'declare(strict_types=1); require "vendor/autoload.php"; if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class) || !class_exists(\Osumi\OsumiFramework\Plugins\OWebsocketAction::class) || Composer\InstalledVersions::isInstalled("phpunit/phpunit")) exit(1); echo "Autoload OK\n";'
    printf '\nRELEASE CANDIDATE CHECK PASSED\n'
else
    mkdir "$work/consumer"
    cd "$work/consumer"
    cat > composer.json <<JSON
{
  "name": "local/websocket-release-smoke",
  "require": {"$package": "$version"},
  "config": {"allow-plugins": {"osumionline/plugin-updater": false}}
}
JSON
    "${composer_cmd[@]}" update --no-dev --prefer-dist --no-progress
    [[ -s composer.lock ]] || { echo 'Composer did not create a lock file.' >&2; exit 1; }
    "${composer_cmd[@]}" check-platform-reqs --no-dev
    "${composer_cmd[@]}" audit --no-dev
    "${composer_cmd[@]}" show "$package"
    "$php_bin" -r 'declare(strict_types=1); require "vendor/autoload.php"; $p=$argv[1]; $v=ltrim(Composer\InstalledVersions::getPrettyVersion($p) ?? "", "v"); $ref=Composer\InstalledVersions::getReference($p); if ($v !== $argv[2] || $ref !== $argv[3]) { fwrite(STDERR, "Unexpected installed version or source reference.\n"); exit(1); } if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class) || !class_exists(\Osumi\OsumiFramework\Plugins\OWebsocketAction::class)) exit(1); echo "Verified package: $p $v ($ref)\nAutoload OK\n";' "$package" "$version" "$ref"
    printf '\nPUBLISHED RELEASE CHECK PASSED\n'
fi
