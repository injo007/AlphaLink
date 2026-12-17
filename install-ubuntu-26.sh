#!/usr/bin/env bash

# Install or deploy AlphaLink on Ubuntu 26.04 LTS. Fresh installation refuses
# to overwrite an existing app, environment file, PostgreSQL role, or database.
set -Eeuo pipefail
umask 077
set +x

readonly APP_ROOT=/var/www/alphalink
readonly SOURCE_ROOT=/var/www/alphalink/source
readonly RELEASES_ROOT=/var/www/alphalink/releases
readonly SHARED_ROOT=/var/www/alphalink/shared
readonly CURRENT_ROOT=/var/www/alphalink/current
readonly API_ROOT=/var/www/alphalink/current/apps/api
readonly ENV_ROOT=/etc/alphalink
readonly BACKUP_ROOT=/var/backups/alphalink
readonly INSTALL_ASSETS_ROOT=/var/www/alphalink/shared/storage/app/private/install-assets
readonly INSTALLER_DIRECTORY="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
readonly DB_NAME=alphalink
readonly DB_USER=alphalink
readonly PHP_VERSION=8.5

info() { printf '[alphalink-install] %s\n' "$*"; }
fail() { printf '[alphalink-install] ERROR: %s\n' "$*" >&2; exit 1; }

nginx_app_domain() {
    local nginx_config="$1"

    awk '
        /^[[:space:]]*#/ { next }
        $1 == "server_name" {
            for (i = 2; i <= NF; i++) {
                sub(/;$/, "", $i)
                if ($i != "" && $i != "_") {
                    print $i
                    exit
                }
            }
        }
    ' "$nginx_config"
}

valid_app_domain() {
    [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]
}

verify_local_https_application_health() {
    local domain="$1"

    curl --fail --silent --show-error --output /dev/null \
        --resolve "${domain}:443:127.0.0.1" "https://${domain}/up"
    curl --fail --silent --show-error --output /dev/null \
        --resolve "${domain}:443:127.0.0.1" "https://${domain}/sign-in"
}

install_app_access_helper() {
    local source="$API_ROOT/bin/alphalink-app-access"
    local sudoers=/etc/sudoers.d/alphalink-app-access temporary_sudoers

    [[ -x "$source" ]] || fail 'The app access helper is missing or not executable.'
    command -v sudo >/dev/null 2>&1 || fail 'The sudo package is required for the app access control.'
    command -v visudo >/dev/null 2>&1 || fail 'visudo is required for the app access control.'

    install -o root -g root -m 0755 -- "$source" /usr/local/sbin/alphalink-app-access
    temporary_sudoers="$(mktemp /etc/sudoers.d/.alphalink-app-access.XXXXXX)"
    printf '%s\n' \
        'www-data ALL=(root) NOPASSWD: /usr/local/sbin/alphalink-app-access status' \
        'www-data ALL=(root) NOPASSWD: /usr/local/sbin/alphalink-app-access require-proxy' \
        'www-data ALL=(root) NOPASSWD: /usr/local/sbin/alphalink-app-access allow-direct' \
        > "$temporary_sudoers"
    chmod 0440 "$temporary_sudoers"
    visudo -cf "$temporary_sudoers" >/dev/null
    mv -- "$temporary_sudoers" "$sudoers"
    chown root:root "$sudoers"
}

restrict_app_https_ingress() {
    local domain="$1" config=/etc/nginx/sites-available/alphalink
    local access=/etc/nginx/alphalink-app-access.conf
    local restricted=/etc/nginx/alphalink-app-access-restricted.conf
    local mode_file="$ENV_ROOT/app-access-mode" mode allowed_list address
    local -a allowed_ips=()

    valid_app_domain "$domain" || fail 'Cannot restrict app ingress without a valid app domain.'
    allowed_list="${ALPHALINK_APP_ALLOWED_IPS:-37.27.184.206}"
    IFS=, read -r -a allowed_ips <<< "$allowed_list"
    (( ${#allowed_ips[@]} > 0 )) || fail 'The app ingress allowlist is empty.'
    for address in "${allowed_ips[@]}"; do
        valid_public_ipv4 "$address" || fail "Invalid app ingress IPv4 address: ${address}"
    done

    {
        printf 'allow 127.0.0.1;\nallow ::1;\n'
        for address in "${allowed_ips[@]}"; do
            printf 'allow %s;\n' "$address"
        done
        printf 'deny all;\n'
    } > "$restricted"
    chmod 0644 "$restricted"
    chown root:root "$restricted"
    if [[ ! -f "$access" ]]; then
        install -o root -g root -m 0644 -- "$restricted" "$access"
    fi

    cat > /etc/nginx/alphalink-public-callbacks.conf <<'NGINX'
location ~ ^/api/v1/(?:health|subscribe|contact|opt-out|tracking/campaign-events|stats|campaign|drop|stats-drop|campaigns/[0-9a-f-]+/(?:test-click|[0-9a-f-]+/(?:click|unsubscribe)))$ {
    allow all;
    include fastcgi_params;
    fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
    fastcgi_param DOCUMENT_ROOT $realpath_root;
    fastcgi_param ALPHALINK_ENV_DIR /etc/alphalink;
}
NGINX
    chmod 0644 /etc/nginx/alphalink-public-callbacks.conf

    python3 - "$config" "$domain" <<'PYTHON'
from pathlib import Path
import sys

config = Path(sys.argv[1])
domain = sys.argv[2]
content = config.read_text()
marker = f'    server_name {domain};'
directive = '    include /etc/nginx/alphalink-app-access.conf;'
callbacks = '    include /etc/nginx/alphalink-public-callbacks.conf;'
if marker not in content:
    raise SystemExit('The HTTPS app server block was not found in Nginx configuration.')
if directive not in content:
    content = content.replace(marker, marker + '\n' + directive, 1)
if callbacks not in content:
    content = content.replace(directive, directive + '\n' + callbacks, 1)
config.write_text(content)
PYTHON

    install_app_access_helper
    if [[ -f "$mode_file" ]]; then
        mode="$(tr -d '[:space:]' < "$mode_file")"
    elif grep -Eq '^[[:space:]]*allow[[:space:]]+all;' "$access" \
        && ! grep -Eq '^[[:space:]]*deny[[:space:]]+all;' "$access"; then
        mode=direct
    else
        mode=required
    fi

    case "$mode" in
        required)
            /usr/local/sbin/alphalink-app-access require-proxy >/dev/null
            ;;
        direct)
            /usr/local/sbin/alphalink-app-access allow-direct >/dev/null
            ;;
        *)
            fail 'The saved app access mode is invalid.'
            ;;
    esac
}

