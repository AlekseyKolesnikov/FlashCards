import { fireEvent, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '../../api';
import { setUser } from '../../auth';
import type { Card, Language } from '../../types';
import VocabularyCard, { loader as vocabularyCardLoader } from '../learn/VocabularyCard';
import CardPage, { loader as cardPageLoader } from './CardPage';

vi.mock('../../api', async (importOriginal) => ({
    ...(await importOriginal<typeof import('../../api')>()),
    api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));

const de: Language = { id: 1, code: 'de', name: 'German' };
const en: Language = { id: 2, code: 'en', name: 'English' };
const card: Card = {
    id: 5,
    complexity: 1,
    lang1_id: de.id,
    word1: 'der Hund',
    notes1: null,
    examples1: null,
    lang2_id: en.id,
    word2: 'dog',
    notes2: null,
    examples2: null,
};

/** A list screen that shows the URL it was opened with. */
function List() {
    const location = useLocation();

    return <p>List at {location.pathname + location.search}</p>;
}

function renderApp(start: string, state: unknown) {
    const router = createMemoryRouter(
        [
            { path: '/vocabulary', element: <List /> },
            { path: '/vocabulary/:id', loader: vocabularyCardLoader, element: <VocabularyCard /> },
            { path: '/admin/cards', element: <List /> },
            { path: '/admin/cards/:id', loader: cardPageLoader, element: <CardPage /> },
        ],
        { initialEntries: [{ pathname: start.split('?')[0], search: start.includes('?') ? `?${start.split('?')[1]}` : '', state }] },
    );
    render(<RouterProvider router={router} />);
}

beforeEach(() => {
    setUser({ id: 1, username: 'admin', email: null, role: 'admin', session_size: 20, postpone_sessions: 3 });
    vi.mocked(api.get).mockImplementation(async (path: string) => {
        const responses: Record<string, unknown> = {
            '/vocabulary/5': { card: { ...card, lang1: de, lang2: en }, directions: [{ from: de, to: en, status: 'new' }] },
            '/admin/languages': { languages: [de, en] },
            '/admin/cards/5': { card },
        };
        return responses[path] as never;
    });
    vi.mocked(api.put).mockResolvedValue({ card, message: 'The card is saved.', warning: null } as never);
});

describe('editing a card opened from the vocabulary', () => {
    const list = '/vocabulary?direction=1-2&q=hund&page=3';

    it.each(['Save', 'Cancel'])('keeps the filters of the list after %s', async (button) => {
        renderApp('/vocabulary/5?from=1', { back: list });

        fireEvent.click(await screen.findByRole('link', { name: 'Edit card' }));
        fireEvent.click(await screen.findByRole('button', { name: button }));

        const back = await screen.findByRole('link', { name: '← Vocabulary' });
        expect(back.getAttribute('href')).toBe(list);
    });
});

describe('editing a card opened from the card list', () => {
    it.each(['Save', 'Cancel'])('returns to the filtered list after %s', async (button) => {
        renderApp('/admin/cards/5', { back: '/admin/cards?q=hund&page=2' });

        fireEvent.click(await screen.findByRole('button', { name: button }));

        expect(await screen.findByText('List at /admin/cards?q=hund&page=2')).toBeTruthy();
    });
});
