import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

/*
  Every file in public/build/assets has a fingerprint in its name (app-BVkwXFmm.js) that changes whenever
  the file does. So browsers may keep each one for a year without asking the server again: a new release
  has new names. Written as public/build/assets/.htaccess; build/manifest.json is outside it on purpose.
*/
function keepBuiltFilesForAYear() {
    return {
        name: 'nachal-keep-built-files',
        apply: 'build',
        generateBundle() {
            this.emitFile({
                type: 'asset',
                fileName: 'assets/.htaccess',
                source: [
                    '# Made by vite.config.js. These file names change with every release, so they never go stale.',
                    '<IfModule mod_headers.c>',
                    '    Header set Cache-Control "public, max-age=31536000, immutable"',
                    '</IfModule>',
                    '',
                ].join('\n'),
            });
        },
    };
}

export default defineConfig({
    plugins: [
        keepBuiltFilesForAYear(),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: { base: null, includeAbsolute: false },
            },
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
