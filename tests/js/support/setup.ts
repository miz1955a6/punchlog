import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';
import { resetPage } from './inertia';

afterEach(() => {
    cleanup();
    resetPage();
});
