import { reactive, ref, watch } from 'vue';
import { liveQuery } from 'dexie';
import { db } from './db';

/*
  Photos chosen on this device that have not uploaded yet live in IndexedDB.
  This keeps a ready-to-show URL for each of them.
*/
const urls = reactive(new Map());
const versions = new Map();

liveQuery(() => db.photos.toArray()).subscribe({
    next(rows) {
        const seen = new Set();
        for (const { member_id: id, blob, saved_at: savedAt } of rows) {
            seen.add(id);
            if (versions.get(id) !== savedAt) {
                if (urls.has(id)) URL.revokeObjectURL(urls.get(id));
                urls.set(id, URL.createObjectURL(blob));
                versions.set(id, savedAt);
            }
        }
        for (const id of [...urls.keys()]) {
            if (!seen.has(id)) {
                URL.revokeObjectURL(urls.get(id));
                urls.delete(id);
                versions.delete(id);
            }
        }
    },
});

export function pendingPhotoUrl(memberId) {
    return urls.get(memberId) ?? null;
}

/**
 * The address to show for a photo, without a blank moment after an upload: when this device's own
 * copy (a blob: address) gives way to the server's, keep showing ours until the server's has loaded.
 */
export function useSteadySrc(getSrc) {
    const shown = ref(getSrc());
    watch(getSrc, (next) => {
        if (!next || !shown.value?.startsWith('blob:')) {
            shown.value = next;
            return;
        }
        const preload = new Image();
        preload.onload = preload.onerror = () => {
            if (getSrc() === next) shown.value = next;
        };
        preload.src = next;
    });
    return shown;
}

/**
 * Shrink a photo from the camera or gallery to a small JPEG before saving.
 * Keeps uploads quick on mobile data and saves space on the phone.
 */
export async function resizePhoto(file, max = 800) {
    const source = await decode(file);
    const width = source.width || source.naturalWidth;
    const height = source.height || source.naturalHeight;
    const scale = Math.min(1, max / Math.max(width, height));

    const canvas = document.createElement('canvas');
    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(source, 0, 0, canvas.width, canvas.height);
    source.close?.();

    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('Could not encode photo'))), 'image/jpeg', 0.85);
    });
}

/** A photo file as something a canvas can draw, turned the right way up. */
export async function decodePhoto(file) {
    return decode(file);
}

/** Pixel size of a decoded photo (ImageBitmap or <img>). */
export function photoSize(source) {
    return { width: source.width || source.naturalWidth, height: source.height || source.naturalHeight };
}

async function decode(file) {
    if ('createImageBitmap' in window) {
        try {
            return await createImageBitmap(file, { imageOrientation: 'from-image' });
        } catch {
            // Fall back to an <img> below.
        }
    }
    const url = URL.createObjectURL(file);
    try {
        const image = new Image();
        image.src = url;
        await image.decode();
        return image;
    } finally {
        URL.revokeObjectURL(url);
    }
}
