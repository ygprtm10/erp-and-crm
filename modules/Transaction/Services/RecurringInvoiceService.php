<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\RecurringFrequency;
use Modules\Transaction\Enums\RecurringInvoiceStatus;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\RecurringInvoice;
use Modules\Transaction\Models\RecurringInvoiceItem;
use Modules\Transaction\Support\OrderUiContext;
use Throwable;

/**
 * Orchestrates generic recurring invoice schedules, date-overflow-safe cycle advancement, dry-run simulation, and idempotent generation.
 */
class RecurringInvoiceService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject OrderCreationService and FonnteWhatsAppService dependencies.
     */
    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly FonnteWhatsAppService $whatsAppService,
    ) {}

    /**
     * Create a new recurring invoice schedule with line items and validated company tags.
     *
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function createSchedule(
        Company $company,
        Branch $branch,
        string $name,
        RecurringFrequency $frequency,
        CarbonInterface $nextRunDate,
        array $items,
        ?Contact $contact = null,
        int $intervalCount = 1,
        ?int $dayOfMonth = null,
        int $dueDays = 7,
        ?CarbonInterface $endDate = null,
        bool $autoSendWhatsapp = true,
        ?string $notes = null,
        ?User $createdBy = null,
        array $tagIds = [],
        RecurringInvoiceStatus $status = RecurringInvoiceStatus::Active,
    ): RecurringInvoice {
        $this->assertScheduleInputs($company, $branch, $contact, $name, $intervalCount, $dayOfMonth, $dueDays, $items);

        return DB::transaction(function () use (
            $company,
            $branch,
            $name,
            $frequency,
            $nextRunDate,
            $items,
            $contact,
            $intervalCount,
            $dayOfMonth,
            $dueDays,
            $endDate,
            $autoSendWhatsapp,
            $notes,
            $createdBy,
            $tagIds,
            $status,
        ): RecurringInvoice {
            $preparedItems = $this->prepareScheduleLines($company, $items);

            $schedule = RecurringInvoice::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'contact_id' => $contact?->getKey(),
                    'name' => trim($name),
                    'frequency' => $frequency,
                    'interval_count' => $intervalCount,
                    'day_of_month' => $frequency === RecurringFrequency::Monthly ? $dayOfMonth : null,
                    'due_days' => $dueDays,
                    'next_run_date' => $nextRunDate->toDateString(),
                    'end_date' => $endDate?->toDateString(),
                    'status' => $status,
                    'auto_send_whatsapp' => $autoSendWhatsapp,
                    'notes' => $notes,
                    'created_by' => $createdBy?->getKey(),
                ]);

            foreach ($preparedItems as $line) {
                RecurringInvoiceItem::query()->create([
                    'recurring_invoice_id' => $schedule->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                ]);
            }

            if ($tagIds !== []) {
                $schedule->syncCompanyTags($tagIds, dispatchEvent: false);
            }

            return $schedule->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Update an existing recurring invoice schedule, replacing line items and syncing tags atomically.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function updateSchedule(
        RecurringInvoice $schedule,
        array $attributes,
        array $items,
        array $tagIds = [],
    ): RecurringInvoice {
        return DB::transaction(function () use ($schedule, $attributes, $items, $tagIds): RecurringInvoice {
            $locked = RecurringInvoice::query()
                ->withoutGlobalScope('company')
                ->whereKey($schedule->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $company = Company::query()->findOrFail($locked->company_id);
            $branch = Branch::query()->withoutGlobalScope('company')->findOrFail((int) ($attributes['branch_id'] ?? $locked->branch_id));
            $contactId = isset($attributes['contact_id']) && $attributes['contact_id'] !== null && $attributes['contact_id'] !== ''
                ? (int) $attributes['contact_id']
                : null;
            $contact = $contactId !== null
                ? Contact::query()->withoutGlobalScope('company')->findOrFail($contactId)
                : null;

            $name = (string) ($attributes['name'] ?? $locked->name);
            $frequency = $attributes['frequency'] instanceof RecurringFrequency
                ? $attributes['frequency']
                : RecurringFrequency::from((string) ($attributes['frequency'] ?? $locked->frequency->value));
            $intervalCount = (int) ($attributes['interval_count'] ?? $locked->interval_count);
            $dayOfMonth = isset($attributes['day_of_month']) && $attributes['day_of_month'] !== '' && $attributes['day_of_month'] !== null
                ? (int) $attributes['day_of_month']
                : null;
            $dueDays = (int) ($attributes['due_days'] ?? $locked->due_days);

            $this->assertScheduleInputs($company, $branch, $contact, $name, $intervalCount, $dayOfMonth, $dueDays, $items);

            $preparedItems = $this->prepareScheduleLines($company, $items);

            $locked->update([
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact?->getKey(),
                'name' => trim($name),
                'frequency' => $frequency,
                'interval_count' => $intervalCount,
                'day_of_month' => $frequency === RecurringFrequency::Monthly ? $dayOfMonth : null,
                'due_days' => $dueDays,
                'next_run_date' => $attributes['next_run_date'] ?? $locked->next_run_date->toDateString(),
                'end_date' => $attributes['end_date'] ?? null,
                'status' => $attributes['status'] ?? $locked->status,
                'auto_send_whatsapp' => (bool) ($attributes['auto_send_whatsapp'] ?? $locked->auto_send_whatsapp),
                'notes' => $attributes['notes'] ?? null,
            ]);

            $locked->items()->delete();
            foreach ($preparedItems as $line) {
                RecurringInvoiceItem::query()->create([
                    'recurring_invoice_id' => $locked->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                ]);
            }

            $locked->syncCompanyTags($tagIds, dispatchEvent: false);

            return $locked->refresh()->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Compute the next cycle run date strictly without month-end date overflow (e.g. day 31 clamps cleanly on Feb 28/29 then returns to Mar 31).
     */
    public function calculateNextRunDate(RecurringInvoice $schedule, CarbonInterface $currentRunDate): CarbonImmutable
    {
        $current = CarbonImmutable::parse($currentRunDate->toDateString());
        $interval = max(1, (int) $schedule->interval_count);

        return match ($schedule->frequency) {
            RecurringFrequency::Daily => $current->addDays($interval),
            RecurringFrequency::Weekly => $current->addWeeks($interval),
            RecurringFrequency::Monthly => $this->advanceByMonthsClamped(
                $current,
                $interval,
                $schedule->day_of_month ?? $current->day,
            ),
            RecurringFrequency::Quarterly => $this->advanceByMonthsClamped(
                $current,
                $interval * 3,
                $schedule->day_of_month ?? $current->day,
            ),
            RecurringFrequency::Yearly => $this->advanceByMonthsClamped(
                $current,
                $interval * 12,
                $schedule->day_of_month ?? $current->day,
            ),
        };
    }

    /**
     * Idempotently generate a sales invoice for a single schedule cycle, advancing next_run_date and optionally sending a WhatsApp /pay link.
     */
    public function generateInvoiceForSchedule(
        RecurringInvoice $schedule,
        ?CarbonInterface $referenceDate = null,
        ?User $actor = null,
        ?bool $overrideSendWhatsapp = null,
    ): ?Order {
        $result = $this->generateInvoiceInternal($schedule, $referenceDate, $actor, $overrideSendWhatsapp);

        return $result['order'];
    }

    /**
     * Perform a pure read-only Dry Run evaluating all active schedules for a company with ZERO database writes and ZERO WhatsApp calls.
     *
     * @return array{
     *     reference_date: string,
     *     reference_date_formatted: string,
     *     eligible_count: int,
     *     skipped_count: int,
     *     total_estimated_amount: string,
     *     formatted_total_estimated_amount: string,
     *     eligible_items: list<array{
     *         schedule_id: int,
     *         name: string,
     *         contact_name: string,
     *         next_run_date: string,
     *         due_date: string,
     *         estimated_total: string,
     *         formatted_estimated_total: string,
     *         tags: list<string>,
     *         auto_send_whatsapp: bool
     *     }>,
     *     skipped_items: list<array{
     *         schedule_id: int,
     *         name: string,
     *         contact_name: string,
     *         next_run_date: string,
     *         reason: string
     *     }>
     * }
     */
    public function simulateDueSchedulesForCompany(Company $company, ?CarbonInterface $referenceDate = null): array
    {
        $refDate = $this->resolveReferenceDate($company, $referenceDate);
        $refDateString = $refDate->toDateString();

        $schedules = RecurringInvoice::query()
            ->withoutGlobalScope('company')
            ->with([
                'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
                'items',
                'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
            ])
            ->where('company_id', $company->getKey())
            ->where('status', RecurringInvoiceStatus::Active->value)
            ->orderBy('next_run_date')
            ->orderBy('id')
            ->get();

        $eligibleItems = [];
        $skippedItems = [];
        $totalEstimated = '0.0000';
        $taxRate = $this->resolveCompanyTaxRate($company);

        foreach ($schedules as $schedule) {
            $cycleDate = CarbonImmutable::parse($schedule->next_run_date->toDateString());
            $cycleDateString = $cycleDate->toDateString();
            $contactName = $schedule->contact?->name ?? 'Tanpa Kontak';

            if ($schedule->end_date !== null && $cycleDate->greaterThan(CarbonImmutable::parse($schedule->end_date->toDateString()))) {
                $skippedItems[] = [
                    'schedule_id' => (int) $schedule->getKey(),
                    'name' => $schedule->name,
                    'contact_name' => $contactName,
                    'next_run_date' => $cycleDate->format('d M Y'),
                    'reason' => 'Jadwal sudah melewati tanggal berakhir.',
                ];

                continue;
            }

            if ($cycleDateString > $refDateString) {
                $skippedItems[] = [
                    'schedule_id' => (int) $schedule->getKey(),
                    'name' => $schedule->name,
                    'contact_name' => $contactName,
                    'next_run_date' => $cycleDate->format('d M Y'),
                    'reason' => 'Belum mencapai tanggal terbit ('.$cycleDate->format('d M Y').').',
                ];

                continue;
            }

            $alreadyGenerated = Order::query()
                ->withoutGlobalScope('company')
                ->where('recurring_invoice_id', $schedule->getKey())
                ->where('billing_period_key', $cycleDateString)
                ->exists();

            if ($alreadyGenerated) {
                $skippedItems[] = [
                    'schedule_id' => (int) $schedule->getKey(),
                    'name' => $schedule->name,
                    'contact_name' => $contactName,
                    'next_run_date' => $cycleDate->format('d M Y'),
                    'reason' => "Tagihan untuk periode {$cycleDateString} sudah pernah diterbitkan.",
                ];

                continue;
            }

            $subtotal = $schedule->calculateEstimatedSubtotal();
            $tax = bcdiv(bcmul($subtotal, $taxRate, self::MONEY_SCALE), '100', self::MONEY_SCALE);
            $estimatedGrandTotal = bcadd($subtotal, $tax, self::MONEY_SCALE);
            $totalEstimated = bcadd($totalEstimated, $estimatedGrandTotal, self::MONEY_SCALE);

            $eligibleItems[] = [
                'schedule_id' => (int) $schedule->getKey(),
                'name' => $schedule->name,
                'contact_name' => $contactName,
                'next_run_date' => $cycleDate->format('d M Y'),
                'due_date' => $cycleDate->addDays(max(0, (int) $schedule->due_days))->format('d M Y'),
                'estimated_total' => $estimatedGrandTotal,
                'formatted_estimated_total' => OrderUiContext::formatRupiah($estimatedGrandTotal),
                'tags' => $schedule->tags->pluck('name')->values()->all(),
                'auto_send_whatsapp' => (bool) $schedule->auto_send_whatsapp,
            ];
        }

        return [
            'reference_date' => $refDateString,
            'reference_date_formatted' => $refDate->translatedFormat('d M Y'),
            'eligible_count' => count($eligibleItems),
            'skipped_count' => count($skippedItems),
            'total_estimated_amount' => $totalEstimated,
            'formatted_total_estimated_amount' => OrderUiContext::formatRupiah($totalEstimated),
            'eligible_items' => $eligibleItems,
            'skipped_items' => $skippedItems,
        ];
    }

    /**
     * Generate all due recurring invoices for the given company up to the reference date.
     *
     * @return array{created_count: int, skipped_count: int, whatsapp_sent_count: int}
     */
    public function generateDueInvoicesForCompany(
        Company $company,
        ?CarbonInterface $referenceDate = null,
        ?User $actor = null,
        ?bool $overrideSendWhatsapp = null,
    ): array {
        $refDate = $this->resolveReferenceDate($company, $referenceDate);
        $refDateString = $refDate->toDateString();

        $schedules = RecurringInvoice::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('status', RecurringInvoiceStatus::Active->value)
            ->whereDate('next_run_date', '<=', $refDateString)
            ->orderBy('next_run_date')
            ->orderBy('id')
            ->get();

        $createdCount = 0;
        $skippedCount = 0;
        $whatsappSentCount = 0;

        foreach ($schedules as $schedule) {
            $result = $this->generateInvoiceInternal(
                schedule: $schedule,
                referenceDate: $refDate,
                actor: $actor,
                overrideSendWhatsapp: $overrideSendWhatsapp,
            );

            if ($result['order'] instanceof Order) {
                $createdCount++;
                if ($result['whatsapp_sent']) {
                    $whatsappSentCount++;
                }
            } else {
                $skippedCount++;
            }
        }

        return [
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'whatsapp_sent_count' => $whatsappSentCount,
        ];
    }

    /**
     * Execute locked generation for a single schedule and report both created Order and WhatsApp delivery status.
     *
     * @return array{order: Order|null, whatsapp_sent: bool}
     */
    private function generateInvoiceInternal(
        RecurringInvoice $schedule,
        ?CarbonInterface $referenceDate = null,
        ?User $actor = null,
        ?bool $overrideSendWhatsapp = null,
    ): array {
        $shouldSendWhatsapp = false;
        $scheduleName = $schedule->name;

        try {
            $order = DB::transaction(function () use (
                $schedule,
                $actor,
                $overrideSendWhatsapp,
                &$shouldSendWhatsapp,
                &$scheduleName,
            ): ?Order {
                $locked = RecurringInvoice::query()
                    ->withoutGlobalScope('company')
                    ->whereKey($schedule->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof RecurringInvoice || $locked->status !== RecurringInvoiceStatus::Active) {
                    return null;
                }

                $cycleDate = CarbonImmutable::parse($locked->next_run_date->toDateString());
                $billingPeriodKey = $cycleDate->format('Y-m-d');

                /** Complete schedule cleanly when next_run_date has already surpassed end_date. */
                if ($locked->end_date !== null && $cycleDate->greaterThan(CarbonImmutable::parse($locked->end_date->toDateString()))) {
                    $locked->update(['status' => RecurringInvoiceStatus::Completed]);

                    return null;
                }

                /** Enforce cycle-level idempotency before inserting a new invoice. */
                $alreadyExists = Order::query()
                    ->withoutGlobalScope('company')
                    ->where('recurring_invoice_id', $locked->getKey())
                    ->where('billing_period_key', $billingPeriodKey)
                    ->exists();

                if ($alreadyExists) {
                    return null;
                }

                $locked->load([
                    'company',
                    'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
                    'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
                    'items',
                    'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
                ]);

                if (! $locked->company instanceof Company || ! $locked->branch instanceof Branch || $locked->items->isEmpty()) {
                    return null;
                }

                $orderItems = $locked->items
                    ->map(static fn (RecurringInvoiceItem $item): array => [
                        'product_variant_id' => (int) $item->product_variant_id,
                        'qty' => bcadd((string) $item->quantity, '0', 2),
                        'unit_price' => (string) $item->unit_price,
                    ])
                    ->values()
                    ->all();

                $tagIds = $locked->tags
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                $dueDate = $cycleDate->addDays(max(0, (int) $locked->due_days));
                $notePrefix = "Tagihan Berulang: {$locked->name} (Periode {$billingPeriodKey})";
                $notes = filled($locked->notes) ? $notePrefix.' — '.trim((string) $locked->notes) : $notePrefix;

                $createdOrder = $this->orderCreationService->createOrder(
                    company: $locked->company,
                    branch: $locked->branch,
                    channel: OrderChannel::Invoice,
                    items: $orderItems,
                    contact: $locked->contact,
                    createdBy: $actor,
                    notes: $notes,
                    dueDate: $dueDate,
                    initialStatus: OrderStatus::Pending,
                    tagIds: $tagIds,
                    recurringInvoiceId: (int) $locked->getKey(),
                    billingPeriodKey: $billingPeriodKey,
                );

                $nextRunDate = $this->calculateNextRunDate($locked, $cycleDate);
                $nextStatus = $locked->end_date !== null
                    && $nextRunDate->greaterThan(CarbonImmutable::parse($locked->end_date->toDateString()))
                    ? RecurringInvoiceStatus::Completed
                    : RecurringInvoiceStatus::Active;

                $locked->update([
                    'last_run_at' => now(),
                    'next_run_date' => $nextRunDate->toDateString(),
                    'status' => $nextStatus,
                ]);

                $scheduleName = $locked->name;
                $shouldSendWhatsapp = $overrideSendWhatsapp ?? (bool) $locked->auto_send_whatsapp;

                return $createdOrder;
            });
        } catch (QueryException $exception) {
            /** Treat database unique-index race collision as an idempotent skip rather than crashing the batch. */
            if (str_contains($exception->getMessage(), 'trx_orders_recurring_period_unique')
                || str_contains(strtolower($exception->getMessage()), 'unique')) {
                return ['order' => null, 'whatsapp_sent' => false];
            }

            throw $exception;
        }

        if (! $order instanceof Order) {
            return ['order' => null, 'whatsapp_sent' => false];
        }

        $whatsappSent = false;
        if ($shouldSendWhatsapp) {
            $whatsappSent = $this->sendRecurringInvoiceWhatsApp($order, $scheduleName);
        }

        return [
            'order' => $order,
            'whatsapp_sent' => $whatsappSent,
        ];
    }

    /**
     * Send the generated invoice details and official /pay/{companySlug}/{orderNumber} link via tenant Fonnte WhatsApp safely.
     */
    private function sendRecurringInvoiceWhatsApp(Order $order, string $scheduleName): bool
    {
        try {
            $order->loadMissing([
                'company',
                'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            ]);

            $company = $order->company;
            $contact = $order->contact;
            $phone = trim((string) ($contact?->phone ?? ''));

            if (! $company instanceof Company || $phone === '') {
                return false;
            }

            if (! $this->whatsAppService->hasFonnteToken($company)) {
                return false;
            }

            $payUrl = PublicOrderPaymentPage::getUrl([
                'companySlug' => $company->slug,
                'orderNumber' => $order->order_number,
            ], panel: 'pay');

            $formattedTotal = OrderUiContext::formatRupiah((string) $order->grand_total);
            $dueLabel = $order->due_date?->format('d M Y') ?? '-';
            $customerName = $contact?->name ?? 'Pelanggan';

            $message = implode("\n", [
                "Halo {$customerName}, tagihan berkala dari *{$company->name}* telah terbit.",
                "Tagihan: *{$scheduleName}*",
                "No. Tagihan: *{$order->order_number}*",
                "Nominal: *{$formattedTotal}*",
                "Jatuh Tempo: *{$dueLabel}*",
                '',
                "Bayar mudah melalui tautan resmi berikut:\n{$payUrl}",
            ]);

            $log = $this->whatsAppService->sendNow(
                company: $company,
                recipientPhone: $phone,
                message: $message,
                eventType: WhatsAppEventType::InvoiceCreated,
                referenceType: Order::class,
                referenceId: (int) $order->getKey(),
            );

            return $log->status === WhatsAppLogStatus::Sent;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Advance a date by N months while clamping the anchor day to the target month's length (never overflowing).
     */
    private function advanceByMonthsClamped(CarbonImmutable $current, int $months, int $anchorDay): CarbonImmutable
    {
        $targetMonthStart = $current->startOfMonth()->addMonths($months);
        $clampedDay = min(max(1, $anchorDay), $targetMonthStart->daysInMonth);

        return $targetMonthStart->setDay($clampedDay);
    }

    /**
     * Resolve the effective reference date in the tenant's configured timezone.
     */
    private function resolveReferenceDate(Company $company, ?CarbonInterface $referenceDate): CarbonImmutable
    {
        if ($referenceDate !== null) {
            return CarbonImmutable::parse($referenceDate->toDateString());
        }

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();

        $timezone = $settings instanceof CompanySetting ? $settings->resolvedTimezone() : 'Asia/Jakarta';

        return CarbonImmutable::now($timezone)->startOfDay();
    }

    /**
     * Resolve the configured company tax rate percentage as a decimal string.
     */
    private function resolveCompanyTaxRate(Company $company): string
    {
        $taxRate = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->value('tax_rate');

        if ($taxRate === null) {
            return '0.00';
        }

        return bcadd((string) $taxRate, '0', 2);
    }

    /**
     * Validate tenant ownership and schedule parameters before persistence.
     *
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     */
    private function assertScheduleInputs(
        Company $company,
        Branch $branch,
        ?Contact $contact,
        string $name,
        int $intervalCount,
        ?int $dayOfMonth,
        int $dueDays,
        array $items,
    ): void {
        $companyId = (int) $company->getKey();

        if (trim($name) === '') {
            throw new InvalidArgumentException('Nama jadwal transaksi berulang wajib diisi.');
        }

        if ((int) $branch->company_id !== $companyId) {
            throw new InvalidArgumentException('Cabang tidak termasuk dalam perusahaan aktif.');
        }

        if ($contact instanceof Contact && (int) $contact->company_id !== $companyId) {
            throw new InvalidArgumentException('Kontak tidak termasuk dalam perusahaan aktif.');
        }

        if ($intervalCount < 1) {
            throw new InvalidArgumentException('Interval siklus minimal 1.');
        }

        if ($dayOfMonth !== null && ($dayOfMonth < 1 || $dayOfMonth > 31)) {
            throw new InvalidArgumentException('Hari penagihan bulanan harus antara 1 hingga 31.');
        }

        if ($dueDays < 0) {
            throw new InvalidArgumentException('Hari jatuh tempo tidak boleh negatif.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Jadwal transaksi berulang harus memiliki minimal satu item.');
        }
    }

    /**
     * Resolve catalog variants and normalize line item quantities and prices using bcmath.
     *
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @return list<array{product_variant_id: int, item_name: string, unit: string, quantity: string, unit_price: string}>
     */
    private function prepareScheduleLines(Company $company, array $items): array
    {
        $prepared = [];

        foreach ($items as $row) {
            $variantId = (int) ($row['product_variant_id'] ?? 0);

            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->with(['product' => static fn ($q) => $q->withoutGlobalScope('company')])
                ->where('company_id', $company->getKey())
                ->whereKey($variantId)
                ->first();

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                throw new DomainException('Varian produk/jasa tidak ditemukan untuk perusahaan ini.');
            }

            $qtyRaw = trim((string) ($row['quantity'] ?? '0'));
            if (! preg_match('/^-?\d+(\.\d+)?$/', $qtyRaw)) {
                throw new InvalidArgumentException('Format kuantitas tidak valid.');
            }
            $quantity = bcadd($qtyRaw, '0', self::MONEY_SCALE);
            if (bccomp($quantity, '0.0000', self::MONEY_SCALE) <= 0) {
                throw new InvalidArgumentException('Kuantitas item harus lebih besar dari nol.');
            }

            $priceRaw = isset($row['unit_price']) && $row['unit_price'] !== null && trim((string) $row['unit_price']) !== ''
                ? trim((string) $row['unit_price'])
                : (string) $variant->selling_price;
            if (! preg_match('/^-?\d+(\.\d+)?$/', $priceRaw)) {
                throw new InvalidArgumentException('Format harga satuan tidak valid.');
            }
            $unitPrice = bcadd($priceRaw, '0', self::MONEY_SCALE);
            if (bccomp($unitPrice, '0.0000', self::MONEY_SCALE) < 0) {
                throw new InvalidArgumentException('Harga satuan tidak boleh negatif.');
            }

            $productName = trim((string) $variant->product->name);
            $variantName = trim((string) $variant->name);
            $itemName = $variantName !== '' ? "{$productName} - {$variantName}" : $productName;

            $prepared[] = [
                'product_variant_id' => (int) $variant->getKey(),
                'item_name' => $itemName,
                'unit' => $variant->unit->value,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
            ];
        }

        return $prepared;
    }
}

