<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Pages\Auth;

use Filament\Actions\Action;
use Filament\Auth\Pages\Register;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Indonesian self-service account registration page for the /app tenant panel.
 */
class RegisterUserPage extends Register
{
    /**
     * Return the page title in Indonesian.
     */
    public function getTitle(): string|Htmlable
    {
        return 'Daftar Akun Gratis';
    }

    /**
     * Return the primary heading displayed above the registration form.
     */
    public function getHeading(): string|Htmlable|null
    {
        return 'Mulai Free Trial 14 Hari';
    }

    /**
     * Return the localized subheading with a direct login link for existing users.
     */
    public function getSubheading(): string|Htmlable|null
    {
        if (! filament()->hasLogin()) {
            return null;
        }

        return new HtmlString('Sudah punya akun? '.$this->loginAction->toHtml());
    }

    /**
     * Customize the login redirect link label in Indonesian.
     */
    public function loginAction(): Action
    {
        return parent::loginAction()
            ->label('Masuk di sini');
    }

    /**
     * Customize the submit button label for self-service registration.
     */
    public function getRegisterFormAction(): Action
    {
        return parent::getRegisterFormAction()
            ->label('Daftar & Verifikasi Email');
    }

    /**
     * Customize the full name field label and placeholder.
     */
    protected function getNameFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getNameFormComponent();

        return $component
            ->label('Nama Lengkap')
            ->placeholder('Contoh: Budi Santoso');
    }

    /**
     * Customize the email field label and placeholder.
     */
    protected function getEmailFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getEmailFormComponent();

        return $component
            ->label('Alamat Email')
            ->placeholder('nama@usahaanda.com');
    }

    /**
     * Customize the password field label in Indonesian.
     */
    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getPasswordFormComponent();

        return $component->label('Password');
    }

    /**
     * Customize the password confirmation field label in Indonesian.
     */
    protected function getPasswordConfirmationFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getPasswordConfirmationFormComponent();

        return $component->label('Konfirmasi Password');
    }
}

