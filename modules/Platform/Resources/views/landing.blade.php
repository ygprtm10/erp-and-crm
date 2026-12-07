<!DOCTYPE html>
<!-- Main public SaaS landing page displaying modular ERP & CRM capabilities and live database pricing -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta
            name="description"
            content="Platform SaaS Akuntansi, Penagihan, Stok Gudang, dan Kasir POS Multi-Tenant dengan pembayaran langsung Zero Fund Holding (Midtrans BYOG & Transfer Manual)."
        />
        <title>Software Akuntansi, Penagihan, Stok &amp; POS Multi-Tenant</title>

        <!-- Inter webfont matching Filament 5 default typography -->
        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin />
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased">
        <!-- Top editorial navigation bar -->
        <header class="border-b border-zinc-200 bg-white">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
                <a href="/" class="flex items-center gap-2.5">
                    <span class="inline-flex h-8 w-8 items-center justify-center rounded-md bg-blue-700 text-xs font-bold tracking-wider text-white">
                        ERP
                    </span>
                    <span class="text-base font-semibold tracking-tight text-zinc-950">
                        Modular Business Suite
                    </span>
                </a>

                <nav class="hidden items-center gap-6 text-sm font-medium text-zinc-600 md:flex">
                    <a href="#modul-domain" class="hover:text-zinc-950">Fitur Inti</a>
                    <a href="#paket-harga" class="hover:text-zinc-950">Paket Bundle</a>
                    <a href="#modul-addon" class="hover:text-zinc-950">Modul Add-On</a>
                </nav>

                <div class="flex items-center gap-2.5">
                    <a
                        href="/backoffice/login"
                        class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-3.5 py-2 text-sm font-medium text-zinc-700 hover:bg-zinc-50"
                    >
                        Backoffice
                    </a>
                    <a
                        href="/app/login"
                        class="inline-flex items-center rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800"
                    >
                        Masuk Panel Tenant
                    </a>
                </div>
            </div>
        </header>

        <main>
            <!-- Hero overview presenting concrete multi-tenant modular ERP & CRM value -->
            <section class="border-b border-zinc-200 bg-white">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:px-8 lg:py-20">
                    <div class="max-w-3xl">
                        <p class="text-xs font-semibold uppercase tracking-widest text-blue-700">
                            Arsitektur Modular Monolith Multi-Tenant
                        </p>
                        <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 sm:text-5xl sm:leading-tight">
                            Software akuntansi, penagihan, stok, dan kasir POS dalam satu tempat.
                        </h1>
                        <p class="mt-5 text-base leading-relaxed text-zinc-600 sm:text-lg">
                            Kelola tagihan penjualan dengan portal bayar publik, pembukuan double-entry otomatis,
                            stok multi-gudang, serta kasir POS layar penuh. Dana pembayaran pelanggan masuk 100%
                            langsung ke rekening atau akun Midtrans bisnis Anda sendiri.
                        </p>

                        <div class="mt-8 flex flex-wrap items-center gap-3">
                            <a
                                href="/app/register"
                                class="inline-flex items-center rounded-lg bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800"
                            >
                                Daftar Gratis 14 Hari
                            </a>
                            <a
                                href="/app/login"
                                class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-5 py-3 text-sm font-semibold text-zinc-800 hover:bg-zinc-50"
                            >
                                Masuk Panel Tenant
                            </a>
                            <a
                                href="#paket-harga"
                                class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-5 py-3 text-sm font-semibold text-zinc-800 hover:bg-zinc-50"
                            >
                                Lihat Paket Harga
                            </a>
                            <a
                                href="/backoffice/login"
                                class="inline-flex items-center px-3 py-3 text-sm font-medium text-zinc-600 hover:text-zinc-950"
                            >
                                Login Super Admin
                            </a>
                        </div>
                    </div>

                    <!-- Core operational metrics strip -->
                    <dl class="mt-12 grid grid-cols-1 gap-4 border-t border-zinc-200 pt-8 sm:grid-cols-3">
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500">
                                Pembayaran Langsung Tenant
                            </dt>
                            <dd class="mt-1 text-sm font-semibold text-zinc-900">
                                Midtrans BYOG Mandiri &amp; Transfer / QRIS Statis
                            </dd>
                        </div>
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500">
                                Akuntansi Real-Time
                            </dt>
                            <dd class="mt-1 text-sm font-semibold text-zinc-900">
                                Jurnal Otomatis Seimbang dengan Presisi Desimal
                            </dd>
                        </div>
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500">
                                Isolasi Tenant Ketat
                            </dt>
                            <dd class="mt-1 text-sm font-semibold text-zinc-900">
                                Pemisahan Data Perusahaan &amp; Hak Akses Berbasis Modul
                            </dd>
                        </div>
                    </dl>
                </div>
            </section>

            <!-- Core integrated accounting, billing, inventory, and POS capabilities grid -->
            <section id="modul-domain" class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <h2 class="text-2xl font-bold tracking-tight text-zinc-950 sm:text-3xl">
                        4 Pilar Operasional Terpadu
                    </h2>
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 sm:text-base">
                        Setiap modul terhubung melalui kontrak event lintas domain sehingga tagihan penjualan,
                        kasir POS, stok gudang, dan jurnal akuntansi selalu sinkron.
                    </p>
                </div>

                <div class="mt-8 grid grid-cols-1 gap-5 md:grid-cols-2">
                    @foreach ($domains as $domain)
                        <article class="rounded-xl border border-zinc-200 bg-white p-6">
                            <p class="text-xs font-semibold tracking-wider text-blue-700">
                                {{ $domain['code'] }}
                            </p>
                            <h3 class="mt-2 text-base font-semibold text-zinc-950">
                                {{ $domain['title'] }}
                            </h3>
                            <p class="mt-2 text-sm leading-relaxed text-zinc-600">
                                {{ $domain['summary'] }}
                            </p>
                        </article>
                    @endforeach
                </div>
            </section>

            <!-- Dynamic SaaS bundle pricing cards sourced directly from saas_bundles -->
            <section id="paket-harga" class="border-y border-zinc-200 bg-white">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:px-8">
                    <div class="max-w-2xl">
                        <h2 class="text-2xl font-bold tracking-tight text-zinc-950 sm:text-3xl">
                            Paket Bundle Industri
                        </h2>
                        <p class="mt-2 text-sm leading-relaxed text-zinc-600 sm:text-base">
                            Pilih paket siap pakai sesuai model bisnis Anda. Pembayaran langganan mendukung
                            durasi bulanan maupun tahunan via Midtrans.
                        </p>
                    </div>

                    @if (count($bundles) === 0)
                        <p class="mt-8 rounded-lg border border-zinc-200 bg-zinc-50 p-6 text-sm text-zinc-600">
                            Katalog paket langganan belum tersedia.
                        </p>
                    @else
                        <div class="mt-8 grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
                            @foreach ($bundles as $bundle)
                                <article class="flex flex-col justify-between rounded-xl border {{ $bundle['is_featured'] ? 'border-blue-700 ring-1 ring-blue-700' : 'border-zinc-200' }} bg-white p-6">
                                    <div>
                                        <div class="flex items-center justify-between gap-2">
                                            <h3 class="text-lg font-bold text-zinc-950">
                                                {{ $bundle['name'] }}
                                            </h3>
                                            @if ($bundle['is_featured'])
                                                <span class="rounded-md bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-700">
                                                    Lengkap
                                                </span>
                                            @endif
                                        </div>

                                        <div class="mt-4 border-b border-zinc-200 pb-4">
                                            <p class="text-2xl font-bold tracking-tight tabular-nums text-zinc-950">
                                                {{ $bundle['formatted_monthly_price'] }}
                                                <span class="text-xs font-normal text-zinc-500">/ bulan</span>
                                            </p>
                                            <p class="mt-1 text-xs tabular-nums text-zinc-600">
                                                Paket tahunan: {{ $bundle['formatted_annual_price'] }} / tahun
                                            </p>
                                        </div>

                                        <p class="mt-4 text-xs font-semibold uppercase tracking-wider text-zinc-500">
                                            Modul Termasuk
                                        </p>
                                        <ul class="mt-2.5 space-y-1.5 text-sm text-zinc-700">
                                            @foreach ($bundle['included_modules'] as $includedModule)
                                                <li class="flex items-start gap-2">
                                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-blue-700"></span>
                                                    <span>{{ $includedModule }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>

                                    <div class="mt-6 pt-4">
                                        <a
                                            href="/app/login"
                                            class="inline-flex w-full items-center justify-center rounded-lg px-4 py-2.5 text-sm font-semibold {{ $bundle['is_featured'] ? 'bg-blue-700 text-white hover:bg-blue-800' : 'border border-zinc-300 bg-white text-zinc-800 hover:bg-zinc-50' }}"
                                        >
                                            Berlangganan via Panel
                                        </a>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            <!-- Dynamic add-on modules table sourced directly from saas_modules -->
            <section id="modul-addon" class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <h2 class="text-2xl font-bold tracking-tight text-zinc-950 sm:text-3xl">
                        Katalog Modul Add-On Satuan
                    </h2>
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 sm:text-base">
                        Tambahkan kapabilitas tertentu kapan pun bisnis membutuhkan, dengan dependensi modul
                        yang tervalidasi otomatis.
                    </p>
                </div>

                @if (count($modules) === 0)
                    <p class="mt-8 rounded-lg border border-zinc-200 bg-white p-6 text-sm text-zinc-600">
                        Katalog modul add-on belum tersedia.
                    </p>
                @else
                    <div class="mt-8 overflow-hidden rounded-xl border border-zinc-200 bg-white">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-zinc-200 text-left text-sm">
                                <thead class="bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-600">
                                    <tr>
                                        <th class="px-5 py-3.5">Nama Modul</th>
                                        <th class="px-5 py-3.5">Kode</th>
                                        <th class="px-5 py-3.5">Dependensi</th>
                                        <th class="px-5 py-3.5 text-right">Harga Bulanan</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-200">
                                    @foreach ($modules as $module)
                                        <tr class="hover:bg-zinc-50">
                                            <td class="px-5 py-3.5 font-semibold text-zinc-900">
                                                {{ $module['name'] }}
                                            </td>
                                            <td class="px-5 py-3.5 font-mono text-xs text-zinc-600">
                                                {{ $module['slug'] }}
                                            </td>
                                            <td class="px-5 py-3.5 text-zinc-600">
                                                {{ $module['dependency_label'] }}
                                            </td>
                                            <td class="px-5 py-3.5 text-right font-semibold tabular-nums text-zinc-950">
                                                {{ $module['formatted_monthly_price'] }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </section>
        </main>

        <!-- Clean operational footer with direct portal access -->
        <footer class="border-t border-zinc-200 bg-white">
            <div class="mx-auto flex max-w-6xl flex-col items-start justify-between gap-4 px-4 py-8 text-sm text-zinc-600 sm:flex-row sm:items-center sm:px-6 lg:px-8">
                <p>Modular SaaS ERP &amp; CRM — Multi-Tenant Business Platform.</p>
                <div class="flex items-center gap-5">
                    <a href="/app/login" class="font-medium text-zinc-800 hover:text-blue-700">Masuk Panel Tenant</a>
                    <a href="/backoffice/login" class="font-medium text-zinc-800 hover:text-blue-700">Login Super Admin</a>
                </div>
            </div>
        </footer>
    </body>
</html>

