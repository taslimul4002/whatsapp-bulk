import { SearchableSelect } from '@/components/ui/searchable-select';
import { Link, router, useForm } from '@inertiajs/react';
import { useEffect, useId, useRef, useState, type DragEvent, type FormEvent, type ReactNode } from 'react';
import { CalendarDays, Download, Filter, MoreHorizontal, Plus, Search, SlidersHorizontal, Tags, Trash2, Upload, X } from 'lucide-react';
import { Field, Input } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Classification = { id: number; name: string };
type Contact = {
    id: number;
    name: string;
    phone: string;
    email: string | null;
    company: string | null;
    opted_in: boolean;
    created_at: string;
    groups: Classification[];
    tags: Classification[];
};
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null };
type Props = { contacts: Page<Contact>; groups: Classification[]; tags: Classification[]; fields: Classification[]; filters: { search: string; tag: string } };

function Dialog({ open, onClose, title, description, children }: { open: boolean; onClose: () => void; title: string; description?: string; children: ReactNode }) {
    const t = useTranslation();
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const descriptionId = useId();

    useEffect(() => {
        const element = dialog.current;
        if (!element) {
            return;
        }

        if (open && !element.open) {
            element.showModal();
        } else if (!open && element.open) {
            element.close();
        }
    }, [open]);

    return <dialog
        ref={dialog}
        aria-labelledby={titleId}
        aria-describedby={description ? descriptionId : undefined}
        onClose={onClose}
        onClick={event => {
            if (event.target === event.currentTarget) {
                onClose();
            }
        }}
        className="m-auto max-h-[calc(100%-2rem)] w-[min(100%-2rem,36rem)] overflow-y-auto rounded-2xl border border-border bg-card p-0 text-foreground shadow-2xl backdrop:bg-black/40"
    >
        <div className="flex items-start justify-between gap-4 border-b border-border px-5 py-4 sm:px-6">
            <div className="flex flex-col gap-1">
                <h2 id={titleId} className="text-lg font-semibold">{title}</h2>
                {description && <p id={descriptionId} className="text-sm text-muted-foreground">{description}</p>}
            </div>
            <Button type="button" variant="ghost" size="icon" aria-label={t('contacts.close_dialog')} onClick={onClose}><X size={18} /></Button>
        </div>
        <div className="p-5 sm:p-6">{children}</div>
    </dialog>;
}

function ContactForm({ base, contact, groups, tags, onCancel }: { base: string; contact: Contact | null; groups: Classification[]; tags: Classification[]; onCancel: () => void }) {
    const t = useTranslation();
    const form = useForm({
        name: contact?.name ?? '', phone: contact?.phone ?? '', email: contact?.email ?? '', company: contact?.company ?? '',
        opted_in: contact?.opted_in ?? false, groups: contact?.groups.map(item => item.id) ?? [],
        tags: contact?.tags.map(item => item.id) ?? [],
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); onCancel(); } };
        if (contact) {
            form.put(`${base}/${contact.id}`, options);
        } else {
            form.post(base, options);
        }
    }

    return <form onSubmit={submit} className="flex flex-col gap-4">
        <Field label={t('contacts.name')} error={form.errors.name}><Input autoFocus value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Field label={t('contacts.phone')} error={form.errors.phone}>
            <Input value={form.data.phone} onChange={event => form.setData('phone', event.target.value)} placeholder="+1234567890" required />
            <span className="text-xs font-normal text-muted-foreground">{t('contacts.phone_help')}</span>
        </Field>
        <Field label={t('contacts.email')} error={form.errors.email}><Input type="email" value={form.data.email} onChange={event => form.setData('email', event.target.value)} /></Field>
        <Field label={t('contacts.company')} error={form.errors.company}><Input maxLength={255} value={form.data.company} onChange={event => form.setData('company', event.target.value)} /></Field>
        <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={form.data.opted_in} onChange={event => form.setData('opted_in', event.target.checked)} />
            {t('contacts.opted_in')}
        </label>
        {form.errors.opted_in && <p role="alert" className="text-sm text-red-600">{t(form.errors.opted_in)}</p>}
        {(['tags', 'groups'] as const).map(kind => <fieldset key={kind} className="flex flex-wrap gap-3">
            <legend className="mb-2 text-sm font-medium">{t(`contacts.${kind}`)}</legend>
            {(kind === 'groups' ? groups : tags).length > 0
                ? (kind === 'groups' ? groups : tags).map(item => <label key={item.id} className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.data[kind].includes(item.id)} onChange={event => form.setData(kind, event.target.checked ? [...form.data[kind], item.id] : form.data[kind].filter(id => id !== item.id))} />
                    {item.name}
                </label>)
                : <p className="text-sm font-normal text-muted-foreground">{t(kind === 'tags' ? 'contacts.no_tags' : 'contacts.no_groups')}</p>}
            {Object.entries(form.errors).filter(([key]) => key === kind || key.startsWith(`${kind}.`)).map(([key, error]) => <span key={key} role="alert" className="text-sm text-red-600">{error}</span>)}
        </fieldset>)}
        <div className="flex justify-end gap-2 border-t border-border pt-4">
            <Button type="button" variant="outline" onClick={onCancel}>{t('contacts.cancel')}</Button>
            <Button type="submit" disabled={form.processing}>{t(contact ? 'common.save' : 'contacts.create')}</Button>
        </div>
    </form>;
}

