<?php

declare(strict_types=1);

namespace Modules\Core\Actions;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Enums\ContactType;
use Modules\Core\Models\Contact;

/**
 * Atomically creates a tenant-scoped CRM contact (Customer, Supplier, or Both) from inline quick-create forms.
 */
class CreateQuickContactAction
{
    /**
     * Create and return a new Contact strictly bound to the specified tenant company.
     *
     * @param  array{name?: mixed, phone?: mixed, email?: mixed, notes?: mixed, address?: mixed, is_member?: mixed, type?: mixed}  $payload
     */
    public function execute(Company $company, array $payload): Contact
    {
        $name = trim((string) ($payload['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Nama kontak wajib diisi.');
        }

        $rawType = $payload['type'] ?? ContactType::Customer;
        $type = $rawType instanceof ContactType
            ? $rawType
            : (ContactType::tryFrom((string) $rawType) ?? ContactType::Customer);

        $phone = $this->nullableTrimmed($payload['phone'] ?? null);
        $email = $this->nullableTrimmed($payload['email'] ?? null);
        $notesOrAddress = $this->nullableTrimmed($payload['address'] ?? ($payload['notes'] ?? null));
        $isMember = (bool) ($payload['is_member'] ?? false);
        $companyId = (int) $company->getKey();

        return DB::transaction(function () use ($companyId, $name, $phone, $email, $notesOrAddress, $isMember, $type): Contact {
            return Contact::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $companyId,
                    'code' => $this->generateUniqueCode($companyId, $type),
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $notesOrAddress,
                    'type' => $type,
                    'is_customer' => in_array($type, [ContactType::Customer, ContactType::Both], true),
                    'is_vendor' => in_array($type, [ContactType::Supplier, ContactType::Both], true),
                    'is_member' => $isMember,
                    'lead_stage' => $type === ContactType::Supplier ? 'qualified' : 'won',
                    'points_balance' => '0.00',
                ]);
        });
    }

    /**
     * Generate a tenant-unique contact reference code prefixed by SUPP- for suppliers or CUST- otherwise.
     */
    private function generateUniqueCode(int $companyId, ContactType $type): string
    {
        $prefix = $type === ContactType::Supplier ? 'SUPP-' : 'CUST-';

        do {
            $candidate = $prefix.Str::upper(Str::random(6));
            $exists = Contact::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('code', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }

    /**
     * Normalize optional string values to null when blank.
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
