// Filters, sorting and paging shared by the admin card list and the vocabulary
// (SPECIFICATION.md §5.1, §6.7). All of them are in the URL.

import type { ReactNode } from 'react';
import { Form, Link, useLocation, useSearchParams } from 'react-router';
import { config, range } from '../config';

export interface ScopeOption {
    key: string;
    label: string;
}

/** The URL's filters, sorting and helpers to change them. */
export function useListParams(defaults: { sort: string; dir: 'asc' | 'desc' }, scopeName: string) {
    const [params] = useSearchParams();
    const sort = params.get('sort') ?? defaults.sort;
    const dir = params.get('dir') === 'asc' || params.get('dir') === 'desc' ? (params.get('dir') as 'asc' | 'desc') : defaults.dir;
    const filtered = Boolean(params.get(scopeName) || params.get('complexity') || params.get('q'));

    /** The current URL with some parameters changed; null removes one. */
    function withParams(changes: Record<string, string | null>): string {
        const next = new URLSearchParams(params);
        for (const [key, value] of Object.entries(changes)) {
            if (value === null) {
                next.delete(key);
            } else {
                next.set(key, value);
            }
        }
        return `?${next}`;
    }

    /** Header link that sorts by the column, toggling the direction when it is already sorted by it. */
    function sortLink(column: string, label: ReactNode) {
        const nextDir = sort === column && dir === 'asc' ? 'desc' : 'asc';
        const arrow = sort === column ? (dir === 'asc' ? ' ↑' : ' ↓') : '';

        return (
            <Link to={withParams({ sort: column, dir: nextDir, page: null })}>
                {label}
                {arrow}
            </Link>
        );
    }

    return { params, sort, dir, filtered, withParams, sortLink };
}

/**
 * A GET form: the filters become the URL's query, which loads the list. The first select is
 * the scope: a language pair for the admin, a direction for learners.
 */
export function CardFilters({
    scope,
    sort,
    dir,
    clearTo,
    filtered,
}: {
    scope: { name: string; label: string; all: string; options: ScopeOption[] };
    sort: string;
    dir: string;
    clearTo: string;
    filtered: boolean;
}) {
    const [params] = useSearchParams();
    const location = useLocation();

    return (
        <Form method="get" className="filters" key={location.search}>
            <select name={scope.name} aria-label={scope.label} defaultValue={params.get(scope.name) ?? ''}>
                <option value="">{scope.all}</option>
                {scope.options.map((option) => (
                    <option key={option.key} value={option.key}>
                        {option.label}
                    </option>
                ))}
            </select>
            <select name="complexity" aria-label="Complexity" defaultValue={params.get('complexity') ?? ''}>
                <option value="">Any complexity</option>
                {range(config.complexity).map((value) => (
                    <option key={value} value={value}>
                        Complexity {value}
                    </option>
                ))}
            </select>
            <input type="search" name="q" defaultValue={params.get('q') ?? ''} placeholder="Search words" aria-label="Search words" />
            <label className="filter-check">
                <input type="checkbox" name="notes" value="1" defaultChecked={params.has('notes')} /> Search notes
            </label>
            <input type="hidden" name="sort" value={sort} />
            <input type="hidden" name="dir" value={dir} />
            <button type="submit" className="button secondary">
                Filter
            </button>
            {filtered && <Link to={clearTo}>Clear</Link>}
        </Form>
    );
}

export function Pagination({ page, lastPage, link }: { page: number; lastPage: number; link: (page: number) => string }) {
    if (lastPage <= 1) {
        return null;
    }

    // First, last, and two pages around the current one.
    const pages = [...new Set([1, page - 2, page - 1, page, page + 1, page + 2, lastPage])]
        .filter((p) => p >= 1 && p <= lastPage)
        .sort((a, b) => a - b);

    return (
        <nav aria-label="Pages">
            <ul className="pagination">
                <li className={page === 1 ? 'disabled' : undefined}>
                    {page === 1 ? <span>‹</span> : <Link to={link(page - 1)} aria-label="Previous page">‹</Link>}
                </li>
                {pages.map((p, i) => (
                    <PageItem key={p} gap={i > 0 && p - pages[i - 1] > 1}>
                        <li className={p === page ? 'active' : undefined}>
                            {p === page ? <span aria-current="page">{p}</span> : <Link to={link(p)}>{p}</Link>}
                        </li>
                    </PageItem>
                ))}
                <li className={page === lastPage ? 'disabled' : undefined}>
                    {page === lastPage ? <span>›</span> : <Link to={link(page + 1)} aria-label="Next page">›</Link>}
                </li>
            </ul>
        </nav>
    );
}

function PageItem({ gap, children }: { gap: boolean; children: ReactNode }) {
    return (
        <>
            {gap && (
                <li className="disabled">
                    <span>…</span>
                </li>
            )}
            {children}
        </>
    );
}
