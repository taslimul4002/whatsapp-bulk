import { Link, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { ArrowLeft, ChevronRight, FileText, Image, MessageSquare, PanelRight, Paperclip, Search, Send, SlidersHorizontal, SquarePen, X } from 'lucide-react';
import { Fragment, useEffect, useLayoutEffect, useRef, useState, type FormEvent } from 'react';
import { Field } from '@/components/form';
import { Button } from '@/components/ui/button';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Page<T> = { data: T[]; prev_page_url: string | null; next_page_url: string | null };
type Conversation = { id: number; customer_phone: string; customer_name: string | null; status: string; assigned_to: number | null; updated_at: string; last_message_body: string | null; last_customer_at: string | null; last_incoming_message_id: number | null; last_read_message_id: number | null };
type Message = { id: number; direction: string; type: string; body: string | null; status: string; failure_reason: string | null; occurred_at: string; has_media: boolean; media_name: string | null; media_mime: string | null };
type Note = { id: number; body: string; author: string | null; created_at: string };
type Filters = { search: string | null; status: string | null; assignee: string | null; unread: string | null; view: string | null };
type ContactMatch = { id: number; name: string; email: string | null; company: string | null; tags: { id: number; name: string }[] };
type QuickReply = { id: number; title: string; body: string };
type TemplateComponent = { type: string; format?: string; text?: string; buttons?: { type: string; text: string; url?: string }[] };
type Template = { id: number; name: string; language: string; components: TemplateComponent[] };
type Props = { conversations: Page<Conversation>; selected: Conversation | null; messages: Page<Message> | null; notes: Page<Note> | null; users: { id: number; name: string }[]; windowOpen: boolean; filters: Filters; quickReplies: QuickReply[]; contactMatches: ContactMatch[]; canViewContacts: boolean; templates: Template[] };

function isUnread(conversation: Conversation) {
    return conversation.last_incoming_message_id !== null && conversation.last_incoming_message_id > (conversation.last_read_message_id ?? 0);
}

function Navigation<T>({ page }: { page: Page<T> }) {
    const t = useTranslation();
    return <div className="flex flex-wrap gap-4 text-sm">
        {page.prev_page_url && <Link className="underline" href={page.prev_page_url}>{t('billing.previous')}</Link>}
        {page.next_page_url && <Link className="underline" href={page.next_page_url}>{t('billing.next')}</Link>}
    </div>;
}

function NewConversation({ onClose }: { onClose: () => void }) {
    const t = useTranslation();
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [contacts, setContacts] = useState<Page<{ id: number; name: string; phone: string; opted_in: boolean }> | null>(null);
    const [error, setError] = useState(false);
    const form = useForm({ contact_id: 0 });
    useEffect(() => {
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            setError(false);
            try {
                const params = new URLSearchParams({ search, page: String(page) });
                const response = await fetch(`/inbox/contacts?${params}`, { signal: controller.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Contact search failed');
                const result: Page<{ id: number; name: string; phone: string; opted_in: boolean }> = await response.json();
                setContacts(result);
            } catch (exception) {
                if (!controller.signal.aborted) {
                    console.error(exception);
                    setError(true);
                }
            }
        }, 250);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [search, page]);
    useEffect(() => {
        const closeOnEscape = (event: KeyboardEvent) => { if (event.key === 'Escape') onClose(); };
        document.addEventListener('keydown', closeOnEscape);
        return () => document.removeEventListener('keydown', closeOnEscape);
    }, [onClose]);

    return <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm">
        <section role="dialog" aria-modal="true" aria-labelledby="inbox-new-title" className="flex max-h-[85vh] w-full max-w-lg flex-col gap-4 overflow-hidden rounded-2xl border border-border bg-card p-5 shadow-xl">
            <div className="flex items-center justify-between gap-3"><h2 id="inbox-new-title" className="text-lg font-semibold">{t('inbox.new_message')}</h2>
                <Button type="button" variant="ghost" size="icon" aria-label={t('common.close_menu')} onClick={onClose}><X size={18} /></Button>
            </div>
            <p className="text-sm text-muted-foreground">{t('inbox.new_message_help')}</p>
            <div className="relative"><Search size={18} aria-hidden="true" className="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                <input autoFocus aria-label={t('inbox.search')} placeholder={t('inbox.search')} className="h-11 w-full rounded-xl border border-border bg-muted ps-10 pe-3 outline-primary" value={search} maxLength={100} onChange={event => { setContacts(null); setSearch(event.target.value); setPage(1); }} />
            </div>
            {error && <p role="alert" className="text-sm text-destructive">{t('inbox.load_contacts_failed')}</p>}
            {form.errors.contact_id && <p role="alert" className="text-sm text-destructive">{t(form.errors.contact_id)}</p>}
            <div className="min-h-40 flex-1 overflow-y-auto">
                {!contacts && !error && <p className="text-sm text-muted-foreground">{t('inbox.loading')}</p>}
                {contacts && contacts.data.length === 0 && <p className="text-sm text-muted-foreground">{t('inbox.no_contacts')}</p>}
                {contacts?.data.map(contact => <button key={contact.id} type="button" disabled={form.processing}
                    className="flex w-full items-center gap-3 rounded-lg p-3 text-start hover:bg-muted disabled:opacity-50"
                    onClick={() => { form.transform(() => ({ contact_id: contact.id })); form.post('/inbox/conversations', { onSuccess: onClose }); }}>
                    <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted font-medium">{contact.name.charAt(0).toLocaleUpperCase()}</span>
                    <span className="min-w-0"><span className="block truncate font-medium">{contact.name}</span><span className="block text-sm text-muted-foreground" dir="ltr">{contact.phone}</span></span>
                    <ChevronRight size={18} className="ms-auto shrink-0 text-muted-foreground rtl:rotate-180" />
                </button>)}
            </div>
            <div className="flex items-center justify-between gap-3 border-t border-border pt-4">
                <div className="flex gap-3 text-sm">{contacts?.prev_page_url && <button type="button" className="underline" onClick={() => { setContacts(null); setPage(page - 1); }}>{t('billing.previous')}</button>}
                    {contacts?.next_page_url && <button type="button" className="underline" onClick={() => { setContacts(null); setPage(page + 1); }}>{t('billing.next')}</button>}</div>
                <Button type="button" variant="outline" onClick={onClose}>{t('contacts.cancel')}</Button>
            </div>
        </section>
    </div>;
}

function variableNames(text: string) {
    const names = [...new Set([...text.matchAll(/\{\{([a-zA-Z_][a-zA-Z0-9_]*|\d+)\}\}/g)].map(match => match[1]))];
    if (names.every(name => /^\d+$/.test(name))) names.sort((first, second) => Number(first) - Number(second));
    return names.slice(0, 20);
}

function TemplateComposer({ conversation, templates, onClose }: { conversation: Conversation; templates: Template[]; onClose: () => void }) {
    const t = useTranslation();
    const fileInput = useRef<HTMLInputElement>(null);
    const form = useForm({ request_id: crypto.randomUUID(), template_id: '', values: { header: [] as string[], body: [] as string[], buttons: [] as string[] }, file: null as File | null });
    const template = templates.find(item => String(item.id) === form.data.template_id);
    const header = template?.components.find(item => item.type.toUpperCase() === 'HEADER');
    const body = template?.components.find(item => item.type.toUpperCase() === 'BODY');
    const buttons = template?.components.find(item => item.type.toUpperCase() === 'BUTTONS')?.buttons?.filter(item => item.type === 'URL' && variableNames(item.url ?? '').length > 0) ?? [];
    const mediaFormat = header?.format?.toUpperCase();
    const mediaRequired = mediaFormat === 'IMAGE' || mediaFormat === 'VIDEO' || mediaFormat === 'DOCUMENT';
    const accept = mediaFormat === 'IMAGE' ? 'image/jpeg,image/png' : mediaFormat === 'VIDEO' ? 'video/mp4,video/3gpp' : '.pdf,.txt,.doc,.docx,.xls,.xlsx,.ppt,.pptx';

    function chooseTemplate(id: string) {
        const selected = templates.find(item => String(item.id) === id);
        const selectedHeader = selected?.components.find(item => item.type.toUpperCase() === 'HEADER');
        const selectedBody = selected?.components.find(item => item.type.toUpperCase() === 'BODY');
        const selectedButtons = selected?.components.find(item => item.type.toUpperCase() === 'BUTTONS')?.buttons?.filter(item => item.type === 'URL' && variableNames(item.url ?? '').length > 0) ?? [];
        form.setData({ ...form.data, template_id: id, values: {
            header: Array(variableNames(selectedHeader?.text ?? '').length).fill(''),
            body: Array(variableNames(selectedBody?.text ?? '').length).fill(''),
            buttons: Array(selectedButtons.length).fill(''),
        }, file: null });
        form.clearErrors();
        if (fileInput.current) fileInput.current.value = '';
    }
    function updateValue(part: 'header' | 'body' | 'buttons', index: number, value: string) {
        const values = [...form.data.values[part]];
        values[index] = value;
        form.setData('values', { ...form.data.values, [part]: values });
    }
    function preview(component: TemplateComponent) {
        const part = component.type.toUpperCase() === 'HEADER' ? 'header' : 'body';
        const names = variableNames(component.text ?? '');
        return (component.text ?? '').replace(/\{\{([a-zA-Z_][a-zA-Z0-9_]*|\d+)\}\}/g, (match, name: string) => form.data.values[part][names.indexOf(name)] || match);
    }

    return <form className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4" onSubmit={event => {
        event.preventDefault();
        form.post(`/inbox/${conversation.id}/templates`, { preserveScroll: true, onSuccess: onClose });
    }}>
        <div className="flex items-center justify-between gap-3"><h3 className="font-semibold">{t('inbox.select_template')}</h3>
            <Button type="button" variant="ghost" size="icon" aria-label={t('common.close_menu')} onClick={onClose}><X size={18} /></Button></div>
        <Field label={t('inbox.template')} error={form.errors.template_id && t(form.errors.template_id)}>
            <SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={form.data.template_id} onChange={event => chooseTemplate(event.target.value)} required>
                <option value="">{t('inbox.select_template')}</option>{templates.map(item => <option key={item.id} value={item.id}>{item.name} ({item.language})</option>)}
            </SearchableSelect>
        </Field>
        {templates.length === 0 && <p className="text-sm text-muted-foreground">{t('inbox.no_templates')}</p>}
        {template && <div dir="auto" className="whitespace-pre-wrap break-words rounded-lg bg-muted p-3 text-sm">
            {template.components.map((component, index) => <div key={index}>{['HEADER', 'BODY'].includes(component.type.toUpperCase()) ? preview(component) : component.text}
                {component.buttons?.map((button, buttonIndex) => <p key={buttonIndex}>{button.text}</p>)}</div>)}
        </div>}
        {(['header', 'body'] as const).map(part => form.data.values[part].map((value, index) => <Field key={`${part}-${index}`} label={`${t(`inbox.template_${part}`)} ${variableNames((part === 'header' ? header : body)?.text ?? '')[index]}`}>
            <input className="h-10 rounded-lg border border-border bg-background px-3" required maxLength={255} value={value} onChange={event => updateValue(part, index, event.target.value)} />
        </Field>))}
        {form.data.values.buttons.map((value, index) => <Field key={`button-${index}`} label={`${t('inbox.template_button')} ${buttons[index]?.text ?? index + 1}`}>
            <input className="h-10 rounded-lg border border-border bg-background px-3" required maxLength={255} value={value} onChange={event => updateValue('buttons', index, event.target.value)} />
        </Field>)}
        {form.errors.values && <p role="alert" className="text-sm text-destructive">{t(form.errors.values)}</p>}
        {Object.entries(form.errors).filter(([key]) => key.startsWith('values.')).map(([key, error]) => <p key={key} role="alert" className="text-sm text-destructive">{t(error)}</p>)}
        {mediaRequired && <Field label={t('inbox.template_header_file')} error={form.errors.file && t(form.errors.file)}>
            <input ref={fileInput} type="file" accept={accept} required onChange={event => form.setData('file', event.target.files?.[0] ?? null)} />
        </Field>}
        {form.progress && <progress value={form.progress.percentage} max="100" />}
        <Button disabled={!template || form.processing}>{t('inbox.send')}</Button>
    </form>;
}

