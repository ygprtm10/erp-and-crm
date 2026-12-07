<?php

declare(strict_types=1);

namespace Modules\Platform\View\Components\Landing;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Stateless Blade component rendering the slim full-width top promo announcement bar above the public navbar.
 */
class PromoAnnouncementBar extends Component
{
    /**
     * Whether at least one active announcement promo exists.
     */
    public readonly bool $hasPromos;

    /**
     * Whether multiple promos are active and require subtle prev/next switcher controls.
     */
    public readonly bool $hasMultiple;

    /**
     * Total number of active announcement promos.
     */
    public readonly int $promoCount;

    /**
     * Stable sessionStorage dismissal signature derived from active promo codes so new promos re-appear automatically.
     */
    public readonly string $dismissSignature;

    /**
     * Create a new promo announcement bar component with pre-formatted promo entries.
     *
     * @param  list<array{code: string, headline: string, valid_until_text: string|null, cta_url: string}>  $promos
     */
    public function __construct(
        public readonly array $promos = [],
        public readonly bool $showPricingCta = true,
    ) {
        $this->promoCount = count($promos);
        $this->hasPromos = $this->promoCount > 0;
        $this->hasMultiple = $this->promoCount > 1;

        $codes = array_map(static fn (array $promo): string => (string) ($promo['code'] ?? ''), $promos);
        sort($codes);
        $this->dismissSignature = implode(',', $codes);
    }

    /**
     * Render the public promo announcement bar Blade view.
     */
    public function render(): View
    {
        return view('platform::components.landing.promo-announcement-bar');
    }
}
