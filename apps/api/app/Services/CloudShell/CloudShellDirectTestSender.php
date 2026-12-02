<?php

namespace App\Services\CloudShell;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCloudShellAccount;
use App\Services\Campaigns\AlphaLinkCampaignTagRenderer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use RuntimeException;
use Throwable;

/**
 * High-throughput direct MX sender through authorized Google Cloud Shell sessions.
 * Uses cached ephemeral SSH credentials, persistent Cloud Shell runner scripts,
 * cached MX/egress lookups, and concurrent batch delivery without involving PMTA.
 */
class CloudShellDirectTestSender
{
    private const REMOTE_RUNNER_PATH = '~/.alphalink/cs_mx_sender_v2.py';
    private const SSH_CACHE_TTL_SECONDS = 720;

    public function __construct(
        private readonly CloudShellAccountService $accountService,
        private readonly AlphaLinkCampaignTagRenderer $tagRenderer,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, WorkspaceCloudShellAccount>  $accounts
     * @return array{configured: bool, output: string, error: string, exit_code: int|null}
     */
    public function send(
        Workspace $workspace,
        User $user,
        array $data,
        Collection $accounts,
        string $decodedHeader,
        string $decodedBody,
    ): array {
        $recipients = array_values(array_filter(array_map(
            static fn (mixed $email): string => mb_strtolower(trim((string) $email)),
            (array) ($data['email_test'] ?? []),
        )));
        if ($recipients === []) {
            throw ValidationException::withMessages(['email_test' => 'Enter at least one Email Test address.']);
        }
        foreach ($recipients as $recipient) {
            if (mb_strlen($recipient) > 320 || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages(['email_test' => "Invalid test recipient email address: {$recipient}"]);
            }
        }
        if ($accounts->isEmpty()) {
            throw ValidationException::withMessages(['ips' => 'Select at least one authorized Cloud Shell account.']);
        }

        $repeat = max(1, (int) ($data['repeat'] ?? 1));
        $maxMessages = max(1, (int) config('global-tests.max_messages', 100));
        $totalMessages = $accounts->count() * count($recipients) * $repeat;
        if ($totalMessages > $maxMessages) {
            throw ValidationException::withMessages([
                'repeat' => "This test would send {$totalMessages} messages. Reduce selection to {$maxMessages} or fewer.",
            ]);
        }

        $placeholderRows = is_array($data['placeholders'] ?? null) ? $data['placeholders'] : [];
        $returnPathTemplate = trim((string) ($data['return_path'] ?? ''));
        $transcript = [];
        $accepted = 0;
        $failures = [];

        foreach ($accounts as $account) {
            try {
                $session = $this->openSshSession($account);
            } catch (Throwable $exception) {
                $failures[] = "{$account->email}: {$exception->getMessage()}";
                $transcript[] = "FAILED {$account->email}: {$exception->getMessage()}";

                continue;
            }

            /** @var SSH2 $ssh */
            $ssh = $session['ssh'];
            $batch = [];
            $messageIndex = 0;

            try {
                for ($r = 0; $r < $repeat; $r++) {
                    foreach ($recipients as $recipient) {
                        $messageIndex++;
                        $rendered = $this->renderRawMessage(
                            $decodedHeader,
                            $decodedBody,
                            $returnPathTemplate,
                            $placeholderRows,
                            $recipient,
                            $account->email,
                            $messageIndex,
                        );
                        $batch[] = [
                            'id' => (string) $messageIndex,
                            'envelope_from' => $rendered['envelope_from'],
                            'recipient' => $recipient,
                            'raw_message' => $rendered['raw_message'],
                        ];
                    }
                }

                $results = $this->dispatchBatchViaCloudShellSsh($ssh, $batch);
                foreach ($batch as $item) {
                    $result = $results[$item['id']] ?? ['ok' => false, 'error' => 'Missing runner result'];
                    $egressIp = $result['egress_ip'] ?? 'unknown';
                    $mxHost = $result['mx_host'] ?? 'unknown';
                    $smtpCode = $result['smtp_code'] ?? null;
                    $smtpResp = trim((string) ($result['smtp_response'] ?? $result['error'] ?? ''));
                    $recipient = $item['recipient'];

                    if (($result['ok'] ?? false) === true) {
                        $accepted++;
                        $tlsNote = ($result['tls'] ?? false) ? 'STARTTLS' : 'plain';
                        $transcript[] = "OK {$account->email} (egress {$egressIp}) -> {$recipient} via {$mxHost} [{$tlsNote}]: {$smtpCode} {$smtpResp}";
                    } else {
                        $failures[] = "{$account->email} -> {$recipient}: {$smtpResp}";
                        $transcript[] = "FAIL {$account->email} (egress {$egressIp}) -> {$recipient} via {$mxHost}: {$smtpCode} {$smtpResp}";
                    }
                }
            } finally {
                $ssh->disconnect();
            }
        }

        $output = implode("\n", $transcript);
        if ($accepted === 0) {
            return [
                'configured' => true,
                'output' => '',
                'error' => $failures[0] ?? 'Cloud Shell direct test delivery failed.',
                'exit_code' => 1,
            ];
        }

        $summary = "Cloud Shell direct MX accepted {$accepted} of {$totalMessages} test message(s) (PMTA bypassed).";
        if ($failures !== []) {
            $summary .= "\n\nFailed: ".implode('; ', array_slice($failures, 0, 5));
        }

        return [
            'configured' => true,
            'output' => $summary."\n\n".$output,
            'error' => '',
            'exit_code' => $failures === [] ? 0 : 1,
        ];
    }

    /** @return array{ssh: SSH2, ssh_host: string, ssh_port: int, ssh_username: string, access_token: string, public_key: string, from_cache: bool} */
    public function openSshSession(WorkspaceCloudShellAccount $account): array
    {
        $cacheKey = $this->sshCacheKey($account);
        $cachedEncrypted = Cache::get($cacheKey);
        if (is_string($cachedEncrypted) && $cachedEncrypted !== '') {
            try {
                $cached = json_decode(Crypt::decryptString($cachedEncrypted), true);
                if (is_array($cached) && ! empty($cached['ssh_host']) && ! empty($cached['ssh_port']) && ! empty($cached['ssh_username']) && ! empty($cached['private_key'])) {
                    $key = PublicKeyLoader::loadPrivateKey($cached['private_key']);
                    $ssh = new SSH2((string) $cached['ssh_host'], (int) $cached['ssh_port'], 10);
                    $ssh->setTimeout(60);
                    if ($ssh->login((string) $cached['ssh_username'], $key)) {
                        return [
                            'ssh' => $ssh,
                            'ssh_host' => (string) $cached['ssh_host'],
                            'ssh_port' => (int) $cached['ssh_port'],
                            'ssh_username' => (string) $cached['ssh_username'],
                            'access_token' => '',
                            'public_key' => (string) ($cached['public_key'] ?? ''),
                            'from_cache' => true,
                        ];
                    }
                }
            } catch (Throwable) {
                // Cached session expired or container rotated; fall through to fresh bootstrap.
            }
            Cache::forget($cacheKey);
        }

        $accessToken = $this->accountService->refreshIfNeeded($account);
        $env = $this->ensureEnvironmentRunning($accessToken);

        $sshHost = (string) ($env['sshHost'] ?? '');
        $sshPort = (int) ($env['sshPort'] ?? 6000);
        $sshUsername = (string) ($env['sshUsername'] ?? '');
        if ($sshHost === '' || $sshPort < 1 || $sshUsername === '') {
            throw new RuntimeException('Cloud Shell environment did not return SSH connection details.');
        }

        $account->forceFill([
            'environment_state' => (string) ($env['state'] ?? 'RUNNING'),
            'environment_observed_at' => now(),
            'last_error_code' => null,
        ])->save();

        $ec = EC::createKey('nistp256');
        $keyParts = preg_split('/\s+/', trim($ec->getPublicKey()->toString('OpenSSH'))) ?: [];
        $publicKey = implode(' ', array_slice($keyParts, 0, 2));
        $this->addPublicKey($accessToken, $publicKey);

        $ssh = new SSH2($sshHost, $sshPort, 12);
        $ssh->setTimeout(60);
        if (! $ssh->login($sshUsername, $ec)) {
            $this->removePublicKey($accessToken, $publicKey);

            throw new RuntimeException("SSH authentication to Cloud Shell ({$sshUsername}@{$sshHost}:{$sshPort}) failed.");
        }

        $this->ensureRemoteRunnerInstalled($ssh);

        $cachePayload = json_encode([
            'ssh_host' => $sshHost,
            'ssh_port' => $sshPort,
            'ssh_username' => $sshUsername,
            'private_key' => $ec->toString('PKCS8'),
            'public_key' => $publicKey,
        ], JSON_THROW_ON_ERROR);
        Cache::put($cacheKey, Crypt::encryptString($cachePayload), self::SSH_CACHE_TTL_SECONDS);

        return [
            'ssh' => $ssh,
            'ssh_host' => $sshHost,
            'ssh_port' => $sshPort,
            'ssh_username' => $sshUsername,
            'access_token' => $accessToken,
            'public_key' => $publicKey,
            'from_cache' => false,
        ];
    }

    public function forgetCachedSession(WorkspaceCloudShellAccount $account): void
    {
        Cache::forget($this->sshCacheKey($account));
    }

    public function removePublicKey(string $accessToken, string $publicKey): void
    {
        if ($accessToken === '' || $publicKey === '') {
            return;
        }
        try {
            $endpoint = (string) config('cloud-shell.environment_endpoint').':removePublicKey';
            Http::acceptJson()->withToken($accessToken)->timeout(10)->post($endpoint, [
                'key' => $publicKey,
            ]);
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    /** @return array<string, mixed> */
    protected function ensureEnvironmentRunning(string $accessToken): array
    {
        $endpoint = (string) config('cloud-shell.environment_endpoint');
        $response = Http::acceptJson()->withToken($accessToken)->timeout(15)->get($endpoint);
        if (! $response->successful()) {
            throw new RuntimeException('Failed to inspect Cloud Shell environment (HTTP '.$response->status().').');
        }

        $env = $response->json();
        if (($env['state'] ?? null) === 'RUNNING' && ! empty($env['sshHost'])) {
            return $env;
        }

        $startResponse = Http::acceptJson()->withToken($accessToken)->timeout(15)->post($endpoint.':start', [
            'accessToken' => $accessToken,
        ]);
        if (! $startResponse->successful()) {
            throw new RuntimeException('Failed to start Cloud Shell environment (HTTP '.$startResponse->status().').');
        }

        $operationName = (string) ($startResponse->json('name') ?? '');
        if ($operationName !== '') {
            $this->pollOperation($accessToken, $operationName, 30);
        }

        $refreshed = Http::acceptJson()->withToken($accessToken)->timeout(15)->get($endpoint);
        if (! $refreshed->successful()) {
            throw new RuntimeException('Cloud Shell started but environment details could not be read.');
        }

        return $refreshed->json() ?? [];
    }

    protected function addPublicKey(string $accessToken, string $publicKey): void
    {
        $endpoint = (string) config('cloud-shell.environment_endpoint').':addPublicKey';
        $response = Http::acceptJson()->withToken($accessToken)->timeout(15)->post($endpoint, [
            'key' => $publicKey,
        ]);

        if ($response->status() === 409) {
            return;
        }
        if (! $response->successful()) {
            throw new RuntimeException('Cloud Shell rejected the ephemeral SSH public key (HTTP '.$response->status().').');
        }

        $operationName = (string) ($response->json('name') ?? '');
        if ($operationName !== '' && $response->json('done') !== true) {
            $this->pollOperation($accessToken, $operationName, 10);
        }
    }

    protected function pollOperation(string $accessToken, string $operationName, int $maxSeconds): void
    {
        $url = 'https://cloudshell.googleapis.com/v1/'.ltrim($operationName, '/');
        $deadline = time() + $maxSeconds;
        while (time() < $deadline) {
            $op = Http::acceptJson()->withToken($accessToken)->timeout(10)->get($url);
            if ($op->successful() && $op->json('done') === true) {
                if ($op->json('error')) {
                    throw new RuntimeException('Cloud Shell operation error: '.json_encode($op->json('error')));
                }

                return;
            }
            usleep(500000);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $placeholderRows
     * @return array{envelope_from: string, raw_message: string}
     */
    protected function renderRawMessage(
        string $headerTemplate,
        string $bodyTemplate,
        string $returnPathTemplate,
        array $placeholderRows,
        string $recipient,
        string $accountEmail,
        int $idx,
    ): array {
        $tags = [
            'to' => $recipient,
            'name' => explode('@', $recipient)[0],
            'date' => now()->toRfc2822String(),
            'negative' => '',
            'token' => '',
            'click_url' => '',
            'boundary' => Str::random(30),
            'domain' => substr(strrchr($accountEmail, '@') ?: '', 1),
            'ip' => 'cloud-shell',
            'rdns' => 'cloud-shell',
        ];
        $boundaryCache = [];
        $renderedHeader = trim($this->tagRenderer->render($headerTemplate, $tags, $placeholderRows, $idx, $boundaryCache));
        $renderedHeader = preg_replace("/(\r?\n){2,}/", "\r\n", $renderedHeader) ?? $renderedHeader;
        $renderedBody = $this->tagRenderer->render($bodyTemplate, $tags, $placeholderRows, $idx, $boundaryCache);
        $renderedReturnPath = trim($this->tagRenderer->render($returnPathTemplate, $tags, $placeholderRows, $idx, $boundaryCache));

        $fromAddress = $this->extractHeaderEmailAddress($renderedHeader, 'from');
        if ($fromAddress === '') {
            throw ValidationException::withMessages(['header' => 'Enter a valid From address in the message header.']);
        }
        $envelopeFrom = $renderedReturnPath !== '' ? $this->extractEmailAddress($renderedReturnPath) : $fromAddress;
        if ($envelopeFrom === '') {
            $envelopeFrom = $fromAddress;
        }

        $fromDomain = substr(strrchr($fromAddress, '@') ?: '@cloudshell.local', 1);
        if (! preg_match('/^to:/im', $renderedHeader)) {
            $renderedHeader .= "\r\nTo: {$recipient}";
        }
        if (! preg_match('/^date:/im', $renderedHeader)) {
            $renderedHeader .= "\r\nDate: ".now()->toRfc2822String();
        }
        if (! preg_match('/^message-id:/im', $renderedHeader)) {
            $renderedHeader .= "\r\nMessage-ID: <".Str::uuid()."@{$fromDomain}>";
        }
        if (! preg_match('/^mime-version:/im', $renderedHeader)) {
            $renderedHeader .= "\r\nMIME-Version: 1.0";
        }
        if (! preg_match('/^content-type:/im', $renderedHeader)) {
            $renderedHeader .= "\r\nContent-Type: text/html; charset=UTF-8";
        }

        $normalizedHeader = preg_replace("/\r?\n/", "\r\n", $renderedHeader) ?? $renderedHeader;
        $normalizedBody = preg_replace("/\r?\n/", "\r\n", $renderedBody) ?? $renderedBody;

        return [
            'envelope_from' => $envelopeFrom,
            'raw_message' => $normalizedHeader."\r\n\r\n".$normalizedBody,
        ];
    }

    /** @return array<string, mixed> */
    public function dispatchViaCloudShellSsh(SSH2 $ssh, string $envelopeFrom, string $recipient, string $rawMessage): array
    {
        $results = $this->dispatchBatchViaCloudShellSsh($ssh, [[
            'id' => '1',
            'envelope_from' => $envelopeFrom,
            'recipient' => $recipient,
            'raw_message' => $rawMessage,
        ]]);

        return $results['1'] ?? ['ok' => false, 'error' => 'Cloud Shell runner returned no result.'];
    }

    /**
     * Concurrent batch dispatch inside Cloud Shell via persistent runner script.
     *
     * @param  list<array{id: string, envelope_from: string, recipient: string, raw_message: string}>  $messages
     * @return array<string, array<string, mixed>>
     */
    public function dispatchBatchViaCloudShellSsh(SSH2 $ssh, array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $payloadB64 = base64_encode(json_encode($messages, JSON_THROW_ON_ERROR));
        $runnerPath = self::REMOTE_RUNNER_PATH;
        $runnerMissingMarker = '__ALPHALINK_CS_RUNNER_MISSING__';

        $cmd = "if [ -f {$runnerPath} ]; then printf '%s' ".escapeshellarg($payloadB64)." | python3 {$runnerPath}; else echo {$runnerMissingMarker}; fi";
        $rawOutput = trim((string) $ssh->exec($cmd));

        if (str_contains($rawOutput, $runnerMissingMarker)) {
            $this->ensureRemoteRunnerInstalled($ssh);
            $rawOutput = trim((string) $ssh->exec("printf '%s' ".escapeshellarg($payloadB64)." | python3 {$runnerPath}"));
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $rawOutput))));
        $lastLine = $lines !== [] ? $lines[count($lines) - 1] : '';
        $decoded = json_decode($lastLine, true);

        if (! is_array($decoded)) {
            $err = $rawOutput !== '' ? $rawOutput : 'Cloud Shell runner returned no JSON response.';
            $fallback = [];
            foreach ($messages as $m) {
                $fallback[$m['id']] = ['ok' => false, 'error' => $err];
            }

            return $fallback;
        }

        $byId = [];
        foreach ($decoded as $row) {
            if (is_array($row) && isset($row['id'])) {
                $byId[(string) $row['id']] = $row;
            }
        }

        return $byId;
    }

    protected function ensureRemoteRunnerInstalled(SSH2 $ssh): void
    {
        $runnerScript = <<<'PY'
import base64, concurrent.futures, json, os, smtplib, ssl, subprocess, sys, threading, time, urllib.request

IP_CACHE = '/tmp/.alphalink_cs_ip'
def get_egress_ip():
    try:
        if os.path.exists(IP_CACHE) and (time.time() - os.path.getmtime(IP_CACHE)) < 600:
            val = open(IP_CACHE).read().strip()
            if val:
                return val
    except Exception:
        pass
    try:
        with urllib.request.urlopen('https://api.ipify.org', timeout=2) as r:
            ip = r.read().decode('utf-8').strip()
            if ip:
                open(IP_CACHE, 'w').write(ip)
                return ip
    except Exception:
        pass
    return 'unknown'

mx_cache = {}
mx_lock = threading.Lock()

def resolve_mx(domain):
    with mx_lock:
        if domain in mx_cache:
            return mx_cache[domain]
    mx_hosts = []
    try:
        out = subprocess.check_output(['dig', '+short', 'MX', domain], text=True, timeout=4)
        records = []
        for line in out.splitlines():
            parts = line.strip().split()
            if len(parts) >= 2 and parts[0].isdigit():
                records.append((int(parts[0]), parts[1].rstrip('.')))
        records.sort(key=lambda x: x[0])
        mx_hosts = [h for _, h in records]
    except Exception:
        pass
    if not mx_hosts:
        mx_hosts = [domain]
    with mx_lock:
        mx_cache[domain] = mx_hosts
    return mx_hosts

egress_ip = get_egress_ip()

def send_one(item):
    mid = str(item['id'])
    env_from = item['envelope_from']
    rcpt = item['recipient']
    raw_msg = item['raw_message']
    domain = rcpt.split('@', 1)[1]
    mx_hosts = resolve_mx(domain)
    last_err = ''
    for mx in mx_hosts[:3]:
        try:
            with smtplib.SMTP(mx, 25, timeout=12) as server:
                server.ehlo('cloudshell.local')
                tls_used = False
                if server.has_extn('starttls'):
                    ctx = ssl.create_default_context()
                    try:
                        server.starttls(context=ctx)
                        server.ehlo('cloudshell.local')
                        tls_used = True
                    except ssl.SSLError:
                        unverified = ssl._create_unverified_context()
                        server.starttls(context=unverified)
                        server.ehlo('cloudshell.local')
                        tls_used = True
                server.sendmail(env_from, [rcpt], raw_msg.encode('utf-8'))
                return {
                    'id': mid,
                    'ok': True,
                    'mx_host': mx,
                    'egress_ip': egress_ip,
                    'tls': tls_used,
                    'smtp_code': 250,
                    'smtp_response': '2.0.0 Accepted by MX',
                }
        except smtplib.SMTPResponseException as e:
            return {
                'id': mid,
                'ok': False,
                'mx_host': mx,
                'egress_ip': egress_ip,
                'tls': False,
                'smtp_code': e.smtp_code,
                'smtp_response': e.smtp_error.decode('utf-8', 'ignore') if isinstance(e.smtp_error, bytes) else str(e.smtp_error),
            }
        except Exception as e:
            last_err = f'{type(e).__name__}: {e}'
    return {
        'id': mid,
        'ok': False,
        'mx_host': mx_hosts[0] if mx_hosts else domain,
        'egress_ip': egress_ip,
        'tls': False,
        'smtp_code': None,
        'error': last_err or 'All MX connection attempts failed',
    }

raw_in = sys.stdin.read().strip()
items = json.loads(base64.b64decode(raw_in).decode('utf-8'))
workers = min(10, max(1, len(items)))
with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
    results = list(pool.map(send_one, items))
print(json.dumps(results))
PY;

        $b64 = base64_encode($runnerScript);
        $runnerPath = self::REMOTE_RUNNER_PATH;
        $ssh->exec("mkdir -p ~/.alphalink && printf '%s' ".escapeshellarg($b64)." | base64 -d > {$runnerPath}");
    }

    private function sshCacheKey(WorkspaceCloudShellAccount $account): string
    {
        return 'cs_ssh_session:'.$account->getKey();
    }

    private function extractHeaderEmailAddress(string $header, string $name): string
    {
        if (preg_match('/^'.preg_quote($name, '/').':\s*(.+)$/im', $header, $matches) !== 1) {
            return '';
        }

        return $this->extractEmailAddress($matches[1]);
    }

    private function extractEmailAddress(string $value): string
    {
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $value, $matches) === 1) {
            return mb_strtolower(trim($matches[1]));
        }

        $trimmed = mb_strtolower(trim($value));

        return filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false ? $trimmed : '';
    }
}
