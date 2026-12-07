<?php

declare(strict_types=1);

namespace Modules\Platform\View\Components\Landing;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Stateless Blade component wrapping all public Kledo-style pages with SEO tags, dark mode, navbar, and footer.
 */
class Layout extends Component
{
    /**
     * Create a new layout component instance with pre-computed shared layout data.
     *
     * @param  array<string, mixed>  $layout
     */
    public function __construct(
        public readonly array $layout,
    ) {}

    /**
     * Render the public layout view.
     */
    public function render(): View
    {
        return view('platform::components.landing.layout');
    }
}

