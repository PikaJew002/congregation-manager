import type { CongregationLogo } from '@/types';

/** Longer or taller than this, a logo is unreadable in a small square. */
const MAX_SQUARE_RATIO = 2.5;

const MAX_SIDE = 1024;
const MAX_BYTES = 1_000_000;

export const logoFitsSquare = ({ width, height }: CongregationLogo) =>
    Math.max(width / height, height / width) <= MAX_SQUARE_RATIO;

/** Too wide for a square, so it takes the place of the app's icon and name. */
export const logoIsWide = ({ width, height }: CongregationLogo) =>
    width / height > MAX_SQUARE_RATIO;

/**
 * Get a chosen file ready to upload. Small PNG, JPEG and WebP files go as they
 * are. Anything else the browser can open, SVG above all, is drawn to a PNG
 * here: a browser runs no scripts in an SVG shown as an image, so the server
 * never has to deal with one. Big images are shrunk to upload quickly.
 *
 * Throws when the browser cannot open the file.
 */
export async function prepareLogo(file: File): Promise<File> {
    const isSvg = file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);
    const image = await loadImage(isSvg ? await sizedSvg(file) : file);
    const { naturalWidth: width, naturalHeight: height } = image;

    if (
        ['image/png', 'image/jpeg', 'image/webp'].includes(file.type) &&
        file.size <= MAX_BYTES &&
        Math.max(width, height) <= MAX_SIDE
    ) {
        return file;
    }

    // JPEGs have no transparency to keep, and are much larger as PNGs.
    const type = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png';
    let blob = await draw(image, MAX_SIDE, type);

    if (blob.size > MAX_BYTES) {
        blob = await draw(image, MAX_SIDE / 2, type);
    }

    return new File([blob], type === 'image/jpeg' ? 'logo.jpg' : 'logo.png', {
        type,
    });
}

/** Browsers draw an SVG at its stated size, which is often tiny or missing. */
async function sizedSvg(file: File): Promise<Blob> {
    const svg = new DOMParser().parseFromString(
        await file.text(),
        'image/svg+xml',
    ).documentElement;

    if (svg.nodeName.toLowerCase() !== 'svg') {
        throw new Error('Not an SVG');
    }

    const box = (svg.getAttribute('viewBox') ?? '')
        .trim()
        .split(/[\s,]+/)
        .map(Number);
    let [width, height] = [box[2], box[3]];

    if (!(width > 0 && height > 0)) {
        width = parseFloat(svg.getAttribute('width') ?? '');
        height = parseFloat(svg.getAttribute('height') ?? '');

        if (!(width > 0 && height > 0)) {
            throw new Error('The SVG has no size');
        }

        svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
    }

    const scale = MAX_SIDE / Math.max(width, height);
    svg.setAttribute('width', String(width * scale));
    svg.setAttribute('height', String(height * scale));
    svg.style.removeProperty('width');
    svg.style.removeProperty('height');

    return new Blob([new XMLSerializer().serializeToString(svg)], {
        type: 'image/svg+xml',
    });
}

async function loadImage(source: Blob): Promise<HTMLImageElement> {
    const url = URL.createObjectURL(source);

    try {
        const image = new Image();
        image.src = url;
        await image.decode();

        return image;
    } finally {
        URL.revokeObjectURL(url);
    }
}

function draw(
    image: HTMLImageElement,
    maxSide: number,
    type: string,
): Promise<Blob> {
    const scale = Math.min(
        1,
        maxSide / Math.max(image.naturalWidth, image.naturalHeight),
    );
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
    canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));

    const context = canvas.getContext('2d');

    if (!context) {
        throw new Error('Cannot draw images');
    }

    context.imageSmoothingQuality = 'high';
    context.drawImage(image, 0, 0, canvas.width, canvas.height);

    return new Promise((resolve, reject) =>
        canvas.toBlob(
            (blob) =>
                blob ? resolve(blob) : reject(new Error('Cannot save image')),
            type,
            0.92,
        ),
    );
}
