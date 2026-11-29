import { useEffect, useRef, useState } from 'react';
import { api } from '../../api';
import type { Language } from '../../types';
import { FieldError, useApiForm } from '../../ui';

interface Props {
    /** The API endpoint, e.g. /learn/sessions/5/report. */
    url: string;
    /** Sent along with the form, e.g. the card's ID. */
    body?: Record<string, unknown>;
    /** The language of the expected answer, which the correction is written in. */
    to: Language;
    /**
     * Lets the learner choose the correction's language among these, starting with "to".
     * The choice is sent as to_lang_id. Used in the vocabulary, which has no direction (§6.7).
     */
    languages?: Language[];
    onSent: (message: string) => void;
    onClose: () => void;
}

/**
 * Report a wrong card to the admin (SPECIFICATION.md §6.3). The learner gives the correct
 * translation, a comment, or both. Escape or Cancel closes it.
 */
export function ReportDialog({ url, body, to: initialTo, languages, onSent, onClose }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [to, setTo] = useState(initialTo);
    const form = useApiForm(
        (data) =>
            api.post<{ message: string }>(url, {
                ...Object.fromEntries(data),
                ...body,
                ...(languages ? { to_lang_id: to.id } : {}),
            }),
        ({ message }) => {
            onSent(message);
            dialog.current?.close();
        },
    );

    useEffect(() => {
        dialog.current?.showModal();
        // The dialog focuses its first field, which may be the language.
        dialog.current?.querySelector<HTMLInputElement>('#correction')?.focus();
    }, []);

    // Both fields get the same message when both are empty; show it once.
    const commentError = form.errors.comment !== form.errors.correction ? form.errors.comment : undefined;

    return (
        <dialog ref={dialog} className="dialog report-dialog" onClose={onClose}>
            <form method="post" onSubmit={form.onSubmit} className="card form">
                <h1>Report a mistake</h1>
                <p className="hint">The admin gets an email with a link to this card. Give the correct translation, a comment, or both.</p>
                {form.message && <p className="notice danger">{form.message}</p>}

                {languages && (
                    <>
                        <label htmlFor="to_lang_id">Translation into</label>
                        <select
                            id="to_lang_id"
                            value={to.id}
                            onChange={(event) => setTo(languages.find((language) => language.id === Number(event.target.value)) ?? to)}
                        >
                            {languages.map((language) => (
                                <option key={language.id} value={language.id}>
                                    {language.name}
                                </option>
                            ))}
                        </select>
                        <FieldError error={form.errors.to_lang_id} />
                    </>
                )}

                <label htmlFor="correction">Correct translation ({to.name})</label>
                <input id="correction" name="correction" maxLength={255} lang={to.code} autoComplete="off" autoFocus />
                <FieldError error={form.errors.correction} />

                <label htmlFor="comment">Comment</label>
                <textarea id="comment" name="comment" rows={4} maxLength={2000} />
                <FieldError error={commentError} />

                <div className="buttons">
                    <button type="submit" className="button" disabled={form.busy}>
                        Send
                    </button>
                    <button type="button" className="link-button" onClick={() => dialog.current?.close()}>
                        Cancel
                    </button>
                </div>
            </form>
        </dialog>
    );
}