function MessageBubble({ conversation, message }: { conversation: Conversation; message: Message }) {
    const t = useTranslation();
    const { locale } = usePage<Shared>().props;
    const url = `/inbox/${conversation.id}/media/${message.id}`;
    const image = ['image', 'sticker'].includes(message.type) || (message.type === 'template' && message.media_mime?.startsWith('image/'));
    const video = message.type === 'video' || (message.type === 'template' && message.media_mime?.startsWith('video/'));
    const outgoing = message.direction === 'out';
    return <div className={`max-w-[90%] rounded-2xl p-3 shadow-sm sm:max-w-[80%] ${outgoing ? 'ms-auto rounded-ee-md bg-primary text-primary-foreground' : 'me-auto rounded-es-md border border-border bg-card'}`}>
        {message.type === 'template' && <p className={`mb-2 inline-flex rounded px-2 py-0.5 text-xs font-semibold ${outgoing ? 'bg-white/20' : 'bg-muted text-primary'}`}>{t('inbox.template')}</p>}
        {message.has_media && <div className="flex flex-col items-start gap-2">
            {image && <img className="max-h-80 max-w-full rounded-lg" loading="lazy" src={url} alt={t('inbox.media')} />}
            {message.type === 'audio' && <audio className="max-w-full" controls preload="none" src={url}>{t('inbox.media')}</audio>}
            {video && <video className="max-h-80 max-w-full rounded-lg" controls preload="none" src={url} />}
            {message.media_name && <span className="break-all text-sm">{message.media_name}</span>}
            <div className="flex flex-wrap gap-3 text-sm"><a className="underline" href={url} target="_blank" rel="noreferrer">{t('inbox.open_media')}</a>
                <a className="underline" href={`${url}?download=1`} download>{t('inbox.download_media')}</a></div>
        </div>}
        {message.body ? <p dir="auto" className="whitespace-pre-wrap break-words">{message.body}</p> : !message.has_media && <p>{t('inbox.unsupported')} ({message.type})</p>}
        <p className={`mt-2 text-end text-xs ${outgoing ? 'text-white/75' : 'text-muted-foreground'}`}>{new Date(message.occurred_at).toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })} · {t(`inbox.message_${message.status}`)}</p>
        {message.failure_reason && <p role="alert" className={`break-words text-xs ${outgoing ? 'text-white' : 'text-red-600 dark:text-red-400'}`}>{t(message.failure_reason)}</p>}
    </div>;
}

