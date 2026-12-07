<?php

declare(strict_types=1);

namespace Modules\Platform\View\Components\Landing;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Stateless Blade component rendering the 4-column public footer (strictly zero /backoffice links).
 */
class Footer extends Component
{
    /**
     * Create a new footer component instance.
     *
     * @param  array<string, mixed>  $layout
     */
    public function __construct(
        public readonly array $layout,
    ) {}

    /**
     * Render the public footer view.
     */
    public function render(): View
    {
        return view('platform::components.landing.footer');
    }
}

