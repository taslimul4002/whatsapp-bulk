import { Link, router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Workspace } from '@/types';

type Classification = { id: number; name: string };
type Contact = { id: number; name: string; phone: string; email: string | null; company: string | null; opted_in: boolean; groups: Classification[]; tags: Classification[] };
type CustomField = { id: number; name: string; value: string | null };
type Note = { id: number; body: string; author: string | null; created_at: string };
type Props = { workspace: Workspace; contact: Contact; fields: CustomField[]; notes: { data: Note[]; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null } };

function FieldValue({ base, field }: { base: string; field: CustomField }) {
    const t = useTranslation();
    const form = useForm({ value: field.value ?? '' });
    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(`${base}/fields/${field.id}`, { preserveScroll: true });
    }
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
        <Field label={field.name} error={form.errors.value}><Input maxLength={4000} value={form.data.value} onChange={event => form.setData('value', event.target.value)} /></Field>
        <Button variant="outline" disabled={form.processing}>{t('common.save')}</Button>
    </form>;
}

function NoteForm({ base }: { base: string }) {
    const t = useTranslation();
    const form = useForm({ body: '' });
    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`${base}/notes`, { preserveScroll: true, onSuccess: () => form.reset() });
    }
    return <form onSubmit={submit} className="flex flex-col items-start gap-2">
        <Field label={t('contacts.note')} error={form.errors.body}><textarea className="min-h-24 w-full rounded-lg border border-border bg-card p-3" maxLength={4000} required value={form.data.body} onChange={event => form.setData('body', event.target.value)} /></Field>
        <Button disabled={form.processing}>{t('inbox.add_note')}</Button>
    </form>;
}

export default function ContactProfile({ workspace, contact, fields, notes }: Props) {
    const t = useTranslation();
    const base = `/workspaces/${workspace.id}/contacts/${contact.id}`;
    return <AppLayout title={t('contacts.profile')}>
        <Link className="underline" href={`/workspaces/${workspace.id}/contacts`}>{t('contacts.back')}</Link>
        <h1 className="text-2xl font-semibold">{contact.name}</h1>
        <Panel title={t('contacts.profile')}>
            <p>{t('contacts.workspace')}: {workspace.name}</p>
            <p>{t('contacts.phone')}: <span dir="ltr">{contact.phone}</span></p>
            <p>{t('contacts.email')}: {contact.email || '—'}</p>
            <p>{t('contacts.company')}: {contact.company || '—'}</p>
            <p>{t(contact.opted_in ? 'contacts.opted_in' : 'contacts.opted_out')}</p>
            <p>{t('contacts.groups')}: {contact.groups.map(item => item.name).join(', ') || '—'}</p>
            <p>{t('contacts.tags')}: {contact.tags.map(item => item.name).join(', ') || '—'}</p>
        </Panel>
        <Panel title={t('contacts.custom_fields')}>
            {!fields.length && <p className="text-sm text-muted-foreground">{t('contacts.no_fields')}</p>}
            {fields.map(field => <FieldValue key={field.id} base={base} field={field} />)}
        </Panel>
        <Panel title={t('contacts.notes')}>
            <NoteForm base={base} />
            {!notes.data.length && <p className="text-sm text-muted-foreground">{t('contacts.no_notes')}</p>}
            <ul className="divide-y divide-border">{notes.data.map(note => <li key={note.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
                <div><p className="whitespace-pre-wrap">{note.body}</p><p className="text-sm text-muted-foreground">{note.author ?? t('inbox.deleted_user')} · {note.created_at}</p></div>
                <Button variant="outline" onClick={() => { if (confirm(t('contacts.confirm_delete_note'))) router.delete(`${base}/notes/${note.id}`, { preserveScroll: true }); }}>{t('contacts.delete')}</Button>
            </li>)}</ul>
            <nav className="flex gap-3" aria-label={t('contacts.pagination')}>
                {notes.prev_page_url && <Link className="underline" href={notes.prev_page_url}>{t('contacts.previous')}</Link>}
                <span>{notes.current_page} / {notes.last_page}</span>
                {notes.next_page_url && <Link className="underline" href={notes.next_page_url}>{t('contacts.next')}</Link>}
            </nav>
        </Panel>
    </AppLayout>;
}
