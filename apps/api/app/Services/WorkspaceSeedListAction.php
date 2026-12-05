<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSeedBouncedEmail;
use App\Models\WorkspaceSeedEmail;
use App\Models\WorkspaceSeedList;
use Illuminate\Support\Carbon;

class WorkspaceSeedListAction
{
    /** @param list<string> $emails */
    public function upload(WorkspaceSeedList $seedList, array $emails): int
    {
        $validEmails = array_values(array_filter(
            array_map(static fn (mixed $e): string => is_string($e) ? strtolower(trim($e)) : '', $emails),
            static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        ));
        if ($validEmails === []) {
            return 0;
        }

        // Prevent previously collected bounced seed emails from re-entering active seed lists.
        $bounced = WorkspaceSeedBouncedEmail::query()
            ->where('workspace_id', $seedList->workspace_id)
            ->whereIn('email', $validEmails)
            ->pluck('email')
            ->map(static fn (string $e): string => strtolower($e))
            ->all();

        $filtered = array_values(array_diff(array_unique($validEmails), $bounced));
        if ($filtered === []) {
            return 0;
        }

        $now = now();
        $rows = array_map(static fn (string $email): array => [
            'workspace_seed_list_id' => $seedList->getKey(),
            'email' => $email,
            'created_at' => $now,
            'updated_at' => $now,
        ], $filtered);

        return (int) WorkspaceSeedEmail::query()->insert($rows);
    }

    /**
     * @param  list<int|string>  $ids
     */
    public function removeEmails(WorkspaceSeedList $seedList, array $ids, bool $saveBounced = false, ?string $reason = null): int
    {
        if ($saveBounced) {
            $emails = $seedList->emails()->whereIn('id', $ids)->pluck('email')->all();
            if ($emails !== []) {
                $this->recordBouncedEmails(
                    (string) $seedList->workspace_id,
                    $emails,
                    'seed_list_bounce',
                    $seedList,
                    null,
                    $reason ?? 'Moved to Bounced Seed Emails from seed list',
                );
            }
        }

        return $seedList->emails()->whereIn('id', $ids)->delete();
    }

    public function cleanBouncedEmails(
        Workspace $workspace,
        User $actor,
        ManagedServer $server,
        string $date,
        bool $workspaceAdmin,
        PmtaRemoteConfiguration $remote,
    ): int {
        $archiveDate = Carbon::parse($date)->format('Y-m-d');
        $isNp = $server->mta_engine === 'np';

        if ($isNp) {
            $command = "grep -h 'status=bounced' /var/log/maillog /var/log/mail.log 2>/dev/null | sed -n 's/.*to=<\\([^>]*\\)>.*/\\1/p' | tr '[:upper:]' '[:lower:]' | sort -u";
        } else {
            $command = "cat /etc/pmta/bounced/archive/{$archiveDate}/* 2>/dev/null | awk -F, -v FPAT='[^,]*|\"[^\"]*\"' '\$5 ~ /-w/ {print \$12}' | tr '[:upper:]' '[:lower:]' | sort -u";
        }

        $output = trim((string) $remote->open($server)->exec($command));
        if ($output === '' || str_contains($output, 'No such file or directory')) {
            return 0;
        }

        $emails = array_values(array_filter(
            array_map(static fn (string $e): string => strtolower(trim($e)), explode("\n", $output)),
            static fn (string $e): bool => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false,
        ));
        if ($emails === []) {
            return 0;
        }

        $query = WorkspaceSeedEmail::query()
            ->with('seedList:id,name,workspace_id')
            ->whereHas('seedList', fn ($seedLists) => $seedLists->where('workspace_id', $workspace->getKey()))
            ->whereIn('email', $emails);

        if (! $workspaceAdmin) {
            $query->whereHas('seedList', fn ($seedLists) => $seedLists->where('user_id', $actor->getKey()));
        }

        $matched = $query->get();
        if ($matched->isEmpty()) {
            return 0;
        }

        foreach ($matched as $seedEmail) {
            $this->recordBouncedEmails(
                (string) $workspace->getKey(),
                [(string) $seedEmail->email],
                $isNp ? 'clean_np' : 'clean_pmta',
                $seedEmail->seedList,
                $server,
                "Bounced on {$server->name} ({$archiveDate})",
            );
        }

        return (int) WorkspaceSeedEmail::query()->whereIn('id', $matched->pluck('id')->all())->delete();
    }

    /** @param list<string> $emails */
    public function recordBouncedEmails(
        string $workspaceId,
        array $emails,
        string $source = 'manual',
        ?WorkspaceSeedList $seedList = null,
        ?ManagedServer $server = null,
        ?string $reason = null,
    ): int {
        $now = now();
        $count = 0;
        foreach ($emails as $raw) {
            $email = strtolower(trim((string) $raw));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            WorkspaceSeedBouncedEmail::query()->updateOrCreate(
                ['workspace_id' => $workspaceId, 'email' => $email],
                [
                    'workspace_seed_list_id' => $seedList?->getKey(),
                    'seed_list_name' => $seedList?->name,
                    'managed_server_id' => $server?->getKey(),
                    'server_name' => $server?->name,
                    'source' => $source,
                    'reason' => $reason,
                    'bounced_at' => $now,
                ],
            );
            $count++;
        }

        return $count;
    }
}
