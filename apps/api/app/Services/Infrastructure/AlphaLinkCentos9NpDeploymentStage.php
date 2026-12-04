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

        // Install Postfix, OpenDKIM, Python3, and ensure Nginx runtime is healthy
        $commands->exec('dnf install -y postfix opendkim opendkim-tools python3 nginx');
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
            "smtp      inet  n       -       n       -       -       smtpd",
            "0.0.0.0:{$smtpPort} inet n       -       n       -       -       smtpd",
            "  -o smtpd_recipient_restrictions=permit_mynetworks,reject_unauth_destination",
            "  -o smtpd_relay_restrictions=permit_mynetworks,reject_unauth_destination",
            "  -o header_checks=regexp:/etc/postfix/np_header_checks",
            "pickup    unix  n       -       n       60      1       pickup",
            "cleanup   unix  n       -       n       -       0       cleanup",
            "qmgr      unix  n       -       n       300     1       qmgr",
            "tlsmgr    unix  -       -       n       1000?   1       tlsmgr",
            "rewrite   unix  -       -       n       -       -       trivial-rewrite",
            "bounce    unix  -       -       n       -       0       bounce",
            "defer     unix  -       -       n       -       0       bounce",
            "trace     unix  -       -       n       -       0       bounce",
            "verify    unix  -       -       n       -       1       verify",
            "flush     unix  n       -       n       1000?   0       flush",
            "proxymap  unix  -       -       n       -       -       proxymap",
            "proxywrite unix -       -       n       -       1       proxymap",
            "smtp      unix  -       -       n       -       -       smtp",
            "relay     unix  -       -       n       -       -       smtp",
            "showq     unix  n       -       n       -       -       showq",
            "error     unix  -       -       n       -       -       error",
            "retry     unix  -       -       n       -       -       error",
            "discard   unix  -       -       n       -       -       discard",
            "local     unix  -       n       n       -       -       local",
            "virtual   unix  -       n       n       -       -       virtual",
            "lmtp      unix  -       -       n       -       -       lmtp",
            "anvil     unix  -       -       n       -       1       anvil",
            "scache    unix  -       -       n       -       1       scache",
            "postlog   unix-dgram n  -       n       -       1       postlogd",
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

        $mynetworks = implode(' ', array_unique(['127.0.0.0/8', '[::1]/128', ...$pmtaRelayIps]));
        $mainCf = implode("\n", [
            'compatibility_level = 3.6',
            "myhostname = {$primaryHostname}",
            "mydomain = {$mainDomain}",
            'myorigin = $mydomain',
            'inet_interfaces = all',
            'inet_protocols = ipv4',
            'mydestination = localhost, localhost.localdomain',
            "mynetworks = {$mynetworks}",
            'smtpd_recipient_restrictions = permit_mynetworks, reject_unauth_destination',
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
            $enableDkim ? 'milter_default_action = accept' : '# dkim disabled',
            $enableDkim ? 'milter_protocol = 6' : '',
            $enableDkim ? 'smtpd_milters = inet:127.0.0.1:8891' : '',
            $enableDkim ? 'non_smtpd_milters = inet:127.0.0.1:8891' : '',
        ])."\n";

        $files->upload($mainCf, '/etc/postfix/main.cf');
        $files->upload(implode("\n", $masterCfLines)."\n", '/etc/postfix/master.cf');
        $files->upload("/^X-AlphaLink-NP-Route:\\s*(np_[a-zA-Z0-9_]+)/ FILTER \$1:\n", '/etc/postfix/np_header_checks');
        $files->upload("/^X-AlphaLink-NP-Route:/ IGNORE\n", '/etc/postfix/np_smtp_header_checks');
        $files->upload("", '/etc/postfix/np_hold_domains');
        $commands->exec('postmap /etc/postfix/np_hold_domains');

        if ($enableDkim) {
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
            $commands->exec('systemctl enable --now opendkim && systemctl restart opendkim');
        }

        $commands->exec('systemctl enable --now postfix && systemctl restart postfix');
        $postfixCheck = $commands->exec("if systemctl is-active --quiet postfix && ss -tln | grep -q ':{$smtpPort} '; then printf ALPHALINK_NP_POSTFIX_READY; else journalctl -u postfix -n 8 --no-pager 2>&1; fi");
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
import http.server
import json
import os
import re
import subprocess
import urllib.parse

TOKEN = "{$escapedToken}"
HOLD_FILE = "/etc/postfix/np_hold_domains"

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
            _, pf_state, _ = run_cmd(["systemctl", "is-active", "postfix"])
            _, dk_state, _ = run_cmd(["systemctl", "is-active", "opendkim"])
            return self._json(200, {
                "postfix": pf_state.strip() or "unknown",
                "opendkim": dk_state.strip() or "unknown",
                "queues": counts,
                "paused_domains": get_paused_domains(),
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
            rc, out, err = run_cmd(["postqueue", "-f"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "Queue flushed").strip()})
        if action == "pause_all":
            rc, out, err = run_cmd(["postsuper", "-h", "ALL"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "All queued mail placed on hold").strip()})
        if action == "resume_all":
            rc, out, err = run_cmd(["postsuper", "-H", "ALL"])
            run_cmd(["postqueue", "-f"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "All held mail released").strip()})
        if action == "delete_deferred":
            rc, out, err = run_cmd(["postsuper", "-d", "ALL", "deferred"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "Deferred queue cleared").strip()})
        if action == "delete_all":
            rc, out, err = run_cmd(["postsuper", "-d", "ALL"])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or "All queues cleared").strip()})
        if action == "delete_id" and re.match(r"^[A-Za-z0-9]+$", target):
            rc, out, err = run_cmd(["postsuper", "-d", target])
            return self._json(200 if rc == 0 else 500, {"ok": rc == 0, "message": (out or err or f"Deleted {target}").strip()})
        if action == "pause_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            domains = set(get_paused_domains())
            domains.add(target.lower())
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} defer:Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            return self._json(200, {"ok": True, "message": f"Paused delivery for {target}"})
        if action == "resume_domain" and re.match(r"^[A-Za-z0-9.-]+$", target):
            domains = set(get_paused_domains())
            domains.discard(target.lower())
            with open(HOLD_FILE, "w", encoding="utf-8") as f:
                for d in sorted(domains):
                    f.write(f"{d} defer:Paused by AlphaLink NP Monitor\\n")
            run_cmd(["postmap", HOLD_FILE])
            run_cmd(["postfix", "reload"])
            run_cmd(["postqueue", "-f"])
            return self._json(200, {"ok": True, "message": f"Resumed delivery for {target}"})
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
