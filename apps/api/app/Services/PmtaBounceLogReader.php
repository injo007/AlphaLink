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
        $output = trim((string) $session->exec($this->command($emails)));
        if ($output === '') {
            return [];
        }

        $ipDomains = [];
        foreach ($server->ips()->with('sendingDomain:id,domain')->get() as $ipRow) {
            $dom = trim((string) ($ipRow->dns ?: $ipRow->sendingDomain?->domain ?: ''));
            if ($dom !== '') {
                $ipDomains[(string) $ipRow->ip] = $dom;
            }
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
}
