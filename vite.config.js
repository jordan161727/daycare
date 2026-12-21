import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import legacySafari from './vite-plugins/legacy-safari.js';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        // Safari / iPadOS 15.4 – 16.3, on the dev server and the build alike
        // (QA B-21; docs/browser-support.md). After tailwindcss() on purpose.
        legacySafari(),
    ],
    build: {
        // JS for the same floor: syntax newer than Safari 15 is rewritten.
        // (CSS is handled by legacySafari(), not cssTarget.)
        target: ['es2020', 'safari15', 'chrome111', 'edge111', 'firefox128'],
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
