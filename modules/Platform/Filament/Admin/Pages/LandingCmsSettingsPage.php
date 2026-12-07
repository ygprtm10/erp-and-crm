<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Pages;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\SocialProofCountMode;
use Modules\Platform\Models\LandingSiteSetting;
use UnitEnum;

/**
 * Super Admin Backoffice CMS settings page managing hero copy, social proof counters, contacts, and default SEO.
 *
 * @property-read Schema $form
 */
class LandingCmsSettingsPage extends Page
{
    /**
     * Livewire form state container bound to the singleton LandingSiteSetting row.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'platform::filament.admin.pages.landing-cms-settings';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Pengaturan Website & Social Proof';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Pengaturan Website & Social Proof';

    /**
     * Restrict access strictly to Super Admin users inside the /backoffice panel.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Load the singleton LandingSiteSetting record into the Filament form state.
     */
    public function mount(): void
    {
        $settings = LandingSiteSetting::current();

        $this->form->fill([
            'brand_name' => $settings->brand_name,
            'brand_tagline_id' => $settings->brand_tagline_id,
            'brand_tagline_en' => $settings->brand_tagline_en,
            'social_proof_enabled' => (bool) $settings->social_proof_enabled,
            'social_proof_count_mode' => ($settings->social_proof_count_mode instanceof SocialProofCountMode
                ? $settings->social_proof_count_mode
                : SocialProofCountMode::Manual)->value,
            'social_proof_base_count' => (int) $settings->social_proof_base_count,
            'social_proof_prefix_id' => $settings->social_proof_prefix_id,
            'social_proof_suffix_id' => $settings->social_proof_suffix_id,
            'social_proof_prefix_en' => $settings->social_proof_prefix_en,
            'social_proof_suffix_en' => $settings->social_proof_suffix_en,
            'hero_badge_id' => $settings->hero_badge_id,
            'hero_badge_en' => $settings->hero_badge_en,
            'hero_title_id' => $settings->hero_title_id,
            'hero_title_en' => $settings->hero_title_en,
            'hero_subtitle_id' => $settings->hero_subtitle_id,
            'hero_subtitle_en' => $settings->hero_subtitle_en,
            'metric_1_value' => $settings->metric_1_value,
            'metric_1_label_id' => $settings->metric_1_label_id,
            'metric_1_label_en' => $settings->metric_1_label_en,
            'metric_2_value' => $settings->metric_2_value,
            'metric_2_label_id' => $settings->metric_2_label_id,
            'metric_2_label_en' => $settings->metric_2_label_en,
            'metric_3_value' => $settings->metric_3_value,
            'metric_3_label_id' => $settings->metric_3_label_id,
            'metric_3_label_en' => $settings->metric_3_label_en,
            'whatsapp_number' => $settings->whatsapp_number,
            'support_email' => $settings->support_email,
            'office_address' => $settings->office_address,
            'instagram_url' => $settings->instagram_url,
            'linkedin_url' => $settings->linkedin_url,
            'youtube_url' => $settings->youtube_url,
            'seo_meta_title_id' => $settings->seo_meta_title_id,
            'seo_meta_title_en' => $settings->seo_meta_title_en,
            'seo_meta_description_id' => $settings->seo_meta_description_id,
            'seo_meta_description_en' => $settings->seo_meta_description_en,
        ]);
    }

