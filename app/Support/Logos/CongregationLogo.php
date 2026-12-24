<?php

namespace App\Support\Logos;

use App\Models\Team;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Keeps a congregation's finished logo on the private files disk. Anyone can
 * see one through the logos.show route, which public pages need. Each upload
 * gets a new random name, so browsers can keep a copy for good.
 */
class CongregationLogo
{
    private const DISK = 'files';

    public static function store(Team $team, FinishedLogo $logo): void
    {
        $name = Str::random(40);
        $previous = $team->logo;

        Storage::disk(self::DISK)->put(self::path($name), $logo->png);

        $team->forceFill(['logo' => [
            'name' => $name,
            'width' => $logo->width,
            'height' => $logo->height,
            'backdrop' => $logo->backdrop,
        ]])->save();

        self::forget($previous);
    }

    public static function remove(Team $team): void
    {
        $previous = $team->logo;
        $team->forceFill(['logo' => null])->save();

        self::forget($previous);
    }

    public static function contents(string $name): ?string
    {
        $disk = Storage::disk(self::DISK);

        return $disk->exists(self::path($name)) ? $disk->get(self::path($name)) : null;
    }

    /**
     * What a page needs to show the logo.
     *
     * @return array{url: string, width: int, height: int, backdrop: string|null}|null
     */
    public static function forPage(?Team $team): ?array
    {
        $logo = $team?->logo;

        return $logo === null ? null : [
            'url' => route('logos.show', ['name' => $logo['name']], false),
            'width' => $logo['width'],
            'height' => $logo['height'],
            'backdrop' => $logo['backdrop'],
        ];
    }

    /**
     * Who a public page is from.
     *
     * @return array{name: string, themeColor: string|null, logo: array{url: string, width: int, height: int, backdrop: string|null}|null}|null
     */
    public static function congregation(?Team $team): ?array
    {
        return $team === null ? null : [
            'name' => $team->name,
            'themeColor' => $team->theme_color,
            'logo' => self::forPage($team),
        ];
    }

    /**
     * A file left behind does no harm, so failing to delete it is not an error
     * for the person saving.
     *
     * @param  array{name: string, width: int, height: int, backdrop: string|null}|null  $logo
     */
    private static function forget(?array $logo): void
    {
        if ($logo !== null) {
            rescue(fn () => Storage::disk(self::DISK)->delete(self::path($logo['name'])));
        }
    }

    private static function path(string $name): string
    {
        return "logos/{$name}.png";
    }
}