function CustomFieldForm({ base, item }: { base: string; item?: Classification }) {
    const t = useTranslation();
    const form = useForm({ name: item?.name ?? '' });
    const url = `${base}/fields${item ? `/${item.id}` : ''}`;

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { if (!item) form.reset(); } };
        if (item) {
            form.put(url, options);
        } else {
            form.post(url, options);
        }
    }

    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
        <Field label={t('contacts.field_name')} error={form.errors.name}><Input aria-label={item?.name ?? t('contacts.field_name')} maxLength={100} value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Button type="submit" disabled={form.processing} variant="outline">{t(item ? 'common.save' : 'contacts.add_field')}</Button>
        {item && <Button type="button" variant="ghost" size="icon" aria-label={`${t('contacts.delete')} ${item.name}`} title={t('contacts.delete')} onClick={() => {
            if (confirm(t('contacts.confirm_delete_field'))) {
                router.delete(url, { preserveScroll: true });
            }
        }}><Trash2 size={16} /></Button>}
    </form>;
}

function ClassificationForm({ base, kind, item }: { base: string; kind: 'groups' | 'tags'; item?: Classification }) {
    const t = useTranslation();
    const form = useForm({ name: item?.name ?? '' });
    const url = `${base}/classifications/${kind}${item ? `/${item.id}` : ''}`;

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { if (!item) form.reset(); } };
        if (item) {
            form.put(url, options);
        } else {
            form.post(url, options);
        }
    }

    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
        <Field label={item ? item.name : t(`contacts.${kind}`)} error={form.errors.name}><Input aria-label={item?.name ?? t(`contacts.${kind}`)} maxLength={100} value={form.data.name} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Button type="submit" disabled={form.processing} variant="outline">{t(item ? 'common.save' : 'contacts.add_field')}</Button>
        {item && <Button type="button" variant="ghost" size="icon" aria-label={`${t('contacts.delete')} ${item.name}`} title={t('contacts.delete')} onClick={() => {
            if (confirm(t('contacts.confirm_delete'))) {
                router.delete(url, { preserveScroll: true });
            }
        }}><Trash2 size={16} /></Button>}
    </form>;
}

function ImportForm({ base, onCancel }: { base: string; onCancel: () => void }) {
    const t = useTranslation();
    const [key, setKey] = useState(0);
    const form = useForm<{ file: File | null }>({ file: null });

    function setFile(file: File | undefined) {
        if (file) {
            form.setData('file', file);
        }
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`${base}/import`, { forceFormData: true, preserveScroll: true, onSuccess: () => { form.reset(); setKey(value => value + 1); } });
    }

    function cancel() {
        form.reset();
        setKey(value => value + 1);
        onCancel();
    }

    function handleDrop(event: DragEvent<HTMLLabelElement>) {
        event.preventDefault();
        setFile(event.dataTransfer.files[0]);
    }

    return <form onSubmit={submit} className="flex flex-col gap-5">
        <p className="text-sm text-muted-foreground">{t('contacts.csv_import_help')}</p>
        <div>
            <label htmlFor="contacts-import-file" onDragOver={event => event.preventDefault()} onDrop={handleDrop} className="flex min-h-40 cursor-pointer flex-col items-center justify-center gap-3 rounded-2xl border border-dashed border-border px-5 py-7 text-center transition-colors hover:border-primary/60 hover:bg-muted/40">
                <span className="flex size-12 items-center justify-center rounded-xl border border-border bg-muted/50 text-muted-foreground"><Upload size={20} /></span>
                <span className="text-sm font-medium">{form.data.file?.name ?? t('contacts.choose_file')}</span>
                <span className="text-xs text-muted-foreground">{t('contacts.file_limit')}</span>
            </label>
            <Input key={key} id="contacts-import-file" className="sr-only" type="file" accept=".csv,.xlsx" required onChange={event => setFile(event.target.files?.[0])} />
            {form.errors.file && <p role="alert" className="mt-2 text-sm text-red-600">{t(form.errors.file)}</p>}
        </div>
        <div className="flex justify-end gap-2 border-t border-border pt-4">
            <Button type="button" variant="outline" onClick={cancel}>{t('contacts.cancel')}</Button>
            <Button type="submit" disabled={form.processing || !form.data.file}>{form.processing ? t('contacts.importing') : t('contacts.import')}</Button>
        </div>
    </form>;
}

