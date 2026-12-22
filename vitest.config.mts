import {defineConfig} from 'vitest/config';

export default defineConfig({
    test: {
        environment: 'jsdom',
        include: ['tests/assets/**/*.test.ts'],
        restoreMocks: true,
    },
});
