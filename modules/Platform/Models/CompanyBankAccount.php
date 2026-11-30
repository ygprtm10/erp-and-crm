<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Models\Account;
use Modules\Platform\Enums\ManualPaymentMethodType;

/**
 * Stores tenant-owned manual payment receiving methods (bank transfer accounts and static QRIS) for customer payments.
 *
 * @property int $id
 * @property int $company_id
 * @property ManualPaymentMethodType $type
 * @property string $label
 * @property string|null $bank_name
 * @property string|null $account_number
 * @property string $account_holder
 * @property string|null $qris_image_path
 * @property string|null $qris_nmid
 * @property string|null $instructions
 * @property int|null $accounting_account_id
 * @property bool $is_active
 * @property bool $is_primary
 */
class CompanyBankAccount extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'company_bank_accounts';

    /**
     * Default attribute values for newly created manual payment methods.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'bank_transfer',
        'is_active' => true,
        'is_primary' => false,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'type',
        'label',
        'bank_name',
        'account_number',
        'account_holder',
        'qris_image_path',
        'qris_nmid',
        'instructions',
        'accounting_account_id',
        'is_active',
        'is_primary',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ManualPaymentMethodType::class,
            'is_active' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    /**
     * Define the optional Accounting cash/bank ledger account mapped to this receiving method.
     */
    public function accountingAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accounting_account_id');
    }
}

