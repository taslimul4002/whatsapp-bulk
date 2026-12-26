import { Form, router } from '@inertiajs/react';
import { Pencil, Plus, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ActivityPagination, type ActivityPage } from '@/components/activity-layout';
import { Field, Input } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type TranslationEntry = { key: string; en: string | null; ar: string | null };
type Props = { translationEntries: ActivityPage<TranslationEntry>; filters: { search: string } };

function TranslationDialog({ translation, onClose }: { translation: TranslationEntry | null; onClose: () => void }) {
    const t = useTranslation();
    const dialog = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        dialog.current?.showModal();
    }, []);

    return <dialog
        ref={dialog}
        aria-labelledby="translation-dialog-title"
        onCancel={event => { event.preventDefault(); onClose(); }}
        onClick={event => { if (event.target === event.currentTarget) onClose(); }}
        className="m-auto max-h-[calc(100%-2rem)] w-[min(100%-2rem,36rem)] overflow-y-auto rounded-2xl border border-border bg-card p-0 text-foreground shadow-2xl backdrop:bg-black/40"
    >
        <div className="flex items-center justify-between gap-4 border-b border-border px-5 py-4 sm:px-6">
            <h2 id="translation-dialog-title" className="text-lg font-semibold">{t(translation ? 'translations.edit' : 'translations.create')}</h2>
            <Button type="button" variant="ghost" size="icon" aria-label={t('contacts.close_dialog')} onClick={onClose}><X size={18} /></Button>
        </div>
        <Form
            action={translation ? `/translations/${encodeURIComponent(translation.key)}` : '/translations'}
            method={translation ? 'put' : 'post'}
            onSuccess={onClose}
            className="flex flex-col gap-4 p-5 sm:p-6"
        >
            {({ errors, processing }) => <>
                <Field label={t('translations.key')} error={errors.key}>
                    <Input name={translation ? undefined : 'key'} dir="ltr" defaultValue={translation?.key ?? ''} readOnly={!!translation} required autoFocus />
                </Field>
                <Field label={t('translations.english')} error={errors.en}>
                    <Input name="en" dir="ltr" defaultValue={translation?.en ?? ''} required />
                </Field>
                <Field label={t('translations.arabic')} error={errors.ar}>
                    <Input name="ar" dir="rtl" defaultValue={translation?.ar ?? ''} required />
                </Field>
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onClose} disabled={processing}>{t('contacts.cancel')}</Button>
                    <Button type="submit" disabled={processing}>{t(translation ? 'translations.save' : 'translations.create')}</Button>
                </div>
            </>}
        </Form>
    </dialog>;
}

export default function Translations({ translationEntries, filters }: Props) {
    const t = useTranslation();
    const [search, setSearch] = useState(filters.search);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<TranslationEntry | null>(null);
    const searchRequest = useRef<{ cancel: () => void } | null>(null);

    useEffect(() => { setSearch(filters.search); }, [filters.search]);

    useEffect(() => {
        const query = search.trim();
        if (dialogOpen || query === filters.search) return;

        const timer = window.setTimeout(() => {
            let request: { cancel: () => void } | null = null;
            router.get('/translations', query ? { search: query } : {}, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onCancelToken: token => { request = token; searchRequest.current = token; },
                onFinish: () => { if (searchRequest.current === request) searchRequest.current = null; },
            });
        }, 300);

        return () => {
            window.clearTimeout(timer);
            searchRequest.current?.cancel();
        };
    }, [search, filters.search, dialogOpen]);

    return <AppLayout title={t('translations.title')}>
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 className="text-xl font-semibold tracking-tight">{t('translations.title')}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('translations.description')}</p>
            </div>
            <Button type="button" onClick={() => { setEditing(null); setDialogOpen(true); }}><Plus size={17} />{t('translations.create')}</Button>
        </div>
        <section aria-label={t('translations.list')} className="flex flex-col gap-3 rounded-2xl border border-border/80 bg-card p-4 shadow-sm">
            <div role="search" className="w-full max-w-md">
                <Input type="search" aria-label={t('translations.search')} value={search} onChange={event => { searchRequest.current?.cancel(); setSearch(event.target.value); }} placeholder={t('translations.search')} />
            </div>
            <div className="overflow-x-auto rounded-xl border border-border">
                <table className="w-full min-w-[700px] border-collapse text-sm">
                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                        <tr>
                            <th scope="col" dir="ltr" className="px-4 py-3 text-start font-medium">{t('translations.key')}</th>
                            <th scope="col" dir="ltr" className="px-4 py-3 text-start font-medium">{t('translations.english')}</th>
                            <th scope="col" dir="rtl" className="px-4 py-3 text-start font-medium">{t('translations.arabic')}</th>
                            <th scope="col" className="px-4 py-3 text-start font-medium">{t('contacts.actions')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                        {translationEntries.data.map(translation => <tr key={translation.key} className="hover:bg-muted/20">
                            <td dir="ltr" className="break-all px-4 py-3 text-start font-mono text-xs text-muted-foreground">{translation.key}</td>
                            <td dir="ltr" className="break-words px-4 py-3 text-start">{translation.en || '—'}</td>
                            <td dir="rtl" className="break-words px-4 py-3 text-start">{translation.ar || '—'}</td>
                            <td className="px-4 py-3">
                                <Button type="button" variant="outline" size="icon" aria-label={`${t('translations.edit')}: ${translation.key}`} title={t('translations.edit')} onClick={() => { setEditing(translation); setDialogOpen(true); }}><Pencil size={16} aria-hidden="true" /></Button>
                            </td>
                        </tr>)}
                        {translationEntries.data.length === 0 && <tr><td colSpan={4} className="px-4 py-6 text-center text-muted-foreground">{t(filters.search ? 'translations.no_results' : 'translations.empty')}</td></tr>}
                    </tbody>
                </table>
                <ActivityPagination page={translationEntries} />
            </div>
        </section>
        {dialogOpen && <TranslationDialog translation={editing} onClose={() => setDialogOpen(false)} />}
    </AppLayout>;
}
