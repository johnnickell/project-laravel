import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';

export default defineConfig({
    cacheDir: '../var/cache/vite',
    build: {
        emptyOutDir: true,
    },
    plugins: [
        laravel({
            input: ['src/js/workspace.tsx'],
            publicDirectory: '../public',
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
    ],
    server: {
        watch: {
            ignored: ['../storage/framework/views/**'],
        },
    },
});
