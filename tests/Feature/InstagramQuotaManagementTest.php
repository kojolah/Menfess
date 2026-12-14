<?php

namespace Tests\Feature;

use App\Livewire\Menfess\CreateMenfess;
use App\Models\Category;
use App\Models\InstagramQuotaState;
use App\Models\Menfess;
use App\Models\PublicationJob;
use App\Models\User;
use App\Models\Wallet;
use App\Services\PublicationEligibilityService;
use App\Services\Publishing\InstagramGraphPublisher;
use App\Services\Publishing\InstagramQuotaService;
use App\Services\Publishing\PublicationNeedsReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class InstagramQuotaManagementTest extends TestCase
{
    use RefreshDatabase;

    private InstagramQuotaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(InstagramQuotaService::class);

        config([
            'services.meta.instagram_account_id' => '123456789',
            'services.meta.instagram_access_token' => 'test-meta-token',
            'services.meta.graph_version' => 'v25.0',
            'menfess.publisher_mode' => 'live',
        ]);
    }

    // --- getState ---

    public function test_get_state_creates_singleton_on_first_call(): void
    {
        $this->assertSame(0, InstagramQuotaState::count());

        $state = $this->service->getState();

        $this->assertSame(1, InstagramQuotaState::count());
        $this->assertSame(1, $state->id);
        $this->assertSame(0, $state->quota_usage);
        $this->assertSame(50, $state->quota_total);
        $this->assertSame('unknown', $state->status);
        $this->assertNull($state->synced_at);
    }

    public function test_get_state_returns_existing_singleton_on_subsequent_calls(): void
    {
        $this->service->getState();
        $this->service->getState();

        $this->assertSame(1, InstagramQuotaState::count());
    }

    // --- syncFromMeta ---

    public function test_sync_updates_state_on_successful_meta_response(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 20,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $result = $this->service->syncFromMeta('test');

        $state = $this->service->getState();
        $this->assertSame('ok', $result['status']);
        $this->assertSame(20, $result['quota_usage']);
        $this->assertSame(50, $result['quota_total']);
        $this->assertSame(30, $result['quota_remaining']);
        $this->assertSame('ok', $state->status);
        $this->assertNull($state->last_error);
    }

    public function test_sync_retries_transient_meta_unknown_error_then_persists_verified_quota(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence('graph.instagram.com/*')
            ->push([
                'error' => [
                    'message' => 'An unknown error has occurred.',
                    'code' => 1,
                    'fbtrace_id' => 'trace-first-attempt',
                ],
            ], 500)
            ->push([
                'data' => [[
                    'quota_usage' => 21,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200);

        $result = $this->service->syncFromMeta('test');

        Http::assertSentCount(2);
        $this->assertSame('ok', $result['status']);
        $this->assertSame(21, $result['quota_usage']);
        $this->assertNotNull($result['synced_at']);
    }

    public function test_persistent_meta_unknown_error_preserves_snapshot_and_logs_trace_id(): void
    {
        $syncedAt = now()->subMinutes(20);
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 14,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => $syncedAt,
        ]);
        Log::spy();
        Http::preventStrayRequests();
        Http::fakeSequence('graph.instagram.com/*')
            ->push([
                'error' => [
                    'message' => 'An unknown error has occurred.',
                    'code' => 1,
                    'fbtrace_id' => 'trace-persistent-error',
                ],
            ], 500)
            ->push([
                'error' => [
                    'message' => 'An unknown error has occurred.',
                    'code' => 1,
                    'fbtrace_id' => 'trace-persistent-error',
                ],
            ], 500);

        $result = $this->service->syncFromMeta('test');
        $state = $this->service->getState();

        Http::assertSentCount(2);
        $this->assertSame('degraded_paused', $result['status']);
        $this->assertSame(14, $state->quota_usage);
        $this->assertEquals($syncedAt->timestamp, $state->synced_at->timestamp);
        Log::shouldHaveReceived('warning')->once()->with(
            'Instagram publishing quota sync rejected by Meta.',
            \Mockery::on(fn (array $context): bool => ($context['error_code'] ?? null) === 1
                && ($context['fbtrace_id'] ?? null) === 'trace-persistent-error'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'test-meta-token')),
        );
    }

    public function test_sync_marks_exhausted_when_quota_full(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 50,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $result = $this->service->syncFromMeta('test');

        $this->assertSame('exhausted', $result['status']);
        $this->assertSame(0, $result['quota_remaining']);
    }

    public function test_sync_marks_warning_when_quota_above_90_percent(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 46,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $result = $this->service->syncFromMeta('test');

        $this->assertSame('warning', $result['status']);
    }

    public function test_sync_marks_auth_error_on_401(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'error' => ['message' => 'Invalid OAuth access token', 'code' => 190, 'type' => 'OAuthException'],
            ], 401),
        ]);

        $result = $this->service->syncFromMeta('test');

        $this->assertSame('auth_error', $result['status']);
    }

    public function test_sync_error_does_not_change_last_verified_usage_or_snapshot_time(): void
    {
        $syncedAt = now()->subMinutes(4);
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 17,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => $syncedAt,
        ]);
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'error' => ['code' => 9, 'error_subcode' => 2207042, 'message' => 'User is performing too many actions.', 'type' => 'OAuthException'],
            ], 400),
        ]);

        $result = $this->service->syncFromMeta('test');

        $state = $this->service->getState();
        $this->assertSame('degraded_paused', $result['status']);
        $this->assertSame(17, $result['quota_usage']);
        $this->assertSame(50, $result['quota_total']);
        $this->assertSame('degraded_paused', $state->status);
        $this->assertSame(17, $state->quota_usage);
        $this->assertEquals($syncedAt->timestamp, $state->synced_at->timestamp);
    }

    public function test_successful_but_malformed_meta_response_preserves_last_valid_snapshot(): void
    {
        $syncedAt = now()->subMinutes(3);
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 12,
            'quota_total' => 60,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => $syncedAt,
        ]);
        Http::fake([
            'graph.instagram.com/*' => Http::response(['data' => [['quota_usage' => 50, 'config' => []]]], 200),
        ]);

        $result = $this->service->syncFromMeta('test');
        $state = $this->service->getState();

        $this->assertSame('degraded_operational', $result['status']);
        $this->assertSame(12, $result['quota_usage']);
        $this->assertSame(60, $result['quota_total']);
        $this->assertSame(12, $state->quota_usage);
        $this->assertEquals($syncedAt->timestamp, $state->synced_at->timestamp);
        $this->assertStringContainsString('did not contain valid', (string) $state->last_error);
    }

    public function test_first_live_snapshot_is_not_marked_fresh_before_meta_confirms_it(): void
    {
        $state = $this->service->getState();

        $this->assertFalse($this->service->isStateFresh($state));
        $this->assertFalse($this->service->isAvailable($state));
    }

    public function test_livewire_quota_error_does_not_claim_the_meta_limit_is_full(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 11,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'degraded_paused',
            'last_error' => 'Meta quota sync failed.',
            'synced_at' => now()->subMinutes(20),
        ]);

        Livewire::actingAs(User::factory()->create())
            ->test(CreateMenfess::class)
            ->assertSee('Kuota Instagram sementara tidak dapat diverifikasi')
            ->assertSee('11/50')
            ->assertDontSee('50/50');
    }

    public function test_sync_marks_degraded_paused_when_connection_fails_and_snapshot_is_stale(): void
    {
        // Create a stale state (older than freshness threshold)
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 10,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now()->subMinutes(InstagramQuotaService::FRESHNESS_MINUTES + 5),
        ]);

        Http::fake([
            'graph.instagram.com/*' => Http::sequence()->pushStatus(500),
        ]);

        $result = $this->service->syncFromMeta('test');

        $this->assertSame('degraded_paused', $result['status']);
    }

    public function test_sync_does_not_expose_access_token_in_last_error(): void
    {
        $sensitiveToken = 'EAAtest-token-should-not-appear';
        config(['services.meta.instagram_access_token' => $sensitiveToken]);

        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'error' => ['message' => 'Error with token '.$sensitiveToken, 'code' => 200],
            ], 400),
        ]);

        $this->service->syncFromMeta('test');
        $state = $this->service->getState();

        $this->assertStringNotContainsString($sensitiveToken, (string) $state->last_error);
        $this->assertStringContainsString('[redacted]', (string) $state->last_error);
    }

    // --- isAvailable ---

    public function test_is_available_returns_true_when_quota_ok_and_fresh(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 10,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now()->subMinutes(5),
        ]);

        $this->assertTrue($this->service->isAvailable());
    }

    public function test_is_available_returns_false_when_quota_exhausted(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 50,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'exhausted',
            'synced_at' => now()->subMinutes(5),
        ]);

        $this->assertFalse($this->service->isAvailable());
    }

    public function test_is_available_returns_false_when_snapshot_is_stale_in_live_mode(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 5,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now()->subMinutes(InstagramQuotaService::FRESHNESS_MINUTES + 1),
        ]);

        $this->assertFalse($this->service->isAvailable());
    }

    public function test_is_available_returns_false_when_auth_error(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 5,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'auth_error',
            'synced_at' => now()->subMinutes(1),
        ]);

        $this->assertFalse($this->service->isAvailable());
    }

    // --- getEffectiveRemainingSlots ---

    private function makeInstagramJob(string $status = 'pending', string $key = 'test-inflight'): PublicationJob
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Cat-'.$key, 'slug' => 'cat-'.$key, 'is_active' => true, 'sort_order' => 0]);
        $menfess = Menfess::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'body' => 'Test menfess',
            'platforms' => ['instagram'],
            'status' => 'approved',
            'filter_status' => 'passed',
            'censored_count' => 0,
        ]);

        return PublicationJob::create([
            'menfess_id' => $menfess->id,
            'platform' => 'instagram',
            'status' => $status,
            'tokens_reserved' => 0,
            'idempotency_key' => $key,
        ]);
    }

    public function test_effective_remaining_slots_subtracts_in_flight_jobs(): void
    {
        $state = InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 48,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now(),
        ]);

        $this->makeInstagramJob('pending', 'test-inflight-1');

        // Meta remaining = 50 - 48 = 2; in-flight = 1; effective = 1
        $this->assertSame(1, $this->service->getEffectiveRemainingSlots($state));
    }

    public function test_effective_remaining_returns_zero_when_all_slots_reserved(): void
    {
        $state = InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 49,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now(),
        ]);

        // 1 remaining from Meta, 1 in-flight → effective = 0
        $this->makeInstagramJob('pending', 'test-inflight-2');

        $this->assertSame(0, $this->service->getEffectiveRemainingSlots($state));
    }

    // --- lockAndReserveSlot ---

    public function test_lock_and_reserve_slot_returns_false_when_no_slots_available(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 50,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'exhausted',
            'synced_at' => now()->subMinutes(5),
        ]);

        $this->assertFalse($this->service->lockAndReserveSlot());
    }

    // --- Admin routes ---

    public function test_admin_instagram_quota_index_is_accessible_to_publisher(): void
    {
        $publisher = User::factory()->publisher()->create();

        $response = $this->actingAs($publisher)->get(route('admin.instagram-quota.index'));

        $response->assertOk();
    }

    public function test_admin_quota_page_does_not_present_default_values_as_a_meta_snapshot(): void
    {
        $publisher = User::factory()->publisher()->create();

        $this->actingAs($publisher)
            ->get(route('admin.instagram-quota.index'))
            ->assertOk()
            ->assertSee('Belum Disinkronkan')
            ->assertSee('Belum tersedia')
            ->assertDontSee('0 / 50');
    }

    public function test_admin_instagram_quota_sync_redirects_after_sync(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 10,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $publisher = User::factory()->publisher()->create();

        $response = $this->actingAs($publisher)->post(route('admin.instagram-quota.sync'));

        $response->assertRedirect(route('admin.instagram-quota.index'));
        $response->assertSessionHas('notice');
    }

    public function test_failed_manual_sync_warns_admin_and_retains_the_last_valid_snapshot(): void
    {
        $syncedAt = now()->subMinutes(8);
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 19,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => $syncedAt,
        ]);
        Http::fake([
            'graph.instagram.com/*' => Http::response(['error' => ['message' => 'Temporary error', 'code' => 2]], 500),
        ]);
        $publisher = User::factory()->publisher()->create();

        $response = $this->actingAs($publisher)->post(route('admin.instagram-quota.sync'));
        $state = $this->service->getState();

        $response->assertRedirect(route('admin.instagram-quota.index'))
            ->assertSessionHas('warning', 'Sinkronisasi Meta belum berhasil. Angka tetap memakai snapshot valid terakhir.');
        $this->assertSame(19, $state->quota_usage);
        $this->assertSame(50, $state->quota_total);
        $this->assertEquals($syncedAt->timestamp, $state->synced_at->timestamp);
        $this->assertSame('degraded_operational', $state->status);
    }

    public function test_non_admin_cannot_access_instagram_quota_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('admin.instagram-quota.index'));

        $response->assertForbidden();
    }

    // --- isStateFresh ---

    public function test_is_state_fresh_returns_true_within_threshold(): void
    {
        $state = InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 0,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now()->subMinutes(InstagramQuotaService::FRESHNESS_MINUTES - 1),
        ]);

        $this->assertTrue($this->service->isStateFresh($state));
    }

    public function test_is_state_fresh_returns_false_beyond_threshold(): void
    {
        $state = InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 0,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now()->subMinutes(InstagramQuotaService::FRESHNESS_MINUTES + 1),
        ]);

        $this->assertFalse($this->service->isStateFresh($state));
    }

    public function test_is_state_fresh_returns_false_when_never_synced(): void
    {
        $state = InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 0,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => null,
        ]);

        $this->assertFalse($this->service->isStateFresh($state));
    }

    // --- Eligibility & Wallet Token Protection ---

    public function test_reserve_for_menfess_rejects_instagram_and_preserves_tokens_when_quota_exhausted(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 50,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'exhausted',
            'synced_at' => now(),
        ]);

        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 10]);
        $category = Category::create(['name' => 'Curhat', 'slug' => 'curhat', 'is_active' => true, 'sort_order' => 0]);

        $menfess = Menfess::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'body' => 'Testing quota protection',
            'platforms' => ['instagram'],
            'status' => 'approved',
            'filter_status' => 'passed',
            'censored_count' => 0,
        ]);

        $eligibility = app(PublicationEligibilityService::class);

        try {
            $eligibility->reserveForMenfess($menfess);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('platforms', $e->errors());
        }

        // Balance must remain untouched and zero jobs created
        $this->assertSame(10, $wallet->fresh()->balance);
        $this->assertSame(0, PublicationJob::where('menfess_id', $menfess->id)->count());
    }

    public function test_livewire_create_menfess_blocks_instagram_when_exhausted_while_allowing_x(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 50,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'exhausted',
            'synced_at' => now(),
        ]);

        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 5]);
        $category = Category::create(['name' => 'Umum', 'slug' => 'umum', 'is_active' => true, 'sort_order' => 0]);

        // Submitting to Instagram must fail validation and not deduct tokens
        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', 'Pesan rahasia untuk IG')
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasErrors(['platforms']);

        $this->assertSame(5, $wallet->fresh()->balance);

        // Submitting to X only must still succeed normally
        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', 'Pesan rahasia khusus X')
            ->set('categoryId', $category->id)
            ->set('platforms', ['x'])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(4, $wallet->fresh()->balance);
        $this->assertDatabaseHas('publication_jobs', ['platform' => 'x']);
    }

    // --- Artisan Command ---

    public function test_sync_instagram_quota_command_outputs_status(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 15,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $this->artisan('instagram:sync-quota')
            ->assertSuccessful();

        $this->assertSame(15, $this->service->getState()->quota_usage);
        $this->assertSame('ok', $this->service->getState()->status);
    }

    public function test_instagram_quota_sync_is_scheduled_once_every_fifteen_minutes(): void
    {
        config(['cache.default' => 'array']);
        $output = new BufferedOutput;
        $exitCode = Artisan::call('schedule:list', [], $output);
        $scheduleOutput = $output->fetch();

        $this->assertSame(0, $exitCode);
        $this->assertSame(1, substr_count($scheduleOutput, 'instagram:sync-quota'));
        $this->assertStringContainsString('*/15 * * * *', $scheduleOutput);
    }

    public function test_sync_instagram_quota_command_returns_failure_when_exhausted(): void
    {
        Http::fake([
            'graph.instagram.com/*' => Http::response([
                'data' => [[
                    'quota_usage' => 50,
                    'config' => ['quota_total' => 50, 'quota_duration' => 86400],
                ]],
            ], 200),
        ]);

        $this->artisan('instagram:sync-quota')
            ->assertFailed();

        $this->assertSame('exhausted', $this->service->getState()->status);
    }

    public function test_livewire_ui_shows_kuota_penuh_badge_and_disables_instagram_checkbox_when_exhausted(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 50,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'exhausted',
            'synced_at' => now(),
        ]);

        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->assertSee('Kuota Penuh')
            ->assertSeeHtml('value="instagram" disabled');
    }

    public function test_sequential_submissions_respect_remaining_slots_and_reject_excess_without_token_loss(): void
    {
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 48,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'ok',
            'synced_at' => now(),
        ]);

        $category = Category::create(['name' => 'Fess', 'slug' => 'fess', 'is_active' => true, 'sort_order' => 0]);
        $eligibility = app(PublicationEligibilityService::class);

        $users = [];
        for ($i = 1; $i <= 3; $i++) {
            $u = User::factory()->create();
            Wallet::create(['user_id' => $u->id, 'balance' => 10]);
            $m = Menfess::create([
                'user_id' => $u->id,
                'category_id' => $category->id,
                'body' => 'Menfess '.$i,
                'platforms' => ['instagram'],
                'status' => 'approved',
                'filter_status' => 'passed',
                'censored_count' => 0,
            ]);
            $users[] = ['user' => $u, 'menfess' => $m];
        }

        // 1st and 2nd succeed (48 + 2 = 50)
        $eligibility->reserveForMenfess($users[0]['menfess']);
        $eligibility->reserveForMenfess($users[1]['menfess']);

        $this->assertSame(0, $this->service->getEffectiveRemainingSlots());

        // 3rd must fail without deducting tokens
        try {
            $eligibility->reserveForMenfess($users[2]['menfess']);
            $this->fail('Expected 3rd reservation to throw ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('platforms', $e->errors());
        }

        $this->assertSame(10, $users[2]['user']->wallet->fresh()->balance);
        $this->assertSame(0, PublicationJob::where('menfess_id', $users[2]['menfess']->id)->count());
    }

    public function test_instagram_publisher_error_preserves_last_verified_quota_usage(): void
    {
        config([
            'services.meta.graph_version' => 'v25.0',
            'services.meta.instagram_account_id' => '17841400000000001',
            'services.meta.instagram_access_token' => 'test-meta-token',
            'services.cloudinary.cloud_name' => 'test-cloud',
            'services.cloudinary.api_key' => 'test-api-key',
            'services.cloudinary.api_secret' => 'test-api-secret',
        ]);

        $syncedAt = now()->subMinutes(2);
        InstagramQuotaState::create([
            'id' => 1,
            'quota_usage' => 49,
            'quota_total' => 50,
            'quota_duration' => 86400,
            'status' => 'warning',
            'synced_at' => $syncedAt,
        ]);

        Http::fakeSequence()
            ->push(['id' => 'app-scoped-id', 'user_id' => '17841400000000001', 'username' => 'campus_test'])
            ->push([
                'error' => [
                    'message' => 'User is performing too many actions.',
                    'type' => 'OAuthException',
                    'code' => 9,
                    'error_subcode' => 2207042,
                    'fbtrace_id' => 'trace-rate-limit',
                ],
            ], 400);

        $user = User::factory()->create();
        $category = Category::create(['name' => 'MetaTest', 'slug' => 'metatest', 'is_active' => true, 'sort_order' => 0]);
        $menfess = Menfess::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'body' => 'Testing Meta rate limit flip',
            'platforms' => ['instagram'],
            'status' => 'approved',
        ]);
        $job = PublicationJob::create([
            'menfess_id' => $menfess->id,
            'platform' => 'instagram',
            'status' => 'pending',
            'idempotency_key' => 'test-meta-flip',
        ]);
        $menfess->generatedImages()->create([
            'platform' => 'instagram',
            'width' => 1080,
            'height' => 1350,
            'disk' => 'cloudinary',
            'path' => 'campus-menfess/test/rendered.png',
            'metadata' => ['secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1/campus-menfess/test/rendered.png'],
        ]);

        try {
            app(InstagramGraphPublisher::class)->publish($job->load('menfess'));
            $this->fail('Expected PublicationNeedsReview exception.');
        } catch (PublicationNeedsReview $e) {
            $this->assertStringContainsString('subcode 2207042', $e->getMessage());
        }

        $state = $this->service->getState();
        $this->assertSame('degraded_paused', $state->status);
        $this->assertSame(49, $state->quota_usage);
        $this->assertSame(50, $state->quota_total);
        $this->assertEquals($syncedAt->timestamp, $state->synced_at->timestamp);
    }
}
