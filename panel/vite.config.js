import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// Built into public/build by scripts/package-panel.sh (npm ci, npm run build) for each release.
// Fonts are bundled (@fontsource), so the panel loads nothing from another origin. The File
// Manager and the editor have their own entries, loaded only on their pages.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/files.js', 'resources/js/editor.js', 'resources/js/import.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