function ConversationDetail({ conversation, messages, notes, users, windowOpen, quickReplies, templates, contactMatches, canViewContacts, backHref }: { conversation: Conversation; messages: Page<Message>; notes: Page<Note>; users: Props['users']; windowOpen: boolean; quickReplies: QuickReply[]; templates: Template[]; contactMatches: ContactMatch[]; canViewContacts: boolean; backHref: string }) {
    const t = useTranslation();
    const { locale, translations } = usePage<Shared>().props;
    const reply = useForm({ body: '', request_id: crypto.randomUUID(), file: null as File | null });
    const note = useForm({ body: '' });
    const attachment = useRef<HTMLInputElement>(null);
    const imageAttachment = useRef<HTMLInputElement>(null);
    const messageList = useRef<HTMLDivElement>(null);
    const followMessages = useRef(true);
    const [selectedQuickReply, setSelectedQuickReply] = useState('');
    const [showTemplates, setShowTemplates] = useState(false);
    const [showDetails, setShowDetails] = useState(() => typeof window !== 'undefined' && window.matchMedia('(min-width: 1280px)').matches);
    const [settingsPending, setSettingsPending] = useState(false);
    const [settingsError, setSettingsError] = useState('');
    const detailsLabel = showDetails
        ? translations['inbox.hide_details'] ?? (locale === 'ar' ? 'إخفاء تفاصيل المحادثة' : 'Hide conversation details')
        : translations['inbox.show_details'] ?? (locale === 'ar' ? 'إظهار تفاصيل المحادثة' : 'Show conversation details');
    useLayoutEffect(() => {
        if (followMessages.current && messageList.current) messageList.current.scrollTop = messageList.current.scrollHeight;
    }, [messages.data]);
    function updateSettings(status: string, assignedTo: string) {
        router.patch(`/inbox/${conversation.id}`, { status, assigned_to: assignedTo }, {
            preserveScroll: true, onStart: () => { setSettingsError(''); setSettingsPending(true); },
            onError: errors => setSettingsError(errors.assigned_to || errors.status || t('inbox.update_failed')),
            onFinish: () => setSettingsPending(false),
        });
    }
    function send(event: FormEvent) {
        event.preventDefault();
        reply.post(`/inbox/${conversation.id}/${reply.data.file ? 'media' : 'messages'}`, { preserveScroll: true, onSuccess: () => {
            reply.setData({ body: '', request_id: crypto.randomUUID(), file: null });
            if (attachment.current) attachment.current.value = '';
            if (imageAttachment.current) imageAttachment.current.value = '';
            setSelectedQuickReply('');
        } });
    }
    const chronologicalMessages = [...messages.data].reverse();
    return <div className={`relative grid min-h-0 min-w-0 flex-1 grid-rows-[auto_minmax(0,1fr)] ${showDetails ? 'xl:grid-cols-[minmax(0,1fr)_18rem]' : 'grid-cols-1'}`}>
        <header className={`flex flex-wrap items-center gap-2 border-b border-border bg-card px-3 py-2 sm:px-4 ${showDetails ? 'xl:col-span-2' : ''}`}>
            <div className="flex min-w-48 flex-1 items-center gap-3">
                <Link href={backHref} className="rounded-lg p-2 hover:bg-muted md:hidden" aria-label={t('inbox.back')}><ArrowLeft className="rtl:rotate-180" size={18} /></Link>
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted font-medium">{(conversation.customer_name || conversation.customer_phone).charAt(0).toLocaleUpperCase()}</span>
                <div className="min-w-0"><h2 className="truncate font-semibold">{conversation.customer_name || conversation.customer_phone}</h2><p className="text-sm text-muted-foreground" dir="ltr">+{conversation.customer_phone}</p></div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <Button type="button" variant="ghost" size="icon" className={showDetails ? 'shrink-0 text-primary' : 'shrink-0'} aria-label={detailsLabel} title={detailsLabel} aria-expanded={showDetails} aria-controls={showDetails ? 'conversation-details' : undefined} onClick={() => setShowDetails(!showDetails)}><PanelRight className="rtl:scale-x-[-1]" size={18} /></Button>
                <div className="w-36 [&>span]:w-full"><SearchableSelect aria-label={t('inbox.status')} disabled={settingsPending} className="h-10 rounded-lg border border-border bg-card px-3" value={conversation.status} onChange={event => updateSettings(event.target.value, conversation.assigned_to === null ? '' : String(conversation.assigned_to))}>
                    <option value="open">{t('inbox.open')}</option><option value="pending">{t('inbox.pending')}</option><option value="closed">{t('inbox.closed')}</option>
                </SearchableSelect></div>
                <div className="w-36 [&>span]:w-full"><SearchableSelect aria-label={t('inbox.assignee')} disabled={settingsPending} className="h-10 rounded-lg border border-border bg-card px-3" value={conversation.assigned_to === null ? '' : String(conversation.assigned_to)} onChange={event => updateSettings(conversation.status, event.target.value)}>
                    <option value="">{t('inbox.unassigned')}</option>{users.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}
                </SearchableSelect></div>
            </div>
            {settingsError && <p role="alert" className="w-full text-sm text-destructive">{t(settingsError)}</p>}
        </header>
        <section className={`flex min-h-0 min-w-0 flex-col border-border ${showDetails ? 'xl:border-e' : ''}`}>
            <div ref={messageList} onScroll={event => {
                const element = event.currentTarget;
                followMessages.current = element.scrollHeight - element.scrollTop - element.clientHeight < 80;
            }} className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto bg-background p-4 sm:px-6">
                {isUnread(conversation) && <div><Button variant="outline" type="button" onClick={() => router.post(`/inbox/${conversation.id}/read`, { message_id: conversation.last_incoming_message_id }, { preserveScroll: true })}>{t('inbox.mark_read_shared')}</Button></div>}
                <Navigation page={messages} />
                {chronologicalMessages.map((message, index) => {
                    const date = new Date(message.occurred_at).toLocaleDateString(locale, { year: 'numeric', month: 'long', day: 'numeric' });
                    const previous = chronologicalMessages[index - 1];
                    const previousDate = previous && new Date(previous.occurred_at).toLocaleDateString(locale, { year: 'numeric', month: 'long', day: 'numeric' });
                    return <Fragment key={message.id}>
                        {date !== previousDate && <div className="mx-auto rounded-full bg-muted px-3 py-1 text-xs text-muted-foreground">{date}</div>}
                        <MessageBubble conversation={conversation} message={message} />
                    </Fragment>;
                })}
            </div>
            <div className="flex max-h-[60%] shrink-0 flex-col gap-3 overflow-y-auto border-t border-border bg-card p-4">
                <p className="text-xs text-muted-foreground">{windowOpen ? t('inbox.window_open') : t('inbox.window_closed_templates')}</p>
                {showTemplates ? <TemplateComposer conversation={conversation} templates={templates} onClose={() => setShowTemplates(false)} /> : <form className="flex flex-col gap-2" onSubmit={send}>
                    {quickReplies.length > 0 && <Field label={t('inbox.quick_reply')}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={selectedQuickReply} onChange={event => {
                        setSelectedQuickReply(event.target.value);
                        const selected = quickReplies.find(item => String(item.id) === event.target.value);
                        if (selected) reply.setData('body', selected.body);
                    }}><option value="">{t('inbox.select_quick_reply')}</option>{quickReplies.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}</SearchableSelect></Field>}
                    <Field label={t('inbox.reply')} error={reply.errors.body && t(reply.errors.body)}>
                        <textarea dir="auto" className="min-h-20 rounded-lg border border-border bg-background p-3" value={reply.data.body} onChange={event => reply.setData('body', event.target.value)} maxLength={reply.data.file ? 1024 : 4096} required={!reply.data.file} disabled={!windowOpen || reply.processing} />
                    </Field>
                    {reply.data.file && <div className="flex items-center gap-2 text-sm"><span className="min-w-0 truncate">{reply.data.file.name}</span>
                        <button type="button" className="rounded p-1 hover:bg-muted" aria-label={t('inbox.remove_attachment')} onClick={() => { reply.setData('file', null); if (attachment.current) attachment.current.value = ''; if (imageAttachment.current) imageAttachment.current.value = ''; }}><X size={16} /></button></div>}
                    {reply.errors.file && <p role="alert" className="text-sm text-destructive">{t(reply.errors.file)}</p>}
                    {reply.progress && <progress value={reply.progress.percentage} max="100" />}
                    <div className="flex flex-wrap items-center gap-2">
                        <input ref={attachment} type="file" className="hidden" accept="image/jpeg,image/png,video/mp4,video/3gpp,.pdf,.txt,.doc,.docx,.xls,.xlsx,.ppt,.pptx" onChange={event => { if (imageAttachment.current) imageAttachment.current.value = ''; reply.setData('file', event.target.files?.[0] ?? null); }} />
                        <input ref={imageAttachment} type="file" className="hidden" accept="image/jpeg,image/png" onChange={event => { if (attachment.current) attachment.current.value = ''; reply.setData('file', event.target.files?.[0] ?? null); }} />
                        <Button type="button" variant="outline" size="icon" aria-label={t('inbox.attach_file')} title={t('inbox.attach_file')} disabled={!windowOpen || reply.processing} onClick={() => attachment.current?.click()}><Paperclip size={18} /></Button>
                        <Button type="button" variant="outline" size="icon" aria-label={t('inbox.attach_image')} title={t('inbox.attach_image')} disabled={!windowOpen || reply.processing} onClick={() => imageAttachment.current?.click()}><Image size={18} /></Button>
                        <Button type="button" variant="outline" size="icon" aria-label={t('inbox.select_template')} title={t('inbox.select_template')} onClick={() => setShowTemplates(true)}><FileText size={18} /></Button>
                        <Button className="ms-auto" disabled={!windowOpen || reply.processing}><Send size={16} />{t('inbox.send')}</Button>
                    </div>
                </form>}
                <p className="text-xs text-muted-foreground">{t('inbox.review_help')}</p>
            </div>
        </section>
        {showDetails && <aside id="conversation-details" className="absolute inset-y-0 end-0 z-20 flex w-full max-w-72 min-w-0 flex-col gap-4 overflow-y-auto border-s border-border bg-card p-4 shadow-xl xl:static xl:w-auto xl:max-w-none xl:border-0 xl:shadow-none">
            <div className="relative flex flex-col items-center gap-3 pt-2 text-center"><span className="flex size-16 items-center justify-center rounded-full bg-muted text-xl font-semibold">{(conversation.customer_name || conversation.customer_phone).charAt(0).toLocaleUpperCase()}</span><div className="min-w-0"><h3 className="truncate font-semibold">{conversation.customer_name || conversation.customer_phone}</h3><p className="mt-2 text-sm text-muted-foreground" dir="ltr">+{conversation.customer_phone}</p></div>
                <Button type="button" variant="ghost" size="icon" className="absolute end-0 top-0 shrink-0 xl:hidden" aria-label={t('common.close_menu')} onClick={() => setShowDetails(false)}><X size={18} /></Button></div>
            {canViewContacts && <div className="flex flex-col gap-2 border-t border-border pt-4">
                <h3 className="font-semibold">{t('inbox.matching_contacts')}</h3>
                <p className="text-sm text-muted-foreground">{t('inbox.matching_contacts_help')}</p>
                {contactMatches.length === 0 && <p className="text-sm text-muted-foreground">{t('inbox.no_matching_contacts')}</p>}
                {contactMatches.map(contact => <div key={contact.id} className="rounded-lg bg-muted p-3 text-sm">
                    <Link className="font-medium underline" href={`/contacts/${contact.id}/profile`}>{contact.name}</Link>
                    {contact.company && <p>{contact.company}</p>}{contact.email && <p className="break-all">{contact.email}</p>}
                    <p>{contact.tags.map(tag => tag.name).join(', ')}</p>
                </div>)}
            </div>}
            <div className="flex flex-col gap-3 border-t border-border pt-4">
                <h3 className="font-semibold">{t('inbox.notes')}</h3>
                <form className="flex flex-col gap-2" onSubmit={event => { event.preventDefault(); note.post(`/inbox/${conversation.id}/notes`, { preserveScroll: true, onSuccess: () => note.reset() }); }}>
                    <Field label={t('inbox.add_note')} error={note.errors.body}><textarea dir="auto" className="min-h-20 rounded-lg border border-border bg-background p-3" value={note.data.body} onChange={event => note.setData('body', event.target.value)} maxLength={4000} required /></Field>
                    <Button disabled={note.processing}>{t('inbox.add_note')}</Button>
                </form>
                {notes.data.map(item => <div key={item.id} className="rounded-lg bg-muted p-3"><p dir="auto" className="whitespace-pre-wrap break-words">{item.body}</p><p className="text-xs text-muted-foreground">{item.author ?? t('inbox.deleted_user')} · {new Date(item.created_at).toLocaleString(locale)}</p></div>)}
                <Navigation page={notes} />
            </div>
        </aside>}
    </div>;
}

