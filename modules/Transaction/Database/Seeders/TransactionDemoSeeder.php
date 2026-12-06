<?php

declare(strict_types=1);

namespace Modules\Transaction\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PosShiftStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\PosShiftService;

/**
 * Idempotently seeds realistic Kledo-style POS shifts, unpaid invoices (for /pay testing), and settled orders for the 3 demo tenants.
 */
class TransactionDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $shiftService = app(PosShiftService::class);
        $orderService = app(OrderCreationService::class);
        $paymentService = app(OrderPaymentService::class);

        $this->seedRusunawaSejahtera($shiftService, $orderService, $paymentService);
        $this->seedTokoMaju($shiftService, $orderService, $paymentService);
        $this->seedCvMandiriJasa($orderService, $paymentService);
    }

    /**
     * Seed open POS shift, 2 unpaid invoices (room rent & decimal laundry for /pay), and 1 settled warung POS order for Rusunawa Sejahtera.
     */
    private function seedRusunawaSejahtera(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'rusunawa-sejahtera')->first();

        if (! $company instanceof Company) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'rusunawa@test.com')->first();

        if (! $branch instanceof Branch || ! $owner instanceof User) {
            return;
        }

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);

        /** 1. Unpaid monthly room rent + utility invoice ready for /pay/rusunawa-sejahtera/INV-RSN-001 testing. */
        $kamarTipeA = $this->findVariant($company, 'KMR-TIPE-A');
        $iuranAir = $this->findVariant($company, 'IURAN-AIR-BLN');
        $penghuni101 = $this->findContact($company, 'PENGHUNI-101');

        if (! $this->orderExists($company, 'INV-RSN-001') && $kamarTipeA instanceof ProductVariant && $iuranAir instanceof ProductVariant) {
            $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $kamarTipeA->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Sewa Kamar 101 bulan berjalan',
                    ],
                    [
                        'product_variant_id' => (int) $iuranAir->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Iuran kebersihan & air bulanan',
                    ],
                ],
                contact: $penghuni101,
                createdBy: $owner,
                notes: 'Tagihan bulanan sewa kamar & iuran penghuni Kamar 101',
                dueDate: now()->addDays(7),
                orderNumber: 'INV-RSN-001',
                initialStatus: OrderStatus::Pending,
            );
        }

        /** 2. Unpaid decimal-quantity laundry invoice ready for /pay/rusunawa-sejahtera/INV-RSN-002 testing. */
        $laundryKiloan = $this->findVariant($company, 'LND-KILOAN');
        $laundryBedcover = $this->findVariant($company, 'LND-BEDCOVER');
        $penghuni102 = $this->findContact($company, 'PENGHUNI-102');

        if (! $this->orderExists($company, 'INV-RSN-002') && $laundryKiloan instanceof ProductVariant && $laundryBedcover instanceof ProductVariant) {
            $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $laundryKiloan->getKey(),
                        'qty' => '3.50',
                        'notes' => 'Cuci setrika 3.5 kg',
                    ],
                    [
                        'product_variant_id' => (int) $laundryBedcover->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Bedcover ukuran king',
                    ],
                ],
                contact: $penghuni102,
                createdBy: $owner,
                notes: 'Tagihan jasa laundry penghuni Kamar 102',
                dueDate: now()->addDays(3),
                orderNumber: 'INV-RSN-002',
                initialStatus: OrderStatus::Pending,
            );
        }

        /** 3. Settled warung POS sale triggering stock deduction and automatic revenue + COGS accounting journals. */
        $airGalon = $this->findVariant($company, 'WRG-GALON-19L');
        $miInstan = $this->findVariant($company, 'WRG-MIE-GRG');
        $sabunMandi = $this->findVariant($company, 'WRG-SABUN-80G');
        $penghuni205 = $this->findContact($company, 'PENGHUNI-205');
        $cashAccount = $this->findAccount($company, '1101');

        if (
            ! $this->orderExists($company, 'POS-RSN-001')
            && $airGalon instanceof ProductVariant
            && $miInstan instanceof ProductVariant
            && $sabunMandi instanceof ProductVariant
        ) {
            $posOrder = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Pos,
                items: [
                    [
                        'product_variant_id' => (int) $airGalon->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Air galon isi ulang',
                    ],
                    [
                        'product_variant_id' => (int) $miInstan->getKey(),
                        'qty' => '5.00',
                        'notes' => 'Mi instan goreng',
                    ],
                    [
                        'product_variant_id' => (int) $sabunMandi->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Sabun mandi batang',
                    ],
                ],
                contact: $penghuni205,
                posShift: $shift,
                createdBy: $owner,
                notes: 'Penjualan tunai warung Rusunawa Sejahtera',
                orderNumber: 'POS-RSN-001',
                initialStatus: OrderStatus::Completed,
            );

            $paymentService->recordManualPayment(
                order: $posOrder,
                method: PaymentMethod::Cash,
                amount: (string) $posOrder->grand_total,
                account: $cashAccount,
                recordedBy: $owner,
                notes: 'Dibayar tunai di kasir warung',
            );
        }
    }

    /**
     * Seed 1 cashier shift, 1 settled retail POS order, and 1 unpaid invoice for Toko Maju.
     */
    private function seedTokoMaju(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'toko-maju')->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('pos')) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'owner@test.com')->first();
        $beras = $this->findVariant($company, 'BERAS-PW-5KG');
        $kopi = $this->findVariant($company, 'KOPI-ARB-250');
        $minyak = $this->findVariant($company, 'MINYAK-GRG-2L');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $beras instanceof ProductVariant) {
            return;
        }

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);
        $customer = $this->findContact($company, 'CUST-001');
        $cashAccount = $this->findAccount($company, '1101');

        if (! $this->orderExists($company, 'TRX-SEED-001')) {
            $order = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Pos,
                items: [
                    [
                        'product_variant_id' => (int) $beras->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Transaksi POS sembako Toko Maju',
                    ],
                ],
                contact: $customer,
                posShift: $shift,
                createdBy: $owner,
                notes: 'Seeded POS sembako transaction for Toko Maju',
                orderNumber: 'TRX-SEED-001',
                initialStatus: OrderStatus::Completed,
            );

            $paymentService->recordManualPayment(
                order: $order,
                method: PaymentMethod::Cash,
                amount: (string) $order->grand_total,
                account: $cashAccount,
                recordedBy: $owner,
                notes: 'Settled in cash during demo seeding',
            );
        }

        if (! $this->orderExists($company, 'INV-TOKO-001') && $kopi instanceof ProductVariant && $minyak instanceof ProductVariant) {
            $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $kopi->getKey(),
                        'qty' => '3.00',
                    ],
                    [
                        'product_variant_id' => (int) $minyak->getKey(),
                        'qty' => '2.00',
                    ],
                ],
                contact: $customer,
                createdBy: $owner,
                notes: 'Tagihan pembelian grosir Toko Maju',
                dueDate: now()->addDays(7),
                orderNumber: 'INV-TOKO-001',
                initialStatus: OrderStatus::Pending,
            );
        }
    }

    /**
     * Seed 1 settled B2B invoice and 1 unpaid invoice (pure invoice tenant without POS) for CV Mandiri Jasa.
     */
    private function seedCvMandiriJasa(
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'cv-mandiri-jasa')->first();

        if (! $company instanceof Company) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'jasa@test.com')->first();
        $jasaIt = $this->findVariant($company, 'JASA-IT-MTN');
        $jasaNet = $this->findVariant($company, 'JASA-NET-INS');
        $router = $this->findVariant($company, 'BRG-RTR-PRO');

        if (! $branch instanceof Branch || ! $owner instanceof User) {
            return;
        }

        $cust1 = $this->findContact($company, 'CUST-001');
        $cust2 = $this->findContact($company, 'CUST-002');
        $bankAccount = $this->findAccount($company, '1102');

        if (! $this->orderExists($company, 'INV-JASA-001') && $jasaIt instanceof ProductVariant && $router instanceof ProductVariant) {
            $paidInvoice = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $jasaIt->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Pemeliharaan server & jaringan bulanan',
                    ],
                    [
                        'product_variant_id' => (int) $router->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Pengadaan router kantor cabang',
                    ],
                ],
                contact: $cust1,
                createdBy: $owner,
                notes: 'Tagihan layanan IT & pengadaan perangkat PT Mitra Solusi Nusantara',
                dueDate: now()->addDays(14),
                orderNumber: 'INV-JASA-001',
                initialStatus: OrderStatus::Completed,
            );

            $paymentService->recordManualPayment(
                order: $paidInvoice,
                method: PaymentMethod::Transfer,
                amount: (string) $paidInvoice->grand_total,
                account: $bankAccount,
                recordedBy: $owner,
                notes: 'Pelunasan transfer bank BRI',
            );
        }

        if (! $this->orderExists($company, 'INV-JASA-002') && $jasaNet instanceof ProductVariant) {
            $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $jasaNet->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Instalasi LAN & akses poin klinik',
                    ],
                ],
                contact: $cust2,
                createdBy: $owner,
                notes: 'Tagihan proyek instalasi jaringan Klinik Sehat Sentosa',
                dueDate: now()->addDays(10),
                orderNumber: 'INV-JASA-002',
                initialStatus: OrderStatus::Pending,
            );
        }
    }

    /**
     * Return an existing open POS shift or open a new seeded cashier shift for the company.
     */
    private function ensureOpenShift(
        Company $company,
        Branch $branch,
        User $user,
        PosShiftService $shiftService,
    ): PosShift {
        $existingShift = PosShift::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('user_id', $user->getKey())
            ->where('status', PosShiftStatus::Open->value)
            ->first();

        if ($existingShift instanceof PosShift) {
            return $existingShift;
        }

        return $shiftService->openShift(
            company: $company,
            branch: $branch,
            user: $user,
            openingCash: '500000.0000',
        );
    }

    /**
     * Resolve the main branch belonging to the given company.
     */
    private function resolveMainBranch(Company $company): ?Branch
    {
        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();
    }

    /**
     * Find a product variant by SKU scoped to the given company.
     */
    private function findVariant(Company $company, string $sku): ?ProductVariant
    {
        return ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('sku', $sku)
            ->first();
    }

    /**
     * Find a CRM contact by code scoped to the given company.
     */
    private function findContact(Company $company, string $code): ?Contact
    {
        return Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('code', $code)
            ->first();
    }

    /**
     * Find a Chart of Accounts entry by code scoped to the given company.
     */
    private function findAccount(Company $company, string $code): ?Account
    {
        return Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('code', $code)
            ->first();
    }

    /**
     * Check whether a deterministic seeded order number already exists for the given company.
     */
    private function orderExists(Company $company, string $orderNumber): bool
    {
        return Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('order_number', $orderNumber)
            ->exists();
    }
}
