<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Platform\Enums\BlogPostStatus;
use Modules\Platform\Enums\FaqPlacement;
use Modules\Platform\Models\BlogCategory;
use Modules\Platform\Models\BlogPost;
use Modules\Platform\Models\HelpArticle;
use Modules\Platform\Models\HelpCategory;
use Modules\Platform\Models\LandingClientLogo;
use Modules\Platform\Models\LandingFaq;
use Modules\Platform\Models\LandingMediaSlot;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Models\LandingTestimonial;

/**
 * Seeds complete, idempotent bilingual CMS defaults for the Kledo-style public website, SEO blog, and Help Center.
 */
class LandingCmsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->seedSiteSettings();
        $this->seedMediaSlots();
        $this->seedClientLogos();
        $this->seedTestimonials();
        $this->seedFaqs();
        $this->seedBlogContent();
        $this->seedHelpCenterContent();
    }

    /**
     * Seed the singleton LandingSiteSetting row idempotently without overwriting existing admin edits.
     */
    private function seedSiteSettings(): void
    {
        if (LandingSiteSetting::query()->exists()) {
            return;
        }

        LandingSiteSetting::query()->create(LandingSiteSetting::defaultAttributes());
    }

    /**
     * Seed all 12 system media slots with bilingual upload instructions and null initial image_path.
     */
    private function seedMediaSlots(): void
    {
        $slots = [
            [
                'key' => 'hero_dashboard',
                'page_group' => 'landing',
                'title_id' => 'Preview Dashboard Keuangan & Arus Kas',
                'title_en' => 'Financial Dashboard & Cash Flow Preview',
                'upload_instruction_id' => 'Unggah screenshot tampilan Dashboard /app (grafik Arus Kas, ringkasan Penjualan, & Tagihan Jatuh Tempo) dengan latar bersih.',
                'upload_instruction_en' => 'Upload a crisp screenshot of the /app Dashboard (Cash Flow chart, Sales overview, and Upcoming Bills).',
                'recommended_size' => '1440x900 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 1,
            ],
            [
                'key' => 'workflow_onboarding',
                'page_group' => 'landing',
                'title_id' => 'Ilustrasi Registrasi Mandiri & Auto-Provisioning COA',
                'title_en' => 'Self-Service Onboarding & Auto-COA Illustration',
                'upload_instruction_id' => 'Unggah tangkapan layar Checklist Onboarding dan struktur Daftar Akun (COA) otomatis pasca registrasi.',
                'upload_instruction_en' => 'Upload a screenshot showing the Onboarding Checklist and automated Chart of Accounts provisioning.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 2,
            ],
            [
                'key' => 'feature_invoicing',
                'page_group' => 'features',
                'title_id' => 'Screenshot Penjualan & Portal Bayar Publik /pay',
                'title_en' => 'Sales Invoicing & Public /pay Checkout Screenshot',
                'upload_instruction_id' => 'Unggah screenshot halaman Tagihan Penjualan atau portal bayar /pay dengan pilihan Midtrans BYOG & Transfer Manual.',
                'upload_instruction_en' => 'Upload a screenshot of Sales Invoicing or the public /pay portal showing BYOG Midtrans & Manual Transfer.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 3,
            ],
            [
                'key' => 'feature_pos',
                'page_group' => 'features',
                'title_id' => 'Screenshot Layar Kasir POS (/pos) & Struk Termal',
                'title_en' => 'Full-Screen POS Cashier (/pos) & Thermal Receipt',
                'upload_instruction_id' => 'Unggah screenshot aplikasi Kasir POS layar penuh (/pos) beserta keranjang belanja dan preview struk termal.',
                'upload_instruction_en' => 'Upload a screenshot of the dedicated /pos cashier interface with cart and thermal receipt preview.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 4,
            ],
            [
                'key' => 'feature_purchasing_inventory',
                'page_group' => 'features',
                'title_id' => 'Screenshot Pembelian (AP) & Stock Opname Gudang',
                'title_en' => 'Purchasing (AP) & Warehouse Stock Opname Screenshot',
                'upload_instruction_id' => 'Unggah screenshot daftar Tagihan Pembelian (AP) atau halaman Stock Opname persediaan multi-gudang.',
                'upload_instruction_en' => 'Upload a screenshot of Purchase Bills (AP) or multi-warehouse Stock Opname adjustments.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 5,
            ],
            [
                'key' => 'feature_accounting_tags',
                'page_group' => 'features',
                'title_id' => 'Screenshot Laporan Laba Rugi Multi-Divisi & Kas Bank',
                'title_en' => 'Divisional Profit & Loss & Cash/Bank Report',
                'upload_instruction_id' => 'Unggah screenshot Laporan Laba Rugi terfilter per Tag/Divisi atau halaman ringkasan Kas & Bank.',
                'upload_instruction_en' => 'Upload a screenshot of the Profit & Loss report filtered by Division Tag or the Cash & Bank summary.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 6,
            ],
            [
                'key' => 'feature_rbac_reports',
                'page_group' => 'features',
                'title_id' => 'Screenshot Manajemen Staf RBAC & Ekspor Laporan',
                'title_en' => 'Staff RBAC Roles & PDF/Excel Export Preview',
                'upload_instruction_id' => 'Unggah screenshot halaman Manajemen Staf (Owner, Admin, Kasir, Keuangan) atau hasil ekspor PDF/Excel.',
                'upload_instruction_en' => 'Upload a screenshot of Staff RBAC management or exported PDF/Excel financial reports.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 7,
            ],
            [
                'key' => 'solution_retail',
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Toko Retail & Grosir',
                'title_en' => 'Retail & Wholesale Solution Visual',
                'upload_instruction_id' => 'Unggah foto operasional toko retail/gudang atau mockup stok barang multi-cabang yang bersih.',
                'upload_instruction_en' => 'Upload a clean visual of retail store operations or a multi-branch inventory mockup.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 8,
            ],
            [
                'key' => 'solution_multi_unit',
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Multi-Unit (Rusunawa: Sewa + Warung + Laundry)',
                'title_en' => 'Multi-Unit Solution Visual (Rentals + Mini-Mart + Laundry)',
                'upload_instruction_id' => 'Unggah visual operasional properti multi-unit (Rusunawa/Kost + Warung + Laundry) atau grafik Laba Rugi per Tag Divisi.',
                'upload_instruction_en' => 'Upload a multi-unit property showcase or divisional P&L breakdown graphic.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 9,
            ],
            [
                'key' => 'solution_service',
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Perusahaan Jasa & Agensi',
                'title_en' => 'Service & Agency Solution Visual',
                'upload_instruction_id' => 'Unggah visual tim jasa/konsultan atau contoh invoice PDF & halaman bayar /pay untuk klien.',
                'upload_instruction_en' => 'Upload a visual of a service business team or a branded PDF invoice & /pay checkout preview.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 10,
            ],
            [
                'key' => 'solution_fnb_pos',
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Outlet F&B & Kasir POS',
                'title_en' => 'F&B & Fast POS Outlet Visual',
                'upload_instruction_id' => 'Unggah foto meja kasir kafe/F&B menggunakan tablet/desktop /pos dengan printer struk termal.',
                'upload_instruction_en' => 'Upload a photo of a cafe/F&B counter running /pos with a thermal receipt printer.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
                'sort_order' => 11,
            ],
            [
                'key' => 'about_showcase',
                'page_group' => 'about',
                'title_id' => 'Visual Tim & Arsitektur Zero Fund Holding',
                'title_en' => 'Team & Zero Fund Holding Architecture Showcase',
                'upload_instruction_id' => 'Unggah foto tim produk, ruang kerja, atau diagram arsitektur keamanan BYOG Zero Fund Holding.',
                'upload_instruction_en' => 'Upload a team photo, workspace image, or BYOG Zero Fund Holding architecture visual.',
                'recommended_size' => '1280x720 px',
                'aspect_ratio' => '16:9',
                'sort_order' => 12,
            ],
        ];

        foreach ($slots as $slot) {
            LandingMediaSlot::query()->firstOrCreate(
                ['key' => $slot['key']],
                array_merge($slot, [
                    'image_path' => null,
                    'alt_text_id' => $slot['title_id'],
                    'alt_text_en' => $slot['title_en'],
                ]),
            );
        }
    }

    /**
     * Seed 5 sample client logos with null logo_path so clean logo placeholders appear out of the box.
     */
    private function seedClientLogos(): void
    {
        $logos = [
            ['name' => 'Rusunawa Sejahtera', 'industry' => 'Properti & Multi-Unit', 'sort_order' => 1],
            ['name' => 'Toko Maju Bersama', 'industry' => 'Retail & Grosir', 'sort_order' => 2],
            ['name' => 'CV Mandiri Jasa', 'industry' => 'Jasa Profesional', 'sort_order' => 3],
            ['name' => 'Kopi Nusantara POS', 'industry' => 'F&B & Kasir', 'sort_order' => 4],
            ['name' => 'Berkah Distribusi', 'industry' => 'Distributor & Stok', 'sort_order' => 5],
        ];

        foreach ($logos as $logo) {
            LandingClientLogo::query()->firstOrCreate(
                ['name' => $logo['name']],
                [
                    'industry' => $logo['industry'],
                    'logo_path' => null,
                    'website_url' => null,
                    'is_active' => true,
                    'sort_order' => $logo['sort_order'],
                ],
            );
        }
    }

    /**
     * Seed 3 bilingual customer testimonials representing Multi-Unit Rusunawa, Retail, and Service SMEs.
     */
    private function seedTestimonials(): void
    {
        $testimonials = [
            [
                'author_name' => 'Hendra Wijaya',
                'company_name' => 'Rusunawa Sejahtera',
                'author_role_id' => 'Kepala Pengelola Unit',
                'author_role_en' => 'Operations Manager',
                'quote_id' => 'Sebelumnya pembukuan sewa kamar, warung, dan laundry selalu tercampur di spreadsheet. Sekarang dengan Tag/Divisi dan Transaksi Berulang, tagihan bulanan terkirim otomatis dan Laba Rugi tiap unit bisa dicek kapan saja.',
                'quote_en' => 'Previously our room rentals, mini-mart, and laundry bookkeeping were tangled in spreadsheets. Now Division Tags and Recurring Invoices automate monthly billing and isolate each unit\'s Profit & Loss instantly.',
                'rating' => 5,
                'sort_order' => 1,
            ],
            [
                'author_name' => 'Siti Rahmawati',
                'company_name' => 'Toko Maju Bersama',
                'author_role_id' => 'Pemilik Usaha Retail',
                'author_role_en' => 'Retail Store Owner',
                'quote_id' => 'Kasir /pos layar penuh sangat cepat dipakai staf kami. Setiap penutupan shift langsung cocok dengan saldo kas, stok gudang otomatis terpotong, dan Stock Opname tidak lagi memakan waktu berhari-hari.',
                'quote_en' => 'The full-screen /pos cashier is fast for our counter staff. Every shift close reconciles cleanly with cash balances, warehouse stock deducts automatically, and Stock Opname takes a fraction of the time.',
                'rating' => 5,
                'sort_order' => 2,
            ],
            [
                'author_name' => 'Budi Santoso',
                'company_name' => 'CV Mandiri Jasa',
                'author_role_id' => 'Direktur Keuangan',
                'author_role_en' => 'Finance Director',
                'quote_id' => 'Fitur portal bayar publik /pay dengan sistem BYOG membuat klien bisa langsung transfer ke rekening perusahaan kami atau via Midtrans milik sendiri tanpa potongan escrow. Piutang jauh lebih cepat tertagih.',
                'quote_en' => 'The public /pay portal with BYOG settlement lets clients pay directly to our own bank account or Midtrans merchant with zero escrow holding. Receivables get collected significantly faster.',
                'rating' => 5,
                'sort_order' => 3,
            ],
        ];

        foreach ($testimonials as $item) {
            LandingTestimonial::query()->firstOrCreate(
                [
                    'author_name' => $item['author_name'],
                    'company_name' => $item['company_name'],
                ],
                array_merge($item, [
                    'is_featured' => true,
                    'is_active' => true,
                ]),
            );
        }
    }

    /**
     * Seed 6 bilingual FAQs distributed cleanly across landing and pricing pages.
     */
    private function seedFaqs(): void
    {
        $faqs = [
            [
                'placement' => FaqPlacement::Both->value,
                'question_id' => 'Apakah benar dana pembayaran pelanggan masuk 100% langsung ke rekening kami?',
                'question_en' => 'Do customer payments really settle 100% directly into our own account?',
                'answer_id' => 'Ya. Kami menerapkan arsitektur Zero Fund Holding (BYOG). Anda dapat menggunakan rekening bank & QRIS statis milik sendiri atau menghubungkan akun Midtrans perusahaan Anda sendiri tanpa dana tertahan di platform.',
                'answer_en' => 'Yes. We strictly enforce a Zero Fund Holding (BYOG) architecture. You can receive transfers into your own bank/static QRIS accounts or connect your own Midtrans merchant account with zero platform holding.',
                'sort_order' => 1,
            ],
            [
                'placement' => FaqPlacement::Both->value,
                'question_id' => 'Bagaimana cara kerja Free Trial 14 Hari?',
                'question_en' => 'How does the 14-Day Free Trial work?',
                'answer_id' => 'Cukup daftar di halaman registrasi tanpa kartu kredit. Sistem akan langsung melakukan Auto-Provisioning Daftar Akun (COA) sesuai jenis usaha Anda dan membuka akses penuh fitur inti selama 14 hari.',
                'answer_en' => 'Simply sign up on the registration page without a credit card. Our platform automatically provisions a business-ready Chart of Accounts and unlocks full core capabilities for 14 days.',
                'sort_order' => 2,
            ],
            [
                'placement' => FaqPlacement::Landing->value,
                'question_id' => 'Bisakah satu perusahaan memisahkan laporan Laba Rugi untuk beberapa unit usaha?',
                'question_en' => 'Can one company separate Profit & Loss reports across multiple business units?',
                'answer_id' => 'Bisa. Anda cukup membuat Tag/Divisi seperti Sewa Kamar, Warung POS, dan Laundry, lalu menandainya pada transaksi dan biaya. Laporan Laba Rugi dapat difilter langsung per Tag/Divisi secara real-time.',
                'answer_en' => 'Absolutely. Create Division Tags such as Room Rentals, Mini-Mart POS, and Laundry, attach them to transactions and expenses, and filter Profit & Loss reports per tag in real time.',
                'sort_order' => 3,
            ],
            [
                'placement' => FaqPlacement::Pricing->value,
                'question_id' => 'Apa keuntungan memilih paket berlangganan Tahunan?',
                'question_en' => 'What is the benefit of choosing Annual billing?',
                'answer_id' => 'Dengan berlangganan Tahunan Anda menghemat 35% dibandingkan tarif bulanan reguler, tanpa biaya setup tambahan, serta bebas menambah modul add-on kapan pun dibutuhkan.',
                'answer_en' => 'Annual billing saves you 35% compared to standard monthly pricing with zero setup fees, and you can still add individual add-on modules anytime.',
                'sort_order' => 4,
            ],
            [
                'placement' => FaqPlacement::Pricing->value,
                'question_id' => 'Apakah saya bisa upgrade paket atau tambah modul add-on di tengah jalan?',
                'question_en' => 'Can I upgrade my plan or add individual modules later?',
                'answer_id' => 'Tentu saja. Anda bisa mulai dari paket Starter lalu mengaktifkan modul Akuntansi, Inventori, atau Kasir POS kapan saja langsung dari menu Langganan di dalam aplikasi tanpa migrasi data.',
                'answer_en' => 'Yes. You can start on Starter and activate Accounting, Inventory, or POS Cashier anytime directly from your in-app Subscription screen without any data migration.',
                'sort_order' => 5,
            ],
            [
                'placement' => FaqPlacement::Both->value,
                'question_id' => 'Apakah laporan keuangan bisa diekspor ke PDF dan Excel (.xlsx)?',
                'question_en' => 'Can financial reports be exported to PDF and Excel (.xlsx)?',
                'answer_id' => 'Ya. Seluruh laporan utama (Laba Rugi, Neraca, Neraca Saldo, AR/AP Aging) dapat diekspor ke PDF dan Excel (.xlsx), sedangkan Invoice, Penawaran, PO, dan Struk Kasir POS siap cetak langsung.',
                'answer_en' => 'Yes. All major financial statements (Profit & Loss, Balance Sheet, Trial Balance, AR/AP Aging) export cleanly to PDF and Excel (.xlsx), while Invoices, Quotes, POs, and POS Receipts print directly.',
                'sort_order' => 6,
            ],
        ];

        foreach ($faqs as $faq) {
            LandingFaq::query()->firstOrCreate(
                ['question_id' => $faq['question_id']],
                array_merge($faq, ['is_active' => true]),
            );
        }
    }

    /**
     * Seed 3 bilingual SEO blog categories and 3 published articles.
     */
    private function seedBlogContent(): void
    {
        $authorId = User::query()->where('is_super_admin', true)->value('id');

        $categories = [
            [
                'slug' => 'akuntansi-umkm',
                'name_id' => 'Akuntansi UMKM',
                'name_en' => 'SME Accounting',
                'description_id' => 'Panduan pembukuan double-entry, arus kas, dan laporan keuangan untuk pemilik UMKM.',
                'description_en' => 'Double-entry bookkeeping, cash flow, and financial statement guides for SMEs.',
                'sort_order' => 1,
            ],
            [
                'slug' => 'tips-bisnis',
                'name_id' => 'Tips Bisnis',
                'name_en' => 'Business Tips',
                'description_id' => 'Strategi operasional multi-unit, pengendalian stok, dan percepatan penagihan piutang.',
                'description_en' => 'Multi-unit operational strategies, inventory control, and faster receivables collection.',
                'sort_order' => 2,
            ],
            [
                'slug' => 'update-produk',
                'name_id' => 'Update Produk',
                'name_en' => 'Product Updates',
                'description_id' => 'Rilis fitur terbaru mulai dari BYOG Midtrans, Kasir POS, hingga ekspor Excel.',
                'description_en' => 'Latest platform releases covering BYOG Midtrans, POS cashier, and Excel reporting.',
                'sort_order' => 3,
            ],
        ];

        $categoryIds = [];

        foreach ($categories as $category) {
            $model = BlogCategory::query()->firstOrCreate(
                ['slug' => $category['slug']],
                array_merge($category, ['is_active' => true]),
            );
            $categoryIds[$category['slug']] = $model->getKey();
        }

        $posts = [
            [
                'blog_category_id' => $categoryIds['akuntansi-umkm'],
                'slug' => 'cara-memisahkan-laba-rugi-bisnis-multi-unit-dengan-tag-divisi',
                'title_id' => 'Cara Memisahkan Laba Rugi Bisnis Multi-Unit (Sewa, Warung & Laundry) dengan Tag Divisi',
                'title_en' => 'How to Separate Multi-Unit Business Profit & Loss Using Division Tags',
                'excerpt_id' => 'Pelajari bagaimana pengelola properti dan UMKM multi-unit dapat memantau margin bersih setiap lini usaha secara real-time dalam satu pembukuan.',
                'excerpt_en' => 'Learn how multi-unit property managers and SMEs monitor net margins across room rentals, mini-marts, and laundry inside one accounting workspace.',
                'content_id' => '<h2>Mengapa Laporan Laba Rugi Gabungan Saja Tidak Cukup?</h2><p>Banyak bisnis di Indonesia—seperti pengelola Rusunawa, kost eksklusif, atau koperasi—menjalankan beberapa unit usaha sekaligus: sewa kamar, warung kebutuhan harian, hingga layanan laundry. Jika seluruh pemasukan dan biaya digabung tanpa pemisahan divisi, pemilik usaha sulit mengetahui unit mana yang benar-benar mencetak laba dan unit mana yang bocor biaya.</p><h2>Langkah Praktis Menerapkan Tag/Divisi</h2><ol><li>Buat Tag untuk setiap lini usaha: <strong>Sewa Kamar</strong>, <strong>Warung POS</strong>, dan <strong>Laundry</strong>.</li><li>Pasang Tag default Warung pada layar Kasir POS sehingga setiap transaksi harian otomatis terklasifikasi.</li><li>Gunakan Transaksi Berulang untuk tagihan sewa kamar bulanan dengan Tag Sewa Kamar.</li><li>Buka menu Laporan Keuangan lalu pilih filter Tag untuk melihat Laba Rugi masing-masing unit secara instan.</li></ol><blockquote>Dengan pemisahan divisi yang disiplin sejak hari pertama, keputusan ekspansi maupun efisiensi biaya dapat diambil berdasarkan data aktual, bukan tebakan.</blockquote>',
                'content_en' => '<h2>Why Consolidated Profit &amp; Loss Alone Is Not Enough</h2><p>Many growing businesses operate multiple units under one legal entity—such as room rentals, a lobby mini-mart, and a laundry counter. When revenue and operational expenses are blended together, owners cannot see which unit drives real profit and which unit leaks margin.</p><h2>Practical Steps to Implement Division Tags</h2><ol><li>Create dedicated Tags for each business line: <strong>Room Rentals</strong>, <strong>Mini-Mart POS</strong>, and <strong>Laundry</strong>.</li><li>Configure a default POS tag so every counter receipt classifies automatically.</li><li>Schedule monthly rent invoices with Recurring Billing tagged to Room Rentals.</li><li>Filter the real-time Profit &amp; Loss statement by Tag anytime to inspect net profit per division.</li></ol><blockquote>Disciplined divisional tagging turns one accounting workspace into clear unit-level financial intelligence.</blockquote>',
                'is_featured' => true,
                'published_at' => now()->subDays(5),
                'meta_title_id' => 'Memisahkan Laba Rugi Bisnis Multi-Unit dengan Tag Divisi',
                'meta_title_en' => 'Separating Multi-Unit Profit & Loss with Division Tags',
                'meta_description_id' => 'Panduan memantau Laba Rugi terpisah untuk Sewa Kamar, Warung POS, dan Laundry menggunakan fitur Tag/Divisi akuntansi.',
                'meta_description_en' => 'Step-by-step guide to tracking separate Profit & Loss reports across room rentals, POS mini-marts, and laundry using Division Tags.',
            ],
            [
                'blog_category_id' => $categoryIds['tips-bisnis'],
                'slug' => 'keunggulan-sistem-pembayaran-byog-zero-fund-holding-untuk-arus-kas-umkm',
                'title_id' => 'Mengapa Arsitektur Pembayaran BYOG (Zero Fund Holding) Lebih Aman bagi Arus Kas UMKM',
                'title_en' => 'Why BYOG (Zero Fund Holding) Payment Architecture Protects SME Cash Flow',
                'excerpt_id' => 'Pahami perbedaan antara platform yang menahan dana penjualan pelanggan dengan sistem BYOG di mana 100% dana masuk langsung ke rekening Anda.',
                'excerpt_en' => 'Understand why direct-to-merchant BYOG payment links beat escrow-style holding for daily SME liquidity and regulatory clarity.',
                'content_id' => '<h2>Arus Kas Cepat adalah Napas Bisnis</h2><p>Saat pelanggan melunasi tagihan penjualan, keterlambatan pencairan dana selama berhari-hari dapat menghambat pembelian bahan baku maupun stok ulang barang. Dengan arsitektur <strong>Zero Fund Holding (BYOG)</strong>, setiap pembayaran melalui tautan <code>/pay</code> masuk langsung ke akun Midtrans milik perusahaan Anda sendiri atau langsung ke rekening bank &amp; QRIS statis Anda.</p><h2>Manfaat Utama untuk Pemilik Bisnis</h2><ul><li><strong>Tanpa Dana Tertahan:</strong> Tidak ada proses withdraw manual dari dompet pihak ketiga.</li><li><strong>Rekonsiliasi Otomatis:</strong> Webhook terverifikasi langsung menandai invoice lunas dan membentuk jurnal Kas/Bank secara real-time.</li><li><strong>Fleksibel untuk Semua Pelanggan:</strong> Mendukung Virtual Account, QRIS, maupun unggah bukti transfer manual dengan verifikasi satu klik.</li></ul>',
                'content_en' => '<h2>Fast Cash Flow Keeps Operations Moving</h2><p>When customers pay an invoice, multi-day payout holds can delay supplier restocking and operational bills. With <strong>Zero Fund Holding (BYOG)</strong>, every payment made via your public <code>/pay</code> link settles directly into your own Midtrans merchant account or directly to your company bank &amp; static QRIS accounts.</p><h2>Key Advantages for Business Owners</h2><ul><li><strong>Zero Held Funds:</strong> No manual withdrawal requests or third-party escrow delays.</li><li><strong>Automated Reconciliation:</strong> Verified webhooks mark invoices paid and post balanced Cash/Bank journals automatically.</li><li><strong>Flexible Payment Options:</strong> Supports Virtual Accounts, QRIS, and manual bank transfer proof verification.</li></ul>',
                'is_featured' => false,
                'published_at' => now()->subDays(3),
                'meta_title_id' => 'Keunggulan Pembayaran BYOG Zero Fund Holding untuk UMKM',
                'meta_title_en' => 'Benefits of BYOG Zero Fund Holding Payments for SMEs',
                'meta_description_id' => 'Ketahui bagaimana pembayaran langsung BYOG Midtrans dan transfer manual menjaga likuiditas kas bisnis Anda.',
                'meta_description_en' => 'Discover how direct BYOG Midtrans and manual bank transfer verification safeguard SME cash flow.',
            ],
            [
                'blog_category_id' => $categoryIds['update-produk'],
                'slug' => 'panduan-stock-opname-bulanan-dan-rekonsiliasi-hpp-otomatis',
                'title_id' => 'Panduan Stock Opname Bulanan agar Stok Gudang dan Nilai Persediaan Neraca Selalu Cocok',
                'title_en' => 'Monthly Stock Opname Checklist to Keep Warehouse Inventory and Balance Sheet in Sync',
                'excerpt_id' => 'Hindari selisih stok misterius di akhir bulan dengan alur Stock Opname terstruktur yang otomatis mencatat jurnal penyesuaian persediaan.',
                'excerpt_en' => 'Prevent month-end stock discrepancies with a structured Stock Opname workflow that automatically posts inventory variance journals.',
                'content_id' => '<h2>Kenapa Stock Opname Rutin Sangat Penting?</h2><p>Meskipun penjualan kasir POS dan pembelian supplier sudah tercatat otomatis, barang rusak, susut, atau salah input tetap bisa terjadi di gudang. Melakukan <strong>Stock Opname</strong> rutin setiap akhir bulan memastikan jumlah fisik barang sama persis dengan saldo persediaan di laporan Neraca.</p><h2>Alur Kerja Stock Opname</h2><ol><li>Pilih cabang/gudang yang akan diaudit pada menu <em>Penyesuaian Stok (Stock Opname)</em>.</li><li>Masukkan hasil hitung fisik aktual untuk setiap SKU.</li><li>Sistem menghitung selisih plus/minus secara presisi dan langsung membentuk jurnal penyesuaian persediaan saat dokumen disahkan.</li></ol>',
                'content_en' => '<h2>Why Routine Stock Opname Matters</h2><p>Even with automated POS deductions and supplier receiving, shrinkage, damaged items, or picking mistakes can happen in physical warehouses. Running a monthly <strong>Stock Opname</strong> keeps physical shelf counts aligned with your Balance Sheet inventory asset value.</p><h2>Structured Stock Opname Workflow</h2><ol><li>Select the target branch/warehouse in the <em>Stock Opname</em> screen.</li><li>Enter verified physical quantities for each SKU.</li><li>Let the system compute exact positive or negative variances and automatically post inventory adjustment journals upon approval.</li></ol>',
                'is_featured' => false,
                'published_at' => now()->subDay(),
                'meta_title_id' => 'Panduan Stock Opname Bulanan & Jurnal Persediaan Otomatis',
                'meta_title_en' => 'Monthly Stock Opname & Automated Inventory Adjustment Guide',
                'meta_description_id' => 'Cara praktis menjalankan Stock Opname multi-gudang agar saldo persediaan di Neraca selalu akurat.',
                'meta_description_en' => 'Practical guide to running multi-warehouse Stock Opname so your Balance Sheet inventory stays accurate.',
            ],
        ];

        foreach ($posts as $post) {
            BlogPost::query()->firstOrCreate(
                ['slug' => $post['slug']],
                array_merge($post, [
                    'author_id' => $authorId,
                    'status' => BlogPostStatus::Published->value,
                    'cover_image_path' => null,
                ]),
            );
        }
    }

    /**
     * Seed 4 bilingual Help Center categories and 6 practical guides (4 marked popular).
     */
    private function seedHelpCenterContent(): void
    {
        $categories = [
            [
                'slug' => 'memulai-dan-akun',
                'icon' => 'heroicon-o-rocket-launch',
                'name_id' => 'Memulai & Akun',
                'name_en' => 'Getting Started & Account',
                'description_id' => 'Registrasi mandiri, Auto-Provisioning COA, Free Trial 14 Hari, dan pengaturan peran staf RBAC.',
                'description_en' => 'Self-service signup, Auto-COA provisioning, 14-day free trial, and staff RBAC setup.',
                'sort_order' => 1,
            ],
            [
                'slug' => 'penjualan-dan-pembayaran-pay',
                'icon' => 'heroicon-o-credit-card',
                'name_id' => 'Penjualan & Pembayaran /pay',
                'name_en' => 'Sales & /pay Checkout',
                'description_id' => 'Penawaran, Invoice, Transaksi Berulang, konfigurasi Midtrans BYOG, dan verifikasi transfer manual.',
                'description_en' => 'Quotes, invoices, recurring billing, BYOG Midtrans setup, and manual bank transfer verification.',
                'sort_order' => 2,
            ],
            [
                'slug' => 'kasir-pos-dan-stok',
                'icon' => 'heroicon-o-shopping-bag',
                'name_id' => 'Kasir POS & Stok',
                'name_en' => 'POS Cashier & Inventory',
                'description_id' => 'Buka/tutup shift kasir /pos, cetak struk termal, pembelian (AP), retur, dan Stock Opname.',
                'description_en' => 'Opening/closing /pos shifts, thermal receipts, purchasing (AP), returns, and Stock Opname.',
                'sort_order' => 3,
            ],
            [
                'slug' => 'akuntansi-dan-laporan',
                'icon' => 'heroicon-o-chart-bar',
                'name_id' => 'Akuntansi & Laporan',
                'name_en' => 'Accounting & Reports',
                'description_id' => 'Kas & Bank, Tag/Divisi Laba Rugi, AR/AP Aging, serta ekspor laporan ke PDF dan Excel (.xlsx).',
                'description_en' => 'Cash & Bank, divisional Profit & Loss tags, AR/AP Aging, and PDF/Excel report exports.',
                'sort_order' => 4,
            ],
        ];

        $categoryIds = [];

        foreach ($categories as $category) {
            $model = HelpCategory::query()->firstOrCreate(
                ['slug' => $category['slug']],
                array_merge($category, ['is_active' => true]),
            );
            $categoryIds[$category['slug']] = $model->getKey();
        }

        $articles = [
            [
                'help_category_id' => $categoryIds['memulai-dan-akun'],
                'slug' => 'cara-daftar-mandiri-dan-auto-provisioning-coa',
                'title_id' => 'Cara Registrasi Mandiri & Memahami Auto-Provisioning COA (Free Trial 14 Hari)',
                'title_en' => 'How to Self-Register & Understand Automated COA Provisioning (14-Day Free Trial)',
                'summary_id' => 'Langkah cepat membuat akun perusahaan pertama Anda dengan Daftar Akun (COA) siap pakai dalam 2 menit.',
                'summary_en' => 'Quick walkthrough to create your first company workspace with a ready-to-use Chart of Accounts in 2 minutes.',
                'content_id' => '<h2>Langkah Registrasi Mandiri</h2><ol><li>Klik tombol <strong>Coba Gratis</strong> atau buka halaman <code>/app/register</code>.</li><li>Isi nama lengkap, email aktif, dan kata sandi Anda.</li><li>Lanjutkan pembuatan perusahaan dengan mengisi nama usaha dan jenis bisnis (Retail, Jasa, atau Multi-Unit).</li><li>Sistem otomatis membentuk Daftar Akun (COA) standar, cabang utama, serta mengaktifkan Free Trial 14 Hari tanpa kartu kredit.</li></ol><h2>Checklist Onboarding</h2><p>Setelah masuk ke Dashboard <code>/app</code>, ikuti 4 langkah Checklist Onboarding untuk menambahkan rekening bank, produk pertama, kontak pelanggan, dan menerbitkan invoice perdana Anda.</p>',
                'content_en' => '<h2>Self-Service Registration Steps</h2><ol><li>Click <strong>Try Free</strong> or navigate to <code>/app/register</code>.</li><li>Enter your full name, email address, and password.</li><li>Complete workspace creation by specifying your company name and business type.</li><li>The platform automatically provisions a standard Chart of Accounts, main branch, and activates your 14-day free trial without a credit card.</li></ol><h2>Onboarding Checklist</h2><p>Inside the <code>/app</code> Dashboard, complete the 4-step Onboarding Checklist to configure bank accounts, add your first product, create a contact, and issue your first invoice.</p>',
                'is_popular' => true,
                'sort_order' => 1,
            ],
            [
                'help_category_id' => $categoryIds['memulai-dan-akun'],
                'slug' => 'mengatur-peran-staf-rbac-owner-admin-kasir-keuangan',
                'title_id' => 'Mengatur Hak Akses Staf RBAC (Owner, Admin, Kasir & Keuangan)',
                'title_en' => 'Configuring Staff RBAC Roles (Owner, Admin, Cashier & Finance)',
                'summary_id' => 'Batasi akses kasir dan staf keuangan secara aman sesuai tanggung jawab masing-masing.',
                'summary_en' => 'Safely scope Cashier and Finance staff permissions according to their operational duties.',
                'content_id' => '<h2>4 Peran Bawaan Perusahaan</h2><ul><li><strong>Owner:</strong> Akses penuh termasuk manajemen staf, pengaturan pembayaran BYOG, dan langganan SaaS.</li><li><strong>Admin:</strong> Mengelola operasional harian penjualan, pembelian, produk, dan kontak.</li><li><strong>Kasir:</strong> Fokus pada layar kasir <code>/pos</code>, buka/tutup shift, dan transaksi harian.</li><li><strong>Keuangan:</strong> Fokus pada jurnal, Kas &amp; Bank, biaya operasional, dan laporan keuangan.</li></ul><p>Buka menu <em>Langganan &amp; Pengaturan &rarr; Staf &amp; Hak Akses</em> untuk menambah atau mengubah peran staf kapan saja.</p>',
                'content_en' => '<h2>4 Built-In Company Roles</h2><ul><li><strong>Owner:</strong> Full access including staff management, BYOG payment settings, and SaaS billing.</li><li><strong>Admin:</strong> Manages daily sales, purchasing, products, and contacts.</li><li><strong>Cashier:</strong> Scoped to the <code>/pos</code> cashier screen, shift opening/closing, and daily receipts.</li><li><strong>Finance:</strong> Scoped to journals, Cash &amp; Bank, expenses, and financial reporting.</li></ul><p>Open <em>Subscription &amp; Settings &rarr; Staff &amp; Permissions</em> to invite or update staff roles anytime.</p>',
                'is_popular' => false,
                'sort_order' => 2,
            ],
            [
                'help_category_id' => $categoryIds['penjualan-dan-pembayaran-pay'],
                'slug' => 'cara-mengaktifkan-midtrans-byog-dan-transfer-manual-pay',
                'title_id' => 'Cara Mengaktifkan Midtrans BYOG & Transfer Manual / QRIS Statis di Portal /pay',
                'title_en' => 'How to Enable BYOG Midtrans & Manual Bank/QRIS Transfers on /pay',
                'summary_id' => 'Terima pembayaran invoice langsung ke akun Midtrans atau rekening bank milik usaha Anda sendiri.',
                'summary_en' => 'Accept invoice payments directly into your own Midtrans merchant or company bank accounts.',
                'content_id' => '<h2>Mode A: Transfer Bank &amp; QRIS Statis (Manual)</h2><ol><li>Buka menu <em>Langganan &amp; Pengaturan &rarr; Rekening &amp; QRIS Manual</em>.</li><li>Tambahkan nomor rekening bank perusahaan atau unggah gambar QRIS statis Anda.</li><li>Saat pelanggan mengunggah bukti transfer di halaman <code>/pay</code>, verifikasi dan setujui langsung dari detail Tagihan Penjualan.</li></ol><h2>Mode B: Midtrans BYOG (Midtrans Milik Sendiri)</h2><ol><li>Buka <em>Pengaturan Perusahaan</em> dan pilih mode <strong>Own Midtrans (BYOG)</strong>.</li><li>Masukkan Merchant ID, Client Key, dan Server Key dari Dashboard Midtrans Anda (disimpan terenkripsi).</li><li>Salin URL Webhook Tenant yang tampil di layar ke pengaturan Midtrans Dashboard Anda.</li></ol>',
                'content_en' => '<h2>Mode A: Manual Bank Transfer &amp; Static QRIS</h2><ol><li>Open <em>Subscription &amp; Settings &rarr; Manual Bank &amp; QRIS Accounts</em>.</li><li>Add your company bank account details or upload your static QRIS image.</li><li>When customers upload payment proofs on <code>/pay</code>, review and approve them directly inside the Sales Invoice detail view.</li></ol><h2>Mode B: BYOG Own Midtrans</h2><ol><li>Open <em>Company Settings</em> and choose <strong>Own Midtrans (BYOG)</strong>.</li><li>Enter your Merchant ID, Client Key, and Server Key from your own Midtrans Dashboard (stored encrypted).</li><li>Copy the tenant Webhook URL shown on screen into your Midtrans Notification URL settings.</li></ol>',
                'is_popular' => true,
                'sort_order' => 1,
            ],
            [
                'help_category_id' => $categoryIds['penjualan-dan-pembayaran-pay'],
                'slug' => 'membuat-transaksi-berulang-otomatis-untuk-sewa-bulanan',
                'title_id' => 'Cara Membuat Transaksi Berulang Otomatis untuk Sewa Kamar & Retainer Bulanan',
                'title_en' => 'Setting Up Automated Recurring Invoices for Monthly Rentals & Retainers',
                'summary_id' => 'Jadwalkan penerbitan invoice otomatis setiap bulan lengkap dengan Tag/Divisi dan tautan /pay.',
                'summary_en' => 'Schedule automatic monthly invoice generation complete with Division Tags and /pay checkout links.',
                'content_id' => '<h2>Kapan Menggunakan Transaksi Berulang?</h2><p>Fitur ini sangat cocok untuk tagihan sewa kamar Rusunawa/kost, iuran perawatan bulanan, maupun kontrak retainer jasa.</p><h2>Langkah Pembuatan</h2><ol><li>Masuk ke menu <em>Penjualan &rarr; Transaksi Berulang</em> dan klik <strong>Buat Jadwal Baru</strong>.</li><li>Pilih pelanggan, item tagihan, frekuensi (Bulanan/Mingguan/Tahunan), dan Tag/Divisi terkait.</li><li>Aktifkan jadwal agar sistem otomatis menerbitkan invoice baru setiap tanggal jatuh tempo.</li></ol>',
                'content_en' => '<h2>When to Use Recurring Invoices</h2><p>Recurring invoices are ideal for monthly room rentals, maintenance dues, and ongoing service retainers.</p><h2>Setup Steps</h2><ol><li>Navigate to <em>Sales &rarr; Recurring Invoices</em> and click <strong>Create Schedule</strong>.</li><li>Select the customer, line items, billing cadence (Monthly/Weekly/Yearly), and Division Tag.</li><li>Activate the schedule so fresh invoices generate automatically on each billing date.</li></ol>',
                'is_popular' => false,
                'sort_order' => 2,
            ],
            [
                'help_category_id' => $categoryIds['kasir-pos-dan-stok'],
                'slug' => 'panduan-kasir-pos-buka-tutup-shift-dan-cetak-struk',
                'title_id' => 'Panduan Kasir POS (/pos): Buka Shift, Transaksi Cepat & Cetak Struk Termal',
                'title_en' => 'POS Cashier Guide (/pos): Open Shift, Fast Checkout & Thermal Receipts',
                'summary_id' => 'Operasikan kasir layar penuh /pos, cetak struk 58mm/80mm, dan tutup shift dengan audit kas.',
                'summary_en' => 'Operate the full-screen /pos cashier, print 58mm/80mm receipts, and close shifts with cash reconciliation.',
                'content_id' => '<h2>Memulai Shift Kasir</h2><ol><li>Akses menu <strong>Buka Kasir POS</strong> (<code>/pos/{slug}</code>) dari panel perusahaan Anda.</li><li>Klik <em>Buka Shift Baru</em> dan masukkan saldo kas awal di laci.</li><li>Tambahkan produk ke keranjang, pilih metode pembayaran (Tunai atau Midtrans), lalu selesaikan transaksi.</li><li>Klik <strong>Cetak Struk</strong> untuk mencetak nota termal 58mm/80mm.</li></ol><h2>Menutup Shift</h2><p>Di akhir jam operasional, klik <em>Tutup Shift</em> dan masukkan jumlah uang tunai aktual di laci agar sistem menghitung selisih kas secara transparan.</p>',
                'content_en' => '<h2>Starting a Cashier Shift</h2><ol><li>Open <strong>POS Cashier</strong> (<code>/pos/{slug}</code>) from your company panel.</li><li>Click <em>Open New Shift</em> and enter the opening cash drawer float.</li><li>Add products to the cart, select Cash or Midtrans checkout, and complete the sale.</li><li>Click <strong>Print Receipt</strong> for 58mm/80mm thermal output.</li></ol><h2>Closing the Shift</h2><p>At end of day, click <em>Close Shift</em> and enter the counted cash drawer total so any variance is logged transparently.</p>',
                'is_popular' => true,
                'sort_order' => 1,
            ],
            [
                'help_category_id' => $categoryIds['akuntansi-dan-laporan'],
                'slug' => 'membaca-laporan-laba-rugi-per-divisi-dan-ekspor-excel-pdf',
                'title_id' => 'Cara Memfilter Laporan Laba Rugi per Tag/Divisi & Ekspor ke PDF / Excel (.xlsx)',
                'title_en' => 'Filtering Profit & Loss by Division Tag & Exporting to PDF / Excel (.xlsx)',
                'summary_id' => 'Analisis profitabilitas setiap unit usaha dan unduh laporan keuangan siap cetak atau olah di Excel.',
                'summary_en' => 'Analyze unit-level profitability and download audit-ready PDF or Excel (.xlsx) financial reports.',
                'content_id' => '<h2>Filter Laba Rugi per Tag/Divisi</h2><ol><li>Buka menu <em>Akuntansi &amp; Laporan &rarr; Laporan Keuangan</em>.</li><li>Pilih tab <strong>Laba Rugi</strong>, tentukan rentang tanggal, lalu pilih <strong>Tag / Divisi</strong> yang ingin dianalisis.</li><li>Saldo Pendapatan, HPP, dan Beban Operasional akan otomatis tersaring hanya untuk divisi tersebut.</li></ol><h2>Ekspor PDF &amp; Excel (.xlsx)</h2><p>Gunakan tombol <strong>Ekspor PDF</strong> atau <strong>Ekspor Excel (.xlsx)</strong> di pojok kanan atas untuk mengunduh laporan Laba Rugi, Neraca, Neraca Saldo, maupun AR/AP Aging sesuai filter aktif.</p>',
                'content_en' => '<h2>Filtering Profit &amp; Loss by Division Tag</h2><ol><li>Open <em>Accounting &amp; Reports &rarr; Financial Reports</em>.</li><li>Select the <strong>Profit &amp; Loss</strong> tab, choose your date range, and pick a specific <strong>Division Tag</strong>.</li><li>Revenue, COGS, and Operating Expenses filter instantly to that single business unit.</li></ol><h2>Exporting PDF &amp; Excel (.xlsx)</h2><p>Click <strong>Export PDF</strong> or <strong>Export Excel (.xlsx)</strong> in the top-right action bar to download Profit &amp; Loss, Balance Sheet, Trial Balance, or AR/AP Aging matching your active filters.</p>',
                'is_popular' => true,
                'sort_order' => 1,
            ],
        ];

        foreach ($articles as $article) {
            HelpArticle::query()->firstOrCreate(
                ['slug' => $article['slug']],
                array_merge($article, [
                    'cover_image_path' => null,
                    'is_published' => true,
                ]),
            );
        }
    }
}

