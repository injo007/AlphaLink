<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Services\Infrastructure\AlphaLinkInstallerSshSession;

class PmtaBounceLogReader
{
    public function command(array $emails): string
    {
        $today = date('Y-m-d');
        $filter = '';
        if ($emails !== []) {
            $patterns = array_map(static fn (string $email): string => preg_quote(strtolower($email), '/'), $emails);
            $filter = escapeshellarg(implode('|', $patterns));
        }
        $patternArgument = $filter === '' ? "''" : $filter;
        $awk = 'BEGIN { FPAT = "([^,]*)|(\"[^\"]*\")" } $1 != "type" && $2 != "no-log" && (email_pattern == "" || tolower($12) ~ email_pattern) { print $2, $3, $4, $8, $9, $12, $11; }';

        return "ls -t /etc/pmta/bounced/archive/{$today}/b-* /etc/pmta/bounced/process/{$today}/b-* /etc/pmta/bounced/treated/b-* /etc/pmta/bounced/b-* 2>/dev/null | xargs -r awk -F',' -v email_pattern={$patternArgument} ".escapeshellarg($awk)." OFS=','";
    }

    /** @return list<array<string, string>> */
    public function read(AlphaLinkInstallerSshSession $session, ManagedServer $server, array $emails): array
    {
        $ipDomains = [];
        foreach ($server->ips()->with('domain:id,name')->get() as $ipRow) {
            $dom = trim((string) ($ipRow->dns ?: $ipRow->domain?->name ?: ''));
            if ($dom !== '') {
                $ipDomains[(string) $ipRow->ip] = $dom;
            }
        }

        if ($server->mta_engine === 'np') {
            return $this->readNpMaillog($session, $server, $emails, $ipDomains);
        }

        $output = trim((string) $session->exec($this->command($emails)));
        if ($output === '') {
            return [];
        }

        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $fields = str_getcsv($line);
            if (count($fields) < 6) {
                continue;
            }
            $vmta = trim((string) ($fields[2] ?? ''));
            $recipient = trim((string) ($fields[5] ?? ''));
            $orig = trim((string) ($fields[6] ?? ''));
            $sendingDomain = '';
            if (str_contains($orig, '@')) {
                $sendingDomain = strtolower(trim(substr($orig, (int) strrpos($orig, '@') + 1)));
            }
            if ($sendingDomain === '' && preg_match('/(\d{1,3}(?:\.\d{1,3}){3})/', $vmta, $m) === 1) {
                $sendingDomain = $ipDomains[$m[1]] ?? '';
            }
            if ($sendingDomain === '') {
                $sendingDomain = (string) ($server->domain ?? '');
            }
            $rows[] = [
                'server' => $server->name.substr((string) $server->getKey(), 0, 8),
                'category' => $fields[0],
                'time' => $fields[1],
                'vmta' => $vmta,
                'sending_domain' => $sendingDomain !== '' ? $sendingDomain : '—',
                'dns_status' => $fields[3],
                'dns_diag' => $fields[4],
                'recipient' => $recipient,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $emails
     * @param  array<string, string>  $ipDomains
     * @return list<array<string, string>>
     */
    private function readNpMaillog(AlphaLinkInstallerSshSession $session, ManagedServer $server, array $emails, array $ipDomains): array
    {
        $output = trim((string) $session->exec("tail -n 2000 /var/log/maillog /var/log/mail.log 2>/dev/null | grep -E 'status=(bounced|deferred)' | tac | head -n 500"));
        if ($output === '') {
            return [];
        }
        $needles = array_values(array_filter(array_map(static fn (string $e): string => strtolower(trim($e)), $emails)));
        $defaultDomain = (string) ($server->domain ?? reset($ipDomains) ?: '—');
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            if (preg_match('/^(\S+\s+\d+\s+\d+:\d+:\d+|\S+)\s+\S+\s+postfix[^:]*:\s+\S+:\s+to=<([^>]*)>.*?relay=([^,]+),.*?dsn=([^,]+),\s+status=(\S+)\s*(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $recipient = trim($m[2]);
            if ($needles !== []) {
                $lower = strtolower($recipient);
                $matched = false;
                foreach ($needles as $n) {
                    if (str_contains($lower, $n)) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    continue;
                }
            }
            $rows[] = [
                'server' => $server->name.substr((string) $server->getKey(), 0, 8),
                'category' => strtolower($m[5]),
                'time' => $m[1],
                'vmta' => trim($m[3]),
                'sending_domain' => $defaultDomain,
                'dns_status' => trim($m[4]),
                'dns_diag' => trim($m[6], "() \t\r\n"),
                'recipient' => $recipient,
            ];
        }

        return $rows;
    }
}
