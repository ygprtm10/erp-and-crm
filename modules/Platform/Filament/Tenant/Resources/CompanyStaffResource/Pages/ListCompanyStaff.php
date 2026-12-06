<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Resources\CompanyStaffResource\Pages;

use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Tenant\Resources\CompanyStaffResource;
use Modules\Platform\Services\CompanyStaffService;

/**
 * Displays the active tenant's staff list with an Owner-only modal action to onboard or attach staff members.
 */
class ListCompanyStaff extends ListRecords
{
    /**
     * The Filament resource associated with this page.
     */
    protected static string $resource = CompanyStaffResource::class;

    /**
     * Register the Add Staff header modal action backed by CompanyStaffService.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('addStaff')
                ->label('Tambah Staf')
                ->icon(Heroicon::OutlinedUserPlus)
                ->color('primary')
                ->modalHeading('Tambah Staf Perusahaan')
                ->modalDescription('Tambahkan akun staf baru atau hubungkan email akun yang sudah terdaftar ke perusahaan ini.')
                ->modalSubmitActionLabel('Simpan Staf')
                ->schema([
                    TextInput::make('name')
                        ->label('Nama Lengkap')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('email')
                        ->label('Alamat Email')
                        ->email()
                        ->required()
                        ->maxLength(255),
                    Radio::make('role')
                        ->label('Peran & Hak Akses')
                        ->required()
                        ->default(CompanyRole::Cashier->value)
                        ->options(CompanyRole::options())
                        ->descriptions(CompanyRole::descriptions()),
                    TextInput::make('password')
                        ->label('Password (Untuk Akun Baru)')
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->helperText('Wajib diisi minimal 8 karakter jika email belum terdaftar. Jika email sudah memiliki akun, password lama pengguna tidak akan diubah.'),
                ])
                ->action(function (array $data, Action $action): void {
                    $tenant = Filament::getTenant();
                    $actor = Auth::user();

                    if (! $tenant instanceof Company || ! $actor instanceof User) {
                        abort(403);
                    }

                    $role = CompanyRole::tryFrom((string) ($data['role'] ?? ''));
                    if (! $role instanceof CompanyRole) {
                        Notification::make()->title('Peran tidak valid.')->danger()->send();
                        $action->halt();
                    }

                    try {
                        $staff = app(CompanyStaffService::class)->addOrAttachStaff(
                            company: $tenant,
                            actor: $actor,
                            name: (string) ($data['name'] ?? ''),
                            email: (string) ($data['email'] ?? ''),
                            role: $role,
                            password: filled($data['password'] ?? null) ? (string) $data['password'] : null,
                        );

                        Notification::make()
                            ->title("Staf {$staff->name} berhasil ditambahkan sebagai {$role->label()}.")
                            ->success()
                            ->send();
                    } catch (ValidationException $exception) {
                        $firstError = collect($exception->errors())->flatten()->first() ?? 'Data staf tidak valid.';
                        Notification::make()->title((string) $firstError)->danger()->send();
                        $action->halt();
                    } catch (AuthorizationException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }
}

