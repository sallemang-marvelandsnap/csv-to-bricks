#!/usr/bin/env bash
# Stack-aware WP-CLI wrapper for Homebrew PHP.
# Homebrew PHP uses /tmp/mysql.sock for DB_HOST=localhost. MAMP, Local, Lando,
# and DDEV each keep MySQL somewhere else. This picks a socket from the project
# you are in, so `wp` works on any site without php.ini, wp-config, or aliases.
#
# Install once on your machine (not committed as ~/bin/wp):
#   mkdir -p ~/bin
#   cp bin/wp-wrapper.sh ~/bin/wp
#   chmod +x ~/bin/wp
# Ensure ~/bin is before /usr/local/bin on PATH.
set -euo pipefail

REAL_WP="/usr/local/bin/wp"
PHP_BIN="${WP_CLI_PHP:-$(command -v php)}"
MAMP_SOCK="/Applications/MAMP/tmp/mysql/mysql.sock"
HERD_SOCK="${HOME}/Library/Application Support/Herd/config/mysql/mysql.sock"
LOCAL_SITES_JSON="${HOME}/Library/Application Support/Local/sites.json"
# Hide PHP 8.4 deprecations from the bundled WP-CLI phar (May 2022).
PHP_ARGS=(-d memory_limit=512M -d error_reporting=16383)

usage_error() {
  echo "wp wrapper: $*" >&2
}

# Resolve --path if WP-CLI was given an explicit root.
wp_start_dir="$PWD"
prev=""
for arg in "$@"; do
  if [[ "$prev" == "--path" ]]; then
    wp_start_dir="$arg"
    break
  fi
  case "$arg" in
    --path=*)
      wp_start_dir="${arg#--path=}"
      break
      ;;
  esac
  prev="$arg"
done

# Walk up from the start dir looking for a marker file; print that directory.
find_up() {
  local dir="$1"
  local name="$2"
  while [[ -n "$dir" && "$dir" != "/" ]]; do
    if [[ -e "$dir/$name" ]]; then
      printf '%s\n' "$dir"
      return 0
    fi
    dir="$(dirname "$dir")"
  done
  return 1
}

abs_dir() {
  local dir="$1"
  if [[ -d "$dir" ]]; then
    (cd "$dir" && pwd)
  else
    printf '%s\n' "$dir"
  fi
}

start_dir="$(abs_dir "$wp_start_dir")"
wp_root="$(find_up "$start_dir" "wp-config.php" || true)"
lando_root="$(find_up "$start_dir" ".lando.yml" || true)"
ddev_root="$(find_up "$start_dir" ".ddev" || true)"

apply_socket() {
  local sock="$1"
  PHP_ARGS+=(
    -d "mysqli.default_socket=${sock}"
    -d "pdo_mysql.default_socket=${sock}"
    -d "mysql.default_socket=${sock}"
  )
}

local_id_for_root() {
  local root="$1"
  [[ -f "$LOCAL_SITES_JSON" && -n "$root" ]] || return 1
  "$PHP_BIN" -r '
    $sites = json_decode(file_get_contents($argv[1]), true);
    if (!is_array($sites)) {
      exit(1);
    }
    $root = realpath($argv[2]) ?: $argv[2];
    foreach ($sites as $id => $site) {
      $path = $site["path"] ?? "";
      $path = preg_replace("#^~#", getenv("HOME"), $path);
      $real = realpath($path) ?: rtrim($path, "/");
      if ($real !== "" && ($root === $real || str_starts_with($root, $real . "/"))) {
        echo $id;
        exit(0);
      }
    }
    exit(1);
  ' "$LOCAL_SITES_JSON" "$root"
}

# Most specific environment first. Never fall through to MAMP inside another stack.
if [[ -n "$lando_root" ]]; then
  usage_error "this looks like a Lando site; use: lando wp $*"
elif [[ -n "$ddev_root" ]]; then
  usage_error "this looks like a DDEV site; use: ddev wp $*"
elif local_id="$(local_id_for_root "${wp_root:-$start_dir}" || true)" && [[ -n "$local_id" ]]; then
  local_sock=""
  for candidate in \
    "${HOME}/Library/Application Support/Local/run/${local_id}/mysql/mysqld.sock" \
    "${HOME}/Library/Application Support/Local/run/${local_id}/mysql/mysql.sock"
  do
    if [[ -S "$candidate" ]]; then
      local_sock="$candidate"
      break
    fi
  done
  if [[ -n "$local_sock" ]]; then
    apply_socket "$local_sock"
  else
    usage_error "this looks like a Local site, but MySQL is not running (or Local is using TCP only)."
    usage_error "Start the site in Local, or use Local's \"Open site shell\"."
  fi
elif [[ -S "$MAMP_SOCK" ]]; then
  apply_socket "$MAMP_SOCK"
elif [[ -S "$HERD_SOCK" ]]; then
  apply_socket "$HERD_SOCK"
fi

# Honor extra PHP flags if the user already set them.
# shellcheck disable=SC2206
if [[ -n "${WP_CLI_PHP_ARGS:-}" ]]; then
  extra_args=( $WP_CLI_PHP_ARGS )
  PHP_ARGS+=("${extra_args[@]}")
fi

exec "$PHP_BIN" "${PHP_ARGS[@]}" "$REAL_WP" "$@"
