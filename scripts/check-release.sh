#!/usr/bin/env bash
# Validate the candidate or the published package in disposable directories.
set -euo pipefail

version=2.0.0
package=osumionline/plugin-websocket
root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
mode=${1:-candidate}
case "$mode" in
    candidate)
        [[ $# -le 1 ]] || { echo 'Usage: check-release.sh candidate' >&2; exit 1; }
        git -C "$root" diff --quiet HEAD -- || { echo 'Commit tracked changes first.' >&2; exit 1; }
        ref=$(git -C "$root" rev-parse HEAD)
        ;;
    published)
        [[ $# -eq 2 && $2 =~ ^[0-9a-f]{40}$ ]] || { echo 'Usage: check-release.sh published <tag-commit-sha>' >&2; exit 1; }
        ref=$2
        [[ $(git -C "$root" rev-parse "v$version^{commit}") == "$ref" ]] || { echo 'Local tag does not match expected commit.' >&2; exit 1; }
        ;;
    *) echo 'Unknown release check mode.' >&2; exit 1 ;;
esac
command -v composer >/dev/null
php -r 'if (PHP_VERSION_ID < 80500 || PHP_SAPI !== "cli") { fwrite(STDERR, "Use PHP 8.5 CLI or newer.\n"); exit(1); }'
# Do not inherit alternate project or vendor paths from the calling shell.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR COMPOSER_ROOT_VERSION
work=$(mktemp -d "${TMPDIR:-/tmp}/ofw-ws-release.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
printf 'Mode: %s\nPackage: %s %s\nExpected commit: %s\n' "$mode" "$package" "$version" "$ref"
php -v
composer --version
if [[ "$mode" == candidate ]]; then
    mkdir "$work/plugin"
    git -C "$root" archive "$ref" | tar -xf - -C "$work/plugin"
    cd "$work/plugin"
    [[ ! -e vendor && ! -e composer.lock ]] || { echo 'Unexpected tracked vendor or lock file.' >&2; exit 1; }
    php -r '$c=json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR); if ($c["name"] !== $argv[1] || $c["version"] !== $argv[2]) { fwrite(STDERR, "Unexpected package name/version.\n"); exit(1); }' "$package" "$version"
    composer validate --strict --no-check-lock --no-check-version
    composer update --no-interaction --prefer-dist --no-progress
    composer check-platform-reqs
    composer audit
    find src tests benchmarks -type f -name '*.php' -print0 | xargs -0 -n1 php -l
    composer test
    composer install --no-dev --no-interaction --prefer-dist --no-progress
    composer check-platform-reqs --no-dev
    composer audit --no-dev
    php -r 'require "vendor/autoload.php"; if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class) || !class_exists(\Osumi\OsumiFramework\Plugins\OWebsocketAction::class)) exit(1); echo "Autoload OK\n";'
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
    composer update --no-dev --no-interaction --prefer-dist --no-progress
    composer check-platform-reqs --no-dev
    composer audit --no-dev
    composer show "$package"
    php -r 'require "vendor/autoload.php"; $p=$argv[1]; $v=ltrim(Composer\InstalledVersions::getPrettyVersion($p) ?? "", "v"); $ref=Composer\InstalledVersions::getReference($p); if ($v !== $argv[2] || $ref !== $argv[3]) { fwrite(STDERR, "Unexpected installed version or source reference.\n"); exit(1); } if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class) || !class_exists(\Osumi\OsumiFramework\Plugins\OWebsocketAction::class)) exit(1); echo "Verified package: $p $v ($ref)\nAutoload OK\n";' "$package" "$version" "$ref"
    printf '\nPUBLISHED RELEASE CHECK PASSED\n'
fi
