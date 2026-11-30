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
use Modules\Hris\Models\Employee;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PosShiftStatus;
use Modules\Transaction\Enums\PosTableStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\OrderStageService;
use Modules\Transaction\Services\PosShiftService;

/**
 * Idempotently seeds industry-tailored POS shifts, QR tables, invoices, stages, and settled orders across demo tenants.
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
        $stageService = app(OrderStageService::class);

        $this->seedTokoMaju($shiftService, $orderService, $paymentService);
        $this->seedKopiNusantara($shiftService, $orderService, $paymentService);
        $this->seedPrimaService($orderService, $paymentService, $stageService);
        $this->seedKostHarmoni($orderService, $paymentService);
        $this->seedGayaStudio($shiftService, $orderService, $paymentService);
        $this->seedNusantaraGroup($shiftService, $orderService, $paymentService);
    }

    /**
     * Seed 1 cashier shift and 1 settled grocery POS order (stock deduction + accounting journal) for Toko Maju.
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
        $variant = $this->findVariant($company, 'BERAS-PW-5KG');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $variant instanceof ProductVariant) {
            return;
        }

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);

        if ($this->orderExists($company, 'TRX-SEED-001')) {
            return;
        }

        $customer = $this->findContact($company, 'CUST-001');
        $cashAccount = $this->findAccount($company, '1101');

        $order = $orderService->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [
                [
                    'product_variant_id' => (int) $variant->getKey(),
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

    /**
     * Seed 3 QR tables (table 1 with deterministic token), 1 shift, and 1 settled POS order for Kopi Nusantara.
     */
    private function seedKopiNusantara(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'kopi-nusantara')->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('pos')) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'cafe@test.com')->first();
        $variant = $this->findVariant($company, 'MENU-KOPI-SUSU');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $variant instanceof ProductVariant) {
            return;
        }

        if ($company->hasActiveModule('qr_order')) {
            $tables = [
                ['table_number' => 'MEJA-01', 'qr_token' => 'qr_demo_kopi_meja_01', 'capacity' => 4],
                ['table_number' => 'MEJA-02', 'qr_token' => 'qr_demo_kopi_meja_02', 'capacity' => 4],
                ['table_number' => 'MEJA-03', 'qr_token' => 'qr_demo_kopi_meja_03', 'capacity' => 6],
            ];

            foreach ($tables as $tableData) {
                PosTable::query()
                    ->withoutGlobalScope('company')
                    ->updateOrCreate(
                        [
                            'company_id' => $company->getKey(),
                            'branch_id' => $branch->getKey(),
                            'table_number' => $tableData['table_number'],
                        ],
                        [
                            'qr_token' => $tableData['qr_token'],
                            'capacity' => $tableData['capacity'],
                            'status' => PosTableStatus::Available,
                        ],
                    );
            }
        }

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);

        if ($this->orderExists($company, 'TRX-KOPI-POS-001')) {
            return;
        }

        $customer = $this->findContact($company, 'CUST-KFE-01');
        $cashAccount = $this->findAccount($company, '1101');

        $order = $orderService->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [
                [
                    'product_variant_id' => (int) $variant->getKey(),
                    'qty' => '2.00',
                    'notes' => 'Takeaway counter order',
                ],
            ],
            contact: $customer,
            posShift: $shift,
            createdBy: $owner,
            notes: 'Seeded POS cafe order for Kopi Nusantara',
            orderNumber: 'TRX-KOPI-POS-001',
            initialStatus: OrderStatus::Completed,
        );

        $paymentService->recordManualPayment(
            order: $order,
            method: PaymentMethod::Cash,
            amount: (string) $order->grand_total,
            account: $cashAccount,
            recordedBy: $owner,
            notes: 'Settled at Kopi Nusantara cashier',
        );
    }

    /**
     * Seed 1 partial-paid project invoice with due date and order stages for Prima Service.
     */
    private function seedPrimaService(
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
        OrderStageService $stageService,
    ): void {
        $company = Company::query()->where('slug', 'prima-service')->first();

        if (! $company instanceof Company) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'jasa@test.com')->first();
        $variant = $this->findVariant($company, 'SVC-PROYEK-AC');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $variant instanceof ProductVariant) {
            return;
        }

        if (! $this->orderExists($company, 'TRX-JASA-INV-001')) {
            $customer = $this->findContact($company, 'KLIEN-SVC-01');
            $bankAccount = $this->findAccount($company, '1102');

            $technicianId = Employee::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('employee_code', 'EMP-001')
                ->value('id');

            $order = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $variant->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Proyek instalasi AC 5 unit lantai 2',
                    ],
                ],
                contact: $customer,
                createdBy: $owner,
                salespersonEmployeeId: $technicianId !== null ? (int) $technicianId : null,
                notes: 'Invoice proyek jasa dengan termin DP dan pelunasan',
                dueDate: now()->addDays(7),
                orderNumber: 'TRX-JASA-INV-001',
                initialStatus: OrderStatus::Cooking,
            );

            /** Record DP 500,000 so invoice remains in partial status for installment & reminder testing. */
            $paymentService->recordManualPayment(
                order: $order,
                method: PaymentMethod::Transfer,
                amount: '500000.0000',
                account: $bankAccount,
                recordedBy: $owner,
                notes: 'Pembayaran DP termin 1 proyek instalasi AC',
            );

            /** Seed two service workflow stages (one completed, one currently active). */
            $hasStages = OrderStage::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('order_id', $order->getKey())
                ->exists();

            if (! $hasStages) {
                $surveyStage = $stageService->startStage(
                    order: $order,
                    stageName: 'Survei & Diagnosa Lokasi',
                    handledByEmployeeId: $technicianId !== null ? (int) $technicianId : null,
                    notes: 'Survei jalur pipa dan kelistrikan selesai',
                    actor: $owner,
                );
                $stageService->completeStage($surveyStage, 'Hasil survei disetujui klien', $owner);

                $stageService->startStage(
                    order: $order,
                    stageName: 'Pengerjaan Instalasi Unit',
                    handledByEmployeeId: $technicianId !== null ? (int) $technicianId : null,
                    notes: 'Pemasangan indoor & outdoor unit berlangsung',
                    actor: $owner,
                );
            }
        }

        /** Seed 1 unpaid invoice with a waiting_verification manual transfer proof for verification testing. */
        if (! $this->orderExists($company, 'TRX-JASA-INV-002')) {
            $customer = $this->findContact($company, 'KLIEN-SVC-01');
            $manualBank = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('type', ManualPaymentMethodType::BankTransfer->value)
                ->where('is_active', true)
                ->first();

            $pendingOrder = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $variant->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Maintenance rutin AC ruang rapat',
                    ],
                ],
                contact: $customer,
                createdBy: $owner,
                notes: 'Invoice menunggu verifikasi bukti transfer manual pelanggan',
                dueDate: now()->addDays(3),
                orderNumber: 'TRX-JASA-INV-002',
                initialStatus: OrderStatus::Pending,
            );

            if ($manualBank instanceof CompanyBankAccount) {
                $paymentService->submitManualPaymentProof(
                    order: $pendingOrder,
                    manualPaymentMethodId: (int) $manualBank->getKey(),
                    amount: (string) $pendingOrder->grand_total,
                    proofImagePath: 'payment-proofs/demo-transfer-prima-002.jpg',
                    senderName: 'PT Pelanggan Jaya',
                    senderNote: 'Transfer pelunasan via BCA mobile',
                );
            }
        }
    }

    /**
     * Seed 1 settled monthly room rental invoice for Kost Harmoni.
     */
    private function seedKostHarmoni(
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'kost-harmoni')->first();

        if (! $company instanceof Company) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'kost@test.com')->first();
        $variant = $this->findVariant($company, 'KST-KAMAR-AC');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $variant instanceof ProductVariant) {
            return;
        }

        if ($this->orderExists($company, 'TRX-KOST-INV-001')) {
            return;
        }

        $tenant = $this->findContact($company, 'KST-001');
        $bankAccount = $this->findAccount($company, '1102');

        $order = $orderService->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [
                [
                    'product_variant_id' => (int) $variant->getKey(),
                    'qty' => '1.00',
                    'notes' => 'Tagihan sewa kamar A-101 bulan berjalan',
                ],
            ],
            contact: $tenant,
            createdBy: $owner,
            notes: 'Invoice sewa kamar bulanan Kost Harmoni',
            dueDate: now()->addDays(5),
            orderNumber: 'TRX-KOST-INV-001',
            initialStatus: OrderStatus::Completed,
        );

        $paymentService->recordManualPayment(
            order: $order,
            method: PaymentMethod::Transfer,
            amount: (string) $order->grand_total,
            account: $bankAccount,
            recordedBy: $owner,
            notes: 'Pelunasan sewa kamar bulanan via transfer bank',
        );
    }

    /**
     * Seed 1 settled grooming POS order linked to the master stylist employee for Gaya Studio.
     */
    private function seedGayaStudio(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'gaya-studio')->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('pos')) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'salon@test.com')->first();
        $variant = $this->findVariant($company, 'SLN-HAIRCUT-01');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $variant instanceof ProductVariant) {
            return;
        }

        $kapsterId = Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('employee_code', 'EMP-001')
            ->value('id');

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);

        $existingOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('order_number', 'TRX-SALON-POS-001')
            ->first();

        if ($existingOrder instanceof Order) {
            if ($existingOrder->salesperson_employee_id === null && $kapsterId !== null) {
                $existingOrder->update(['salesperson_employee_id' => (int) $kapsterId]);
            }

            return;
        }

        $customer = $this->findContact($company, 'MEM-SALON-01');
        $cashAccount = $this->findAccount($company, '1101');

        $order = $orderService->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [
                [
                    'product_variant_id' => (int) $variant->getKey(),
                    'qty' => '2.00',
                    'notes' => 'Grooming & haircut ditangani oleh kapster senior',
                ],
            ],
            contact: $customer,
            posShift: $shift,
            createdBy: $owner,
            salespersonEmployeeId: $kapsterId !== null ? (int) $kapsterId : null,
            notes: 'Transaksi POS layanan grooming Gaya Studio',
            orderNumber: 'TRX-SALON-POS-001',
            initialStatus: OrderStatus::Completed,
        );

        $paymentService->recordManualPayment(
            order: $order,
            method: PaymentMethod::Cash,
            amount: (string) $order->grand_total,
            account: $cashAccount,
            recordedBy: $owner,
            notes: 'Settled at Gaya Studio cashier',
        );
    }

    /**
     * Seed 1 QR table, 1 cashier shift, and 1 settled POS order for Nusantara Group.
     */
    private function seedNusantaraGroup(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
    ): void {
        $company = Company::query()->where('slug', 'nusantara-group')->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('pos')) {
            return;
        }

        $branch = $this->resolveMainBranch($company);
        $owner = User::query()->where('email', 'enterprise@test.com')->first();
        $goodsVariant = $this->findVariant($company, 'ENT-GOODS-TMB');
        $menuVariant = $this->findVariant($company, 'ENT-MENU-LATTE');

        if (! $branch instanceof Branch || ! $owner instanceof User || ! $goodsVariant instanceof ProductVariant || ! $menuVariant instanceof ProductVariant) {
            return;
        }

        if ($company->hasActiveModule('qr_order')) {
            PosTable::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $company->getKey(),
                        'branch_id' => $branch->getKey(),
                        'table_number' => 'MEJA-01',
                    ],
                    [
                        'qr_token' => 'qr_demo_nusantara_meja_01',
                        'capacity' => 4,
                        'status' => PosTableStatus::Available,
                    ],
                );
        }

        $shift = $this->ensureOpenShift($company, $branch, $owner, $shiftService);

        if ($this->orderExists($company, 'TRX-NUSANTARA-POS-001')) {
            return;
        }

        $customer = $this->findContact($company, 'ENT-CUST-01');
        $cashAccount = $this->findAccount($company, '1101');
        $employeeId = Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('employee_code', 'EMP-001')
            ->value('id');

        $order = $orderService->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [
                [
                    'product_variant_id' => (int) $goodsVariant->getKey(),
                    'qty' => '1.00',
                    'notes' => 'Merchandise retail POS',
                ],
                [
                    'product_variant_id' => (int) $menuVariant->getKey(),
                    'qty' => '2.00',
                    'notes' => 'Beverage counter order',
                ],
            ],
            contact: $customer,
            posShift: $shift,
            createdBy: $owner,
            salespersonEmployeeId: $employeeId !== null ? (int) $employeeId : null,
            notes: 'Seeded omnichannel POS transaction for Nusantara Group',
            orderNumber: 'TRX-NUSANTARA-POS-001',
            initialStatus: OrderStatus::Completed,
        );

        $paymentService->recordManualPayment(
            order: $order,
            method: PaymentMethod::Cash,
            amount: (string) $order->grand_total,
            account: $cashAccount,
            recordedBy: $owner,
            notes: 'Settled at Nusantara Group flagship hub',
        );
    }

    /**
     * Reuse an existing open POS shift or open one idempotently for the branch cashier.
     */
    private function ensureOpenShift(Company $company, Branch $branch, User $owner, PosShiftService $shiftService): PosShift
    {
        $shift = PosShift::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('user_id', $owner->getKey())
            ->where('status', PosShiftStatus::Open->value)
            ->first();

        if ($shift instanceof PosShift) {
            return $shift;
        }

        return $shiftService->openShift(
            company: $company,
            branch: $branch,
            user: $owner,
            openingCash: '200000.0000',
        );
    }

    /**
     * Resolve the main branch of the given company.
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
     * Determine whether a seeded order number already exists for the given company.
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
