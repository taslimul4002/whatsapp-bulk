import { SearchableSelect } from '@/components/ui/searchable-select';
import { router, useForm, useHttp, usePage } from '@inertiajs/react';
import { Bold, Code, Italic, Strikethrough } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type ButtonData = { type: string; text: string; value: string; example: string };
type Component = { type: string; format?: string; text?: string; example?: { header_text?: string[]; header_handle?: string[]; body_text?: string[][] }; buttons?: { type: string; text: string; url?: string; phone_number?: string; example?: string[] }[] };
type Template = { id: number; name: string; language: string; category: string; status: string; reason: string | null; components: Component[] };
type Props = { configured: boolean; templates: Template[] };

function contentDirection(language: string): 'rtl' | 'auto' {
    return /^ar(?:[-_]|$)/i.test(language) ? 'rtl' : 'auto';
}

function formattedBody(text: string) {
    return text.split(/(```[^`]+```|\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~)/g).map((part, index) => {
        if (part.startsWith('```') && part.endsWith('```') && part.length > 6) return <code key={index}>{part.slice(3, -3)}</code>;
        if (part.startsWith('*') && part.endsWith('*') && part.length > 2) return <strong key={index}>{part.slice(1, -1)}</strong>;
        if (part.startsWith('_') && part.endsWith('_') && part.length > 2) return <em key={index}>{part.slice(1, -1)}</em>;
        if (part.startsWith('~') && part.endsWith('~') && part.length > 2) return <s key={index}>{part.slice(1, -1)}</s>;
        return part;
    });
}

function Preview({ components, language, imageUrl }: { components: Component[]; language: string; imageUrl?: string }) {
    const t = useTranslation();
    return <div className="flex flex-col gap-2 rounded-lg bg-muted p-4 text-sm">
        <p className="font-semibold">{t('templates.preview')}</p>
        {components.map((component, index) => {
            if (component.type === 'BUTTONS') return <div key={index} className="flex flex-col gap-1">{component.buttons?.map((button, i) => <span key={i} dir={contentDirection(language)} className="rounded border border-border p-2 text-center">{button.text}</span>)}</div>;
            if (component.type === 'HEADER' && component.format === 'IMAGE') return imageUrl
                ? <img key={index} src={imageUrl} alt={t('templates.image_preview')} className="max-h-64 w-full rounded border border-border object-contain" />
                : <div key={index} className="rounded border border-border p-4 text-center">{t('templates.image_preview_unavailable')}</div>;
            if (component.type === 'HEADER' && component.format && component.format !== 'TEXT') return <div key={index} className="rounded border border-border p-4 text-center">{component.format}</div>;
            const examples = component.type === 'BODY' ? component.example?.body_text?.[0] : component.example?.header_text;
            const text = component.text?.replace(/\{\{(\d+)\}\}/g, (variable, number: string) => examples?.[Number(number) - 1] || variable);
            return <p key={index} dir={contentDirection(language)} className={`whitespace-pre-wrap break-words ${component.type === 'HEADER' ? 'font-bold' : component.type === 'FOOTER' ? 'text-muted-foreground' : ''}`}>{component.type === 'BODY' && text ? formattedBody(text) : text}</p>;
        })}
    </div>;
}

function TemplateForm({ template, onCancel }: { template: Template | null; onCancel: () => void }) {
    const t = useTranslation();
    const [imageError, setImageError] = useState('');
    const [imageUploaded, setImageUploaded] = useState(false);
    const [formatError, setFormatError] = useState('');
    const [selectedImage, setSelectedImage] = useState<File | null>(null);
    const [imageUrl, setImageUrl] = useState<string>();
    const bodyRef = useRef<HTMLTextAreaElement>(null);
    const imageUpload = useHttp<{ file: File | null }, { handle: string }>({ file: null });
    useEffect(() => {
        if (!selectedImage) {
            setImageUrl(undefined);
            return;
        }
        const url = URL.createObjectURL(selectedImage);
        setImageUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [selectedImage]);
    const header = template?.components.find(item => item.type === 'HEADER');
    const body = template?.components.find(item => item.type === 'BODY');
    const footer = template?.components.find(item => item.type === 'FOOTER');
    const buttons = template?.components.find(item => item.type === 'BUTTONS');
    const form = useForm({
        name: template?.name ?? '', language: template?.language ?? 'en_US', category: template?.category ?? 'MARKETING',
        header_format: header?.format ?? 'NONE', header_text: header?.text ?? '',
        header_example: header?.example?.header_text?.[0] ?? header?.example?.header_handle?.[0] ?? '',
        body: body?.text ?? '', body_examples: body?.example?.body_text?.[0] ?? [] as string[],
        footer: footer?.text ?? '',
        buttons: buttons?.buttons?.map(item => ({ type: item.type, text: item.text, value: item.url ?? item.phone_number ?? '', example: item.example?.[0] ?? '' })) ?? [] as ButtonData[],
    });
    const data = form.data;
    const preview: Component[] = [
        ...(data.header_format === 'NONE' ? [] : [{ type: 'HEADER', format: data.header_format, text: data.header_text, example: { header_text: [data.header_example] } }]),
        { type: 'BODY', text: data.body, example: { body_text: [data.body_examples] } },
        ...(data.footer ? [{ type: 'FOOTER', text: data.footer }] : []),
        ...(data.buttons.length ? [{ type: 'BUTTONS', buttons: data.buttons.map(item => ({ type: item.type, text: item.text, url: item.type === 'URL' ? item.value : undefined, phone_number: item.type === 'PHONE_NUMBER' ? item.value : undefined })) }] : []),
    ];
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); onCancel(); } };
        if (template) form.put(`/templates/${template.id}`, options); else form.post('/templates', options);
    }
    function changeButton(index: number, patch: Partial<ButtonData>) {
        form.setData('buttons', data.buttons.map((button, i) => i === index ? { ...button, ...patch } : button));
    }
    function formatBody(marker: string) {
        const textarea = bodyRef.current;
        if (!textarea) return;
        const { selectionStart: start, selectionEnd: end } = textarea;
        const selected = data.body.slice(start, end);
        const before = data.body.slice(0, start);
        const after = data.body.slice(end);
        const wrapped = selected.startsWith(marker) && selected.endsWith(marker) && selected.length >= marker.length * 2;
        const surrounded = !wrapped && before.endsWith(marker) && after.startsWith(marker) && end > start;
        const value = wrapped
            ? before + selected.slice(marker.length, -marker.length) + after
            : surrounded
                ? before.slice(0, -marker.length) + selected + after.slice(marker.length)
                : before + marker + selected + marker + after;
        if (value.length > 1024) {
            setFormatError(t('templates.formatting_limit'));
            return;
        }
        setFormatError('');
        form.setData('body', value);
        const selectionStart = wrapped ? start : surrounded ? start - marker.length : start + marker.length;
        const selectionEnd = wrapped ? end - marker.length * 2 : surrounded ? end - marker.length : end + marker.length;
        requestAnimationFrame(() => {
            textarea.focus();
            textarea.setSelectionRange(selectionStart, selectionEnd);
        });
    }
    function uploadImage() {
        setImageError('');
        void imageUpload.post('/templates/image', {
            onSuccess: response => {
                form.setData('header_example', response.handle);
                imageUpload.reset();
                setImageUploaded(true);
            },
            onError: errors => setImageError(t(errors.file ?? errors.meta ?? 'templates.image_upload_failed')),
            onHttpException: () => { setImageError(t('templates.image_upload_failed')); return false; },
            onNetworkError: () => { setImageError(t('templates.image_upload_failed')); return false; },
        }).catch(() => setImageError(t('templates.image_upload_failed')));
    }
    return <form onSubmit={submit} className="grid gap-5 lg:grid-cols-2">
        <div className="flex flex-col gap-4">
            <Field label={t('templates.name')} error={form.errors.name}><Input dir="ltr" value={data.name} onChange={e => form.setData('name', e.target.value)} placeholder="thobe_sale" required /></Field>
            <Field label={t('templates.language')} error={form.errors.language}><Input dir="ltr" value={data.language} onChange={e => form.setData('language', e.target.value)} required /></Field>
            <Button type="button" variant="outline" className="self-start" onClick={() => form.setData('language', 'ar')}>{t('templates.use_arabic')}</Button>
            <p className="text-sm text-muted-foreground">{t('templates.language_help')}</p>
            <Field label={t('templates.category')} error={form.errors.category}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={data.category} onChange={e => form.setData('category', e.target.value)}><option value="UTILITY">UTILITY</option><option value="MARKETING">MARKETING</option></SearchableSelect></Field>
            <Field label={t('templates.header')} error={form.errors.header_format}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={data.header_format} disabled={imageUpload.processing} onChange={e => {
                const format = e.target.value;
                form.setData(current => ({ ...current, header_format: format, header_text: '', header_example: '' }));
                imageUpload.reset();
                setImageError('');
                setImageUploaded(false);
                setSelectedImage(null);
            }}>{['NONE', 'TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'].map(value => <option key={value} value={value}>{value}</option>)}</SearchableSelect></Field>
            {data.header_format === 'TEXT' && <Field label={t('templates.header_text')} error={form.errors.header_text}><Input dir={contentDirection(data.language)} value={data.header_text} onChange={e => form.setData('header_text', e.target.value)} required /></Field>}
            {data.header_format === 'IMAGE' && <div className="flex flex-col gap-2">
                <Field label={t('templates.image_choose')}><Input type="file" accept="image/jpeg,image/png" disabled={imageUpload.processing || form.processing} onChange={event => {
                    const file = event.target.files?.[0] ?? null;
                    imageUpload.setData('file', file);
                    setSelectedImage(file && ['image/jpeg', 'image/png'].includes(file.type) ? file : null);
                    form.setData('header_example', '');
                    setImageError('');
                    setImageUploaded(false);
                }} /></Field>
                <p className="text-sm text-muted-foreground">{t('templates.image_upload_help')}</p>
                <Button type="button" variant="outline" className="self-start" disabled={!imageUpload.data.file || imageUpload.processing || form.processing} onClick={uploadImage}>{t(imageUpload.processing ? 'templates.image_uploading' : 'templates.image_upload')}</Button>
                {imageUploaded && <p role="status" className="text-sm">{t('templates.image_uploaded')}</p>}
                {imageError && <p role="alert" className="text-sm text-red-600">{imageError}</p>}
            </div>}
            {data.header_format !== 'NONE' && <Field label={t(data.header_format === 'TEXT' ? 'templates.header_example' : 'templates.media_handle')} error={form.errors.header_example ? t(form.errors.header_example) : undefined}><Input dir={data.header_format === 'TEXT' ? contentDirection(data.language) : 'ltr'} disabled={imageUpload.processing} value={data.header_example} onChange={e => { form.setData('header_example', e.target.value); setImageUploaded(false); setSelectedImage(null); }} /></Field>}
            {['VIDEO', 'DOCUMENT'].includes(data.header_format) && <p className="text-sm text-muted-foreground">{t('templates.media_handle_help')}</p>}
            <Field label={t('templates.body')} error={form.errors.body ? t(form.errors.body) : undefined}><textarea ref={bodyRef} dir={contentDirection(data.language)} className="min-h-28 rounded-lg border border-border bg-card p-3" value={data.body} onChange={e => { form.setData('body', e.target.value); setFormatError(''); }} placeholder={t('templates.body_placeholder')} maxLength={1024} required /></Field>
            <div className="flex flex-wrap gap-2" role="group" aria-label={t('templates.formatting')}>
                {[
                    { label: 'templates.bold', marker: '*', icon: Bold },
                    { label: 'templates.italic', marker: '_', icon: Italic },
                    { label: 'templates.strikethrough', marker: '~', icon: Strikethrough },
                    { label: 'templates.monospace', marker: '```', icon: Code },
                ].map(({ label, marker, icon: Icon }) => <Button key={label} type="button" variant="outline" aria-label={t(label)} title={t(label)} onMouseDown={event => event.preventDefault()} onClick={() => formatBody(marker)}><Icon aria-hidden="true" className="size-4" /></Button>)}
            </div>
            <p className="text-sm text-muted-foreground">{t('templates.formatting_help')}</p>
            {formatError && <p role="alert" className="text-sm text-red-600">{formatError}</p>}
            <p className="text-sm text-muted-foreground">{t('templates.variables_help')}</p>
            <Field label={t('templates.body_examples')} error={form.errors.body_examples ? t(form.errors.body_examples) : undefined}><textarea dir={contentDirection(data.language)} className="min-h-20 rounded-lg border border-border bg-card p-3" value={data.body_examples.join('\n')} onChange={e => form.setData('body_examples', e.target.value ? e.target.value.split('\n') : [])} /></Field>
            <Field label={t('templates.footer')} error={form.errors.footer}><Input dir={contentDirection(data.language)} value={data.footer} onChange={e => form.setData('footer', e.target.value)} maxLength={60} /></Field>
            <fieldset className="flex flex-col gap-3"><legend className="font-medium">{t('templates.buttons')}</legend>
                <p className="text-sm text-muted-foreground">{t('templates.buttons_help')}</p>
                {data.buttons.map((button, index) => <div key={index} className="flex flex-col gap-2 rounded-lg border border-border p-3">
                    <Field label={t('templates.button_type')}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={button.type} onChange={e => changeButton(index, { type: e.target.value, value: '', example: '' })}>{['QUICK_REPLY', 'URL', 'PHONE_NUMBER'].map(value => <option key={value} value={value}>{value}</option>)}</SearchableSelect></Field>
                    <Field label={t('templates.button_text')}><Input dir={contentDirection(data.language)} value={button.text} onChange={e => changeButton(index, { text: e.target.value })} maxLength={25} required /></Field>
                    {button.type !== 'QUICK_REPLY' && <Field label={t(button.type === 'URL' ? 'templates.button_url_dynamic' : 'templates.button_phone')}><Input dir="ltr" value={button.value} onChange={e => changeButton(index, { value: e.target.value })} placeholder={button.type === 'URL' ? 'https://example.com/offers/{{1}}' : '+966500000000'} required /></Field>}
                    {button.type === 'URL' && button.value.endsWith('{{1}}') && <Field label={t('templates.url_example')}><Input dir={contentDirection(data.language)} value={button.example} onChange={e => changeButton(index, { example: e.target.value })} required /></Field>}
                    <Button type="button" variant="outline" onClick={() => form.setData('buttons', data.buttons.filter((_, i) => i !== index))}>{t('templates.remove')}</Button>
                </div>)}
                <Button type="button" variant="outline" disabled={data.buttons.length >= 10} onClick={() => form.setData('buttons', [...data.buttons, { type: 'QUICK_REPLY', text: '', value: '', example: '' }])}>{t('templates.add_button')}</Button>
            </fieldset>
            {Object.entries(form.errors).filter(([key]) => key.startsWith('buttons.') || key.startsWith('body_examples.')).map(([key, value]) => <p role="alert" key={key} className="text-sm text-red-600">{key}: {t(value)}</p>)}
            <div className="flex gap-2"><Button disabled={form.processing || imageUpload.processing || (data.header_format === 'IMAGE' && imageUpload.data.file !== null && !data.header_example)}>{t('templates.save_draft')}</Button><Button type="button" variant="outline" disabled={imageUpload.processing} onClick={onCancel}>{t('templates.cancel')}</Button></div>
        </div>
        <Preview components={preview} language={data.language} imageUrl={imageUrl} />
    </form>;
}

