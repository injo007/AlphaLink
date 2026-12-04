<?php

namespace App\Services\Infrastructure;

/** Restores missing package-owned Nginx files while preserving AlphaLink and local proxy configuration. */
class AlphaLinkCentos9NginxRuntimeRepair
{
    public function command(): string
    {
        return 'dnf_log=$(mktemp /run/alphalink-nginx-dnf.XXXXXX 2>/dev/null || printf /tmp/alphalink-nginx-dnf.$$); '
            .'if ! rpm -q nginx >/dev/null 2>&1; then dnf -y install nginx >"$dnf_log" 2>&1 || true; fi; '
            .'if test -s /etc/nginx/mime.types && test -s /etc/nginx/nginx.conf; then rm -f "$dnf_log"; printf ALPHALINK_NGINX_RUNTIME_READY; '
            .'else repair_dir=$(mktemp -d /run/alphalink-nginx-repair.XXXXXX) || { rm -f "$dnf_log"; exit 1; }; '
            .'cp -a /etc/nginx/nginx.conf "$repair_dir/nginx.conf" 2>/dev/null || true; '
            .'cp -a /etc/nginx/conf.d "$repair_dir/conf.d" 2>/dev/null || true; '
            .'cp -a /etc/nginx/default.d "$repair_dir/default.d" 2>/dev/null || true; '
            .'restore_alphalink_nginx_config() { '
            .'if test -f "$repair_dir/nginx.conf"; then cp -a "$repair_dir/nginx.conf" /etc/nginx/nginx.conf; fi; '
            .'if test -d "$repair_dir/conf.d"; then mkdir -p /etc/nginx/conf.d && cp -a "$repair_dir/conf.d/." /etc/nginx/conf.d/; fi; '
            .'if test -d "$repair_dir/default.d"; then mkdir -p /etc/nginx/default.d && cp -a "$repair_dir/default.d/." /etc/nginx/default.d/; fi; '
            .'}; '
            .'emit_nginx_diag() { '
            .'mime_state=$(test -s /etc/nginx/mime.types && echo ok || (test -e /etc/nginx/mime.types && echo empty || echo missing)); '
            .'conf_state=$(test -s /etc/nginx/nginx.conf && echo ok || (test -e /etc/nginx/nginx.conf && echo empty || echo missing)); '
            .'rpm_state=$(rpm -q nginx 2>&1 | tr "\n" " " | sed "s/[[:space:]]*$//"); '
            .'dnf_tail=$(tail -n 6 "$dnf_log" 2>/dev/null | tr "\n" " " | sed "s/[[:space:]]\\+/ /g" | cut -c1-350); '
            .'printf "ALPHALINK_NGINX_DIAG_RPM=%s\nALPHALINK_NGINX_DIAG_FILES=mime.types:%s,nginx.conf:%s\nALPHALINK_NGINX_DIAG_DNF=%s\nALPHALINK_NGINX_RUNTIME_MISSING" "$rpm_state" "$mime_state" "$conf_state" "$dnf_tail"; '
            .'}; '
            .'reinstall_pkgs="nginx"; '
            .'rpm -q nginx-core >/dev/null 2>&1 && reinstall_pkgs="$reinstall_pkgs nginx-core"; '
            .'rpm -q nginx-filesystem >/dev/null 2>&1 && reinstall_pkgs="$reinstall_pkgs nginx-filesystem"; '
            .'if dnf -y reinstall $reinstall_pkgs >>"$dnf_log" 2>&1 && test -s /etc/nginx/mime.types; then '
            .'restore_alphalink_nginx_config; command -v restorecon >/dev/null 2>&1 && restorecon -RF /etc/nginx >/dev/null 2>&1 || true; '
            .'if test -s /etc/nginx/nginx.conf && test -s /etc/nginx/mime.types; then rm -rf "$repair_dir" "$dnf_log"; printf ALPHALINK_NGINX_RUNTIME_READY; else emit_nginx_diag; rm -rf "$repair_dir" "$dnf_log"; fi; '
            .'else restore_alphalink_nginx_config; emit_nginx_diag; rm -rf "$repair_dir" "$dnf_log"; fi; fi';
    }

    public function serviceRestartCommand(): string
    {
        return 'svc_log=$(mktemp /run/alphalink-nginx-svc.XXXXXX 2>/dev/null || printf /tmp/alphalink-nginx-svc.$$); '
            .'if nginx -t >"$svc_log" 2>&1 && systemctl restart nginx >>"$svc_log" 2>&1; then '
            .'rm -f "$svc_log"; printf ALPHALINK_NGINX_SERVICE_READY; '
            .'else journalctl -u nginx -n 6 --no-pager >>"$svc_log" 2>/dev/null || true; '
            .'svc_tail=$(tail -n 8 "$svc_log" 2>/dev/null | tr "\n" " " | sed "s/[[:space:]]\\+/ /g" | cut -c1-400); '
            .'rm -f "$svc_log"; printf "ALPHALINK_NGINX_DIAG_SVC=%s\nALPHALINK_NGINX_SERVICE_FAILED" "$svc_tail"; fi';
    }

    public function formatFailureMessage(string $baseMessage, mixed $commandOutput): string
    {
        if (! is_string($commandOutput) || trim($commandOutput) === '') {
            return $baseMessage.' [No SSH command output received.]';
        }

        $details = [];
        foreach ([
            'ALPHALINK_NGINX_DIAG_RPM' => 'rpm',
            'ALPHALINK_NGINX_DIAG_FILES' => 'files',
            'ALPHALINK_NGINX_DIAG_DNF' => 'dnf',
            'ALPHALINK_NGINX_DIAG_SVC' => 'nginx',
        ] as $marker => $label) {
            if (preg_match('/^'.preg_quote($marker, '/').'=(.*)$/m', $commandOutput, $matches) === 1) {
                $value = trim($matches[1]);
                if ($value !== '') {
                    $details[] = "{$label}: {$value}";
                }
            }
        }

        if ($details !== []) {
            return $baseMessage.' ['.implode('; ', $details).']';
        }

        $snippet = trim((string) preg_replace('/\s+/', ' ', $commandOutput));
        if (mb_strlen($snippet) > 350) {
            $snippet = mb_substr($snippet, 0, 347).'...';
        }

        return $baseMessage.' [output: '.$snippet.']';
    }
}
