<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignRecipientClaim;
use App\Models\CampaignRecipientSnapshotItem;
use App\Models\CampaignSendBatch;
use App\Models\CampaignSendRun;
use App\Services\Campaigns\CampaignAutoFailoverService;
use App\Services\Campaigns\CampaignDeliveryAttemptLifecycle;
use App\Services\Campaigns\CampaignSendMessageBuilder;
use App\Services\Campaigns\ClaimCampaignSendBatch;
use App\Services\Campaigns\FinalizeCampaignSendRun;
use App\Services\Campaigns\PmtaCampaignTestTransport;
use App\Services\Campaigns\ReclaimExpiredCampaignSendBatch;
use App\Services\Campaigns\SendRunPacing;
use App\Services\CloudShell\CloudShellDirectTestSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/** Deliver one bounded batch; the remaining run is continued by a delayed follow-up job. */
class ProcessCampaignSendRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 25;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public function __construct(public string $sendRunId)
    {
        $this->onQueue('campaign-sends');
    }

    public function handle(
        CampaignSendMessageBuilder $messageBuilder,
        PmtaCampaignTestTransport $transportFactory,
        ClaimCampaignSendBatch $claimer,
        CampaignDeliveryAttemptLifecycle $attemptLifecycle,
        ReclaimExpiredCampaignSendBatch $reclaimer,
        FinalizeCampaignSendRun $finalizer,
        SendRunPacing $pacing,
        CloudShellDirectTestSender $cloudShellSender,
    ): void {
        $lock = Cache::lock('campaign-send-run:'.$this->sendRunId, 660);
        if (! $lock->get()) {
            $this->release(1);

            return;
        }

        $run = null;
        try {
            $run = CampaignSendRun::query()->find($this->sendRunId);
            if (! $run || ! in_array($run->state, ['planned', 'running'], true)) {
                return;
            }

            $options = $run->execution_options ?? [];
            if ($pacing->deferUntil(
                $pacing->deadlineFromOptions($options),
                fn (int $seconds) => $this->release($seconds),
                static fn (int $microseconds) => usleep($microseconds),
            )) {
                return;
            }
            if (array_key_exists('next_batch_at_ms', $options) || array_key_exists('next_batch_at', $options)) {
                unset($options['next_batch_at_ms'], $options['next_batch_at']);
                $run->execution_options = $options;
                $run->save();
            }

            try {
                $context = $messageBuilder->assertReady($run);
            } catch (Throwable $exception) {
                $this->failRun($run, $exception);

                return;
            }

            $workerId = 'campaign-send-'.$run->getKey();
            $batch = $this->claimOrReclaim($run, $workerId, $claimer, $reclaimer);
            if ($batch === null) {
                $run->refresh();
                $snapshot = $run->recipientSnapshot()->first();
                if ($snapshot) {
                    $finalizer->reconcile($run, $snapshot, now());
                    $run->refresh();
                }
                if (in_array($run->state, ['planned', 'running'], true)) {
                    $this->release(20);
                }

                return;
            }

            if ($batch->state !== 'leased' || ! is_string($batch->lease_token)) {
                $run->refresh();
                if (in_array($run->state, ['planned', 'running'], true)) {
                    $this->dispatchContinuation($run, $context, $batch, $pacing);
                }

                return;
            }

            $leaseToken = $batch->lease_token;
            $transportByServer = [];
            $cloudShellSessions = [];
            $claims = $batch->recipientClaims()->where('state', 'claimed')->orderBy('position')->get();
            if (($context['route'] ?? '') === 'cloud_shell') {
                $this->processCloudShellBatch(
                    $run,
                    $batch,
                    $claims,
                    $context,
                    $messageBuilder,
                    $attemptLifecycle,
                    $cloudShellSender,
                    $workerId,
                    $leaseToken,
                );
            } else {
                $failoverTriggered = false;
                $activeDisabledSignature = json_encode($run->execution_options['disabled_domains'] ?? []);
                $lastPmtaPollAt = microtime(true);
                foreach ($claims as $claim) {
                    $run->refresh();
                    if ($run->state !== 'running') {
                        break;
                    }

                    if ((microtime(true) - $lastPmtaPollAt) >= 10.0) {
                        $lastPmtaPollAt = microtime(true);
                        app(CampaignAutoFailoverService::class)->inspectPmtaQueues($run, dispatchContinuation: false);
                        $run->refresh();
                        if ($run->state !== 'running') {
                            break;
                        }
                    }

                    $currentDisabledSignature = json_encode($run->execution_options['disabled_domains'] ?? []);
                    if ($currentDisabledSignature !== $activeDisabledSignature) {
                        $context = $messageBuilder->buildContext($run);
                        $activeDisabledSignature = $currentDisabledSignature;
                    }

                    $item = CampaignRecipientSnapshotItem::query()
                        ->where('workspace_id', $run->workspace_id)
                        ->where('snapshot_id', $run->recipient_snapshot_id)
                        ->whereKey($claim->snapshot_item_id)
                        ->with('address')
                        ->firstOrFail();
                    $recipient = (string) ($item->address?->email ?? '');
                    try {
                        $attempt = $attemptLifecycle->start(
                            (string) $run->getKey(),
                            (string) $batch->getKey(),
                            (string) $item->getKey(),
                            $workerId,
                            $leaseToken,
                            (string) Str::uuid(),
                        );
                    } catch (ValidationException $exception) {
                        if ($run->fresh()->state === 'stopped') {
                            break;
                        }

                        throw $exception;
                    }
                    $outcome = 'uncertain';
                    $transportCode = null;
                    $errorCode = null;
                    $response = null;
                    $attemptServerId = null;

                    try {
                        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                            throw new \UnexpectedValueException('The immutable recipient snapshot address is invalid.');
                        }
                        $message = $messageBuilder->build($context, $item, $recipient);
                        if (($context['route'] ?? '') === 'cloud_shell') {
                            $account = $message['cloud_shell_account'];
                            $accountId = (string) $account->getKey();
                            if (! isset($cloudShellSessions[$accountId])) {
                                $cloudShellSessions[$accountId] = $cloudShellSender->openSshSession($account);
                            }
                            $normalizedHeader = preg_replace("/\r?\n/", "\r\n", $message['header']) ?? $message['header'];
                            $normalizedBody = preg_replace("/\r?\n/", "\r\n", $message['body']) ?? $message['body'];
                            $csResult = $cloudShellSender->dispatchViaCloudShellSsh(
                                $cloudShellSessions[$accountId]['ssh'],
                                $message['envelope_from'],
                                $recipient,
                                $normalizedHeader."\r\n\r\n".$normalizedBody,
                            );
                            $smtpCode = $csResult['smtp_code'] ?? null;
                            $smtpResp = trim((string) ($csResult['smtp_response'] ?? $csResult['error'] ?? ''));
                            $egressIp = $csResult['egress_ip'] ?? 'unknown';
                            $mxHost = $csResult['mx_host'] ?? 'unknown';
                            $response = "Cloud Shell ({$egressIp}) -> {$mxHost}: {$smtpCode} {$smtpResp}";
                            if (($csResult['ok'] ?? false) === true) {
                                $outcome = 'accepted';
                                $transportCode = (string) ($smtpCode ?? '250');
                            } elseif (is_int($smtpCode) && $smtpCode >= 500 && $smtpCode < 600) {
                                $outcome = 'rejected';
                                $transportCode = (string) $smtpCode;
                                $errorCode = 'SMTP_'.$smtpCode;
                            } else {
                                $outcome = 'uncertain';
                                $transportCode = $smtpCode !== null ? (string) $smtpCode : null;
                                $errorCode = 'CLOUD_SHELL_DELIVERY_UNCERTAIN';
                            }
                        } else {
                            $serverId = (string) $message['server']->getKey();
                            $attemptServerId = $serverId;
                            if (! isset($transportByServer[$serverId])) {
                                $transport = $transportFactory->forServer($message['server'], (int) $context['port']);
                                $transport->start();
                                $transportByServer[$serverId] = $transport;
                            }

                            $raw = new RawMessage($message['header']."\r\n\r\n".$message['body']);
                            $envelope = new Envelope(new Address($message['envelope_from']), [new Address($recipient)]);
                            (new SymfonyMailer($transportByServer[$serverId]))->send($raw, $envelope);
                            $outcome = 'accepted';
                            $transportCode = '250';
                        }
                    } catch (Throwable $exception) {
                        $response = $exception->getMessage();
                        if ($exception instanceof UnexpectedResponseException && $exception->getCode() >= 400 && $exception->getCode() <= 599) {
                            $outcome = 'rejected';
                            $transportCode = (string) $exception->getCode();
                            $errorCode = 'SMTP_'.$exception->getCode();
                        } elseif ($exception instanceof \UnexpectedValueException || $exception instanceof ValidationException) {
                            $outcome = 'rejected';
                            $errorCode = 'MESSAGE_VALIDATION';
                        } else {
                            // A network failure after SMTP DATA can mean PMTA accepted it; never retry an ambiguous attempt.
                            $outcome = 'uncertain';
                            $errorCode = 'SMTP_TRANSPORT_UNCERTAIN';
                        }
                        foreach ($transportByServer as $serverId => $transport) {
                            if ($attemptServerId === (string) $serverId) {
                                try {
                                    $transport->stop();
                                } catch (Throwable) {
                                }
                                unset($transportByServer[$serverId]);
                            }
                        }
                    }

                    $attemptVmtaTag = $this->formatAttemptVmtaTag($message);
                    if ($attemptVmtaTag !== '') {
                        $baseCode = $transportCode !== null && $transportCode !== '' ? $transportCode : strtoupper($outcome);
                        $maxTagLen = max(1, 48 - strlen($baseCode) - 1);
                        $transportCode = $baseCode.':'.substr($attemptVmtaTag, 0, $maxTagLen);
                    }

                    $attemptLifecycle->recordOutcome(
                        (string) $run->getKey(),
                        (string) $attempt->getKey(),
                        $workerId,
                        $leaseToken,
                        $outcome,
                        $transportCode,
                        $run->getKey().':'.$item->getKey(),
                        $response,
                        $errorCode,
                    );
                    $this->updateCampaignProgress($run);

                    if ($outcome !== 'accepted') {
                        $failoverTarget = $attemptVmtaTag !== '' ? $attemptVmtaTag : (string) ($message['domain'] ?? '');
                        if ($failoverTarget !== '') {
                            $failover = app(CampaignAutoFailoverService::class)->recordAttemptError(
                                $run,
                                $failoverTarget,
                                (string) ($response ?? $errorCode ?? ''),
                                $message['server'] ?? null,
                                dispatchContinuation: false,
                            );
                            if ($failover['triggered']) {
                                $failoverTriggered = true;
                                break;
                            }
                        }
                    }
                }
            }

            foreach ($transportByServer as $transport) {
                try {
                    $transport->stop();
                } catch (Throwable) {
                }
            }

            $run->refresh();
            if (in_array($run->state, ['planned', 'running'], true)) {
                $snapshot = $run->recipientSnapshot()->first();
                if ($snapshot) {
                    $finalizer->reconcile($run, $snapshot, now());
                }
                $run->refresh();
            }
            if (! ($failoverTriggered ?? false) && ($context['route'] ?? '') !== 'cloud_shell' && in_array($run->state, ['planned', 'running'], true)) {
                app(CampaignAutoFailoverService::class)->inspectPmtaQueues($run, dispatchContinuation: false);
                $run->refresh();
            }
            if (in_array($run->state, ['planned', 'running'], true)) {
                $this->dispatchContinuation($run, $context, $batch, $pacing);
            }
        } catch (Throwable $exception) {
            if ($run instanceof CampaignSendRun) {
                $this->failRun($run, $exception);
            }

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    private function claimOrReclaim(
        CampaignSendRun $run,
        string $workerId,
        ClaimCampaignSendBatch $claimer,
        ReclaimExpiredCampaignSendBatch $reclaimer,
    ): ?CampaignSendBatch {
        $expired = CampaignSendBatch::query()
            ->where('send_run_id', $run->getKey())
            ->where('state', 'leased')
            ->where('lease_expires_at', '<=', now())
            ->orderBy('batch_number')
            ->first();
        if ($expired) {
            $reclaimed = $reclaimer->reclaim((string) $expired->getKey(), $workerId, leaseSeconds: 900);
            if ($reclaimed) {
                return $reclaimed;
            }
        }

        $activeLease = CampaignSendBatch::query()
            ->where('send_run_id', $run->getKey())
            ->where('state', 'leased')
            ->where('lease_expires_at', '>', now())
            ->exists();
        if ($activeLease) {
            return null;
        }

        $setup = data_get($run->revision?->payload, 'send_setup', []);
        $parameters = [...$setup, ...(array) ($setup['parameters'] ?? [])];
        $sleepEmail = max(0, (int) ($parameters['sleep_email'] ?? 0));
        $sleepIp = max(0, (int) ($parameters['sleep_ip'] ?? 0));
        $run->loadMissing('campaign');
        if ($run->campaign?->kind === 'drop') {
            $batchSize = min(1000, max(1, (int) ($parameters['batch'] ?? 1000)));
        } elseif ($sleepEmail > 0) {
            $batchSize = 1;
        } elseif ($sleepIp > 0) {
            $batchSize = min(1000, max(1, (int) ($parameters['fraction_ip'] ?? 1)));
        } else {
            $batchSize = 25;
        }

        return $claimer->claim(
            (string) $run->getKey(),
            $workerId,
            (string) Str::uuid(),
            batchSize: $batchSize,
            leaseSeconds: 900,
        );
    }

    private function dispatchContinuation(CampaignSendRun $run, array $context, CampaignSendBatch $batch, SendRunPacing $pacing): void
    {
        $setup = $context['setup'];
        $parameters = [...$setup, ...(array) ($setup['parameters'] ?? [])];
        $run->loadMissing('campaign');
        if ($run->campaign?->kind === 'drop') {
            $delayMilliseconds = max(0, (int) ($parameters['delay'] ?? 0));
        } else {
            $delayMilliseconds = max(0, (int) ($parameters['sleep_email'] ?? 0));
            $fraction = max(1, (int) ($parameters['fraction_ip'] ?? 1));
            if ((int) ($parameters['sleep_ip'] ?? 0) > 0 && ((int) $batch->last_position - (int) $run->start_position + 1) % $fraction === 0) {
                $delayMilliseconds += (int) $parameters['sleep_ip'];
            }
        }

        $options = $run->execution_options ?? [];
        unset($options['next_batch_at'], $options['next_batch_at_ms']);
        $deadlineMilliseconds = $pacing->deadlineAfter($delayMilliseconds);
        if ($deadlineMilliseconds !== null) {
            $options['next_batch_at_ms'] = $deadlineMilliseconds;
            $options['next_batch_at'] = $pacing->iso8601Deadline($deadlineMilliseconds);
        }
        $run->execution_options = $options;
        $run->save();

        $job = self::dispatch((string) $run->getKey())->onQueue('campaign-sends');
        $queueDelaySeconds = $pacing->queueDelaySeconds($delayMilliseconds);
        if ($queueDelaySeconds > 0) {
            $job->delay(now()->addSeconds($queueDelaySeconds));
        }
    }

    private function updateCampaignProgress(CampaignSendRun $run): void
    {
        $run->refresh();
        $processed = (int) $run->accepted_count + (int) $run->rejected_count
            + (int) $run->suppressed_count + (int) $run->uncertain_count;
        $percent = $run->recipient_count > 0 ? min(100, (int) floor($processed * 100 / $run->recipient_count)) : 0;
        Campaign::query()->where('workspace_id', $run->workspace_id)->whereKey($run->campaign_id)->update(['send_progress' => $percent]);
    }

    private function failRun(CampaignSendRun $run, Throwable $exception): void
    {
        report($exception);
        DB::transaction(function () use ($run, $exception): void {
            $locked = CampaignSendRun::query()->whereKey($run->getKey())->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->state, ['planned', 'running'], true)) {
                return;
            }
            $options = $locked->execution_options ?? [];
            $options['failure_code'] = $exception instanceof ValidationException ? 'CAMPAIGN_SEND_NOT_READY' : 'CAMPAIGN_SEND_WORKER_ERROR';
            $locked->execution_options = $options;
            $hasDeliveryHistory = (int) $locked->accepted_count > 0
                || (int) $locked->rejected_count > 0
                || (int) $locked->suppressed_count > 0
                || (int) $locked->uncertain_count > 0
                || $locked->deliveryAttempts()->exists();
            $locked->state = $hasDeliveryHistory ? 'needs_review' : 'failed';
            $locked->completed_at = now();
            $locked->save();
        });
    }

    /**
     * @param  Collection<int, CampaignRecipientClaim>  $claims
     * @param  array<string, mixed>  $context
     */
    private function processCloudShellBatch(
        CampaignSendRun $run,
        CampaignSendBatch $batch,
        $claims,
        array $context,
        CampaignSendMessageBuilder $messageBuilder,
        CampaignDeliveryAttemptLifecycle $attemptLifecycle,
        CloudShellDirectTestSender $cloudShellSender,
        string $workerId,
        string $leaseToken,
    ): void {
        $sessions = [];
        $buffers = [];

        $flush = function (string $accountId) use (&$sessions, &$buffers, $run, $attemptLifecycle, $cloudShellSender, $workerId, $leaseToken): void {
            $entries = $buffers[$accountId] ?? [];
            if ($entries === []) {
                return;
            }
            unset($buffers[$accountId]);

            $payloads = array_map(static fn (array $e): array => [
                'id' => $e['id'],
                'envelope_from' => $e['envelope_from'],
                'recipient' => $e['recipient'],
                'raw_message' => $e['raw_message'],
            ], $entries);

            $results = [];
            try {
                if (! isset($sessions[$accountId])) {
                    $sessions[$accountId] = $cloudShellSender->openSshSession($entries[0]['account']);
                }
                $results = $cloudShellSender->dispatchBatchViaCloudShellSsh($sessions[$accountId]['ssh'], $payloads);
            } catch (Throwable $exception) {
                if (! empty($sessions[$accountId]['from_cache'])) {
                    $cloudShellSender->forgetCachedSession($entries[0]['account']);
                    unset($sessions[$accountId]);
                    try {
                        $sessions[$accountId] = $cloudShellSender->openSshSession($entries[0]['account']);
                        $results = $cloudShellSender->dispatchBatchViaCloudShellSsh($sessions[$accountId]['ssh'], $payloads);
                    } catch (Throwable $retryException) {
                        foreach ($entries as $entry) {
                            $results[$entry['id']] = ['ok' => false, 'error' => $retryException->getMessage()];
                        }
                    }
                } else {
                    foreach ($entries as $entry) {
                        $results[$entry['id']] = ['ok' => false, 'error' => $exception->getMessage()];
                    }
                }
            }

            foreach ($entries as $entry) {
                $csResult = $results[$entry['id']] ?? ['ok' => false, 'error' => 'Missing runner result'];
                $smtpCode = $csResult['smtp_code'] ?? null;
                $smtpResp = trim((string) ($csResult['smtp_response'] ?? $csResult['error'] ?? ''));
                $egressIp = $csResult['egress_ip'] ?? 'unknown';
                $mxHost = $csResult['mx_host'] ?? 'unknown';
                $response = "Cloud Shell ({$egressIp}) -> {$mxHost}: {$smtpCode} {$smtpResp}";
                $errorCode = null;
                if (($csResult['ok'] ?? false) === true) {
                    $outcome = 'accepted';
                    $transportCode = (string) ($smtpCode ?? '250');
                } elseif (is_int($smtpCode) && $smtpCode >= 500 && $smtpCode < 600) {
                    $outcome = 'rejected';
                    $transportCode = (string) $smtpCode;
                    $errorCode = 'SMTP_'.$smtpCode;
                } else {
                    $outcome = 'uncertain';
                    $transportCode = $smtpCode !== null ? (string) $smtpCode : null;
                    $errorCode = 'CLOUD_SHELL_DELIVERY_UNCERTAIN';
                }

                $attemptLifecycle->recordOutcome(
                    (string) $run->getKey(),
                    $entry['attempt_id'],
                    $workerId,
                    $leaseToken,
                    $outcome,
                    $transportCode,
                    $run->getKey().':'.$entry['item_id'],
                    $response,
                    $errorCode,
                );
            }
            $this->updateCampaignProgress($run);
        };

        try {
            foreach ($claims as $claim) {
                $run->refresh();
                if ($run->state !== 'running') {
                    break;
                }

                $item = CampaignRecipientSnapshotItem::query()
                    ->where('workspace_id', $run->workspace_id)
                    ->where('snapshot_id', $run->recipient_snapshot_id)
                    ->whereKey($claim->snapshot_item_id)
                    ->with('address')
                    ->firstOrFail();
                $recipient = (string) ($item->address?->email ?? '');

                try {
                    $attempt = $attemptLifecycle->start(
                        (string) $run->getKey(),
                        (string) $batch->getKey(),
                        (string) $item->getKey(),
                        $workerId,
                        $leaseToken,
                        (string) Str::uuid(),
                    );
                } catch (ValidationException $exception) {
                    if ($run->fresh()->state === 'stopped') {
                        break;
                    }
                    throw $exception;
                }

                try {
                    if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                        throw new \UnexpectedValueException('The immutable recipient snapshot address is invalid.');
                    }
                    $message = $messageBuilder->build($context, $item, $recipient);
                    $account = $message['cloud_shell_account'];
                    $accountId = (string) $account->getKey();
                    $normalizedHeader = preg_replace("/\r?\n/", "\r\n", $message['header']) ?? $message['header'];
                    $normalizedBody = preg_replace("/\r?\n/", "\r\n", $message['body']) ?? $message['body'];

                    $buffers[$accountId][] = [
                        'id' => (string) $attempt->getKey(),
                        'attempt_id' => (string) $attempt->getKey(),
                        'item_id' => (string) $item->getKey(),
                        'account' => $account,
                        'envelope_from' => $message['envelope_from'],
                        'recipient' => $recipient,
                        'raw_message' => $normalizedHeader."\r\n\r\n".$normalizedBody,
                    ];

                    if (count($buffers[$accountId]) >= 20) {
                        $flush($accountId);
                    }
                } catch (Throwable $exception) {
                    $attemptLifecycle->recordOutcome(
                        (string) $run->getKey(),
                        (string) $attempt->getKey(),
                        $workerId,
                        $leaseToken,
                        'rejected',
                        null,
                        $run->getKey().':'.$item->getKey(),
                        $exception->getMessage(),
                        'MESSAGE_VALIDATION',
                    );
                    $this->updateCampaignProgress($run);
                }
            }

            foreach (array_keys($buffers) as $accountId) {
                $flush($accountId);
            }
        } finally {
            foreach ($sessions as $session) {
                try {
                    $session['ssh']->disconnect();
                } catch (Throwable) {
                }
            }
        }
    }

    private function formatAttemptVmtaTag(array $message): string
    {
        $route = is_array($message['route'] ?? null) ? $message['route'] : [];
        $candidates = [
            $route['username'] ?? null,
            $route['name'] ?? null,
            $route['pmta_name'] ?? null,
            $message['domain'] ?? null,
            $route['ip'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) ($candidate ?? ''));
            if ($value === '') {
                continue;
            }
            if (preg_match('/(?:^|-)([A-Za-z]+_[A-Za-z0-9_]+)$/', $value, $matches) === 1) {
                $value = $matches[1];
            }
            $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '', $value) ?? '';
            if ($sanitized !== '') {
                return $sanitized;
            }
        }

        return '';
    }
}
