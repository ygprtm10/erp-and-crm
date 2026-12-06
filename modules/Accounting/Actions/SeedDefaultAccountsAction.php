<?php

declare(strict_types=1);

namespace Modules\Accounting\Actions;

use App\Models\Company;
use Illuminate\Support\Collection;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\DefaultChartOfAccountsProvisioner;

/**
 * Idempotently provisions standard Indonesian UMKM Chart of Accounts for a company via DefaultChartOfAccountsProvisioner.
 */
class SeedDefaultAccountsAction
{
    /**
     * Inject the reusable Indonesian Chart of Accounts provisioner service.
     */
    public function __construct(
        private readonly DefaultChartOfAccountsProvisioner $provisioner,
    ) {}

    /**
     * Create or resolve the standard system Chart of Accounts for the given company.
     *
     * @return Collection<int, Account>
     */
    public function execute(Company $company): Collection
    {
        return $this->provisioner->provisionAndReturn($company);
    }
}
