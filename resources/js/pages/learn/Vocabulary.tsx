import { useEffect, useState } from 'react';
import { Link, type LoaderFunctionArgs, useLoaderData, useLocation } from 'react-router';
import { ApiError, api } from '../../api';
import { requireUser } from '../../auth';
import { CardFilters, Pagination, useListParams } from '../../components/CardListing';
import type { Language } from '../../types';
import { useGo, useTitle } from '../../ui';

/** The learner's progress for a card in one direction (SPECIFICATION.md §3). */
export type CardStatus = 'new' | 'learning' | 'learned';

export const statusLabels: Record<CardStatus, string> = {
    new: 'New',
    learning: 'Learning',
    learned: 'Learned',
};

interface VocabularyRow {
    id: number;
    from: Language;
    from_word: string;
    to: Language;
    to_word: string;
    complexity: number;
    /** Only when a direction is chosen. */
    status: CardStatus | null;
}

interface DirectionOption {
    /** "7-3": from language 7 to language 3. */
    key: string;
    label: string;
    from: Language;
    to: Language;
}

interface VocabularyList {
    cards: VocabularyRow[];
    total: number;
    page: number;
    last_page: number;
    directions: DirectionOption[];
}

export async function loader({ request }: LoaderFunctionArgs) {
    requireUser(request);

    return api.get<VocabularyList>('/vocabulary', new URL(request.url).searchParams);
}

/**
 * The vocabulary for learners (SPECIFICATION.md §6.7): read-only. With a direction chosen, the
 * learner sees their progress and can add words to their next session in it.
 */
export default function Vocabulary() {
    useTitle('Vocabulary');
    const list = useLoaderData<typeof loader>();
    const location = useLocation();
    const go = useGo();
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const { params, sort, dir, filtered, withParams, sortLink } = useListParams({ sort: 'from', dir: 'asc' }, 'direction');

    // A new page or filter starts with nothing selected.
    useEffect(() => setSelected(new Set()), [list]);
    useEffect(() => setError(null), [selected]);

    const here = location.pathname + location.search;
    const direction = list.directions.find((option) => option.key === params.get('direction')) ?? null;
    // Active cards are in every session anyway.
    const addable = list.cards.filter((card) => card.status !== 'learning');
    const allSelected = addable.length > 0 && addable.every((card) => selected.has(card.id));

    function toggle(id: number, on: boolean) {
        const next = new Set(selected);
        if (on) {
            next.add(id);
        } else {
            next.delete(id);
        }
        setSelected(next);
    }

    async function addSelected() {
        if (!direction) {
            return;
        }
        if (selected.size === 0) {
            setError('Select at least one card first.');
            return;
        }
        setBusy(true);
        try {
            const { message } = await api.post<{ message: string }>('/vocabulary/next-session', {
                ids: [...selected],
                from_lang_id: direction.from.id,
                to_lang_id: direction.to.id,
            });
            go(null, { notice: message });
            // The message is above the list, far from the button.
            window.scrollTo({ top: 0 });
        } catch (e) {
            if (!(e instanceof ApiError)) {
                throw e;
            }
            setError(Object.values(e.fieldErrors)[0] ?? e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <>
            <h1>Vocabulary</h1>
            {!direction && list.directions.length > 0 && (
                <p className="muted">Choose a direction to see your progress and add words to your next session.</p>
            )}

            <CardFilters
                scope={{ name: 'direction', label: 'Direction', all: 'All languages', options: list.directions }}
                sort={sort}
                dir={dir}
                clearTo="/vocabulary"
                filtered={filtered}
            />

            {list.cards.length === 0 ? (
                <p className="muted">{filtered ? 'No cards match these filters.' : 'There are no cards yet.'}</p>
            ) : (
                <>
                    <p className="muted">{list.total} card(s)</p>

                    <div className="table-wrap">
                        <table className="table">
                            <thead>
                                <tr>
                                    {direction && (
                                        <th className="check">
                                            <input
                                                type="checkbox"
                                                aria-label="Select all"
                                                checked={allSelected}
                                                disabled={addable.length === 0}
                                                onChange={(event) => setSelected(new Set(event.target.checked ? addable.map((card) => card.id) : []))}
                                            />
                                        </th>
                                    )}
                                    {direction ? (
                                        <>
                                            <th>{sortLink('from', direction.from.name)}</th>
                                            <th>{sortLink('to', direction.to.name)}</th>
                                        </>
                                    ) : (
                                        <>
                                            <th>Lang 1</th>
                                            <th>{sortLink('from', 'Word 1')}</th>
                                            <th>Lang 2</th>
                                            <th>{sortLink('to', 'Word 2')}</th>
                                        </>
                                    )}
                                    <th>{sortLink('complexity', 'Complexity')}</th>
                                    {direction && <th>Status</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {list.cards.map((card) => (
                                    <tr key={card.id}>
                                        {direction && (
                                            <td className="check">
                                                <input
                                                    type="checkbox"
                                                    aria-label={`Select ${card.from_word}`}
                                                    checked={selected.has(card.id)}
                                                    disabled={card.status === 'learning'}
                                                    onChange={(event) => toggle(card.id, event.target.checked)}
                                                />
                                            </td>
                                        )}
                                        {!direction && <td title={card.from.name}>{card.from.code}</td>}
                                        <td lang={card.from.code}>
                                            <Link to={`/vocabulary/${card.id}?from=${card.from.id}`} state={{ back: here }}>
                                                {card.from_word}
                                            </Link>
                                        </td>
                                        {!direction && <td title={card.to.name}>{card.to.code}</td>}
                                        <td lang={card.to.code}>{card.to_word}</td>
                                        <td>{card.complexity}</td>
                                        {card.status && <td className={`status-${card.status}`}>{statusLabels[card.status]}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {direction && (
                        <>
                            <div className="filters">
                                <button type="button" className="button secondary" disabled={busy} onClick={addSelected}>
                                    Add to next session
                                </button>
                                <span className="muted">Selected words come in your next {direction.label} session.</span>
                            </div>
                            {error && (
                                <p className="error" role="alert">
                                    {error}
                                </p>
                            )}
                        </>
                    )}

                    <Pagination page={list.page} lastPage={list.last_page} link={(page) => withParams({ page: String(page) })} />
                </>
            )}
        </>
    );
}
