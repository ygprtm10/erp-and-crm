<?php

declare(strict_types=1);

namespace Modules\Platform\View\Components\Landing;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Stateless Blade component rendering either an uploaded CMS image or a subtle rounded gray placeholder card with upload guidance.
 */
class MediaSlot extends Component
{
    /**
     * Pre-formatted CMS media slot payload exposed without colliding with Blade's reserved $slot variable.
     *
     * @var array<string, mixed>
     */
    public readonly array $mediaSlot;

    /**
     * Pre-resolved Tailwind aspect-ratio class for consistent frame proportions.
     */
    public readonly string $aspectClass;

    /**
     * Create a new media slot component instance from a pre-formatted slot array.
     *
     * @param  array<string, mixed>  $slot
     */
    public function __construct(array $slot)
    {
        $this->mediaSlot = $slot;
        $ratio = (string) ($slot['aspect_ratio'] ?? '16:10');

        $this->aspectClass = match ($ratio) {
            '16:9' => 'aspect-video',
            '4:3' => 'aspect-[4/3]',
            '1:1' => 'aspect-square',
            default => 'aspect-[16/10]',
        };
    }

    /**
     * Render the media slot Blade view.
     */
    public function render(): View
    {
        return view('platform::components.landing.media-slot');
    }
}
