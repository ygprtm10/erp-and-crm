<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Models\SaasPromoCodeRedemption;
use Modules\Platform\Models\SaasSubscription;

/**
 * Validates, computes bcmath discounts, reserves quotas under pessimistic locking, and releases SaaS subscription promo codes.
 */
class SaasPromoCodeService
{
    private const MONEY_SCALE = 4;

    /**
     * Minimum payable amount required by Midtrans Snap/Core API after promo code deduction.
     */
    public const MIN_MIDTRANS_PAYABLE_AMOUNT = '1000.0000';

    /**
     * Inject SaasCatalogPricingService for consistent Rupiah currency formatting.
     */
    public function __construct(
        private readonly SaasCatalogPricingService $catalogPricingService,
    ) {}

    /**
     * Validate a raw promo code against target item, billing cycle, minimum spend, window, and quotas, then compute bcmath discount.
     *
     * @return array{
     *     valid: bool,
     *     error: string|null,
     *     promo_code_id: int|null,
     *     code: string,
     *     name: string|null,
     *     discount_amount: string,
     *     discount_formatted: string,
     *     final_amount: string,
     *     final_formatted: string,
     *     summary_label: string|null
     * }
     */
    public function validateAndCalculate(
        Company $company,
        string $rawCode,
        string $itemType,
        int $itemId,
        string $billingCycle,
        string $effectiveBaseAmount,
    ): array {
        $normalizedCode = strtoupper(trim($rawCode));
        $cleanBaseAmount = $this->normalizeDecimal($effectiveBaseAmount);

        if ($normalizedCode === '') {
            return $this->invalidResult('', $cleanBaseAmount, 'Silakan masukkan kode promo terlebih dahulu.');
        }

        $promo = SaasPromoCode::query()
            ->where('code', $normalizedCode)
            ->first();

        if (! $promo instanceof SaasPromoCode) {
            return $this->invalidResult($normalizedCode, $cleanBaseAmount, "Kode promo [{$normalizedCode}] tidak ditemukan.");
        }

        return $this->evaluatePromoForCheckout(
            promo: $promo,
            company: $company,
            itemType: strtolower(trim($itemType)),
            itemId: $itemId,
            billingCycle: strtolower(trim($billingCycle)),
            effectiveBaseAmount: $cleanBaseAmount,
        );
    }

    /**
     * Re-validate a promo code under DB::transaction() + lockForUpdate(), reserve its quota, and record redemption tied to a SUB-* invoice.
     *
     * @return array{
     *     promo_code_id: int,
     *     code: string,
     *     name: string,
     *     discount_amount: string,
     *     final_amount: string
     * }
     */
    public function reserveRedemption(
        Company $company,
        string $rawCode,
        string $itemType,
        int $itemId,
        string $billingCycle,
        string $effectiveBaseAmount,
        SaasSubscription $subscription,
        ?int $userId = null,
    ): array {
        $normalizedCode = strtoupper(trim($rawCode));
        $cleanBaseAmount = $this->normalizeDecimal($effectiveBaseAmount);

        return DB::transaction(function () use (
            $company,
            $normalizedCode,
            $itemType,
            $itemId,
            $billingCycle,
            $cleanBaseAmount,
            $subscription,
            $userId,
        ): array {
            /** Lock the promo code row to eliminate race conditions on max_total_uses and max_uses_per_company. */
            $promo = SaasPromoCode::query()
                ->where('code', $normalizedCode)
                ->lockForUpdate()
                ->first();

            if (! $promo instanceof SaasPromoCode) {
                throw new DomainException("Kode promo [{$normalizedCode}] tidak ditemukan.");
            }

            $evaluation = $this->evaluatePromoForCheckout(
                promo: $promo,
                company: $company,
                itemType: strtolower(trim($itemType)),
                itemId: $itemId,
                billingCycle: strtolower(trim($billingCycle)),
                effectiveBaseAmount: $cleanBaseAmount,
            );

            if (! $evaluation['valid']) {
                throw new DomainException($evaluation['error'] ?? 'Kode promo tidak dapat digunakan.');
            }

            SaasPromoCodeRedemption::query()->create([
                'promo_code_id' => $promo->getKey(),
                'company_id' => $company->getKey(),
                'user_id' => $userId,
                'subscription_invoice_id' => $subscription->getKey(),
                'discount_amount' => $evaluation['discount_amount'],
                'redeemed_at' => now(),
            ]);

            $promo->increment('used_count');

            return [
                'promo_code_id' => (int) $promo->getKey(),
                'code' => (string) $promo->code,
                'name' => (string) $promo->name,
                'discount_amount' => $evaluation['discount_amount'],
                'final_amount' => $evaluation['final_amount'],
            ];
        });
    }

