import { defineConfig } from 'vite';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [tailwindcss()],
    build: {
        outDir: 'public',
        emptyOutDir: true,
        copyPublicDir: false,
        rollupOptions: {
            input: {
                app: 'resources/js/app.js',
                guide: 'resources/js/guide.js',
                print: 'resources/js/print.js',
            },
            output: {
                entryFileNames: '[name].js',
                chunkFileNames: 'chunks/[name]-[hash].js',
                assetFileNames: '[name][extname]',
            },
        },
    },
});
