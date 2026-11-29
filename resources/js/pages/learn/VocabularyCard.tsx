import { useState } from 'react';
import { Link, type LoaderFunctionArgs, useLoaderData, useLocation, useSearchParams } from 'react-router';
import { ApiError, api } from '../../api';
import { requireUser, useUser } from '../../auth';
import { type Card, type Language, sideField } from '../../types';
import { useGo, useTitle } from '../../ui';
import { ReportDialog } from './ReportDialog';
import { type CardStatus, statusLabels } from './Vocabulary';

interface CardData {
    card: Card & { lang1: Language; lang2: Language };
    directions: { from: Language; to: Language; status: CardStatus }[];
}

export async function loader({ request, params }: LoaderFunctionArgs) {
    requireUser(request);

    return api.get<CardData>(`/vocabulary/${params.id}`);
}

/**
 * One card of the vocabulary, read-only (SPECIFICATION.md §6.7). Both sides, starting with the
 * "from" language of the list it was opened from, the learner's status in both directions, and
 * reporting a mistake. The list passes its URL as "back".
 */
export default function VocabularyCard() {
    const { card, directions } = useLoaderData<typeof loader>();
    const user = useUser();
    const location = useLocation();
    const [params] = useSearchParams();
    const go = useGo();
    const [notice, setNotice] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [reporting, setReporting] = useState(false);
    const back = (location.state as { back?: string } | null)?.back ?? '/vocabulary';
    const here = location.pathname + location.search;

    const sides = Number(params.get('from')) === card.lang2.id ? [card.lang2, card.lang1] : [card.lang1, card.lang2];
    useTitle(sideField(card, 'word', sides[0].id) ?? 'Card');

    async function add(from: Language, to: Language) {
        setBusy(true);
        setError(null);
        try {
            const { message } = await api.post<{ message: string }>('/vocabulary/next-session', {
                ids: [card.id],
                from_lang_id: from.id,
                to_lang_id: to.id,
            });
            setNotice(null);
            // Reloads the status; "back" is kept for the link to the list.
            go(null, { notice: message, back });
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
            <p className="learn-header muted">
                <Link to={back}>← Vocabulary</Link>
            </p>
            {notice && <p className="notice study">{notice}</p>}
            {error && <p className="notice danger study">{error}</p>}

            <div className="card study">
                {sides.map((language) => {
                    const notes = sideField(card, 'notes', language.id);
                    const examples = sideField(card, 'examples', language.id);

                    return (
                        <section key={language.id} className="word-side">
                            <p className="side-language">{language.name}</p>
                            <p className="prompt" lang={language.code}>
                                {sideField(card, 'word', language.id)}
                            </p>
                            {notes && (
                                <p className="prompt-notes" lang={language.code}>
                                    {notes}
                                </p>
                            )}
                            {examples && (
                                <p className="examples" lang={language.code}>
                                    {examples}
                                </p>
                            )}
                        </section>
                    );
                })}

                <h2>Your progress</h2>
                <ul className="progress-list">
                    {directions.map(({ from, to, status }) => (
                        <li key={from.id}>
                            <span>
                                {from.name} → {to.name}: <strong className={`status-${status}`}>{statusLabels[status]}</strong>
                            </span>
                            {status === 'learning' ? (
                                <span className="muted">Comes in every session until learned.</span>
                            ) : (
                                <button type="button" className="button secondary" disabled={busy} onClick={() => add(from, to)}>
                                    Add to next session
                                </button>
                            )}
                        </li>
                    ))}
                </ul>

                <div className="buttons">
                    <button type="button" className="link-button" onClick={() => setReporting(true)}>
                        Report a mistake
                    </button>
                    {user?.role === 'admin' && (
                        // Coming back after the edit, the link to the list keeps its filters.
                        <Link to={`/admin/cards/${card.id}`} state={{ back: here, backState: { back } }}>
                            Edit card
                        </Link>
                    )}
                </div>
            </div>

            {reporting && (
                <ReportDialog
                    url={`/vocabulary/${card.id}/report`}
                    to={sides[1]}
                    languages={[sides[1], sides[0]]}
                    onSent={setNotice}
                    onClose={() => setReporting(false)}
                />
            )}
        </>
    );
}
