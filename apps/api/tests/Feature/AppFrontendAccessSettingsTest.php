<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppFrontendAccessSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'infrastructure.app_access.helper_path' => '/usr/local/sbin/alphalink-app-access',
            'infrastructure.app_access.use_sudo' => true,
        ]);
        $this->owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $this->workspace = Workspace::query()->create([
            'name' => 'Frontend Access',
            'slug' => 'frontend-access-'.Str::lower(Str::random(8)),
            'created_by' => $this->owner->getKey(),
        ]);
        $this->workspace->users()->attach($this->owner->getKey(), ['role' => 'owner']);
    }

    public function test_owner_sees_the_actual_nginx_access_state_without_cloudflare_controls(): void
    {
        Process::fake(fn () => Process::result(output: "required\n"));

        $this->actingAs($this->owner)
            ->get(route('clean.console.app-settings.index'))
            ->assertOk()
            ->assertSee('LOGIN ACCESS PROXY')
            ->assertSee('PROXY REQUIRED')
            ->assertSee('Allow access from anywhere')
            ->assertSee('Require access proxy')
            ->assertDontSee('Cloudflare proxy');

        Process::assertRan([
            '/usr/bin/sudo',
            '-n',
            '/usr/local/sbin/alphalink-app-access',
            'status',
        ]);
    }

    public function test_owner_can_allow_direct_access_and_the_change_is_audited(): void
    {
        Process::fake(fn () => Process::result(output: "direct\n"));

        $this->actingAs($this->owner)
            ->post(route('clean.console.app-settings.frontend-access.update'), [
                'proxy_required' => '0',
            ])
            ->assertRedirect(route('clean.console.app-settings.index'))
            ->assertSessionHas('status', 'Direct access is enabled. AlphaLink can be opened from any network.');

        Process::assertRan([
            '/usr/bin/sudo',
            '-n',
            '/usr/local/sbin/alphalink-app-access',
            'allow-direct',
        ]);
        $audit = AuditEvent::query()->where('action', 'app.frontend_access_updated')->sole();
        $this->assertFalse($audit->properties['proxy_required']);
    }

    public function test_owner_can_restore_proxy_required_access_and_the_change_is_audited(): void
    {
        Process::fake(fn () => Process::result(output: "required\n"));

        $this->actingAs($this->owner)
            ->post(route('clean.console.app-settings.frontend-access.update'), [
                'proxy_required' => '1',
            ])
            ->assertRedirect(route('clean.console.app-settings.index'))
            ->assertSessionHas('status', 'Proxy-only access is enabled. Direct requests are blocked by Nginx.');

        Process::assertRan([
            '/usr/bin/sudo',
            '-n',
            '/usr/local/sbin/alphalink-app-access',
            'require-proxy',
        ]);
        $audit = AuditEvent::query()->where('action', 'app.frontend_access_updated')->sole();
        $this->assertTrue($audit->properties['proxy_required']);
    }

    public function test_non_owner_cannot_change_global_frontend_access(): void
    {
        $admin = User::factory()->create(['access_role' => User::ACCESS_ROLE_ADMIN]);
        $this->workspace->users()->attach($admin->getKey(), ['role' => 'admin']);
        Process::fake();

        $this->actingAs($admin)
            ->post(route('clean.console.app-settings.frontend-access.update'), [
                'proxy_required' => '0',
            ])
            ->assertForbidden();

        Process::assertNothingRan();
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_failed_nginx_change_does_not_write_an_audit_event(): void
    {
        Process::fake(fn () => Process::result(errorOutput: 'synthetic failure', exitCode: 1));

        $this->actingAs($this->owner)
            ->from(route('clean.console.app-settings.index'))
            ->post(route('clean.console.app-settings.frontend-access.update'), [
                'proxy_required' => '0',
            ])
            ->assertRedirect(route('clean.console.app-settings.index'))
            ->assertSessionHasErrors('frontend_access');

        $this->assertSame(0, AuditEvent::query()->count());
    }
}
