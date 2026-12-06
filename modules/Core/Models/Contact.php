<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\ContactType;

/**
 * Unified CRM contact model representing customers, suppliers/vendors, or both.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property ContactType $type
 * @property bool $is_customer
 * @property bool $is_vendor
 * @property bool $is_member
 * @property string|null $lead_stage
 * @property string $points_balance
 */
class Contact extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'crm_contacts';

    /**
     * Default attribute values applied to unsaved Contact instances.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'customer',
        'is_customer' => true,
        'is_vendor' => false,
        'is_member' => false,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'email',
        'phone',
        'address',
        'type',
        'is_customer',
        'is_vendor',
        'is_member',
        'lead_stage',
        'points_balance',
    ];

    /**
     * Keep ContactType enum and legacy is_customer/is_vendor flags synchronized cleanly on save.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $contact): void {
            if ($contact->isDirty('type')) {
                $resolvedType = $contact->type instanceof ContactType
                    ? $contact->type
                    : (ContactType::tryFrom((string) $contact->type) ?? ContactType::Customer);

                $contact->type = $resolvedType;
                $contact->is_customer = in_array($resolvedType, [ContactType::Customer, ContactType::Both], true);
                $contact->is_vendor = in_array($resolvedType, [ContactType::Supplier, ContactType::Both], true);

                return;
            }

            /** Derive type automatically when callers only pass legacy is_customer/is_vendor booleans. */
            if ($contact->isDirty('is_customer') || $contact->isDirty('is_vendor') || ! $contact->exists) {
                $isCustomer = (bool) $contact->is_customer;
                $isVendor = (bool) $contact->is_vendor;

                $contact->type = match (true) {
                    $isCustomer && $isVendor => ContactType::Both,
                    $isVendor => ContactType::Supplier,
                    default => ContactType::Customer,
                };
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContactType::class,
            'is_customer' => 'boolean',
            'is_vendor' => 'boolean',
            'is_member' => 'boolean',
            'points_balance' => 'decimal:2',
        ];
    }

    /**
     * Scope contacts eligible for Sales invoices, quotations, and recurring schedules.
     */
    public function scopeCustomers(Builder $query): Builder
    {
        return $query->whereIn('type', [ContactType::Customer->value, ContactType::Both->value]);
    }

    /**
     * Scope contacts eligible for Purchasing orders, purchase bills, and supplier payments.
     */
    public function scopeSuppliers(Builder $query): Builder
    {
        return $query->whereIn('type', [ContactType::Supplier->value, ContactType::Both->value]);
    }

    /**
     * Define CRM follow-up interactions logged for this contact.
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class, 'contact_id');
    }
}