export default function Templates({ configured, templates }: Props) {
    const t = useTranslation();
    const [editing, setEditing] = useState<Template | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [search, setSearch] = useState('');
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors;
    const filteredTemplates = templates.filter(template => `${template.name} ${template.language} ${template.category} ${template.status}`.toLowerCase().includes(search.toLowerCase().trim()));
    function closeForm() {
        setEditing(null);
        setShowForm(false);
    }
    function action(url: string, method: 'post' | 'delete') {
        const options = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) };
        if (method === 'post') router.post(url, {}, options); else router.delete(url, options);
    }
    return <AppLayout title={t('templates.title')}>
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div><h1 className="text-xl font-semibold tracking-tight">{t('templates.title')}</h1><p className="mt-1 text-sm text-muted-foreground">{t('templates.description')}</p></div>
            {configured && <div className="flex flex-wrap gap-2"><Button type="button" variant="outline" disabled={busy} onClick={() => action('/templates/sync', 'post')}>{t('templates.sync')}</Button><Button type="button" onClick={() => { setEditing(null); setShowForm(true); }}>{t('templates.create')}</Button></div>}
        </div>
        {!configured && <p role="alert">{t('templates.configure')}</p>}
        {errors.meta && <p role="alert" className="text-sm text-red-600">{t(errors.meta)}</p>}
        {configured && <>
            {showForm && <Panel title={t(editing ? 'templates.edit' : 'templates.create')}><TemplateForm key={editing?.id ?? 'new'} template={editing} onCancel={closeForm} /></Panel>}
            <Panel title={t('templates.list')}>
                <p className="text-sm text-muted-foreground">{t('templates.sync_help')}</p>
                <Input aria-label={t('templates.search')} placeholder={t('templates.search')} value={search} onChange={event => setSearch(event.target.value)} />
                {!templates.length && <p>{t('templates.empty')}</p>}
                {templates.length > 0 && filteredTemplates.length === 0 && <p>{t('templates.no_results')}</p>}
                <div className="grid gap-4 lg:grid-cols-2">{filteredTemplates.map(template => <article key={template.id} className="flex flex-col gap-3 rounded-xl border border-border p-4">
                    <div className="flex flex-wrap items-center gap-2"><h3 className="break-all font-semibold">{template.name}</h3><span className="rounded-full bg-primary/10 px-2 py-1 text-xs">{template.category}</span><span className="rounded-full bg-muted px-2 py-1 text-xs">{template.status}</span><span className="text-xs text-muted-foreground">{template.language}</span></div>
                    {template.reason && <p className="text-sm text-red-600">{template.reason}</p>}
                    <Preview components={template.components} language={template.language} />
                    {template.status === 'DRAFT' && <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" disabled={busy} onClick={() => { setEditing(template); setShowForm(true); window.scrollTo({ top: 0, behavior: 'smooth' }); }}>{t('templates.edit')}</Button>
                        <Button type="button" variant="outline" disabled={busy} onClick={() => { if (confirm(t('templates.confirm_submit'))) action(`/templates/${template.id}/submit`, 'post'); }}>{t('templates.submit')}</Button>
                        <Button type="button" variant="outline" disabled={busy} onClick={() => { if (confirm(t('templates.confirm_delete'))) action(`/templates/${template.id}`, 'delete'); }}>{t('templates.remove')}</Button>
                    </div>}
                    {(template.status === 'SUBMISSION_UNKNOWN' || template.status === 'SUBMITTING') && <Button type="button" variant="outline" className="self-start" disabled={busy} onClick={() => { if (confirm(t('templates.confirm_recover'))) action(`/templates/${template.id}/recover`, 'post'); }}>{t('templates.recover')}</Button>}
                </article>)}</div>
            </Panel>
        </>}
    </AppLayout>;
}
