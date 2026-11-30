<?php

declare(strict_types=1);

namespace Modules\Web\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Hris\Models\Employee;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\OrderStageService;
use Modules\Web\Data\PublicLaundryTrackingResult;
use Modules\Web\Events\LaundryOrderReady;
use Modules\Web\Models\LaundryStageTemplate;

/**
 * Manages laundry stage templates, kilo/unit laundry orders, rack tracking, pickup settlement, and public status lookup.
 */
class LaundryOperationsService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject unified Transaction order, stage, and payment services.
     */
    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly OrderStageService $orderStageService,
        private readonly OrderPaymentService $orderPaymentService,
    ) {}

    /**
     * Seed the five canonical laundry workflow stages idempotently for a company.
     *
     * @return Collection<int, LaundryStageTemplate>
     */
    public function seedDefaultStages(Company $company): Collection
    {
        $defaults = [
            ['code' => 'RECEIVED', 'name' => 'Diterima', 'sort_order' => 1, 'is_final_stage' => false],
            ['code' => 'WASHING', 'name' => 'Proses Cuci', 'sort_order' => 2, 'is_final_stage' => false],
            ['code' => 'DRYING', 'name' => 'Pengeringan', 'sort_order' => 3, 'is_final_stage' => false],
            ['code' => 'IRONING', 'name' => 'Setrika & Packing', 'sort_order' => 4, 'is_final_stage' => false],
            ['code' => 'READY', 'name' => 'Siap Diambil', 'sort_order' => 5, 'is_final_stage' => true],
        ];

        foreach ($defaults as $stage) {
            LaundryStageTemplate::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $company->getKey(),
                        'code' => $stage['code'],
                    ],
                    [
                        'name' => $stage['name'],
                        'sort_order' => $stage['sort_order'],
                        'is_final_stage' => $stage['is_final_stage'],
                        'is_active' => true,
                    ],
                );
        }

        return LaundryStageTemplate::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Create a decimal-capable laundry order with an initial stage and optional immediate payment settlement.
     *
     * @param  list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>  $items
     */
    public function createLaundryOrder(
        Company $company,
        int $branchId,
        int $contactId,
        array $items,
        CarbonInterface $estimatedReadyAt,
        ?string $notes = null,
        bool $payNow = false,
        ?PaymentMethod $paymentMethod = null,
        ?int $paymentAccountId = null,
    ): Order {
        if (! $company->is_active || ! $company->hasActiveModule('laundry')) {
            throw new DomainException('Laundry module is not active for this company.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Laundry order must contain at least one service item.');
        }

        $branch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereKey($branchId)
            ->first();

        if (! $branch instanceof Branch) {
            throw new InvalidArgumentException('Branch does not belong to the specified company.');
        }

        $contact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereKey($contactId)
            ->first();

        if (! $contact instanceof Contact) {
            throw new InvalidArgumentException('Customer contact does not belong to the specified company.');
        }

        $paymentAccount = null;

        if ($payNow) {
            if (! $paymentMethod instanceof PaymentMethod) {
                throw new InvalidArgumentException('Payment method is required when payNow is enabled.');
            }

            $paymentAccount = $this->resolvePaymentAccount($company->getKey(), $paymentAccountId);
        }

        return DB::transaction(function () use (
            $company,
            $branch,
            $contact,
            $items,
            $estimatedReadyAt,
            $notes,
            $payNow,
            $paymentMethod,
            $paymentAccount,
        ): Order {
            $order = $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Laundry,
                items: $items,
                contact: $contact,
                notes: $notes,
                estimatedReadyAt: $estimatedReadyAt,
                initialStatus: OrderStatus::Pending,
            );

            $initialStageName = LaundryStageTemplate::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->value('name') ?? 'Diterima';

            $this->orderStageService->startStage(
                order: $order,
                stageName: (string) $initialStageName,
                notes: 'Order laundry diterima',
            );

            if ($payNow && $paymentMethod instanceof PaymentMethod) {
                $this->orderPaymentService->recordManualPayment(
                    order: $order,
                    method: $paymentMethod,
                    amount: (string) $order->grand_total,
                    account: $paymentAccount,
                    notes: 'Pelunasan di muka order laundry',
                );
            }

            return $order->fresh(['items', 'stages', 'payments', 'contact', 'branch']);
        });
    }

    /**
     * Complete the active laundry stage, start the next stage, update rack location, and sync order status.
     */
    public function advanceLaundryStage(
        Order $order,
        string $stageName,
        ?int $handledByEmployeeId = null,
        ?string $rackLocation = null,
        ?string $notes = null,
    ): OrderStage {
        $trimmedStageName = trim($stageName);

        if ($trimmedStageName === '') {
            throw new InvalidArgumentException('Laundry stage name is required.');
        }

        $dispatchedStage = null;
        $isFinalStage = false;

        /** @var OrderStage $completedStage */
        $completedStage = DB::transaction(function () use (
            $order,
            $trimmedStageName,
            $handledByEmployeeId,
            $rackLocation,
            $notes,
            &$dispatchedStage,
            &$isFinalStage,
        ): OrderStage {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Laundry order not found.');
            }

            if ($lockedOrder->channel !== OrderChannel::Laundry) {
                throw new DomainException('Order is not a laundry transaction.');
            }

            if (in_array($lockedOrder->order_status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Cannot advance laundry stage on a cancelled or completed order.');
            }

            if ($handledByEmployeeId !== null) {
                $employeeExists = Employee::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $lockedOrder->company_id)
                    ->whereKey($handledByEmployeeId)
                    ->exists();

                if (! $employeeExists) {
                    throw new InvalidArgumentException('Assigned employee does not belong to this company.');
                }
            }

            /** Complete any currently open workflow stages before starting the next stage. */
            $openStages = OrderStage::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->whereNull('completed_at')
                ->orderBy('id')
                ->get();

            foreach ($openStages as $openStage) {
                $this->orderStageService->completeStage($openStage);
            }

            $template = LaundryStageTemplate::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $lockedOrder->company_id)
                ->where(function (Builder $query) use ($trimmedStageName): void {
                    $query->where('name', $trimmedStageName)
                        ->orWhere('code', $trimmedStageName);
                })
                ->first();

            $resolvedStageName = $template instanceof LaundryStageTemplate ? $template->name : $trimmedStageName;

            $newStage = $this->orderStageService->startStage(
                order: $lockedOrder,
                stageName: $resolvedStageName,
                handledByEmployeeId: $handledByEmployeeId,
                notes: $notes,
                rackLocation: $rackLocation,
            );

            $isFinalStage = $template?->is_final_stage === true;

            $targetOrderStatus = $isFinalStage
                ? OrderStatus::Served
                : OrderStatus::Cooking;

            $lockedOrder->update([
                'order_status' => $targetOrderStatus,
            ]);

            $dispatchedStage = $newStage->refresh();

            return $dispatchedStage;
        });

        if ($isFinalStage && $dispatchedStage instanceof OrderStage) {
            $freshOrder = $order->fresh(['contact', 'company', 'stages']);

            if ($freshOrder instanceof Order) {
                LaundryOrderReady::dispatch($freshOrder, $dispatchedStage);
            }
        }

        return $completedStage;
    }

    /**
     * Mark a laundry order as picked up after verifying full payment or settling the remaining balance via bcmath.
     */
    public function markPickedUp(
        Order $order,
        bool $collectRemainingPayment = false,
        ?PaymentMethod $paymentMethod = null,
        ?int $paymentAccountId = null,
    ): Order {
        return DB::transaction(function () use ($order, $collectRemainingPayment, $paymentMethod, $paymentAccountId): Order {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Laundry order not found.');
            }

            if ($lockedOrder->channel !== OrderChannel::Laundry) {
                throw new DomainException('Order is not a laundry transaction.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Cancelled laundry orders cannot be picked up.');
            }

            if ($lockedOrder->picked_up_at !== null) {
                throw new DomainException('Laundry order has already been picked up.');
            }

            if ($lockedOrder->payment_status !== PaymentStatus::Paid) {
                if (! $collectRemainingPayment) {
                    throw new DomainException('Laundry order must be paid in full before pickup.');
                }

                if (! $paymentMethod instanceof PaymentMethod) {
                    throw new InvalidArgumentException('Payment method is required to collect remaining laundry balance.');
                }

                $remainingBalance = $this->calculateRemainingBalance($lockedOrder);

                if (bccomp($remainingBalance, '0.0000', self::MONEY_SCALE) > 0) {
                    $paymentAccount = $this->resolvePaymentAccount((int) $lockedOrder->company_id, $paymentAccountId);

                    $this->orderPaymentService->recordManualPayment(
                        order: $lockedOrder,
                        method: $paymentMethod,
                        amount: $remainingBalance,
                        account: $paymentAccount,
                        notes: 'Pelunasan sisa tagihan saat pengambilan laundry',
                    );
                }
            }

            $openStages = OrderStage::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->whereNull('completed_at')
                ->get();

            foreach ($openStages as $openStage) {
                $this->orderStageService->completeStage($openStage);
            }

            $pickedUpAt = now();

            $lockedOrder->update([
                'picked_up_at' => $pickedUpAt,
                'order_status' => OrderStatus::Completed,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'laundry_picked_up',
                    'payload' => [
                        'order_number' => $lockedOrder->order_number,
                        'rack_location' => $lockedOrder->rack_location,
                        'picked_up_at' => $pickedUpAt->toIso8601String(),
                    ],
                    'created_by' => null,
                ]);

            return $lockedOrder->refresh()->load(['items', 'stages', 'payments']);
        });
    }

    /**
     * Look up a public laundry order status timeline without exposing customer PII.
     */
    public function trackPublicLaundryOrder(
        string $companySlug,
        string $orderNumber,
        ?string $phoneLastFour = null,
    ): PublicLaundryTrackingResult {
        $normalizedSlug = trim($companySlug);
        $normalizedOrderNumber = trim($orderNumber);

        if ($normalizedSlug === '' || $normalizedOrderNumber === '') {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        $company = Company::query()
            ->where('slug', $normalizedSlug)
            ->where('is_active', true)
            ->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('laundry')) {
            throw (new ModelNotFoundException)->setModel(Company::class);
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->with([
                'stages' => static fn ($query) => $query->withoutGlobalScope('company')->orderBy('id'),
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->where('company_id', $company->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->where('order_number', $normalizedOrderNumber)
            ->first();

        if (! $order instanceof Order) {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        $trimmedPhoneLastFour = $phoneLastFour !== null ? trim($phoneLastFour) : '';

        if ($trimmedPhoneLastFour !== '') {
            $inputDigits = preg_replace('/\D+/', '', $trimmedPhoneLastFour) ?? '';
            $contactDigits = preg_replace('/\D+/', '', (string) ($order->contact?->phone ?? '')) ?? '';

            if (
                strlen($inputDigits) !== 4
                || strlen($contactDigits) < 4
                || substr($contactDigits, -4) !== $inputDigits
            ) {
                throw (new ModelNotFoundException)->setModel(Order::class);
            }
        }

        /** @var list<array{stage_name: string, started_at: ?CarbonInterface, completed_at: ?CarbonInterface, notes: ?string}> $stages */
        $stages = $order->stages
            ->map(static fn (OrderStage $stage): array => [
                'stage_name' => $stage->stage_name,
                'started_at' => $stage->started_at,
                'completed_at' => $stage->completed_at,
                'notes' => $stage->notes,
            ])
            ->values()
            ->all();

        $latestStage = $order->stages->last();

        return new PublicLaundryTrackingResult(
            orderNumber: $order->order_number,
            companyName: $company->name,
            companySlug: $company->slug,
            orderStatus: $order->order_status,
            paymentStatus: $order->payment_status,
            grandTotal: bcadd((string) $order->grand_total, '0', self::MONEY_SCALE),
            estimatedReadyAt: $order->estimated_ready_at,
            rackLocation: $order->rack_location,
            pickedUpAt: $order->picked_up_at,
            currentStageName: $latestStage instanceof OrderStage ? $latestStage->stage_name : null,
            stages: $stages,
        );
    }

    /**
     * Compute the remaining unpaid balance on an order with bcmath scale 4 precision.
     */
    private function calculateRemainingBalance(Order $order): string
    {
        $paidAmounts = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->pluck('amount');

        $totalPaid = '0.0000';

        foreach ($paidAmounts as $amount) {
            $totalPaid = bcadd($totalPaid, bcadd((string) $amount, '0', self::MONEY_SCALE), self::MONEY_SCALE);
        }

        $remaining = bcsub(bcadd((string) $order->grand_total, '0', self::MONEY_SCALE), $totalPaid, self::MONEY_SCALE);

        return bccomp($remaining, '0.0000', self::MONEY_SCALE) > 0 ? $remaining : '0.0000';
    }

    /**
     * Resolve and verify tenant ownership of an optional payment account.
     */
    private function resolvePaymentAccount(int $companyId, ?int $paymentAccountId): ?Account
    {
        if ($paymentAccountId === null) {
            return null;
        }

        $account = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($paymentAccountId)
            ->first();

        if (! $account instanceof Account) {
            throw new InvalidArgumentException('Payment account does not belong to the specified company.');
        }

        return $account;
    }
}

