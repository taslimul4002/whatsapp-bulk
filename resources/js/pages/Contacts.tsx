import { Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Workspace } from '@/types';

type Classification = { id: number; name: string };
type Contact = { id: number; name: string; phone: string; email: string | null; company: string | null; opted_in: boolean; groups: Classification[]; tags: Classification[] };
type Page<T> = { data: T[]; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null };
type Props = { workspaces: Workspace[]; workspace: Workspace | null; contacts: Page<Contact> | null; groups: Classification[]; tags: Classification[]; fields: Classification[]; filters: { search: string; tag: string } };

function ContactForm({ workspace, contact, groups, tags, onCancel }: { workspace: Workspace; contact: Contact | null; groups: Classification[]; tags: Classification[]; onCancel: () => void }) {
    const t = useTranslation();
    const form = useForm({
        name: contact?.name ?? '', phone: contact?.phone ?? '', email: contact?.email ?? '', company: contact?.company ?? '',
        opted_in: contact?.opted_in ?? false, groups: contact?.groups.map(item => item.id) ?? [],
        tags: contact?.tags.map(item => item.id) ?? [],
    });
    const base = `/workspaces/${workspace.id}/contacts`;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); onCancel(); } };
        if (contact) form.put(`${base}/${contact.id}`, options);
        else form.post(base, options);
    }
    return <form onSubmit={submit} className="flex flex-col gap-4">
        <Field label={t('contacts.name')} error={form.errors.name}><Input value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Field label={t('contacts.phone')} error={form.errors.phone}><Input value={form.data.phone} onChange={event => form.setData('phone', event.target.value)} placeholder="+966501234567" required /></Field>
        <Field label={t('contacts.email')} error={form.errors.email}><Input type="email" value={form.data.email} onChange={event => form.setData('email', event.target.value)} /></Field>
        <Field label={t('contacts.company')} error={form.errors.company}><Input maxLength={255} value={form.data.company} onChange={event => form.setData('company', event.target.value)} /></Field>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.opted_in} onChange={event => form.setData('opted_in', event.target.checked)} />{t('contacts.opted_in')}</label>
        {form.errors.opted_in && <p role="alert" className="text-sm text-red-600">{t(form.errors.opted_in)}</p>}
        {(['groups', 'tags'] as const).map(kind => <fieldset key={kind} className="flex flex-wrap gap-3">
            <legend className="mb-2 text-sm font-medium">{t(`contacts.${kind}`)}</legend>
            {(kind === 'groups' ? groups : tags).map(item => <label key={item.id} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.data[kind].includes(item.id)} onChange={event => form.setData(kind, event.target.checked ? [...form.data[kind], item.id] : form.data[kind].filter(id => id !== item.id))} />{item.name}
            </label>)}
            {Object.entries(form.errors).filter(([key]) => key === kind || key.startsWith(`${kind}.`)).map(([key, error]) => <span key={key} role="alert" className="text-sm text-red-600">{error}</span>)}
        </fieldset>)}
        <div className="flex gap-2"><Button disabled={form.processing}>{t('common.save')}</Button>{contact && <Button type="button" variant="outline" onClick={onCancel}>{t('contacts.cancel')}</Button>}</div>
    </form>;
}

function CustomFieldForm({ base, item }: { base: string; item?: Classification }) {
    const t = useTranslation();
    const form = useForm({ name: item?.name ?? '' });
    const url = `${base}/fields${item ? `/${item.id}` : ''}`;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { if (!item) form.reset(); } };
        if (item) form.put(url, options); else form.post(url, options);
    }
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
        <Field label={t('contacts.field_name')} error={form.errors.name}><Input maxLength={100} value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Button disabled={form.processing} variant="outline">{t(item ? 'common.save' : 'common.create')}</Button>
        {item && <Button type="button" variant="outline" onClick={() => { if (confirm(t('contacts.confirm_delete_field'))) router.delete(url, { preserveScroll: true }); }}>{t('contacts.delete')}</Button>}
    </form>;
}

