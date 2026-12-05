<?php

namespace App\Services\Infrastructure;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Installs and configures the AlphaLink NP (No-PMTA) delivery stack:
 * Postfix (multi-IP transports + ISP pacing), OpenDKIM, Nginx monitor proxy,
 * and the local NP Monitor Agent daemon.
 */
class AlphaLinkCentos9NpDeploymentStage
{
    public function __construct(
        private readonly AlphaLinkCentos9NginxRuntimeRepair $nginxRuntimeRepair = new AlphaLinkCentos9NginxRuntimeRepair,
    ) {}

    /**
     * @param  list<array{ip: string, interface_ip?: ?string, sub: string, domain: string, ehlo_hostname?: string, dkim_selector?: string, dkim_private_key?: string}>  $rows
     * @param  list<string>  $pmtaRelayIps
     * @return array{np_monitor_port: int, np_monitor_token: string, transports: array<string, string>}
     */
    public function run(
        AlphaLinkInstallerRemoteCommandTransport $commands,
        AlphaLinkInstallerRemoteFileTransport $files,
        array $rows,
        int $smtpPort,
        int $monitorPort,
        array $pmtaRelayIps,
        string $dkimSelector,
        bool $enableDkim,
        ?string $defaultDkimPrivateKey = null,
        ?string $existingToken = null,
        array $allowedClientIps = [],
    ): array {
        if ($rows === []) {
            throw new RuntimeException('NP setup requires at least one server IP row.');
        }
        if ($pmtaRelayIps === []) {
            throw new RuntimeException('Configure PMTA RELAY SOURCE IPS with AlphaLink\'s stable public IPv4 egress address before installing NP.');
        }

        $token = is_string($existingToken) && $existingToken !== '' ? $existingToken : Str::random(48);

        // Stop any previous PMTA services if switching from PMTA to NP
        $commands->exec('systemctl disable --now pmta pmtahttp 2>/dev/null || true');

        // Install Postfix, Cyrus SASL PLAIN/LOGIN plugins, Python3, and Nginx first
        $postfixInstall = $commands->exec('dnf install -y postfix cyrus-sasl-plain python3 nginx 2>&1; rpm -q postfix >/dev/null 2>&1 && printf ALPHALINK_POSTFIX_PKG_OK || true');
        if (! is_string($postfixInstall) || ! str_contains($postfixInstall, 'ALPHALINK_POSTFIX_PKG_OK')) {
            throw new RuntimeException('Postfix package could not be installed during NP setup: '.trim((string) $postfixInstall));
        }
        $opendkimAvailable = false;
        if ($enableDkim) {
            $dkimInstall = $commands->exec('dnf install -y epel-release 2>&1 >/dev/null || true; dnf config-manager --set-enabled crb 2>/dev/null || true; dnf --enablerepo=crb install -y opendkim opendkim-tools 2>&1; rpm -q opendkim >/dev/null 2>&1 && printf ALPHALINK_OPENDKIM_OK || true');
            $opendkimAvailable = is_string($dkimInstall) && str_contains($dkimInstall, 'ALPHALINK_OPENDKIM_OK');
            if (! $opendkimAvailable) {
                throw new RuntimeException('OpenDKIM package could not be installed during NP setup: '.trim((string) $dkimInstall));
            }
        }
        $nginxCheck = $commands->exec($this->nginxRuntimeRepair->command());
        if (! is_string($nginxCheck) || ! str_contains($nginxCheck, 'ALPHALINK_NGINX_RUNTIME_READY')) {
            throw new RuntimeException($this->nginxRuntimeRepair->formatFailureMessage(
                'Nginx package configuration could not be restored before NP monitor setup.',
                $nginxCheck,
            ));
        }

        // Build per-IP transports and OpenDKIM tables
        $transports = [];
        $masterCfLines = [
            '# BEGIN ALPHALINK NP',
            "0.0.0.0:{$smtpPort} inet n       -       n       -       -       smtpd",
            '  -o smtpd_recipient_restrictions=permit_mynetworks,reject_unauth_destination',
            '  -o smtpd_relay_restrictions=permit_mynetworks,reject_unauth_destination',
            '  -o header_checks=regexp:/etc/postfix/np_header_checks',
        ];

        $keyTable = [];
        $signingTable = [];
        $seenDomains = [];
        $mainDomain = (string) ($rows[0]['domain'] ?? 'localhost');
        $mainSub = trim((string) ($rows[0]['sub'] ?? ''));
        $primaryHostname = $mainSub !== '' ? "{$mainSub}.{$mainDomain}" : $mainDomain;

        $commands->exec('mkdir -p /etc/opendkim/keys /etc/postfix');

        foreach (array_values($rows) as $index => $row) {
            $ip = (string) $row['ip'];
            $bindIp = (string) ($row['interface_ip'] ?? $ip);
            $domain = (string) $row['domain'];
            $sub = trim((string) ($row['sub'] ?? ''));
            $ehlo = (string) ($row['ehlo_hostname'] ?? ($sub !== '' ? "{$sub}.{$domain}" : $domain));
            $transportName = 'np_'.($index + 1);
            $transports[$ip] = $transportName;

            $masterCfLines[] = "{$transportName} unix -       -       n       -       -       smtp";
            $masterCfLines[] = "  -o smtp_bind_address={$bindIp}";
            $masterCfLines[] = "  -o smtp_helo_name={$ehlo}";
            $masterCfLines[] = "  -o smtp_tls_security_level=may";
            $masterCfLines[] = "  -o smtp_header_checks=regexp:/etc/postfix/np_smtp_header_checks";

            if ($enableDkim && ! isset($seenDomains[$domain])) {
                $seenDomains[$domain] = true;
                $selector = trim((string) ($row['dkim_selector'] ?? $dkimSelector)) ?: 'default';
                $privateKey = $row['dkim_private_key'] ?? $defaultDkimPrivateKey;
                if (is_string($privateKey) && trim($privateKey) !== '') {
                    $keyPath = "/etc/opendkim/keys/{$domain}.private";
                    $files->upload(trim($privateKey)."\n", $keyPath);
                    $commands->exec("chown opendkim:opendkim ".escapeshellarg($keyPath)." && chmod 600 ".escapeshellarg($keyPath));
                    $keyName = "{$selector}._domainkey.{$domain}";
                    $keyTable[] = "{$keyName} {$domain}:{$selector}:{$keyPath}";
                    $signingTable[] = "*@{$domain} {$keyName}";
                }
            }
        }

        $useDkimMilter = $enableDkim && $opendkimAvailable;
        $localAppIp = null;
        try {
            $resolvedEgress = app(AlphaLinkPublicIpv4EgressResolver::class)->resolve();
            if (is_string($resolvedEgress) && filter_var($resolvedEgress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $localAppIp = $resolvedEgress;
            }
        } catch (\Throwable) {
            $localAppIp = null;
        }
        $mynetworksList = array_values(array_unique(array_filter([
            '127.0.0.0/8',
            $localAppIp,
            ...$pmtaRelayIps,
            ...$allowedClientIps,
        ], static fn (?string $ip): bool => is_string($ip) && $ip !== '')));
        $mynetworks = implode(' ', $mynetworksList);
        $mainCf = implode("\n", array_filter([
            "myhostname = {$primaryHostname}",
            "mydomain = {$mainDomain}",
            'myorigin = $mydomain',
            'inet_interfaces = all',
            'inet_protocols = ipv4',
            'mydestination = localhost, localhost.localdomain',
            "mynetworks = {$mynetworks}",
            'smtpd_recipient_restrictions = check_recipient_access hash:/etc/postfix/np_hold_domains, permit_mynetworks, reject_unauth_destination',
            'smtpd_relay_restrictions = permit_mynetworks, reject_unauth_destination',
            'header_checks = regexp:/etc/postfix/np_header_checks',
            'smtp_header_checks = regexp:/etc/postfix/np_smtp_header_checks',
            'transport_maps = hash:/etc/postfix/np_hold_domains',
            'smtp_tls_security_level = may',
            'smtp_tls_loglevel = 1',
            'smtp_destination_concurrency_limit = 5',
            'smtp_destination_rate_delay = 1s',
            'default_process_limit = 100',
            'maximal_queue_lifetime = 2d',
            'bounce_queue_lifetime = 1d',
            'maximal_backoff_time = 1h',
            'minimal_backoff_time = 5m',
            'queue_run_delay = 5m',
            'message_size_limit = 26214400',
            $useDkimMilter ? 'milter_default_action = accept' : null,
            $useDkimMilter ? 'milter_protocol = 6' : null,
            $useDkimMilter ? 'smtpd_milters = inet:127.0.0.1:8891' : null,
            $useDkimMilter ? 'non_smtpd_milters = inet:127.0.0.1:8891' : null,
        ], static fn (?string $line): bool => $line !== null))."\n";

        $masterCfLines[] = '# END ALPHALINK NP';
        $files->upload($mainCf, '/etc/postfix/main.cf');
        $files->upload(implode("\n", $masterCfLines)."\n", '/etc/postfix/np_master_block.cf');
        $commands->exec("sed -i '/^# BEGIN ALPHALINK NP$/,/^# END ALPHALINK NP$/d' /etc/postfix/master.cf && cat /etc/postfix/np_master_block.cf >> /etc/postfix/master.cf && rm -f /etc/postfix/np_master_block.cf");
        $files->upload(
            "/^X-AlphaLink-NP-Route:\\s*(np_smtp_[0-9]+)/ FILTER \$1:[127.0.0.1]:1028\n"
            ."/^X-AlphaLink-NP-Route:\\s*(np_[a-zA-Z0-9_]+)/ FILTER \$1:\n",
            '/etc/postfix/np_header_checks',
        );
        $files->upload("/^X-AlphaLink-NP-Route:/ IGNORE\n/^Received:/ IGNORE\n", '/etc/postfix/np_smtp_header_checks');
        $files->upload("", '/etc/postfix/np_hold_domains');
        $commands->exec('postmap /etc/postfix/np_hold_domains');

        if ($useDkimMilter) {
            $openDkimConf = implode("\n", [
                'PidFile /run/opendkim/opendkim.pid',
                'Mode sv',
                'Syslog yes',
                'SyslogSuccess yes',
                'LogWhy yes',
                'UserID opendkim:opendkim',
                'Socket inet:8891@127.0.0.1',
                'Umask 007',
                'Canonicalization relaxed/simple',
                'KeyTable /etc/opendkim/KeyTable',
                'SigningTable refile:/etc/opendkim/SigningTable',
                'ExternalIgnoreList /etc/opendkim/TrustedHosts',
                'InternalHosts /etc/opendkim/TrustedHosts',
                'OversignHeaders From',
            ])."\n";
            $files->upload($openDkimConf, '/etc/opendkim.conf');
            $files->upload(implode("\n", $keyTable)."\n", '/etc/opendkim/KeyTable');
            $files->upload(implode("\n", $signingTable)."\n", '/etc/opendkim/SigningTable');
            $files->upload(implode("\n", array_unique(['127.0.0.1', 'localhost', ...$pmtaRelayIps]))."\n", '/etc/opendkim/TrustedHosts');
            $commands->exec('mkdir -p /run/opendkim && chown -R opendkim:opendkim /run/opendkim /etc/opendkim && chmod 750 /etc/opendkim /etc/opendkim/keys && systemctl enable --now opendkim && systemctl restart opendkim');
        }

        $postfixCheck = $commands->exec("postfix check 2>&1; systemctl enable --now postfix 2>&1; systemctl restart postfix 2>&1; if systemctl is-active --quiet postfix && ss -tln | grep -q ':{$smtpPort} '; then printf ALPHALINK_NP_POSTFIX_READY; else echo '---'; rpm -q postfix 2>&1; ss -tln 2>&1 | head -n 10; journalctl -u postfix -n 8 --no-pager 2>&1; fi");
        if (! is_string($postfixCheck) || ! str_contains($postfixCheck, 'ALPHALINK_NP_POSTFIX_READY')) {
            throw new RuntimeException('Postfix failed to bind port '.$smtpPort.' during NP setup: '.trim((string) $postfixCheck));
        }

        // Deploy NP Monitor Agent daemon + Nginx reverse proxy
        $files->upload($this->npAgentScript($token), '/usr/local/bin/alphalink-np-agent.py');
        $commands->exec('chmod 750 /usr/local/bin/alphalink-np-agent.py');
        $files->upload($this->npAgentUnit(), '/etc/systemd/system/alphalink-np-agent.service');
        $commands->exec('systemctl daemon-reload && systemctl enable --now alphalink-np-agent && systemctl restart alphalink-np-agent');
        $agentCheck = $commands->exec('if systemctl is-active --quiet alphalink-np-agent && curl -sf -H '.escapeshellarg('X-AlphaLink-NP-Token: '.$token).' http://127.0.0.1:8099/api/status >/dev/null 2>&1; then printf ALPHALINK_NP_AGENT_READY; else journalctl -u alphalink-np-agent -n 10 --no-pager 2>&1; fi');
        if (! is_string($agentCheck) || ! str_contains($agentCheck, 'ALPHALINK_NP_AGENT_READY')) {
            throw new RuntimeException('NP Monitor Agent failed to start: '.trim((string) $agentCheck));
        }

        $commands->exec('setsebool -P httpd_can_network_connect 1 2>/dev/null || true');
        $files->upload($this->nginxMainConfig(), '/etc/nginx/nginx.conf');
        $files->upload($this->nginxMonitorConfig($monitorPort, $pmtaRelayIps), '/etc/nginx/conf.d/default.conf');
        $commands->exec('systemctl enable nginx');
        $svcResult = $commands->exec($this->nginxRuntimeRepair->serviceRestartCommand());
        if (! is_string($svcResult) || ! str_contains($svcResult, 'ALPHALINK_NGINX_SERVICE_READY')) {
            throw new RuntimeException($this->nginxRuntimeRepair->formatFailureMessage(
                'Nginx failed configuration test or failed to restart during NP monitor setup.',
                $svcResult,
            ));
        }

        return [
            'np_monitor_port' => $monitorPort,
            'np_monitor_token' => $token,
            'transports' => $transports,
        ];
    }

    private function nginxMainConfig(): string
    {
        return "user nginx;\n"
            ."worker_processes auto;\n"
            ."error_log /var/log/nginx/error.log;\n"
            ."pid /run/nginx.pid;\n\n"
            ."events {\n"
            ."    worker_connections 1024;\n"
            ."}\n\n"
            ."http {\n"
            ."    include /etc/nginx/mime.types;\n"
            ."    default_type application/octet-stream;\n"
            ."    sendfile on;\n"
            ."    keepalive_timeout 65;\n"
            ."    include /etc/nginx/conf.d/*.conf;\n"
            ."}\n";
    }

    /** @param list<string> $pmtaRelayIps */
    private function nginxMonitorConfig(int $monitorPort, array $pmtaRelayIps): string
    {
        $allows = "    allow 127.0.0.1;\n";
        foreach (array_values(array_unique($pmtaRelayIps)) as $ip) {
            $allows .= "    allow {$ip};\n";
        }
        $allows .= "    deny all;\n";

        return "server {\n"
            ."    listen {$monitorPort};\n"
            ."    server_name _;\n"
            .$allows
            ."    location / {\n"
            ."        proxy_pass http://127.0.0.1:8099;\n"
            ."        proxy_set_header Host \$host;\n"
            ."        proxy_set_header X-Real-IP \$remote_addr;\n"
            ."    }\n"
            ."}\n";
    }

    private function npAgentUnit(): string
    {
        return "[Unit]\n"
            ."Description=AlphaLink NP (No-PMTA) Monitor Agent\n"
            ."After=network.target postfix.service\n\n"
            ."[Service]\n"
            ."Type=simple\n"
            ."ExecStart=/usr/bin/python3 /usr/local/bin/alphalink-np-agent.py\n"
            ."Restart=always\n"
            ."RestartSec=3\n\n"
            ."[Install]\n"
            ."WantedBy=multi-user.target\n";
    }

    private function npAgentScript(string $token): string
    {
        $escapedToken = addslashes($token);

        return <<<PYTHON
#!/usr/bin/env python3
import datetime
import http.server
import json
import os
import re
import shutil
import subprocess
import urllib.parse

TOKEN = "{$escapedToken}"
HOLD_FILE = "/etc/postfix/np_hold_domains"
RESET_FILE = "/etc/postfix/np_stats_reset_at"

def run_cmd(cmd):
    p = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    return p.returncode, p.stdout, p.stderr

def get_queue_items():
    rc, out, _ = run_cmd(["postqueue", "-j"])
    items = []
    if rc == 0 and out:
        for line in out.splitlines():
            line = line.strip()
            if not line:
                continue
            try:
                items.append(json.loads(line))
            except Exception:
                pass
    return items

def get_paused_domains():
    domains = []
    if os.path.exists(HOLD_FILE):
        with open(HOLD_FILE, "r", encoding="utf-8", errors="ignore") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#"):
                    continue
                parts = line.split(None, 1)
                if parts:
                    domains.append(parts[0])
    return sorted(set(domains))

def get_system_info():
    uptime_str = "—"
    try:
        with open("/proc/uptime", "r", encoding="utf-8") as f:
            secs = int(float(f.read().split()[0]))
            days, rem = divmod(secs, 86400)
            hrs, rem = divmod(rem, 3600)
            mins, _ = divmod(rem, 60)
            uptime_str = f"{days}d {hrs}h" if days > 0 else f"{hrs}h {mins}m"
    except Exception:
        pass
    os_name = "Linux"
    try:
        with open("/etc/os-release", "r", encoding="utf-8") as f:
            for line in f:
                if line.startswith("PRETTY_NAME="):
                    os_name = line.split("=", 1)[1].strip().strip('"')
                    break
    except Exception:
        pass
    cpu_pct = 0
    try:
        load1 = os.getloadavg()[0]
        cpus = os.cpu_count() or 1
        cpu_pct = min(100, int(round((load1 / cpus) * 100)))
    except Exception:
        pass
    mem_pct = 0
    try:
        meminfo = {}
        with open("/proc/meminfo", "r", encoding="utf-8") as f:
            for line in f:
                k, v = line.split(":", 1)
                meminfo[k.strip()] = int(v.strip().split()[0])
        total = meminfo.get("MemTotal", 0)
        avail = meminfo.get("MemAvailable", meminfo.get("MemFree", 0))
        if total > 0:
            mem_pct = min(100, int(round(((total - avail) / total) * 100)))
    except Exception:
        pass
    disk_pct = 0
    try:
        du = shutil.disk_usage("/")
        if du.total > 0:
            disk_pct = min(100, int(round((du.used / du.total) * 100)))
    except Exception:
        pass
    return {"uptime": uptime_str, "os": os_name, "cpu_pct": cpu_pct, "mem_pct": mem_pct, "disk_pct": disk_pct}

def get_virtual_mtas():
    vmtas = []
    master = "/etc/postfix/master.cf"
    if not os.path.exists(master):
        return vmtas
    current = None
    with open(master, "r", encoding="utf-8", errors="ignore") as f:
        for raw in f:
            line = raw.rstrip("\\r\\n")
            if not line.strip() or line.strip().startswith("#"):
                continue
            if not line[0].isspace():
                parts = line.split()
                if parts and (parts[0].startswith("np_") or parts[0].startswith("np_smtp_")):
                    current = {
                        "name": parts[0],
                        "type": "Workspace SMTP" if parts[0].startswith("np_smtp_") else "Server IP",
                        "helo": "",
                        "target": "127.0.0.1:1028" if parts[0].startswith("np_smtp_") else "Direct MX",
                    }
                    vmtas.append(current)
                else:
                    current = None
            elif current is not None:
                if "smtp_helo_name=" in line:
                    current["helo"] = line.split("smtp_helo_name=", 1)[1].strip()
                elif "smtp_bind_address=" in line and current["type"] == "Server IP":
                    current["target"] = line.split("smtp_bind_address=", 1)[1].strip()
    return vmtas

def parse_log_dt(line):
    now = datetime.datetime.now()
    m_iso = re.match(r"^(\d{4}-\d{2}-\d{2})[T\s](\d{2}:\d{2}:\d{2})", line)
    if m_iso:
        try:
            return datetime.datetime.strptime(m_iso.group(1) + " " + m_iso.group(2), "%Y-%m-%d %H:%M:%S")
        except Exception:
            return None
    m_sys = re.match(r"^([A-Z][a-z]{2}\s+\d+\s+\d{2}:\d{2}:\d{2})", line)
    if m_sys:
        try:
            dt = datetime.datetime.strptime(f"{now.year} {m_sys.group(1)}", "%Y %b %d %H:%M:%S")
            return dt
        except Exception:
            return None
    return None

def get_traffic_and_domains(items, paused):
    log_path = "/var/log/maillog" if os.path.exists("/var/log/maillog") else "/var/log/mail.log"
    traffic = {
        "in": 0, "out_sent": 0, "out_deferred": 0, "out_bounced": 0,
        "last_hour_in": 0, "last_hour_out": 0,
        "top_hour_in": 0, "top_hour_out": 0,
        "last_min_in": 0, "last_min_out": 0,
        "top_min_in": 0, "top_min_out": 0,
    }
    domains = {}
    hourly = {f"{h:02d}:00": {"in": 0, "out": 0} for h in range(24)}
    hour_buckets = {}
    min_buckets = {}

    def ensure_dom(d):
        if d not in domains:
            domains[d] = {"domain": d, "active": 0, "deferred": 0, "hold": 0, "queued": 0, "sent": 0, "deferred_events": 0, "bounced": 0, "paused": d in paused}
        return domains[d]

    for d in paused:
        ensure_dom(d)

    for it in items:
        q = it.get("queue_name", "deferred")
        for r in it.get("recipients", []):
            addr = str(r.get("address", ""))
            dom = addr.split("@", 1)[1].lower() if "@" in addr else "unknown"
            row = ensure_dom(dom)
            row["queued"] += 1
            if q in ("active", "deferred", "hold"):
                row[q] += 1

    if os.path.exists(log_path):
        offset = 0
        if os.path.exists(RESET_FILE):
            try:
                with open(RESET_FILE, "r", encoding="utf-8") as rf:
                    offset = int(rf.read().strip() or "0")
            except Exception:
                offset = 0
        fsize = os.path.getsize(log_path)
        if offset > 0 and fsize >= offset:
            with open(log_path, "r", encoding="utf-8", errors="ignore") as lf:
                lf.seek(offset)
                out = lf.read()
        elif offset > 0 and fsize < offset:
            with open(log_path, "r", encoding="utf-8", errors="ignore") as lf:
                out = lf.read()
        else:
            rc, out, _ = run_cmd(["tail", "-n", "3000", log_path])
        in_re = re.compile(r"postfix/qmgr\[\d+\]:\s+\S+:\s+from=<")
        out_re = re.compile(r"postfix/smtp\[\d+\]:\s+\S+:\s+to=<([^>]*)>.*?status=(\S+)")
        now = datetime.datetime.now()
        one_hour_ago = now - datetime.timedelta(hours=1)
        one_min_ago = now - datetime.timedelta(minutes=1)
        hr_re = re.compile(r"(?:^|\s|T)(\d{2}):\d{2}:\d{2}")
        for line in out.splitlines():
            hm = hr_re.search(line)
            hkey = f"{hm.group(1)}:00" if hm else None
            dt = parse_log_dt(line)
            hb_key = dt.strftime("%Y-%m-%d %H") if dt else None
            mb_key = dt.strftime("%Y-%m-%d %H:%M") if dt else None
            if in_re.search(line):
                traffic["in"] += 1
                if hkey in hourly:
                    hourly[hkey]["in"] += 1
                if dt:
                    if dt >= one_hour_ago:
                        traffic["last_hour_in"] += 1
                    if dt >= one_min_ago:
                        traffic["last_min_in"] += 1
                    hour_buckets.setdefault(hb_key, [0, 0])[0] += 1
                    min_buckets.setdefault(mb_key, [0, 0])[0] += 1
                continue
            m = out_re.search(line)
            if m:
                addr = m.group(1)
                st = m.group(2).lower()
                dom = addr.split("@", 1)[1].lower() if "@" in addr else "unknown"
                row = ensure_dom(dom)
                if st == "sent":
                    traffic["out_sent"] += 1
                    row["sent"] += 1
                    if hkey in hourly:
                        hourly[hkey]["out"] += 1
                    if dt:
                        if dt >= one_hour_ago:
                            traffic["last_hour_out"] += 1
                        if dt >= one_min_ago:
                            traffic["last_min_out"] += 1
                        hour_buckets.setdefault(hb_key, [0, 0])[1] += 1
                        min_buckets.setdefault(mb_key, [0, 0])[1] += 1
                elif st == "deferred":
                    traffic["out_deferred"] += 1
                    row["deferred_events"] += 1
                elif st == "bounced":
                    traffic["out_bounced"] += 1
                    row["bounced"] += 1

    if hour_buckets:
        traffic["top_hour_in"] = max(v[0] for v in hour_buckets.values())
        traffic["top_hour_out"] = max(v[1] for v in hour_buckets.values())
    if min_buckets:
        traffic["top_min_in"] = max(v[0] for v in min_buckets.values())
        traffic["top_min_out"] = max(v[1] for v in min_buckets.values())

    domain_list = sorted(domains.values(), key=lambda x: (-(x["queued"]), -(x["sent"] + x["bounced"] + x["deferred_events"]), x["domain"]))
    series = [{"label": k, "in": v["in"], "out": v["out"]} for k, v in hourly.items()]
    return traffic, domain_list[:100], series

def get_logs(limit=150):
    log_path = "/var/log/maillog" if os.path.exists("/var/log/maillog") else "/var/log/mail.log"
    if not os.path.exists(log_path):
        return []
    rc, out, _ = run_cmd(["tail", "-n", str(max(50, min(limit * 3, 1000))), log_path])
    entries = []
    pattern = re.compile(r"^(\\S+\\s+\\d+\\s+\\d+:\\d+:\\d+|\\S+)\\s+\\S+\\s+postfix[^:]*:\\s+(\\S+):\\s+to=<([^>]*)>.*?relay=([^,]+),.*?dsn=([^,]+),\\s+status=(\\S+)\\s*(.*)$")
    for line in reversed(out.splitlines()):
        m = pattern.match(line)
        if m:
            entries.append({
                "timestamp": m.group(1),
                "queue_id": m.group(2),
                "recipient": m.group(3),
                "relay": m.group(4),
                "dsn": m.group(5),
                "status": m.group(6),
                "message": m.group(7).strip("() "),
            })
            if len(entries) >= limit:
                break
    return entries

class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        return

    def _auth(self):
        return self.headers.get("X-AlphaLink-NP-Token") == TOKEN

    def _json(self, code, payload):
        body = json.dumps(payload).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if not self._auth():
            return self._json(401, {"error": "Unauthorized"})
        parsed = urllib.parse.urlparse(self.path)
        if parsed.path == "/api/status":
            items = get_queue_items()
            counts = {"active": 0, "deferred": 0, "hold": 0, "incoming": 0, "total": len(items)}
            for it in items:
                q = it.get("queue_name", "deferred")
                counts[q] = counts.get(q, 0) + 1
            paused = get_paused_domains()
            traffic, domains, series = get_traffic_and_domains(items, set(paused))
            vmtas = get_virtual_mtas()
            sysinfo = get_system_info()
            _, pf_state, _ = run_cmd(["systemctl", "is-active", "postfix"])
            _, dk_state, _ = run_cmd(["systemctl", "is-active", "opendkim"])
            _, pf_ver, _ = run_cmd(["postconf", "-h", "mail_version"])
            _, def_tr, _ = run_cmd(["postconf", "-h", "defer_transports"])
            return self._json(200, {
                "postfix": pf_state.strip() or "unknown",
                "opendkim": dk_state.strip() or "unknown",
                "all_paused": ("*" in paused) or bool(def_tr.strip()),
                "version": pf_ver.strip() or "Postfix",
                "uptime": sysinfo["uptime"],
                "os": sysinfo["os"],
                "resources": {"cpu_pct": sysinfo["cpu_pct"], "mem_pct": sysinfo["mem_pct"], "disk_pct": sysinfo["disk_pct"]},
                "queues": counts,
                "traffic": traffic,
                "series": series,
                "domains": domains,
                "vmtas": vmtas,
                "paused_domains": paused,
            })
        if parsed.path == "/api/queues":
            return self._json(200, {"items": get_queue_items()})
        if parsed.path == "/api/logs":
            qs = urllib.parse.parse_qs(parsed.query)
            limit = int(qs.get("limit", ["150"])[0])
            return self._json(200, {"entries": get_logs(limit)})
        return self._json(404, {"error": "Not found"})

    def do_POST(self):
        if not self._auth():
            return self._json(401, {"error": "Unauthorized"})
        length = int(self.headers.get("Content-Length", "0"))
        raw = self.rfile.read(length) if length > 0 else b"{}"
        try:
            data = json.loads(raw.decode("utf-8"))
        except Exception:
            data = {}
        action = str(data.get("action", "")).strip()
        target = str(data.get("target", "")).strip()

        if action == "flush":
            run_cmd(["postconf", "-e", "smtp_destination_rate_delay=0s", "smtp_destination_concurrency_limit=50", "initial_destination_concurrency=20", "default_destination_concurrency_limit=50"])
            run_cmd(["postfix", "reload"])
            rc, out, err = run_cmd(["postqueue", "-f"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "Queue scheduled at max server power").strip()})
        if action == "pause_all":
            transports = ["smtp", "relay"] + [v["name"] for v in get_virtual_mtas()]
            run_cmd(["postconf", "-e", "defer_transports=" + " ".join(sorted(set(transports)))])
            run_cmd(["postconf", "-e", f"smtpd_recipient_restrictions=check_recipient_access hash:{HOLD_FILE}, permit_mynetworks, reject_unauth_destination"])
            domains = set(get_paused_domains())
            domains.add("*")
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} HOLD Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            run_cmd(["postsuper", "-h", "ALL"])
            return self._json(200, {"ok": True, "message": "Server delivery paused (all outbound transports deferred & queued mail held)"})
        if action == "resume_all":
            run_cmd(["postconf", "-e", "defer_transports="])
            domains = set(get_paused_domains())
            domains.discard("*")
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} HOLD Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            run_cmd(["postsuper", "-H", "ALL"])
            run_cmd(["postqueue", "-f"])
            return self._json(200, {"ok": True, "message": "Server delivery resumed and queue flushed"})
        if action == "delete_deferred":
            rc, out, err = run_cmd(["postsuper", "-d", "ALL", "deferred"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "Deferred queue cleared").strip()})
        if action == "delete_all":
            rc, out, err = run_cmd(["postsuper", "-d", "ALL"])
            run_cmd(["postsuper", "-d", "ALL", "deferred"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "All queued emails cleared").strip()})
        if action == "delete_id" and re.match(r"^[A-Za-z0-9]+$", target):
            rc, out, err = run_cmd(["postsuper", "-d", target])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or f"Deleted {target}").strip()})
        if action == "hold_id" and re.match(r"^[A-Za-z0-9]+$", target):
            rc, out, err = run_cmd(["postsuper", "-h", target])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or f"Held {target}").strip()})
        if action == "release_id" and re.match(r"^[A-Za-z0-9]+$", target):
            rc, out, err = run_cmd(["postsuper", "-H", target])
            run_cmd(["postqueue", "-f"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or f"Released {target}").strip()})
        if action == "flush_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            rc, out, err = run_cmd(["postqueue", "-s", target])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or f"Flushed {target}").strip()})
        if action == "delete_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            deleted = 0
            for it in get_queue_items():
                qid = str(it.get("queue_id", ""))
                if not re.match(r"^[A-Za-z0-9]+$", qid):
                    continue
                recips = [str(r.get("address", "")).lower() for r in it.get("recipients", [])]
                if any(addr.endswith("@" + target.lower()) for addr in recips):
                    rc, _, _ = run_cmd(["postsuper", "-d", qid])
                    if rc == 0:
                        deleted += 1
            return self._json(200, {"ok": True, "message": f"Deleted {deleted} queued item(s) for {target}"})
        if action == "pause_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            run_cmd(["postconf", "-e", f"smtpd_recipient_restrictions=check_recipient_access hash:{HOLD_FILE}, permit_mynetworks, reject_unauth_destination"])
            domains = set(get_paused_domains())
            domains.add(target.lower())
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} HOLD Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            for it in get_queue_items():
                qid = str(it.get("queue_id", ""))
                if re.match(r"^[A-Za-z0-9]+$", qid) and any(str(r.get("address", "")).lower().endswith("@" + target.lower()) for r in it.get("recipients", [])):
                    run_cmd(["postsuper", "-h", qid])
            return self._json(200, {"ok": True, "message": f"Paused delivery for {target}"})
        if action == "resume_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            domains = set(get_paused_domains())
            domains.discard(target.lower())
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} HOLD Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            for it in get_queue_items():
                qid = str(it.get("queue_id", ""))
                if it.get("queue_name") == "hold" and re.match(r"^[A-Za-z0-9]+$", qid) and any(str(r.get("address", "")).lower().endswith("@" + target.lower()) for r in it.get("recipients", [])):
                    run_cmd(["postsuper", "-H", qid])
            run_cmd(["postqueue", "-s", target])
            return self._json(200, {"ok": True, "message": f"Resumed delivery for {target}"})
        if action == "reset":
            log_path = "/var/log/maillog" if os.path.exists("/var/log/maillog") else "/var/log/mail.log"
            offset = os.path.getsize(log_path) if os.path.exists(log_path) else 0
            with open(RESET_FILE, "w", encoding="utf-8") as rf:
                rf.write(str(offset))
            run_cmd(["postconf", "-e", "defer_transports="])
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                f.write("")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postsuper", "-H", "ALL"])
            run_cmd(["postfix", "reload"])
            rc, out, err = run_cmd(["postqueue", "-f"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": "Traffic counters reset to 0, holds cleared, and queue flushed"})
        if action == "restart":
            run_cmd(["systemctl", "restart", "opendkim"])
            rc, out, err = run_cmd(["systemctl", "restart", "postfix"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "Postfix & OpenDKIM restarted").strip()})
        return self._json(400, {"ok": False, "error": "Unsupported action"})

if __name__ == "__main__":
    http.server.ThreadingHTTPServer(("127.0.0.1", 8099), Handler).serve_forever()
PYTHON;
    }
}