    /**
     * Release any reserved promo code redemption when a pending subscription is cancelled, expired, or failed.
     */
    public function releaseRedemption(SaasSubscription $subscription): void
    {
        if ($subscription->promo_code_id === null) {
            return;
        }

        DB::transaction(function () use ($subscription): void {
            /** @var SaasPromoCodeRedemption|null $redemption */
            $redemption = SaasPromoCodeRedemption::query()
                ->where('subscription_invoice_id', $subscription->getKey())
                ->lockForUpdate()
                ->first();

            if (! $redemption instanceof SaasPromoCodeRedemption) {
                return;
            }

            /** @var SaasPromoCode|null $promo */
            $promo = SaasPromoCode::query()
                ->whereKey($redemption->promo_code_id)
                ->lockForUpdate()
                ->first();

            $redemption->delete();

            if ($promo instanceof SaasPromoCode && $promo->used_count > 0) {
                $promo->decrement('used_count');
            }
        });
    }

    /**
     * Evaluate all eligibility rules and compute exact bcmath discount for a loaded SaasPromoCode model.
     *
     * @return array{
     *     valid: bool,
     *     error: string|null,
     *     promo_code_id: int|null,
     *     code: string,
     *     name: string|null,
     *     discount_amount: string,
     *     discount_formatted: string,
     *     final_amount: string,
     *     final_formatted: string,
     *     summary_label: string|null
     * }
     */
    private function evaluatePromoForCheckout(
        SaasPromoCode $promo,
        Company $company,
        string $itemType,
        int $itemId,
        string $billingCycle,
        string $effectiveBaseAmount,
    ): array {
        $code = (string) $promo->code;
        $now = now();

        if (! $promo->is_active) {
            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] sudah tidak aktif.");
        }

