<?php

declare(strict_types=1);

namespace Modules\Membership\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Web\Livewire\PublicOrderPaymentPage;
use Throwable;

/**
 * Orchestrates walk-in member registration, idempotent renewal invoicing, /pay link generation, and Fonnte WhatsApp billing.
 */
class MembershipBillingService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject transaction, contact, and WhatsApp notification dependencies.
     */
    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly OrderPaymentService $orderPaymentService,
        private readonly FonnteWhatsAppService $whatsAppService,
        private readonly CreateQuickContactAction $createQuickContactAction,
    ) {}

    /**
     * Register a new member subscription alongside an official invoice and optional immediate manual payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array{membership: MemberSubscription, order: Order, payment_url: string}
     */
    public function registerNewMember(Company $company, ?User $actor, array $payload): array
    {
        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            throw new DomainException('Modul Membership tidak aktif untuk perusahaan ini.');
        }

        $paymentAction = (string) ($payload['payment_action'] ?? 'send_invoice');

        if (! in_array($paymentAction, ['send_invoice', 'paid_now_manual'], true)) {
            throw new InvalidArgumentException("Unsupported payment_action [{$paymentAction}].");
        }

        $quantity = max(1, (int) ($payload['quantity'] ?? 1));
        $sendWhatsapp = array_key_exists('send_whatsapp', $payload) ? (bool) $payload['send_whatsapp'] : true;
        $companyId = (int) $company->getKey();

        $startDate = ! empty($payload['start_date'])
            ? Carbon::parse((string) $payload['start_date'])
            : now();
        $dueDate = ! empty($payload['due_date'])
            ? Carbon::parse((string) $payload['due_date'])
            : $startDate->copy()->addDays(7);

        $unitLabel = $this->nullableTrimmed($payload['unit_label'] ?? null);
        $notes = $this->nullableTrimmed($payload['notes'] ?? null);

        $manualAccount = null;

        if ($paymentAction === 'paid_now_manual' && ! empty($payload['account_id'])) {
            $manualAccount = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('type', AccountType::Asset->value)
                ->whereKey((int) $payload['account_id'])
                ->first();

            if (! $manualAccount instanceof Account) {
                throw new InvalidArgumentException('Selected payment account does not belong to the active company.');
            }
        }

        /** @var array{membership: MemberSubscription, order: Order} $created */
        $created = DB::transaction(function () use (
            $company,
            $companyId,
            $actor,
            $payload,
            $quantity,
            $startDate,
            $dueDate,
            $unitLabel,
            $notes,
        ): array {
            $contact = $this->resolveOrCreateContact($company, $payload);
            $branch = $this->resolveBranch($companyId, $payload['branch_id'] ?? null);
            [$plan, $variant] = $this->resolvePlanAndVariant(
                company: $company,
                productVariantId: isset($payload['product_variant_id']) && $payload['product_variant_id'] !== '' ? (int) $payload['product_variant_id'] : null,
                membershipPlanId: isset($payload['membership_plan_id']) && $payload['membership_plan_id'] !== '' ? (int) $payload['membership_plan_id'] : null,
            );

            $order = $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $variant->getKey(),
                        'qty' => $quantity.'.00',
                        'notes' => $unitLabel,
                    ],
                ],
                contact: $contact,
                createdBy: $actor,
                notes: $this->composeOrderNotes("Pendaftaran {$plan->name}", $unitLabel, $notes),
                dueDate: $dueDate,
            );

            $subscription = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $companyId,
                    'contact_id' => (int) $contact->getKey(),
                    'membership_plan_id' => (int) $plan->getKey(),
                    'branch_id' => (int) $branch->getKey(),
                    'last_order_id' => null,
                    'pending_renewal_order_id' => (int) $order->getKey(),
                    'member_code' => $this->generateUniqueMemberCode($companyId),
                    'unit_label' => $unitLabel !== null ? Str::limit($unitLabel, 100, '') : null,
                    'qr_token' => $this->generateUniqueQrToken(),
                    'status' => MembershipStatus::Pending,
                    'starts_at' => $startDate,
                    'expires_at' => null,
                    'last_billed_cycle_end' => null,
                    'remaining_visits' => null,
                    'total_visits_used' => 0,
                    'frozen_at' => null,
                    'freeze_ends_at' => null,
                    'total_frozen_days' => 0,
                    'notes' => $notes,
                ]);

            return [
                'membership' => $subscription,
                'order' => $order,
            ];
        });

        $order = $created['order'];
        $subscription = $created['membership'];

        if ($paymentAction === 'paid_now_manual') {
            $rawMethod = (string) ($payload['payment_method'] ?? PaymentMethod::Cash->value);
            $paymentMethod = PaymentMethod::tryFrom($rawMethod) ?? PaymentMethod::Cash;

            $this->orderPaymentService->recordManualPayment(
                order: $order,
                method: $paymentMethod,
                amount: bcadd((string) $order->grand_total, '0', self::MONEY_SCALE),
                account: $manualAccount,
                recordedBy: $actor,
                notes: 'Pembayaran pendaftaran member langsung.',
            );
        }

        $freshOrder = $order->fresh(['items', 'contact', 'company']) ?? $order;
        $freshMembership = $subscription->fresh(['plan', 'contact', 'pendingRenewalOrder']) ?? $subscription;
        $paymentUrl = $this->buildPaymentUrl($company, $freshOrder);

        if ($sendWhatsapp && $freshOrder->payment_status !== PaymentStatus::Paid) {
            $this->sendBillingWhatsApp($company, $freshOrder, $freshMembership, isRenewal: false);
        }

        return [
            'membership' => $freshMembership,
            'order' => $freshOrder,
            'payment_url' => $paymentUrl,
        ];
    }

    /**
     * Issue a single idempotent renewal invoice for a membership without duplicating open unpaid/waiting cycles.
     */
    public function generateRenewalInvoice(
        MemberSubscription $membership,
        ?User $actor = null,
        bool $sendWhatsapp = true,
        ?CarbonInterface $referenceDate = null,
    ): ?Order {
        /** @var array{order: Order|null, company: Company|null, subscription: MemberSubscription|null} $result */
        $result = DB::transaction(function () use ($membership, $actor, $referenceDate): array {
            $lockedMembership = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($membership->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedMembership instanceof MemberSubscription) {
                return ['order' => null, 'company' => null, 'subscription' => null];
            }

            $company = Company::query()->find($lockedMembership->company_id);

            if (! $company instanceof Company || ! $company->is_active || ! $company->hasActiveModule('membership')) {
                return ['order' => null, 'company' => $company, 'subscription' => $lockedMembership];
            }

            if (! $lockedMembership->isEligibleForRenewal()) {
                return ['order' => null, 'company' => $company, 'subscription' => $lockedMembership];
            }

            /** Enforce strict idempotency under pessimistic lock before issuing a new renewal invoice. */
            if ($this->hasOpenRenewalOrderLocked($lockedMembership)) {
                return ['order' => null, 'company' => $company, 'subscription' => $lockedMembership];
            }

            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($lockedMembership->membership_plan_id)
                ->lockForUpdate()
                ->first();

            if (! $plan instanceof MembershipPlan || ! $plan->is_active) {
                return ['order' => null, 'company' => $company, 'subscription' => $lockedMembership];
            }

            $contact = Contact::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($lockedMembership->contact_id)
                ->first();

            if (! $contact instanceof Contact) {
                return ['order' => null, 'company' => $company, 'subscription' => $lockedMembership];
            }

            $branch = $this->resolveBranch((int) $company->getKey(), $lockedMembership->branch_id);
            $variant = $this->ensurePlanProductVariant($company, $plan);

            $dueDate = $lockedMembership->expires_at instanceof CarbonInterface
                ? $lockedMembership->expires_at->copy()
                : ($referenceDate instanceof CarbonInterface
                    ? Carbon::instance($referenceDate)->addDays(7)
                    : now()->addDays(7));

            $order = $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [
                    [
                        'product_variant_id' => (int) $variant->getKey(),
                        'qty' => '1.00',
                        'notes' => $lockedMembership->unit_label,
                    ],
                ],
                contact: $contact,
                createdBy: $actor,
                notes: $this->composeOrderNotes("Perpanjangan {$plan->name}", $lockedMembership->unit_label, null),
                dueDate: $dueDate,
            );

            $order->update([
                'renewal_for_membership_id' => (int) $lockedMembership->getKey(),
            ]);

            $lockedMembership->update([
                'pending_renewal_order_id' => (int) $order->getKey(),
                'last_billed_cycle_end' => $lockedMembership->expires_at,
            ]);

            return [
                'order' => $order->fresh(['items', 'contact', 'company']) ?? $order,
                'company' => $company,
                'subscription' => $lockedMembership->fresh(['plan', 'contact', 'pendingRenewalOrder']) ?? $lockedMembership,
            ];
        });

        $order = $result['order'];
        $company = $result['company'];
        $freshSubscription = $result['subscription'];

        if (! $order instanceof Order || ! $company instanceof Company || ! $freshSubscription instanceof MemberSubscription) {
            return null;
        }

        if ($sendWhatsapp) {
            $this->sendBillingWhatsApp($company, $order, $freshSubscription, isRenewal: true);
        }

        return $order;
    }

    /**
     * Determine whether scheduled daily membership auto-billing should execute right now for the given company.
     */
    public function shouldRunScheduledAutoBilling(Company $company, ?CarbonInterface $now = null): bool
    {
        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            return false;
        }

        $settings = $this->resolveCompanySetting($company);

        if ($settings instanceof CompanySetting && ! $settings->membership_auto_billing_enabled) {
            return false;
        }

        $timezone = $settings instanceof CompanySetting
            ? $settings->resolvedTimezone()
            : 'Asia/Jakarta';

        $localNow = ($now instanceof CarbonInterface ? CarbonImmutable::instance($now) : CarbonImmutable::now())
            ->setTimezone($timezone);

        /** Enforce at most one scheduled execution per calendar day in the tenant's local timezone. */
        if ($settings?->membership_auto_billing_last_run_at instanceof CarbonInterface) {
            $lastRunLocal = CarbonImmutable::instance($settings->membership_auto_billing_last_run_at)
                ->setTimezone($timezone);

            if ($lastRunLocal->toDateString() === $localNow->toDateString()) {
                return false;
            }
        }

        $targetTime = $settings instanceof CompanySetting
            ? $settings->resolvedMembershipAutoBillingTime()
            : CompanySetting::DEFAULT_MEMBERSHIP_AUTO_BILLING_TIME;

        $targetToday = $this->resolveTargetDateTimeInTimezone($localNow, $targetTime, $timezone);

        return $localNow->greaterThanOrEqualTo($targetToday);
    }

    /**
     * Compute the next scheduled auto-billing timestamp in the tenant's configured timezone.
     */
    public function getNextScheduledRunAt(Company $company, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            return null;
        }

        $settings = $this->resolveCompanySetting($company);

        if ($settings instanceof CompanySetting && ! $settings->membership_auto_billing_enabled) {
            return null;
        }

        $timezone = $settings instanceof CompanySetting
            ? $settings->resolvedTimezone()
            : 'Asia/Jakarta';

        $localNow = ($now instanceof CarbonInterface ? CarbonImmutable::instance($now) : CarbonImmutable::now())
            ->setTimezone($timezone);

        $targetTime = $settings instanceof CompanySetting
            ? $settings->resolvedMembershipAutoBillingTime()
            : CompanySetting::DEFAULT_MEMBERSHIP_AUTO_BILLING_TIME;

        $targetToday = $this->resolveTargetDateTimeInTimezone($localNow, $targetTime, $timezone);

        if ($settings?->membership_auto_billing_last_run_at instanceof CarbonInterface) {
            $lastRunLocal = CarbonImmutable::instance($settings->membership_auto_billing_last_run_at)
                ->setTimezone($timezone);

            if ($lastRunLocal->toDateString() === $localNow->toDateString()) {
                return $targetToday->addDay();
            }
        }

        return $targetToday;
    }

    /**
     * Simulate renewal invoice eligibility for a company on a reference date with zero database writes or WhatsApp calls.
     *
     * @return array{
     *     reference_date_formatted: string,
     *     cutoff_date_formatted: string,
     *     eligible_count: int,
     *     skipped_already_billed_count: int,
     *     skipped_not_due_count: int,
     *     eligible_items: list<array{
     *         member_name: string,
     *         package_name: string,
     *         expires_at_formatted: string,
     *         remaining_quota: string,
     *         estimated_amount_formatted: string,
     *         reason: string,
     *     }>,
     *     skipped_items: list<array{
     *         member_name: string,
     *         package_name: string,
     *         expires_at_formatted: string,
     *         reason: string,
     *     }>,
     * }
     */
    public function simulateDueRenewalsForCompany(Company $company, ?CarbonInterface $referenceDate = null): array
    {
        $settings = $this->resolveCompanySetting($company);
        $timezone = $settings instanceof CompanySetting ? $settings->resolvedTimezone() : 'Asia/Jakarta';
        $daysBefore = $settings instanceof CompanySetting
            ? $settings->resolvedMembershipRenewalDaysBefore()
            : CompanySetting::DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE;
        $taxRate = $settings instanceof CompanySetting
            ? bcadd((string) $settings->tax_rate, '0', 2)
            : '0.00';

        $referenceAt = ($referenceDate instanceof CarbonInterface ? CarbonImmutable::instance($referenceDate) : CarbonImmutable::now())
            ->setTimezone($timezone);
        $cutoffAt = $referenceAt->addDays($daysBefore);

        $emptyResult = [
            'reference_date_formatted' => $referenceAt->format('d M Y'),
            'cutoff_date_formatted' => $cutoffAt->format('d M Y'),
            'eligible_count' => 0,
            'skipped_already_billed_count' => 0,
            'skipped_not_due_count' => 0,
            'eligible_items' => [],
            'skipped_items' => [],
        ];

        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            return $emptyResult;
        }

        $activeSubscriptions = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('status', MembershipStatus::Active->value)
            ->with(['plan.productVariant', 'contact', 'pendingRenewalOrder'])
            ->orderBy('id')
            ->get();

        if ($activeSubscriptions->isEmpty()) {
            return $emptyResult;
        }

        /** Pre-load open renewal order numbers keyed by membership ID to avoid N+1 queries during dry-run checks. */
        $openOrderNumbersByMembershipId = $this->loadOpenRenewalOrderNumbersByMembershipId(
            companyId: (int) $company->getKey(),
            subscriptionIds: $activeSubscriptions->pluck('id')->all(),
        );

        $eligibleItems = [];
        $skippedItems = [];
        $eligibleCount = 0;
        $skippedAlreadyBilledCount = 0;
        $skippedNotDueCount = 0;

        foreach ($activeSubscriptions as $subscription) {
            $memberName = $subscription->contact?->name ?? $subscription->member_code;
            $plan = $subscription->plan;
            $packageName = $plan?->name ?? 'Paket Membership';

            if ($subscription->unit_label !== null && trim($subscription->unit_label) !== '') {
                $packageName .= " ({$subscription->unit_label})";
            }

            $expiresAtLocal = $subscription->expires_at instanceof CarbonInterface
                ? CarbonImmutable::instance($subscription->expires_at)->setTimezone($timezone)
                : null;
            $expiresAtFormatted = $expiresAtLocal !== null ? $expiresAtLocal->format('d M Y') : '-';

            if (! $plan instanceof MembershipPlan || ! $plan->is_active) {
                $skippedNotDueCount++;
                $skippedItems[] = [
                    'member_name' => $memberName,
                    'package_name' => $packageName,
                    'expires_at_formatted' => $expiresAtFormatted,
                    'reason' => 'Paket membership nonaktif',
                ];

                continue;
            }

            $isDueByDate = $expiresAtLocal !== null && $expiresAtLocal->lessThanOrEqualTo($cutoffAt);
            $isDueByQuota = $plan->usesVisitQuota()
                && $subscription->remaining_visits !== null
                && $subscription->remaining_visits <= 1;

            if (! $isDueByDate && ! $isDueByQuota) {
                $skippedNotDueCount++;
                $skippedItems[] = [
                    'member_name' => $memberName,
                    'package_name' => $packageName,
                    'expires_at_formatted' => $expiresAtFormatted,
                    'reason' => "Belum masuk rentang H-{$daysBefore}",
                ];

                continue;
            }

            $openOrderNumber = $this->resolveOpenRenewalOrderNumber(
                subscription: $subscription,
                openOrderNumbersByMembershipId: $openOrderNumbersByMembershipId,
            );

            if ($openOrderNumber !== null) {
                $skippedAlreadyBilledCount++;
                $skippedItems[] = [
                    'member_name' => $memberName,
                    'package_name' => $packageName,
                    'expires_at_formatted' => $expiresAtFormatted,
                    'reason' => "Sudah memiliki tagihan Menunggu Bayar ({$openOrderNumber})",
                ];

                continue;
            }

            $eligibleCount++;
            $eligibleItems[] = [
                'member_name' => $memberName,
                'package_name' => $packageName,
                'expires_at_formatted' => $expiresAtFormatted,
                'remaining_quota' => $this->formatRemainingQuota($plan, $subscription),
                'estimated_amount_formatted' => $this->estimateRenewalAmountFormatted($plan, $taxRate),
                'reason' => $this->buildDueReason($referenceAt, $expiresAtLocal, $isDueByDate, $isDueByQuota, $subscription),
            ];
        }

        return [
            'reference_date_formatted' => $referenceAt->format('d M Y'),
            'cutoff_date_formatted' => $cutoffAt->format('d M Y'),
            'eligible_count' => $eligibleCount,
            'skipped_already_billed_count' => $skippedAlreadyBilledCount,
            'skipped_not_due_count' => $skippedNotDueCount,
            'eligible_items' => $eligibleItems,
            'skipped_items' => $skippedItems,
        ];
    }

    /**
     * Generate due renewal invoices across all eligible active memberships belonging to a company.
     *
     * @return array{created_count: int, skipped_count: int, whatsapp_sent_count: int}
     */
    public function generateDueRenewalsForCompany(
        Company $company,
        ?User $actor = null,
        ?bool $sendWhatsapp = null,
        ?CarbonInterface $referenceDate = null,
        bool $markAsScheduledRun = false,
    ): array {
        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            return [
                'created_count' => 0,
                'skipped_count' => 0,
                'whatsapp_sent_count' => 0,
            ];
        }

        $settings = $this->resolveCompanySetting($company);
        $shouldSendWhatsapp = $sendWhatsapp ?? ($settings instanceof CompanySetting
            ? (bool) $settings->membership_auto_billing_send_whatsapp
            : true);

        $eligibleMemberships = $this->queryDueRenewableMemberships($company, $referenceDate)->get();

        $createdCount = 0;
        $skippedCount = 0;
        $whatsappSentCount = 0;

        foreach ($eligibleMemberships as $membership) {
            $order = $this->generateRenewalInvoice(
                membership: $membership,
                actor: $actor,
                sendWhatsapp: false,
                referenceDate: $referenceDate,
            );

            if (! $order instanceof Order) {
                $skippedCount++;

                continue;
            }

            $createdCount++;

            if ($shouldSendWhatsapp) {
                $log = $this->sendBillingWhatsApp(
                    company: $company,
                    order: $order,
                    subscription: $membership->fresh(['plan', 'contact']) ?? $membership,
                    isRenewal: true,
                );

                if ($log instanceof WhatsAppNotificationLog && in_array($log->status, [
                    WhatsAppLogStatus::Queued,
                    WhatsAppLogStatus::Sent,
                ], true)) {
                    $whatsappSentCount++;
                }
            }
        }

        /** Persist the scheduler execution timestamp only for automated cron runs. */
        if ($markAsScheduledRun) {
            CompanySetting::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $company->getKey()],
                    ['membership_auto_billing_last_run_at' => now()],
                );
        }

        return [
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'whatsapp_sent_count' => $whatsappSentCount,
        ];
    }

    /**
     * Count memberships currently eligible for renewal billing without mutating database state.
     */
    public function countDueRenewalsPreview(Company $company): array
    {
        if (! $company->is_active || ! $company->hasActiveModule('membership')) {
            return ['eligible_count' => 0, 'already_billed_count' => 0];
        }

        $memberships = $this->queryDueRenewableMemberships($company)->get();
        $eligibleCount = 0;
        $alreadyBilledCount = 0;

        foreach ($memberships as $membership) {
            if ($membership->hasActivePendingOrder()) {
                $alreadyBilledCount++;
            } else {
                $eligibleCount++;
            }
        }

        return [
            'eligible_count' => $eligibleCount,
            'already_billed_count' => $alreadyBilledCount,
        ];
    }

    /**
     * Build the public customer payment URL (/pay/{companySlug}/{orderNumber}) for an order.
     */
    public function buildPaymentUrl(Company $company, Order $order): string
    {
        return PublicOrderPaymentPage::getUrl([
            'companySlug' => $company->slug,
            'orderNumber' => $order->order_number,
        ], panel: 'pay');
    }

    /**
     * Send or resend a membership invoice WhatsApp notification containing summary details and official /pay link.
     */
    public function sendBillingWhatsApp(
        Company $company,
        Order $order,
        MemberSubscription $subscription,
        bool $isRenewal = true,
        bool $synchronous = false,
    ): ?WhatsAppNotificationLog {
        try {
            $contact = $subscription->relationLoaded('contact')
                ? $subscription->getRelation('contact')
                : Contact::query()->withoutGlobalScope('company')->whereKey($subscription->contact_id)->first();

            $phone = trim((string) ($contact?->phone ?? ''));

            if ($phone === '') {
                return null;
            }

            $plan = $subscription->relationLoaded('plan')
                ? $subscription->getRelation('plan')
                : MembershipPlan::query()->withoutGlobalScope('company')->whereKey($subscription->membership_plan_id)->first();

            $settings = CompanySetting::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->first();

            $timezone = trim((string) ($settings?->timezone ?? 'Asia/Jakarta')) ?: 'Asia/Jakarta';
            $dueDateLabel = $order->due_date instanceof CarbonInterface
                ? $order->due_date->copy()->setTimezone($timezone)->format('d M Y')
                : ($subscription->expires_at instanceof CarbonInterface
                    ? $subscription->expires_at->copy()->setTimezone($timezone)->format('d M Y')
                    : '-');

            $customerName = $contact?->name ?? 'Member';
            $planTitle = $plan?->name ?? 'Paket Membership';

            if ($subscription->unit_label !== null && trim($subscription->unit_label) !== '') {
                $planTitle .= " ({$subscription->unit_label})";
            }

            $formattedAmount = MembershipLabels::formatRupiah((string) $order->grand_total);
            $paymentUrl = $this->buildPaymentUrl($company, $order);
            $header = $isRenewal
                ? "Halo {$customerName}, berikut tagihan perpanjangan dari *{$company->name}*."
                : "Halo {$customerName}, terima kasih telah mendaftar di *{$company->name}*.";

            $message = implode("\n", [
                $header,
                "Paket / Layanan: *{$planTitle}*",
                "No. Tagihan: *{$order->order_number}*",
                "Nominal Tagihan: *{$formattedAmount}*",
                "Jatuh Tempo: *{$dueDateLabel}*",
                "Bayar / unggah bukti transfer di sini: {$paymentUrl}",
            ]);

            if ($synchronous) {
                return $this->whatsAppService->sendNow(
                    company: $company,
                    recipientPhone: $phone,
                    message: $message,
                    eventType: WhatsAppEventType::MembershipBilling,
                    referenceType: Order::class,
                    referenceId: (int) $order->getKey(),
                );
            }

            $log = $this->whatsAppService->queueMessage(
                company: $company,
                recipientPhone: $phone,
                message: $message,
                eventType: WhatsAppEventType::MembershipBilling,
                referenceType: Order::class,
                referenceId: (int) $order->getKey(),
            );

            return $log->fresh() ?? $log;
        } catch (Throwable) {
            /** Never fail invoice creation if external messaging encounters an unexpected error. */
            return null;
        }
    }

    /**
     * Build the base query for active memberships approaching expiry or low on visit quota.
     */
    private function queryDueRenewableMemberships(Company $company, ?CarbonInterface $referenceDate = null): Builder
    {
        $settings = $this->resolveCompanySetting($company);

        $daysBefore = $settings instanceof CompanySetting
            ? $settings->resolvedMembershipRenewalDaysBefore()
            : CompanySetting::DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE;

        $timezone = $settings instanceof CompanySetting
            ? $settings->resolvedTimezone()
            : 'Asia/Jakarta';

        $referenceAt = ($referenceDate instanceof CarbonInterface ? CarbonImmutable::instance($referenceDate) : CarbonImmutable::now())
            ->setTimezone($timezone);

        $cutoff = $referenceAt
            ->addDays($daysBefore)
            ->setTimezone((string) config('app.timezone', 'UTC'));

        return MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('status', MembershipStatus::Active->value)
            ->whereHas('plan', static function (Builder $planQuery): void {
                $planQuery->withoutGlobalScope('company')->where('is_active', true);
            })
            ->where(function (Builder $dueQuery) use ($cutoff): void {
                $dueQuery
                    ->where(function (Builder $dateQuery) use ($cutoff): void {
                        $dateQuery->whereNotNull('expires_at')
                            ->where('expires_at', '<=', $cutoff);
                    })
                    ->orWhere(function (Builder $quotaQuery): void {
                        $quotaQuery->whereNotNull('remaining_visits')
                            ->where('remaining_visits', '<=', 1)
                            ->whereHas('plan', static function (Builder $planQuery): void {
                                $planQuery->withoutGlobalScope('company')
                                    ->whereIn('plan_type', [
                                        MembershipPlanType::VisitQuota->value,
                                        MembershipPlanType::Hybrid->value,
                                    ]);
                            });
                    });
            })
            ->with(['plan', 'contact', 'pendingRenewalOrder'])
            ->orderBy('id');
    }

    /**
     * Load the tenant's CompanySetting record bypassing Filament tenant scopes.
     */
    private function resolveCompanySetting(Company $company): ?CompanySetting
    {
        return CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();
    }

    /**
     * Resolve a CarbonImmutable timestamp on the local calendar date matching HH:MM in the tenant timezone.
     */
    private function resolveTargetDateTimeInTimezone(
        CarbonImmutable $localNow,
        string $targetTime,
        string $timezone,
    ): CarbonImmutable {
        $parsed = CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            $localNow->toDateString().' '.$targetTime,
            $timezone,
        );

        return $parsed instanceof CarbonImmutable
            ? $parsed->startOfMinute()
            : $localNow->setTime(7, 0, 0);
    }

    /**
     * Batch-load open renewal order numbers mapped by membership ID for read-only simulation checks.
     *
     * @param  list<int>  $subscriptionIds
     * @return array<int, string>
     */
    private function loadOpenRenewalOrderNumbersByMembershipId(int $companyId, array $subscriptionIds): array
    {
        if ($subscriptionIds === []) {
            return [];
        }

        $orders = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereIn('renewal_for_membership_id', $subscriptionIds)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->where(function (Builder $query): void {
                $query->whereIn('payment_status', [
                    PaymentStatus::Unpaid->value,
                    PaymentStatus::Partial->value,
                ])->orWhereHas('payments', static function (Builder $paymentQuery): void {
                    $paymentQuery->withoutGlobalScope('company')
                        ->where('status', PaymentTransactionStatus::WaitingVerification->value);
                });
            })
            ->orderByDesc('id')
            ->get(['id', 'renewal_for_membership_id', 'order_number']);

        $mapped = [];

        foreach ($orders as $order) {
            $membershipId = (int) $order->renewal_for_membership_id;

            if (! array_key_exists($membershipId, $mapped)) {
                $mapped[$membershipId] = $order->order_number;
            }
        }

        return $mapped;
    }

    /**
     * Return an open renewal order number if the subscription already has an unpaid or waiting-verification order.
     *
     * @param  array<int, string>  $openOrderNumbersByMembershipId
     */
    private function resolveOpenRenewalOrderNumber(
        MemberSubscription $subscription,
        array $openOrderNumbersByMembershipId,
    ): ?string {
        $pendingOrder = $subscription->pendingRenewalOrder;

        if ($pendingOrder instanceof Order && $this->isOrderOpenForPayment($pendingOrder)) {
            return $pendingOrder->order_number;
        }

        return $openOrderNumbersByMembershipId[(int) $subscription->getKey()] ?? null;
    }

    /**
     * Format remaining visit/session quota for simulation tables without Blade-side logic.
     */
    private function formatRemainingQuota(MembershipPlan $plan, MemberSubscription $subscription): string
    {
        if (! $plan->usesVisitQuota() || $subscription->remaining_visits === null) {
            return '-';
        }

        return "{$subscription->remaining_visits} sesi";
    }

    /**
     * Estimate renewal invoice grand total with strict bcmath decimal precision and Rupiah formatting.
     */
    private function estimateRenewalAmountFormatted(MembershipPlan $plan, string $taxRate): string
    {
        $basePrice = bcadd((string) ($plan->productVariant?->selling_price ?? $plan->price), '0', self::MONEY_SCALE);
        $taxTotal = bcdiv(bcmul($basePrice, $taxRate, self::MONEY_SCALE), '100', self::MONEY_SCALE);
        $estimatedTotal = bcadd($basePrice, $taxTotal, self::MONEY_SCALE);

        return MembershipLabels::formatRupiah($estimatedTotal);
    }

    /**
     * Build a clear Indonesian explanation describing why a subscription qualifies for renewal billing.
     */
    private function buildDueReason(
        CarbonImmutable $referenceAt,
        ?CarbonImmutable $expiresAtLocal,
        bool $isDueByDate,
        bool $isDueByQuota,
        MemberSubscription $subscription,
    ): string {
        if ($isDueByDate && $expiresAtLocal !== null) {
            $daysLeft = (int) $referenceAt->startOfDay()->diffInDays($expiresAtLocal->startOfDay(), false);

            if ($daysLeft > 0) {
                return "Jatuh tempo dalam H-{$daysLeft}";
            }

            if ($daysLeft === 0) {
                return 'Jatuh tempo hari ini (H-0)';
            }

            return 'Sudah lewat jatuh tempo ('.abs($daysLeft).' hari)';
        }

        if ($isDueByQuota && $subscription->remaining_visits !== null) {
            return "Sisa kuota {$subscription->remaining_visits} sesi";
        }

        return 'Memenuhi kriteria jatuh tempo';
    }

    /**
     * Verify under pessimistic lock whether the subscription already has an unpaid, partial, or unverified renewal order.
     */
    private function hasOpenRenewalOrderLocked(MemberSubscription $lockedMembership): bool
    {
        if ($lockedMembership->pending_renewal_order_id !== null) {
            $linkedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $lockedMembership->company_id)
                ->whereKey($lockedMembership->pending_renewal_order_id)
                ->lockForUpdate()
                ->first();

            if ($linkedOrder instanceof Order && $this->isOrderOpenForPayment($linkedOrder)) {
                return true;
            }
        }

        return Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $lockedMembership->company_id)
            ->where('renewal_for_membership_id', $lockedMembership->getKey())
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->where(function (Builder $query): void {
                $query->whereIn('payment_status', [
                    PaymentStatus::Unpaid->value,
                    PaymentStatus::Partial->value,
                ])->orWhereHas('payments', static function (Builder $paymentQuery): void {
                    $paymentQuery->withoutGlobalScope('company')
                        ->where('status', PaymentTransactionStatus::WaitingVerification->value);
                });
            })
            ->lockForUpdate()
            ->exists();
    }

    /**
     * Determine whether an order is still awaiting customer settlement or manual proof verification.
     */
    private function isOrderOpenForPayment(Order $order): bool
    {
        if ($order->order_status === OrderStatus::Cancelled) {
            return false;
        }

        if (in_array($order->payment_status, [PaymentStatus::Unpaid, PaymentStatus::Partial], true)) {
            return true;
        }

        return $order->payments()
            ->withoutGlobalScope('company')
            ->where('status', PaymentTransactionStatus::WaitingVerification->value)
            ->exists();
    }

    /**
     * Resolve an existing tenant contact or create a quick contact when inline payload is supplied.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveOrCreateContact(Company $company, array $payload): Contact
    {
        $companyId = (int) $company->getKey();

        if (! empty($payload['contact_id'])) {
            $contact = Contact::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey((int) $payload['contact_id'])
                ->lockForUpdate()
                ->first();

            if (! $contact instanceof Contact) {
                throw new InvalidArgumentException('Selected contact does not belong to the active company.');
            }

            if (! $contact->is_member) {
                $contact->update(['is_member' => true]);
            }

            return $contact;
        }

        if (is_array($payload['new_contact'] ?? null)) {
            $contactPayload = $payload['new_contact'];
            $contactPayload['is_member'] = true;

            return $this->createQuickContactAction->execute($company, $contactPayload);
        }

        throw new InvalidArgumentException('A valid contact_id or new_contact payload is required.');
    }

    /**
     * Resolve a tenant-owned branch or fall back to the company's main branch.
     */
    private function resolveBranch(int $companyId, mixed $branchId): Branch
    {
        if ($branchId !== null && $branchId !== '') {
            $branch = Branch::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey((int) $branchId)
                ->first();

            if (! $branch instanceof Branch) {
                throw new InvalidArgumentException('Selected branch does not belong to the active company.');
            }

            return $branch;
        }

        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        if (! $mainBranch instanceof Branch) {
            throw new DomainException('Perusahaan belum memiliki cabang operasional.');
        }

        return $mainBranch;
    }

    /**
     * Resolve and validate tenant ownership for the selected membership plan and catalog product variant.
     *
     * @return array{0: MembershipPlan, 1: ProductVariant}
     */
    private function resolvePlanAndVariant(
        Company $company,
        ?int $productVariantId,
        ?int $membershipPlanId,
    ): array {
        $companyId = (int) $company->getKey();

        if ($productVariantId !== null) {
            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($productVariantId)
                ->first();

            if (! $variant instanceof ProductVariant) {
                throw new InvalidArgumentException('Selected product variant does not belong to the active company.');
            }

            if (! $variant->is_active) {
                throw new DomainException('Varian produk paket membership tidak aktif.');
            }

            $planQuery = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('product_variant_id', $variant->getKey())
                ->where('is_active', true);

            if ($membershipPlanId !== null) {
                $planQuery->whereKey($membershipPlanId);
            }

            $plan = $planQuery->lockForUpdate()->first();

            if (! $plan instanceof MembershipPlan) {
                throw new DomainException('Varian produk yang dipilih belum terhubung ke paket membership aktif.');
            }

            return [$plan, $variant];
        }

        if ($membershipPlanId !== null) {
            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($membershipPlanId)
                ->lockForUpdate()
                ->first();

            if (! $plan instanceof MembershipPlan) {
                throw new InvalidArgumentException('Selected membership plan does not belong to the active company.');
            }

            if (! $plan->is_active) {
                throw new DomainException('Paket membership yang dipilih sedang nonaktif.');
            }

            $variant = $this->ensurePlanProductVariant($company, $plan);

            return [$plan, $variant];
        }

        throw new InvalidArgumentException('Either product_variant_id or membership_plan_id is required.');
    }

    /**
     * Return the active ProductVariant linked to a plan, provisioning one safely when a plan has no variant yet.
     */
    private function ensurePlanProductVariant(Company $company, MembershipPlan $plan): ProductVariant
    {
        $companyId = (int) $company->getKey();

        if ($plan->product_variant_id !== null) {
            $existing = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($plan->product_variant_id)
                ->first();

            if ($existing instanceof ProductVariant) {
                if (! $existing->is_active) {
                    throw new DomainException('Varian produk untuk paket membership ini sedang nonaktif.');
                }

                return $existing;
            }
        }

        $category = Category::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'type' => CategoryType::Membership->value,
                    'name' => 'Paket Membership',
                ],
                ['parent_id' => null],
            );

        $product = Product::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'slug' => Str::slug($plan->code).'-'.$plan->getKey(),
                ],
                [
                    'category_id' => $category->getKey(),
                    'name' => $plan->name,
                    'type' => ProductType::Membership,
                    'track_stock' => false,
                    'show_on_web' => false,
                ],
            );

        $unit = $plan->plan_type === MembershipPlanType::VisitQuota
            ? ProductUnit::Visit
            : ProductUnit::Paket;

        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $companyId,
                'product_id' => $product->getKey(),
                'name' => $plan->name,
                'sku' => $this->generateUniquePlanVariantSku($companyId, $plan->code),
                'unit' => $unit,
                'cost_price' => '0.0000',
                'selling_price' => bcadd((string) $plan->price, '0', self::MONEY_SCALE),
                'is_active' => true,
            ]);

        $plan->update(['product_variant_id' => $variant->getKey()]);

        return $variant;
    }

    /**
     * Generate a tenant-unique SKU when provisioning a fallback catalog variant for a plan.
     */
    private function generateUniquePlanVariantSku(int $companyId, string $planCode): string
    {
        $base = Str::upper(Str::limit($planCode, 20, ''));
        $candidate = $base;
        $counter = 1;

        while (ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('sku', $candidate)
            ->exists()) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Generate a sequential tenant-unique member code.
     */
    private function generateUniqueMemberCode(int $companyId): string
    {
        $sequence = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->count() + 1;

        do {
            $candidate = sprintf('MBR-%05d', $sequence);
            $exists = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('member_code', $candidate)
                ->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }

    /**
     * Generate a cryptographically random unique QR token for facility check-in.
     */
    private function generateUniqueQrToken(): string
    {
        do {
            $token = bin2hex(random_bytes(24));
            $exists = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('qr_token', $token)
                ->exists();
        } while ($exists);

        return $token;
    }

    /**
     * Compose clean invoice notes combining package summary, unit label, and optional admin notes.
     */
    private function composeOrderNotes(string $headline, ?string $unitLabel, ?string $extraNotes): string
    {
        $parts = [$headline];

        if ($unitLabel !== null) {
            $parts[] = "Unit/Kelas: {$unitLabel}";
        }

        if ($extraNotes !== null) {
            $parts[] = $extraNotes;
        }

        return implode(' | ', $parts);
    }

    /**
     * Normalize optional string input to null when blank.
     */
    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
