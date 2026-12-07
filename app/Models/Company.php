<?php

declare(strict_types=1);

namespace App\Models;

use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\Voucher;
use Modules\Platform\Database\Factories\CompanyFactory;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\CompanyUser;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Platform\Services\CompanyLogoService;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\PosShift;

/**
 * Represents a tenant organization within the multi-tenant SaaS application.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $custom_domain
 * @property string|null $logo_path
 * @property bool $is_active
 * @property Carbon|null $trial_ends_at
 */
class Company extends Model implements HasAvatar, HasName
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'custom_domain',
        'logo_path',
        'is_active',
        'trial_ends_at',
    ];

    /**
     * Create a new factory instance for the Company model.
     */
    protected static function newFactory(): CompanyFactory
    {
        return CompanyFactory::new();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'trial_ends_at' => 'datetime',
        ];
    }

    /**
     * Return the display name used by Filament's tenant switcher.
     */
    public function getFilamentName(): string
    {
        return $this->name;
    }

    /**
     * Return the public avatar URL for Filament's tenant switcher when a physical company logo exists.
     */
    public function getFilamentAvatarUrl(): ?string
    {
        return app(CompanyLogoService::class)->getPublicUrl($this);
    }

    /**
     * Define the users associated with this company via the company_user pivot.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'company_user')
            ->using(CompanyUser::class)
            ->withPivot(['branch_id', 'role_id', 'role', 'is_owner', 'dashboard_preferences'])
            ->withTimestamps();
    }

    /**
     * Define the per-column settings record for this company.
     */
    public function settings(): HasOne
    {
        return $this->hasOne(CompanySetting::class);
    }

    /**
     * Define the module subscriptions assigned to this company.
     */
    public function companyModules(): HasMany
    {
        return $this->hasMany(CompanyModule::class);
    }

    /**
     * Define the SaaS subscription checkout records for this company.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(SaasSubscription::class);
    }

    /**
     * Define the manual payment methods (bank accounts & static QRIS) belonging to this company.
     */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(CompanyBankAccount::class);
    }

    /**
     * Define WhatsApp notification audit logs belonging to this company.
     */
    public function whatsappNotificationLogs(): HasMany
    {
        return $this->hasMany(WhatsAppNotificationLog::class);
    }

    /**
     * Define operational branches belonging to this company.
     */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * Define CRM contacts belonging to this company.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * Define catalog categories belonging to this company.
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Define catalog products belonging to this company.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Define promotional vouchers belonging to this company.
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * Define branch inventory stock balances belonging to this company.
     */
    public function inventoryStocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    /**
     * Define Chart of Accounts entries belonging to this company.
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * Define general ledger journals belonging to this company.
     */
    public function journals(): HasMany
    {
        return $this->hasMany(Journal::class);
    }

    /**
     * Define operational expenses belonging to this company.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Define cashier shifts belonging to this company.
     */
    public function posShifts(): HasMany
    {
        return $this->hasMany(PosShift::class);
    }

    /**
     * Define unified transaction orders belonging to this company.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Define transaction payments belonging to this company.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Determine whether this company has an active or non-expired trial subscription for the given module slug.
     */
    public function hasActiveModule(string $moduleSlug): bool
    {
        $now = now();

        return $this->companyModules()
            ->withoutGlobalScope('company')
            ->where('is_active', true)
            ->whereIn('status', [
                CompanyModuleStatus::Active->value,
                CompanyModuleStatus::Trial->value,
            ])
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->whereHas('module', function (Builder $query) use ($moduleSlug): void {
                $query->where('slug', $moduleSlug);
            })
            ->exists();
    }

    /**
     * Determine whether this company holds at least one currently active paid (non-trial) module entitlement.
     */
    public function hasActivePaidModule(): bool
    {
        $now = now();

        if ($this->relationLoaded('companyModules')) {
            return $this->companyModules->contains(static fn (CompanyModule $module): bool => $module->isCurrentlyActive() && ! $module->is_trial);
        }

        return $this->companyModules()
            ->withoutGlobalScope('company')
            ->where('is_active', true)
            ->where('is_trial', false)
            ->where('status', CompanyModuleStatus::Active->value)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->exists();
    }

    /**
     * Determine whether this company currently has an active, non-expired free trial module entitlement.
     */
    public function isOnActiveTrial(): bool
    {
        $now = now();

        if ($this->relationLoaded('companyModules')) {
            return $this->companyModules->contains(static fn (CompanyModule $module): bool => $module->isCurrentlyActive()
                && $module->is_trial
                && $module->expires_at !== null
                && $module->expires_at->greaterThan($now));
        }

        return $this->companyModules()
            ->withoutGlobalScope('company')
            ->where('is_active', true)
            ->where('is_trial', true)
            ->whereIn('status', [
                CompanyModuleStatus::Trial->value,
                CompanyModuleStatus::Active->value,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->exists();
    }

    /**
     * Calculate the rounded-up number of remaining trial days (minimum 0) using Carbon timestamps.
     */
    public function trialDaysRemaining(): int
    {
        $now = now();
        $trialEnd = $this->resolveEffectiveTrialEndDate($now);

        if (! $trialEnd instanceof Carbon) {
            return 0;
        }

        $remainingSeconds = $trialEnd->getTimestamp() - $now->getTimestamp();

        if ($remainingSeconds <= 0) {
            return 0;
        }

        return (int) ceil($remainingSeconds / 86400);
    }

    /**
     * Determine whether this company's trial period has expired and it currently holds no active paid modules.
     */
    public function hasExpiredTrial(): bool
    {
        if ($this->trial_ends_at === null || ! $this->trial_ends_at->isPast()) {
            return false;
        }

        return ! $this->hasActivePaidModule() && ! $this->isOnActiveTrial();
    }

    /**
     * Return the human-readable Indonesian subscription or trial status label for UI badges.
     */
    public function subscriptionStatusLabel(): string
    {
        if ($this->hasActivePaidModule()) {
            return 'Berbayar';
        }

        if ($this->isOnActiveTrial()) {
            return 'Trial (Sisa '.$this->trialDaysRemaining().' Hari)';
        }

        if ($this->hasExpiredTrial()) {
            return 'Trial Habis (Starter)';
        }

        return 'Starter';
    }

    /**
     * Return the semantic Filament badge color corresponding to this company's subscription or trial state.
     */
    public function subscriptionStatusColor(): string
    {
        if ($this->hasActivePaidModule()) {
            return 'success';
        }

        if ($this->isOnActiveTrial()) {
            return $this->trialDaysRemaining() <= 3 ? 'warning' : 'info';
        }

        if ($this->hasExpiredTrial()) {
            return 'danger';
        }

        return 'gray';
    }

    /**
     * Resolve the latest active trial expiration timestamp from module entitlements or the company record.
     */
    private function resolveEffectiveTrialEndDate(Carbon $now): ?Carbon
    {
        if ($this->relationLoaded('companyModules')) {
            /** @var Carbon|null $latest */
            $latest = $this->companyModules
                ->filter(static fn (CompanyModule $module): bool => $module->isCurrentlyActive()
                    && $module->is_trial
                    && $module->expires_at !== null
                    && $module->expires_at->greaterThan($now))
                ->pluck('expires_at')
                ->sortDesc()
                ->first();

            if ($latest instanceof Carbon) {
                return $latest;
            }
        } else {
            $latest = $this->companyModules()
                ->withoutGlobalScope('company')
                ->where('is_active', true)
                ->where('is_trial', true)
                ->whereIn('status', [
                    CompanyModuleStatus::Trial->value,
                    CompanyModuleStatus::Active->value,
                ])
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', $now)
                ->max('expires_at');

            if (is_string($latest) && $latest !== '') {
                return Carbon::parse($latest);
            }
        }

        if ($this->trial_ends_at instanceof Carbon && $this->trial_ends_at->greaterThan($now)) {
            return $this->trial_ends_at;
        }

        return null;
    }
}
