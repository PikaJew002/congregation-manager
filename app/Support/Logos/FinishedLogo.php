<?php

namespace App\Support\Logos;

readonly class FinishedLogo
{
    /**
     * @param  string  $png  The image file's bytes.
     * @param  string|null  $backdrop  The color behind the logo, as #rrggbb, or null when it has its own shape and is see-through around it.
     */
    public function __construct(
        public string $png,
        public int $width,
        public int $height,
        public ?string $backdrop,
    ) {
        //
    }
}
