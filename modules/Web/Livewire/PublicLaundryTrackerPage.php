<?php

declare(strict_types=1);

namespace Modules\Web\Livewire;

use App\Models\Company;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Services\LaundryOperationsService;

/**
 * Full-page public Livewire 4 tracker allowing customers to inspect laundry stage timelines without exposing PII.
 */
#[Layout('web::layouts.public')]
class PublicLaundryTrackerPage extends Component
{
    /**
     * Resolved tenant company ID.
     */
    public int $companyId;

    /**
     * Resolved tenant company slug.
     */
    public string $companySlug;

    /**
     * Resolved tenant company display name.
     */
    public string $companyName;

    /**
     * Order number search input.
     */
    public string $orderNumber = '';

    /**
     * Optional last 4 digits of customer phone for verification.
     */
    public string $phoneLastFour = '';

    /**
     * Privacy-safe pre-formatted laundry tracking timeline payload.
     *
     * @var array{
     *     order_number: string,
     *     order_status_label: string,
     *     payment_status_label: string,
     *     formatted_grand_total: string,
     *     estimated_ready_at: string,
     *     rack_location: string,
     *     picked_up_at: string|null,
     *     current_stage_name: string,
     *     stages: list<array{stage_name: string, started_at: string, completed_at: string|null, is_completed: bool, notes: string|null}>
     * }|null
     */
    public ?array $trackingResult = null;

    /**
     * Error message shown when an order cannot be matched.
     */
    public ?string $errorMessage = null;

    /**
     * Verify tenant laundry module entitlement on mount and auto-lookup if an orderNumber parameter is provided.
     */
    public function mount(Company $company, ?string $orderNumber = null): void
    {
        if (! $company->is_active || ! $company->hasActiveModule('laundry')) {
            throw (new ModelNotFoundException)->setModel(Company::class);
        }

        $this->companyId = (int) $company->getKey();
        $this->companySlug = $company->slug;
        $this->companyName = $company->name;

        if ($orderNumber !== null && trim($orderNumber) !== '') {
            $this->orderNumber = trim($orderNumber);
            $this->lookupOrder();
        }
    }

    /**
     * Look up the requested laundry order timeline safely via LaundryOperationsService.
     */
    public function lookupOrder(): void
    {
        $this->errorMessage = null;
        $this->trackingResult = null;

        if (trim($this->orderNumber) === '') {
            $this->errorMessage = 'Masukkan nomor nota laundry terlebih dahulu.';

            return;
        }

        try {
            $result = app(LaundryOperationsService::class)->trackPublicLaundryOrder(
                companySlug: $this->companySlug,
                orderNumber: $this->orderNumber,
                phoneLastFour: trim($this->phoneLastFour) !== '' ? trim($this->phoneLastFour) : null,
            );

            $this->trackingResult = [
                'order_number' => $result->orderNumber,
                'order_status_label' => WebLabels::orderStatusLabel($result->orderStatus),
                'payment_status_label' => WebLabels::paymentStatusLabel($result->paymentStatus),
                'formatted_grand_total' => WebLabels::formatRupiah($result->grandTotal),
                'estimated_ready_at' => $result->estimatedReadyAt?->format('d M Y H:i') ?? '-',
                'rack_location' => $result->rackLocation ?: 'Belum ditempatkan di rak',
                'picked_up_at' => $result->pickedUpAt?->format('d M Y H:i'),
                'current_stage_name' => $result->currentStageName ?? '-',
                'stages' => array_map(static fn (array $stage): array => [
                    'stage_name' => $stage['stage_name'],
                    'started_at' => $stage['started_at']?->format('d M Y H:i') ?? '-',
                    'completed_at' => $stage['completed_at']?->format('d M Y H:i'),
                    'is_completed' => $stage['completed_at'] !== null,
                    'notes' => $stage['notes'],
                ], $result->stages),
            ];
        } catch (ModelNotFoundException) {
            $this->errorMessage = 'Nota laundry tidak ditemukan atau 4 digit terakhir nomor HP tidak sesuai.';
        }
    }

    /**
     * Render the public laundry tracker view.
     */
    public function render(): \Illuminate\View\View
    {
        return view('web::livewire.public-laundry-tracker-page')
            ->layoutData([
                'title' => 'Lacak Status Laundry - '.$this->companyName,
            ]);
    }
}

