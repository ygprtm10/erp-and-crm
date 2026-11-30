<!-- Public company storefront, promotional banners, discounted catalog, and checkout page -->
<div class="mx-auto max-w-6xl px-4 py-6 sm:px-6 lg:px-8">
    <!-- Top storefront navigation and business identity header -->
    <header class="rounded-xl border border-slate-200 bg-white p-6">
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
            <div class="space-y-2">
                <h1 class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">
                    {{ $this->siteInfo['site_title'] }}
                </h1>
                @if ($this->siteInfo['tagline'])
                    <p class="text-sm font-medium text-slate-600 sm:text-base">
                        {{ $this->siteInfo['tagline'] }}
                    </p>
                @endif
                @if ($this->siteInfo['about_text'])
                    <p class="max-w-2xl text-sm leading-relaxed text-slate-600">
                        {{ $this->siteInfo['about_text'] }}
                    </p>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                @if ($this->siteInfo['has_laundry_module'])
                    <a
                        href="{{ $this->siteInfo['track_url'] }}"
                        class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    >
                        Lacak Status Laundry
                    </a>
                @endif

                @if ($this->siteInfo['whatsapp_url'])
                    <a
                        href="{{ $this->siteInfo['whatsapp_url'] }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center rounded-lg px-3.5 py-2 text-sm font-medium {{ $this->siteInfo['accent_button_classes'] }}"
                    >
                        Hubungi via WhatsApp
                    </a>
                @endif
            </div>
        </div>

        @if ($this->siteInfo['address_display'] || $this->siteInfo['opening_hours'])
            <div class="mt-5 grid grid-cols-1 gap-3 border-t border-slate-200 pt-4 text-xs text-slate-600 sm:grid-cols-2">
                @if ($this->siteInfo['address_display'])
                    <div>
                        <span class="font-semibold uppercase tracking-wider text-slate-500">Alamat:</span>
                        <span class="ml-1">{{ $this->siteInfo['address_display'] }}</span>
                    </div>
                @endif

                @if ($this->siteInfo['opening_hours'])
                    <div>
                        <span class="font-semibold uppercase tracking-wider text-slate-500">Jam Buka:</span>
                        <span class="ml-1">{{ $this->siteInfo['opening_hours'] }}</span>
                    </div>
                @endif
            </div>
        @endif
    </header>

    <!-- Active promotional banners section -->
    @if (count($this->banners) > 0)
        <section class="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2">
            @foreach ($this->banners as $banner)
                <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">
                            {{ $banner['title'] }}
                        </h2>
                        @if ($banner['subtitle'])
                            <p class="mt-1 text-sm text-slate-600">
                                {{ $banner['subtitle'] }}
                            </p>
                        @endif
                    </div>

                    @if ($banner['cta_label'] && $banner['cta_url'])
                        <div class="mt-4">
                            <a
                                href="{{ $banner['cta_url'] }}"
                                class="inline-flex items-center rounded-md border px-3 py-1.5 text-xs font-semibold {{ $this->siteInfo['accent_badge_classes'] }}"
                            >
                                {{ $banner['cta_label'] }}
                            </a>
                        </div>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    <!-- Order submission confirmation banner -->
    @if ($this->submittedOrder !== null)
        <section class="mt-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5 text-emerald-950">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">Pesanan Berhasil Dikirim</p>
                    <p class="mt-1 text-lg font-bold tabular-nums">
                        Nomor Nota: {{ $this->submittedOrder['order_number'] }}
                    </p>
                    <p class="mt-0.5 text-sm tabular-nums text-emerald-800">
                        Total Tagihan: {{ $this->submittedOrder['formatted_grand_total'] }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if ($this->submittedOrder['payment_status'] !== 'paid')
                        <a
                            href="{{ $this->submittedOrder['pay_url'] }}"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800"
                        >
                            Bayar / Upload Bukti Transfer
                        </a>
                    @endif

                    @if ($this->siteInfo['has_laundry_module'])
                        <a
                            href="{{ $this->submittedOrder['track_url'] }}"
                            class="inline-flex items-center rounded-lg border border-emerald-700 bg-emerald-700 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-800"
                        >
                            Lihat Status Pesanan
                        </a>
                    @endif
                </div>
            </div>

            @if ($this->submittedOrder['can_pay_online'] && $this->submittedOrder['payment_status'] !== 'paid')
                <!-- Dual-mode Midtrans online payment tabs (Snap & Core API QRIS/VA) -->
                <div class="mt-4 space-y-4 border-t border-emerald-200 pt-4">
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($this->onlinePaymentOptions['allows_snap'])
                            <button
                                type="button"
                                wire:click="selectPaymentTab('snap')"
                                class="rounded-lg border px-3.5 py-2 text-xs font-semibold {{ $this->selectedPaymentTab === 'snap' ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                            >
                                Midtrans Snap
                            </button>
                        @endif

                        @if ($this->onlinePaymentOptions['allows_core_api'])
                            <button
                                type="button"
                                wire:click="selectPaymentTab('core_api')"
                                class="rounded-lg border px-3.5 py-2 text-xs font-semibold {{ $this->selectedPaymentTab === 'core_api' ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                            >
                                QRIS &amp; Virtual Account
                            </button>
                        @endif
                    </div>

                    @if ($this->selectedPaymentTab === 'snap' && $this->onlinePaymentOptions['allows_snap'])
                        <div class="flex flex-wrap items-center gap-2.5">
                            <button
                                type="button"
                                wire:click="payOnlineWithSnap"
                                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                            >
                                Bayar Online Sekarang (Midtrans)
                            </button>
                        </div>
                    @endif

                    @if ($this->selectedPaymentTab === 'core_api' && $this->onlinePaymentOptions['allows_core_api'])
                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($this->onlinePaymentOptions['core_channels'] as $channel)
                                @if (! $channel['is_va'])
                                    <button
                                        type="button"
                                        wire:click="payOnlineWithQris"
                                        class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-50"
                                    >
                                        {{ $channel['label'] }}
                                    </button>
                                @else
                                    <button
                                        type="button"
                                        wire:click="payOnlineWithVirtualAccount('{{ $channel['value'] }}')"
                                        class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-50"
                                    >
                                        {{ $channel['label'] }}
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    @if ($this->submittedOrder['payment_url'])
                        <!-- Snap pop-up and fallback redirect card -->
                        <div
                            x-data="{
                                loadingSnap: false,
                                openSnap() {
                                    const token = @js($this->submittedOrder['snap_token']);
                                    const clientKey = @js($this->submittedOrder['snap_client_key']);
                                    const scriptUrl = @js($this->submittedOrder['snap_js_url']);
                                    if (! token) return;
                                    if (window.snap && typeof window.snap.pay === 'function') {
                                        window.snap.pay(token);
                                        return;
                                    }
                                    if (! scriptUrl || ! clientKey) return;
                                    this.loadingSnap = true;
                                    const script = document.createElement('script');
                                    script.src = scriptUrl;
                                    script.setAttribute('data-client-key', clientKey);
                                    script.onload = () => {
                                        this.loadingSnap = false;
                                        if (window.snap && typeof window.snap.pay === 'function') {
                                            window.snap.pay(token);
                                        }
                                    };
                                    script.onerror = () => { this.loadingSnap = false; };
                                    document.head.appendChild(script);
                                }
                            }"
                            class="flex flex-col gap-3 rounded-lg border border-emerald-300 bg-white p-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <p class="text-xs text-slate-700">
                                Tautan pembayaran Midtrans siap ({{ $this->submittedOrder['gateway_reference'] }}).
                            </p>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($this->submittedOrder['snap_token'] && $this->submittedOrder['snap_client_key'])
                                    <button
                                        type="button"
                                        x-on:click="openSnap()"
                                        class="inline-flex items-center rounded-md bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800"
                                    >
                                        <span x-show="! loadingSnap">Bayar via Snap Pop-up</span>
                                        <span x-show="loadingSnap" x-cloak>Memuat...</span>
                                    </button>
                                @endif
                                <a
                                    href="{{ $this->submittedOrder['payment_url'] }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center rounded-md bg-blue-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-800"
                                >
                                    Buka Halaman Midtrans
                                </a>
                                <button
                                    type="button"
                                    wire:click="refreshPaymentStatus"
                                    class="inline-flex items-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                >
                                    Cek Status
                                </button>
                            </div>
                        </div>
                    @endif

                    @if ($this->submittedOrder['qris_string'])
                        <!-- Core API QRIS payment card -->
                        <div class="space-y-3 rounded-lg border border-emerald-300 bg-white p-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs font-semibold text-slate-800">
                                    Kode QRIS Midtrans (Berlaku hingga {{ $this->submittedOrder['expires_at_label'] ?? '-' }})
                                </p>
                                <button
                                    type="button"
                                    wire:click="refreshPaymentStatus"
                                    class="inline-flex items-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                >
                                    Cek Status
                                </button>
                            </div>
                            @if ($this->submittedOrder['qris_image_url'])
                                <div class="flex justify-center py-1">
                                    <img
                                        src="{{ $this->submittedOrder['qris_image_url'] }}"
                                        alt="QRIS {{ $this->submittedOrder['order_number'] }}"
                                        class="h-44 w-44 rounded-lg border border-slate-200 object-contain"
                                    />
                                </div>
                            @endif
                            <p class="break-all font-mono text-xs text-slate-600">
                                {{ $this->submittedOrder['qris_string'] }}
                            </p>
                            @if ($this->submittedOrder['qris_image_url'])
                                <a
                                    href="{{ $this->submittedOrder['qris_image_url'] }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center text-xs font-semibold text-blue-700 hover:underline"
                                >
                                    Buka Gambar QRIS
                                </a>
                            @endif
                        </div>
                    @endif

                    @if ($this->submittedOrder['va_number'])
                        <!-- Core API Bank Virtual Account payment card -->
                        <div
                            x-data="{ copied: false }"
                            class="space-y-2 rounded-lg border border-emerald-300 bg-white p-3"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs font-semibold text-slate-800">
                                    {{ $this->submittedOrder['va_bank'] }} Virtual Account (Berlaku hingga {{ $this->submittedOrder['expires_at_label'] ?? '-' }})
                                </p>
                                <button
                                    type="button"
                                    wire:click="refreshPaymentStatus"
                                    class="inline-flex items-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                >
                                    Cek Status
                                </button>
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-slate-50 px-3 py-2">
                                <p class="font-mono text-base font-bold tabular-nums text-slate-900">
                                    {{ $this->submittedOrder['va_number'] }}
                                </p>
                                <button
                                    type="button"
                                    x-on:click="navigator.clipboard?.writeText(@js($this->submittedOrder['va_number'])); copied = true; setTimeout(() => copied = false, 2000)"
                                    class="inline-flex items-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                >
                                    <span x-show="! copied">Salin No. VA</span>
                                    <span x-show="copied" x-cloak>Tersalin</span>
                                </button>
                            </div>
                        </div>
                    @endif
                </div>
            @elseif ($this->submittedOrder['payment_status'] === 'paid')
                <p class="mt-3 border-t border-emerald-200 pt-3 text-xs font-semibold text-emerald-800">
                    Pembayaran sudah diterima dan terkonfirmasi lunas.
                </p>
            @endif
        </section>
    @endif

    <!-- Two-column catalog grid and checkout sidebar -->
    <div id="katalog" class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-12">
        <!-- Left column: category pills, search input, and product cards -->
        <div class="space-y-5 lg:col-span-8">
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            wire:click="selectCategory(null)"
                            class="rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $this->selectedCategoryId === null ? $this->siteInfo['accent_button_classes'] : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                        >
                            Semua
                        </button>

                        @foreach ($this->categories as $category)
                            <button
                                type="button"
                                wire:click="selectCategory({{ $category['id'] }})"
                                class="rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $this->selectedCategoryId === $category['id'] ? $this->siteInfo['accent_button_classes'] : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                            >
                                {{ $category['name'] }}
                            </button>
                        @endforeach
                    </div>

                    <div class="w-full sm:w-64">
                        <input
                            type="text"
                            wire:model.live.debounce.300ms="search"
                            placeholder="Cari produk atau SKU..."
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder-slate-400 focus:border-slate-500 focus:outline-none"
                        />
                    </div>
                </div>
            </div>

            @if (count($this->catalogItems) === 0)
                <div class="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-500">
                    Belum ada produk katalog yang sesuai dengan pencarian Anda.
                </div>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ($this->catalogItems as $item)
                        <article class="flex flex-col justify-between overflow-hidden rounded-xl border border-slate-200 bg-white">
                            <!-- Top product visual: uploaded image or clean two-letter initials -->
                            <div class="h-36 w-full overflow-hidden border-b border-slate-100 bg-slate-100">
                                @if ($item['image_url'])
                                    <img
                                        src="{{ $item['image_url'] }}"
                                        alt="{{ $item['name'] }}"
                                        class="h-full w-full object-cover"
                                        loading="lazy"
                                    />
                                @else
                                    <div class="flex h-full w-full items-center justify-center">
                                        <span class="select-none text-3xl font-bold tracking-wider text-slate-500">
                                            {{ $item['initials'] }}
                                        </span>
                                    </div>
                                @endif
                            </div>

                            <div class="flex flex-1 flex-col justify-between p-5">
                                <div>
                                    @if ($item['category_name'])
                                        <span class="inline-block rounded border px-2 py-0.5 text-xs font-medium {{ $this->siteInfo['accent_badge_classes'] }}">
                                            {{ $item['category_name'] }}
                                        </span>
                                    @endif

                                    <h3 class="mt-2 text-base font-semibold text-slate-900">
                                        {{ $item['name'] }}
                                    </h3>
                                </div>

                                <div class="mt-4 divide-y divide-slate-100 border-t border-slate-100 pt-2">
                                    @foreach ($item['variants'] as $variant)
                                        <div class="flex items-center justify-between gap-3 py-2.5">
                                            <div>
                                                <p class="text-sm font-medium text-slate-800">
                                                    {{ $variant['name'] }}
                                                </p>
                                                <div class="mt-0.5 flex items-baseline gap-2 tabular-nums">
                                                    <span class="text-sm font-bold text-slate-900">
                                                        {{ $variant['formatted_final_price'] }}
                                                    </span>
                                                    @if ($variant['has_discount'])
                                                        <span class="text-xs text-slate-400 line-through">
                                                            {{ $variant['formatted_base_price'] }}
                                                        </span>
                                                    @endif
                                                    <span class="text-xs text-slate-500">/ {{ $variant['unit'] }}</span>
                                                </div>
                                            </div>

                                            @if ($this->siteInfo['enable_online_order'])
                                                <button
                                                    type="button"
                                                    wire:click="addToCart({{ $variant['id'] }})"
                                                    class="rounded-lg px-3 py-1.5 text-xs font-semibold {{ $this->siteInfo['accent_button_classes'] }}"
                                                >
                                                    + Tambah
                                                </button>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- Right column: compact shopping cart and public checkout form -->
        <aside class="lg:col-span-4">
            <div class="rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                    <h2 class="text-base font-semibold text-slate-900">Keranjang Pesanan</h2>
                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold tabular-nums text-slate-700">
                        {{ $this->cartSummary['total_qty'] }} item
                    </span>
                </div>

                @if (! $this->siteInfo['enable_online_order'])
                    <p class="py-6 text-sm text-slate-500">
                        Pemesanan online sedang dinonaktifkan. Silakan hubungi kami via WhatsApp.
                    </p>
                @elseif (! $this->cartSummary['has_items'])
                    <p class="py-6 text-sm text-slate-500">
                        Keranjang masih kosong. Pilih produk di samping untuk mulai memesan.
                    </p>
                @else
                    <div class="divide-y divide-slate-100 py-2">
                        @foreach ($this->cartSummary['items'] as $cartLine)
                            <div class="flex items-center justify-between gap-2 py-2.5">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-slate-900">
                                        {{ $cartLine['name'] }}
                                    </p>
                                    <p class="text-xs tabular-nums text-slate-500">
                                        {{ $cartLine['qty'] }} {{ $cartLine['unit'] }} • {{ $cartLine['formatted_line_total'] }}
                                    </p>
                                </div>

                                <div class="flex items-center gap-1">
                                    <button
                                        type="button"
                                        wire:click="decrementCart({{ $cartLine['variant_id'] }})"
                                        class="rounded border border-slate-300 px-2 py-0.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                    >
                                        -
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="addToCart({{ $cartLine['variant_id'] }})"
                                        class="rounded border border-slate-300 px-2 py-0.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                    >
                                        +
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="mt-2 flex items-center justify-between border-t border-slate-200 pt-3">
                        <span class="text-sm font-medium text-slate-600">Subtotal Sementara</span>
                        <span class="text-base font-bold tabular-nums text-slate-900">
                            {{ $this->cartSummary['formatted_subtotal'] }}
                        </span>
                    </div>

                    @if ($this->errorMessage)
                        <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                            {{ $this->errorMessage }}
                        </div>
                    @endif

                    <form wire:submit="submitOrder" class="mt-4 space-y-3 border-t border-slate-200 pt-4">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Nama Lengkap *</label>
                            <input
                                type="text"
                                wire:model="customerName"
                                required
                                placeholder="Nama Anda"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Nomor WhatsApp / HP</label>
                            <input
                                type="text"
                                wire:model="customerPhone"
                                placeholder="0812xxxxxxxx"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Email (Opsional)</label>
                            <input
                                type="email"
                                wire:model="customerEmail"
                                placeholder="email@contoh.com"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Alamat Pengiriman (Opsional)</label>
                            <textarea
                                wire:model="customerAddress"
                                rows="2"
                                placeholder="Alamat lengkap"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            ></textarea>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Kode Voucher (Opsional)</label>
                            <input
                                type="text"
                                wire:model="voucherCode"
                                placeholder="HEMAT10"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm uppercase focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Catatan Pesanan</label>
                            <input
                                type="text"
                                wire:model="orderNotes"
                                placeholder="Catatan tambahan"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <button
                            type="submit"
                            class="w-full rounded-lg px-4 py-2.5 text-sm font-semibold {{ $this->siteInfo['accent_button_classes'] }}"
                        >
                            Kirim Pesanan
                        </button>
                    </form>
                @endif
            </div>
        </aside>
    </div>
</div>

