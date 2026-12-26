import { SearchableSelect } from '@/components/ui/searchable-select';
import { Link, useForm, useHttp, usePage, usePoll } from '@inertiajs/react';
import { Check, Filter, Plus, Tags, Upload, Users, UsersRound } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Field, Input } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Classification = { id: number; name: string };
type Component = { type: string; format?: string; text?: string; buttons?: { type: string; text?: string; url?: string; phone_number?: string }[]; cards?: { components: Component[] }[] };
type Template = { id: number; name: string; language: string; category: string; components: Component[] };
type Broadcast = { id: number; name: string; template_name: string; created_at: string; recipient_counts: Record<string, number>; recipient_total: number; delivery_rate: number | null; read_rate: number | null; overview_status: string };
type EligibleContact = { id: number; groups: { id: number }[]; tags: { id: number }[] };
type DraftData = { request_id: string; name: string | null; template_id: number | string | null; audience: string; classification_ids: number[]; selected_contact_ids?: number[]; custom_field_id?: number | string | null; custom_field_value?: string | null; mapping: (string | null)[]; media?: Record<string, string>; scheduled_at: string | null };
type Draft = { id: number; data: DraftData; updated_at: string };
type Props = { groups: Classification[]; tags: Classification[]; customFields: Classification[]; templates: Template[]; broadcasts: { data: Broadcast[]; prev_page_url: string | null; next_page_url: string | null }; drafts: Draft[]; eligibleContacts: EligibleContact[] };

function PreviewMedia({ source, type, label, error }: { source: string; type: 'image' | 'video'; label: string; error: string }) {
    const [failed, setFailed] = useState(false);
    if (failed) return <p role="status" className="text-sm text-red-600">{error}</p>;
    if (type === 'image') return <img src={source} alt={label} onError={() => setFailed(true)} className="max-h-64 w-full rounded-lg object-contain" />;
    return <video controls aria-label={label} onError={() => setFailed(true)} className="max-h-64 w-full rounded-lg bg-muted" src={source}>{error}</video>;
}

function MediaInput({ requestId, slot, type, value, onChange, onProcessingChange }: { requestId: string; slot: string; type: string; value: string; onChange: (value: string) => void; onProcessingChange: (slot: string, busy: boolean) => void }) {
    const t = useTranslation();
    const [error, setError] = useState('');
    const upload = useHttp<{ request_id: string; type: string; file: File | null }, { id: number }>({ request_id: requestId, type, file: null });
    const label = slot === 'header' ? t('broadcasts.media_header') : t('broadcasts.media_card', { number: Number(slot.split(':')[1]) + 1 });
    return <div className="flex flex-col gap-2 rounded-lg border border-border p-3"><p className="font-medium">{label} ({type})</p>
        {slot === 'header' && <Field label={t('broadcasts.media_url')}><Input disabled={upload.processing} type="url" value={value.startsWith('asset:') ? '' : value} onChange={event => onChange(event.target.value)} /></Field>}
        <Input disabled={upload.processing} type="file" accept={type === 'image' ? 'image/jpeg,image/png' : type === 'video' ? 'video/mp4,video/3gpp' : 'application/pdf'} onChange={event => { upload.setData('file', event.target.files?.[0] ?? null); setError(''); }} />
        <Button type="button" variant="outline" disabled={!upload.data.file || upload.processing} onClick={() => {
            setError('');
            void upload.post('/broadcasts/media', {
                onStart: () => onProcessingChange(slot, true),
                onFinish: () => onProcessingChange(slot, false),
                onSuccess: response => onChange(`asset:${response.id}`),
                onError: errors => setError(errors.file ? t(errors.file) : t('inbox.upload_failed')),
                onHttpException: () => { setError(t('inbox.upload_failed')); return false; },
                onNetworkError: () => { setError(t('inbox.upload_failed')); return false; },
            }).catch(() => setError(t('inbox.upload_failed')));
        }}>{t('broadcasts.media_upload')}</Button>
        {value.startsWith('asset:') && <p role="status" className="text-sm">{t('broadcasts.media_uploaded')}</p>}
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
    </div>;
}