function ClassificationForm({ base, kind, item }: { base: string; kind: 'groups' | 'tags'; item?: Classification }) {
    const t = useTranslation();
    const form = useForm({ name: item?.name ?? '' });
    const url = `${base}/classifications/${kind}${item ? `/${item.id}` : ''}`;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { if (!item) form.reset(); } };
        if (item) form.put(url, options); else form.post(url, options);
    }
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
        <Field label={t('contacts.name')} error={form.errors.name}><Input value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Button disabled={form.processing} variant="outline">{t(item ? 'common.save' : 'common.create')}</Button>
        {item && <Button type="button" variant="outline" onClick={() => { if (confirm(t('contacts.confirm_delete'))) router.delete(url, { preserveScroll: true }); }}>{t('contacts.delete')}</Button>}
    </form>;
}

function ImportForm({ base }: { base: string }) {
    const t = useTranslation();
    const [key, setKey] = useState(0);
    const form = useForm<{ file: File | null }>({ file: null });
    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`${base}/import`, { forceFormData: true, preserveScroll: true, onSuccess: () => { form.reset(); setKey(value => value + 1); } });
    }
    return <form onSubmit={submit} className="flex flex-col items-start gap-3">
        <p className="text-sm text-muted-foreground">{t('contacts.import_help')}</p>
        <Field label={t('contacts.file')} error={form.errors.file ? t(form.errors.file) : undefined}><Input key={key} type="file" accept=".csv,.xlsx" required onChange={event => form.setData('file', event.target.files?.[0] ?? null)} /></Field>
        <Button disabled={form.processing || !form.data.file}>{t('contacts.import')}</Button>
    </form>;
}

