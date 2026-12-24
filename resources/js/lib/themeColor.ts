type Rgb = [number, number, number];

const WHITE: Rgb = [255, 255, 255];
const INK: Rgb = [10, 10, 10];

/** The page behind the buttons and links, as in app.css. */
const PAGES = { light: WHITE, dark: INK };

/** Enough for a button to stand out from the page. Its label is always readable. */
const BUTTON_CONTRAST = 1.6;

/** WCAG AA for text. */
const TEXT_CONTRAST = 4.5;

export type ThemeShades = {
    button: string;
    buttonText: string;
    link: string;
};

export const isColor = (value: string) => /^#[0-9a-f]{6}$/i.test(value);

/**
 * A congregation's color made usable in one mode. Buttons keep the exact color
 * unless they would vanish into the page, with a black or white label,
 * whichever reads better. Links are darkened or lightened just enough to read.
 */
export function themeShades(
    color: string,
    mode: 'light' | 'dark',
): ThemeShades {
    const page = PAGES[mode];
    const base = parse(color);
    const button = shiftUntil(base, page, BUTTON_CONTRAST);

    return {
        button: format(button),
        buttonText: format(
            contrast(button, WHITE) >= contrast(button, INK) ? WHITE : INK,
        ),
        link: format(shiftUntil(base, page, TEXT_CONTRAST)),
    };
}

/** For an element with the congregation-theme class, defined in app.css. */
export function themeVariables(color: string): Record<string, string> {
    const light = themeShades(color, 'light');
    const dark = themeShades(color, 'dark');

    return {
        '--theme-button': light.button,
        '--theme-button-text': light.buttonText,
        '--theme-link': light.link,
        '--theme-button-dark': dark.button,
        '--theme-button-text-dark': dark.buttonText,
        '--theme-link-dark': dark.link,
    };
}

/** Move a color away from the page, a little at a time, until it contrasts enough. */
function shiftUntil(color: Rgb, page: Rgb, enough: number): Rgb {
    const target: Rgb = page === WHITE ? [0, 0, 0] : WHITE;

    for (let step = 0; step < 100; step++) {
        const shifted = color.map((channel, index) =>
            Math.round(channel + ((target[index] - channel) * step) / 100),
        ) as Rgb;

        if (contrast(shifted, page) >= enough) {
            return shifted;
        }
    }

    return target;
}

function parse(color: string): Rgb {
    return [1, 3, 5].map((at) => parseInt(color.slice(at, at + 2), 16)) as Rgb;
}

const format = (rgb: Rgb) =>
    `#${rgb.map((channel) => channel.toString(16).padStart(2, '0')).join('')}`;

/** WCAG relative luminance. */
function luminance(rgb: Rgb): number {
    const [red, green, blue] = rgb.map((channel) => {
        const value = channel / 255;

        return value <= 0.04045
            ? value / 12.92
            : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function contrast(a: Rgb, b: Rgb): number {
    const [low, high] = [luminance(a), luminance(b)].sort((x, y) => x - y);

    return (high + 0.05) / (low + 0.05);
}
