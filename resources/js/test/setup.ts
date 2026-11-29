// Runs before each test file: the settings resources/views/app.blade.php gives the app.

import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

window.flashcards = {
    appName: 'FlashCards',
    landingUrl: '/',
    appPath: '/app',
    apiPath: '/api',
    cookiePath: '/',
    registrationOpen: true,
    complexity: { min: 1, max: 3, default: 1 },
    sessionSize: { min: 5, max: 50, default: 20 },
    postponeSessions: { min: 1, max: 10, default: 3 },
};

afterEach(cleanup);
