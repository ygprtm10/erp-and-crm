<?php

declare(strict_types=1);

namespace Modules\Transaction\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\CashBankService;
use Modules\Core\Enums\StockAdjustmentReason;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockAdjustment;
use Modules\Core\Models\Tag;
use Modules\Core\Services\StockAdjustmentService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PosShiftStatus;
use Modules\Transaction\Enums\PurchaseOrderStatus;
use Modules\Transaction\Enums\RecurringFrequency;
use Modules\Transaction\Enums\SalesQuoteStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\RecurringInvoice;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\PosShiftService;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Services\PurchaseOrderService;
use Modules\Transaction\Services\RecurringInvoiceService;
use Modules\Transaction\Services\SalesQuoteService;

/**
 * Idempotently seeds realistic Kledo-style POS shifts, tagged invoices, sales quotations, and recurring schedules for the 3 demo tenants.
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
        $quoteService = app(SalesQuoteService::class);
        $recurringService = app(RecurringInvoiceService::class);
        $poService = app(PurchaseOrderService::class);
        $billService = app(PurchaseBillService::class);
        $cashBankService = app(CashBankService::class);

        $this->seedRusunawaSejahtera(
            $shiftService,
            $orderService,
            $paymentService,
            $quoteService,
            $recurringService,
            $poService,
            $billService,
            $cashBankService,
        );
        $this->seedTokoMaju($shiftService, $orderService, $paymentService, $billService);
        $this->seedCvMandiriJasa($orderService, $paymentService, $quoteService, $billService);
    }

    /**
     * Seed open POS shift, tagged invoices/sales across Warung/Sewa Kamar/Laundry, 2 recurring schedules, and 1 open quotation for Rusunawa Sejahtera.
     */
    private function seedRusunawaSejahtera(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
        SalesQuoteService $quoteService,
        RecurringInvoiceService $recurringService,
        PurchaseOrderService $poService,
        PurchaseBillService $billService,
        CashBankService $cashBankService,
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

        $warungTagIds = $this->findTagIds($company, ['warung']);
        $sewaKamarTagIds = $this->findTagIds($company, ['sewa-kamar']);
        $laundryTagIds = $this->findTagIds($company, ['laundry']);

        $kamarTipeA = $this->findVariant($company, 'KMR-TIPE-A');
        $kamarTipeB = $this->findVariant($company, 'KMR-TIPE-B');
        $iuranAir = $this->findVariant($company, 'IURAN-AIR-BLN');
        $laundryKiloan = $this->findVariant($company, 'LND-KILOAN');
        $laundryBedcover = $this->findVariant($company, 'LND-BEDCOVER');
        $airGalon = $this->findVariant($company, 'WRG-GALON-19L');
        $miInstan = $this->findVariant($company, 'WRG-MIE-GRG');
        $sabunMandi = $this->findVariant($company, 'WRG-SABUN-80G');

        $penghuni101 = $this->findContact($company, 'PENGHUNI-101');
        $penghuni102 = $this->findContact($company, 'PENGHUNI-102');
        $penghuni205 = $this->findContact($company, 'PENGHUNI-205');
        $cashAccount = $this->findAccount($company, '1101');
        $bankAccount = $this->findAccount($company, '1102');

        /** 1. Unpaid monthly room rent + utility invoice ready for /pay/rusunawa-sejahtera/INV-RSN-001 testing. */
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
                tagIds: $sewaKamarTagIds,
            );
        }

        /** 2. Unpaid decimal-quantity laundry invoice ready for /pay/rusunawa-sejahtera/INV-RSN-002 testing. */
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
                tagIds: $laundryTagIds,
            );
        }

        /** 3. Settled warung POS sale tagged Warung for immediate Warung P&L reporting. */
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
                tagIds: $warungTagIds,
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

        /** 4. Settled Sewa Kamar invoice tagged Sewa Kamar so Sewa Kamar P&L shows realistic revenue vs electricity expense. */
        if (! $this->orderExists($company, 'INV-RSN-003') && $kamarTipeB instanceof ProductVariant && $iuranAir instanceof ProductVariant) {
            $paidRoomOrder = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $kamarTipeB->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Sewa Kamar Tipe B (2 unit)',
                    ],
                    [
                        'product_variant_id' => (int) $iuranAir->getKey(),
                        'qty' => '2.00',
                        'notes' => 'Iuran kebersihan & air bulanan',
                    ],
                ],
                contact: $penghuni205,
                createdBy: $owner,
                notes: 'Pelunasan sewa kamar bulanan penghuni Tower A',
                dueDate: now()->addDays(5),
                orderNumber: 'INV-RSN-003',
                initialStatus: OrderStatus::Completed,
                tagIds: $sewaKamarTagIds,
            );

            $paymentService->recordManualPayment(
                order: $paidRoomOrder,
                method: PaymentMethod::Transfer,
                amount: (string) $paidRoomOrder->grand_total,
                account: $bankAccount,
                recordedBy: $owner,
                notes: 'Pelunasan transfer BCA sewa kamar',
            );
        }

        /** 5. Settled Laundry invoice tagged Laundry so Laundry P&L shows distinct revenue vs detergent expense. */
        if (! $this->orderExists($company, 'INV-RSN-004') && $laundryKiloan instanceof ProductVariant && $laundryBedcover instanceof ProductVariant) {
            $paidLaundryOrder = $orderService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $laundryKiloan->getKey(),
                        'qty' => '15.00',
                        'notes' => 'Cuci setrika kolektif warga',
                    ],
                    [
                        'product_variant_id' => (int) $laundryBedcover->getKey(),
                        'qty' => '8.00',
                        'notes' => 'Cuci bedcover bulanan',
                    ],
                ],
                contact: $penghuni102,
                createdBy: $owner,
                notes: 'Pendapatan laundry rutin penghuni',
                dueDate: now()->addDays(2),
                orderNumber: 'INV-RSN-004',
                initialStatus: OrderStatus::Completed,
                tagIds: $laundryTagIds,
            );

            $paymentService->recordManualPayment(
                order: $paidLaundryOrder,
                method: PaymentMethod::Cash,
                amount: (string) $paidLaundryOrder->grand_total,
                account: $cashAccount,
                recordedBy: $owner,
                notes: 'Dibayar tunai layanan laundry',
            );
        }

        /** 6. Seed 2 active monthly RecurringInvoice schedules (1 due today for immediate Dry Run visibility). */
        if ($kamarTipeA instanceof ProductVariant && $iuranAir instanceof ProductVariant) {
            $schedule1Exists = RecurringInvoice::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('name', 'Sewa Kamar A-01 Bulanan')
                ->exists();

            if (! $schedule1Exists) {
                $recurringService->createSchedule(
                    company: $company,
                    branch: $branch,
                    name: 'Sewa Kamar A-01 Bulanan',
                    frequency: RecurringFrequency::Monthly,
                    nextRunDate: now(),
                    items: [
                        ['product_variant_id' => (int) $kamarTipeA->getKey(), 'quantity' => '1.00'],
                        ['product_variant_id' => (int) $iuranAir->getKey(), 'quantity' => '1.00'],
                    ],
                    contact: $penghuni101,
                    intervalCount: 1,
                    dayOfMonth: (int) now()->day,
                    dueDays: 7,
                    autoSendWhatsapp: true,
                    notes: 'Tagihan rutin bulanan Kamar 101',
                    createdBy: $owner,
                    tagIds: $sewaKamarTagIds,
                );
            }
        }

        if ($kamarTipeB instanceof ProductVariant && $iuranAir instanceof ProductVariant) {
            $schedule2Exists = RecurringInvoice::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('name', 'Sewa Kamar B-02 Bulanan')
                ->exists();

            if (! $schedule2Exists) {
                $nextUpcoming = now()->addDays(5);

                $recurringService->createSchedule(
                    company: $company,
                    branch: $branch,
                    name: 'Sewa Kamar B-02 Bulanan',
                    frequency: RecurringFrequency::Monthly,
                    nextRunDate: $nextUpcoming,
                    items: [
                        ['product_variant_id' => (int) $kamarTipeB->getKey(), 'quantity' => '1.00'],
                        ['product_variant_id' => (int) $iuranAir->getKey(), 'quantity' => '1.00'],
                    ],
                    contact: $penghuni205,
                    intervalCount: 1,
                    dayOfMonth: (int) $nextUpcoming->day,
                    dueDays: 7,
                    autoSendWhatsapp: true,
                    notes: 'Tagihan rutin bulanan Kamar 205',
                    createdBy: $owner,
                    tagIds: $sewaKamarTagIds,
                );
            }
        }

        /** 7. Seed 1 Sent SalesQuote ready for 1-click conversion into a sales invoice. */
        if ($laundryKiloan instanceof ProductVariant && $laundryBedcover instanceof ProductVariant) {
            $quoteExists = SalesQuote::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('quote_number', 'QUO-RSN-001')
                ->exists();

            if (! $quoteExists) {
                $quoteService->createQuote(
                    company: $company,
                    branch: $branch,
                    items: [
                        ['product_variant_id' => (int) $laundryKiloan->getKey(), 'quantity' => '20.00', 'unit_price' => '7500.0000'],
                        ['product_variant_id' => (int) $laundryBedcover->getKey(), 'quantity' => '2.00', 'unit_price' => '25000.0000'],
                    ],
                    contact: $penghuni102,
                    quoteDate: now(),
                    validUntil: now()->addDays(14),
                    discountAmount: '10000.0000',
                    taxAmount: '0.0000',
                    notes: 'Penawaran paket laundry langganan bulanan penghuni Tower A',
                    terms: 'Berlaku 14 hari sejak tanggal penawaran diterbitkan.',
                    createdBy: $owner,
                    tagIds: $laundryTagIds,
                    quoteNumber: 'QUO-RSN-001',
                    status: SalesQuoteStatus::Sent,
                );
            }
        }

        $supplierGrosir = $this->findContact($company, 'SUPP-002') ?? $this->findContact($company, 'VEND-001');
        $supplierDeterjen = $this->findContact($company, 'VEND-001');

        /** 8. Seed 1 open PurchaseOrder (Sent) ready for 1-click conversion into a Purchase Bill. */
        if (
            $supplierGrosir instanceof Contact
            && $airGalon instanceof ProductVariant
            && $miInstan instanceof ProductVariant
            && ! $this->purchaseOrderExists($company, 'PO-RSN-001')
        ) {
            $poService->createOrder(
                company: $company,
                branch: $branch,
                supplier: $supplierGrosir,
                items: [
                    ['product_variant_id' => (int) $airGalon->getKey(), 'quantity' => '15.00', 'unit_cost' => '16000.0000'],
                    ['product_variant_id' => (int) $miInstan->getKey(), 'quantity' => '40.00', 'unit_cost' => '2800.0000'],
                ],
                poDate: now(),
                expectedDate: now()->addDays(3),
                notes: 'Pesanan restock rutin warung Rusunawa Sejahtera',
                createdBy: $owner,
                tagIds: $warungTagIds,
                poNumber: 'PO-RSN-001',
                status: PurchaseOrderStatus::Sent,
            );
        }

        /** 9. Seed 1 Paid PurchaseBill (Stock-In Warung + AP Journal + Bank Settlement). */
        if (
            $supplierGrosir instanceof Contact
            && $airGalon instanceof ProductVariant
            && $miInstan instanceof ProductVariant
            && ! $this->purchaseBillExists($company, 'BILL-RSN-001')
        ) {
            $paidBill = $billService->createBill($company, $owner, [
                'branch_id' => (int) $branch->getKey(),
                'contact_id' => (int) $supplierGrosir->getKey(),
                'bill_number' => 'BILL-RSN-001',
                'supplier_invoice_number' => 'INV-SUP-2026-01',
                'bill_date' => now()->subDays(3)->toDateString(),
                'due_date' => now()->addDays(11)->toDateString(),
                'notes' => 'Pembelian stok awal galon & mi instan warung',
                'tags' => $warungTagIds,
                'items' => [
                    ['product_variant_id' => (int) $airGalon->getKey(), 'quantity' => '10.00', 'unit_cost' => '16000.0000'],
                    ['product_variant_id' => (int) $miInstan->getKey(), 'quantity' => '20.00', 'unit_cost' => '2800.0000'],
                ],
            ]);

            if ($bankAccount instanceof Account) {
                $billService->recordPayment($paidBill, $owner, [
                    'payment_account_id' => (int) $bankAccount->getKey(),
                    'payment_date' => now()->subDays(2)->toDateString(),
                    'amount' => (string) $paidBill->grand_total,
                    'reference_number' => 'TRF-AP-RSN-001',
                    'notes' => 'Pelunasan pembelian stok warung via transfer Bank',
                ]);
            }
        }

        /** 10. Seed 1 Overdue Unpaid PurchaseBill (5 days overdue) for Kledo Dashboard & AP Aging 1-30 Hari visibility. */
        if (
            $supplierDeterjen instanceof Contact
            && $sabunMandi instanceof ProductVariant
            && ! $this->purchaseBillExists($company, 'BILL-RSN-002')
        ) {
            $billService->createBill($company, $owner, [
                'branch_id' => (int) $branch->getKey(),
                'contact_id' => (int) $supplierDeterjen->getKey(),
                'bill_number' => 'BILL-RSN-002',
                'supplier_invoice_number' => 'INV-DTJ-2026-09',
                'bill_date' => now()->subDays(15)->toDateString(),
                'due_date' => now()->subDays(5)->toDateString(),
                'notes' => 'Pembelian stok sabun & kebutuhan kebersihan (belum dibayar)',
                'tags' => $warungTagIds,
                'items' => [
                    ['product_variant_id' => (int) $sabunMandi->getKey(), 'quantity' => '30.00', 'unit_cost' => '3500.0000'],
                ],
            ]);
        }

        /** 11. Seed 1 idempotent Cash & Bank transfer (Kas -> Bank) so CashBankPage shows live inter-account mutation. */
        if ($cashAccount instanceof Account && $bankAccount instanceof Account) {
            $transferSeeded = Journal::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('description', 'like', '%Setoran kas warung ke rekening Bank%')
                ->exists();

            if (! $transferSeeded) {
                $cashBankService->transferFunds(
                    company: $company,
                    actor: $owner,
                    fromAccountId: (int) $cashAccount->getKey(),
                    toAccountId: (int) $bankAccount->getKey(),
                    amount: '250000.0000',
                    date: now(),
                    reference: 'TRF-KAS-001',
                    notes: 'Setoran kas warung ke rekening Bank',
                    tagIds: $warungTagIds,
                );
            }
        }

        /** 12. Seed 1 idempotent Stock Adjustment (1 damaged Sabun Mandi tagged Warung) for immediate Opname & Journal visibility. */
        if ($sabunMandi instanceof ProductVariant) {
            $adjustmentExists = StockAdjustment::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('adjustment_number', 'ADJ-RSN-001')
                ->exists();

            if (! $adjustmentExists) {
                $currentQty = (string) (InventoryStock::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $company->getKey())
                    ->where('branch_id', $branch->getKey())
                    ->where('product_variant_id', $sabunMandi->getKey())
                    ->value('quantity') ?? '0.00');

                if (bccomp($currentQty, '1.00', 2) >= 0) {
                    app(StockAdjustmentService::class)->createAdjustment($company, $owner, [
                        'branch_id' => (int) $branch->getKey(),
                        'adjustment_number' => 'ADJ-RSN-001',
                        'adjustment_date' => now()->toDateString(),
                        'reason' => StockAdjustmentReason::Damaged->value,
                        'notes' => '1 batang sabun mandi kemasan rusak saat pengecekan rak warung',
                        'tag_ids' => $warungTagIds,
                        'items' => [
                            [
                                'product_variant_id' => (int) $sabunMandi->getKey(),
                                'counted_quantity' => bcsub($currentQty, '1.00', 2),
                            ],
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * Seed 1 cashier shift, 1 settled retail POS order, and 1 unpaid invoice for Toko Maju.
     */
    private function seedTokoMaju(
        PosShiftService $shiftService,
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
        PurchaseBillService $billService,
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
        $retailTagIds = $this->findTagIds($company, ['retail']);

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
                tagIds: $retailTagIds,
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
                tagIds: $retailTagIds,
            );
        }

        $supplier = $this->findContact($company, 'VEND-001');
        if ($supplier instanceof Contact && $minyak instanceof ProductVariant && ! $this->purchaseBillExists($company, 'BILL-TOKO-001')) {
            $billService->createBill($company, $owner, [
                'branch_id' => (int) $branch->getKey(),
                'contact_id' => (int) $supplier->getKey(),
                'bill_number' => 'BILL-TOKO-001',
                'supplier_invoice_number' => 'SUP-TM-001',
                'bill_date' => now()->subDays(2)->toDateString(),
                'due_date' => now()->addDays(5)->toDateString(),
                'notes' => 'Tagihan pembelian restock minyak goreng Toko Maju',
                'tags' => $retailTagIds,
                'items' => [
                    ['product_variant_id' => (int) $minyak->getKey(), 'quantity' => '15.00', 'unit_cost' => '28000.0000'],
                ],
            ]);
        }
    }

    /**
     * Seed 1 settled B2B invoice, 1 unpaid invoice, and 1 open SalesQuote for CV Mandiri Jasa.
     */
    private function seedCvMandiriJasa(
        OrderCreationService $orderService,
        OrderPaymentService $paymentService,
        SalesQuoteService $quoteService,
        PurchaseBillService $billService,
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
        $jasaTagIds = $this->findTagIds($company, ['jasa']);
        $jasaPengadaanTagIds = $this->findTagIds($company, ['jasa', 'pengadaan']);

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
                tagIds: $jasaPengadaanTagIds,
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
                tagIds: $jasaTagIds,
            );
        }

        if ($jasaNet instanceof ProductVariant && $router instanceof ProductVariant) {
            $quoteExists = SalesQuote::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('quote_number', 'QUO-JASA-001')
                ->exists();

            if (! $quoteExists) {
                $quoteService->createQuote(
                    company: $company,
                    branch: $branch,
                    items: [
                        ['product_variant_id' => (int) $jasaNet->getKey(), 'quantity' => '1.00'],
                        ['product_variant_id' => (int) $router->getKey(), 'quantity' => '2.00'],
                    ],
                    contact: $cust2,
                    quoteDate: now(),
                    validUntil: now()->addDays(14),
                    discountAmount: '100000.0000',
                    taxAmount: '0.0000',
                    notes: 'Penawaran paket instalasi jaringan cabang baru Klinik Sehat Sentosa',
                    terms: 'Pembayaran DP 50% setelah konversi penawaran ke tagihan.',
                    createdBy: $owner,
                    tagIds: $jasaPengadaanTagIds,
                    quoteNumber: 'QUO-JASA-001',
                    status: SalesQuoteStatus::Sent,
                );
            }
        }

        $supplier = $this->findContact($company, 'VEND-001');
        $pengadaanTagIds = $this->findTagIds($company, ['pengadaan']);
        if ($supplier instanceof Contact && $router instanceof ProductVariant && ! $this->purchaseBillExists($company, 'BILL-JASA-001')) {
            $billService->createBill($company, $owner, [
                'branch_id' => (int) $branch->getKey(),
                'contact_id' => (int) $supplier->getKey(),
                'bill_number' => 'BILL-JASA-001',
                'supplier_invoice_number' => 'SUP-JASA-2026-01',
                'bill_date' => now()->subDays(3)->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
                'notes' => 'Tagihan pengadaan router bisnis dari distributor perangkat',
                'tags' => $pengadaanTagIds,
                'items' => [
                    ['product_variant_id' => (int) $router->getKey(), 'quantity' => '4.00', 'unit_cost' => '550000.0000'],
                ],
            ]);
        }
    }

    /**
     * Resolve tag IDs matching the given slugs strictly within the target company.
     *
     * @param  list<string>  $slugs
     * @return list<int>
     */
    private function findTagIds(Company $company, array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }

        return Tag::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereIn('slug', $slugs)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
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

    /**
     * Check whether a deterministic seeded Purchase Order number already exists for the given company.
     */
    private function purchaseOrderExists(Company $company, string $poNumber): bool
    {
        return PurchaseOrder::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('po_number', $poNumber)
            ->exists();
    }

    /**
     * Check whether a deterministic seeded Purchase Bill number already exists for the given company.
     */
    private function purchaseBillExists(Company $company, string $billNumber): bool
    {
        return PurchaseBill::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('bill_number', $billNumber)
            ->exists();
    }
}