function Wizard({ groups, tags, customFields, templates, eligibleContacts, draft, close }: Pick<Props, 'groups' | 'tags' | 'customFields' | 'templates' | 'eligibleContacts'> & { draft: Draft | null; close: () => void }) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;
    const [step, setStep] = useState(0);
    const [saved, setSaved] = useState(false);
    const [uploadError, setUploadError] = useState('');
    const [customCount, setCustomCount] = useState<number | null>(null);
    const [previewError, setPreviewError] = useState('');
    const [mediaUploads, setMediaUploads] = useState<string[]>([]);
    const upload = useHttp<{ file: File | null }, { contact_ids: number[]; imported: number; skipped: number }>({ file: null });
    const preview = useHttp<{ custom_field_id: string; custom_field_value: string }, { count: number }>({ custom_field_id: '', custom_field_value: '' });
    const form = useForm({
        request_id: draft?.data.request_id ?? crypto.randomUUID(),
        name: draft?.data.name ?? '',
        template_id: String(draft?.data.template_id ?? ''),
        audience: draft?.data.audience ?? 'all',
        classification_ids: draft?.data.classification_ids ?? [] as number[],
        selected_contact_ids: draft?.data.selected_contact_ids ?? [] as number[],
        custom_field_id: String(draft?.data.custom_field_id ?? ''),
        custom_field_value: draft?.data.custom_field_value ?? '',
        mapping: draft?.data.mapping.map(value => value ?? '') ?? [] as string[],
        media: draft?.data.media ?? {} as Record<string, string>,
        scheduled_at: draft?.data.scheduled_at ?? '',
    });
    const template = templates.find(item => item.id === Number(form.data.template_id));
    const textVariables = (text: string, label: string) => {
        const values = [...new Set([...text.matchAll(/\{\{([a-zA-Z_][a-zA-Z0-9_]*|\d+)\}\}/g)].map(match => match[1]))];
        if (values.every(value => /^\d+$/.test(value))) values.sort((a, b) => Number(a) - Number(b));
        return values.map(name => `${label} {{${name}}}`);
    };
    const componentVariables = (component: Component, prefix: string): string[] => {
        const type = component.type.toUpperCase();
        if (type === 'HEADER' && component.format?.toUpperCase() !== 'TEXT') return [];
        if (type === 'HEADER' || type === 'BODY') return textVariables(component.text ?? '', `${prefix}${type}`);
        if (type === 'BUTTONS') return (component.buttons ?? []).flatMap((button, index) => textVariables(button.url ?? '', `${prefix}BUTTON ${index + 1}`));
        if (type === 'CAROUSEL') return (component.cards ?? []).flatMap((card, index) => card.components.flatMap(item => componentVariables(item, `CARD ${index + 1} `)));
        return [];
    };
    const variables = (template?.components ?? []).flatMap(component => componentVariables(component, ''));
    const mediaSlots = (template?.components ?? []).flatMap(component => {
        const type = component.type.toUpperCase();
        if (type === 'HEADER' && component.format && component.format.toUpperCase() !== 'TEXT') return [{ slot: 'header', type: component.format.toLowerCase() }];
        if (type !== 'CAROUSEL') return [];
        return (component.cards ?? []).flatMap((card, index) => {
            const header = card.components.find(item => item.type.toUpperCase() === 'HEADER');
            return header?.format ? [{ slot: `card:${index}`, type: header.format.toLowerCase() }] : [];
        });
    });
    const previewText = (text: string, label: string) => text.replace(/\{\{([a-zA-Z_][a-zA-Z0-9_]*|\d+)\}\}/g, (placeholder, name: string) => {
        const index = variables.indexOf(`${label} {{${name}}}`);
        const mapping = form.data.mapping[index] ?? '';
        if (mapping.startsWith('literal:')) return mapping.slice(8) || placeholder;
        if (mapping.startsWith('custom:')) return `[${customFields.find(field => `custom:${field.id}` === mapping)?.name ?? placeholder}]`;
        return mapping ? `[${t(`contacts.${mapping}`)}]` : placeholder;
    });
    const options = form.data.audience === 'groups' ? groups : tags;
    const audienceOptions = [
        { value: 'all', label: t('broadcasts.all'), description: t('broadcasts.audience_all_help'), icon: Users },
        { value: 'groups', label: t('contacts.groups'), description: t('broadcasts.audience_groups_help'), icon: UsersRound },
        { value: 'tags', label: t('contacts.tags'), description: t('broadcasts.audience_tags_help'), icon: Tags },
        { value: 'custom', label: t('broadcasts.custom_fields'), description: t('broadcasts.audience_custom_help'), icon: Filter },
        { value: 'csv', label: t('broadcasts.csv'), description: t('broadcasts.audience_csv_help'), icon: Upload },
    ];
    const renderComponents = (components: Component[], prefix = '', slot = 'header') => components.map((component, index) => {
        const type = component.type.toUpperCase();
        if (type === 'CAROUSEL') return <div key={index} className="flex gap-3 overflow-x-auto">{(component.cards ?? []).map((card, cardIndex) => <div key={cardIndex} className="flex min-w-56 flex-col gap-2 rounded-lg border border-border p-3">{renderComponents(card.components, `CARD ${cardIndex + 1} `, `card:${cardIndex}`)}</div>)}</div>;
        if (type === 'HEADER' && component.format && component.format.toUpperCase() !== 'TEXT') {
            const format = component.format.toLowerCase();
            const value = form.data.media[slot] ?? '';
            const source = /^asset:[1-9]\d*$/.test(value) ? `/broadcasts/media/${value.slice(6)}` : /^https:\/\//i.test(value) ? value : '';
            if (!source) return <p key={index} className="rounded-lg bg-muted p-4 text-center text-sm text-muted-foreground">{t('broadcasts.media_preview_missing')}</p>;
            if (format === 'image' || format === 'video') return <PreviewMedia key={`${index}-${source}`} source={source} type={format} label={slot === 'header' ? t('broadcasts.media_header') : t('broadcasts.media_card', { number: Number(slot.split(':')[1]) + 1 })} error={t('broadcasts.media_preview_error')} />;
            return <a key={index} className="text-sm text-primary underline" href={source} target="_blank" rel="noreferrer">{t('broadcasts.media_preview_document')}</a>;
        }
        if (type === 'BUTTONS') return <div key={index} className="flex flex-col gap-1">{(component.buttons ?? []).map((button, buttonIndex) => <div key={buttonIndex} className="rounded border border-border p-2 text-center text-sm">{button.text}{button.url ? ` · ${previewText(button.url, `${prefix}BUTTON ${buttonIndex + 1}`)}` : button.phone_number ? ` · ${button.phone_number}` : ''}</div>)}</div>;
        if (!component.text) return null;
        return <p key={index} className={`whitespace-pre-wrap break-words text-sm ${type === 'HEADER' ? 'font-semibold' : type === 'FOOTER' ? 'text-muted-foreground' : ''}`}>{previewText(component.text, `${prefix}${type}`)}</p>;
    });
    const recipientCount = form.data.audience === 'csv' ? form.data.selected_contact_ids.length : form.data.audience === 'custom' ? customCount ?? 0 : eligibleContacts.filter(contact => form.data.audience === 'all' || (form.data.audience === 'groups' ? contact.groups : contact.tags).some(item => form.data.classification_ids.includes(item.id))).length;
    const updateMapping = (index: number, value: string) => form.setData('mapping', variables.map((_, i) => i === index ? value : form.data.mapping[i] ?? ''));
    function submit(event: FormEvent) {
        event.preventDefault();
        if (!window.confirm(t('broadcasts.confirm_send', { count: recipientCount }))) return;
        form.transform(data => ({ ...data, scheduled_at: data.scheduled_at ? new Date(data.scheduled_at).toISOString() : null }));
        form.post('/broadcasts');
    }
    function saveDraft() {
        form.transform(data => data);
        form.post('/broadcasts/drafts', { preserveScroll: true, onSuccess: () => { form.setDefaults(); setSaved(true); } });
    }
    return <form onSubmit={submit}><fieldset disabled={form.processing} className="flex min-w-0 flex-col gap-5">
            <ol className="flex flex-wrap items-center gap-x-3 gap-y-3 lg:flex-nowrap" aria-label={t('broadcasts.step')}>
                {[t('broadcasts.column_template'), t('broadcasts.audience'), t('broadcasts.personalize'), t('broadcasts.step_send')].map((label, index) => <li key={label} aria-current={index === step ? 'step' : undefined} className="flex items-center gap-3 lg:flex-1 last:lg:flex-none">
                    <span className={`flex size-10 shrink-0 items-center justify-center rounded-full border text-sm ${index < step ? 'border-primary bg-primary text-primary-foreground' : index === step ? 'border-2 border-primary bg-primary/10 font-semibold text-primary' : 'border-border bg-muted text-muted-foreground'}`}>{index < step ? <Check aria-hidden="true" className="size-5" /> : index + 1}</span>
                    <span className={index < step ? 'font-medium text-primary' : index === step ? 'font-medium text-foreground' : 'text-muted-foreground'}>{label}</span>
                    {index < 3 && <span aria-hidden="true" className={`hidden h-px flex-1 lg:block ${index < step ? 'bg-primary' : 'bg-border'}`} />}
                </li>)}
            </ol>
            <section className="flex flex-col gap-4 rounded-2xl border border-border/80 bg-card p-4 shadow-sm sm:p-5">
            {step === 0 && <>
                <h2 className="font-semibold">{t('broadcasts.template')}</h2>
                <p className="text-sm text-muted-foreground">{t('broadcasts.template_help')} {(auth.user?.type === 'admin' || auth.permissions.includes('templates.manage')) && <Link className="text-primary underline" href="/templates" onClick={event => { if (form.isDirty && !window.confirm(t('broadcasts.unsaved'))) event.preventDefault(); }}>{t('broadcasts.open_templates')}</Link>}</p>
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">{templates.map(item => <button type="button" key={item.id} aria-pressed={form.data.template_id === String(item.id)} onClick={() => form.setData(data => ({ ...data, template_id: String(item.id), mapping: [], media: {} }))} className={`min-w-0 rounded-lg border p-4 text-start ${form.data.template_id === String(item.id) ? 'border-primary bg-primary/5' : 'border-border'}`}>
                    <span className="block break-words font-medium">{item.name}</span><span className="text-xs text-muted-foreground">{item.category} · {item.language}</span><span className="mt-2 line-clamp-3 block text-sm text-muted-foreground">{item.components.find(component => component.type.toUpperCase() === 'BODY')?.text}</span>
                </button>)}</div>
            </>}
            {step === 1 && <>
                <div><h2 className="font-semibold">{t('broadcasts.audience')}</h2><p className="mt-1 text-sm text-muted-foreground">{t('broadcasts.audience_help')}</p></div>
                <fieldset disabled={preview.processing || upload.processing} className="grid gap-3 sm:grid-cols-2">
                    <legend className="sr-only">{t('broadcasts.audience')}</legend>
                    {audienceOptions.map(({ value, label, description, icon: Icon }) => <label key={value} className={`flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition-colors focus-within:ring-2 focus-within:ring-primary ${form.data.audience === value ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-border hover:bg-muted/50'}`}>
                        <input className="sr-only" type="radio" name="audience" value={value} checked={form.data.audience === value} onChange={() => form.setData(data => ({ ...data, audience: value, classification_ids: [] }))} />
                        <span className="rounded-lg bg-muted p-3 text-muted-foreground"><Icon aria-hidden="true" className="size-5" /></span>
                        <span><span className="block font-medium">{label}</span><span className="block text-sm text-muted-foreground">{description}</span></span>
                    </label>)}
                </fieldset>
                {['groups', 'tags'].includes(form.data.audience) && <fieldset className="flex flex-wrap gap-3 rounded-xl border border-border p-4"><legend className="px-1 font-medium">{form.data.audience === 'groups' ? t('contacts.groups') : t('contacts.tags')}</legend>{options.map(item => <label key={item.id} className="flex items-center gap-2"><input type="checkbox" checked={form.data.classification_ids.includes(item.id)} onChange={event => form.setData('classification_ids', event.target.checked ? [...form.data.classification_ids, item.id] : form.data.classification_ids.filter(id => id !== item.id))} />{item.name}</label>)}</fieldset>}
                {form.data.audience === 'custom' && <div className="flex flex-col gap-2 rounded-xl border border-border p-4"><Field label={t('broadcasts.custom_fields')}><SearchableSelect disabled={preview.processing} className="h-10 rounded-lg border border-border bg-card px-3" value={form.data.custom_field_id} onChange={event => { form.setData('custom_field_id', event.target.value); setCustomCount(null); }}>
                    <option value="">{t('billing.select')}</option>{customFields.map(field => <option key={field.id} value={field.id}>{field.name}</option>)}
                </SearchableSelect></Field><Field label={t('broadcasts.custom_value')}><Input disabled={preview.processing} value={form.data.custom_field_value} onChange={event => { form.setData('custom_field_value', event.target.value); setCustomCount(null); }} /></Field><Button type="button" variant="outline" disabled={!form.data.custom_field_id || !form.data.custom_field_value.trim() || preview.processing} onClick={() => {
                    setPreviewError('');
                    preview.transform(() => ({ custom_field_id: form.data.custom_field_id, custom_field_value: form.data.custom_field_value }));
                    void preview.post('/broadcasts/audience/preview', {
                        onSuccess: response => setCustomCount(response.count),
                        onError: () => setPreviewError(t('broadcasts.preview_error')),
                        onHttpException: () => { setPreviewError(t('broadcasts.preview_error')); return false; },
                        onNetworkError: () => { setPreviewError(t('broadcasts.preview_error')); return false; },
                    }).catch(() => setPreviewError(t('broadcasts.preview_error')));
                }}>{t('broadcasts.preview_audience')}</Button>{previewError && <p role="alert" className="text-red-600">{previewError}</p>}</div>}
                {form.data.audience === 'csv' && <div className="flex flex-col gap-2 rounded-xl border border-border p-4"><h3 className="font-medium">{t('broadcasts.csv')}</h3><p className="text-sm text-muted-foreground">{t('broadcasts.csv_help')}</p><Input disabled={upload.processing} type="file" accept=".csv,text/csv" onChange={event => { upload.setData('file', event.target.files?.[0] ?? null); setUploadError(''); }} /><Button type="button" variant="outline" disabled={!upload.data.file || upload.processing} onClick={() => {
                    setUploadError('');
                    void upload.post('/broadcasts/audience/import', {
                        onSuccess: response => form.setData('selected_contact_ids', response.contact_ids),
                        onError: errors => setUploadError(errors.file ? t(errors.file) : t('broadcasts.csv_error')),
                        onHttpException: () => { setUploadError(t('broadcasts.csv_error')); return false; },
                        onNetworkError: () => { setUploadError(t('broadcasts.csv_error')); return false; },
                    }).catch(() => setUploadError(t('broadcasts.csv_error')));
                }}>{t('broadcasts.csv')}</Button>{upload.response && <p>{t('broadcasts.csv_result', { imported: upload.response.imported, skipped: upload.response.skipped })}</p>}{uploadError && <p role="alert" className="text-red-600">{uploadError}</p>}</div>}
                {form.errors.classification_ids && <p role="alert" className="text-red-600">{form.errors.classification_ids}</p>}
                <p>{t('broadcasts.estimate', { count: recipientCount })}</p>
                <p className="text-sm text-muted-foreground">{t('broadcasts.rate_limit')}</p>
            </>}
            {step === 2 && <>
                <h2 className="font-semibold">{t('broadcasts.personalize')}</h2>
                {variables.length === 0 && <p>{t('broadcasts.no_variables')}</p>}
                {variables.map((variable, index) => <div key={`${variable}-${index}`} className="flex flex-col gap-2"><Field label={variable}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={form.data.mapping[index]?.startsWith('literal:') ? 'literal:' : form.data.mapping[index] ?? ''} onChange={event => updateMapping(index, event.target.value)}>
                    <option value="">{t('billing.select')}</option><option value="name">{t('contacts.name')}</option><option value="phone">{t('contacts.phone')}</option><option value="email">{t('contacts.email')}</option><option value="company">{t('contacts.company')}</option><option value="literal:">{t('broadcasts.static_value')}</option>
                    <optgroup label={t('broadcasts.custom_fields')}>{customFields.map(field => <option key={field.id} value={`custom:${field.id}`}>{field.name}</option>)}</optgroup>
                </SearchableSelect></Field>{form.data.mapping[index]?.startsWith('literal:') && <Input aria-label={`${variable} ${t('broadcasts.static_value')}`} value={form.data.mapping[index].slice(8)} onChange={event => updateMapping(index, `literal:${event.target.value}`)} />}</div>)}
                {mediaSlots.length > 0 && <><h3 className="font-medium">{t('broadcasts.media')}</h3><p className="text-sm text-muted-foreground">{t('broadcasts.media_help')}</p><div className="grid gap-3 sm:grid-cols-2">{mediaSlots.map(item => <MediaInput key={`${form.data.template_id}-${item.slot}`} requestId={form.data.request_id} slot={item.slot} type={item.type} value={form.data.media[item.slot] ?? ''} onChange={value => form.setData(data => ({ ...data, media: { ...data.media, [item.slot]: value } }))} onProcessingChange={(slot, busy) => setMediaUploads(current => busy ? [...current, slot] : current.filter(item => item !== slot))} />)}</div></>}
                <div className="flex flex-col gap-3 rounded-lg border border-border p-4"><h3 className="font-medium">{t('broadcasts.preview')}</h3>{renderComponents(template?.components ?? [])}</div>
            </>}
            {step === 3 && <>
                <Field label={t('broadcasts.name')} error={form.errors.name}><Input value={form.data.name} onChange={event => form.setData('name', event.target.value)} /></Field>
                <Field label={t('broadcasts.schedule')} error={form.errors.scheduled_at}><Input type="datetime-local" value={form.data.scheduled_at} onChange={event => form.setData('scheduled_at', event.target.value)} /></Field>
                <div className="rounded-lg border border-border p-4"><p>{t('broadcasts.template')}: {template?.name}</p><p>{t('broadcasts.estimate', { count: recipientCount })}</p></div>
                <p className="text-sm text-muted-foreground">{t('broadcasts.reserve_help')}</p>
            </>}
            {Object.entries(form.errors).map(([key, error]) => <p role="alert" key={key} className="text-sm text-red-600">{error}</p>)}
            {saved && !form.isDirty && <p role="status" className="text-sm">{t('broadcasts.saved')}</p>}
            {form.processing && <p role="status" className="text-sm">{t('broadcasts.progress')}</p>}
            <div className="flex flex-wrap justify-between gap-2 border-t border-border pt-4">
                <Button type="button" variant="outline" disabled={form.processing || upload.processing || preview.processing || mediaUploads.length > 0} onClick={() => { if (step > 0) setStep(step - 1); else if (!form.isDirty || window.confirm(t('broadcasts.unsaved'))) close(); }}>{t('billing.previous')}</Button>
                <div className="flex flex-wrap gap-2"><Button type="button" variant="outline" disabled={form.processing || upload.processing || preview.processing || mediaUploads.length > 0} onClick={saveDraft}>{t('broadcasts.save_draft')}</Button>
                {step < 3 ? <Button type="button" disabled={form.processing || upload.processing || preview.processing || mediaUploads.length > 0 || (step === 0 && !template)} onClick={() => setStep(step + 1)}>{t('billing.next')}</Button> : <Button disabled={form.processing || recipientCount < 1 || recipientCount > 10000}>{t('broadcasts.submit')}</Button>}</div>
            </div>
            </section>
        </fieldset></form>;
}

