<?php

declare(strict_types=1);

namespace Modules\Platform\View\Components\Landing;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Stateless Blade component rendering the Kledo-style responsive navigation bar (strictly zero /backoffice links).
 */
class Navbar extends Component
{
    /**
     * Create a new navbar component instance.
     *
     * @param  array<string, mixed>  $layout
     */
    public function __construct(
        public readonly array $layout,
    ) {}

    /**
     * Render the public navbar view.
     */
    public function render(): View
    {
        return view('platform::components.landing.navbar');
    }
}