function ContactList({ base, contacts, tags, filters, onEdit }: { base: string; contacts: Page<Contact>; tags: Classification[]; filters: Props['filters']; onEdit: (contact: Contact | null) => void }) {
    const t = useTranslation();
    const [search, setSearch] = useState(filters.search);
    const [tag, setTag] = useState(filters.tag);
    const [selected, setSelected] = useState<number[]>([]);
    const bulk = useForm({ contacts: [] as number[] });
    function filter(event: FormEvent) {
        event.preventDefault();
        router.get(base, { search, tag }, { onSuccess: () => setSelected([]) });
    }
    return <Panel title={t('contacts.title')}>
        <form onSubmit={filter} className="flex flex-wrap items-end gap-2">
            <Field label={t('contacts.search')}><Input maxLength={100} value={search} onChange={event => setSearch(event.target.value)} /></Field>
            <Field label={t('contacts.filter_tag')}><select className="h-10 rounded-lg border border-border bg-card px-3" value={tag} onChange={event => setTag(event.target.value)}><option value="">{t('contacts.all_tags')}</option>{tags.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}</select></Field>
            <Button>{t('contacts.search')}</Button>
        </form>
        {contacts.data.length > 0 && <div className="flex flex-wrap items-center gap-3">
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={selected.length === contacts.data.length} onChange={event => setSelected(event.target.checked ? contacts.data.map(item => item.id) : [])} />{t('contacts.select_page')}</label>
            <Button type="button" variant="outline" disabled={!selected.length || bulk.processing} onClick={() => {
                if (confirm(t('contacts.confirm_bulk_delete'))) {
                    bulk.transform(() => ({ contacts: selected }));
                    bulk.post(`${base}/bulk-delete`, { preserveScroll: true, onSuccess: () => { setSelected([]); onEdit(null); } });
                }
            }}>{t('contacts.delete_selected')}</Button>
            {Object.values(bulk.errors).map((error, index) => <p role="alert" key={index} className="text-sm text-red-600">{error}</p>)}
        </div>}
        {!contacts.data.length && <p className="text-sm text-muted-foreground">{t('contacts.empty')}</p>}
        <ul className="divide-y divide-border">{contacts.data.map(contact => <li key={contact.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div className="flex gap-3"><input type="checkbox" aria-label={`${t('contacts.select_contact')}: ${contact.name}`} checked={selected.includes(contact.id)} onChange={event => setSelected(event.target.checked ? [...selected, contact.id] : selected.filter(id => id !== contact.id))} /><div className="text-sm"><Link className="font-medium underline" href={`${base}/${contact.id}/profile`}>{contact.name}</Link><p dir="ltr">{contact.phone} {contact.email && ` · ${contact.email}`}</p>{contact.company && <p>{contact.company}</p>}<p>{t(contact.opted_in ? 'contacts.opted_in' : 'contacts.opted_out')}</p><p>{[...contact.groups, ...contact.tags].map(item => item.name).join(', ')}</p></div></div>
            <div className="flex gap-2"><Button variant="outline" onClick={() => onEdit(contact)}>{t('contacts.edit')}</Button><Button variant="outline" onClick={() => { if (confirm(t('contacts.confirm_delete'))) router.delete(`${base}/${contact.id}`, { preserveScroll: true, onSuccess: () => { setSelected([]); onEdit(null); } }); }}>{t('contacts.delete')}</Button></div>
        </li>)}</ul>
        <nav className="flex flex-wrap items-center gap-3" aria-label={t('contacts.pagination')}>
            {contacts.prev_page_url && <Link className="underline" href={contacts.prev_page_url} onSuccess={() => setSelected([])}>{t('contacts.previous')}</Link>}
            <span>{contacts.current_page} / {contacts.last_page}</span>
            {contacts.next_page_url && <Link className="underline" href={contacts.next_page_url} onSuccess={() => setSelected([])}>{t('contacts.next')}</Link>}
        </nav>
    </Panel>;
}

export default function Contacts({ workspaces, workspace, contacts, groups, tags, fields, filters }: Props) {
    const t = useTranslation();
    const [editing, setEditing] = useState<Contact | null>(null);
    const base = workspace ? `/workspaces/${workspace.id}/contacts` : '';
    return <AppLayout title={t('contacts.title')}>
        <h1 className="text-2xl font-semibold">{t('contacts.title')}</h1>
        <Field label={t('contacts.workspace')}><select className="h-10 rounded-lg border border-border bg-card px-3" value={workspace?.id ?? ''} onChange={event => { setEditing(null); router.visit(event.target.value ? `/workspaces/${event.target.value}/contacts` : '/contacts'); }}>
            <option value="">{t('contacts.select_workspace')}</option>{workspaces.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
        </select></Field>
        {workspace && <>
            <Panel title={t(editing ? 'contacts.edit' : 'contacts.create')}><ContactForm key={`${workspace.id}-${editing?.id ?? 'new'}`} workspace={workspace} contact={editing} groups={groups} tags={tags} onCancel={() => setEditing(null)} /></Panel>
            {contacts && <ContactList key={`${workspace.id}-${contacts.current_page}-${filters.search}-${filters.tag}`} base={base} contacts={contacts} tags={tags} filters={filters} onEdit={setEditing} />}
            <Panel title={t('contacts.custom_fields')}>
                <p className="text-sm text-muted-foreground">{t('contacts.fields_help')}</p>
                <CustomFieldForm key={`new-${workspace.id}`} base={base} />
                {fields.map(item => <CustomFieldForm key={item.id} base={base} item={item} />)}
            </Panel>
            {(['groups', 'tags'] as const).map(kind => <Panel key={kind} title={t(`contacts.${kind}`)}>
                <ClassificationForm key={`${workspace.id}-${kind}`} base={base} kind={kind} />
                {(kind === 'groups' ? groups : tags).map(item => <ClassificationForm key={item.id} base={base} kind={kind} item={item} />)}
            </Panel>)}
            <Panel title={t('contacts.transfer')}><ImportForm key={workspace.id} base={base} /><div className="flex gap-3 text-sm"><a className="underline" href={`${base}/export/csv`}>{t('contacts.export_csv')}</a><a className="underline" href={`${base}/export/xlsx`}>{t('contacts.export_xlsx')}</a></div></Panel>
        </>}
    </AppLayout>;
}
