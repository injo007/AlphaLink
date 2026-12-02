<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceCloudShellTestAttempt as Attempt;
use App\Services\CloudShell\CloudShellTestAttemptLedger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CloudShellTestAttemptLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const RECIPIENT = 'operator-test@example.test';

    public function test_reservation_is_scoped_idempotent_and_stores_no_plaintext_recipient(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $key = (string) Str::uuid();
        $recipient = hash('sha256', self::RECIPIENT);
        $message = hash('sha256', 'synthetic message');
        $attempt = $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, $key);
        $again = $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, $key);
        $this->assertSame($attempt->id, $again->id);
        $this->assertDatabaseCount('workspace_cloud_shell_test_attempts', 1);
        $this->assertSame($recipient, $attempt->recipient_sha256);
        $this->assertSame($message, $attempt->message_sha256);
        $this->assertStringNotContainsString(self::RECIPIENT, json_encode($attempt->getAttributes()));
        $this->assertSame(Attempt::STATUS_RESERVED, $attempt->status);
        $this->expectException(HttpException::class);
        $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, (string) Str::uuid());
    }

    public function test_outbound_claim_is_single_use_and_unknown_result_cannot_be_replayed(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $recipient = hash('sha256', self::RECIPIENT);
        $message = hash('sha256', 'synthetic message');
        $attempt = $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, (string) Str::uuid());
        $this->assertFalse($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, hash('sha256', 'altered')));
        $this->assertTrue($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
        $this->assertFalse($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
        $this->assertTrue($ledger->finish($workspace->id, $attempt->id, Attempt::STATUS_UNKNOWN, null));
        $this->assertFalse($ledger->finish($workspace->id, $attempt->id, Attempt::STATUS_ACCEPTED, 250));
        $this->assertFalse($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
        $this->expectException(HttpException::class);
        $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, (string) Str::uuid());
    }

    public function test_stale_claim_becomes_unknown_without_reclaiming(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $message = hash('sha256', 'synthetic message');
        $attempt = $ledger->reserve($user, $workspace->id, $account->id, $server->id, hash('sha256', self::RECIPIENT), $message, (string) Str::uuid());
        $this->assertTrue($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
        Attempt::query()->whereKey($attempt->id)->update(['outbound_claimed_at' => now()->subMinute()]);
        $this->assertSame(1, $ledger->expireStaleClaims($workspace->id, 30));
        $this->assertSame(0, $ledger->expireStaleClaims($workspace->id, 30));
        $this->assertSame(Attempt::STATUS_UNKNOWN, $attempt->fresh()->status);
        $this->assertFalse($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
    }

    public function test_revoked_account_cannot_be_claimed(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $message = hash('sha256', 'synthetic message');
        $attempt = $ledger->reserve($user, $workspace->id, $account->id, $server->id, hash('sha256', self::RECIPIENT), $message, (string) Str::uuid());
        $account->update(['authorization_status' => 'revoked']);
        $this->assertFalse($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
    }

    public function test_cross_workspace_and_unassigned_server_are_rejected_before_reservation(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        [$otherUser, $otherWorkspace, $otherServer] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $recipient = hash('sha256', self::RECIPIENT);
        $message = hash('sha256', 'synthetic message');

        try {
            $ledger->reserve($otherUser, $otherWorkspace->id, $account->id, $otherServer->id, $recipient, $message, (string) Str::uuid());
            $this->fail('A different workspace must not reserve this account.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('workspace_cloud_shell_test_attempts', 0);
        }

        $account->update(['managed_server_id' => null]);
        $this->expectException(HttpException::class);
        $ledger->reserve($user, $workspace->id, $account->id, $server->id, $recipient, $message, (string) Str::uuid());
    }

    public function test_deferred_result_is_not_replayed_and_smtp_code_must_match_outcome(): void
    {
        [$user, $workspace, $server, $account] = $this->fixture();
        $ledger = app(CloudShellTestAttemptLedger::class);
        $message = hash('sha256', 'synthetic message');
        $attempt = $ledger->reserve($user, $workspace->id, $account->id, $server->id, hash('sha256', self::RECIPIENT), $message, (string) Str::uuid());
        $this->assertTrue($ledger->claimOutbound($workspace->id, $account->id, $user->id, $attempt->id, $message));
        $this->assertTrue($ledger->finish($workspace->id, $attempt->id, Attempt::STATUS_DEFERRED, 451));
        $this->assertSame(451, $attempt->fresh()->smtp_reply_code);
        $this->assertFalse($ledger->finish($workspace->id, $attempt->id, Attempt::STATUS_ACCEPTED, 250));
        $this->expectException(HttpException::class);
        $ledger->finish($workspace->id, $attempt->id, Attempt::STATUS_ACCEPTED, 550);
    }

    /** @return array{User, Workspace, ManagedServer, WorkspaceCloudShellAccount} */
    private function fixture(): array
    {
        $user = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = Workspace::query()->create(['name' => 'Synthetic CS workspace', 'slug' => 'cs-'.Str::lower(Str::random(8)), 'created_by' => $user->id]);
        $workspace->users()->attach($user->id, ['role' => 'owner']);
        $server = $workspace->managedServers()->create([
            'name' => 'Synthetic PMTA', 'provider' => 'Fixture', 'ip_address' => '203.0.113.40',
            'ssh_port' => 22, 'ssh_username' => 'root', 'state' => 'verified',
            'is_active' => true, 'is_installed' => true, 'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', 'synthetic-server'), 'created_by' => $user->id,
        ]);
        $account = WorkspaceCloudShellAccount::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $user->id, 'managed_server_id' => $server->id,
            'google_subject' => 'synthetic-subject', 'email' => 'synthetic@example.test',
            'authorization_status' => 'authorized', 'environment_state' => 'unknown',
        ]);

        return [$user, $workspace, $server, $account];
    }
}
