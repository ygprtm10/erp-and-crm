<!-- Public QR table self-order menu sending orders directly to the kitchen queue -->
<div class="mx-auto max-w-5xl px-4 py-6 sm:px-6">
    <!-- Outlet and active table header -->
    <header class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">
                    {{ $this->tableInfo['branch_name'] }}
                </p>
                <h1 class="mt-1 text-2xl font-bold tracking-tight text-slate-900">
                    {{ $this->tableInfo['company_name'] }}
                </h1>
            </div>

            <div class="inline-flex items-center gap-2 self-start rounded-lg border border-slate-300 bg-slate-100 px-3.5 py-2">
                <span class="text-xs font-medium text-slate-600">Meja Aktif</span>
                <span class="font-mono text-sm font-bold text-slate-900">{{ $this->tableInfo['table_number'] }}</span>
            </div>
        </div>
    </header>

    <!-- Submitted table order confirmation card -->
    @if ($this->submittedOrder !== null)
        <section class="mt-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5 text-emerald-950">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">
                        Pesanan Terkirim ke Dapur
                    </p>
                    <h2 class="mt-1 text-lg font-bold tabular-nums">
                        {{ $this->submittedOrder['order_number'] }} (Meja {{ $this->submittedOrder['table_number'] }})
                    </h2>
                </div>

                <span class="inline-flex items-center rounded-md border border-emerald-300 bg-white px-3 py-1 text-xs font-semibold text-emerald-800">
                    Status: {{ $this->submittedOrder['order_status_label'] }}
                </span>
            </div>

            <div class="mt-4 divide-y divide-emerald-200 border-t border-emerald-200 pt-2">
                @foreach ($this->submittedOrder['items'] as $orderedItem)
                    <div class="flex items-center justify-between gap-3 py-2 text-sm">
                        <div>
                            <span class="font-semibold tabular-nums">{{ $orderedItem['qty'] }}x</span>
                            <span class="ml-1">{{ $orderedItem['name'] }}</span>
                            @if ($orderedItem['notes'])
                                <span class="ml-2 text-xs text-emerald-700">({{ $orderedItem['notes'] }})</span>
                            @endif
                        </div>
                        <span class="text-xs font-semibold text-emerald-800">{{ $orderedItem['kitchen_status_label'] }}</span>
                    </div>
                @endforeach
            </div>

            <div class="mt-3 flex items-center justify-between border-t border-emerald-200 pt-3 text-sm font-bold tabular-nums">
                <span>Total Pesanan</span>
                <span>{{ $this->submittedOrder['formatted_grand_total'] }}</span>
            </div>
        </section>
    @endif

    <!-- Two-column menu list and kitchen order summary -->
    <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-12">
        <!-- Menu filter tabs and items -->
        <div class="space-y-4 lg:col-span-7">
            <div class="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-white p-3.5">
                <button
                    type="button"
                    wire:click="selectCategory(null)"
                    class="rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $this->selectedCategoryId === null ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                >
                    Semua Menu
                </button>

                @foreach ($this->categories as $category)
                    <button
                        type="button"
                        wire:click="selectCategory({{ $category['id'] }})"
                        class="rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $this->selectedCategoryId === $category['id'] ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                    >
                        {{ $category['name'] }}
                    </button>
                @endforeach
            </div>

            @if (count($this->menuItems) === 0)
                <div class="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-500">
                    Menu belum tersedia untuk kategori ini.
                </div>
            @else
                <div class="space-y-3">
                    @foreach ($this->menuItems as $menu)
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <div class="flex items-center justify-between">
                                <h2 class="text-base font-semibold text-slate-900">{{ $menu['name'] }}</h2>
                                @if ($menu['category_name'])
                                    <span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">
                                        {{ $menu['category_name'] }}
                                    </span>
                                @endif
                            </div>

                            <div class="mt-3 divide-y divide-slate-100 border-t border-slate-100 pt-1">
                                @foreach ($menu['variants'] as $variant)
                                    <div class="space-y-2 py-2.5">
                                        <div class="flex items-center justify-between gap-3">
                                            <div>
                                                <p class="text-sm font-medium text-slate-800">{{ $variant['name'] }}</p>
                                                <div class="mt-0.5 flex items-baseline gap-2 tabular-nums">
                                                    <span class="text-sm font-bold text-slate-900">{{ $variant['formatted_final_price'] }}</span>
                                                    @if ($variant['has_discount'])
                                                        <span class="text-xs text-slate-400 line-through">{{ $variant['formatted_base_price'] }}</span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="flex items-center gap-2">
                                                @if ($variant['cart_qty'] > 0)
                                                    <button
                                                        type="button"
                                                        wire:click="decrementItem({{ $variant['id'] }})"
                                                        class="h-8 w-8 rounded-lg border border-slate-300 bg-white text-sm font-bold text-slate-700 hover:bg-slate-50"
                                                    >
                                                        -
                                                    </button>
                                                    <span class="w-6 text-center text-sm font-semibold tabular-nums text-slate-900">
                                                        {{ $variant['cart_qty'] }}
                                                    </span>
                                                @endif

                                                <button
                                                    type="button"
                                                    wire:click="incrementItem({{ $variant['id'] }})"
                                                    class="h-8 rounded-lg bg-slate-900 px-3 text-xs font-semibold text-white hover:bg-slate-800"
                                                >
                                                    +
                                                </button>
                                            </div>
                                        </div>

                                        @if ($variant['cart_qty'] > 0)
                                            <input
                                                type="text"
                                                wire:model.lazy="cart.{{ $variant['id'] }}.notes"
                                                placeholder="Catatan dapur item ini (mis. pedas sedang, tanpa es)"
                                                class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs text-slate-800 placeholder-slate-400 focus:border-slate-400 focus:bg-white focus:outline-none"
                                            />
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- Table order summary and kitchen submission panel -->
        <aside class="lg:col-span-5">
            <div class="rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                    <h2 class="text-base font-semibold text-slate-900">Ringkasan Pesanan Meja</h2>
                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold tabular-nums text-slate-700">
                        {{ $this->cartSummary['total_qty'] }} item
                    </span>
                </div>

                @if (! $this->cartSummary['has_items'])
                    <p class="py-6 text-sm text-slate-500">
                        Belum ada menu dipilih. Tekan tombol + pada daftar menu untuk memesan.
                    </p>
                @else
                    <div class="divide-y divide-slate-100 py-2">
                        @foreach ($this->cartSummary['items'] as $cartItem)
                            <div class="flex items-start justify-between gap-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-slate-900">
                                        <span class="tabular-nums">{{ $cartItem['qty'] }}x</span> {{ $cartItem['name'] }}
                                    </p>
                                    @if ($cartItem['notes'] !== '')
                                        <p class="mt-0.5 text-xs text-slate-500">Catatan: {{ $cartItem['notes'] }}</p>
                                    @endif
                                </div>
                                <span class="text-sm font-semibold tabular-nums text-slate-900">
                                    {{ $cartItem['formatted_line_total'] }}
                                </span>
                            </div>
                        @endforeach
                    </div>

                    <div class="mt-2 flex items-center justify-between border-t border-slate-200 pt-3">
                        <span class="text-sm font-medium text-slate-600">Subtotal</span>
                        <span class="text-base font-bold tabular-nums text-slate-900">
                            {{ $this->cartSummary['formatted_subtotal'] }}
                        </span>
                    </div>

                    @if ($this->errorMessage)
                        <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                            {{ $this->errorMessage }}
                        </div>
                    @endif

                    <form wire:submit="submitTableOrder" class="mt-4 space-y-3 border-t border-slate-200 pt-4">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Nama Pemesan (Opsional)</label>
                            <input
                                type="text"
                                wire:model="customerName"
                                placeholder="Nama Anda"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700">Catatan Tambahan</label>
                            <input
                                type="text"
                                wire:model="orderNotes"
                                placeholder="Catatan untuk dapur"
                                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                            />
                        </div>

                        <button
                            type="submit"
                            class="w-full rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Kirim Pesanan ke Dapur
                        </button>
                    </form>
                @endif
            </div>
        </aside>
    </div>
</div>

