<?php

namespace App\Support\Logos;

use GdImage;

/**
 * Turns whatever image a congregation has into one that looks right anywhere
 * in the app, in light and dark mode.
 *
 * The result is a PNG: the logo with its empty margins cut off, evenly padded,
 * on a backdrop it can be read on. Pages only have to size it, and fill any
 * space around it with the same backdrop color.
 *
 * - A badge, such as a round emblem with its own solid background, reads the
 *   same on any page, so it stays see-through around its shape.
 * - Any other logo with a transparent background goes on white, unless its outline
 *   would be lost there (white or pale lettering), then on near-black, or on
 *   gray when it has both light and dark parts.
 * - A logo on a solid color keeps that color as its backdrop.
 * - Anything else, such as a photo, is kept whole and unpadded.
 */
class LogoFinisher
{
    /** Longest side worked on. Larger images are scaled down first. */
    private const WORKING_SIZE = 1024;

    private const MAX_WIDTH = 800;

    private const MAX_HEIGHT = 320;

    /** Smaller logos are blurry on high-density screens. */
    public const MIN_SIZE = 96;

    /** GD's alpha runs from 0 (solid) to 127 (clear). */
    private const CLEAR = 127;

    private const FAINT = 118;

    private const MOSTLY_SOLID = 40;

    /** How far apart two colors' channels can be and still count as the same background. JPEGs need some room. */
    private const SAME_COLOR = 24;

    /** Share of the image's edge that must be one color for it to be the background. */
    private const SOLID_EDGE = 0.75;

    /** In order of preference. @var list<array{int, int, int}> */
    private const BACKDROPS = [[255, 255, 255], [24, 24, 27], [113, 113, 122]];

    /** The WCAG contrast ratio below which a shape's outline fades into the backdrop. */
    private const VISIBLE_CONTRAST = 1.5;

    /** Share of the outline that must be visible to accept a backdrop without trying the next. */
    private const VISIBLE_OUTLINE = 0.95;

    /** A circle covers 0.79 of its square, a shield or triangle less. */
    private const BADGE_COVERAGE = 0.6;

    private const BADGE_GAPS = 0.02;

    private const BADGE_CONTRAST = 3.0;

    /** Share of the badge that its lettering or picture must take up. */
    private const BADGE_CONTENT = 0.03;

    /** Shares of the shorter side. A visible backdrop needs more room than white, which mostly blends into the page. */
    private const PADDING_ON_WHITE = 0.1;

    private const PADDING_ON_COLOR = 0.25;

    /**
     * @throws UnusableLogo
     */
    public function finish(string $contents): FinishedLogo
    {
        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            throw new UnusableLogo(__('This image could not be read. Try saving it again as a PNG.'));
        }

        imagepalettetotruecolor($image);
        $image = $this->upright($this->fit($image, self::WORKING_SIZE, self::WORKING_SIZE), $contents);

        if ($this->hasTransparency($image)) {
            $image = $this->crop($image, fn (int $color) => ($color >> 24) < self::FAINT);
            $backdrop = $this->isBadge($image) ? null : $this->backdropFor($image);
            $padded = $backdrop !== null;
        } else {
            [$backdrop, $share] = $this->edgeColor($image);
            $padded = $share >= self::SOLID_EDGE;

            if ($padded) {
                $image = $this->crop($image, fn (int $color) => ! $this->sameColor($this->rgb($color), $backdrop));
            }
        }

        if (max(imagesx($image), imagesy($image)) < self::MIN_SIZE) {
            throw new UnusableLogo(__('This logo is too small to look sharp. Use one at least :size pixels wide or tall, not counting empty space around it.', ['size' => self::MIN_SIZE]));
        }

