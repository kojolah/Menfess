<?php

namespace App\Http\Controllers;

use App\Services\Publishing\InstagramQuotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class InstagramQuotaController extends Controller
{
    public function __construct(private readonly InstagramQuotaService $quotaService) {}

    public function index(): View
    {
        $state = $this->quotaService->getState();
        $effectiveRemaining = $this->quotaService->getEffectiveRemainingSlots($state);
        $isFresh = $this->quotaService->isStateFresh($state);
        $isAvailable = $this->quotaService->isAvailable($state);

        return view('admin.instagram-quota', [
            'state' => $state,
            'effectiveRemaining' => $effectiveRemaining,
            'isFresh' => $isFresh,
            'isAvailable' => $isAvailable,
        ]);
    }

    public function sync(): RedirectResponse
    {
        $result = $this->quotaService->syncFromMeta('manual_admin');

        if (in_array($result['status'], ['auth_error', 'degraded_operational', 'degraded_paused'], true)) {
            return redirect()->route('admin.instagram-quota.index')
                ->with('warning', 'Sinkronisasi Meta belum berhasil. Angka tetap memakai snapshot valid terakhir.');
        }

        $notice = $result['status'] === 'exhausted'
            ? 'Sinkronisasi berhasil; Meta mengonfirmasi kuota penuh ('.$result['quota_usage'].'/'.$result['quota_total'].').'
            : 'Kuota Instagram berhasil disinkronkan dari Meta API.';

        return redirect()->route('admin.instagram-quota.index')->with('notice', $notice);
    }
}