        if ($promo->starts_at !== null && $now->lt($promo->starts_at)) {
            $startLabel = $promo->starts_at->copy()->locale('id')->translatedFormat('d M Y H:i');

            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] baru berlaku mulai {$startLabel}.");
        }

        if ($promo->ends_at !== null && $now->gt($promo->ends_at)) {
            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] telah kedaluwarsa.");
        }

        $target = $promo->applicable_target instanceof PromoApplicableTarget
            ? $promo->applicable_target
            : (PromoApplicableTarget::tryFrom((string) $promo->applicable_target) ?? PromoApplicableTarget::All);

        if ($target === PromoApplicableTarget::Bundle && $itemType !== 'bundle') {
            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] hanya berlaku untuk pembelian Paket Langganan.");
        }

        if ($target === PromoApplicableTarget::Module && $itemType !== 'module') {
            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] hanya berlaku untuk pembelian Modul Add-On.");
        }

        $allowedBundleIds = is_array($promo->applicable_bundle_ids)
            ? array_values(array_map('intval', array_filter($promo->applicable_bundle_ids, 'is_numeric')))
            : [];

        if ($allowedBundleIds !== []) {
            if ($itemType !== 'bundle' || ! in_array($itemId, $allowedBundleIds, true)) {
                return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] tidak berlaku untuk paket yang Anda pilih.");
            }
        }

        $allowedCycles = is_array($promo->applicable_cycles)
            ? array_values(array_map(static fn (mixed $v): string => strtolower(trim((string) $v)), $promo->applicable_cycles))
            : [];

        if ($allowedCycles !== [] && ! in_array($billingCycle, $allowedCycles, true)) {
            $cycleHint = in_array('yearly', $allowedCycles, true) && ! in_array('monthly', $allowedCycles, true)
                ? 'siklus Tahunan'
                : 'siklus Bulanan';

            return $this->invalidResult($code, $effectiveBaseAmount, "Kode promo [{$code}] hanya berlaku untuk {$cycleHint}.");
        }

        $minTransaction = $this->normalizeDecimal((string) $promo->min_transaction_amount);
        if (bccomp($effectiveBaseAmount, $minTransaction, self::MONEY_SCALE) < 0) {
            $minFormatted = $this->catalogPricingService->formatRupiah($minTransaction);

            return $this->invalidResult($code, $effectiveBaseAmount, "Minimal transaksi untuk kode promo [{$code}] adalah {$minFormatted}.");
        }

        if ($promo->max_total_uses !== null && $promo->used_count >= $promo->max_total_uses) {
            return $this->invalidResult($code, $effectiveBaseAmount, "Kuota penggunaan kode promo [{$code}] telah habis.");
        }

        $companyRedemptionCount = SaasPromoCodeRedemption::query()
            ->where('promo_code_id', $promo->getKey())
            ->where('company_id', $company->getKey())
            ->where(static function (Builder $query): void {
                $query->whereNull('subscription_invoice_id')
                    ->orWhereHas('subscription', static function (Builder $subQuery): void {
                        $subQuery->withoutGlobalScope('company')
                            ->whereIn('status', [
                                SubscriptionStatus::Paid->value,
                                SubscriptionStatus::Pending->value,
                            ]);
                    });
            })
            ->count();

        if ($promo->max_uses_per_company > 0 && $companyRedemptionCount >= $promo->max_uses_per_company) {
            return $this->invalidResult($code, $effectiveBaseAmount, "Perusahaan Anda sudah mencapai batas pemakaian kode promo [{$code}].");
        }

        $discountType = $promo->discount_type instanceof PromoDiscountType
            ? $promo->discount_type
            : (PromoDiscountType::tryFrom((string) $promo->discount_type) ?? PromoDiscountType::Percentage);

        $discountValue = $this->normalizeDecimal((string) $promo->discount_value);

        if ($discountType === PromoDiscountType::Percentage) {
            $ratio = bcdiv($discountValue, '100', 6);
            $discountAmount = bcmul($effectiveBaseAmount, $ratio, self::MONEY_SCALE);

            if ($promo->max_discount_amount !== null) {
                $maxDiscount = $this->normalizeDecimal((string) $promo->max_discount_amount);
                if (bccomp($maxDiscount, '0.0000', self::MONEY_SCALE) > 0 && bccomp($discountAmount, $maxDiscount, self::MONEY_SCALE) > 0) {
                    $discountAmount = $maxDiscount;
                }
            }
        } else {
            $discountAmount = $discountValue;
        }

        if (bccomp($discountAmount, '0.0000', self::MONEY_SCALE) <= 0) {
            return $this->invalidResult($code, $effectiveBaseAmount, "Nominal diskon untuk kode promo [{$code}] tidak valid.");
        }

        if (bccomp($discountAmount, $effectiveBaseAmount, self::MONEY_SCALE) > 0) {
            $discountAmount = $effectiveBaseAmount;
        }

        $finalAmount = bcsub($effectiveBaseAmount, $discountAmount, self::MONEY_SCALE);

        /** Enforce Midtrans minimum payable amount of Rp 1.000 so checkout never fails at gateway submission. */
        if (bccomp($finalAmount, self::MIN_MIDTRANS_PAYABLE_AMOUNT, self::MONEY_SCALE) < 0) {
            return $this->invalidResult(
                $code,
                $effectiveBaseAmount,
                'Nominal pembayaran akhir setelah potongan kode promo minimal Rp 1.000 agar dapat diproses melalui Midtrans.',
            );
        }

        $discountFormatted = $this->catalogPricingService->formatRupiah($discountAmount);
        $finalFormatted = $this->catalogPricingService->formatRupiah($finalAmount);

        return [
            'valid' => true,
            'error' => null,
            'promo_code_id' => (int) $promo->getKey(),
            'code' => $code,
            'name' => (string) $promo->name,
            'discount_amount' => $discountAmount,
            'discount_formatted' => $discountFormatted,
            'final_amount' => $finalAmount,
            'final_formatted' => $finalFormatted,
            'summary_label' => "Diskon Kode Promo ({$code})",
        ];
    }

    /**
     * Build a consistent invalid evaluation response array without mutating the base amount.
     *
     * @return array{
     *     valid: bool,
     *     error: string,
     *     promo_code_id: null,
     *     code: string,
     *     name: null,
     *     discount_amount: string,
     *     discount_formatted: string,
     *     final_amount: string,
     *     final_formatted: string,
     *     summary_label: null
     * }
     */
    private function invalidResult(string $code, string $baseAmount, string $message): array
    {
        return [
            'valid' => false,
            'error' => $message,
            'promo_code_id' => null,
            'code' => $code,
            'name' => null,
            'discount_amount' => '0.0000',
            'discount_formatted' => $this->catalogPricingService->formatRupiah('0.0000'),
            'final_amount' => $baseAmount,
            'final_formatted' => $this->catalogPricingService->formatRupiah($baseAmount),
            'summary_label' => null,
        ];
    }

    /**
     * Normalize any numeric input string to DECIMAL(19, 4) strictly via bcmath.
     */
    private function normalizeDecimal(string $value): string
    {
        $trimmed = trim($value);

        return is_numeric($trimmed) ? bcadd($trimmed, '0', self::MONEY_SCALE) : '0.0000';
    }
}