        return $this->compose($this->fit($image, self::MAX_WIDTH, self::MAX_HEIGHT), $backdrop, $padded);
    }

    /** Scale down to fit. Never scales up. */
    private function fit(GdImage $image, int $maxWidth, int $maxHeight): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxWidth / $width, $maxHeight / $height);

        if ($scale >= 1) {
            return $image;
        }

        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $fitted = $this->canvas($newWidth, $newHeight);
        imagecopyresampled($fitted, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $fitted;
    }

    /** Phones save photos sideways with a note on which way is up. */
    private function upright(GdImage $image, string $contents): GdImage
    {
        if (! str_starts_with($contents, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($contents));
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        // imagerotate() turns counterclockwise.
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    private function hasTransparency(GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $clear = 0;
        $enough = max(1, $width * $height * 0.001);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ((imagecolorat($image, $x, $y) >> 24) > self::MOSTLY_SOLID && ++$clear >= $enough) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Cut away the margins around the pixels that belong to the logo.
     *
     * @param  callable(int): bool  $belongs
     */
    private function crop(GdImage $image, callable $belongs): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $left = $width;
        $top = $height;
        $right = -1;
        $bottom = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($belongs((int) imagecolorat($image, $x, $y))) {
                    $left = min($left, $x);
                    $right = max($right, $x);
                    $top = min($top, $y);
                    $bottom = $y;
                }
            }
        }

        if ($right < 0) {
            throw new UnusableLogo(__('This image looks blank. Choose another file.'));
        }

        $cropped = $this->canvas($right - $left + 1, $bottom - $top + 1);
        imagecopy($cropped, $image, 0, 0, $left, $top, $right - $left + 1, $bottom - $top + 1);

        return $cropped;
    }

    /**
     * Whether the logo brings its own background: one filled shape, with no
     * gaps for the page to show through, and content that stands out from the
     * color at its rim.
     */
    private function isBadge(GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $solid = 0;
        $gaps = 0;
        $luminances = [];

        for ($y = 0; $y < $height; $y++) {
            $pending = 0;
            $started = false;

            for ($x = 0; $x < $width; $x++) {
                $color = (int) imagecolorat($image, $x, $y);

                if (($color >> 24) <= self::MOSTLY_SOLID) {
                    $solid++;
                    $gaps += $pending;
                    $pending = 0;
                    $started = true;
                    $luminances[] = $this->luminance($this->rgb($color));
                } elseif ($started) {
                    $pending++;
                }
            }
        }

        if ($solid < $width * $height * self::BADGE_COVERAGE || $gaps > $solid * self::BADGE_GAPS) {
            return false;
        }

        $rim = $this->outlineLuminances($image);
        sort($rim);
        $rimLuminance = $rim[intdiv(count($rim), 2)] ?? 1.0;
        $content = array_filter($luminances, fn (float $luminance) => $this->contrast($luminance, $rimLuminance) >= self::BADGE_CONTRAST);

        return count($content) >= $solid * self::BADGE_CONTENT;
    }

    /**
     * The first backdrop the logo's outline shows up on. Only the outline
     * matters: white inside a blue circle is fine on white.
     *
     * @return array{int, int, int}
     */
    private function backdropFor(GdImage $image): array
    {
        $outline = $this->outlineLuminances($image);
        $best = self::BACKDROPS[0];
        $bestShare = -1.0;

        foreach (self::BACKDROPS as $backdrop) {
            $behind = $this->luminance($backdrop);
            $visible = array_filter($outline, fn (float $luminance) => $this->contrast($luminance, $behind) >= self::VISIBLE_CONTRAST);
            $share = $outline === [] ? 1.0 : count($visible) / count($outline);

            if ($share >= self::VISIBLE_OUTLINE) {
                return $backdrop;
            }

            if ($share > $bestShare) {
                [$best, $bestShare] = [$backdrop, $share];
            }
        }

        return $best;
    }

    /**
     * How bright each solid pixel next to a clear one is. It looks two pixels
     * away because the pixels in between are half clear.
     *
     * @return list<float>
     */
    private function outlineLuminances(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $luminances = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = (int) imagecolorat($image, $x, $y);

                if (($color >> 24) > self::MOSTLY_SOLID) {
                    continue;
                }

                foreach ([[-2, 0], [2, 0], [0, -2], [0, 2]] as [$dx, $dy]) {
                    $nx = $x + $dx;
                    $ny = $y + $dy;

                    if ($nx < 0 || $ny < 0 || $nx >= $width || $ny >= $height || (imagecolorat($image, $nx, $ny) >> 24) >= self::FAINT) {
                        $luminances[] = $this->luminance($this->rgb($color));

                        break;
                    }
                }
            }
        }

        return $luminances;
    }

    /**
     * The most common color around the image's edge, and the share of the edge
     * that has it.
     *
     * @return array{array{int, int, int}, float}
     */
    private function edgeColor(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $edge = [];

        for ($x = 0; $x < $width; $x++) {
            $edge[] = $this->rgb((int) imagecolorat($image, $x, 0));
            $edge[] = $this->rgb((int) imagecolorat($image, $x, $height - 1));
        }

        for ($y = 0; $y < $height; $y++) {
            $edge[] = $this->rgb((int) imagecolorat($image, 0, $y));
            $edge[] = $this->rgb((int) imagecolorat($image, $width - 1, $y));
        }

        $counts = array_count_values(array_map(fn (array $rgb) => implode(',', array_map(fn (int $channel) => $channel >> 4, $rgb)), $edge));
        arsort($counts);
        $common = array_key_first($counts);
        $group = array_values(array_filter($edge, fn (array $rgb) => implode(',', array_map(fn (int $channel) => $channel >> 4, $rgb)) === $common));

        $color = [
            (int) round(array_sum(array_column($group, 0)) / count($group)),
            (int) round(array_sum(array_column($group, 1)) / count($group)),
            (int) round(array_sum(array_column($group, 2)) / count($group)),
        ];

        // Nearly white is meant to be white, and would show against the page.
        if (min($color) >= 248) {
            $color = [255, 255, 255];
        }

        $matching = array_filter($edge, fn (array $rgb) => $this->sameColor($rgb, $color));

        return [$color, count($matching) / count($edge)];
    }

    /**
     * @param  array{int, int, int}|null  $backdrop
     */
    private function compose(GdImage $image, ?array $backdrop, bool $padded): FinishedLogo
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $share = $backdrop === [255, 255, 255] ? self::PADDING_ON_WHITE : self::PADDING_ON_COLOR;
        $padding = $padded ? (int) ceil(min($width, $height) * $share) : 0;

        $canvas = $this->canvas($width + 2 * $padding, $height + 2 * $padding);

        if ($backdrop !== null) {
            imagefill($canvas, 0, 0, ($backdrop[0] << 16) | ($backdrop[1] << 8) | $backdrop[2]);
            imagealphablending($canvas, true);
            imagesavealpha($canvas, false);
        }

        imagecopy($canvas, $image, $padding, $padding, 0, 0, $width, $height);

        ob_start();
        imagepng($canvas, null, 9);
        $png = (string) ob_get_clean();

        return new FinishedLogo($png, imagesx($canvas), imagesy($canvas), $backdrop === null ? null : sprintf('#%02x%02x%02x', ...$backdrop));
    }

    /** An empty, clear image that keeps the transparency of what is copied onto it. */
    private function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));

        if ($canvas === false) {
            throw new UnusableLogo(__('This image could not be read. Try saving it again as a PNG.'));
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, self::CLEAR));

        return $canvas;
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(int $color): array
    {
        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }

    /**
     * @param  array{int, int, int}  $a
     * @param  array{int, int, int}  $b
     */
    private function sameColor(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) <= self::SAME_COLOR
            && abs($a[1] - $b[1]) <= self::SAME_COLOR
            && abs($a[2] - $b[2]) <= self::SAME_COLOR;
    }

    /**
     * WCAG relative luminance, 0 (black) to 1 (white).
     *
     * @param  array{int, int, int}  $rgb
     */
    private function luminance(array $rgb): float
    {
        [$red, $green, $blue] = array_map(function (int $channel) {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    private function contrast(float $a, float $b): float
    {
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }
}
