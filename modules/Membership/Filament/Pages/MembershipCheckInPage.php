<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Core\Models\Branch;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Support\MembershipUiContext;
use UnitEnum;

/**
 * Frontdesk QR & member-code check-in counter page built strictly with native Filament 5 components.
 *
 * @property-read Schema $form
 */
class MembershipCheckInPage extends Page
{
    use RequiresModule {
        canAccess as protected hasRequiredModuleAccess;
    }

    /**
     * Livewire form state holding the scanned code and optional branch ID.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Pre-formatted outcome card for the most recent check-in attempt.
     *
     * @var array{
     *     success: bool,
     *     headline: string,
     *     message: string,
     *     member_name: string,
     *     member_code: string,
     *     plan_name: string,
     *     status_label: string,
     *     status_color: string,
     *     remaining_summary: string,
     *     checked_in_at: string
     * }|null
     */
    public ?array $lastCheckInResult = null;

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'membership::filament.pages.membership-check-in';

    /**
     * Preserve the stable /membership-check-in-page route slug across dynamic industry labels.
     */
    protected static ?string $slug = 'membership-check-in-page';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    /**
     * The fallback navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Meja Check-In Member';

    /**
     * The fallback navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership';

    /**
     * Sort order inside the Membership navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The fallback page title displayed in the header.
     */
    protected static ?string $title = 'Meja Check-In Member';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'membership';
    }

    /**
     * Allow access only when the membership module is active and the tenant profile supports check-in features.
     */
    public static function canAccess(): bool
    {
        if (! static::hasRequiredModuleAccess()) {
            return false;
        }

        return MembershipUiContext::showCheckInFeatures(self::resolveTenant());
    }

    /**
     * Register sidebar navigation only when the tenant has both membership access and check-in features enabled.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && parent::shouldRegisterNavigation();
    }

    /**
     * Resolve the context-aware sidebar navigation group for the active tenant.
     */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return MembershipUiContext::navigationGroup(self::resolveTenant());
    }

    /**
     * Resolve the context-aware sidebar navigation label for the active tenant.
     */
    public static function getNavigationLabel(): string
    {
        return MembershipUiContext::checkInPageNavigationLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware page title displayed in the Filament header.
     */
    public function getTitle(): string|Htmlable
    {
        return MembershipUiContext::checkInPageNavigationLabel(self::resolveTenant());
    }

    /**
     * Initialize the frontdesk check-in form with the active tenant's main branch.
     */
    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $tenant = Filament::getTenant();
        $defaultBranchId = null;

        if ($tenant instanceof Company) {
            $defaultBranchId = Branch::query()
                ->where('company_id', $tenant->getKey())
                ->orderByDesc('is_main')
                ->orderBy('id')
                ->value('id');
        }

        $this->form->fill([
            'scan_code' => '',
            'branch_id' => $defaultBranchId,
        ]);
    }

    /**
     * Bind the default schema state path to the Livewire data property.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the fast-scan QR / member code input form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Scan QR / Input Kode Member')
                    ->description('Arahkan scanner USB atau ketik token QR / kode member lalu tekan Enter.')
                    ->schema([
                        TextInput::make('scan_code')
                            ->label('Token QR atau Kode Member')
                            ->placeholder('Contoh: gym_demo_qr_member_001 atau MBR-00001')
                            ->autofocus()
                            ->required()
                            ->maxLength(100),
                        Select::make('branch_id')
                            ->label('Cabang Check-In')
                            ->nullable()
                            ->options(static function (): array {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    return [];
                                }

                                return Branch::query()
                                    ->where('company_id', $tenant->getKey())
                                    ->orderByDesc('is_main')
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                                    ->all();
                            }),
                    ])
                    ->footerActions([
                        Action::make('submitCheckIn')
                            ->label('Proses Check-In')
                            ->icon(Heroicon::OutlinedCheckCircle)
                            ->color('primary')
                            ->submit('membership-checkin-form'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Process the submitted QR token or member code and update the result card and today's list.
     */
    public function submitCheckIn(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $state = $this->form->getState();
        $rawCode = trim((string) ($state['scan_code'] ?? ''));
        $branchId = ! empty($state['branch_id']) ? (int) $state['branch_id'] : null;

        if ($rawCode === '') {
            Notification::make()
                ->title('Token QR atau kode member wajib diisi.')
                ->danger()
                ->send();

            return;
        }

        $companyId = (int) $tenant->getKey();
        $subscription = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->with(['contact', 'plan'])
            ->where('company_id', $companyId)
            ->where(static function ($query) use ($rawCode): void {
                $query->where('qr_token', $rawCode)
                    ->orWhere('member_code', $rawCode);
            })
            ->first();

        try {
            $checkInService = app(MembershipCheckInService::class);

            if ($subscription instanceof MemberSubscription && $subscription->member_code === $rawCode && $subscription->qr_token !== $rawCode) {
                $checkIn = $checkInService->checkInBySubscription(
                    subscription: $subscription,
                    method: CheckInMethod::Manual,
                    branchId: $branchId,
                    checkedInBy: Auth::id(),
                );
            } else {
                $checkIn = $checkInService->checkInByQrToken(
                    companyId: $companyId,
                    qrToken: $rawCode,
                    branchId: $branchId,
                    checkedInBy: Auth::id(),
                );
            }

            $freshSub = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->with(['contact', 'plan'])
                ->findOrFail($checkIn->subscription_id);

            $this->lastCheckInResult = [
                'success' => true,
                'headline' => 'Check-In Berhasil',
                'message' => 'Akses member terverifikasi. Selamat berolahraga!',
                'member_name' => $freshSub->contact?->name ?? '-',
                'member_code' => $freshSub->member_code,
                'plan_name' => $freshSub->plan?->name ?? '-',
                'status_label' => MembershipLabels::statusLabel($freshSub->status),
                'status_color' => MembershipLabels::statusColor($freshSub->status),
                'remaining_summary' => $this->formatRemainingSummary($freshSub),
                'checked_in_at' => $checkIn->checked_in_at->format('d M Y H:i:s'),
            ];

            Notification::make()
                ->title('Check-in berhasil: '.($freshSub->contact?->name ?? $freshSub->member_code))
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $exception) {
            $refreshedSub = $subscription instanceof MemberSubscription
                ? MemberSubscription::query()
                    ->withoutGlobalScope('company')
                    ->with(['contact', 'plan'])
                    ->find($subscription->getKey())
                : null;

            $this->lastCheckInResult = [
                'success' => false,
                'headline' => 'Check-In Ditolak',
                'message' => $exception->getMessage(),
                'member_name' => $refreshedSub?->contact?->name ?? 'Tidak Dikenal',
                'member_code' => $refreshedSub?->member_code ?? $rawCode,
                'plan_name' => $refreshedSub?->plan?->name ?? '-',
                'status_label' => $refreshedSub !== null ? MembershipLabels::statusLabel($refreshedSub->status) : 'Tidak Valid',
                'status_color' => $refreshedSub !== null ? MembershipLabels::statusColor($refreshedSub->status) : 'danger',
                'remaining_summary' => $refreshedSub !== null ? $this->formatRemainingSummary($refreshedSub) : '-',
                'checked_in_at' => now()->format('d M Y H:i:s'),
            ];

            Notification::make()
                ->title('Check-In Ditolak')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        } finally {
            $this->form->fill([
                'scan_code' => '',
                'branch_id' => $branchId,
            ]);
            unset($this->summaryMetrics, $this->todayVisits);
        }
    }

    /**
     * Process check-out for a member listed in today's visits table.
     */
    public function checkOutVisit(int $checkInId): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $checkIn = MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find($checkInId);

        if (! $checkIn instanceof MemberCheckIn) {
            Notification::make()
                ->title('Data kunjungan tidak ditemukan untuk tenant aktif.')
                ->danger()
                ->send();

            return;
        }

        try {
            app(MembershipCheckInService::class)->checkOut($checkIn);

            Notification::make()
                ->title('Check-out member berhasil dicatat.')
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()
                ->title('Gagal check-out')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        } finally {
            unset($this->summaryMetrics, $this->todayVisits);
        }
    }

    /**
     * Compute today's membership operational summary metrics for the four header fieldsets.
     *
     * @return array{
     *     today_checkins: int,
     *     active_members: int,
     *     frozen_members: int,
     *     expiring_soon: int
     * }
     */
    #[Computed]
    public function summaryMetrics(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'today_checkins' => 0,
                'active_members' => 0,
                'frozen_members' => 0,
                'expiring_soon' => 0,
            ];
        }

        $companyId = (int) $tenant->getKey();
        $now = now();

        $todayCheckins = MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereBetween('checked_in_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])
            ->count();

        $activeMembers = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('status', MembershipStatus::Active->value)
            ->count();

        $frozenMembers = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('status', MembershipStatus::Frozen->value)
            ->count();

        $expiringSoon = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('status', MembershipStatus::Active->value)
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [$now, $now->copy()->addDays(7)])
            ->count();

        return [
            'today_checkins' => $todayCheckins,
            'active_members' => $activeMembers,
            'frozen_members' => $frozenMembers,
            'expiring_soon' => $expiringSoon,
        ];
    }

    /**
     * Prepare pre-formatted check-in rows for today's facility visits table.
     *
     * @return list<array{
     *     id: int,
     *     member_code: string,
     *     member_name: string,
     *     plan_name: string,
     *     branch_name: string,
     *     method_label: string,
     *     method_color: string,
     *     checked_in_time: string,
     *     checked_out_time: string,
     *     is_in_facility: bool,
     *     visits_deducted: int
     * }>
     */
    #[Computed]
    public function todayVisits(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $now = now();

        return MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->with([
                'subscription.plan' => static fn ($query) => $query->withoutGlobalScope('company'),
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
                'branch' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->where('company_id', $tenant->getKey())
            ->whereBetween('checked_in_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])
            ->orderByDesc('checked_in_at')
            ->get()
            ->map(static function (MemberCheckIn $visit): array {
                $isInFacility = $visit->checked_out_at === null;

                return [
                    'id' => (int) $visit->getKey(),
                    'member_code' => $visit->subscription?->member_code ?? '-',
                    'member_name' => $visit->contact?->name ?? '-',
                    'plan_name' => $visit->subscription?->plan?->name ?? '-',
                    'branch_name' => $visit->branch?->name ?? '-',
                    'method_label' => MembershipLabels::checkInMethodLabel($visit->method),
                    'method_color' => MembershipLabels::checkInMethodColor($visit->method),
                    'checked_in_time' => $visit->checked_in_at->format('H:i:s'),
                    'checked_out_time' => $visit->checked_out_at?->format('H:i:s') ?? '-',
                    'is_in_facility' => $isInFacility,
                    'visits_deducted' => $visit->visits_deducted,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resolve the active Filament tenant company safely when evaluating navigation and access rules.
     */
    private static function resolveTenant(): ?Company
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? $tenant : null;
    }

    /**
     * Format remaining days and/or remaining visit quota into a single human-readable summary string.
     */
    private function formatRemainingSummary(MemberSubscription $subscription): string
    {
        $parts = [];

        if ($subscription->expires_at !== null) {
            $daysLeft = (int) max(0, ceil(now()->diffInHours($subscription->expires_at, false) / 24));
            $parts[] = "Berlaku s/d {$subscription->expires_at->format('d M Y')} ({$daysLeft} hari)";
        }

        if ($subscription->remaining_visits !== null) {
            $parts[] = "Sisa kuota: {$subscription->remaining_visits} kunjungan";
        }

        return $parts !== [] ? implode(' • ', $parts) : 'Aktif Tanpa Batas';
    }
}