function ContactList({ base, contacts, tags, filters, onEdit }: { base: string; contacts: Page<Contact>; tags: Classification[]; filters: Props['filters']; onEdit: (contact: Contact) => void }) {
    const t = useTranslation();
    const [search, setSearch] = useState(filters.search);
    const [tag, setTag] = useState(filters.tag);
    const [selected, setSelected] = useState<number[]>([]);
    const bulk = useForm({ contacts: [] as number[] });

    function filter(event: FormEvent) {
        event.preventDefault();
        router.get(base, { search, tag }, { onSuccess: () => setSelected([]) });
    }

    function deleteSelected() {
        if (!confirm(t('contacts.confirm_bulk_delete'))) {
            return;
        }

        bulk.transform(() => ({ contacts: selected }));
        bulk.post(`${base}/bulk-delete`, { preserveScroll: true, onSuccess: () => setSelected([]) });
    }

    return <section className="flex min-w-0 flex-col gap-4">
        <form onSubmit={filter} className="flex flex-wrap items-center gap-2">
            <label className="relative w-full sm:w-72">
                <span className="sr-only">{t('contacts.search_placeholder')}</span>
                <Search size={17} className="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                <Input maxLength={100} className="ps-10" placeholder={t('contacts.search_placeholder')} value={search} onChange={event => setSearch(event.target.value)} />
            </label>
            <label className="relative">
                <span className="sr-only">{t('contacts.filter_tag')}</span>
                <Filter size={16} className="pointer-events-none absolute start-3 top-1/2 z-10 -translate-y-1/2 text-muted-foreground" />
                <SearchableSelect aria-label={t('contacts.filter_tag')} className="h-10 min-w-40 rounded-xl border border-border bg-card ps-9 pe-3 text-sm text-foreground shadow-sm" value={tag} onChange={event => setTag(event.target.value)}>
                    <option value="">{t('contacts.all_tags')}</option>
                    {tags.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
                </SearchableSelect>
            </label>
            <Button type="submit" variant="outline" size="icon" aria-label={t('contacts.search')}><Search size={17} /></Button>
        </form>

        {selected.length > 0 && <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-muted/40 px-4 py-3">
            <span className="text-sm">{t('contacts.selected_count', { count: selected.length })}</span>
            <Button type="button" variant="outline" disabled={bulk.processing} onClick={deleteSelected}><Trash2 size={16} />{t('contacts.delete_selected')}</Button>
            {Object.values(bulk.errors).map((error, index) => <p role="alert" key={index} className="w-full text-sm text-red-600">{error}</p>)}
        </div>}

        <div className="overflow-x-auto rounded-2xl border border-border bg-card">
            <table className="w-full min-w-[900px] border-collapse text-start text-sm">
                <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                    <tr>
                        <th className="w-12 px-4 py-3 text-start">
                            <input type="checkbox" aria-label={t('contacts.select_page')} checked={contacts.data.length > 0 && selected.length === contacts.data.length} onChange={event => setSelected(event.target.checked ? contacts.data.map(item => item.id) : [])} />
                        </th>
                        {[t('contacts.name'), t('contacts.phone_column'), t('contacts.email'), t('contacts.company'), t('contacts.tags'), t('contacts.created')].map(label => <th key={label} className="whitespace-nowrap px-4 py-3 text-start font-medium">{label}</th>)}
                        <th className="w-12 px-4 py-3"><span className="sr-only">{t('contacts.actions')}</span></th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-border">
                    {contacts.data.map(contact => <tr key={contact.id} className="transition-colors hover:bg-muted/20">
                        <td className="px-4 py-3">
                            <input type="checkbox" aria-label={`${t('contacts.select_contact')}: ${contact.name}`} checked={selected.includes(contact.id)} onChange={event => setSelected(event.target.checked ? [...selected, contact.id] : selected.filter(id => id !== contact.id))} />
                        </td>
                        <td className="whitespace-nowrap px-4 py-3">
                            <Link className="font-medium text-foreground hover:text-primary" href={`${base}/${contact.id}/profile`}>{contact.name}</Link>
                            <p className="mt-1 text-xs text-muted-foreground">{t(contact.opted_in ? 'contacts.opted_in' : 'contacts.opted_out')}</p>
                        </td>
                        <td dir="ltr" className="whitespace-nowrap px-4 py-3 text-muted-foreground">{contact.phone}</td>
                        <td className="px-4 py-3 text-muted-foreground">{contact.email || '—'}</td>
                        <td className="px-4 py-3 text-muted-foreground">{contact.company || '—'}</td>
                        <td className="px-4 py-3">
                            {contact.tags.length > 0 || contact.groups.length > 0
                                ? <div className="flex flex-wrap gap-1">
                                    {contact.tags.map(item => <span key={`tag-${item.id}`} className="rounded-full border border-border bg-muted/50 px-2 py-0.5 text-xs">{item.name}</span>)}
                                    {contact.groups.map(item => <span key={`group-${item.id}`} className="rounded-full border border-primary/20 bg-primary/5 px-2 py-0.5 text-xs text-primary">{item.name}</span>)}
                                </div>
                                : <span className="text-muted-foreground">—</span>}
                        </td>
                        <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(contact.created_at))}</td>
                        <td className="px-3 py-3">
                            <details className="group relative">
                                <summary aria-label={`${t('contacts.actions')}: ${contact.name}`} className="flex size-8 cursor-pointer list-none items-center justify-center rounded-lg hover:bg-muted [&::-webkit-details-marker]:hidden">
                                    <MoreHorizontal size={18} />
                                </summary>
                                <div className="absolute end-0 top-full z-10 flex min-w-36 flex-col rounded-xl border border-border bg-card p-1 shadow-lg">
                                    <button type="button" className="rounded-lg px-3 py-2 text-start text-sm hover:bg-muted" onClick={event => {
                                        event.currentTarget.closest('details')?.removeAttribute('open');
                                        onEdit(contact);
                                    }}>{t('contacts.edit')}</button>
                                    <button type="button" className="rounded-lg px-3 py-2 text-start text-sm text-red-600 hover:bg-muted" onClick={event => {
                                        event.currentTarget.closest('details')?.removeAttribute('open');
                                        if (confirm(t('contacts.confirm_delete'))) {
                                            router.delete(`${base}/${contact.id}`, { preserveScroll: true, onSuccess: () => setSelected([]) });
                                        }
                                    }}>{t('contacts.delete')}</button>
                                </div>
                            </details>
                        </td>
                    </tr>)}
                    {contacts.data.length === 0 && <tr><td colSpan={8} className="px-4 py-14 text-center">
                        <div className="mx-auto flex max-w-sm flex-col items-center gap-2">
                            <span className="flex size-11 items-center justify-center rounded-full bg-muted text-muted-foreground"><CalendarDays size={20} /></span>
                            <p className="font-medium">{t('contacts.empty')}</p>
                        </div>
                    </td></tr>}
                </tbody>
            </table>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3 text-sm text-muted-foreground">
            <span>{t('contacts.page_count', { current: contacts.current_page, last: contacts.last_page })}</span>
            <nav className="flex items-center gap-3" aria-label={t('contacts.pagination')}>
                {contacts.prev_page_url
                    ? <Link className="rounded-lg border border-border px-3 py-2 hover:bg-muted" href={contacts.prev_page_url} onSuccess={() => setSelected([])}>{t('contacts.previous')}</Link>
                    : <span className="rounded-lg border border-border px-3 py-2 opacity-50">{t('contacts.previous')}</span>}
                {contacts.next_page_url
                    ? <Link className="rounded-lg border border-border px-3 py-2 hover:bg-muted" href={contacts.next_page_url} onSuccess={() => setSelected([])}>{t('contacts.next')}</Link>
                    : <span className="rounded-lg border border-border px-3 py-2 opacity-50">{t('contacts.next')}</span>}
            </nav>
        </div>
    </section>;
}