    /**
     * Bind the default schema state path for the CMS settings form.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the tabbed Filament 5 form schema covering Hero & Brand, Social Proof, and Contacts/SEO.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Pengaturan CMS Website')
                    ->tabs([
                        Tab::make('Hero & Brand')
                            ->icon(Heroicon::OutlinedSparkles)
                            ->schema([
                                Section::make('Identitas Brand')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('brand_name')
                                            ->label('Nama Brand')
                                            ->required()
                                            ->maxLength(80)
                                            ->columnSpanFull(),
                                        TextInput::make('brand_tagline_id')
                                            ->label('Tagline (Bahasa Indonesia)')
                                            ->required()
                                            ->maxLength(160),
                                        TextInput::make('brand_tagline_en')
                                            ->label('Tagline (English)')
                                            ->required()
                                            ->maxLength(160),
                                    ]),

                                Section::make('Hero Copy (Bilingual)')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('hero_badge_id')
                                            ->label('Hero Badge (ID)')
                                            ->required()
                                            ->maxLength(120),
                                        TextInput::make('hero_badge_en')
                                            ->label('Hero Badge (EN)')
                                            ->required()
                                            ->maxLength(120),
                                        TextInput::make('hero_title_id')
                                            ->label('Judul Utama Hero (ID)')
                                            ->required()
                                            ->maxLength(200),
                                        TextInput::make('hero_title_en')
                                            ->label('Hero Headline (EN)')
                                            ->required()
                                            ->maxLength(200),
                                        Textarea::make('hero_subtitle_id')
                                            ->label('Subjudul Hero (ID)')
                                            ->required()
                                            ->rows(3),
                                        Textarea::make('hero_subtitle_en')
                                            ->label('Hero Subtitle (EN)')
                                            ->required()
                                            ->rows(3),
                                    ]),

                                Section::make('3 Metrik Kunci Hero')
                                    ->columns(3)
                                    ->schema([
                                        TextInput::make('metric_1_value')
                                            ->label('Metrik 1 — Nilai')
                                            ->required()
                                            ->maxLength(40),
                                        TextInput::make('metric_1_label_id')
                                            ->label('Metrik 1 — Label (ID)')
                                            ->required()
                                            ->maxLength(120),
                                        TextInput::make('metric_1_label_en')
                                            ->label('Metrik 1 — Label (EN)')
                                            ->required()
                                            ->maxLength(120),

                                        TextInput::make('metric_2_value')
                                            ->label('Metrik 2 — Nilai')
                                            ->required()
                                            ->maxLength(40),
                                        TextInput::make('metric_2_label_id')
                                            ->label('Metrik 2 — Label (ID)')
                                            ->required()
                                            ->maxLength(120),
                                        TextInput::make('metric_2_label_en')
                                            ->label('Metrik 2 — Label (EN)')
                                            ->required()
                                            ->maxLength(120),

                                        TextInput::make('metric_3_value')
                                            ->label('Metrik 3 — Nilai')
                                            ->required()
                                            ->maxLength(40),
                                        TextInput::make('metric_3_label_id')
                                            ->label('Metrik 3 — Label (ID)')
                                            ->required()
                                            ->maxLength(120),
                                        TextInput::make('metric_3_label_en')
                                            ->label('Metrik 3 — Label (EN)')
                                            ->required()
                                            ->maxLength(120),
                                    ]),
                            ]),

                        Tab::make('Social Proof (Digunakan ...+)')
                            ->icon(Heroicon::OutlinedBuildingOffice2)
                            ->schema([
                                Section::make('Konfigurasi Counter Social Proof Ala Kledo')
                                    ->description('Tampilkan jumlah perusahaan & UMKM pengguna secara manual atau otomatis ditambah total perusahaan terdaftar di database.')
                                    ->columns(2)
                                    ->schema([
                                        Toggle::make('social_proof_enabled')
                                            ->label('Tampilkan Section Social Proof di Landing Page')
                                            ->live()
                                            ->columnSpanFull(),
                                        Radio::make('social_proof_count_mode')
                                            ->label('Mode Perhitungan Angka')
                                            ->required()
                                            ->options(SocialProofCountMode::options())
                                            ->live()
                                            ->columnSpanFull(),
                                        TextInput::make('social_proof_base_count')
                                            ->label('Angka Dasar / Manual')
                                            ->required()
                                            ->integer()
                                            ->minValue(0)
                                            ->maxValue(99999999)
                                            ->live(onBlur: true)
                                            ->helperText('Jika mode Manual: angka ini ditampilkan langsung. Jika Otomatis: angka ini + jumlah Company di database.'),
                                        Placeholder::make('live_preview_social_proof')
                                            ->label('Live Preview Teks Landing Page')
                                            ->content(fn (Get $get): string => $this->buildSocialProofPreview($get)),
                                        TextInput::make('social_proof_prefix_id')
                                            ->label('Teks Awalan (ID)')
                                            ->required()
                                            ->maxLength(80)
                                            ->live(onBlur: true),
                                        TextInput::make('social_proof_suffix_id')
                                            ->label('Teks Akhiran (ID)')
                                            ->required()
                                            ->maxLength(140)
                                            ->live(onBlur: true),
                                        TextInput::make('social_proof_prefix_en')
                                            ->label('Prefix Text (EN)')
                                            ->required()
                                            ->maxLength(80)
                                            ->live(onBlur: true),
                                        TextInput::make('social_proof_suffix_en')
                                            ->label('Suffix Text (EN)')
                                            ->required()
                                            ->maxLength(140)
                                            ->live(onBlur: true),
                                    ]),
                            ]),

                        Tab::make('Kontak, Sosmed & SEO Default')
                            ->icon(Heroicon::OutlinedPhone)
                            ->schema([
                                Section::make('Kontak & Media Sosial')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('whatsapp_number')
                                            ->label('Nomor WhatsApp Support')
                                            ->placeholder('6281234567890')
                                            ->maxLength(32)
                                            ->live(onBlur: true)
                                            ->nullable(),
                                        Placeholder::make('whatsapp_link_preview')
                                            ->label('Link Otomatis WhatsApp')
                                            ->content(fn (Get $get): string => $this->buildWhatsappPreview($get)),
                                        TextInput::make('support_email')
                                            ->label('Email Support')
                                            ->email()
                                            ->maxLength(120)
                                            ->nullable(),
                                        TextInput::make('instagram_url')
                                            ->label('URL Instagram')
                                            ->url()
                                            ->maxLength(255)
                                            ->nullable(),
                                        TextInput::make('linkedin_url')
                                            ->label('URL LinkedIn')
                                            ->url()
                                            ->maxLength(255)
                                            ->nullable(),
                                        TextInput::make('youtube_url')
                                            ->label('URL YouTube')
                                            ->url()
                                            ->maxLength(255)
                                            ->nullable(),
                                        Textarea::make('office_address')
                                            ->label('Alamat Kantor')
                                            ->rows(2)
                                            ->nullable()
                                            ->columnSpanFull(),
                                    ]),

                                Section::make('SEO Meta Default (Bilingual)')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('seo_meta_title_id')
                                            ->label('Meta Title Default (ID)')
                                            ->maxLength(160)
                                            ->nullable(),
                                        TextInput::make('seo_meta_title_en')
                                            ->label('Default Meta Title (EN)')
                                            ->maxLength(160)
                                            ->nullable(),
                                        Textarea::make('seo_meta_description_id')
                                            ->label('Meta Description Default (ID)')
                                            ->rows(3)
                                            ->nullable(),
                                        Textarea::make('seo_meta_description_en')
                                            ->label('Default Meta Description (EN)')
                                            ->rows(3)
                                            ->nullable(),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Provide header actions for viewing the live public website and saving CMS settings.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('openWebsite')
                ->label('Buka Website Publik')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->url(url('/'), shouldOpenInNewTab: true),
            Action::make('saveSettings')
                ->label('Simpan Pengaturan')
                ->icon(Heroicon::OutlinedCheck)
                ->color('primary')
                ->action(function (): void {
                    $this->save();
                }),
        ];
    }

    /**
     * Persist validated CMS settings to the singleton LandingSiteSetting row.
     */
    public function save(): void
    {
        $state = $this->form->getState();
        $settings = LandingSiteSetting::current();
        $settings->update($state);

        Notification::make()
            ->title('Pengaturan Website & Social Proof berhasil disimpan.')
            ->success()
            ->send();
    }