export default function Inbox({ conversations, selected, messages, notes, users, windowOpen, filters, quickReplies, contactMatches, canViewContacts, templates }: Props) {
    const t = useTranslation();
    const [newConversation, setNewConversation] = useState(false);
    const filter = useForm({ search: filters.search ?? '', status: filters.status ?? '', assignee: filters.assignee ?? '', unread: filters.unread ?? '', view: filters.view ?? '' });
    const params = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const query = params.toString();
    const activeFilters = [filter.data.status, filter.data.assignee, filter.data.unread, filter.data.view].filter(Boolean).length;
    const quickFilter = activeFilters > 1 ? 'custom' : filter.data.status || (filter.data.assignee === 'unassigned' ? 'unassigned' : filter.data.assignee ? 'custom' : '') || (filter.data.unread ? 'unread' : '') || filter.data.view || 'all';
    function selectQuickFilter(value: string) {
        const next = {
            search: filter.data.search,
            status: ['open', 'pending', 'closed'].includes(value) ? value : '',
            assignee: value === 'unassigned' ? value : '',
            unread: value === 'unread' ? '1' : '',
            view: ['waiting', 'closing'].includes(value) ? value : '',
        };
        filter.setData(next);
        router.get(selected ? `/inbox/${selected.id}` : '/inbox', next, { preserveState: true, preserveScroll: true, replace: true });
    }
    usePoll(10000, { only: ['conversations', 'selected', 'messages', 'notes', 'users', 'windowOpen', 'contactMatches', 'canViewContacts', 'templates'] });
    const { locale } = usePage<Shared>().props;
    return <AppLayout title={t('inbox.title')} fullHeight>
        <div className="inbox-shell flex min-h-0 flex-1 flex-col bg-card">
        {newConversation && <NewConversation onClose={() => setNewConversation(false)} />}
        <div className="flex min-h-0 min-w-0 flex-1">
            <aside className={`${selected ? 'hidden md:flex' : 'flex'} w-full shrink-0 flex-col border-border md:w-72 md:border-e lg:w-80`}>
            <form className="flex flex-col gap-3 border-b border-border p-3" onSubmit={event => { event.preventDefault(); filter.get(selected ? `/inbox/${selected.id}` : '/inbox'); }}>
                <div className="flex items-center gap-2">
                    <div className="relative min-w-0 flex-1">
                        <Search size={18} aria-hidden="true" className="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                        <input aria-label={t('inbox.search')} placeholder={t('inbox.search')} className="h-10 w-full rounded-xl border border-border bg-muted ps-10 pe-3 text-sm" maxLength={100} value={filter.data.search} onChange={event => filter.setData('search', event.target.value)} />
                    </div>
                    <Button type="submit" variant="ghost" size="icon" aria-label={t('inbox.apply_filters')} title={t('inbox.apply_filters')} disabled={filter.processing}><Search size={18} /></Button>
                    {canViewContacts && <Button type="button" variant="outline" size="icon" aria-label={t('inbox.new_message')} title={t('inbox.new_message')} onClick={() => setNewConversation(true)}><SquarePen size={18} /></Button>}
                </div>
                {filter.errors.search && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{t(filter.errors.search)}</p>}
                <div className="flex items-center gap-2">
                <div className="min-w-0 flex-1 [&>span]:w-full">
                    <SearchableSelect aria-label={t('inbox.conversation_filter')} className="h-9 rounded-lg border border-border bg-card px-3 text-sm" value={quickFilter} onChange={event => selectQuickFilter(event.target.value)}>
                        <option value="all">{t('inbox.all')}</option><option value="unread">{t('inbox.unread')}</option><option value="waiting">{t('inbox.waiting_reply')}</option>
                        <option value="unassigned">{t('inbox.unassigned')}</option><option value="closing">{t('inbox.window_closing')}</option>
                        <option value="open">{t('inbox.open')}</option><option value="pending">{t('inbox.pending')}</option><option value="closed">{t('inbox.closed')}</option>
                        <option value="custom" disabled>{t('inbox.more_filters')}</option>
                    </SearchableSelect>
                </div>
                <details className="relative">
                    <summary aria-label={t('inbox.more_filters')} title={t('inbox.more_filters')} className="flex size-9 cursor-pointer list-none items-center justify-center rounded-lg border border-border text-muted-foreground hover:bg-muted"><SlidersHorizontal size={17} /></summary>
                    <div className="absolute end-0 top-full z-30 mt-2 flex w-64 max-w-[calc(100vw-3rem)] flex-col gap-3 rounded-xl border border-border bg-card p-4 shadow-xl">
                        <Field label={t('inbox.status')} error={filter.errors.status}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={filter.data.status} onChange={event => filter.setData('status', event.target.value)}><option value="">{t('inbox.all_statuses')}</option><option value="open">{t('inbox.open')}</option><option value="pending">{t('inbox.pending')}</option><option value="closed">{t('inbox.closed')}</option></SearchableSelect></Field>
                        <Field label={t('inbox.assignee')} error={filter.errors.assignee}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={filter.data.assignee} onChange={event => filter.setData('assignee', event.target.value)}><option value="">{t('inbox.all_assignees')}</option><option value="mine">{t('inbox.assigned_to_me')}</option><option value="unassigned">{t('inbox.unassigned')}</option></SearchableSelect></Field>
                        <Field label={t('inbox.conversation_filter')}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={filter.data.view} onChange={event => filter.setData('view', event.target.value)}><option value="">{t('inbox.all')}</option><option value="waiting">{t('inbox.waiting_reply')}</option><option value="closing">{t('inbox.window_closing')}</option></SearchableSelect></Field>
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={filter.data.unread === '1'} onChange={event => filter.setData('unread', event.target.checked ? '1' : '')} />{t('inbox.unread_only')}</label>
                        <Button disabled={filter.processing}>{t('inbox.apply_filters')}</Button>
                    </div>
                </details>
                </div>
            </form>
                <div className="flex min-h-0 flex-1 flex-col overflow-y-auto">
                    {conversations.data.length === 0 && <p className="p-4 text-sm text-muted-foreground">{t('inbox.empty')}</p>}
                    {conversations.data.map(item => <Link key={item.id} href={`/inbox/${item.id}${query ? `?${query}` : ''}`} className={`flex items-center gap-3 border-b border-border/60 px-3 py-4 hover:bg-muted ${selected?.id === item.id ? 'bg-muted' : ''}`}>
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted font-medium">{(item.customer_name || item.customer_phone).charAt(0).toLocaleUpperCase()}</span>
                        <span className="min-w-0 flex-1"><span className="flex items-center justify-between gap-2"><span className="truncate text-sm font-semibold">{item.customer_name || item.customer_phone}</span><time className="shrink-0 text-xs text-muted-foreground" dateTime={item.updated_at}>{new Date(item.updated_at).toLocaleDateString(locale, { month: 'short', day: 'numeric' })}</time></span><span className="mt-1 flex items-center gap-2"><span dir="auto" className="min-w-0 flex-1 truncate text-xs text-muted-foreground">{item.last_message_body || item.customer_phone}</span>{isUnread(item) && <span className="size-2 shrink-0 rounded-full bg-primary" title={t('inbox.unread')} aria-label={t('inbox.unread')} />}</span></span>
                    </Link>)}
                </div>
                <div className="p-3"><Navigation page={conversations} /></div>
            </aside>
            {selected && messages && notes ? <ConversationDetail key={selected.id} conversation={selected} messages={messages} notes={notes} users={users} windowOpen={windowOpen} quickReplies={quickReplies} templates={templates} contactMatches={contactMatches} canViewContacts={canViewContacts} backHref={`/inbox${query ? `?${query}` : ''}`} />
                : <div className="hidden flex-1 flex-col items-center justify-center gap-3 bg-muted/30 p-6 text-center text-muted-foreground md:flex"><MessageSquare size={36} /><p>{t('inbox.select')}</p></div>}
        </div>
        </div>
    </AppLayout>;
}
