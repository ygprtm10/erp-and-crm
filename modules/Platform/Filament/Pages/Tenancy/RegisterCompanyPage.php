<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Pages\Tenancy;

use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Services\CompanyProvisioningService;

/**
 * Self-service tenant creation page that provisions a company, default branch, COA, and eligible 14-day trial.
 */
class RegisterCompanyPage extends RegisterTenant
{
    /**
     * Return the tenant registration label displayed in headings and menus.
     */
    public static function getLabel(): string
    {
        return 'Daftarkan Perusahaan Baru';
    }

    /**
     * Return a concise subheading explaining immediate workspace provisioning.
     */
    public function getSubheading(): string|Htmlable|null
    {
        return 'Siapkan ruang kerja usaha Anda beserta cabang utama dan Daftar Akun (COA) standar Indonesia.';
    }

    /**
     * Customize the submit action button label in Indonesian.
     */
    public function getRegisterFormAction(): Action
    {
        return parent::getRegisterFormAction()
            ->label('Buat Perusahaan & Mulai');
    }

    /**
     * Build the native Filament 5 company registration form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nama Perusahaan / Usaha')
                    ->placeholder('Contoh: Toko Berkah Mandiri')
                    ->required()
                    ->maxLength(120)
                    ->autofocus(),
                TextInput::make('phone')
                    ->label('Nomor WhatsApp / Telepon Usaha')
                    ->placeholder('Contoh: 081234567890 (Opsional)')
                    ->nullable()
                    ->maxLength(32),
                Textarea::make('address')
                    ->label('Alamat Usaha')
                    ->placeholder('Alamat singkat usaha Anda (Opsional)')
                    ->rows(2)
                    ->nullable()
                    ->maxLength(500),
                Select::make('timezone')
                    ->label('Zona Waktu')
                    ->options([
                        'Asia/Jakarta' => 'WIB — Asia/Jakarta',
                        'Asia/Makassar' => 'WITA — Asia/Makassar',
                        'Asia/Jayapura' => 'WIT — Asia/Jayapura',
                    ])
                    ->default('Asia/Jakarta')
                    ->required(),
                Placeholder::make('trial_eligibility_notice')
                    ->label('Informasi Paket Awal')
                    ->content(function (): string {
                        $user = Auth::user();
                        $hasPriorTrial = $user instanceof User
                            && app(CompanyProvisioningService::class)->hasOwnerReceivedPriorTrial($user);

                        if ($hasPriorTrial) {
                            return 'Perusahaan tambahan akan langsung aktif di Paket Starter (Gratis) lengkap dengan Cabang Pusat & COA standar Indonesia. Anda dapat mengaktifkan modul berbayar kapan saja di menu Paket & Modul Aktif.';
                        }

                        return 'Perusahaan pertama Anda otomatis mendapatkan Free Trial 14 Hari Penuh (Paket Elite — Tanpa Kartu Kredit) mencakup Akuntansi, Inventori, dan Kasir POS beserta COA standar Indonesia siap pakai.';
                    }),
            ]);
    }

    /**
     * Delegate tenant creation and full onboarding provisioning to CompanyProvisioningService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRegistration(array $data): Model
    {
        /** @var User $owner */
        $owner = Auth::user();

        /** @var Company $company */
        $company = app(CompanyProvisioningService::class)->provision($owner, $data);

        return $company;
    }
}

