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
        $this->quotaService->syncFromMeta('manual_admin');

        return redirect()->route('admin.instagram-quota.index')
            ->with('notice', 'Kuota Instagram berhasil disinkronkan dari Meta API.');
    }
}