export default function Contacts({ contacts, groups, tags, fields, filters }: Props) {
    const t = useTranslation();
    const [contactDialogOpen, setContactDialogOpen] = useState(false);
    const [customFieldsOpen, setCustomFieldsOpen] = useState(false);
    const [importOpen, setImportOpen] = useState(false);
    const [classificationsOpen, setClassificationsOpen] = useState(false);
    const [editing, setEditing] = useState<Contact | null>(null);
    const base = '/contacts';

    function closeContactDialog() {
        setContactDialogOpen(false);
        setEditing(null);
    }

    return <AppLayout title={t('contacts.title')}>
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="flex flex-col gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">{t('contacts.title')}</h1>
                <p className="text-sm text-muted-foreground">{t('contacts.description', { count: contacts.total })}</p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <Button type="button" variant="outline" onClick={() => setCustomFieldsOpen(true)}><SlidersHorizontal size={16} />{t('contacts.custom_fields')}</Button>
                <Button type="button" variant="outline" onClick={() => setClassificationsOpen(true)}><Tags size={16} />{t('contacts.manage_classifications')}</Button>
                <a className="inline-flex h-10 items-center gap-2 rounded-xl border border-border bg-card px-3 text-sm hover:bg-muted/70" href={`${base}/export/csv`}><Download size={15} />{t('contacts.export_csv')}</a>
                <a className="inline-flex h-10 items-center gap-2 rounded-xl border border-border bg-card px-3 text-sm hover:bg-muted/70" href={`${base}/export/xlsx`}><Download size={15} />{t('contacts.export_xlsx')}</a>
                <Button type="button" variant="outline" onClick={() => setImportOpen(true)}><Upload size={16} />{t('contacts.import')}</Button>
                <Button type="button" onClick={() => { setEditing(null); setContactDialogOpen(true); }}><Plus size={17} />{t('contacts.create')}</Button>
            </div>
        </div>

        <ContactList key={`${contacts.current_page}-${filters.search}-${filters.tag}`} base={base} contacts={contacts} tags={tags} filters={filters} onEdit={contact => {
            setEditing(contact);
            setContactDialogOpen(true);
        }} />

        <Dialog open={contactDialogOpen} onClose={closeContactDialog} title={t(editing ? 'contacts.edit' : 'contacts.create')} description={editing ? undefined : t('contacts.add_help')}>
            <ContactForm key={editing?.id ?? 'new'} base={base} contact={editing} groups={groups} tags={tags} onCancel={closeContactDialog} />
        </Dialog>

        <Dialog open={customFieldsOpen} onClose={() => setCustomFieldsOpen(false)} title={t('contacts.custom_fields')} description={t('contacts.custom_fields_help')}>
            <div className="flex flex-col gap-3">
                <CustomFieldForm base={base} />
                {fields.length > 0
                    ? <ul className="flex flex-col gap-2">{fields.map(item => <li key={item.id} className="rounded-xl border border-border p-3"><CustomFieldForm base={base} item={item} /></li>)}</ul>
                    : <p className="text-sm text-muted-foreground">{t('contacts.no_fields')}</p>}
            </div>
        </Dialog>

        <Dialog open={importOpen} onClose={() => setImportOpen(false)} title={t('contacts.import_title')}>
            <ImportForm key="import" base={base} onCancel={() => setImportOpen(false)} />
        </Dialog>

        <Dialog open={classificationsOpen} onClose={() => setClassificationsOpen(false)} title={t('contacts.manage_classifications')} description={t('contacts.classifications_help')}>
            <div className="flex flex-col gap-6">
                {(['tags', 'groups'] as const).map(kind => {
                    const items = kind === 'tags' ? tags : groups;
                    return <section key={kind} className="flex flex-col gap-3">
                        <h3 className="font-medium">{t(`contacts.${kind}`)}</h3>
                        <ClassificationForm base={base} kind={kind} />
                        {items.map(item => <div key={item.id} className="rounded-xl border border-border p-3"><ClassificationForm base={base} kind={kind} item={item} /></div>)}
                        {items.length === 0 && <p className="text-sm text-muted-foreground">{t(kind === 'tags' ? 'contacts.no_tags' : 'contacts.no_groups')}</p>}
                    </section>;
                })}
            </div>
        </Dialog>
    </AppLayout>;
}
