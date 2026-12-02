<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\DomainProvider;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppFrontendProxySettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ZONE_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const A_RECORD_ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private User $owner;

    private Workspace $workspace;

    private DomainProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://cipherglobal.fun']);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['access_role' => User::ACCESS_ROLE_OWNER])->save();
        $this->workspace = Workspace::query()->create([
            'name' => 'Proxy Control',
            'slug' => 'proxy-control-'.Str::lower(Str::random(8)),
            'created_by' => $this->owner->getKey(),
        ]);
        $this->workspace->users()->attach($this->owner->getKey(), ['role' => 'owner']);
        $this->provider = DomainProvider::query()->create([
            'workspace_id' => $this->workspace->getKey(),
            'name' => 'App Cloudflare',
            'type' => 'cloudflare',
            'api_key' => 'synthetic-cloudflare-token',
            'is_active' => true,
        ]);
    }

    public function test_owner_can_enable_and_disable_only_the_apps_cloudflare_proxy_records(): void
    {
        $proxied = false;
        Http::fake(function (HttpRequest $request) use (&$proxied) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET' && $path === '/client/v4/zones') {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => self::ZONE_ID, 'name' => 'cipherglobal.fun']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if ($request->method() === 'GET' && $path === '/client/v4/zones/'.self::ZONE_ID.'/dns_records') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        [
                            'id' => self::A_RECORD_ID,
                            'type' => 'A',
                            'name' => 'cipherglobal.fun',
                            'content' => '198.51.100.42',
                            'ttl' => 1,
                            'proxied' => $proxied,
                        ],
                        [
                            'id' => 'cccccccccccccccccccccccccccccccc',
                            'type' => 'MX',
                            'name' => 'cipherglobal.fun',
                            'content' => 'mail.cipherglobal.fun',
                            'ttl' => 300,
                            'proxied' => false,
                        ],
                        [
                            'id' => 'dddddddddddddddddddddddddddddddd',
                            'type' => 'A',
                            'name' => 'mail.cipherglobal.fun',
                            'content' => '198.51.100.43',
                            'ttl' => 1,
                            'proxied' => false,
                        ],
                    ],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if ($request->method() === 'PUT'
                && $path === '/client/v4/zones/'.self::ZONE_ID.'/dns_records/'.self::A_RECORD_ID) {
                $proxied = (bool) $request->data()['proxied'];

                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => self::A_RECORD_ID,
                        'type' => 'A',
                        'name' => 'cipherglobal.fun',
                        'content' => '198.51.100.42',
                        'ttl' => 1,
                        'proxied' => $proxied,
                    ],
                ]);
            }

            return Http::response(['success' => false], 404);
        });

        $settingsUrl = route('console.app-settings.index', $this->workspace->getKey());
        $this->actingAs($this->owner)->get($settingsUrl)
            ->assertOk()
            ->assertSee('APP FRONTEND PROXY')
            ->assertSee('PROXY OFF')
            ->assertSee('Enable Cloudflare proxy')
            ->assertDontSee('synthetic-cloudflare-token');

        $updateUrl = route('console.app-settings.frontend-proxy.update', [
            $this->workspace->getKey(),
            $this->provider->getKey(),
        ]);
        $this->post($updateUrl, [
            'enabled' => '1',
        ])->assertRedirect();

        $this->get($settingsUrl.'?frontend_proxy_provider_id='.$this->provider->getKey())
            ->assertOk()
            ->assertSee('PROXY ON');

        $this->post($updateUrl, [
            'enabled' => '0',
        ])->assertRedirect();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/zones/'.self::ZONE_ID.'/dns_records/'.self::A_RECORD_ID)
            && $request->hasHeader('Authorization', 'Bearer synthetic-cloudflare-token')
            && $request->data() === [
                'type' => 'A',
                'name' => 'cipherglobal.fun',
                'content' => '198.51.100.42',
                'ttl' => 1,
                'proxied' => true,
            ]);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/zones/'.self::ZONE_ID.'/dns_records/'.self::A_RECORD_ID)
            && ($request->data()['proxied'] ?? null) === false);
        $this->assertSame(2, AuditEvent::query()->where('action', 'app.frontend_proxy_updated')->count());
        $this->assertFalse($proxied);
    }

    public function test_non_owner_cannot_change_the_app_frontend_proxy(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['access_role' => User::ACCESS_ROLE_ADMIN])->save();
        $this->workspace->users()->attach($admin->getKey(), ['role' => 'admin']);
        Http::fake();

        $this->actingAs($admin)->post(route('console.app-settings.frontend-proxy.update', [
            $this->workspace->getKey(),
            $this->provider->getKey(),
        ]), [
            'enabled' => '1',
        ])->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_frontend_proxy_route_rejects_a_non_integer_provider_id(): void
    {
        Http::fake();

        $this->actingAs($this->owner)
            ->post('/app/workspaces/'.$this->workspace->getKey().'/settings/frontend-proxy/not-an-integer', [
                'enabled' => '1',
            ])
            ->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(0, AuditEvent::query()->count());
    }
}
