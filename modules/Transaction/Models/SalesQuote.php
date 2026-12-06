<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Traits\HasCompanyTags;
use Modules\Transaction\Enums\SalesQuoteStatus;

/**
 * Non-posting sales quotation header convertible into a sales invoice order without affecting stock or journals while open.
 *
 * @property int $id
 * @property int $company_id
 * @property int $branch_id
 * @property int|null $contact_id
 * @property string $quote_number
 * @property Carbon $quote_date
 * @property Carbon|null $valid_until
 * @property SalesQuoteStatus $status
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string|null $notes
 * @property string|null $terms
 * @property int|null $converted_order_id
 * @property int|null $created_by
 */
class SalesQuote extends Model
{
    use BelongsToCompany;
    use HasCompanyTags;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_sales_quotes';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'contact_id',
        'quote_number',
        'quote_date',
        'valid_until',
        'status',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'notes',
        'terms',
        'converted_order_id',
        'created_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quote_date' => 'date',
            'valid_until' => 'date',
            'status' => SalesQuoteStatus::class,
            'subtotal' => 'decimal:4',
            'discount_amount' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
        ];
    }

    /**
     * Define the branch owning this quotation.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the optional customer contact receiving this quotation.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the sales invoice order generated when this quotation was converted.
     */
    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'converted_order_id');
    }

    /**
     * Define the user who authored this quotation.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define line items quoted inside this sales quotation.
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesQuoteItem::class, 'sales_quote_id');
    }
}

