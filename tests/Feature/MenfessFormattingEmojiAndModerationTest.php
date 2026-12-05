<?php

namespace Tests\Feature;

use App\Livewire\Menfess\CreateMenfess;
use App\Models\Category;
use App\Models\ContentFilterRule;
use App\Models\InstagramQuotaState;
use App\Models\Menfess;
use App\Models\PublicationJob;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FontManager;
use App\Services\MenfessContentFilterService;
use App\Services\MenfessImageRenderer;
use App\Services\MenfessTextLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Imagick;
use Livewire\Livewire;
use Tests\TestCase;

class MenfessFormattingEmojiAndModerationTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_EMOJIS = '😀 😂 🥰 😭 🔥 ❤️ 🙏 🎓 ✨ 👍🏻 👨‍👩‍👧‍👦';

    private function createCategory(string $name = 'Curhat'): Category
    {
        return Category::create([
            'name' => $name,
            'slug' => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? 'cat'),
            'badge_color' => '#DCEBFA',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    private function configureLiveInstagram(): void
    {
        config([
            'menfess.publisher_mode' => 'live',
            'menfess.image_renderer' => extension_loaded('imagick') ? 'imagick' : 'playwright',
            'services.meta.graph_version' => 'v25.0',
            'services.meta.instagram_account_id' => '17841400000000001',
            'services.meta.instagram_access_token' => 'test-meta-token',
            'services.cloudinary.cloud_name' => 'test-cloud',
            'services.cloudinary.api_key' => 'test-api-key',
            'services.cloudinary.api_secret' => 'test-api-secret',
        ]);

        InstagramQuotaState::updateOrCreate(
            ['id' => 1],
            [
                'quota_usage' => 5,
                'quota_total' => 50,
                'quota_duration' => 86400,
                'status' => 'ok',
                'synced_at' => now(),
            ],
        );
    }

    private function fakeCloudinaryAndInstagramSuccess(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.cloudinary.com/*' => function (Request $request) {
                if (str_ends_with($request->url(), '/image/destroy')) {
                    return Http::response(['result' => 'ok']);
                }

                $data = $request->data();
                $publicId = is_array($data) && ! array_is_list($data)
                    ? (string) ($data['public_id'] ?? '')
                    : (string) (collect($data)->firstWhere('name', 'public_id')['contents'] ?? 'rendered');

                return Http::response([
                    'public_id' => $publicId,
                    'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1/'.$publicId.'.png',
                    'bytes' => 2048,
                ]);
            },
            'graph.instagram.com/v25.0/me*' => Http::response([
                'id' => 'app-scoped-id',
                'user_id' => '17841400000000001',
                'username' => 'universitasfess',
            ]),
            'graph.instagram.com/v25.0/17841400000000001/media' => Http::response([
                'id' => 'container-123',
            ]),
            'graph.instagram.com/v25.0/container-123*' => Http::response([
                'id' => 'container-123',
                'status_code' => 'FINISHED',
                'status' => 'Media is ready.',
            ]),
            'graph.instagram.com/v25.0/17841400000000001/media_publish' => Http::response([
                'id' => 'ig-post-999',
            ]),
        ]);
    }

    // 1. Menfess satu paragraf
    public function test_single_paragraph_menfess_publishes_normally(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $user = User::factory()->create();
        $category = $this->createCategory();
        $body = 'Semoga ujian minggu ini lancar untuk semua mahasiswa.';

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', $body)
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasNoErrors();

        $menfess = Menfess::firstOrFail();
        $this->assertSame($body, $menfess->body);
        $this->assertSame('published', $menfess->status);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/17841400000000001/media')
            && $request['caption'] === $body);
    }

    // 2. Menfess dengan Enter satu kali (single newline + CRLF normalization)
    public function test_single_newline_menfess_preserves_line_break(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $user = User::factory()->create();
        $category = $this->createCategory();
        $rawInput = "Baris pertama.\r\nBaris kedua setelah enter satu kali.";
        $expected = "Baris pertama.\nBaris kedua setelah enter satu kali.";

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', $rawInput)
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasNoErrors();

        $menfess = Menfess::firstOrFail();
        $this->assertSame($expected, $menfess->body);
        $this->assertSame([$expected], MenfessTextLayout::paginate($menfess->body));

        if (extension_loaded('imagick')) {
            $layout = app(MenfessTextLayout::class)->fit(
                new Imagick,
                $expected,
                app(FontManager::class)->font('bold'),
                876,
                700,
                42,
                24,
            );
            $this->assertGreaterThanOrEqual(2, count($layout['lines']));
            $this->assertSame('Baris pertama.', $layout['lines'][0]);
        }

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/17841400000000001/media')
            && $request['caption'] === $expected);
    }

    // 3. Menfess dengan beberapa paragraf
    public function test_multi_paragraph_menfess_preserves_paragraph_spacing(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $user = User::factory()->create();
        $category = $this->createCategory();
        $body = "Halo semuanya!\n\nAda yang punya rekomendasi tempat makan enak di sekitar kampus?\n\nTerima kasih sebelumnya 🙏";

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', $body)
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasNoErrors();

        $menfess = Menfess::firstOrFail();
        $this->assertSame($body, $menfess->body);
        $this->assertSame([$body], MenfessTextLayout::paginate($menfess->body));

        if (extension_loaded('imagick')) {
            $layout = app(MenfessTextLayout::class)->fit(
                new Imagick,
                $body,
                app(FontManager::class)->font('bold'),
                876,
                700,
                42,
                24,
                1.42,
                app(FontManager::class)->emojiFont(),
            );
            $this->assertContains('', $layout['lines']);
            $this->assertSame('Halo semuanya!', $layout['lines'][0]);
            $this->assertSame('', $layout['lines'][1]);
        }

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/17841400000000001/media')
            && $request['caption'] === $body);
    }

    // 4. Menfess dengan emoji (termasuk skin tone dan ZWJ)
    public function test_emoji_menfess_preserves_all_unicode_emojis_through_filter_db_renderer_and_api(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        ContentFilterRule::factory()->create(['phrase' => 'kasar']);
        $filtered = app(MenfessContentFilterService::class)->filter('Pesan kampus '.self::ALL_EMOJIS.' tetap aman.');
        $this->assertSame('Pesan kampus '.self::ALL_EMOJIS.' tetap aman.', $filtered->body);

        $user = User::factory()->create();
        $category = $this->createCategory();
        $body = 'Semangat kuliahnya! '.self::ALL_EMOJIS;

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', $body)
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasNoErrors();

        $menfess = Menfess::firstOrFail();
        $this->assertSame($body, $menfess->body);
        $this->assertSame('published', $menfess->status);

        Http::assertSent(function (Request $request) use ($body): bool {
            if (! str_ends_with($request->url(), '/17841400000000001/media')) {
                return false;
            }

            return $request['caption'] === $body
                && str_contains($request->body(), '👨‍👩‍👧‍👦')
                && str_contains($request->body(), '👍🏻');
        });

        if (extension_loaded('imagick') && app(FontManager::class)->emojiFont() !== null) {
            $im = new Imagick;
            $im->newImage(900, 200, new \ImagickPixel('#FFFFFF'), 'png');
            $layout = app(MenfessTextLayout::class);
            $boldFont = app(FontManager::class)->font('bold');
            $emojiFont = app(FontManager::class)->emojiFont();
            $fit = $layout->fit($im, self::ALL_EMOJIS, $boldFont, 820, 160, 36, 20, 1.42, $emojiFont);
            $layout->draw($im, $fit['lines'], $boldFont, $fit['font_size'], '#182A4B', 20, 20, $fit['line_height'], $emojiFont);

            $emojiPixels = 0;
            foreach ($im->getPixelIterator() as $row) {
                foreach ($row as $px) {
                    $c = $px->getColor();
                    if ($c['r'] < 250 || $c['g'] < 250 || $c['b'] < 250) {
                        $emojiPixels++;
                    }
                }
            }
            $this->assertGreaterThan(5000, $emojiPixels);
        }
    }

    // 5. Menfess dengan emoji dan multiline
    public function test_emoji_and_multiline_menfess_preserves_both_formatting_and_emojis(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $user = User::factory()->create();
        $category = $this->createCategory();
        $body = "Halo semuanya! 😀\n\nSemoga sehat selalu ❤️ 🙏 ✨\n\nSalam kompak 👍🏻 👨‍👩‍👧‍👦";

        Livewire::actingAs($user)
            ->test(CreateMenfess::class)
            ->set('body', $body)
            ->set('categoryId', $category->id)
            ->set('platforms', ['instagram'])
            ->call('submit')
            ->assertHasNoErrors();

        $menfess = Menfess::firstOrFail();
        $this->assertSame($body, $menfess->body);
        $this->assertSame('published', $menfess->status);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/17841400000000001/media')
            && $request['caption'] === $body);

        if (extension_loaded('imagick')) {
            $png = base64_decode(app(MenfessImageRenderer::class)->preview($body, $category, 'instagram_portrait'), true);
            $this->assertNotFalse($png);
            $info = getimagesizefromstring($png);
            $this->assertSame(1080, $info[0]);
            $this->assertSame(1350, $info[1]);
        }
    }

    // 6. Menyetujui menfess tanpa gambar
    public function test_moderator_approving_menfess_without_image_publishes_to_instagram(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $moderator = User::factory()->moderator()->create();
        $owner = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance' => 5]);

        $menfess = Menfess::create([
            'user_id' => $owner->id,
            'category_id' => $this->createCategory()->id,
            'body' => "Menfess moderasi tanpa gambar.\n\nDengan paragraf baru 🙏",
            'platforms' => ['instagram'],
            'status' => 'moderation_pending',
            'filter_status' => 'needs_review',
            'submitted_at' => now(),
            'public_number' => 'MENFESS-000101',
        ]);

        $response = $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess));

        $response->assertRedirect(route('admin.moderation.index'));
        $response->assertSessionHas('notice');

        $this->assertSame('published', $menfess->fresh()->status);
        $this->assertDatabaseHas('publication_jobs', [
            'menfess_id' => $menfess->id,
            'platform' => 'instagram',
            'status' => 'published',
            'external_post_id' => 'ig-post-999',
        ]);
    }

    // 7. Menyetujui menfess dengan gambar/lampiran
    public function test_moderator_approving_menfess_with_image_attachment_publishes_to_instagram(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();
        Storage::fake('local');

        $moderator = User::factory()->moderator()->create();
        $owner = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance' => 5]);

        $menfess = Menfess::create([
            'user_id' => $owner->id,
            'category_id' => $this->createCategory()->id,
            'body' => "Foto kegiatan kampus hari ini!\n\nSeru banget ✨🔥",
            'platforms' => ['instagram'],
            'status' => 'moderation_pending',
            'filter_status' => 'needs_review',
            'submitted_at' => now(),
            'public_number' => 'MENFESS-000102',
            'metadata' => ['canvas_background' => '#DCEBFA'],
        ]);

        $photoPath = UploadedFile::fake()->image('event.jpg', 800, 600)->store('menfess/'.$menfess->id, 'local');
        $menfess->attachments()->create([
            'disk' => 'local',
            'path' => $photoPath,
            'mime_type' => 'image/jpeg',
            'size_bytes' => Storage::disk('local')->size($photoPath),
        ]);

        // Ensure admin moderation page renders the menfess body and attachment cleanly
        $this->actingAs($moderator)
            ->get(route('admin.moderation.index'))
            ->assertOk()
            ->assertSee('Foto kegiatan kampus hari ini!');

        $response = $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess));

        $response->assertRedirect(route('admin.moderation.index'));
        $response->assertSessionHas('notice');
        $response->assertSessionMissing('error');

        $this->assertSame('published', $menfess->fresh()->status);
        $this->assertDatabaseHas('publication_jobs', [
            'menfess_id' => $menfess->id,
            'platform' => 'instagram',
            'status' => 'published',
            'external_post_id' => 'ig-post-999',
        ]);
        $this->assertDatabaseHas('moderation_actions', [
            'menfess_id' => $menfess->id,
            'action' => 'approved',
        ]);
    }

    // 8. Instagram API mengalami kegagalan & lampiran hilang -> error ditampilkan dan status tidak menjadi published
    public function test_moderator_approval_shows_clear_error_and_does_not_mark_published_when_instagram_api_fails(): void
    {
        $this->configureLiveInstagram();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake([
            'api.cloudinary.com/*' => function (Request $request) {
                $data = $request->data();
                $publicId = is_array($data) && ! array_is_list($data)
                    ? (string) ($data['public_id'] ?? '')
                    : (string) (collect($data)->firstWhere('name', 'public_id')['contents'] ?? 'rendered');

                return Http::response([
                    'public_id' => $publicId,
                    'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1/'.$publicId.'.png',
                    'bytes' => 2048,
                ]);
            },
            'graph.instagram.com/v25.0/me*' => Http::response([
                'id' => 'app-scoped-id',
                'user_id' => '17841400000000001',
                'username' => 'universitasfess',
            ]),
            'graph.instagram.com/v25.0/17841400000000001/media' => Http::response([
                'error' => [
                    'message' => 'Media download failed',
                    'type' => 'OAuthException',
                    'code' => 9004,
                    'fbtrace_id' => 'trace-ig-fail',
                ],
            ], 400),
        ]);

        $moderator = User::factory()->moderator()->create();
        $owner = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance' => 5]);

        $menfess = Menfess::create([
            'user_id' => $owner->id,
            'category_id' => $this->createCategory()->id,
            'body' => 'Menfess dengan lampiran saat API Meta error',
            'platforms' => ['instagram'],
            'status' => 'moderation_pending',
            'filter_status' => 'needs_review',
            'submitted_at' => now(),
            'public_number' => 'MENFESS-000103',
        ]);
        $photoPath = UploadedFile::fake()->image('fail.png', 600, 600)->store('menfess/'.$menfess->id, 'local');
        $menfess->attachments()->create([
            'disk' => 'local',
            'path' => $photoPath,
            'mime_type' => 'image/png',
            'size_bytes' => Storage::disk('local')->size($photoPath),
        ]);

        $response = $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess));

        $response->assertRedirect(route('admin.moderation.index'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Media download failed', (string) session('error'));
        $this->assertNotSame('published', $menfess->fresh()->status);
        $this->assertDatabaseHas('publication_jobs', [
            'menfess_id' => $menfess->id,
            'platform' => 'instagram',
            'status' => 'needs_review',
        ]);

        // Verify the error banner is actually rendered on the moderation page
        $this->actingAs($moderator)
            ->withSession(['error' => session('error')])
            ->get(route('admin.moderation.index'))
            ->assertOk()
            ->assertSee('Media download failed');
    }

    public function test_moderator_approval_cancels_cleanly_when_attachment_file_is_missing(): void
    {
        $this->configureLiveInstagram();
        Storage::fake('local');

        $moderator = User::factory()->moderator()->create();
        $owner = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance' => 5]);

        $menfess = Menfess::create([
            'user_id' => $owner->id,
            'category_id' => $this->createCategory()->id,
            'body' => 'Menfess dengan file hilang',
            'platforms' => ['instagram'],
            'status' => 'moderation_pending',
            'filter_status' => 'needs_review',
            'submitted_at' => now(),
            'public_number' => 'MENFESS-000104',
        ]);
        $menfess->attachments()->create([
            'disk' => 'local',
            'path' => 'menfess/'.$menfess->id.'/missing.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1024,
        ]);

        $response = $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess));

        $response->assertRedirect(route('admin.moderation.index'));
        $response->assertSessionHas('error');
        $this->assertSame('moderation_pending', $menfess->fresh()->status);
        $this->assertDatabaseCount('publication_jobs', 0);
    }

    // 9. Menyetujui menfess yang sudah diproses tidak menyebabkan publikasi ganda
    public function test_reapproving_already_processed_menfess_does_not_trigger_duplicate_publication(): void
    {
        $this->configureLiveInstagram();
        $this->fakeCloudinaryAndInstagramSuccess();

        $moderator = User::factory()->moderator()->create();
        $owner = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance' => 5]);

        $menfess = Menfess::create([
            'user_id' => $owner->id,
            'category_id' => $this->createCategory()->id,
            'body' => 'Uji idempotensi persetujuan admin',
            'platforms' => ['instagram'],
            'status' => 'moderation_pending',
            'filter_status' => 'needs_review',
            'submitted_at' => now(),
            'public_number' => 'MENFESS-000105',
        ]);

        // First approval publishes once
        $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess))
            ->assertSessionHas('notice');

        $this->assertSame('published', $menfess->fresh()->status);
        $this->assertSame(1, PublicationJob::where('menfess_id', $menfess->id)->count());

        // Second approval must not create another job or call Meta API again
        $secondResponse = $this->actingAs($moderator)
            ->from(route('admin.moderation.index'))
            ->post(route('admin.moderation.approve', $menfess));

        $secondResponse->assertRedirect(route('admin.moderation.index'));
        $secondResponse->assertSessionHas('error');
        $this->assertSame(1, PublicationJob::where('menfess_id', $menfess->id)->count());

        $publishCalls = Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), '/media_publish'))->count();
        $this->assertSame(1, $publishCalls);
    }
}
