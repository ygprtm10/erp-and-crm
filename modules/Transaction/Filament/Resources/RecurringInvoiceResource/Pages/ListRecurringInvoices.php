<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages;

use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;
use Modules\Transaction\Services\RecurringInvoiceService;

/**
 * Lists tenant recurring invoice schedules with Dry Run simulation and batch due-invoice generation header actions.
 */
class ListRecurringInvoices extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = RecurringInvoiceResource::class;

    /**
     * Custom Filament 5 Blade view displaying the optional Dry Run simulation panel above the table.
     */
    protected string $view = 'transaction::filament.resources.recurring-invoice-resource.pages.list-recurring-invoices';

    /**
     * Pre-computed Dry Run simulation output rendered with native Filament 5 components (zero DB write).
     *
     * @var array<string, mixed>|null
     */
    public ?array $simulationResult = null;

    /**
     * Dismiss the currently visible Dry Run simulation preview panel.
     */
    public function clearSimulationResult(): void
    {
        $this->simulationResult = null;
    }

    /**
     * Expose Dry Run simulation, batch generation, and schedule creation actions in the page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('simulateDue')
                ->label('Simulasi Tagihan (Dry Run)')
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->modalHeading('Simulasi Tagihan Berulang (Dry Run)')
                ->modalDescription('Uji jadwal mana saja yang akan menerbitkan tagihan pada tanggal tertentu tanpa menyimpan ke database atau mengirim WhatsApp.')
                ->modalSubmitActionLabel('Jalankan Simulasi')
                ->schema([
                    DatePicker::make('simulation_date')
                        ->label('Tanggal Simulasi')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                ])
                ->action(function (array $data): void {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    $referenceDate = Carbon::parse((string) ($data['simulation_date'] ?? now()->toDateString()));
                    $result = app(RecurringInvoiceService::class)->simulateDueSchedulesForCompany($tenant, $referenceDate);

                    $this->simulationResult = $result;

                    Notification::make()
                        ->title("Simulasi {$result['reference_date_formatted']}: {$result['eligible_count']} jadwal akan terbit ({$result['formatted_total_estimated_amount']}).")
                        ->body('Mode Dry Run aktif — tidak ada tagihan yang disimpan ke database dan tidak ada WhatsApp yang dikirim.')
                        ->info()
                        ->send();
                }),
            Action::make('generateDueInvoices')
                ->label('Terbitkan Tagihan Jatuh Tempo')
                ->icon(Heroicon::OutlinedPlay)
                ->color('primary')
                ->outlined()
                ->modalHeading('Terbitkan Tagihan Berulang Jatuh Tempo')
                ->modalDescription('Menerbitkan Tagihan Penjualan secara idempotent untuk semua jadwal Aktif yang tanggal terbitnya <= Tanggal Referensi.')
                ->modalSubmitActionLabel('Terbitkan Sekarang')
                ->schema([
                    DatePicker::make('reference_date')
                        ->label('Tanggal Referensi')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    Toggle::make('send_whatsapp')
                        ->label('Kirim WhatsApp (Link /pay)')
                        ->default(false)
                        ->helperText('Nonaktif secara default demi keamanan uji coba. Aktifkan untuk mengirim tautan /pay via Fonnte.'),
                ])
                ->action(function (array $data): void {
                    $tenant = Filament::getTenant();
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    $referenceDate = Carbon::parse((string) ($data['reference_date'] ?? now()->toDateString()));
                    $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? false);

                    $summary = app(RecurringInvoiceService::class)->generateDueInvoicesForCompany(
                        company: $tenant,
                        referenceDate: $referenceDate,
                        actor: $actor,
                        overrideSendWhatsapp: $sendWhatsapp,
                    );

                    $this->simulationResult = null;

                    Notification::make()
                        ->title("Berhasil menerbitkan {$summary['created_count']} tagihan penjualan.")
                        ->body("Dilewati: {$summary['skipped_count']} jadwal • WhatsApp terkirim: {$summary['whatsapp_sent_count']}.")
                        ->success()
                        ->send();
                }),
            CreateAction::make(),
        ];
    }
}