    /**
     * Build a real-time bilingual social proof headline preview from current form inputs.
     */
    private function buildSocialProofPreview(Get $get): string
    {
        $enabled = (bool) $get('social_proof_enabled');

        if (! $enabled) {
            return 'Nonaktif (Section Social Proof disembunyikan dari Landing Page)';
        }

        $baseCount = max(0, (int) ($get('social_proof_base_count') ?? 0));
        $mode = (string) ($get('social_proof_count_mode') ?? SocialProofCountMode::Manual->value);
        $total = $mode === SocialProofCountMode::AutoPlusBase->value
            ? $baseCount + Company::query()->count()
            : $baseCount;

        $prefixId = trim((string) ($get('social_proof_prefix_id') ?? 'Digunakan'));
        $suffixId = trim((string) ($get('social_proof_suffix_id') ?? 'Perusahaan & UMKM di Indonesia'));
        $prefixEn = trim((string) ($get('social_proof_prefix_en') ?? 'Trusted by'));
        $suffixEn = trim((string) ($get('social_proof_suffix_en') ?? 'Businesses & SMEs Across Indonesia'));

        $formattedId = number_format($total, 0, ',', '.').'+';
        $formattedEn = number_format($total, 0, '.', ',').'+';

        return "ID: {$prefixId} {$formattedId} {$suffixId} | EN: {$prefixEn} {$formattedEn} {$suffixEn}";
    }

    /**
     * Build a live wa.me link preview from the entered WhatsApp number.
     */
    private function buildWhatsappPreview(Get $get): string
    {
        $raw = (string) ($get('whatsapp_number') ?? '');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return 'Belum diatur';
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return 'https://wa.me/'.$digits;
    }
}

