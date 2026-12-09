@extends('layouts.app')

@section('content')
    <section class="mx-auto max-w-5xl px-4 py-7 sm:px-6 sm:py-10 lg:px-8">
        <div class="relative isolate overflow-hidden rounded-[2rem] bg-gradient-to-br from-[#0b2d59] to-[#174b87] p-6 text-white shadow-[0_20px_60px_rgba(11,45,89,.16)] sm:p-9">
            <div class="pointer-events-none absolute -right-10 -top-16 -z-10 size-56 rounded-full border-[22px] border-white/5 sm:size-72"></div>
            <p class="inline-flex rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-extrabold tracking-[.16em] text-[#ffe08a]">RUANG PENGELOLA</p>
            <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="font-heading text-3xl font-extrabold tracking-tight sm:text-4xl">Kuota Instagram Meta</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-blue-100 sm:text-base">Pantau penggunaan kuota Content Publishing Limit dari Meta Graph API.</p>
                </div>
                <a href="{{ route('admin.dashboard') }}" class="inline-flex w-fit items-center gap-2 rounded-xl bg-white/10 px-4 py-2.5 text-sm font-extrabold text-white hover:bg-white/20">← Dashboard</a>
            </div>
        </div>

        @if (session('notice'))
            <div role="status" class="mt-5 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold leading-6 text-emerald-800">
                {{ session('notice') }}
            </div>
        @endif
        @if (session('warning'))
            <div role="alert" class="mt-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm font-semibold leading-6 text-amber-900">
                {{ session('warning') }}
            </div>
        @endif

        <div class="mt-6 grid gap-5 sm:grid-cols-3">
            {{-- Status Badge --}}
            @php
                $statusColor = match($state->status) {
                    'ok' => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
                    'warning' => 'bg-amber-50 text-amber-800 ring-amber-200',
                    'exhausted' => 'bg-rose-50 text-rose-800 ring-rose-200',
                    'unknown' => 'bg-slate-50 text-slate-700 ring-slate-200',
                    'auth_error' => 'bg-rose-50 text-rose-800 ring-rose-200',
                    'degraded_operational' => 'bg-amber-50 text-amber-800 ring-amber-200',
                    'degraded_paused' => 'bg-rose-50 text-rose-800 ring-rose-200',
                    default => 'bg-slate-50 text-slate-800 ring-slate-200',
                };
                $statusLabel = match($state->status) {
                    'ok' => 'Tersedia',
                    'warning' => 'Hampir Penuh (≥90%)',
                    'exhausted' => 'Penuh ('.$state->quota_usage.'/'.$state->quota_total.')',
                    'unknown' => 'Belum Disinkronkan',
                    'auth_error' => 'Error Autentikasi',
                    'degraded_operational' => 'Degraded – Beroperasi',
                    'degraded_paused' => 'Degraded – Ditangguhkan',
                    default => ucfirst($state->status),
                };
            @endphp
            <article class="rounded-[1.35rem] border border-[#dceefa] bg-white p-5 shadow-[0_8px_30px_rgba(11,45,89,.04)]">
                <p class="text-xs font-extrabold tracking-[.12em] text-[#174b87]">STATUS</p>
                <p class="mt-3 font-heading text-2xl font-extrabold text-[#0b2d59]">
                    <span class="rounded-full px-3 py-1 text-sm ring-1 ring-inset {{ $statusColor }}">{{ $statusLabel }}</span>
                </p>
                <p class="mt-2 text-xs font-semibold text-[#7890aa]">{{ $isAvailable ? '✓ Kanal Instagram terbuka' : '✗ Kanal Instagram ditutup sementara' }}</p>
            </article>

            <article class="rounded-[1.35rem] border border-[#dceefa] bg-white p-5 shadow-[0_8px_30px_rgba(11,45,89,.04)]">
                <p class="text-xs font-extrabold tracking-[.12em] text-[#174b87]">KUOTA META</p>
                <p class="mt-3 font-heading text-2xl font-extrabold text-[#0b2d59]">{{ $state->synced_at ? $state->quota_usage.' / '.$state->quota_total : 'Belum tersedia' }}</p>
                <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                    @php $pct = $state->synced_at && $state->quota_total > 0 ? min(100, round(($state->quota_usage / $state->quota_total) * 100)) : 0; @endphp
                    <div class="h-full rounded-full {{ $pct >= 90 ? 'bg-rose-500' : ($pct >= 70 ? 'bg-amber-400' : 'bg-emerald-500') }}" style="width: {{ $pct }}%"></div>
                </div>
                <p class="mt-1 text-xs font-semibold text-[#7890aa]">{{ $state->synced_at ? $pct.'% terpakai · '.max(0, $state->quota_total - $state->quota_usage).' slot tersisa' : 'Belum ada snapshot valid dari Meta.' }}</p>
            </article>

            <article class="rounded-[1.35rem] border border-[#dceefa] bg-white p-5 shadow-[0_8px_30px_rgba(11,45,89,.04)]">
                <p class="text-xs font-extrabold tracking-[.12em] text-[#174b87]">EFEKTIF TERSEDIA</p>
                <p class="mt-3 font-heading text-2xl font-extrabold text-[#0b2d59]">{{ $effectiveRemaining }}</p>
                <p class="mt-2 text-xs font-semibold text-[#7890aa]">Slot setelah dikurangi job in-flight</p>
            </article>
        </div>

        <div class="mt-5 grid gap-5 sm:grid-cols-2">
            <article class="rounded-[1.35rem] border border-[#dceefa] bg-white p-5 shadow-[0_8px_30px_rgba(11,45,89,.04)]">
                <p class="text-xs font-extrabold tracking-[.12em] text-[#174b87]">SINKRONISASI</p>
                <p class="mt-2 font-semibold text-[#0b2d59]">Terakhir diperbarui:</p>
                <p class="mt-1 text-sm text-slate-700">
                    {{ $state->synced_at ? $state->synced_at->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M Y · H:i:s') . ' WIB' : 'Belum pernah disinkronkan' }}
                </p>
                @if ($state->synced_at)
                    <p class="mt-1 text-xs text-slate-500">
                        {{ $isFresh ? '✓ Snapshot masih segar (< 15 menit)' : '⚠ Snapshot sudah usang (> 15 menit)' }}
                    </p>
                @endif
                @if ($state->last_error)
                    <p class="mt-2 rounded-xl bg-rose-50 p-2.5 text-xs text-rose-800">{{ $state->last_error }}</p>
                @endif
            </article>

            <article class="rounded-[1.35rem] border border-[#dceefa] bg-white p-5 shadow-[0_8px_30px_rgba(11,45,89,.04)]">
                <p class="text-xs font-extrabold tracking-[.12em] text-[#174b87]">TINDAKAN</p>
                <p class="mt-2 text-sm text-slate-600">Sinkronkan kuota secara manual langsung dari Meta Graph API.</p>
                <form action="{{ route('admin.instagram-quota.sync') }}" method="POST" class="mt-4">
                    @csrf
                    <button type="submit" class="inline-flex items-center gap-2 rounded-full bg-[#0b2d59] px-5 py-2.5 text-sm font-extrabold text-white hover:bg-[#174b87]">
                        ↻ Sinkronkan Kuota Sekarang
                    </button>
                </form>
                <p class="mt-3 text-xs text-slate-500">Kuota disinkronkan otomatis setiap 15 menit via scheduler. Gunakan tombol ini hanya jika Anda membutuhkan data terbaru segera.</p>
            </article>
        </div>
    </section>
@endsection
