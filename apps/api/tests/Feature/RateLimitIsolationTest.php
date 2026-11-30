<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RateLimitIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_generic_limits_are_isolated_per_route_for_the_same_signed_in_user(): void
    {
        Route::post('/__tests/rate-limit/first/{workspace}', static fn () => response()->noContent())
            ->middleware('throttle:2,1')
            ->name('tests.rate-limit.first');
        Route::post('/__tests/rate-limit/second', static fn () => response()->noContent())
            ->middleware('throttle:2,1')
            ->name('tests.rate-limit.second');

        $this->actingAs(User::factory()->create());

        $this->post('/__tests/rate-limit/first/workspace-one')->assertNoContent();
        $this->post('/__tests/rate-limit/first/workspace-one')->assertNoContent();
        $this->post('/__tests/rate-limit/first/workspace-one')->assertTooManyRequests();
        $this->post('/__tests/rate-limit/first/workspace-two')->assertNoContent();
        $this->post('/__tests/rate-limit/second')->assertNoContent();
    }

    public function test_campaign_and_warmup_action_limits_do_not_share_buckets(): void
    {
        $actor = User::factory()->make(['id' => 73421]);
        $workspaceId = '9b65ef45-9c9d-4baa-b2b7-6db13392fb18';
        $campaignId = '5c24e0a4-1159-41dc-b449-86a8c0ecc66e';
        $campaignDraftLimiter = RateLimiter::limiter('campaign-draft-write');
        $campaignSendLimiter = RateLimiter::limiter('campaign-send');

        $this->assertNotNull($campaignDraftLimiter);
        $this->assertNotNull($campaignSendLimiter);

        $campaignStore = $this->requestFor('console.campaigns.store', $actor, $workspaceId);
        $warmupStore = $this->requestFor('console.warmups.store', $actor, $workspaceId);
        $campaignSend = $this->requestFor('console.campaigns.send', $actor, $workspaceId, $campaignId);
        $warmupSend = $this->requestFor('console.warmups.send', $actor, $workspaceId, $campaignId);

        $this->assertNotSame($campaignDraftLimiter($campaignStore)->key, $campaignDraftLimiter($warmupStore)->key);
        $this->assertNotSame($campaignSendLimiter($campaignSend)->key, $campaignSendLimiter($warmupSend)->key);
        $this->assertSame(
            $campaignDraftLimiter($campaignStore)->key,
            $campaignDraftLimiter($this->requestFor('console.campaigns.store', $actor, $workspaceId))->key,
        );
    }

    private function requestFor(string $routeName, User $actor, string $workspaceId, ?string $campaignId = null): Request
    {
        $route = Route::getRoutes()->getByName($routeName);
        $this->assertNotNull($route);

        $uri = str_replace(
            ['{workspace}', '{campaign}'],
            [$workspaceId, $campaignId ?? ''],
            $route->uri(),
        );
        $request = Request::create('/'.$uri, 'POST');
        $route->bind($request);
        $request->setUserResolver(static fn (): User => $actor);
        $request->setRouteResolver(static fn (): object => $route);

        return $request;
    }
}
