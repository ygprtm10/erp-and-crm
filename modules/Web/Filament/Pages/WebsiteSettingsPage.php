<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Computed;
use Modules\Web\Enums\WebAccentColor;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Models\WebSite;
use UnitEnum;

/**
 * Tenant Filament page for configuring public storefront branding, publishing status, and quick public URLs.
 *
 * @property-read Schema $form
 */
class WebsiteSettingsPage extends Page
{
    use RequiresModule;

    /**
     * Livewire form state container for web_sites attributes.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'web::filament.pages.website-settings';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Pengaturan Website';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Web & Katalog';

    /**
     * Sort order inside the Web & Katalog navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Pengaturan Website & Katalog Publik';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'web';
    }

    /**
     * Load or provision the active tenant's website profile into the form state.
     */
    public function mount(): void
    {
        $site = $this->resolveCurrentWebSite();

        $this->form->fill([
            'site_title' => $site->site_title,
            'tagline' => $site->tagline,
            'about_text' => $site->about_text,
            'logo_path' => $site->logo_path,
            'hero_image_path' => $site->hero_image_path,
            'accent_color' => $site->accent_color->value,
            'whatsapp_number' => $site->whatsapp_number,
            'instagram_url' => $site->instagram_url,
            'address_display' => $site->address_display,
            'opening_hours' => $site->opening_hours,
            'meta_description' => $site->meta_description,
            'is_published' => $site->is_published,
            'enable_online_order' => $site->enable_online_order,
            'enable_whatsapp_inquiry' => $site->enable_whatsapp_inquiry,
        ]);
    }

    /**
     * Bind the default schema state path and model context.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->operation('edit')
            ->model($this->resolveCurrentWebSite())
            ->statePath('data');
    }

    /**
     * Define the public website configuration form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas & Konten Utama')
                    ->description('Atur nama situs, tagline, profil usaha, dan warna aksen tampilan publik.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('site_title')
                            ->label('Judul Website')
                            ->required()
                            ->maxLength(150),
                        Select::make('accent_color')
                            ->label('Warna Aksen Publik')
                            ->required()
                            ->options(WebLabels::accentColorOptions())
                            ->default(WebAccentColor::Slate->value),
                        TextInput::make('tagline')
                            ->label('Tagline Usaha')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Textarea::make('about_text')
                            ->label('Tentang Usaha')
                            ->rows(4)
                            ->columnSpanFull(),
                        TextInput::make('logo_path')
                            ->label('Path / URL Logo (Opsional)')
                            ->maxLength(255),
                        TextInput::make('hero_image_path')
                            ->label('Path / URL Gambar Hero (Opsional)')
                            ->maxLength(255),
                        TextInput::make('meta_description')
                            ->label('Meta Description (SEO)')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                Section::make('Kontak, Lokasi & Jam Operasional')
                    ->columns(2)
                    ->schema([
                        TextInput::make('whatsapp_number')
                            ->label('Nomor WhatsApp')
                            ->placeholder('6281234567890')
                            ->maxLength(30),
                        TextInput::make('instagram_url')
                            ->label('URL Instagram')
                            ->url()
                            ->maxLength(255),
                        TextInput::make('opening_hours')
                            ->label('Jam Operasional')
                            ->placeholder('Senin - Minggu, 08:00 - 21:00')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Textarea::make('address_display')
                            ->label('Alamat Tampil di Web')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Status Publikasi & Fitur Pemesanan')
                    ->columns(3)
                    ->schema([
                        Toggle::make('is_published')
                            ->label('Publikasikan Website (/s/{slug})')
                            ->helperText('Jika nonaktif, halaman publik mengembalikan 404.'),
                        Toggle::make('enable_online_order')
                            ->label('Aktifkan Checkout Katalog Online')
                            ->helperText('Izinkan pelanggan mengirim pesanan dari web.'),
                        Toggle::make('enable_whatsapp_inquiry')
                            ->label('Tampilkan Tombol WhatsApp')
                            ->helperText('Tampilkan tautan tanya via WhatsApp.'),
                    ])
                    ->footerActions([
                        Action::make('saveWebsiteSettings')
                            ->label('Simpan Pengaturan Website')
                            ->icon(Heroicon::OutlinedCheckCircle)
                            ->color('primary')
                            ->submit('website-settings-form'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Persist validated website settings for the active tenant.
     */
    public function save(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $state = $this->form->getState();

        WebSite::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $tenant->getKey()],
                [
                    'site_title' => trim((string) ($state['site_title'] ?? $tenant->name)),
                    'tagline' => $state['tagline'] ?? null,
                    'about_text' => $state['about_text'] ?? null,
                    'logo_path' => $state['logo_path'] ?? null,
                    'hero_image_path' => $state['hero_image_path'] ?? null,
                    'accent_color' => (string) ($state['accent_color'] ?? WebAccentColor::Slate->value),
                    'whatsapp_number' => $state['whatsapp_number'] ?? null,
                    'instagram_url' => $state['instagram_url'] ?? null,
                    'address_display' => $state['address_display'] ?? null,
                    'opening_hours' => $state['opening_hours'] ?? null,
                    'meta_description' => $state['meta_description'] ?? null,
                    'is_published' => (bool) ($state['is_published'] ?? false),
                    'enable_online_order' => (bool) ($state['enable_online_order'] ?? true),
                    'enable_whatsapp_inquiry' => (bool) ($state['enable_whatsapp_inquiry'] ?? true),
                ],
            );

        unset($this->publicUrls);

        Notification::make()
            ->title('Pengaturan website publik berhasil disimpan.')
            ->success()
            ->send();
    }

    /**
     * Prepare pre-formatted public storefront and tracking links for the active tenant.
     *
     * @return array{
     *     storefront_url: string,
     *     storefront_path: string,
     *     tracker_url: string,
     *     tracker_path: string,
     *     is_published: bool,
     *     has_laundry_module: bool
     * }
     */
    #[Computed]
    public function publicUrls(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'storefront_url' => '#',
                'storefront_path' => '-',
                'tracker_url' => '#',
                'tracker_path' => '-',
                'is_published' => false,
                'has_laundry_module' => false,
            ];
        }

        $site = $this->resolveCurrentWebSite();
        $storefrontPath = '/s/'.$tenant->slug;
        $trackerPath = '/track/'.$tenant->slug;

        return [
            'storefront_url' => url($storefrontPath),
            'storefront_path' => $storefrontPath,
            'tracker_url' => url($trackerPath),
            'tracker_path' => $trackerPath,
            'is_published' => (bool) $site->is_published,
            'has_laundry_module' => $tenant->hasActiveModule('laundry'),
        ];
    }

    /**
     * Load or initialize the active tenant's WebSite model row.
     */
    private function resolveCurrentWebSite(): WebSite
    {
        /** @var Company $tenant */
        $tenant = Filament::getTenant();

        return WebSite::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate(
                ['company_id' => $tenant->getKey()],
                [
                    'site_title' => $tenant->name,
                    'accent_color' => WebAccentColor::Slate,
                    'is_published' => false,
                    'enable_online_order' => true,
                    'enable_whatsapp_inquiry' => true,
                ],
            );
    }
}

