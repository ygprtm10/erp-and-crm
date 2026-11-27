<!-- Public PII-safe laundry status lookup and vertical stage timeline page -->
<div class="mx-auto max-w-3xl px-4 py-8 sm:px-6">
    <!-- Outlet header -->
    <header class="rounded-xl border border-slate-200 bg-white p-6">
        <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Pelacakan Nota Laundry</p>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-slate-900">{{ $this->companyName }}</h1>
        <p class="mt-1 text-sm text-slate-600">
            Masukkan nomor nota cucian Anda untuk melihat progres tahapan pengerjaan, status pembayaran, dan lokasi rak.
        </p>
    </header>

    <!-- Search form for order number and optional last 4 phone digits -->
    <section class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
        <form wire:submit="lookupOrder" class="grid grid-cols-1 gap-4 sm:grid-cols-12">
            <div class="sm:col-span-6">
                <label class="block text-xs font-semibold text-slate-700">Nomor Nota Laundry *</label>
                <input
                    type="text"
                    wire:model="orderNumber"
                    required
                    placeholder="Contoh: TRX-2026..."
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-mono text-sm text-slate-900 focus:border-slate-500 focus:outline-none"
                />
            </div>

            <div class="sm:col-span-4">
                <label class="block text-xs font-semibold text-slate-700">4 Digit Akhir HP (Opsional)</label>
                <input
                    type="text"
                    wire:model="phoneLastFour"
                    maxlength="4"
                    placeholder="2222"
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-mono text-sm text-slate-900 focus:border-slate-500 focus:outline-none"
                />
            </div>

            <div class="flex items-end sm:col-span-2">
                <button
                    type="submit"
                    class="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                >
                    Lacak
                </button>
            </div>
        </form>

        @if ($this->errorMessage)
            <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                {{ $this->errorMessage }}
            </div>
        @endif
    </section>

    <!-- Privacy-safe laundry order status summary and vertical stage timeline -->
    @if ($this->trackingResult !== null)
        <section class="mt-6 space-y-6 rounded-xl border border-slate-200 bg-white p-6">
            <div class="flex flex-col gap-2 border-b border-slate-200 pb-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Nomor Nota</p>
                    <h2 class="mt-0.5 font-mono text-lg font-bold text-slate-900">
                        {{ $this->trackingResult['order_number'] }}
                    </h2>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-md border border-slate-300 bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-800">
                        {{ $this->trackingResult['order_status_label'] }}
                    </span>
                    <span class="rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-800">
                        {{ $this->trackingResult['payment_status_label'] }}
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3.5">
                    <p class="text-xs font-medium text-slate-500">Total Tagihan</p>
                    <p class="mt-1 text-base font-bold tabular-nums text-slate-900">
                        {{ $this->trackingResult['formatted_grand_total'] }}
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3.5">
                    <p class="text-xs font-medium text-slate-500">Estimasi Selesai</p>
                    <p class="mt-1 text-sm font-semibold tabular-nums text-slate-900">
                        {{ $this->trackingResult['estimated_ready_at'] }}
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3.5">
                    <p class="text-xs font-medium text-slate-500">Lokasi Rak Pengambilan</p>
                    <p class="mt-1 font-mono text-sm font-bold text-slate-900">
                        {{ $this->trackingResult['rack_location'] }}
                    </p>
                </div>
            </div>

            @if ($this->trackingResult['picked_up_at'])
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                    Cucian sudah diambil pada {{ $this->trackingResult['picked_up_at'] }}.
                </div>
            @endif

            <!-- Vertical timeline of recorded laundry workflow stages -->
            <div>
                <h3 class="text-sm font-semibold uppercase tracking-wider text-slate-600">
                    Riwayat Tahapan Pengerjaan
                </h3>

                <ol class="mt-4 space-y-4 border-l-2 border-slate-200 pl-5">
                    @foreach ($this->trackingResult['stages'] as $stage)
                        <li class="relative">
                            <span class="absolute -left-[27px] top-1 h-3 w-3 rounded-full {{ $stage['is_completed'] ? 'bg-emerald-600' : 'bg-slate-900' }}"></span>

                            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-sm font-semibold text-slate-900">
                                    {{ $stage['stage_name'] }}
                                </p>
                                <span class="text-xs tabular-nums text-slate-500">
                                    Mulai: {{ $stage['started_at'] }}
                                    @if ($stage['completed_at'])
                                        • Selesai: {{ $stage['completed_at'] }}
                                    @endif
                                </span>
                            </div>

                            @if ($stage['notes'])
                                <p class="mt-1 text-xs text-slate-600">{{ $stage['notes'] }}</p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>
    @endif
</div>