export default function Broadcasts({ groups, tags, customFields, templates, broadcasts, drafts, eligibleContacts }: Props) {
    const t = useTranslation();
    const { locale } = usePage<Shared>().props;
    const [editing, setEditing] = useState<Draft | null | undefined>(undefined);
    usePoll(10000, { only: ['broadcasts'] });
    const date = (value: string) => {
        const [year, month, day] = value.slice(0, 10).split('-').map(Number);
        return new Intl.DateTimeFormat(locale, { year: 'numeric', month: 'numeric', day: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(year, month - 1, day)));
    };
    const rate = (value: number | null) => <div className="flex items-center gap-2">
        <span className="w-12 shrink-0 text-end tabular-nums">{value === null ? '—' : `${value}%`}</span>
        <span aria-hidden="true" className="h-2 w-24 overflow-hidden rounded-full bg-muted"><span className="block h-full rounded-full bg-primary" style={{ width: `${value ?? 0}%` }} /></span>
    </div>;
    const badge = (label: string, tone: 'neutral' | 'failed' | 'review' | 'active' | 'complete') => <span className={`inline-flex whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-medium ${
        tone === 'failed' ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300'
            : tone === 'review' ? 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300'
                : tone === 'active' ? 'border-primary/30 bg-primary/10 text-primary'
                    : tone === 'complete' ? 'border-green-300 bg-green-50 text-green-700 dark:border-green-900 dark:bg-green-950 dark:text-green-300'
                        : 'border-border bg-muted text-muted-foreground'
    }`}>{label}</span>;
    return <AppLayout title={editing === undefined ? t('broadcasts.title') : t('broadcasts.new')}>
        <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="flex flex-col gap-1">
                <h1 className="text-xl font-semibold tracking-tight">{editing === undefined ? t('broadcasts.title') : t('broadcasts.new')}</h1>
                <p className="text-sm text-muted-foreground">{t(editing === undefined ? 'broadcasts.list_subtitle' : 'broadcasts.create_subtitle')}</p>
            </div>
            {editing === undefined && <Button onClick={() => setEditing(null)}><Plus size={18} />{t('broadcasts.new')}</Button>}
        </div>
        {editing !== undefined ? <Wizard key={editing?.id ?? 'new'} groups={groups} tags={tags} customFields={customFields} templates={templates} eligibleContacts={eligibleContacts} draft={editing} close={() => setEditing(undefined)} /> : <>
        <div className="min-w-0 overflow-x-auto rounded-2xl border border-border bg-card">
            <table className="w-full min-w-[850px] text-sm">
                <thead className="text-muted-foreground"><tr className="border-b border-border text-start">
                    {[t('broadcasts.column_name'), t('broadcasts.column_template'), t('broadcasts.recipients'), t('broadcasts.column_delivery'), t('broadcasts.column_read'), t('broadcasts.column_status'), t('broadcasts.column_date')].map(label => <th scope="col" key={label} className="px-4 py-3 text-start font-medium">{label}</th>)}
                </tr></thead>
                <tbody className="divide-y divide-border">
                    {drafts.map(draft => <tr key={`draft-${draft.id}`}>
                        <td className="px-4 py-3"><button type="button" className="text-start font-medium hover:underline focus-visible:outline-2 focus-visible:outline-primary" onClick={() => setEditing(draft)}>{draft.data.name || t('broadcasts.draft_untitled')}</button></td>
                        <td className="px-4 py-3 text-muted-foreground">{templates.find(template => template.id === Number(draft.data.template_id))?.name ?? '—'}</td>
                        <td className="px-4 py-3 text-muted-foreground">—</td>
                        <td className="px-4 py-3 text-muted-foreground">{rate(null)}</td>
                        <td className="px-4 py-3 text-muted-foreground">{rate(null)}</td>
                        <td className="px-4 py-3">{badge(t('broadcasts.status_draft'), 'neutral')}</td>
                        <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{date(draft.updated_at)}</td>
                    </tr>)}
                    {broadcasts.data.map(item => {
                        const failed = item.recipient_counts.failed ?? 0;
                        const failedAll = item.overview_status === 'completed' && failed === item.recipient_total && failed > 0;
                        const partialFailure = item.overview_status === 'completed' && failed > 0 && !failedAll;
                        const label = failedAll ? t('broadcasts.status_failed') : partialFailure ? t('broadcasts.completed_with_failures') : t(`broadcasts.overview_${item.overview_status}`);
                        const tone = failedAll ? 'failed' : partialFailure || item.overview_status === 'review' ? 'review' : item.overview_status === 'processing' || item.overview_status === 'scheduled' ? 'active' : item.overview_status === 'completed' ? 'complete' : 'neutral';
                        return <tr key={`broadcast-${item.id}`}>
                            <td className="px-4 py-3"><Link className="font-medium hover:underline focus-visible:outline-2 focus-visible:outline-primary" href={`/broadcasts/${item.id}`}>{item.name}</Link></td>
                            <td className="px-4 py-3 text-muted-foreground">{item.template_name}</td>
                            <td className="px-4 py-3 tabular-nums">{item.recipient_total}</td>
                            <td className="px-4 py-3 text-muted-foreground">{rate(item.delivery_rate)}</td>
                            <td className="px-4 py-3 text-muted-foreground">{rate(item.read_rate)}</td>
                            <td className="px-4 py-3">{badge(label, tone)}</td>
                            <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{date(item.created_at)}</td>
                        </tr>;
                    })}
                    {drafts.length === 0 && broadcasts.data.length === 0 && <tr><td colSpan={7} className="px-4 py-6 text-muted-foreground">{t('broadcasts.empty')}</td></tr>}
                </tbody>
            </table>
        </div>
        <p className="text-sm text-muted-foreground">{t('broadcasts.rates_help')}</p>
        {(broadcasts.prev_page_url || broadcasts.next_page_url) && <div className="flex gap-4">{broadcasts.prev_page_url && <Link href={broadcasts.prev_page_url}>{t('billing.previous')}</Link>}{broadcasts.next_page_url && <Link href={broadcasts.next_page_url}>{t('billing.next')}</Link>}</div>}
        </>}
    </AppLayout>;
}
