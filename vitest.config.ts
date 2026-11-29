import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

// Tests of the React app. Kept apart from vite.config.ts, which builds for Laravel.
export default defineConfig({
    plugins: [react()],
    test: {
        environment: 'jsdom',
        include: ['resources/js/**/*.test.{ts,tsx}'],
        setupFiles: ['resources/js/test/setup.ts'],
    },
});
