import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/winner-message.js',
                'resources/js/staff-shell.js',
                ...['app', 'print', 'guide'].flatMap(bundle =>
                    ['css', 'js'].map(extension => `packages/tg-ui/public/${bundle}.${extension}`)
                ),
            ],
            refresh: true,
        }),
    ],
});