valid_public_ipv4() {
    local address="$1" first second third fourth extra octet numeric
    local -a octets=()

    [[ "$address" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || return 1
    IFS=. read -r first second third fourth extra <<< "$address"
    [[ -z "${extra:-}" ]] || return 1
    octets=("$first" "$second" "$third" "$fourth")
    for octet in "${octets[@]}"; do
        numeric=$((10#$octet))
        (( numeric <= 255 )) || return 1
        [[ "$octet" == "$numeric" ]] || return 1
    done

    first=$((10#$first))
    second=$((10#$second))
    third=$((10#$third))
    (( first > 0 && first < 224 )) || return 1
    (( first != 10 && first != 127 )) || return 1
    (( first != 169 || second != 254 )) || return 1
    (( first != 172 || second < 16 || second > 31 )) || return 1
    (( first != 192 || second != 168 )) || return 1
    (( first != 100 || second < 64 || second > 127 )) || return 1
    (( first != 192 || second != 0 || third != 0 )) || return 1
    (( first != 192 || second != 0 || third != 2 )) || return 1
    (( first != 198 || second != 51 || third != 100 )) || return 1
    (( first != 203 || second != 0 || third != 113 )) || return 1
}

valid_ipv4_address() {
    local address="$1" first second third fourth extra octet numeric
    local -a octets=()

    [[ "$address" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || return 1
    IFS=. read -r first second third fourth extra <<< "$address"
    [[ -z "${extra:-}" ]] || return 1
    octets=("$first" "$second" "$third" "$fourth")
    for octet in "${octets[@]}"; do
        numeric=$((10#$octet))
        (( numeric <= 255 )) || return 1
        [[ "$octet" == "$numeric" ]] || return 1
    done
}

ipv4_list_contains() {
    local list=",${1//[[:space:]]/}," address="${2//[[:space:]]/}"
    [[ "$list" == *",${address},"* ]]
}

dotenv_quote() {
    local value="$1"
    [[ "$value" != *$'\n'* && "$value" != *$'\r'* ]] || return 1
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//\$/\\\$}"
    printf '"%s"' "$value"
}

curl_config_quote() {
    local value="$1"
    [[ "$value" != *$'\n'* && "$value" != *$'\r'* ]] || return 1
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    printf '"%s"' "$value"
}

validate_pmta_relay_ipv4_list() {
    local value="${1//[[:space:]]/}" address
    local -a addresses=()

    [[ -n "$value" ]] || return 1
    [[ "$value" != ,* && "$value" != *, && "$value" != *,,* ]] || return 1
    IFS=, read -r -a addresses <<< "$value"
    (( ${#addresses[@]} > 0 )) || return 1
    for address in "${addresses[@]}"; do
        valid_public_ipv4 "$address" || return 1
    done
}

detect_public_ipv4_egress() {
    local endpoint address token body
    local -a endpoints=(
        'https://api4.ipify.org'
        'https://checkip.amazonaws.com'
        'https://ipv4.icanhazip.com'
        'https://v4.ident.me'
    )
    local -a verified=()
    declare -A observations=()

    address="$(curl --noproxy '*' --fail --silent --connect-timeout 1 --max-time 2 \
        'http://169.254.169.254/metadata/v1/interfaces/public/0/ipv4/address' 2>/dev/null | tr -d '[:space:]' || true)"
    if valid_public_ipv4 "$address"; then
        printf '%s\n' "$address"
        return 0
    fi

    token="$(curl --noproxy '*' --fail --silent --connect-timeout 1 --max-time 2 -X PUT \
        -H 'Metadata-Token-Expiry-Seconds: 60' 'http://169.254.169.254/v1/token' 2>/dev/null | tr -d '[:space:]' || true)"
    if [[ -n "$token" ]]; then
        body="$(curl --noproxy '*' --fail --silent --connect-timeout 1 --max-time 2 \
            -H "Metadata-Token: ${token}" 'http://169.254.169.254/v1/network' 2>/dev/null || true)"
        address="$(LINODE_NETWORK_JSON="$body" python3 -c 'import ipaddress, json, os
try:
    addresses = json.loads(os.environ["LINODE_NETWORK_JSON"]).get("ipv4", {}).get("public", [])
except (json.JSONDecodeError, AttributeError):
    addresses = []
for value in addresses if isinstance(addresses, list) else []:
    if not isinstance(value, str):
        continue
    try:
        parsed = ipaddress.ip_interface(value)
        if parsed.version == 4 and parsed.network.prefixlen == 32 and parsed.ip.is_global:
            print(parsed.ip)
    except ValueError:
        try:
            parsed = ipaddress.ip_address(value)
            if parsed.version == 4 and parsed.is_global:
                print(parsed)
        except ValueError:
            pass' 2>/dev/null | sort -u | paste -sd, -)"
        if [[ -n "$address" ]] && validate_pmta_relay_ipv4_list "$address"; then
            printf '%s\n' "$address"
            return 0
        fi
    fi

    for endpoint in "${endpoints[@]}"; do
        address="$(curl -4 --fail --silent --connect-timeout 3 --max-time 5 "$endpoint" 2>/dev/null | tr -d '[:space:]' || true)"
        if valid_public_ipv4 "$address"; then
            observations["$address"]=$(( ${observations[$address]:-0} + 1 ))
        fi
    done

    for address in "${!observations[@]}"; do
        if (( observations[$address] >= 2 )); then
            verified+=("$address")
        fi
    done
    (( ${#verified[@]} > 0 )) || return 1

    printf '%s\n' "${verified[@]}" | sort -Vu | paste -sd, -
}

detect_proxy_ipv4_egress() {
    local host="$1" port="$2" username="$3" password="$4" endpoint address auth_file='' response_count=0
    local -a endpoints=(
        'http://api4.ipify.org'
        'http://checkip.amazonaws.com'
        'http://ipv4.icanhazip.com'
        'http://v4.ident.me'
    )
    local -a verified=()
    declare -A observations=()

    if [[ -n "$username" ]]; then
        auth_file="$(mktemp /run/alphalink-proxy-auth.XXXXXX)"
        chmod 0600 "$auth_file"
        printf 'proxy-user = %s\n' "$(curl_config_quote "${username}:${password}")" > "$auth_file"
    fi

    for endpoint in "${endpoints[@]}"; do
        if [[ -n "$auth_file" ]]; then
            address="$(curl -q --config "$auth_file" -4 --proxy "http://${host}:${port}" --proxy-basic \
                --fail --silent --connect-timeout 5 --max-time 10 "$endpoint" 2>/dev/null | tr -d '[:space:]' || true)"
        else
            address="$(curl -q -4 --proxy "http://${host}:${port}" --proxy-basic --fail --silent \
                --connect-timeout 5 --max-time 10 "$endpoint" 2>/dev/null | tr -d '[:space:]' || true)"
        fi
        if valid_public_ipv4 "$address"; then
            observations["$address"]=$(( ${observations[$address]:-0} + 1 ))
            response_count=$((response_count + 1))
        fi
    done

    [[ -z "$auth_file" ]] || rm -f -- "$auth_file"
    (( response_count >= 2 )) || return 1

    for address in "${!observations[@]}"; do
        verified+=("$address")
    done
    (( ${#verified[@]} > 0 )) || return 1

    printf '%s\n' "${verified[@]}" | sort -Vu | paste -sd, -
}

wait_for_horizon() {
    local attempt horizon_status=''

    for attempt in {1..12}; do
        if horizon_status="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
            php "$API_ROOT/artisan" horizon:status 2>&1)" \
            && grep -qi 'running' <<< "$horizon_status"; then
            return 0
        fi

        [[ "$attempt" -eq 12 ]] || sleep 2
    done

    info 'Horizon did not report a running supervisor after 24 seconds; inspect alphalink-horizon.service and Valkey.'
    return 1
}

FRONTEND_BUILD_SWAP_PATH=''
cleanup_frontend_build_swap() {
    [[ -n "$FRONTEND_BUILD_SWAP_PATH" ]] || return 0
    if swapon --noheadings --show=NAME 2>/dev/null | grep -Fxq -- "$FRONTEND_BUILD_SWAP_PATH"; then
        if ! swapoff -- "$FRONTEND_BUILD_SWAP_PATH"; then
            info 'Temporary build swap is still active; leaving its protected file in place.'
            FRONTEND_BUILD_SWAP_PATH=''
            return 0
        fi
    fi
    rm -f -- "$FRONTEND_BUILD_SWAP_PATH"
    FRONTEND_BUILD_SWAP_PATH=''
}

prepare_frontend_build_swap() {
    local free_kib swap_path
    if swapon --noheadings --show=NAME 2>/dev/null | grep -q .; then
        return 0
    fi

    free_kib="$(df -Pk /var/tmp | awk 'NR == 2 { print $4 }')"
    [[ "$free_kib" =~ ^[0-9]+$ ]] || return 0
    if (( free_kib < 2621440 )); then
        info 'No swap is active and free disk is below 2.5 GiB; Vite will use a bounded Node heap.'
        return 0
    fi

    swap_path="$(mktemp /var/tmp/alphalink-build-swap.XXXXXX)" || return 0
    FRONTEND_BUILD_SWAP_PATH="$swap_path"
    chmod 0600 "$swap_path"
    if ! fallocate -l 2G "$swap_path" 2>/dev/null; then
        if ! dd if=/dev/zero of="$swap_path" bs=1M count=2048 conv=fsync status=none; then
            rm -f -- "$swap_path"
            FRONTEND_BUILD_SWAP_PATH=''
            info 'Could not allocate temporary build swap; continuing with the bounded Node heap.'
            return 0
        fi
    fi
    if ! mkswap "$swap_path" >/dev/null 2>&1 || ! swapon "$swap_path" 2>/dev/null; then
        rm -f -- "$swap_path"
        FRONTEND_BUILD_SWAP_PATH=''
        info 'The host rejected temporary build swap; continuing with the bounded Node heap.'
        return 0
    fi

    info 'Enabled a protected temporary 2 GiB swap file for the frontend build.'
}

verify_frontend_native_binding() {
    local node_arch binding_path
    node_arch="$(node -p 'process.arch')"
    case "$node_arch" in
        x64) binding_path='node_modules/@rolldown/binding-linux-x64-gnu' ;;
        arm64) binding_path='node_modules/@rolldown/binding-linux-arm64-gnu' ;;
        *) fail "Frontend builds support Linux x64 and arm64; Node reports ${node_arch}." ;;
    esac
    [[ -d "$binding_path" ]] || fail "The Vite native binding for Node ${node_arch} is missing after npm ci. Install optional dependencies and retry."
    info "Verified Vite native binding for Node ${node_arch}."
}

build_frontend_assets() {
    local host_memory_mib node_heap_mib node_options build_status=0 fallback_status=0
    host_memory_mib="$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)"
    [[ "$host_memory_mib" =~ ^[0-9]+$ ]] || host_memory_mib=2048
    if declare -F detect_cgroup_memory_mib >/dev/null; then
        host_memory_mib="$(detect_cgroup_memory_mib "$host_memory_mib")"
    fi
    # Leave memory for Vite/Rollup workers, native allocations, and the
    # installer services sharing the host. Node's old-space limit is only one
    # part of the build's total resident memory.
    node_heap_mib=$((host_memory_mib * 60 / 100))
    (( node_heap_mib >= 512 )) || node_heap_mib=512
    (( node_heap_mib <= 2048 )) || node_heap_mib=2048

    prepare_frontend_build_swap
    node_options="${NODE_OPTIONS:-} --max-old-space-size=${node_heap_mib}"
    info "Building frontend assets with a ${node_heap_mib} MiB Node heap limit."
    if env NODE_OPTIONS="$node_options" VITE_APP_NAME=AlphaLink npm run build; then
        build_status=0
    else
        build_status=$?
        info "The standard frontend build failed (exit ${build_status}); retrying with minification disabled and one build worker to reduce peak memory."
        if env NODE_OPTIONS="$node_options" VITE_APP_NAME=AlphaLink ALPHALINK_LOW_MEMORY_BUILD=1 \
            ROLLDOWN_WORKER_THREADS=1 RAYON_NUM_THREADS=1 npm run build; then
            build_status=0
        else
            fallback_status=$?
            info "The low-memory frontend build also failed (exit ${fallback_status}); deployment is stopping before downtime."
            build_status=$fallback_status
        fi
    fi
    cleanup_frontend_build_swap
    return "$build_status"
}

GIT_ASKPASS_FILE=''
GIT_TOKEN_FILE=''
DEPLOY_STAGING_DIR=''
INSTALL_STAGING_DIR=''
SOURCE_STAGING_DIR=''
ASSET_STAGING_DIR=''
REVIEWED_ASSET_SOURCE_STAGING_DIR=''
cleanup_temporary_secrets() {
    [[ -z "$GIT_ASKPASS_FILE" ]] || rm -f -- "$GIT_ASKPASS_FILE"
    [[ -z "$GIT_TOKEN_FILE" ]] || rm -f -- "$GIT_TOKEN_FILE"
    GIT_ASKPASS_FILE=''
    GIT_TOKEN_FILE=''
}
cleanup_deploy_staging() {
    cleanup_temporary_secrets
    cleanup_frontend_build_swap
    if [[ "$DEPLOY_STAGING_DIR" == "$RELEASES_ROOT"/.deploy-stage-* && -d "$DEPLOY_STAGING_DIR" ]]; then
        rm -rf -- "$DEPLOY_STAGING_DIR"
    fi
    if [[ "$INSTALL_STAGING_DIR" == "$RELEASES_ROOT"/.install-stage-* && -d "$INSTALL_STAGING_DIR" ]]; then
        rm -rf -- "$INSTALL_STAGING_DIR"
    fi
    if [[ "$SOURCE_STAGING_DIR" == "$APP_ROOT"/.source-stage-* && -d "$SOURCE_STAGING_DIR" ]]; then
        rm -rf -- "$SOURCE_STAGING_DIR"
    fi
    if [[ "$ASSET_STAGING_DIR" == "$SHARED_ROOT"/.install-assets-stage-* && -d "$ASSET_STAGING_DIR" ]]; then
        rm -rf -- "$ASSET_STAGING_DIR"
    fi
    if [[ "$REVIEWED_ASSET_SOURCE_STAGING_DIR" == "$SHARED_ROOT"/.reviewed-assets-source-* \
        && -d "$REVIEWED_ASSET_SOURCE_STAGING_DIR" ]]; then
        rm -rf -- "$REVIEWED_ASSET_SOURCE_STAGING_DIR"
    fi
}
trap cleanup_deploy_staging EXIT

clone_repository() {
    local repository="$1"
    local branch="$2"
    local destination="$3"
    local token="$4"
    if [[ -n "$token" ]]; then
        GIT_TOKEN_FILE="$(mktemp /run/alphalink-git-token.XXXXXX)"
        GIT_ASKPASS_FILE="$(mktemp /run/alphalink-git-askpass.XXXXXX)"
        chmod 0600 "$GIT_TOKEN_FILE" "$GIT_ASKPASS_FILE"
        printf '%s' "$token" > "$GIT_TOKEN_FILE"
        cat > "$GIT_ASKPASS_FILE" <<'ASKPASS'
#!/usr/bin/env bash
case "${1:-}" in
    *Username*) printf '%s\n' 'x-access-token' ;;
    *) cat -- "${ALPHALINK_INSTALLER_GIT_TOKEN_FILE:?}" ;;
esac
ASKPASS
        chmod 0700 "$GIT_ASKPASS_FILE"
        if ! ALPHALINK_INSTALLER_GIT_TOKEN_FILE="$GIT_TOKEN_FILE" GIT_ASKPASS="$GIT_ASKPASS_FILE" GIT_TERMINAL_PROMPT=0 \
            git -c credential.helper= clone --branch "$branch" --single-branch "$repository" "$destination"; then
            cleanup_temporary_secrets
            fail 'GitHub clone failed; verify the repository, branch, and read-only token.'
        fi
        cleanup_temporary_secrets
    elif ! GIT_TERMINAL_PROMPT=0 git -c credential.helper= clone --branch "$branch" --single-branch "$repository" "$destination"; then
        fail 'GitHub clone failed; verify the repository and branch, or provide a read-only token for a private repository.'
    fi
}

fetch_repository_branch() {
    local repository_root="$1"
    local branch="$2"
    local token="$3"

    if [[ -n "$token" ]]; then
        GIT_TOKEN_FILE="$(mktemp /run/alphalink-git-token.XXXXXX)"
        GIT_ASKPASS_FILE="$(mktemp /run/alphalink-git-askpass.XXXXXX)"
        chmod 0600 "$GIT_TOKEN_FILE" "$GIT_ASKPASS_FILE"
        printf '%s' "$token" > "$GIT_TOKEN_FILE"
        cat > "$GIT_ASKPASS_FILE" <<'ASKPASS'
#!/usr/bin/env bash
case "${1:-}" in
    *Username*) printf '%s\n' 'x-access-token' ;;
    *) cat -- "${ALPHALINK_INSTALLER_GIT_TOKEN_FILE:?}" ;;
esac
ASKPASS
        chmod 0700 "$GIT_ASKPASS_FILE"
        if ! ALPHALINK_INSTALLER_GIT_TOKEN_FILE="$GIT_TOKEN_FILE" GIT_ASKPASS="$GIT_ASKPASS_FILE" GIT_TERMINAL_PROMPT=0 \
            git -C "$repository_root" -c credential.helper= fetch --depth=1 origin "$branch"; then
            cleanup_temporary_secrets
            fail 'GitHub fetch failed; verify the repository, branch, and read-only token.'
        fi
        cleanup_temporary_secrets
    elif ! GIT_TERMINAL_PROMPT=0 git -C "$repository_root" -c credential.helper= fetch --depth=1 origin "$branch"; then
        fail 'GitHub fetch failed; verify the repository and branch, or provide a read-only token for a private repository.'
    fi
}

atomic_switch_release() {
    local release_path="$1"
    local temporary_link="${APP_ROOT}/.current-release-$$"

    ln -s "$release_path" "$temporary_link"
    mv -Tf "$temporary_link" "$CURRENT_ROOT"
}

normalize_release_permissions() {
    local release_path="$1"
    local api_path="${release_path}/apps/api"
    local directory

    # A release can have readable files yet still be unreachable when an older
    # manual installation left its parent directory root-only. Normalize both
    #managed ancestors before www-data loads Composer's autoloader.
    for directory in "$APP_ROOT" "$RELEASES_ROOT"; do
        [[ -d "$directory" && ! -L "$directory" ]] || fail "The managed release parent is missing or unsafe: ${directory}."
        chown root:www-data "$directory"
        chmod 0750 "$directory"
    done

    # Composer and npm run as root under the installer's private umask (077).
    # Normalize generated files after building so PHP-FPM can read the
    # autoloader and dependencies while Laravel's runtime cache stays writable.
    chown -R root:www-data "$release_path"
    find "$release_path" -type d -exec chmod 0750 {} +
    find "$release_path" -type f -exec chmod 0640 {} +
    chmod 0750 "$release_path" "$api_path"
    chown -R www-data:www-data "$api_path/bootstrap/cache"
    find "$api_path/bootstrap/cache" -type d -exec chmod 2770 {} +
    find "$api_path/bootstrap/cache" -type f -exec chmod 0660 {} +
}

normalize_release_bootstrap_cache_permissions() {
    local cache_root="$1"

    [[ -d "$cache_root" && ! -L "$cache_root" ]] \
        || fail "The inactive release bootstrap cache is missing or unsafe: ${cache_root}."
    chown -R www-data:www-data "$cache_root"
    find "$cache_root" -type d -exec chmod 2770 {} +
    find "$cache_root" -type f -exec chmod 0660 {} +
}

validate_install_assets_source() {
    local source="$1"
    local invalid_entry asset
    local -a required_assets=(
        pmta/4.0/package.rpm pmta/4.0/httpd-patch pmta/4.0/license.lic pmta/4.0/domains.conf
        pmta/4.5/package.rpm pmta/4.5/pmtad-patch pmta/4.5/license.lic pmta/4.5/domains.conf
        pmta/5.0/package.rpm pmta/5.0/pmtad-patch pmta/5.0/license.lic pmta/5.0/domains.conf
        pmta/shared/source.conf pmta/shared/base.conf
    )
    local -a missing_assets=()

    [[ "$source" == /* && -d "$source" && ! -L "$source" ]] \
        || fail 'Installation assets must come from an existing absolute directory on this server.'
    source="$(realpath -e -- "$source")"
    [[ "$source" != "$INSTALL_ASSETS_ROOT" \
        && "$INSTALL_ASSETS_ROOT" != "$source/"* \
        && "$source" != "$INSTALL_ASSETS_ROOT/"* ]] \
        || fail 'The asset source and private destination must be separate directories.'
    invalid_entry="$(find "$source" -mindepth 1 \( -type l -o \( ! -type d -a ! -type f \) \) -print -quit)"
    [[ -z "$invalid_entry" ]] || fail 'Installation assets cannot contain symlinks or special files.'
    for asset in "${required_assets[@]}"; do
        [[ -s "$source/$asset" ]] || missing_assets+=("$asset")
    done
    (( ${#missing_assets[@]} == 0 )) \
        || fail "The private PMTA bundle is incomplete; missing or empty asset(s): ${missing_assets[*]}"

    printf '%s\n' "$source"
}

normalize_private_install_assets() {
    local root="$1"

    chown -R www-data:www-data "$root"
    find "$root" -type d -exec chmod 0700 {} +
    find "$root" -type f -exec chmod 0600 {} +
}

normalize_shared_storage_permissions() {
    local extra_root="${1:-}"
    local pmta_feedback_staging_root="${SHARED_ROOT}/storage/app/private/pmta-feedback-staging"
    local -a roots=("$SHARED_ROOT/storage")

    if [[ -n "$extra_root" ]]; then
        roots+=("$extra_root")
    fi

    # The installation bundle and active PMTA feedback staging files are
    # private runtime input. Prune both trees from recursive ownership/mode
    # changes: feedback files can be removed by a live worker during deploy.
    find "${roots[@]}" \( -path "$INSTALL_ASSETS_ROOT" -o -path "$pmta_feedback_staging_root" \) -prune -o -exec chown -h www-data:www-data {} +
    find "${roots[@]}" \( -path "$INSTALL_ASSETS_ROOT" -o -path "$pmta_feedback_staging_root" \) -prune -o -type d -exec chmod 2770 {} +
    find "${roots[@]}" \( -path "$INSTALL_ASSETS_ROOT" -o -path "$pmta_feedback_staging_root" \) -prune -o -type f -exec chmod 0660 {} +

    # The feedback worker itself requires an owner-only staging directory and
    # creates its files as 0600. Normalize the stable directory only; never
    # walk files that the active application may be cleaning up.
    if [[ -e "$pmta_feedback_staging_root" || -L "$pmta_feedback_staging_root" ]]; then
        [[ -d "$pmta_feedback_staging_root" && ! -L "$pmta_feedback_staging_root" ]] \
            || fail 'The PMTA feedback staging path is unsafe; preserving it.'
        chown www-data:www-data "$pmta_feedback_staging_root"
        chmod 0700 "$pmta_feedback_staging_root"
    fi
}

stage_private_install_assets() {
    local source="$1"
    local existing_entry invalid_entry

    source="$(validate_install_assets_source "$source")"
    if [[ -e "$INSTALL_ASSETS_ROOT" || -L "$INSTALL_ASSETS_ROOT" ]]; then
        [[ -d "$INSTALL_ASSETS_ROOT" && ! -L "$INSTALL_ASSETS_ROOT" ]] \
            || fail 'The private asset destination exists but is unsafe; preserving it.'
        existing_entry="$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 -print -quit)"
        [[ -z "$existing_entry" ]] || fail 'The private asset destination already contains files; refusing to replace them.'
        rmdir -- "$INSTALL_ASSETS_ROOT"
    fi

    ASSET_STAGING_DIR="${SHARED_ROOT}/.install-assets-stage-$$"
    [[ ! -e "$ASSET_STAGING_DIR" && ! -L "$ASSET_STAGING_DIR" ]] \
        || fail 'A private asset staging directory already exists; preserving it.'
    install -d -o www-data -g www-data -m 0700 "$ASSET_STAGING_DIR"
    cp -a -- "$source/." "$ASSET_STAGING_DIR/"
    invalid_entry="$(find "$ASSET_STAGING_DIR" -mindepth 1 \( -type l -o \( ! -type d -a ! -type f \) \) -print -quit)"
    [[ -z "$invalid_entry" ]] || fail 'The staged asset source changed during copying; refusing symlinks or special files.'
    normalize_private_install_assets "$ASSET_STAGING_DIR"
    mv -- "$ASSET_STAGING_DIR" "$INSTALL_ASSETS_ROOT"
    ASSET_STAGING_DIR=''
}

stage_repository_install_assets_from_revision() {
    local repository_root="$1" revision="$2"

    reconcile_repository_install_assets "$repository_root" "$revision"
    write_install_assets_environment
}

verify_active_reviewed_install_assets() {
    local manifest_file="$API_ROOT/app/Services/Infrastructure/AlphaLinkReviewedAssetDigestVerifier.php"
    local relative_path expected_size expected_digest asset_file actual_digest manifest_rows

    [[ -f "$manifest_file" && -d "$INSTALL_ASSETS_ROOT" ]] \
        || fail 'The active reviewed PMTA manifest or private asset directory is missing.'
    manifest_rows="$(reviewed_asset_manifest_rows "$manifest_file")" \
        || fail 'Could not read the active reviewed PMTA digest manifest.'
    [[ -n "$manifest_rows" ]] || fail 'The active reviewed PMTA digest manifest is empty.'
    while IFS=$'\t' read -r relative_path expected_size expected_digest; do
        [[ "$relative_path" =~ ^(pmta|optional)/[A-Za-z0-9._/-]+$ && "$relative_path" != *..* \
            && "$expected_size" =~ ^[0-9]+$ && "$expected_digest" =~ ^[a-f0-9]{64}$ ]] \
            || fail 'The active reviewed PMTA digest manifest contains an invalid entry.'
        asset_file="$INSTALL_ASSETS_ROOT/$relative_path"
        if [[ ! -f "$asset_file" && "$relative_path" == 'optional/dkim/keys.json' ]]; then
            continue
        fi
        [[ -f "$asset_file" && ! -L "$asset_file" ]] \
            || fail "The active reviewed PMTA asset is missing or unsafe: ${relative_path}."
        [[ "$(stat -c '%s' -- "$asset_file")" == "$expected_size" ]] \
            || fail "The active reviewed PMTA asset size differs: ${relative_path}."
        actual_digest="$(sha256sum -- "$asset_file")"; actual_digest="${actual_digest%% *}"
        [[ "$actual_digest" == "$expected_digest" ]] \
            || fail "The active reviewed PMTA asset digest differs: ${relative_path}."
    done <<< "$manifest_rows"
    info 'Verified every active private PMTA asset against the active release manifest.'
}

reviewed_asset_manifest_rows() {
    local manifest_file="$1"
    php -r '
        require $argv[1];
        foreach (\App\Services\Infrastructure\AlphaLinkReviewedAssetDigestVerifier::REVIEWED_DIGESTS as $path => $pin) {
            echo $path, "\t", $pin["size"], "\t", $pin["sha256"], "\n";
        }
    ' "$manifest_file"
}

reconcile_repository_install_assets() {
    local repository_root="$1" revision="$2" manifest_blob manifest_rows previous_rows=''
    local relative_path expected_size expected_digest mode source_file destination_file destination_dir
    local actual_size actual_digest previous_pin temporary_file

    [[ ! -L "$INSTALL_ASSETS_ROOT" ]] || fail 'The private asset destination is a symlink; preserving it.'
    install -d -o www-data -g www-data -m 0700 "$INSTALL_ASSETS_ROOT"
    [[ -d "$INSTALL_ASSETS_ROOT" ]] || fail 'The private asset destination is unavailable.'
    [[ "$(stat -c '%a' "$INSTALL_ASSETS_ROOT")" == 700 ]] \
        || fail 'The private asset destination is not owner-only.'
    [[ -z "$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 \( -type l -o \( ! -type d -a ! -type f \) \) -print -quit)" ]] \
        || fail 'The private asset destination contains symlinks or special files; preserving it.'

    REVIEWED_ASSET_SOURCE_STAGING_DIR="$(mktemp -d "${SHARED_ROOT}/.reviewed-assets-source-XXXXXX")" \
        || fail 'Could not create a protected reviewed-asset source directory.'
    chmod 0700 "$REVIEWED_ASSET_SOURCE_STAGING_DIR"
    manifest_blob="$REVIEWED_ASSET_SOURCE_STAGING_DIR/ReviewedAssetDigestVerifier.php"
    git -C "$repository_root" cat-file blob "$revision:apps/api/app/Services/Infrastructure/AlphaLinkReviewedAssetDigestVerifier.php" > "$manifest_blob" \
        || fail 'The fetched revision has no reviewed PMTA digest manifest.'
    manifest_rows="$REVIEWED_ASSET_SOURCE_STAGING_DIR/manifest.tsv"
    reviewed_asset_manifest_rows "$manifest_blob" > "$manifest_rows" \
        || fail 'Could not read the fetched reviewed PMTA digest manifest.'
    [[ -s "$manifest_rows" ]] || fail 'The fetched reviewed PMTA digest manifest is empty.'

    if [[ -f "$API_ROOT/app/Services/Infrastructure/AlphaLinkReviewedAssetDigestVerifier.php" ]]; then
        previous_rows="$REVIEWED_ASSET_SOURCE_STAGING_DIR/previous.tsv"
        reviewed_asset_manifest_rows "$API_ROOT/app/Services/Infrastructure/AlphaLinkReviewedAssetDigestVerifier.php" > "$previous_rows" \
            || fail 'Could not read the active reviewed PMTA digest manifest.'
    fi

    while IFS=$'\t' read -r relative_path expected_size expected_digest; do
        [[ "$relative_path" =~ ^(pmta|optional)/[A-Za-z0-9._/-]+$ && "$relative_path" != *..* \
            && "$expected_size" =~ ^[0-9]+$ && "$expected_digest" =~ ^[a-f0-9]{64}$ ]] \
            || fail 'The fetched reviewed PMTA digest manifest contains an invalid entry.'
        mode="$(git -C "$repository_root" ls-tree "$revision" -- "install-assets/$relative_path" | awk 'NR == 1 { print $1 }')"
        if [[ "$mode" != 100644 && "$mode" != 100755 ]]; then
            [[ "$relative_path" == 'optional/dkim/keys.json' ]] \
                || fail "The fetched release is missing a reviewed PMTA asset: ${relative_path}."
            continue
        fi

        source_file="$REVIEWED_ASSET_SOURCE_STAGING_DIR/assets/$relative_path"
        install -d -m 0700 "${source_file%/*}"
        git -C "$repository_root" cat-file blob "$revision:install-assets/$relative_path" > "$source_file" \
            || fail "Could not read reviewed asset from the fetched revision: ${relative_path}."
        actual_size="$(stat -c '%s' -- "$source_file")"
        actual_digest="$(sha256sum -- "$source_file")"; actual_digest="${actual_digest%% *}"
        [[ "$actual_size" == "$expected_size" && "$actual_digest" == "$expected_digest" ]] \
            || fail "The fetched asset does not match its reviewed digest: ${relative_path}."

        destination_file="$INSTALL_ASSETS_ROOT/$relative_path"
        destination_dir="${destination_file%/*}"
        [[ ! -L "$INSTALL_ASSETS_ROOT/${relative_path%%/*}" && ! -L "$destination_dir" && ! -L "$destination_file" ]] \
            || fail "The private asset path contains a symlink: ${relative_path}."
        if [[ -f "$destination_file" ]]; then
            actual_size="$(stat -c '%s' -- "$destination_file")"
            actual_digest="$(sha256sum -- "$destination_file")"; actual_digest="${actual_digest%% *}"
            if [[ "$actual_size" == "$expected_size" && "$actual_digest" == "$expected_digest" ]]; then
                continue
            fi
            previous_pin=''
            if [[ -n "$previous_rows" ]]; then
                previous_pin="$(awk -F '\t' -v path="$relative_path" '$1 == path { print $2 " " $3; exit }' "$previous_rows")"
            fi
            # These previously reviewed tracking releases predate automatic
            # reconciliation and may still be staged on servers that skipped a release.
            if [[ "$relative_path" == 'optional/tracking/TrackerRequestHandler.php' ]]; then
                case "$actual_size $actual_digest" in
                    '11669 c4a586dcea351051775e733bc092de5a715c48f4cd0d12db93119bbc696c65bb'|\
                    '12605 57ba8813cc7617fdfde72bbc0a30782fa809e93c097fa2a859915a6635ac6dce'|\
                    '96570 ac62ba251012a4889d0009b7f1e9e4fcc10dc0562ba12bf9e7d848134652123e')
                        previous_pin="$actual_size $actual_digest" ;;
                esac
            fi
            [[ "$actual_size $actual_digest" == "$previous_pin" ]] \
                || fail "Private PMTA asset differs from all reviewed versions; inspect ${relative_path} before deployment."
        elif [[ -e "$destination_file" ]]; then
            fail "The private PMTA asset is not a regular file: ${relative_path}."
        fi

    done < "$manifest_rows"

    while IFS=$'\t' read -r relative_path expected_size expected_digest; do
        source_file="$REVIEWED_ASSET_SOURCE_STAGING_DIR/assets/$relative_path"
        [[ -f "$source_file" ]] || continue
        destination_file="$INSTALL_ASSETS_ROOT/$relative_path"
        destination_dir="${destination_file%/*}"
        if [[ -f "$destination_file" ]]; then
            actual_size="$(stat -c '%s' -- "$destination_file")"
            actual_digest="$(sha256sum -- "$destination_file")"; actual_digest="${actual_digest%% *}"
            [[ "$actual_size" != "$expected_size" || "$actual_digest" != "$expected_digest" ]] || continue
        fi
        install -d -o www-data -g www-data -m 0700 "$destination_dir"
        temporary_file="$(mktemp "$destination_dir/.${relative_path##*/}.stage.XXXXXX")" \
            || fail "Could not stage reviewed PMTA asset: ${relative_path}."
        install -o www-data -g www-data -m 0600 -- "$source_file" "$temporary_file" \
            || fail "Could not copy reviewed PMTA asset: ${relative_path}."
        mv -f -- "$temporary_file" "$destination_file"
        info "Reconciled reviewed private PMTA asset: ${relative_path}."
    done < "$manifest_rows"

    rm -rf -- "$REVIEWED_ASSET_SOURCE_STAGING_DIR"
    REVIEWED_ASSET_SOURCE_STAGING_DIR=''
    normalize_private_install_assets "$INSTALL_ASSETS_ROOT"
    info 'Verified the private PMTA asset bundle against the fetched release.'
}

write_install_assets_environment() {
    local env_file="$ENV_ROOT/.env"
    local temporary_file="${ENV_ROOT}/.env.install-assets-$$"

    [[ -f "$env_file" && ! -L "$env_file" ]] || fail 'The protected AlphaLink environment file is missing or unsafe.'
    if ! awk -v root="$INSTALL_ASSETS_ROOT" '
        BEGIN { written = 0 }
        /^ALPHALINK_INSTALL_ASSETS_DIRECTORY=/ {
            if (!written) print "ALPHALINK_INSTALL_ASSETS_DIRECTORY=" root
            written = 1
            next
        }
        { print }
        END { if (!written) print "ALPHALINK_INSTALL_ASSETS_DIRECTORY=" root }
    ' "$env_file" > "$temporary_file"; then
        rm -f -- "$temporary_file"
        fail 'Could not update the protected AlphaLink asset-directory setting.'
    fi
    chown root:www-data "$temporary_file"
    chmod 0640 "$temporary_file"
    mv -f -- "$temporary_file" "$env_file"
}

enable_install_execution_gates() {
    local env_file="$ENV_ROOT/.env"
    local temporary_file="${ENV_ROOT}/.env.install-execution-$$"

    [[ -f "$env_file" && ! -L "$env_file" ]] || fail 'The protected AlphaLink environment file is missing or unsafe.'
    [[ ! -e "$temporary_file" && ! -L "$temporary_file" ]] \
        || fail 'A temporary install-execution environment file already exists.'
    if ! awk '
        BEGIN { single_written = 0; bulk_written = 0; reinstall_written = 0 }
        /^ALPHALINK_SINGLE_INSTALL_EXECUTION_ENABLED=/ {
            if (!single_written) print "ALPHALINK_SINGLE_INSTALL_EXECUTION_ENABLED=true"
            single_written = 1
            next
        }
        /^ALPHALINK_INSTALL_EXECUTION_ENABLED=/ {
            if (!bulk_written) print "ALPHALINK_INSTALL_EXECUTION_ENABLED=true"
            bulk_written = 1
            next
        }
        /^ALPHALINK_REINSTALL_EXECUTION_ENABLED=/ {
            if (!reinstall_written) print "ALPHALINK_REINSTALL_EXECUTION_ENABLED=true"
            reinstall_written = 1
            next
        }
        /^GOOGLE_CS_DIRECT_SEND_ENABLED=/ {
            if (!cs_direct_written) print "GOOGLE_CS_DIRECT_SEND_ENABLED=true"
            cs_direct_written = 1
            next
        }
        { print }
        END {
            if (!single_written) print "ALPHALINK_SINGLE_INSTALL_EXECUTION_ENABLED=true"
            if (!bulk_written) print "ALPHALINK_INSTALL_EXECUTION_ENABLED=true"
            if (!reinstall_written) print "ALPHALINK_REINSTALL_EXECUTION_ENABLED=true"
            if (!cs_direct_written) print "GOOGLE_CS_DIRECT_SEND_ENABLED=true"
        }
    ' "$env_file" > "$temporary_file"; then
        rm -f -- "$temporary_file"
        fail 'Could not enable protected AlphaLink installation execution settings.'
    fi
    chown root:www-data "$temporary_file"
    chmod 0640 "$temporary_file"
    mv -f -- "$temporary_file" "$env_file"
    info 'Enabled single-server, bulk installation, and server reinstall execution in the protected environment.'
}

verify_install_execution_gates() {
    local single_install_config bulk_install_config reinstall_config

    single_install_config="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
        php "$API_ROOT/artisan" config:show infrastructure.single_install_execution_enabled)"
    bulk_install_config="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
        php "$API_ROOT/artisan" config:show infrastructure.bulk_install_execution_enabled)"
    reinstall_config="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
        php "$API_ROOT/artisan" config:show infrastructure.reinstall_execution_enabled)"
    [[ "$single_install_config" =~ (^|[^[:alpha:]])true([^[:alpha:]]|$) ]] \
        || fail 'Laravel did not load single-server installation execution as enabled.'
    [[ "$bulk_install_config" =~ (^|[^[:alpha:]])true([^[:alpha:]]|$) ]] \
        || fail 'Laravel did not load bulk installation execution as enabled.'
    [[ "$reinstall_config" =~ (^|[^[:alpha:]])true([^[:alpha:]]|$) ]] \
        || fail 'Laravel did not load server reinstall execution as enabled.'
}

ensure_install_assets_environment() {
    local configured
    local invalid_entry existing_entry

    [[ -f "$ENV_ROOT/.env" ]] || fail 'The protected AlphaLink environment file is missing.'
    configured="$(sed -n 's/^ALPHALINK_INSTALL_ASSETS_DIRECTORY=//p' "$ENV_ROOT/.env" | tail -n 1)"
    configured="${configured#\"}"
    configured="${configured%\"}"
    if [[ "$configured" != "$INSTALL_ASSETS_ROOT" ]]; then
        write_install_assets_environment
        info 'Configured the canonical private AlphaLink installation asset directory.'
    fi
    if [[ -e "$INSTALL_ASSETS_ROOT" || -L "$INSTALL_ASSETS_ROOT" ]]; then
        [[ -d "$INSTALL_ASSETS_ROOT" && ! -L "$INSTALL_ASSETS_ROOT" ]] \
            || fail 'The private asset destination exists but is unsafe; preserving it.'
        invalid_entry="$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 \( -type l -o \( ! -type d -a ! -type f \) \) -print -quit)"
        [[ -z "$invalid_entry" ]] || fail 'The private asset destination contains symlinks or special files; preserving it.'
        existing_entry="$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 -print -quit)"
        if [[ -n "$existing_entry" ]]; then
            normalize_private_install_assets "$INSTALL_ASSETS_ROOT"
        else
            rmdir -- "$INSTALL_ASSETS_ROOT"
            install -d -o www-data -g www-data -m 0700 "$INSTALL_ASSETS_ROOT"
        fi
    else
        install -d -o www-data -g www-data -m 0700 "$INSTALL_ASSETS_ROOT"
    fi
}

configure_install_assets() {
    local source="${2:-}"
    local existing_entry invalid_entry

    [[ "${EUID}" -eq 0 ]] || fail 'Run asset setup as root with sudo.'
    [[ -L "$CURRENT_ROOT" && -d "$API_ROOT" && -f "$ENV_ROOT/.env" ]] \
        || fail 'A completed release-based AlphaLink installation was not found.'
    install -d -o www-data -g www-data -m 0700 "$SHARED_ROOT/storage/app/private"

    if [[ -n "$source" ]]; then
        stage_private_install_assets "$source"
    else
        [[ -d "$INSTALL_ASSETS_ROOT" && ! -L "$INSTALL_ASSETS_ROOT" ]] \
            || fail "Stage the canonical asset directory first, or pass its path: --configure-install-assets /absolute/path/to/install-assets."
        existing_entry="$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 -print -quit)"
        [[ -n "$existing_entry" ]] || fail 'The private asset directory is empty; stage the reviewed AlphaLink installation bundle first.'
        [[ -s "$INSTALL_ASSETS_ROOT/pmta/shared/source.conf" && -s "$INSTALL_ASSETS_ROOT/pmta/shared/base.conf" ]] \
            || fail 'The private asset directory is missing the shared PMTA templates required by the application.'
        invalid_entry="$(find "$INSTALL_ASSETS_ROOT" -mindepth 1 \( -type l -o \( ! -type d -a ! -type f \) \) -print -quit)"
        [[ -z "$invalid_entry" ]] || fail 'Installation assets cannot contain symlinks or special files.'
        normalize_private_install_assets "$INSTALL_ASSETS_ROOT"
    fi

    reconcile_repository_install_assets "$SOURCE_ROOT" "$(basename "$(readlink -f "$CURRENT_ROOT")")"
    write_install_assets_environment
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" config:cache --no-interaction
    normalize_release_bootstrap_cache_permissions "$API_ROOT/bootstrap/cache"
    systemctl reload php8.5-fpm
    info "Private AlphaLink installation assets are staged at ${INSTALL_ASSETS_ROOT}. The application will still verify every selected file, reviewed digest, template, and target compatibility before an install can run."
}

deployment_plan() {
    cat <<'EOF'
Deployment plan (no changes are made):
  1. Fetch the chosen GitHub branch into a new immutable release directory.
  2. Build locked PHP and frontend dependencies before application downtime.
  3. Put the app into maintenance mode and stop Horizon, suppression, and scheduler work.
  4. Create and verify a PostgreSQL backup before changing the active release or schema.
  5. Atomically switch the current-release symlink, run migrations, and warm Laravel caches.
  6. Restart PHP-FPM, check the app's HTTPS health, resume queues and the supervised scheduler,
     then verify Horizon and scheduler services.
  7. On a failed migration or health check, restore the database backup and prior release.

The GitHub token is entered interactively for each private-repository deploy and
is kept only in root-readable temporary files while Git runs. Shared Laravel
storage remains outside releases so uploads survive code updates.
Fresh installs and successful deployments enable the single-server, bulk
installation, and server reinstall routes, then verify all three switches
from Laravel's refreshed config cache. CONFIG IPS remains separately disabled
unless its network-change setting is explicitly enabled.
EOF
}

configure_scheduler_service_unit() {
    systemctl disable --now alphalink-schedule.timer >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/alphalink-schedule.timer
    cat > /etc/systemd/system/alphalink-schedule.service <<UNIT
[Unit]
Description=Run AlphaLink's supervised Laravel scheduler
After=network.target postgresql.service valkey-server.service
Wants=postgresql.service valkey-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${API_ROOT}
Environment=ALPHALINK_ENV_DIR=${ENV_ROOT}
ExecStart=/usr/bin/php artisan schedule:work --whisper
Restart=always
RestartSec=5
KillSignal=SIGTERM
KillMode=mixed
TimeoutStopSec=300

[Install]
WantedBy=multi-user.target
UNIT
    systemctl daemon-reload
    systemctl enable alphalink-schedule.service
}

deploy_release() {
    local requested_branch="${2:-}"
    local branch repository token='' temporary_release release_path release_sha
    local previous_release backup_file backup_staging_file backup_free_kib database_bytes required_backup_kib
    local release_archive_bytes release_archive_entries release_free_kib release_free_inodes
    local required_release_kib required_release_mib required_release_inodes release_free_mib
    local backup_free_mib database_mib required_backup_mib switched=0 migrations_started=0 backup_verified=0
    local rollback_ok=1 service horizon_status
    local rollback_domain app_domain old_release previous_backup current_release quarantine_path
    local target_cpu_count target_memory_mib postgres_max_connections total_queue_workers
    local PHP_FPM_MAX_CHILDREN
    local HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES CAMPAIGN_SEND_MAX_PROCESSES
    local CAMPAIGN_TRACKING_MAX_PROCESSES SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES
    local DROP_SUPPRESSION_MAX_PROCESSES
    local reuse_built_release=0
    local -a old_releases=() old_deploy_backups=()

    [[ "${EUID}" -eq 0 ]] || fail 'Run deployment as root, for example: sudo bash /var/www/alphalink/current/install-ubuntu-26.sh --deploy.'
    [[ -L "$CURRENT_ROOT" && -d "$API_ROOT" && -d "$SOURCE_ROOT/.git" ]] || fail 'No release-based AlphaLink installation was found at /var/www/alphalink/current.'
    [[ -f "$ENV_ROOT/.env" && -r "$ENV_ROOT/.env" ]] || fail 'The protected AlphaLink environment file is missing.'
    grep -Eq '^DB_CONNECTION="?pgsql"?$' "$ENV_ROOT/.env" || fail 'Refusing deploy: the installed application is not configured for PostgreSQL.'
    grep -Eq '^DB_DATABASE="?alphalink"?$' "$ENV_ROOT/.env" || fail 'Refusing deploy: the installed PostgreSQL database name does not match this installer.'
    grep -Eq '^DB_USERNAME="?alphalink"?$' "$ENV_ROOT/.env" || fail 'Refusing deploy: the installed PostgreSQL role does not match this installer.'
    [[ -f "$API_ROOT/artisan" && -f "$API_ROOT/composer.lock" && -f "$API_ROOT/package-lock.json" ]] || fail 'The active release is incomplete.'
    [[ -d "$SHARED_ROOT/storage" ]] || fail 'The shared persistent storage directory is missing; refusing to risk uploaded files.'
    [[ -d "$BACKUP_ROOT" ]] || fail 'The protected PostgreSQL backup directory is missing.'
    [[ -x /usr/lib/postgresql/18/bin/pg_dump && -x /usr/lib/postgresql/18/bin/pg_restore ]] || fail 'PostgreSQL 18 backup utilities are unavailable.'
    [[ ! -f "$SHARED_ROOT/storage/framework/maintenance.php" ]] || fail 'The app is already in maintenance mode; resolve that state before deploying.'
    [[ -t 0 ]] || fail 'Run deployment from an interactive terminal to enter private repository credentials safely.'

    branch="$requested_branch"
    if [[ -z "$branch" ]]; then
        branch="${GITHUB_BRANCH:-$(git -C "$SOURCE_ROOT" branch --show-current)}"
    fi
    [[ "$branch" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ && "$branch" != *..* && "$branch" != */ ]] || fail 'The requested branch name is invalid.'
    git -C "$CURRENT_ROOT" check-ref-format --branch "$branch" >/dev/null || fail 'The requested branch name is invalid.'
    if [[ -f "$ENV_ROOT/deploy-branch" ]]; then
        [[ ! -L "$ENV_ROOT/deploy-branch" && "$(stat -c '%U:%G %a' "$ENV_ROOT/deploy-branch")" == 'root:root 600' ]] \
            || fail 'The protected deployment branch pin is unsafe.'
        [[ "$branch" == "$(cat "$ENV_ROOT/deploy-branch")" ]] \
            || fail "Deployment branch ${branch} differs from the protected production branch pin."
    fi

    repository="$(git -C "$SOURCE_ROOT" remote get-url origin)"
    [[ "$repository" =~ ^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(\.git)?$ ]] || fail 'The origin must be a GitHub HTTPS URL without embedded credentials.'
    if [[ -n "$(git -C "$SOURCE_ROOT" status --porcelain --untracked-files=normal)" ]]; then
        fail 'The protected Git source checkout has unexpected changes; deployment stopped without touching the active release.'
    fi
    ensure_install_assets_environment
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" migrate:status --no-interaction >/dev/null

    target_cpu_count="$(detect_cgroup_cpu_count "$(nproc)")"
    target_memory_mib="$(awk '$1 == "MemTotal:" { print int($2 / 1024); exit }' /proc/meminfo)"
    [[ "$target_memory_mib" =~ ^[0-9]+$ ]] || fail 'Cannot determine target host memory; deployment stopped before staging.'
    target_memory_mib="$(detect_cgroup_memory_mib "$target_memory_mib")"
    postgres_max_connections="$(runuser -u postgres -- /usr/lib/postgresql/18/bin/psql -X -qAt --dbname=postgres \
        --command='SHOW max_connections' | tr -d '[:space:]')"
    read -r total_queue_workers HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES \
        CAMPAIGN_SEND_MAX_PROCESSES CAMPAIGN_TRACKING_MAX_PROCESSES \
        SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES DROP_SUPPRESSION_MAX_PROCESSES \
        < <(size_horizon_workers "$target_cpu_count" "$target_memory_mib" "$postgres_max_connections")
    PHP_FPM_MAX_CHILDREN="$(size_php_fpm_workers "$target_cpu_count" "$target_memory_mib" "$postgres_max_connections")"
    info "Deployment worker sizing: ${target_cpu_count} effective CPU(s), ${target_memory_mib} MiB RAM, PostgreSQL max_connections=${postgres_max_connections}; ${total_queue_workers} queue workers across seven pools and ${PHP_FPM_MAX_CHILDREN} PHP-FPM request workers."

    read -r -s -p 'GitHub read-only token (leave blank for a public repository): ' token
    printf '\n'
    install -d -o root -g www-data -m 0750 "$RELEASES_ROOT"
    temporary_release="${RELEASES_ROOT}/.deploy-stage-$$"
    DEPLOY_STAGING_DIR="$temporary_release"
    [[ ! -e "$temporary_release" ]] || fail 'A deployment staging directory already exists.'
    info "Fetching ${repository#https://github.com/} (${branch}) into a separate release..."
    fetch_repository_branch "$SOURCE_ROOT" "$branch" "$token"
    unset token
    release_sha="$(git -C "$SOURCE_ROOT" rev-parse FETCH_HEAD)"
    stage_repository_install_assets_from_revision "$SOURCE_ROOT" "$release_sha"
    release_path="${RELEASES_ROOT}/${release_sha}"
    current_release="$(readlink -f "$CURRENT_ROOT")"
    [[ "$current_release" == "$RELEASES_ROOT/"* ]] || fail 'The current release symlink points outside the managed release directory.'

    if [[ "$current_release" == "$release_path" ]]; then
        [[ -d "$release_path" && ! -L "$release_path" \
            && -f "$release_path/apps/api/vendor/autoload.php" \
            && -s "$release_path/apps/api/public/build/manifest.json" \
            && -L "$release_path/apps/api/storage" \
            && "$(readlink -f "$release_path/apps/api/storage")" == "$(readlink -f "$SHARED_ROOT/storage")" ]] \
            || fail "The active release ${release_sha} is incomplete; preserving it and refusing to switch releases."
        install -d -o www-data -g www-data -m 2770 "$release_path/apps/api/bootstrap/cache"
        normalize_release_permissions "$release_path"
        info "Release ${release_sha} is already active; validating its route cache and HTTPS health instead of rebuilding it..."
        write_worker_capacity_environment
        write_suppression_worker_environment
        configure_php_fpm_pool_capacity
        install_queue_worker_pool "$release_path/apps/api"
        configure_drop_suppression_service_unit
        systemctl daemon-reload
        enable_install_execution_gates
        runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$release_path/apps/api/artisan" config:cache --no-interaction
        runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$release_path/apps/api/artisan" route:cache
        normalize_release_permissions "$release_path"
        verify_install_execution_gates
        stage_repository_install_assets_from_revision "$SOURCE_ROOT" "$release_sha"
        verify_active_reviewed_install_assets
        systemctl reload php8.5-fpm
        systemctl restart alphalink-horizon.service alphalink-drop-suppression.service
        for service in php8.5-fpm alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service; do
            systemctl is-active --quiet "$service" || fail "Service did not become active: ${service}"
        done
        wait_for_horizon
        app_domain="$(nginx_app_domain /etc/nginx/sites-available/alphalink)"
        valid_app_domain "$app_domain" || fail 'Could not find a valid AlphaLink hostname in the Nginx site configuration.'
        restrict_app_https_ingress "$app_domain"
        verify_local_https_application_health "$app_domain"
        info "Release ${release_sha} is already deployed and passed its HTTPS health check; no database migration was needed."
        return 0
    fi

    if [[ -e "$release_path" || -L "$release_path" ]]; then
        if [[ -d "$release_path" && ! -L "$release_path" \
            && -f "$release_path/apps/api/vendor/autoload.php" \
            && -s "$release_path/apps/api/public/build/manifest.json" \
            && -L "$release_path/apps/api/storage" \
            && "$(readlink -f "$release_path/apps/api/storage")" == "$(readlink -f "$SHARED_ROOT/storage")" ]]; then
            reuse_built_release=1
            info "Reusing the complete inactive release ${release_sha} left by an earlier deployment attempt."
        else
            quarantine_path="${RELEASES_ROOT}/.incomplete-${release_sha}-$(date -u +%Y%m%dT%H%M%SZ)-$$"
            mv -- "$release_path" "$quarantine_path"
            info "Preserved the incomplete prior release at ${quarantine_path}; building a fresh copy of ${release_sha}."
        fi
    fi

    # Free space before creating the new release. Previously these retention
    # cleanups ran after extraction/build, so a full release filesystem filled
    # during tar extraction before any cleanup could help.
    info 'Pruning expired daily backups and releases outside the rollback window before staging...'
    find "$BACKUP_ROOT" -maxdepth 1 -type f -name 'alphalink-*.dump' -mtime +14 -delete
    while IFS= read -r previous_backup; do
        if ! runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_restore --list "$previous_backup" >/dev/null 2>&1; then
            info "Removing an incomplete, unusable prior deployment backup: ${previous_backup##*/}"
            rm -f -- "$previous_backup"
        fi
    done < <(find "$BACKUP_ROOT" -maxdepth 1 -type f -name 'deploy-*.dump' -print)
    mapfile -t old_deploy_backups < <(find "$BACKUP_ROOT" -maxdepth 1 -type f -name 'deploy-*.dump' \
        -printf '%T@ %p\n' | sort -rn | awk 'NR > 5 { $1 = ""; sub(/^ /, ""); print }')
    for previous_backup in "${old_deploy_backups[@]}"; do
        info "Removing deployment backup outside the five-backup rollback window: ${previous_backup##*/}"
        rm -f -- "$previous_backup"
    done
    mapfile -t old_releases < <(find "$RELEASES_ROOT" -mindepth 1 -maxdepth 1 -type d \
        -regextype posix-extended -regex '.*/[a-f0-9]{40}' -printf '%T@ %p\n' | sort -rn | awk 'NR > 5 { $1 = ""; sub(/^ /, ""); print }')
    for old_release in "${old_releases[@]}"; do
        [[ "$old_release" == "$current_release" || "$old_release" == "$release_path" ]] || rm -rf -- "$old_release"
    done
    find "$RELEASES_ROOT" -mindepth 1 -maxdepth 1 -type d -name '.incomplete-*' -mtime +14 -exec rm -rf -- {} +

    if (( reuse_built_release == 0 )); then
        # The large, private PMTA bundle is staged in shared storage above and
        # is not part of an app release. Exclude it instead of expanding and
        # immediately deleting a duplicate copy in every deployment.
        release_archive_bytes="$(git -C "$SOURCE_ROOT" archive --format=tar "$release_sha" -- . ':(exclude)install-assets/**' | wc -c)"
        release_free_kib="$(df -Pk "$RELEASES_ROOT" | awk 'NR == 2 { print $4 }')"
        release_archive_entries="$(git -C "$SOURCE_ROOT" ls-tree -r --name-only "$release_sha" -- . \
            | awk '$0 !~ /^install-assets\// { count++ } END { print count + 0 }')"
        release_free_inodes="$(df -Pi "$RELEASES_ROOT" | awk 'NR == 2 { print $4 }')"
        release_archive_bytes="${release_archive_bytes//[[:space:]]/}"
        release_free_kib="${release_free_kib//[[:space:]]/}"
        release_archive_entries="${release_archive_entries//[[:space:]]/}"
        release_free_inodes="${release_free_inodes//[[:space:]]/}"
        [[ "$release_archive_bytes" =~ ^[0-9]+$ && "$release_free_kib" =~ ^[0-9]+$ \
            && "$release_archive_entries" =~ ^[0-9]+$ && "$release_free_inodes" =~ ^[0-9]+$ ]] \
            || fail 'Could not determine release staging size, free disk space, and free inodes; deployment stopped before extraction.'
        required_release_kib=$(( (release_archive_bytes + 1023) / 1024 + 2097152 ))
        required_release_inodes=$(( release_archive_entries * 2 + 1024 ))
        release_free_mib=$(( release_free_kib / 1024 ))
        required_release_mib=$(( required_release_kib / 1024 ))
        if (( release_free_kib < required_release_kib )); then
            fail "Deployment stopped before release extraction: ${RELEASES_ROOT} has ${release_free_mib} MiB free; this release needs at least ${required_release_mib} MiB for source, dependencies, and frontend build. Free disk space and retry."
        fi
        if (( release_free_inodes < required_release_inodes )); then
            fail "Deployment stopped before release extraction: ${RELEASES_ROOT} has ${release_free_inodes} free inodes; this release needs at least ${required_release_inodes}. Free disk space or inodes and retry."
        fi
        info "Verified release staging capacity before extraction (${release_free_mib} MiB free; ${required_release_mib} MiB required)."
        mkdir -m 0750 "$temporary_release"
        git -C "$SOURCE_ROOT" archive --format=tar "$release_sha" -- . ':(exclude)install-assets/**' | tar -xf - -C "$temporary_release"
        [[ -f "$temporary_release/apps/api/artisan" && -f "$temporary_release/apps/api/composer.lock" && -f "$temporary_release/apps/api/package-lock.json" ]] || fail 'The selected branch is missing Laravel or a committed frontend lockfile.'
        rm -rf -- "$temporary_release/install-assets"

        install -d -o www-data -g www-data -m 2770 \
            "$SHARED_ROOT/storage/app/public" \
            "$SHARED_ROOT/storage/framework/cache/data" "$SHARED_ROOT/storage/framework/sessions" \
            "$SHARED_ROOT/storage/framework/views" "$SHARED_ROOT/storage/logs"
        install -d -o www-data -g www-data -m 0700 \
            "$SHARED_ROOT/storage/app/private" \
            "$SHARED_ROOT/storage/framework/uploads" "$SHARED_ROOT/storage/framework/tmp" \
            "$SHARED_ROOT/storage/framework/nginx-body"
        rm -rf -- "$temporary_release/apps/api/storage"
        ln -s "$SHARED_ROOT/storage" "$temporary_release/apps/api/storage"
        chown -R root:www-data "$temporary_release"
        find "$temporary_release" -type d -exec chmod 0750 {} +
        find "$temporary_release" -type f -exec chmod 0640 {} +
        normalize_release_bootstrap_cache_permissions "$temporary_release/apps/api/bootstrap/cache"
        chmod 0750 "$temporary_release" "$temporary_release/apps/api"

        info "Building release ${release_sha} before downtime..."
        cd "$temporary_release/apps/api"
        ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
            composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
        ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
            composer check-platform-reqs --no-dev --no-interaction
        npm ci --include=optional --no-audit --no-fund
        verify_frontend_native_binding
        build_frontend_assets
        [[ -s public/build/manifest.json ]] || fail 'Vite did not produce the asset manifest.'
        rm -rf -- node_modules
        install -d -o www-data -g www-data -m 2770 "$temporary_release/apps/api/bootstrap/cache"
        normalize_release_permissions "$temporary_release"
        info 'Preflighting Laravel route serialization before downtime...'
        runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
            php "$temporary_release/apps/api/artisan" route:cache
        normalize_release_permissions "$temporary_release"
        mv -- "$temporary_release" "$release_path"
        DEPLOY_STAGING_DIR=''
    else
        install -d -o www-data -g www-data -m 2770 "$release_path/apps/api/bootstrap/cache"
        normalize_release_permissions "$release_path"
        info 'Preflighting reused Laravel release route serialization before downtime...'
        runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
            php "$release_path/apps/api/artisan" route:cache
        normalize_release_permissions "$release_path"
    fi

    backup_file="${BACKUP_ROOT}/deploy-${release_sha}-$(date -u +%Y%m%dT%H%M%SZ).dump"
    backup_staging_file="${backup_file}.partial-$$"
    backup_free_kib="$(df -Pk "$BACKUP_ROOT" | awk 'NR == 2 { print $4 }')"
    database_bytes="$(runuser -u postgres -- /usr/lib/postgresql/18/bin/psql -X -qAt --dbname=postgres \
        --command="SELECT pg_database_size('${DB_NAME}')")"
    backup_free_kib="${backup_free_kib//[[:space:]]/}"
    database_bytes="${database_bytes//[[:space:]]/}"
    [[ "$backup_free_kib" =~ ^[0-9]+$ ]] || fail 'Could not determine free space on the protected PostgreSQL backup filesystem; deployment stopped before maintenance mode.'
    [[ "$database_bytes" =~ ^[0-9]+$ ]] || fail 'Could not estimate the AlphaLink database size; deployment stopped before maintenance mode.'
    required_backup_kib=$(( (database_bytes + 1023) / 1024 + 262144 ))
    backup_free_mib=$(( backup_free_kib / 1024 ))
    database_mib=$(( (database_bytes + 1048575) / 1048576 ))
    required_backup_mib=$(( required_backup_kib / 1024 ))
    if (( backup_free_kib < required_backup_kib )); then
        fail "Deployment stopped before maintenance mode: ${BACKUP_ROOT} has ${backup_free_mib} MiB free, while the ${database_mib} MiB database needs at least ${required_backup_mib} MiB for a verified rollback backup. Free disk space or move the protected backup directory to a larger filesystem, then retry."
    fi
    info "Verified backup capacity before downtime (${backup_free_mib} MiB free; database ${database_mib} MiB)."

    previous_release="$current_release"
    rollback_deploy() {
        local exit_status=$?
        local failed_line="${1:-unknown}"
        trap - ERR
        set +e
        info "Deployment health step failed near installer line ${failed_line} (exit ${exit_status}); restoring the previous application state..."
        if [[ -n "$backup_staging_file" && -e "$backup_staging_file" ]]; then
            rm -f -- "$backup_staging_file"
        fi
        if (( backup_verified == 0 )) && [[ -n "$backup_file" && -e "$backup_file" ]]; then
            rm -f -- "$backup_file"
        fi
        if [[ ! -f "$SHARED_ROOT/storage/framework/maintenance.php" ]]; then
            runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" down --retry=60 >/dev/null 2>&1 || true
        fi
        systemctl disable --now alphalink-schedule.timer >/dev/null 2>&1 || true
        systemctl stop alphalink-schedule.service alphalink-horizon.service \
            alphalink-drop-suppression.service php8.5-fpm >/dev/null 2>&1 || true
        for service in alphalink-schedule.service alphalink-horizon.service alphalink-drop-suppression.service php8.5-fpm; do
            if systemctl is-active --quiet "$service"; then
                rollback_ok=0
            fi
        done
        if (( migrations_started == 1 )); then
            if [[ -s "$backup_file" ]] && (( rollback_ok == 1 )); then
                runuser -u postgres -- /usr/lib/postgresql/18/bin/dropdb --if-exists --force "$DB_NAME" >/dev/null 2>&1 || rollback_ok=0
                runuser -u postgres -- /usr/lib/postgresql/18/bin/createdb --owner="$DB_USER" --encoding=UTF8 \
                    --template=template0 "$DB_NAME" >/dev/null 2>&1 || rollback_ok=0
                runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_restore --no-owner \
                    --role="$DB_USER" --dbname="$DB_NAME" "$backup_file" >/dev/null 2>&1 || rollback_ok=0
            else
                rollback_ok=0
            fi
        fi
        if (( switched == 1 )); then
            atomic_switch_release "$previous_release" || rollback_ok=0
        fi
        if (( rollback_ok == 1 )); then
            configure_scheduler_service_unit || rollback_ok=0
            runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" optimize:clear >/dev/null 2>&1 || true
            if systemctl restart php8.5-fpm >/dev/null 2>&1 \
                && systemctl start alphalink-horizon.service alphalink-drop-suppression.service >/dev/null 2>&1; then
                :
            else
                rollback_ok=0
            fi
            if (( rollback_ok == 1 )) && [[ -f "$SHARED_ROOT/storage/framework/maintenance.php" ]]; then
                runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" up >/dev/null 2>&1 || rollback_ok=0
            fi
            if (( rollback_ok == 1 )); then
                systemctl start alphalink-schedule.service >/dev/null 2>&1 || rollback_ok=0
            fi
            if (( rollback_ok == 1 )); then
                for service in php8.5-fpm alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service; do
                    systemctl is-active --quiet "$service" || rollback_ok=0
                done
                runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" horizon:status 2>&1 | grep -qi 'running' || rollback_ok=0
                rollback_domain="$(nginx_app_domain /etc/nginx/sites-available/alphalink)"
                if valid_app_domain "$rollback_domain"; then
                    verify_local_https_application_health "$rollback_domain" || rollback_ok=0
                else
                    rollback_ok=0
                fi
            fi
        fi
        if (( rollback_ok == 0 )); then
            systemctl start php8.5-fpm >/dev/null 2>&1 || true
            runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" down --retry=60 >/dev/null 2>&1 || true
            info 'AUTOMATIC ROLLBACK IS INCOMPLETE. Leave the app in maintenance mode and inspect PostgreSQL, the current symlink, and systemd services before reopening traffic.'
        else
            info 'The previous release and pre-deploy PostgreSQL backup have been restored.'
        fi
        exit "$exit_status"
    }
    trap 'rollback_deploy "$LINENO"' ERR

    info 'Entering maintenance mode and pausing background work...'
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" down --retry=60
    systemctl disable --now alphalink-schedule.timer >/dev/null 2>&1 || true
    systemctl stop alphalink-schedule.service alphalink-horizon.service alphalink-drop-suppression.service
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" schedule:interrupt

    info 'Creating and verifying the pre-deploy PostgreSQL backup...'
    runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_dump --format=custom --dbname=alphalink --file="$backup_staging_file"
    [[ -s "$backup_staging_file" ]]
    runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_restore --list "$backup_staging_file" >/dev/null
    chmod 0600 "$backup_staging_file"
    mv -- "$backup_staging_file" "$backup_file"
    backup_verified=1

    info "Activating release ${release_sha} and applying PostgreSQL migrations..."
    atomic_switch_release "$release_path"
    switched=1
    configure_scheduler_service_unit
    migrations_started=1
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" migrate --force --no-interaction
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" alphalink:sync-pmta-relay-source-ips --no-interaction
    write_worker_capacity_environment
    write_suppression_worker_environment
    configure_php_fpm_pool_capacity
    install_queue_worker_pool "$API_ROOT"
    configure_drop_suppression_service_unit
    systemctl daemon-reload
    enable_install_execution_gates
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" optimize
    normalize_release_bootstrap_cache_permissions "$API_ROOT/bootstrap/cache"
    verify_install_execution_gates
    stage_repository_install_assets_from_revision "$SOURCE_ROOT" "$release_sha"
    verify_active_reviewed_install_assets
    env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" storage:link
    systemctl restart php8.5-fpm
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" up
    [[ ! -f "$SHARED_ROOT/storage/framework/maintenance.php" ]] || fail 'Laravel remained in maintenance mode after deployment; rolling back instead of reporting a healthy release.'
    app_domain="$(nginx_app_domain /etc/nginx/sites-available/alphalink)"
    valid_app_domain "$app_domain" || fail 'Could not find a valid AlphaLink hostname in the Nginx site configuration.'
    restrict_app_https_ingress "$app_domain"
    verify_local_https_application_health "$app_domain"
    systemctl start alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service
    for service in php8.5-fpm alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service; do
        info "Verifying deployment service ${service}..."
        systemctl is-active --quiet "$service"
    done
    info 'Verifying Horizon supervisor status...'
    wait_for_horizon
    trap - ERR
    mapfile -t old_releases < <(find "$RELEASES_ROOT" -mindepth 1 -maxdepth 1 -type d \
        -regextype posix-extended -regex '.*/[a-f0-9]{40}' -printf '%T@ %p\n' | sort -rn | awk 'NR > 5 { $1 = ""; sub(/^ /, ""); print }')
    for old_release in "${old_releases[@]}"; do
        [[ "$old_release" == "$release_path" || "$old_release" == "$previous_release" ]] || rm -rf -- "$old_release"
    done
    info "Deployment ${release_sha} completed and passed the local HTTPS health check. PostgreSQL backup: ${backup_file}"
}

resume_initial_install() {
    local requested_branch="${2:-master}"
    local branch token='' release_sha release_path current_release staging_path backup_file
    local app_url app_domain acme_email ssh_port detected_ssh_port backup_match
    local switched=0 migrations_started=0 rollback_ok=1
    local target_cpu_count target_memory_mib postgres_max_connections total_queue_workers
    local PHP_FPM_MAX_CHILDREN
    local HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES CAMPAIGN_SEND_MAX_PROCESSES
    local CAMPAIGN_TRACKING_MAX_PROCESSES SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES
    local DROP_SUPPRESSION_MAX_PROCESSES

    [[ "${EUID}" -eq 0 ]] || fail 'Run the initial-install recovery as root with sudo.'
    [[ -t 0 ]] || fail 'Run recovery from an interactive terminal so the GitHub token and certificate email can be entered safely.'
    [[ -L "$CURRENT_ROOT" && -d "$API_ROOT" && -d "$SOURCE_ROOT/.git" ]] || fail 'No interrupted release-based AlphaLink installation was found.'
    [[ -f "$ENV_ROOT/.env" && -r "$ENV_ROOT/.env" ]] || fail 'The protected AlphaLink environment file is missing.'
    grep -Eq '^DB_CONNECTION="?pgsql"?$' "$ENV_ROOT/.env" || fail 'Refusing recovery: the installed application is not configured for PostgreSQL.'
    grep -Eq '^DB_DATABASE="?alphalink"?$' "$ENV_ROOT/.env" || fail 'Refusing recovery: the database name does not match this installer.'
    grep -Eq '^DB_USERNAME="?alphalink"?$' "$ENV_ROOT/.env" || fail 'Refusing recovery: the PostgreSQL role does not match this installer.'
    [[ -d "$SHARED_ROOT/storage" && -d "$BACKUP_ROOT" ]] || fail 'The interrupted install is missing persistent storage or its protected backup directory.'
    [[ -f /etc/nginx/sites-available/alphalink && -L /etc/nginx/sites-enabled/alphalink ]] || fail 'The interrupted install did not reach the Nginx configuration stage.'
    [[ -f "/etc/php/${PHP_VERSION}/fpm/pool.d/zz-alphalink-env.conf" ]] || fail 'The interrupted install did not reach the PHP-FPM configuration stage.'
    [[ -f /etc/systemd/system/alphalink-horizon.service && -f /etc/systemd/system/alphalink-drop-suppression.service ]] || fail 'The interrupted install did not finish writing its queue worker units.'
    [[ -f /etc/systemd/system/alphalink-db-backup.service && -f /etc/systemd/system/alphalink-db-backup.timer ]] || fail 'The interrupted install did not finish writing its database backup units.'
    [[ ! -f "$SHARED_ROOT/storage/framework/maintenance.php" ]] || fail 'The app is already in maintenance mode; resolve that state before resuming.'
    [[ -z "$(git -C "$SOURCE_ROOT" status --porcelain --untracked-files=normal)" ]] || fail 'The protected Git source checkout has unexpected changes; recovery stopped without changing the active release.'
    ensure_install_assets_environment

    branch="$requested_branch"
    [[ "$branch" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ && "$branch" != *..* && "$branch" != */ ]] || fail 'The requested branch name is invalid.'
    git -C "$SOURCE_ROOT" check-ref-format --branch "$branch" >/dev/null || fail 'The requested branch name is invalid.'

    app_url="$(sed -n 's/^APP_URL=//p' "$ENV_ROOT/.env" | head -n 1)"
    app_url="${app_url#\"}"
    app_url="${app_url%\"}"
    app_domain="${app_url#https://}"
    app_domain="${app_domain%%/*}"
    [[ "$app_domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail 'The saved application URL is not a valid HTTPS hostname.'

    acme_email="${ACME_EMAIL:-}"
    if [[ -z "$acme_email" ]]; then
        read -r -p "Let's Encrypt contact email: " acme_email
    fi
    [[ "$acme_email" == *@*.* && "$acme_email" != *[[:space:]]* ]] || fail 'Enter a valid certificate contact email.'

    ssh_port="${ALPHALINK_SSH_PORT:-}"
    if [[ -z "$ssh_port" ]]; then
        detected_ssh_port="$(sshd -T 2>/dev/null | awk '$1 == "port" { print $2; exit }' || true)"
        ssh_port="${detected_ssh_port:-22}"
    fi
    [[ "$ssh_port" =~ ^[0-9]+$ ]] && (( ssh_port > 0 && ssh_port <= 65535 )) || fail 'The detected SSH port is invalid.'

    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" migrate:status --no-interaction >/dev/null

    target_cpu_count="$(detect_cgroup_cpu_count "$(nproc)")"
    target_memory_mib="$(awk '$1 == "MemTotal:" { print int($2 / 1024); exit }' /proc/meminfo)"
    [[ "$target_memory_mib" =~ ^[0-9]+$ ]] || fail 'Cannot determine target host memory; install recovery stopped before fetching.'
    target_memory_mib="$(detect_cgroup_memory_mib "$target_memory_mib")"
    postgres_max_connections="$(runuser -u postgres -- /usr/lib/postgresql/18/bin/psql -X -qAt --dbname=postgres \
        --command='SHOW max_connections' | tr -d '[:space:]')"
    read -r total_queue_workers HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES \
        CAMPAIGN_SEND_MAX_PROCESSES CAMPAIGN_TRACKING_MAX_PROCESSES \
        SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES DROP_SUPPRESSION_MAX_PROCESSES \
        < <(size_horizon_workers "$target_cpu_count" "$target_memory_mib" "$postgres_max_connections")
    PHP_FPM_MAX_CHILDREN="$(size_php_fpm_workers "$target_cpu_count" "$target_memory_mib" "$postgres_max_connections")"

    read -r -s -p 'GitHub read-only token (leave blank for a public repository): ' token
    printf '\n'
    info "Fetching ${branch} for the interrupted installation..."
    fetch_repository_branch "$SOURCE_ROOT" "$branch" "$token"
    unset token
    release_sha="$(git -C "$SOURCE_ROOT" rev-parse FETCH_HEAD)"
    stage_repository_install_assets_from_revision "$SOURCE_ROOT" "$release_sha"
    release_path="${RELEASES_ROOT}/${release_sha}"
    current_release="$(readlink -f "$CURRENT_ROOT")"
    [[ "$current_release" == "$RELEASES_ROOT/"* ]] || fail 'The current release symlink points outside the managed release directory.'

    install -d -o postgres -g postgres -m 0700 "$BACKUP_ROOT"
    backup_file="${BACKUP_ROOT}/pre-resume-${release_sha}-$(date -u +%Y%m%dT%H%M%SZ).dump"
    info 'Creating and verifying a PostgreSQL backup before resuming...'
    runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_dump --format=custom --dbname=alphalink --file="$backup_file"
    [[ -s "$backup_file" ]]
    runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_restore --list "$backup_file" >/dev/null
    chmod 0600 "$backup_file"

    if [[ "$current_release" != "$release_path" ]]; then
        if [[ -e "$release_path" ]]; then
            [[ -d "$release_path" && ! -L "$release_path" \
                && -f "$release_path/apps/api/vendor/autoload.php" \
                && -s "$release_path/apps/api/public/build/manifest.json" \
                && -L "$release_path/apps/api/storage" ]] \
                || fail "Inactive release ${release_sha} exists but is incomplete; preserving it for inspection."
            info "Reusing the complete inactive release ${release_sha} left by an earlier recovery attempt..."
            normalize_release_permissions "$release_path"
        else
            staging_path="${RELEASES_ROOT}/.deploy-stage-resume-$$"
            DEPLOY_STAGING_DIR="$staging_path"
            mkdir -m 0750 "$staging_path"
            git -C "$SOURCE_ROOT" archive --format=tar "$release_sha" | tar -xf - -C "$staging_path"
            [[ -f "$staging_path/apps/api/artisan" && -f "$staging_path/apps/api/composer.lock" && -f "$staging_path/apps/api/package-lock.json" ]] || fail 'The selected branch is missing Laravel or a committed frontend lockfile.'

            install -d -o www-data -g www-data -m 2770 \
                "$SHARED_ROOT/storage/app/public" \
                "$SHARED_ROOT/storage/framework/cache/data" "$SHARED_ROOT/storage/framework/sessions" \
                "$SHARED_ROOT/storage/framework/views" "$SHARED_ROOT/storage/logs"
            install -d -o www-data -g www-data -m 0700 \
                "$SHARED_ROOT/storage/app/private" \
                "$SHARED_ROOT/storage/framework/uploads" "$SHARED_ROOT/storage/framework/tmp" \
                "$SHARED_ROOT/storage/framework/nginx-body"
            rm -rf -- "$staging_path/apps/api/storage"
            ln -s "$SHARED_ROOT/storage" "$staging_path/apps/api/storage"
            chown -R root:www-data "$staging_path"
            find "$staging_path" -type d -exec chmod 0750 {} +
            find "$staging_path" -type f -exec chmod 0640 {} +
            normalize_release_bootstrap_cache_permissions "$staging_path/apps/api/bootstrap/cache"
            chmod 0750 "$staging_path" "$staging_path/apps/api"

            info "Building corrected release ${release_sha}..."
            cd "$staging_path/apps/api"
            ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
                composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
            ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
                composer check-platform-reqs --no-dev --no-interaction
            npm ci --include=optional --no-audit --no-fund
            verify_frontend_native_binding
            build_frontend_assets
            [[ -s public/build/manifest.json ]] || fail 'Vite did not produce the asset manifest.'
            rm -rf -- node_modules
            install -d -o www-data -g www-data -m 2770 "$staging_path/apps/api/bootstrap/cache"
            normalize_release_permissions "$staging_path"
            info 'Preflighting Laravel route serialization before resuming...'
            runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" \
                php "$staging_path/apps/api/artisan" route:cache
            normalize_release_permissions "$staging_path"
            mv -- "$staging_path" "$release_path"
            DEPLOY_STAGING_DIR=''
        fi
    elif [[ ! -d "$release_path/apps/api" ]]; then
        fail 'The active release is incomplete.'
    fi

    install -d -o www-data -g www-data -m 2770 "$release_path/apps/api/bootstrap/cache"
    normalize_release_permissions "$release_path"
    info 'Preflighting Laravel route serialization before resuming...'
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$release_path/apps/api/artisan" route:cache
    normalize_release_permissions "$release_path"

    resume_initial_install_rollback() {
        local exit_status=$?
        trap - ERR
        set +e
        info 'Resume failed; restoring the pre-resume database backup and prior release...'
        if (( migrations_started == 1 )); then
            runuser -u postgres -- /usr/lib/postgresql/18/bin/dropdb --if-exists --force alphalink >/dev/null 2>&1 || rollback_ok=0
            if (( rollback_ok == 1 )); then
                runuser -u postgres -- /usr/lib/postgresql/18/bin/createdb --owner=alphalink --encoding=UTF8 --template=template0 alphalink >/dev/null 2>&1 || rollback_ok=0
            fi
            if (( rollback_ok == 1 )); then
                runuser -u postgres -- /usr/lib/postgresql/18/bin/pg_restore --no-owner --role=alphalink --dbname=alphalink "$backup_file" >/dev/null 2>&1 || rollback_ok=0
            fi
        fi
        if (( switched == 1 )); then
            atomic_switch_release "$current_release" || rollback_ok=0
        fi
        if (( rollback_ok == 1 )); then
            info 'The pre-resume database backup and prior release were restored.'
        else
            info 'AUTOMATIC RECOVERY IS INCOMPLETE. Keep the app closed and inspect the PostgreSQL backup and current release symlink.'
        fi
        exit "$exit_status"
    }

    if [[ "$current_release" != "$release_path" ]]; then
        atomic_switch_release "$release_path"
        switched=1
    fi
    migrations_started=1
    trap resume_initial_install_rollback ERR
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" migrate --force --no-interaction
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" alphalink:sync-pmta-relay-source-ips --no-interaction
    write_worker_capacity_environment
    write_suppression_worker_environment
    configure_php_fpm_pool_capacity
    install_queue_worker_pool "$API_ROOT"
    configure_drop_suppression_service_unit
    systemctl daemon-reload
    enable_install_execution_gates
    runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" optimize
    normalize_release_bootstrap_cache_permissions "$API_ROOT/bootstrap/cache"
    verify_install_execution_gates
    trap - ERR
    migrations_started=0

    info 'Finishing PHP-FPM, Nginx, Horizon, scheduler, and backup setup...'
    env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" storage:link
    nginx -t
    configure_scheduler_service_unit
    systemctl daemon-reload
    systemctl restart "php${PHP_VERSION}-fpm"
    systemctl enable --now alphalink-horizon.service alphalink-drop-suppression.service \
        alphalink-schedule.service alphalink-db-backup.timer
    for service in "php${PHP_VERSION}-fpm" alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service; do
        systemctl is-active --quiet "$service" || fail "Service did not become active: ${service}"
    done
    for attempt in {1..12}; do
        if HORIZON_STATUS="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php "$API_ROOT/artisan" horizon:status 2>&1)" && grep -qi 'running' <<< "$HORIZON_STATUS"; then
            break
        fi
        [[ "$attempt" -lt 12 ]] || fail 'Horizon did not report a running supervisor; inspect alphalink-horizon.service and Valkey.'
        sleep 2
    done

    ufw allow "${ssh_port}/tcp" comment 'Preserve AlphaLink server SSH access'
    ufw allow 80/tcp comment 'AlphaLink HTTP and ACME challenge'
    ufw allow 443/tcp comment 'AlphaLink HTTPS'
    ufw --force enable
    systemctl reload nginx

    systemctl start alphalink-db-backup.service
    backup_match="$(find "$BACKUP_ROOT" -maxdepth 1 -type f -name 'alphalink-*.dump' -size +0c -print -quit)"
    [[ -n "$backup_match" ]] || fail 'The PostgreSQL backup check did not produce a non-empty file.'

    info "Requesting the HTTPS certificate for ${app_domain}..."
    certbot --nginx --non-interactive --agree-tos --redirect --email "$acme_email" -d "$app_domain"
    restrict_app_https_ingress "$app_domain"
    for attempt in {1..12}; do
        if curl --fail --silent --show-error --output /dev/null --resolve "${app_domain}:443:127.0.0.1" "https://${app_domain}/up"; then
            break
        fi
        [[ "$attempt" -lt 12 ]] || fail 'The HTTPS health check failed; inspect Nginx, TLS, PHP-FPM, and the application log.'
        sleep 5
    done

    info "Interrupted installation resumed successfully at https://${app_domain}. PostgreSQL backup: ${backup_file}"
    info 'The API token printed before the interrupted install was exposed in chat; revoke it before using the application.'
}

size_horizon_workers() {
    local cpu_count="$1"
    local memory_mib="$2"
    local postgres_max_connections="$3"
    local cpu_budget memory_reserve_mib memory_worker_budget database_reserve database_worker_budget total_workers
    local best_index best_score score index worker_index
    local -a pool_names=(default imports campaigns tracking spf_scans spf_compares suppression)
    local -a pool_weights=(2 2 6 3 1 1 2)
    local -a pool_counts=(1 1 1 1 1 1 1)

    [[ "$cpu_count" =~ ^[0-9]+$ && "$memory_mib" =~ ^[0-9]+$ && "$postgres_max_connections" =~ ^[0-9]+$ ]] || fail 'Worker sizing requires positive CPU, memory, and PostgreSQL connection counts.'
    (( cpu_count > 0 && memory_mib > 0 && postgres_max_connections > 0 )) || fail 'Worker sizing requires positive CPU, memory, and PostgreSQL connection counts.'

    # Campaign delivery and tracking spend much of their time waiting on SMTP,
    # Redis, or PostgreSQL. Allow two queue workers per effective CPU, while
    # reserving 30% of RAM plus 1 GiB and 30% of PostgreSQL connections (at
    # least 20) for PHP-FPM, PostgreSQL, Valkey, Nginx, the OS, and operations.
    cpu_budget=$((cpu_count * 4))
    (( cpu_budget >= 7 )) || cpu_budget=7
    memory_reserve_mib=$((memory_mib * 30 / 100))
    (( memory_reserve_mib >= 1024 )) || memory_reserve_mib=1024
    memory_worker_budget=$(((memory_mib - memory_reserve_mib - 1024) / 192))
    database_reserve=$(((postgres_max_connections * 30 + 99) / 100))
    (( database_reserve >= 20 )) || database_reserve=20
    database_worker_budget=$((postgres_max_connections - database_reserve))

    total_workers="$cpu_budget"
    (( total_workers <= memory_worker_budget )) || total_workers="$memory_worker_budget"
    (( total_workers <= database_worker_budget )) || total_workers="$database_worker_budget"
    (( total_workers >= ${#pool_names[@]} )) || fail 'The target host cannot safely support the seven required queue pools while reserving capacity for the application and database; increase available RAM or PostgreSQL max_connections.'

    # Keep every queue service available, then distribute remaining capacity
    # by weighted highest averages: Campaign/Warmup delivery receives the
    # largest share, followed by tracking and audience work.
    for ((worker_index = ${#pool_names[@]}; worker_index < total_workers; worker_index++)); do
        best_index=0
        best_score=-1
        for index in "${!pool_names[@]}"; do
            score=$((pool_weights[index] * 1000000 / pool_counts[index]))
            if (( score > best_score )); then
                best_index="$index"
                best_score="$score"
            fi
        done
        pool_counts[best_index]=$((pool_counts[best_index] + 1))
    done

    printf '%s %s %s %s %s %s %s %s\n' \
        "$total_workers" "${pool_counts[0]}" "${pool_counts[1]}" "${pool_counts[2]}" \
        "${pool_counts[3]}" "${pool_counts[4]}" "${pool_counts[5]}" "${pool_counts[6]}"
}

size_php_fpm_workers() {
    local cpu_count="$1"
    local memory_mib="$2"
    local postgres_max_connections="$3"
    local cpu_budget memory_budget database_reserve database_worker_budget
    local fpm_workers

    [[ "$cpu_count" =~ ^[0-9]+$ && "$memory_mib" =~ ^[0-9]+$ && "$postgres_max_connections" =~ ^[0-9]+$ ]] || fail 'PHP-FPM sizing requires positive CPU, memory, and PostgreSQL connection counts.'
    (( cpu_count > 0 && memory_mib > 0 && postgres_max_connections > 0 )) || fail 'PHP-FPM sizing requires positive CPU, memory, and PostgreSQL connection counts.'

    # Keep live web requests, including campaign redirects, within the web
    # share of PostgreSQL connections and an estimated 256 MiB per FPM child.
    cpu_budget=$((cpu_count * 4))
    memory_budget=$((memory_mib * 25 / 100 / 128))
    database_reserve=$(((postgres_max_connections * 30 + 99) / 100))
    (( database_reserve >= 20 )) || database_reserve=20
    database_worker_budget=$((postgres_max_connections - database_reserve - 10))
    fpm_workers="$cpu_budget"
    (( fpm_workers <= memory_budget )) || fpm_workers="$memory_budget"
    (( fpm_workers <= database_worker_budget )) || fpm_workers="$database_worker_budget"
    (( fpm_workers >= 1 )) || fail 'The target host cannot reserve even one PHP-FPM request worker; increase memory and PostgreSQL max_connections.'

    printf '%s\n' "$fpm_workers"
}

configure_php_fpm_pool_capacity() {
    local fpm_pool_file="/etc/php/${PHP_VERSION}/fpm/pool.d/zz-alphalink-env.conf"
    local temporary_file start_servers min_spare_servers max_spare_servers

    start_servers=$(((PHP_FPM_MAX_CHILDREN + 3) / 4))
    (( start_servers >= 1 )) || start_servers=1
    min_spare_servers="$start_servers"
    max_spare_servers=$(((PHP_FPM_MAX_CHILDREN + 1) / 2))
    (( max_spare_servers >= min_spare_servers )) || max_spare_servers="$min_spare_servers"

    temporary_file="$(mktemp "${fpm_pool_file}.worker-sizing.XXXXXX")"
    cat > "$temporary_file" <<POOL
env[ALPHALINK_ENV_DIR] = ${ENV_ROOT}
pm.max_children = ${PHP_FPM_MAX_CHILDREN}
pm.start_servers = ${start_servers}
pm.min_spare_servers = ${min_spare_servers}
pm.max_spare_servers = ${max_spare_servers}
pm.max_requests = 500
request_terminate_timeout = 120s
POOL
    chown root:www-data "$temporary_file"
    chmod 0640 "$temporary_file"
    mv -f -- "$temporary_file" "$fpm_pool_file"
}

write_worker_capacity_environment() {
    local env_file="$ENV_ROOT/.env"
    local temporary_file

    [[ -f "$env_file" && ! -L "$env_file" ]] || fail 'The protected AlphaLink environment file is missing or unsafe.'
    temporary_file="$(mktemp "${env_file}.worker-sizing.XXXXXX")"
    if ! awk \
        -v horizon="$HORIZON_MAX_PROCESSES" \
        -v imports="$AUDIENCE_IMPORT_MAX_PROCESSES" \
        -v campaigns="$CAMPAIGN_SEND_MAX_PROCESSES" \
        -v tracking="$CAMPAIGN_TRACKING_MAX_PROCESSES" \
        -v scans="$SPF_SCAN_COORDINATOR_PROCESSES" \
        -v compares="$SPF_COMPARE_MAX_PROCESSES" \
        -v suppression="$DROP_SUPPRESSION_MAX_PROCESSES" '
        BEGIN {
            keys[1] = "HORIZON_MAX_PROCESSES"; values[1] = horizon
            keys[2] = "AUDIENCE_IMPORT_MAX_PROCESSES"; values[2] = imports
            keys[3] = "CAMPAIGN_SEND_MAX_PROCESSES"; values[3] = campaigns
            keys[4] = "CAMPAIGN_TRACKING_MAX_PROCESSES"; values[4] = tracking
            keys[5] = "SPF_SCAN_COORDINATOR_PROCESSES"; values[5] = scans
            keys[6] = "SPF_COMPARE_MAX_PROCESSES"; values[6] = compares
            keys[7] = "DROP_SUPPRESSION_MAX_PROCESSES"; values[7] = suppression
        }
        {
            key = $0
            sub(/=.*/, "", key)
            replaced = 0
            for (i = 1; i <= 7; i++) {
                if (key == keys[i]) {
                    if (!seen[i]) {
                        print keys[i] "=" values[i]
                        seen[i] = 1
                    }
                    replaced = 1
                    break
                }
            }
            if (!replaced) {
                print $0
            }
        }
        END {
            for (i = 1; i <= 7; i++) {
                if (!seen[i]) {
                    print keys[i] "=" values[i]
                }
            }
        }
    ' "$env_file" > "$temporary_file"; then
        rm -f -- "$temporary_file"
        fail 'Could not update the protected worker sizing settings.'
    fi
    chown --reference="$env_file" "$temporary_file"
    chmod --reference="$env_file" "$temporary_file"
    mv -f -- "$temporary_file" "$env_file"
}

write_suppression_worker_environment() {
    local worker_environment_file="$ENV_ROOT/worker-pool.env"
    local temporary_file

    install -d -o root -g www-data -m 0750 "$ENV_ROOT"
    temporary_file="$(mktemp "${worker_environment_file}.XXXXXX")"
    printf 'DROP_SUPPRESSION_MAX_PROCESSES=%s\n' "$DROP_SUPPRESSION_MAX_PROCESSES" > "$temporary_file"
    chown root:www-data "$temporary_file"
    chmod 0640 "$temporary_file"
    mv -f -- "$temporary_file" "$worker_environment_file"
}

install_queue_worker_pool() {
    local release_api_root="$1"
    local pool_script="${release_api_root}/bin/alphalink-queue-worker-pool.sh"

    [[ -f "$pool_script" ]] || fail 'The release is missing the suppression worker pool launcher.'
    install -d -o root -g www-data -m 0750 "$SHARED_ROOT/bin"
    install -o root -g www-data -m 0750 "$pool_script" "$SHARED_ROOT/bin/alphalink-queue-worker-pool.sh"
}

configure_drop_suppression_service_unit() {
    cat > /etc/systemd/system/alphalink-drop-suppression.service <<UNIT
[Unit]
Description=AlphaLink drop suppression queue worker pool
After=network.target postgresql.service valkey-server.service
Wants=postgresql.service valkey-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${API_ROOT}
Environment=ALPHALINK_ENV_DIR=${ENV_ROOT}
EnvironmentFile=${ENV_ROOT}/worker-pool.env
ExecStart=/usr/bin/bash ${SHARED_ROOT}/bin/alphalink-queue-worker-pool.sh ${API_ROOT} \${DROP_SUPPRESSION_MAX_PROCESSES}
ExecReload=/usr/bin/php artisan queue:restart
Restart=always
RestartSec=5
KillSignal=SIGTERM
KillMode=mixed
TimeoutStopSec=86400

[Install]
WantedBy=multi-user.target
UNIT
}

detect_cgroup_memory_mib() {
    local host_memory_mib="$1"
    local cgroup_limit_bytes=''
    local cgroup_memory_mib

    if [[ -r /sys/fs/cgroup/memory.max ]]; then
        cgroup_limit_bytes="$(< /sys/fs/cgroup/memory.max)"
    elif [[ -r /sys/fs/cgroup/memory/memory.limit_in_bytes ]]; then
        cgroup_limit_bytes="$(< /sys/fs/cgroup/memory/memory.limit_in_bytes)"
    fi

    if [[ "$cgroup_limit_bytes" =~ ^[0-9]+$ ]] && (( cgroup_limit_bytes > 0 )); then
        cgroup_memory_mib=$((cgroup_limit_bytes / 1024 / 1024))
        (( cgroup_memory_mib < host_memory_mib )) && host_memory_mib="$cgroup_memory_mib"
    fi

    printf '%s\n' "$host_memory_mib"
}

detect_cgroup_cpu_count() {
    local cpu_count="$1"
    local quota period quota_cpus

    if [[ -r /sys/fs/cgroup/cpu.max ]]; then
        read -r quota period < /sys/fs/cgroup/cpu.max
        if [[ "$quota" =~ ^[0-9]+$ && "$period" =~ ^[0-9]+$ ]] && (( period > 0 )); then
            quota_cpus=$(((quota + period - 1) / period))
            (( quota_cpus > 0 && quota_cpus < cpu_count )) && cpu_count="$quota_cpus"
        fi
    elif [[ -r /sys/fs/cgroup/cpu/cpu.cfs_quota_us && -r /sys/fs/cgroup/cpu/cpu.cfs_period_us ]]; then
        read -r quota < /sys/fs/cgroup/cpu/cpu.cfs_quota_us
        read -r period < /sys/fs/cgroup/cpu/cpu.cfs_period_us
        if [[ "$quota" =~ ^[0-9]+$ && "$period" =~ ^[0-9]+$ ]] && (( quota > 0 && period > 0 )); then
            quota_cpus=$(((quota + period - 1) / period))
            (( quota_cpus > 0 && quota_cpus < cpu_count )) && cpu_count="$quota_cpus"
        fi
    fi

    printf '%s\n' "$cpu_count"
}

usage() {
    cat <<'EOF'
Usage:
  sudo bash install-ubuntu-26.sh [--help|--plan|--worker-sizing CPU RAM_MiB PG_MAX_CONNECTIONS]
  sudo bash /var/www/alphalink/current/install-ubuntu-26.sh --deploy [BRANCH]
  sudo bash /var/www/alphalink/current/install-ubuntu-26.sh --deploy-plan
  sudo bash /var/www/alphalink/current/install-ubuntu-26.sh --configure-install-assets [SOURCE_DIR]
  sudo bash install-ubuntu-26.sh --resume-initial-install [BRANCH]

Install AlphaLink on a fresh Ubuntu 26.04 LTS server, then use --deploy for
atomic GitHub releases. The initial installer clones injo007/AlphaLink from
the master branch by default; set GITHUB_REPO and GITHUB_BRANCH to install a
fork or another branch. It asks for the application hostname, TLS contact
email, and first workspace owner. It also
asks you to type and confirm the new PostgreSQL password; the entry is hidden.
Private GitHub tokens are read without echo, used only for the current clone
or fetch, and never saved on the server.

For PMTA-ready setup, upload the private licensed bundle to /root/install-assets
before running this script; it is detected automatically. The installer
defaults to the configured PMTA relay at 37.27.184.206:8977, prompts for
credentials without echoing the password, probes the relay's public egress,
and saves its observed source IPs in the initial workspace. If the proxy blocks
the public IP-check services, set ALPHALINK_PMTA_RELAY_SOURCE_IPS or
ALPHALINK_INSTALL_PMTA_RELAY_IPS to its egress addresses. Each PMTA install or
reinstall must pass monitor HTML, stylesheet, and read-only command checks
through the same relay before AlphaLink marks the server installed. The relay
settings are separate from the managed-server Squid port (default 1214). Enter SKIP
for the asset prompt only for an app-only deployment without PMTA installation.

Fresh installs enable single-server and bulk installation execution. The
--deploy and --resume-initial-install modes enable both switches and refresh
Laravel's config cache on existing installations. Per-server asset, host,
credential, DNS, and selected-service checks still run before SSH.

Optional environment inputs:
  GITHUB_REPO       owner/repo or https://github.com/owner/repo[.git] (default: injo007/AlphaLink)
  GITHUB_BRANCH     branch to install (default: master)
  ALPHALINK_DOMAIN  DNS hostname for the application
  ACME_EMAIL        Let's Encrypt notification email
  ALPHALINK_SSH_PORT SSH port to keep open in UFW (default: detected/22)
  ALPHALINK_PMTA_RELAY_PROXY_HOST / _PORT PMTA relay endpoint (default 37.27.184.206:8977)
  ALPHALINK_PMTA_RELAY_PROXY_USERNAME / _PASSWORD Relay credentials (prompted if omitted)
  ALPHALINK_PMTA_RELAY_SOURCE_IPS / ALPHALINK_INSTALL_PMTA_RELAY_IPS Expected public egress IPs

The installer creates a new PostgreSQL database, never SQLite. It refuses to
replace any existing AlphaLink app path, environment, PostgreSQL role, or DB.
Later --deploy runs create immutable releases, preserve shared uploads, back up
and verify PostgreSQL before migrations, and retain a previous release for
automatic rollback. Licensed PMTA files are not stored in GitHub. Upload them
to /root/install-assets or enter their absolute path when prompted. Existing
installs can stage them with --configure-install-assets /root/install-assets.
The PMTA installation gate still verifies selected digests and target
compatibility before remote changes.

If a fresh installation stops after creating its first owner and workspace,
copy the current installer to the server and run --resume-initial-install. It
preserves the existing PostgreSQL database and owner, then completes setup.
EOF
}

plan() {
    cat <<'EOF'
Plan (no changes are made):
  1. Require a fresh Ubuntu 26.04 LTS host and collect deployment settings.
  2. Enable Ubuntu's universe packages; install PHP 8.5, Composer, Node.js,
     Nginx, PostgreSQL 18, Valkey (Redis protocol), Certbot, and required PHP
     extensions.
  3. Clone a protected Git source checkout and export the selected branch into
     an immutable release without saving its access token.
  4. Prompt for and confirm a hidden PostgreSQL password; create a
     least-privilege PostgreSQL role and a new UTF-8 database.
  5. Generate protected Laravel and contact-lookup keys in /etc/alphalink/.env.
  6. Install locked Composer/npm dependencies, build assets, and run migrations.
  7. Activate the first release through an atomic current symlink; keep Laravel
     storage shared outside releases for future code updates.
  8. Size all queue pools and PHP-FPM from the target host's available CPU,
     memory, and PostgreSQL connection budget; bootstrap the first owner and
     encrypted PMTA relay source IP settings; configure Nginx/TLS and schedule.
  9. Stage the reviewed repository PMTA and selected-service assets into private shared storage,
     then preserve owner-only permissions across installs and deployments.
 10. Enable UFW rules and a protected daily PostgreSQL dump (14-day retention).

Existing application and database data are never deleted or overwritten.
EOF
}

case "${1:-}" in
    --worker-sizing)
        [[ "$#" -eq 4 ]] || fail 'Use --worker-sizing CPU RAM_MiB PG_MAX_CONNECTIONS to calculate production queue counts.'
        read -r TOTAL_QUEUE_WORKERS HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES \
            CAMPAIGN_SEND_MAX_PROCESSES CAMPAIGN_TRACKING_MAX_PROCESSES \
            SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES DROP_SUPPRESSION_MAX_PROCESSES \
            < <(size_horizon_workers "$2" "$3" "$4")
        PHP_FPM_MAX_CHILDREN="$(size_php_fpm_workers "$2" "$3" "$4")"
        printf 'Total queue workers: %s\nDefault: %s\nAudience imports: %s\nCampaign/Warmup sends: %s\nTracking: %s\nSPF scans: %s\nSPF comparisons: %s\nSuppression: %s\nPHP-FPM requests: %s\n' \
            "$TOTAL_QUEUE_WORKERS" "$HORIZON_MAX_PROCESSES" "$AUDIENCE_IMPORT_MAX_PROCESSES" \
            "$CAMPAIGN_SEND_MAX_PROCESSES" "$CAMPAIGN_TRACKING_MAX_PROCESSES" \
            "$SPF_SCAN_COORDINATOR_PROCESSES" "$SPF_COMPARE_MAX_PROCESSES" \
            "$DROP_SUPPRESSION_MAX_PROCESSES" "$PHP_FPM_MAX_CHILDREN"
        exit 0
        ;;
    --help|-h) usage; exit 0 ;;
    --plan) [[ "$#" -eq 1 ]] || fail 'Use --plan without additional arguments.'; plan; exit 0 ;;
    --deploy-plan) [[ "$#" -eq 1 ]] || fail 'Use --deploy-plan without additional arguments.'; deployment_plan; exit 0 ;;
    --deploy) [[ "$#" -le 2 ]] || fail 'Use --deploy [BRANCH].'; deploy_release "$@"; exit 0 ;;
    --configure-install-assets) [[ "$#" -le 2 ]] || fail 'Use --configure-install-assets [SOURCE_DIR].'; configure_install_assets "$@"; exit 0 ;;
    --resume-initial-install) [[ "$#" -le 2 ]] || fail 'Use --resume-initial-install [BRANCH].'; resume_initial_install "$@"; exit 0 ;;
    "") ;;
    *) usage >&2; exit 2 ;;
esac

[[ "${EUID}" -eq 0 ]] || fail 'Run as root, for example: sudo bash install-ubuntu-26.sh.'
[[ -r /etc/os-release ]] || fail 'Cannot identify the operating system.'
# shellcheck disable=SC1091
. /etc/os-release
[[ "${ID:-}" == ubuntu && "${VERSION_ID:-}" == 26.04 ]] || fail 'This installer supports Ubuntu 26.04 LTS only.'
case "$(dpkg --print-architecture)" in
    amd64|arm64) ;;
    *) fail 'Ubuntu 26.04 amd64 or arm64 is required.' ;;
esac
TARGET_CPU_COUNT="$(detect_cgroup_cpu_count "$(nproc)")"
TARGET_MEMORY_MIB="$(awk '$1 == "MemTotal:" { print int($2 / 1024); exit }' /proc/meminfo)"
[[ "$TARGET_MEMORY_MIB" =~ ^[0-9]+$ ]] || fail 'Cannot determine target host memory.'
TARGET_MEMORY_MIB="$(detect_cgroup_memory_mib "$TARGET_MEMORY_MIB")"
# A fresh Ubuntu PostgreSQL cluster starts with max_connections=100; the
# installed server value is read and checked again before writing .env.
read -r PREVIEW_QUEUE_WORKERS PREVIEW_HORIZON_WORKERS PREVIEW_IMPORT_WORKERS \
    PREVIEW_CAMPAIGN_WORKERS PREVIEW_TRACKING_WORKERS PREVIEW_SPF_SCAN_WORKERS \
    PREVIEW_SPF_COMPARE_WORKERS PREVIEW_SUPPRESSION_WORKERS \
    < <(size_horizon_workers "$TARGET_CPU_COUNT" "$TARGET_MEMORY_MIB" 100)
PREVIEW_PHP_FPM_CHILDREN="$(size_php_fpm_workers "$TARGET_CPU_COUNT" "$TARGET_MEMORY_MIB" 100)"
info "Target sizing preview: ${TARGET_CPU_COUNT} effective CPU(s), ${TARGET_MEMORY_MIB} MiB RAM; up to ${PREVIEW_QUEUE_WORKERS} queue workers across default ${PREVIEW_HORIZON_WORKERS}, imports ${PREVIEW_IMPORT_WORKERS}, Campaign/Warmup ${PREVIEW_CAMPAIGN_WORKERS}, tracking ${PREVIEW_TRACKING_WORKERS}, SPF ${PREVIEW_SPF_SCAN_WORKERS}/${PREVIEW_SPF_COMPARE_WORKERS}, suppression ${PREVIEW_SUPPRESSION_WORKERS}, plus ${PREVIEW_PHP_FPM_CHILDREN} PHP-FPM workers."
[[ -t 0 ]] || fail 'Run from an interactive terminal so secrets can be entered safely.'
# Never accept a database password from the environment or a command line.
# The installer requires a fresh, interactive secret entry on every run.
unset DB_PASSWORD

for path in \
    "$APP_ROOT" "$ENV_ROOT" "$BACKUP_ROOT" \
    /etc/nginx/sites-available/alphalink \
    /etc/php/8.5/fpm/pool.d/zz-alphalink-env.conf \
    /etc/php/8.5/fpm/conf.d/99-alphalink.ini \
    /etc/systemd/system/alphalink-queue.service \
    /etc/systemd/system/alphalink-horizon.service \
    /etc/systemd/system/alphalink-drop-suppression.service \
    /etc/systemd/system/alphalink-schedule.service \
    /etc/systemd/system/alphalink-schedule.timer \
    /etc/systemd/system/alphalink-db-backup.service \
    /etc/systemd/system/alphalink-db-backup.timer; do
    [[ ! -e "$path" && ! -L "$path" ]] || fail "Refusing to overwrite existing path: $path"
done

REPOSITORY_INPUT="${GITHUB_REPO:-injo007/AlphaLink}"
if [[ "$REPOSITORY_INPUT" =~ ^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)(\.git)?$ ]]; then
    REPOSITORY="https://github.com/${BASH_REMATCH[1]}/${BASH_REMATCH[2]%.git}.git"
elif [[ "$REPOSITORY_INPUT" =~ ^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)(\.git)?/?$ ]]; then
    REPOSITORY="https://github.com/${BASH_REMATCH[1]}/${BASH_REMATCH[2]%.git}.git"
else
    fail 'Repository must be a GitHub owner/repo slug or an HTTPS GitHub URL without embedded credentials.'
fi

BRANCH="${GITHUB_BRANCH:-master}"
[[ "$BRANCH" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ && "$BRANCH" != *..* && "$BRANCH" != */ ]] || fail 'The requested branch name is invalid.'

APP_DOMAIN="${ALPHALINK_DOMAIN:-}"
if [[ -z "$APP_DOMAIN" ]]; then
    read -r -p 'Application hostname (DNS A/AAAA must point to this server): ' APP_DOMAIN
fi
APP_DOMAIN="${APP_DOMAIN,,}"
[[ "$APP_DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail 'Enter a fully qualified DNS hostname, such as app.example.com.'

ACME_EMAIL="${ACME_EMAIL:-}"
if [[ -z "$ACME_EMAIL" ]]; then
    read -r -p "Let's Encrypt contact email: " ACME_EMAIL
fi
[[ "$ACME_EMAIL" == *@*.* && "$ACME_EMAIL" != *[[:space:]]* ]] || fail 'Enter a valid certificate contact email.'

OWNER_NAME="${ALPHALINK_OWNER_NAME:-}"
if [[ -z "$OWNER_NAME" ]]; then
    read -r -p 'Initial owner name: ' OWNER_NAME
fi
[[ -n "$OWNER_NAME" ]] || fail 'The first owner name is required.'

OWNER_EMAIL="${ALPHALINK_OWNER_EMAIL:-}"
if [[ -z "$OWNER_EMAIL" ]]; then
    read -r -p 'Initial owner email: ' OWNER_EMAIL
fi
[[ ${#OWNER_EMAIL} -le 254 && "$OWNER_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$ ]] || fail 'Enter a valid first owner email address.'

WORKSPACE_NAME="${ALPHALINK_WORKSPACE_NAME:-}"
if [[ -z "$WORKSPACE_NAME" ]]; then
    read -r -p 'Initial workspace name: ' WORKSPACE_NAME
fi
[[ -n "$WORKSPACE_NAME" ]] || fail 'The first workspace name is required.'

SSH_PORT="${ALPHALINK_SSH_PORT:-}"
if [[ -z "$SSH_PORT" ]]; then
    DETECTED_SSH_PORT=22
    if command -v sshd >/dev/null 2>&1; then
        DETECTED_SSH_PORT="$(sshd -T 2>/dev/null | awk '$1 == "port" { print $2; exit }' || true)"
        DETECTED_SSH_PORT="${DETECTED_SSH_PORT:-22}"
    fi
    read -r -p "SSH port to preserve in UFW rules [${DETECTED_SSH_PORT}]: " SSH_PORT
    SSH_PORT="${SSH_PORT:-$DETECTED_SSH_PORT}"
fi
[[ "$SSH_PORT" =~ ^[0-9]{1,5}$ ]] && (( SSH_PORT > 0 && SSH_PORT < 65536 )) || fail 'SSH port must be in the range 1-65535.'

INSTALL_ASSETS_SOURCE="${ALPHALINK_INSTALL_ASSETS_SOURCE:-}"
if [[ -z "$INSTALL_ASSETS_SOURCE" ]]; then
    if [[ -d /root/install-assets && ! -L /root/install-assets ]]; then
        INSTALL_ASSETS_SOURCE=/root/install-assets
        info 'Detected the uploaded private AlphaLink asset bundle at /root/install-assets.'
    elif [[ -d "${INSTALLER_DIRECTORY}/install-assets" && ! -L "${INSTALLER_DIRECTORY}/install-assets" ]]; then
        INSTALL_ASSETS_SOURCE="${INSTALLER_DIRECTORY}/install-assets"
        info 'Detected the repository-bundled reviewed AlphaLink installation assets.'
    else
        read -r -p 'Private AlphaLink installation asset directory (absolute path, or SKIP for app-only setup): ' INSTALL_ASSETS_SOURCE
    fi
fi
if [[ "${INSTALL_ASSETS_SOURCE,,}" == skip ]]; then
    INSTALL_ASSETS_SOURCE=''
    info 'Continuing without PMTA assets by explicit request; PMTA server installation remains unavailable until the reviewed private bundle is staged.'
elif [[ -n "$INSTALL_ASSETS_SOURCE" ]]; then
    INSTALL_ASSETS_SOURCE="$(validate_install_assets_source "$INSTALL_ASSETS_SOURCE")"
else
    fail 'A private PMTA bundle is required for a PMTA-ready install. Upload it to /root/install-assets or enter SKIP to install AlphaLink without PMTA deployment.'
fi

PMTA_PROXY_HOST="${ALPHALINK_PMTA_RELAY_PROXY_HOST:-${ALPHALINK_INSTALL_PROXY_HOST:-${Proxy_HOST:-37.27.184.206}}}"
PMTA_PROXY_PORT="${ALPHALINK_PMTA_RELAY_PROXY_PORT:-${ALPHALINK_INSTALL_PROXY_PORT:-${Proxy_PORT:-8977}}}"
PMTA_PROXY_USERNAME="${ALPHALINK_PMTA_RELAY_PROXY_USERNAME:-${ALPHALINK_INSTALL_PROXY_USERNAME:-${Proxy_USERNAME:-}}}"
PMTA_PROXY_PASSWORD="${ALPHALINK_PMTA_RELAY_PROXY_PASSWORD:-${ALPHALINK_INSTALL_PROXY_PASSWORD:-${Proxy_PASSWORD:-}}}"
PMTA_RELAY_SOURCE_IPS="${ALPHALINK_PMTA_RELAY_SOURCE_IPS:-${ALPHALINK_INSTALL_PMTA_RELAY_IPS:-}}"
PMTA_RELAY_SOURCE_IPS_AUTO_MANAGED=0
if [[ -n "$INSTALL_ASSETS_SOURCE" ]]; then
    if [[ -z "${ALPHALINK_PMTA_RELAY_PROXY_HOST:-${ALPHALINK_INSTALL_PROXY_HOST:-${Proxy_HOST:-}}}" ]]; then
        read -r -p "PMTA HTTP relay proxy IPv4 [${PMTA_PROXY_HOST}]: " entered_proxy_host
        PMTA_PROXY_HOST="${entered_proxy_host:-$PMTA_PROXY_HOST}"
    fi
    valid_ipv4_address "$PMTA_PROXY_HOST" || fail 'The PMTA HTTP relay proxy host must be a valid IPv4 address.'
    if [[ -z "${ALPHALINK_PMTA_RELAY_PROXY_PORT:-${ALPHALINK_INSTALL_PROXY_PORT:-${Proxy_PORT:-}}}" ]]; then
        read -r -p "PMTA HTTP relay proxy port [${PMTA_PROXY_PORT}]: " entered_proxy_port
        PMTA_PROXY_PORT="${entered_proxy_port:-$PMTA_PROXY_PORT}"
    fi
    [[ "$PMTA_PROXY_PORT" =~ ^[0-9]{1,5}$ ]] || fail 'The PMTA HTTP relay proxy port must be a valid TCP port.'
    PMTA_PROXY_PORT_NUMBER=$((10#$PMTA_PROXY_PORT))
    (( PMTA_PROXY_PORT_NUMBER >= 1 && PMTA_PROXY_PORT_NUMBER <= 65535 )) || fail 'The PMTA HTTP relay proxy port must be between 1 and 65535.'
    PMTA_PROXY_PORT="$PMTA_PROXY_PORT_NUMBER"
    if [[ -z "${ALPHALINK_PMTA_RELAY_PROXY_USERNAME:-${ALPHALINK_INSTALL_PROXY_USERNAME:-${Proxy_USERNAME:-}}}" ]]; then
        read -r -p 'PMTA HTTP relay proxy username: ' PMTA_PROXY_USERNAME
    fi
    [[ -n "$PMTA_PROXY_USERNAME" ]] || fail 'A PMTA relay proxy username is required for this installation.'
    [[ "$PMTA_PROXY_USERNAME" != *:* ]] || fail 'Proxy usernames cannot contain a colon.'
    if [[ -n "$PMTA_PROXY_USERNAME" && -z "$PMTA_PROXY_PASSWORD" ]]; then
        read -r -s -p 'PMTA HTTP relay proxy password (hidden): ' PMTA_PROXY_PASSWORD
        printf '\n'
    fi
    [[ -n "$PMTA_PROXY_PASSWORD" ]] || fail 'A PMTA HTTP relay proxy password is required for this installation.'
    (( ${#PMTA_PROXY_USERNAME} <= 255 && ${#PMTA_PROXY_PASSWORD} <= 4096 )) || fail 'The PMTA HTTP relay proxy credentials exceed their supported lengths.'
    dotenv_quote "$PMTA_PROXY_USERNAME" >/dev/null || fail 'Proxy credentials must not contain line breaks.'
    dotenv_quote "$PMTA_PROXY_PASSWORD" >/dev/null || fail 'Proxy credentials must not contain line breaks.'
    if [[ -n "$PMTA_RELAY_SOURCE_IPS" ]]; then
        PMTA_RELAY_SOURCE_IPS="${PMTA_RELAY_SOURCE_IPS//[[:space:]]/}"
        validate_pmta_relay_ipv4_list "$PMTA_RELAY_SOURCE_IPS" \
            || fail 'Enter one or more stable, public IPv4 egress addresses; private, reserved, and IPv6 addresses are not accepted.'
    fi
else
    if [[ -z "${ALPHALINK_PMTA_RELAY_PROXY_HOST:-${ALPHALINK_INSTALL_PROXY_HOST:-${Proxy_HOST:-}}}" ]]; then
        PMTA_PROXY_HOST=''
        PMTA_PROXY_PORT=''
    fi
    PMTA_RELAY_SOURCE_IPS=''
fi

GITHUB_TOKEN="${GITHUB_TOKEN:-}"
if [[ -z "$GITHUB_TOKEN" ]]; then
    read -r -s -p 'GitHub token (leave blank for a public repository): ' GITHUB_TOKEN
    printf '\n'
fi
export -n GITHUB_TOKEN 2>/dev/null || true

CLOUD_SHELL_CLIENT_ID="${CLOUD_SHELL_CLIENT_ID:-}"
CLOUD_SHELL_CLIENT_SECRET="${CLOUD_SHELL_CLIENT_SECRET:-}"
if [[ -z "$CLOUD_SHELL_CLIENT_ID" ]]; then
    read -r -p 'Google Cloud Shell OAuth Client ID (leave blank to configure later): ' CLOUD_SHELL_CLIENT_ID
fi
if [[ -n "$CLOUD_SHELL_CLIENT_ID" && -z "$CLOUD_SHELL_CLIENT_SECRET" ]]; then
    read -r -s -p 'Google Cloud Shell OAuth Client Secret (hidden): ' CLOUD_SHELL_CLIENT_SECRET
    printf '\n'
fi
CLOUD_SHELL_ENABLED_VALUE='false'
if [[ -n "$CLOUD_SHELL_CLIENT_ID" && -n "$CLOUD_SHELL_CLIENT_SECRET" ]]; then
    CLOUD_SHELL_ENABLED_VALUE='true'
fi

read -r -s -p 'New PostgreSQL password (hidden; 32+ letters, numbers, _ or -): ' DB_PASSWORD
printf '\n'
[[ "$DB_PASSWORD" =~ ^[A-Za-z0-9_-]{32,}$ ]] || fail 'Use a PostgreSQL password with at least 32 characters, limited to letters, numbers, underscore, and hyphen.'
DB_PASSWORD_CONFIRM=''
read -r -s -p 'Confirm PostgreSQL password: ' DB_PASSWORD_CONFIRM
printf '\n'
[[ "$DB_PASSWORD" == "$DB_PASSWORD_CONFIRM" ]] || fail 'The PostgreSQL passwords did not match.'
unset DB_PASSWORD_CONFIRM

printf '\nRepository: %s\nBranch: %s\nApplication: https://%s\n' \
    "${REPOSITORY#https://github.com/}" "$BRANCH" "$APP_DOMAIN"
if [[ -n "$INSTALL_ASSETS_SOURCE" ]]; then
    printf 'Private installation assets will be copied to %s with owner-only permissions.\n' "$INSTALL_ASSETS_ROOT"
fi
printf 'PMTA relay source IPv4 address(es) will be encrypted in the initial workspace settings.\n'
printf 'A new PostgreSQL database will be created; SSH port %s, HTTP, and HTTPS will be allowed by UFW.\n' "$SSH_PORT"
read -r -p 'Continue with the Ubuntu package and application installation? [y/N] ' CONFIRM_INSTALL
[[ "$CONFIRM_INSTALL" =~ ^[Yy]([Ee][Ss])?$ ]] || fail 'Installation canceled before system changes.'

info 'Enabling Ubuntu universe packages and installing deployment dependencies...'
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends software-properties-common
add-apt-repository -y universe >/dev/null
apt-get update
apt-get install -y --no-install-recommends \
    ca-certificates certbot composer curl git nginx openssl postgresql-18 postgresql-client-18 sudo \
    python3-certbot-nginx ufw unzip valkey-server valkey-tools \
    nodejs npm \
    "php${PHP_VERSION}-bcmath" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-mbstring" \
    "php${PHP_VERSION}-pgsql" "php${PHP_VERSION}-redis" "php${PHP_VERSION}-xml" \
    "php${PHP_VERSION}-zip"

php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);' || fail 'Ubuntu PHP 8.5 CLI was not installed.'
php -r '$extensions = ["bcmath", "curl", "dom", "mbstring", "openssl", "pcntl", "pdo_pgsql", "posix", "redis", "xml", "xmlwriter", "zip"]; foreach ($extensions as $extension) { if (! extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: {$extension}\n"); exit(1); } }' || fail 'One or more required PHP extensions are unavailable.'
node -e 'process.exit(Number(process.versions.node.split(".")[0]) >= 22 ? 0 : 1)' || fail 'Node.js 22 or newer is required to build the frontend.'
composer --version --no-ansi | head -n 1

if [[ -n "$INSTALL_ASSETS_SOURCE" && -z "$PMTA_RELAY_SOURCE_IPS" ]]; then
    if PMTA_RELAY_SOURCE_IPS="$(detect_proxy_ipv4_egress "$PMTA_PROXY_HOST" "$PMTA_PROXY_PORT" "$PMTA_PROXY_USERNAME" "$PMTA_PROXY_PASSWORD")"; then
        PMTA_RELAY_SOURCE_IPS_AUTO_MANAGED=1
        info 'Verified public egress through the configured PMTA relay proxy.'
    else
        read -r -p 'Could not verify the relay automatically. Enter its stable public IPv4 egress address(es): ' PMTA_RELAY_SOURCE_IPS
    fi
fi
if [[ -n "$INSTALL_ASSETS_SOURCE" ]]; then
    PMTA_RELAY_SOURCE_IPS="${PMTA_RELAY_SOURCE_IPS//[[:space:]]/}"
    validate_pmta_relay_ipv4_list "$PMTA_RELAY_SOURCE_IPS" \
        || fail 'Enter one or more stable, public IPv4 egress addresses; private, reserved, and IPv6 addresses are not accepted.'
fi

systemctl enable --now postgresql valkey-server php8.5-fpm nginx
pg_isready -q || fail 'PostgreSQL did not become ready.'
[[ "$(valkey-cli ping 2>/dev/null)" == PONG ]] || fail 'Valkey did not answer its Redis-compatible health check.'

PSQL=/usr/lib/postgresql/18/bin/psql
TARGET_CPU_COUNT="$(detect_cgroup_cpu_count "$(nproc)")"
TARGET_MEMORY_MIB="$(awk '$1 == "MemTotal:" { print int($2 / 1024); exit }' /proc/meminfo)"
[[ "$TARGET_MEMORY_MIB" =~ ^[0-9]+$ ]] || fail 'Cannot determine target host memory.'
TARGET_MEMORY_MIB="$(detect_cgroup_memory_mib "$TARGET_MEMORY_MIB")"
POSTGRES_MAX_CONNECTIONS="$(runuser -u postgres -- "$PSQL" -tAc 'SHOW max_connections' | tr -d '[:space:]')"
read -r TOTAL_QUEUE_WORKERS HORIZON_MAX_PROCESSES AUDIENCE_IMPORT_MAX_PROCESSES \
    CAMPAIGN_SEND_MAX_PROCESSES CAMPAIGN_TRACKING_MAX_PROCESSES \
    SPF_SCAN_COORDINATOR_PROCESSES SPF_COMPARE_MAX_PROCESSES DROP_SUPPRESSION_MAX_PROCESSES \
    < <(size_horizon_workers "$TARGET_CPU_COUNT" "$TARGET_MEMORY_MIB" "$POSTGRES_MAX_CONNECTIONS")
PHP_FPM_MAX_CHILDREN="$(size_php_fpm_workers "$TARGET_CPU_COUNT" "$TARGET_MEMORY_MIB" "$POSTGRES_MAX_CONNECTIONS")"
info "Target sizing: ${TARGET_CPU_COUNT} effective CPU(s), ${TARGET_MEMORY_MIB} MiB RAM, PostgreSQL max_connections=${POSTGRES_MAX_CONNECTIONS}; ${TOTAL_QUEUE_WORKERS} queue workers (default ${HORIZON_MAX_PROCESSES}, imports ${AUDIENCE_IMPORT_MAX_PROCESSES}, Campaign/Warmup ${CAMPAIGN_SEND_MAX_PROCESSES}, tracking ${CAMPAIGN_TRACKING_MAX_PROCESSES}, SPF ${SPF_SCAN_COORDINATOR_PROCESSES}/${SPF_COMPARE_MAX_PROCESSES}, suppression ${DROP_SUPPRESSION_MAX_PROCESSES}) and ${PHP_FPM_MAX_CHILDREN} PHP-FPM request workers."

info "Cloning ${REPOSITORY#https://github.com/} (${BRANCH})..."
install -d -o root -g www-data -m 0750 "$APP_ROOT" "$RELEASES_ROOT" "$SHARED_ROOT"
SOURCE_STAGING_DIR="${APP_ROOT}/.source-stage-$$"
clone_repository "$REPOSITORY" "$BRANCH" "$SOURCE_STAGING_DIR" "$GITHUB_TOKEN"
unset GITHUB_TOKEN
RELEASE_SHA="$(git -C "$SOURCE_STAGING_DIR" rev-parse HEAD)"
RELEASE_PATH="${RELEASES_ROOT}/${RELEASE_SHA}"
[[ ! -e "$RELEASE_PATH" ]] || fail "Initial release ${RELEASE_SHA} already exists."
INSTALL_STAGING_DIR="${RELEASES_ROOT}/.install-stage-$$"
mkdir -m 0750 "$INSTALL_STAGING_DIR"
git -C "$SOURCE_STAGING_DIR" archive --format=tar "$RELEASE_SHA" | tar -xf - -C "$INSTALL_STAGING_DIR"
mv -- "$SOURCE_STAGING_DIR" "$SOURCE_ROOT"
SOURCE_STAGING_DIR=''
mv -- "$INSTALL_STAGING_DIR" "$RELEASE_PATH"
INSTALL_STAGING_DIR=''
RELEASE_API_ROOT="${RELEASE_PATH}/apps/api"

[[ -f "$RELEASE_API_ROOT/artisan" && -f "$RELEASE_API_ROOT/composer.lock" && -f "$RELEASE_API_ROOT/package-lock.json" ]] || fail 'The selected branch is missing Laravel or a committed frontend lockfile.'
git -C "$SOURCE_ROOT" check-ref-format --branch "$BRANCH" >/dev/null || fail 'The selected branch name is not valid.'

info 'Creating a new, private PostgreSQL database and application environment...'
ROLE_EXISTS="$(runuser -u postgres -- "$PSQL" -tAc "SELECT 1 FROM pg_roles WHERE rolname = '${DB_USER}'" | tr -d '[:space:]')"
DATABASE_EXISTS="$(runuser -u postgres -- "$PSQL" -tAc "SELECT 1 FROM pg_database WHERE datname = '${DB_NAME}'" | tr -d '[:space:]')"
[[ "$ROLE_EXISTS" != 1 && "$DATABASE_EXISTS" != 1 ]] || fail 'PostgreSQL role or database already exists; refusing to reuse or replace it.'

DB_SETUP_FILE="$(mktemp /run/alphalink-pg-setup.XXXXXX)"
chown postgres:postgres "$DB_SETUP_FILE"
chmod 0600 "$DB_SETUP_FILE"
cat > "$DB_SETUP_FILE" <<SQL
\\set db_user ${DB_USER}
\\set db_name ${DB_NAME}
\\set db_password ${DB_PASSWORD}
CREATE ROLE :"db_user" LOGIN PASSWORD :'db_password' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"db_name" OWNER :"db_user" ENCODING 'UTF8' TEMPLATE template0;
SQL
if ! runuser -u postgres -- "$PSQL" --set ON_ERROR_STOP=1 --file "$DB_SETUP_FILE" >/dev/null; then
    rm -f -- "$DB_SETUP_FILE"
    fail 'PostgreSQL role/database creation failed; nothing existing was changed.'
fi
rm -f -- "$DB_SETUP_FILE"

install -d -o root -g www-data -m 0750 "$ENV_ROOT"
printf '%s\n' "$BRANCH" > "$ENV_ROOT/deploy-branch"
chown root:root "$ENV_ROOT/deploy-branch"
chmod 0600 "$ENV_ROOT/deploy-branch"
install -d -o www-data -g www-data -m 2770 \
    "$SHARED_ROOT/storage/app/public" \
    "$SHARED_ROOT/storage/framework/cache/data" "$SHARED_ROOT/storage/framework/sessions" \
    "$SHARED_ROOT/storage/framework/views" "$SHARED_ROOT/storage/logs" \
    "$RELEASE_API_ROOT/bootstrap/cache"
install -d -o www-data -g www-data -m 0700 "$SHARED_ROOT/storage/app/private"
install -d -o www-data -g www-data -m 0700 "$INSTALL_ASSETS_ROOT"
if [[ -n "$INSTALL_ASSETS_SOURCE" ]]; then
    stage_private_install_assets "$INSTALL_ASSETS_SOURCE"
    reconcile_repository_install_assets "$SOURCE_ROOT" "$RELEASE_SHA"
fi
rm -rf -- "$RELEASE_API_ROOT/storage"
ln -s "$SHARED_ROOT/storage" "$RELEASE_API_ROOT/storage"
APP_KEY="base64:$(openssl rand -base64 32 | tr -d '\n')"
CONTACT_LOOKUP_KEY="$(openssl rand -hex 32)"
cat > "$ENV_ROOT/.env" <<ENVFILE
APP_NAME=AlphaLink
APP_ENV=production
APP_KEY="${APP_KEY}"
APP_DEBUG=false
APP_URL=https://${APP_DOMAIN}
ALPHALINK_SINGLE_INSTALL_EXECUTION_ENABLED=true
ALPHALINK_INSTALL_EXECUTION_ENABLED=true
ALPHALINK_REINSTALL_EXECUTION_ENABLED=true
ALPHALINK_PMTA_RELAY_PROXY_HOST=$(dotenv_quote "$PMTA_PROXY_HOST")
ALPHALINK_PMTA_RELAY_PROXY_PORT=${PMTA_PROXY_PORT}
ALPHALINK_PMTA_RELAY_PROXY_USERNAME=$(dotenv_quote "$PMTA_PROXY_USERNAME")
ALPHALINK_PMTA_RELAY_PROXY_PASSWORD=$(dotenv_quote "$PMTA_PROXY_PASSWORD")
ALPHALINK_INSTALL_PMTA_RELAY_IPS=$(dotenv_quote "$PMTA_RELAY_SOURCE_IPS")
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=warning
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=${DB_NAME}
DB_USERNAME=${DB_USER}
DB_PASSWORD=${DB_PASSWORD}
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=redis
CACHE_STORE=redis
CONTACT_LOOKUP_KEY=${CONTACT_LOOKUP_KEY}
CONTACT_LOOKUP_KEY_VERSION=1
ALPHALINK_INSTALL_ASSETS_DIRECTORY=${INSTALL_ASSETS_ROOT}
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
MAIL_MAILER=log
MAIL_FROM_ADDRESS=notifications@${APP_DOMAIN}
MAIL_FROM_NAME=AlphaLink
HORIZON_AUTHORIZED_EMAILS="${OWNER_EMAIL}"
HORIZON_MAX_PROCESSES=${HORIZON_MAX_PROCESSES}
AUDIENCE_IMPORT_MAX_PROCESSES=${AUDIENCE_IMPORT_MAX_PROCESSES}
CAMPAIGN_SEND_MAX_PROCESSES=${CAMPAIGN_SEND_MAX_PROCESSES}
CAMPAIGN_TRACKING_MAX_PROCESSES=${CAMPAIGN_TRACKING_MAX_PROCESSES}
SPF_SCAN_COORDINATOR_PROCESSES=${SPF_SCAN_COORDINATOR_PROCESSES}
SPF_COMPARE_MAX_PROCESSES=${SPF_COMPARE_MAX_PROCESSES}
DROP_SUPPRESSION_MAX_PROCESSES=${DROP_SUPPRESSION_MAX_PROCESSES}
GOOGLE_CS_ENABLED=${CLOUD_SHELL_ENABLED_VALUE}
GOOGLE_CS_DIRECT_SEND_ENABLED=true
GOOGLE_CS_CLIENT_ID=$(dotenv_quote "$CLOUD_SHELL_CLIENT_ID")
GOOGLE_CS_CLIENT_SECRET=$(dotenv_quote "$CLOUD_SHELL_CLIENT_SECRET")
GOOGLE_CS_REDIRECT_URI=https://${APP_DOMAIN}/auth/google/cloudshell/callback
ENVFILE
unset DB_PASSWORD APP_KEY CONTACT_LOOKUP_KEY CLOUD_SHELL_CLIENT_SECRET
chown root:www-data "$ENV_ROOT/.env"
chmod 0640 "$ENV_ROOT/.env"

info 'Installing locked PHP and frontend dependencies...'
cd "$RELEASE_API_ROOT"
ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
    composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
ALPHALINK_ENV_DIR="$ENV_ROOT" COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 \
    composer check-platform-reqs --no-dev --no-interaction
npm ci --include=optional --no-audit --no-fund
verify_frontend_native_binding
build_frontend_assets
[[ -s public/build/manifest.json ]] || fail 'Vite did not produce the asset manifest.'
rm -rf -- node_modules

# The installer's restrictive umask keeps transient secrets private. Normalize
# cloned/built code permissions so PHP-FPM and Nginx can read it, while only
# Laravel's runtime directories remain writable by www-data.
normalize_release_permissions "$RELEASE_PATH"
normalize_shared_storage_permissions
install -d -o www-data -g www-data -m 0700 \
    "$SHARED_ROOT/storage/app/private" \
    "$SHARED_ROOT/storage/framework/uploads" \
    "$SHARED_ROOT/storage/framework/tmp" \
    "$SHARED_ROOT/storage/framework/nginx-body"

info 'Preflighting Laravel route serialization before applying migrations...'
runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php \
    "$RELEASE_API_ROOT/artisan" route:cache

info 'Applying the fresh PostgreSQL migrations...'
atomic_switch_release "$RELEASE_PATH"
runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php artisan migrate --force --no-interaction
ALPHALINK_ENV_DIR="$ENV_ROOT" php artisan storage:link

info 'Creating the initial owner and workspace...'
BOOTSTRAP_OWNER_ARGS=(
    "--name=$OWNER_NAME"
    "--email=$OWNER_EMAIL"
    "--workspace=$WORKSPACE_NAME"
    "--pmta-relay-ips=$PMTA_RELAY_SOURCE_IPS"
)
if (( PMTA_RELAY_SOURCE_IPS_AUTO_MANAGED == 1 )); then
    BOOTSTRAP_OWNER_ARGS+=(--pmta-relay-ips-auto-managed)
fi
runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php artisan alphalink:bootstrap-owner "${BOOTSTRAP_OWNER_ARGS[@]}"

info 'Configuring PHP-FPM, Nginx, Horizon, and scheduler...'
configure_php_fpm_pool_capacity
cat > "/etc/php/${PHP_VERSION}/fpm/conf.d/99-alphalink.ini" <<PHPINI
expose_php=Off
; Arbitrarily large authenticated imports are staged to private disk and parsed by Horizon in chunks.
upload_max_filesize=0
post_max_size=0
upload_tmp_dir=${SHARED_ROOT}/storage/framework/uploads
sys_temp_dir=${SHARED_ROOT}/storage/framework/tmp
max_execution_time=0
max_input_time=0
# PHP interprets 0 as accepting zero variables; use its largest supported value instead.
max_input_vars=2147483647
memory_limit=512M
PHPINI

cat > /etc/nginx/sites-available/alphalink <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name ${APP_DOMAIN};
    root ${API_ROOT}/public;
    index index.php;
    server_tokens off;
    client_max_body_size 0;
    client_body_temp_path ${SHARED_ROOT}/storage/framework/nginx-body 1 2;
    client_body_timeout 3600s;

    charset utf-8;
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt { access_log off; log_not_found off; }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php${PHP_VERSION}-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_param ALPHALINK_ENV_DIR ${ENV_ROOT};
        fastcgi_send_timeout 3600s;
        fastcgi_read_timeout 3600s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known).* { deny all; }
    location ~* \.(?:css|js|png|jpg|jpeg|gif|ico|svg|woff2?)\$ {
        expires 7d;
        add_header Cache-Control "public";
        try_files \$uri =404;
    }
}
NGINX
ln -s /etc/nginx/sites-available/alphalink /etc/nginx/sites-enabled/alphalink

cat > /etc/systemd/system/alphalink-horizon.service <<UNIT
[Unit]
Description=AlphaLink Horizon Redis queue supervisor
After=network.target postgresql.service valkey-server.service
Wants=postgresql.service valkey-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${API_ROOT}
Environment=ALPHALINK_ENV_DIR=${ENV_ROOT}
ExecStart=/usr/bin/php artisan horizon
ExecReload=/usr/bin/php artisan horizon:terminate
Restart=always
RestartSec=5
KillSignal=SIGTERM
KillMode=mixed
TimeoutStopSec=300

[Install]
WantedBy=multi-user.target
UNIT
write_suppression_worker_environment
install_queue_worker_pool "$API_ROOT"
configure_drop_suppression_service_unit
configure_scheduler_service_unit

install -d -o postgres -g postgres -m 0700 "$BACKUP_ROOT"
cat > /etc/systemd/system/alphalink-db-backup.service <<'UNIT'
[Unit]
Description=Create a protected AlphaLink PostgreSQL backup
After=postgresql.service

[Service]
Type=oneshot
User=postgres
Group=postgres
UMask=0077
ExecStartPre=/usr/bin/find /var/backups/alphalink -maxdepth 1 -type f -name alphalink-*.dump -mtime +14 -delete
ExecStart=/bin/bash -euc '/usr/lib/postgresql/18/bin/pg_dump --format=custom --dbname=alphalink --file="/var/backups/alphalink/alphalink-$(/usr/bin/date -u +%%Y%%m%%dT%%H%%M%%SZ).dump"'
ExecStartPost=/usr/bin/find /var/backups/alphalink -maxdepth 1 -type f -name alphalink-*.dump -mtime +14 -delete
UNIT
cat > /etc/systemd/system/alphalink-db-backup.timer <<'UNIT'
[Unit]
Description=Daily AlphaLink PostgreSQL backup

[Timer]
OnCalendar=*-*-* 02:15:00
Persistent=true
Unit=alphalink-db-backup.service

[Install]
WantedBy=timers.target
UNIT

normalize_shared_storage_permissions "$API_ROOT/bootstrap/cache"
find "$RELEASE_PATH" -type d -exec chmod 0750 {} +
find "$RELEASE_PATH" -type f -exec chmod 0640 {} +
chmod 0750 "$APP_ROOT" "$RELEASES_ROOT" "$SHARED_ROOT" "$API_ROOT"

runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php artisan optimize
normalize_release_bootstrap_cache_permissions "$API_ROOT/bootstrap/cache"
verify_install_execution_gates
nginx -t
systemctl daemon-reload
systemctl restart php8.5-fpm
systemctl enable --now alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service alphalink-db-backup.timer
for service in php8.5-fpm alphalink-horizon.service alphalink-drop-suppression.service alphalink-schedule.service; do
    systemctl is-active --quiet "$service" || fail "Service did not become active: $service"
done
for attempt in {1..12}; do
    if HORIZON_STATUS="$(runuser -u www-data -- env ALPHALINK_ENV_DIR="$ENV_ROOT" php artisan horizon:status 2>&1)" && grep -qi 'running' <<< "$HORIZON_STATUS"; then
        break
    fi
    [[ "$attempt" -lt 12 ]] || fail 'Horizon did not report a running supervisor; inspect alphalink-horizon.service and Valkey.'
    sleep 2
done

ufw allow "${SSH_PORT}/tcp" comment 'Preserve AlphaLink server SSH access'
ufw allow 80/tcp comment 'AlphaLink HTTP and ACME challenge'
ufw allow 443/tcp comment 'AlphaLink HTTPS'
ufw --force enable
systemctl reload nginx

info 'Creating and verifying the first PostgreSQL backup...'
systemctl start alphalink-db-backup.service
find "$BACKUP_ROOT" -maxdepth 1 -type f -name 'alphalink-*.dump' -size +0c -print -quit | grep -q . || fail 'The PostgreSQL backup check did not produce a non-empty file.'

info 'Requesting the HTTPS certificate...'
certbot --nginx --non-interactive --agree-tos --redirect --email "$ACME_EMAIL" -d "$APP_DOMAIN"
restrict_app_https_ingress "$APP_DOMAIN"

info 'Verifying the application health endpoint...'
for attempt in {1..12}; do
    if curl --fail --silent --show-error --output /dev/null --resolve "${APP_DOMAIN}:443:127.0.0.1" "https://${APP_DOMAIN}/up"; then
        break
    fi
    [[ "$attempt" -lt 12 ]] || fail 'The HTTPS health check failed; inspect Nginx, TLS, PHP-FPM, and the application log.'
    sleep 5
done

info "AlphaLink installation completed at https://${APP_DOMAIN}."
info 'Database: PostgreSQL; cache and Horizon-managed default queue: local Valkey/Redis protocol.'
info 'The PostgreSQL-backed drop-suppression queue runs under its own systemd worker.'
info 'A protected local PostgreSQL backup is scheduled daily; local backups do not protect against server or disk loss.'
info 'Keep an encrypted off-host copy of /etc/alphalink/.env; its keys are required to read encrypted application data.'
info 'Campaign sending is not enabled by this installer; configure and verify separate mail transport before enabling it.'
