<?php

namespace App\Services\Publishing;

use App\Models\InstagramQuotaState;
use App\Models\PublicationJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class InstagramQuotaService
{
    public const FRESHNESS_MINUTES = 15;

    public const DEFAULT_QUOTA_TOTAL = 50;

    public const DEFAULT_DURATION_SECONDS = 86400;

    /**
     * Retrieve the current singleton quota state, creating a default state if not found.
     */
    public function getState(bool $lockForUpdate = false): InstagramQuotaState
    {
        $query = InstagramQuotaState::query();
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        /** @var InstagramQuotaState $state */
        $state = $query->firstOrCreate(
            ['id' => 1],
            [
                'quota_usage' => 0,
                'quota_total' => self::DEFAULT_QUOTA_TOTAL,
                'quota_duration' => self::DEFAULT_DURATION_SECONDS,
                'status' => 'unknown',
                'last_error' => null,
                'synced_at' => null,
            ]
        );

        return $state;
    }

    /**
     * Synchronize the publishing quota from Meta Graph API.
     *
     * @return array{
     *     status: string,
     *     quota_usage: int,
     *     quota_total: int,
     *     quota_remaining: int,
     *     effective_remaining: int,
     *     synced_at: ?Carbon,
     *     last_error: ?string
     * }
     */
    public function syncFromMeta(string $triggeredBy = 'manual'): array
    {
        $accountId = trim((string) config('services.meta.instagram_account_id'));
        $token = trim((string) config('services.meta.instagram_access_token'));
        $version = (string) config('services.meta.graph_version', 'v26.0');

        $state = $this->getState(lockForUpdate: true);

        if ($accountId === '' || $token === '') {
            $state->update([
                'status' => 'auth_error',
                'last_error' => 'Instagram account ID or access token is not configured.',
            ]);

            return $this->formatStateArray($state);
        }

        $url = "https://graph.instagram.com/{$version}/{$accountId}/content_publishing_limit";

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->retry(2, 500, function (Throwable $exception, PendingRequest $request, ?string $method): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return $exception instanceof RequestException
                        && $exception->response->status() >= 500
                        && (int) $exception->response->json('error.code') === 1;
                }, throw: false)
                ->get($url, ['fields' => 'quota_usage,config']);

            if ($response->successful()) {
                $payload = $response->json();
                $item = is_array($payload['data'][0] ?? null)
                    ? $payload['data'][0]
                    : (is_array($payload) ? $payload : []);
                $config = is_array($item['config'] ?? null) ? $item['config'] : [];
                $rawUsage = $item['quota_usage'] ?? null;
                $rawTotal = $config['quota_total'] ?? null;

                if (! $this->isNonNegativeInteger($rawUsage) || ! $this->isPositiveInteger($rawTotal)) {
                    $status = $this->isStateFresh($state) ? 'degraded_operational' : 'degraded_paused';
                    $state->update([
                        'status' => $status,
                        'last_error' => 'Meta quota response did not contain valid quota_usage and config.quota_total values.',
                    ]);

                    Log::warning('Instagram quota sync returned an invalid payload; last valid snapshot retained.', [
                        'triggered_by' => $triggeredBy,
                        'http_status' => $response->status(),
                        'payload_keys' => array_keys($item),
                        'status' => $status,
                        'last_valid_synced_at' => $state->synced_at?->toIso8601String(),
                    ]);

                    return $this->formatStateArray($state);
                }

                $usage = (int) $rawUsage;
                $total = (int) $rawTotal;
                $rawDuration = $config['quota_duration'] ?? null;
                $duration = $this->isPositiveInteger($rawDuration)
                    ? (int) $rawDuration
                    : max(1, (int) ($state->quota_duration ?: self::DEFAULT_DURATION_SECONDS));

                $status = 'ok';
                if ($usage >= $total) {
                    $status = 'exhausted';
                } elseif ($usage >= (int) ($total * 0.9)) {
                    $status = 'warning';
                }

                $state->update([
                    'quota_usage' => $usage,
                    'quota_total' => $total,
                    'quota_duration' => $duration,
                    'status' => $status,
                    'last_error' => null,
                    'synced_at' => now(),
                ]);

                Log::info('Instagram publishing quota synced successfully from Meta.', [
                    'triggered_by' => $triggeredBy,
                    'quota_usage' => $usage,
                    'quota_total' => $total,
                    'status' => $status,
                ]);

                return $this->formatStateArray($state);
            }

            // HTTP error response from Meta
            $errorData = $response->json('error');
            $errorCode = is_array($errorData) ? ($errorData['code'] ?? null) : null;
            $errorSubcode = is_array($errorData) ? ($errorData['error_subcode'] ?? null) : null;
            $rawMsg = is_array($errorData) ? (string) ($errorData['message'] ?? 'Meta API error') : 'Meta API error';
            $safeError = $this->sanitizeErrorMessage($rawMsg, $token);
            $traceId = is_array($errorData) && is_string($errorData['fbtrace_id'] ?? null)
                ? mb_substr($errorData['fbtrace_id'], 0, 100)
                : null;

            if ($response->status() === 401 || $response->status() === 403) {
                $status = 'auth_error';
            } elseif ((int) $errorCode === 9 && (int) $errorSubcode === 2207042) {
                $status = 'degraded_paused';
                $safeError = 'Meta rejected the quota request; the last verified quota snapshot was retained.';
            } else {
                $status = $this->isStateFresh($state) ? 'degraded_operational' : 'degraded_paused';
            }

            $state->update([
                'status' => $status,
                'last_error' => mb_substr($safeError, 0, 255),
            ]);

            Log::warning('Instagram publishing quota sync rejected by Meta.', [
                'triggered_by' => $triggeredBy,
                'api_host' => parse_url($url, PHP_URL_HOST),
                'graph_version' => $version,
                'http_status' => $response->status(),
                'error_code' => $errorCode,
                'error_subcode' => $errorSubcode,
                'fbtrace_id' => $traceId,
                'message' => mb_substr($safeError, 0, 240),
                'status' => $status,
                'last_valid_synced_at' => $state->synced_at?->toIso8601String(),
            ]);

            return $this->formatStateArray($state);
        } catch (Throwable $exception) {
            $isFresh = $this->isStateFresh($state);
            $status = $isFresh ? 'degraded_operational' : 'degraded_paused';
            $safeError = $this->sanitizeErrorMessage($exception->getMessage(), $token);

            $state->update([
                'status' => $status,
                'last_error' => mb_substr($safeError, 0, 255),
            ]);

            Log::warning('Instagram publishing quota sync encountered network/connection exception.', [
                'triggered_by' => $triggeredBy,
                'exception' => $exception::class,
                'status' => $status,
                'last_valid_synced_at' => $state->synced_at?->toIso8601String(),
            ]);

            return $this->formatStateArray($state);
        }
    }

    /**
     * Compute effective remaining slots accounting for Meta limit minus active in-flight reservations.
     */
    public function getEffectiveRemainingSlots(?InstagramQuotaState $state = null): int
    {
        $state ??= $this->getState();
        $metaRemaining = max(0, $state->quota_total - $state->quota_usage);

        $since = $state->synced_at ?? now()->subDay();
        $inFlight = PublicationJob::query()
            ->where('platform', 'instagram')
            ->where('created_at', '>=', $since)
            ->whereIn('status', ['pending', 'processing'])
            ->count();

        return max(0, $metaRemaining - $inFlight);
    }

    /**
     * Check if Instagram publishing is currently open and has available slots.
     */
    public function isAvailable(?InstagramQuotaState $state = null): bool
    {
        $isLive = config('menfess.publisher_mode') === 'live';
        $accountId = trim((string) config('services.meta.instagram_account_id'));
        $token = trim((string) config('services.meta.instagram_access_token'));

        // In simulation mode without credentials configured, allow simulated availability unless state says otherwise
        if (! $isLive && ($accountId === '' || $token === '')) {
            $state ??= $this->getState();
            if (in_array($state->status, ['auth_error', 'exhausted', 'degraded_paused'], true)) {
                return false;
            }

            return $this->getEffectiveRemainingSlots($state) > 0;
        }

        $state ??= $this->getState();

        if (in_array($state->status, ['auth_error', 'exhausted', 'degraded_paused'], true)) {
            return false;
        }

        // If snapshot is stale (older than FRESHNESS_MINUTES) or never synced in live mode, fail-closed
        if ($isLive && ! $this->isStateFresh($state)) {
            return false;
        }

        return $this->getEffectiveRemainingSlots($state) > 0;
    }

    /**
     * Lock the quota row and verify slot availability atomically within an active DB transaction.
     */
    public function lockAndReserveSlot(): bool
    {
        $state = $this->getState(lockForUpdate: true);

        if (! $this->isAvailable($state)) {
            return false;
        }

        return $this->getEffectiveRemainingSlots($state) > 0;
    }

    /**
     * Check if the quota state was synced within the freshness threshold.
     */
    public function isStateFresh(InstagramQuotaState $state): bool
    {
        if ($state->synced_at === null) {
            return false;
        }

        return $state->synced_at->greaterThanOrEqualTo(now()->subMinutes(self::FRESHNESS_MINUTES));
    }

    /**
     * Sanitize error messages to ensure tokens and secrets are never logged or stored.
     */
    private function sanitizeErrorMessage(string $message, string $token): string
    {
        if ($token !== '') {
            $message = str_replace($token, '[redacted]', $message);
        }

        $message = preg_replace('/EA[A-Za-z0-9_-]{20,}/', '[redacted]', $message) ?? $message;
        $message = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? 'Unknown error';

        return trim($message);
    }

    private function isNonNegativeInteger(mixed $value): bool
    {
        return (is_int($value) && $value >= 0)
            || (is_string($value) && ctype_digit($value));
    }

    private function isPositiveInteger(mixed $value): bool
    {
        return $this->isNonNegativeInteger($value) && (int) $value > 0;
    }

    /**
     * @return array{
     *     status: string,
     *     quota_usage: int,
     *     quota_total: int,
     *     quota_remaining: int,
     *     effective_remaining: int,
     *     synced_at: ?Carbon,
     *     last_error: ?string
     * }
     */
    private function formatStateArray(InstagramQuotaState $state): array
    {
        $remaining = max(0, $state->quota_total - $state->quota_usage);

        return [
            'status' => $state->status,
            'quota_usage' => $state->quota_usage,
            'quota_total' => $state->quota_total,
            'quota_remaining' => $remaining,
            'effective_remaining' => $this->getEffectiveRemainingSlots($state),
            'synced_at' => $state->synced_at,
            'last_error' => $state->last_error,
        ];
    }
}
