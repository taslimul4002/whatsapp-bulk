import { SearchableSelect } from '@/components/ui/searchable-select';
import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { Field, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Page<T> = { data: T[]; prev_page_url: string | null; next_page_url: string | null };
type Conversation = { id: number; customer_phone: string; customer_name: string | null; status: string; assigned_to: number | null; last_customer_at: string | null; last_incoming_message_id: number | null; last_read_message_id: number | null };
type Message = { id: number; direction: string; type: string; body: string | null; status: string; failure_reason: string | null; occurred_at: string };
type Note = { id: number; body: string; author: string | null; created_at: string };
type Filters = { search: string | null; status: string | null; assignee: string | null; unread: string | null };
type ContactMatch = { id: number; name: string; email: string | null; company: string | null; tags: { id: number; name: string }[] };
type QuickReply = { id: number; title: string; body: string };
type Props = { conversations: Page<Conversation>; selected: Conversation | null; messages: Page<Message> | null; notes: Page<Note> | null; users: { id: number; name: string }[]; windowOpen: boolean; filters: Filters; quickReplies: QuickReply[]; contactMatches: ContactMatch[]; canViewContacts: boolean };

function isUnread(conversation: Conversation) {
    return conversation.last_incoming_message_id !== null && conversation.last_incoming_message_id > (conversation.last_read_message_id ?? 0);
}

function Navigation<T>({ page }: { page: Page<T> }) {
    const t = useTranslation();
    return <div className="flex gap-4 text-sm">
        {page.prev_page_url && <Link href={page.prev_page_url}>{t('billing.previous')}</Link>}
        {page.next_page_url && <Link href={page.next_page_url}>{t('billing.next')}</Link>}
    </div>;
}

function Detail({ conversation, messages, notes, users, windowOpen, quickReplies }: { conversation: Conversation; messages: Page<Message>; notes: Page<Note>; users: Props['users']; windowOpen: boolean; quickReplies: QuickReply[] }) {
    const t = useTranslation();
    const settings = useForm({ status: conversation.status, assigned_to: conversation.assigned_to === null ? '' : String(conversation.assigned_to) });
    const reply = useForm({ body: '', request_id: crypto.randomUUID() });
    const [selectedQuickReply, setSelectedQuickReply] = useState('');
    const note = useForm({ body: '' });
    useEffect(() => {
        if (!settings.isDirty) {
            const values = { status: conversation.status, assigned_to: conversation.assigned_to === null ? '' : String(conversation.assigned_to) };
            settings.setDefaults(values);
            settings.setData(values);
        }
    }, [conversation.status, conversation.assigned_to]);
    function send(event: FormEvent) {
        event.preventDefault();
        reply.post(`/inbox/${conversation.id}/messages`, { preserveScroll: true, onSuccess: () => {
            reply.setData({ body: '', request_id: crypto.randomUUID() });
            setSelectedQuickReply('');
        } });
    }
    return <div className="flex min-w-0 flex-col gap-4">
        <Panel title={`${conversation.customer_name || conversation.customer_phone} (${conversation.customer_phone})`}>
            {isUnread(conversation) && <div><Button variant="outline" type="button" onClick={() => router.post(`/inbox/${conversation.id}/read`, { message_id: conversation.last_incoming_message_id }, { preserveScroll: true })}>{t('inbox.mark_read_shared')}</Button></div>}
            <form className="flex flex-wrap items-end gap-3" onSubmit={event => { event.preventDefault(); settings.patch(`/inbox/${conversation.id}`, { preserveScroll: true }); }}>
                <Field label={t('inbox.status')} error={settings.errors.status}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={settings.data.status} onChange={event => settings.setData('status', event.target.value)}>
                    <option value="open">{t('inbox.open')}</option><option value="closed">{t('inbox.closed')}</option>
                </SearchableSelect></Field>
                <Field label={t('inbox.assignee')} error={settings.errors.assigned_to && t(settings.errors.assigned_to)}><SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={settings.data.assigned_to} onChange={event => settings.setData('assigned_to', event.target.value)}>
                    <option value="">{t('inbox.unassigned')}</option>{users.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}
                </SearchableSelect></Field>
                <Button disabled={settings.processing}>{t('common.save')}</Button>
            </form>
            <p className="text-sm text-muted-foreground">{windowOpen ? t('inbox.window_open') : t('inbox.window_closed')}</p>
            <div className="flex flex-col gap-3">
                {[...messages.data].reverse().map(message => <div key={message.id} className={`rounded-lg p-3 ${message.direction === 'out' ? 'bg-primary/10' : 'bg-muted'}`}>
                    {message.direction === 'in' && ['image', 'sticker', 'audio', 'video', 'document'].includes(message.type) ? <div className="flex flex-col items-start gap-2">
                        {['image', 'sticker'].includes(message.type) && <img className="max-h-80 max-w-full rounded-lg" loading="lazy" src={`/inbox/${conversation.id}/media/${message.id}`} alt={t('inbox.media')} />}
                        {message.type === 'audio' && <audio controls preload="none" src={`/inbox/${conversation.id}/media/${message.id}`}>{t('inbox.media')}</audio>}
                        {message.type === 'video' && <video className="max-h-80 max-w-full" controls preload="none" src={`/inbox/${conversation.id}/media/${message.id}`} />}
                        <a className="text-sm underline" href={`/inbox/${conversation.id}/media/${message.id}`} target="_blank" rel="noreferrer">{t('inbox.open_media')}</a>
                        {message.body && <p className="whitespace-pre-wrap break-words">{message.body}</p>}
                    </div> : <p className="whitespace-pre-wrap break-words">{message.body ?? `${t('inbox.unsupported')} (${message.type})`}</p>}
                    <p className="text-xs text-muted-foreground">{new Date(message.occurred_at).toLocaleString()} · {t(`inbox.message_${message.status}`)}</p>
                    {message.failure_reason && <p className="break-words text-xs text-destructive">{message.failure_reason}</p>}
                </div>)}
            </div>
            <Navigation page={messages} />
            <form className="flex flex-col gap-2" onSubmit={send}>
                {quickReplies.length > 0 && <Field label={t('inbox.quick_reply')}>
                    <SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={selectedQuickReply} onChange={event => {
                        setSelectedQuickReply(event.target.value);
                        const quickReply = quickReplies.find(item => String(item.id) === event.target.value);
                        if (quickReply) {
                            reply.setData('body', quickReply.body);
                        }
                    }}>
                        <option value="">{t('inbox.select_quick_reply')}</option>
                        {quickReplies.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
                    </SearchableSelect>
                </Field>}
                <Field label={t('inbox.reply')} error={reply.errors.body && t(reply.errors.body)}><textarea className="min-h-24 rounded-lg border border-border bg-card p-3" value={reply.data.body} onChange={event => reply.setData('body', event.target.value)} maxLength={4096} required disabled={!windowOpen} /></Field>
                <Button disabled={!windowOpen || reply.processing}>{t('inbox.send')}</Button>
            </form>
            <p className="text-xs text-muted-foreground">{t('inbox.review_help')}</p>
        </Panel>
        <Panel title={t('inbox.notes')}>
            <form className="flex flex-col gap-2" onSubmit={event => { event.preventDefault(); note.post(`/inbox/${conversation.id}/notes`, { preserveScroll: true, onSuccess: () => note.reset() }); }}>
                <Field label={t('inbox.add_note')} error={note.errors.body}><textarea className="min-h-20 rounded-lg border border-border bg-card p-3" value={note.data.body} onChange={event => note.setData('body', event.target.value)} maxLength={4000} required /></Field>
                <Button disabled={note.processing}>{t('inbox.add_note')}</Button>
            </form>
            {notes.data.map(item => <div key={item.id} className="rounded-lg bg-muted p-3"><p className="whitespace-pre-wrap break-words">{item.body}</p><p className="text-xs text-muted-foreground">{item.author ?? t('inbox.deleted_user')} · {new Date(item.created_at).toLocaleString()}</p></div>)}
            <Navigation page={notes} />
        </Panel>
    </div>;
}

export default function Inbox({ conversations, selected, messages, notes, users, windowOpen, filters, quickReplies, contactMatches, canViewContacts }: Props) {
    const t = useTranslation();
    const filter = useForm({ search: filters.search ?? '', status: filters.status ?? '', assignee: filters.assignee ?? '', unread: filters.unread ?? '' });
    const params = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const query = params.toString();
    usePoll(10000, { only: ['conversations', 'selected', 'messages', 'notes', 'users', 'windowOpen', 'contactMatches', 'canViewContacts'] });
    return <AppLayout title={t('inbox.title')}>
        <h1 className="text-2xl font-semibold">{t('inbox.title')}</h1>
        <p className="text-sm text-muted-foreground">{t('inbox.shared_help')}</p>
        <div className="grid items-start gap-4 lg:grid-cols-[minmax(14rem,1fr)_2fr]">
            <Panel title={t('inbox.conversations')}>
                <form className="flex flex-col gap-3" onSubmit={event => { event.preventDefault(); filter.get(selected ? `/inbox/${selected.id}` : '/inbox'); }}>
                    <Field label={t('inbox.search')} error={filter.errors.search}><input className="h-10 rounded-lg border border-border bg-background px-3" maxLength={100} value={filter.data.search} onChange={event => filter.setData('search', event.target.value)} /></Field>
                    <Field label={t('inbox.status')} error={filter.errors.status}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={filter.data.status} onChange={event => filter.setData('status', event.target.value)}><option value="">{t('inbox.all_statuses')}</option><option value="open">{t('inbox.open')}</option><option value="closed">{t('inbox.closed')}</option></SearchableSelect></Field>
                    <Field label={t('inbox.assignee')} error={filter.errors.assignee}><SearchableSelect className="h-10 rounded-lg border border-border bg-background px-3" value={filter.data.assignee} onChange={event => filter.setData('assignee', event.target.value)}><option value="">{t('inbox.all_assignees')}</option><option value="mine">{t('inbox.assigned_to_me')}</option><option value="unassigned">{t('inbox.unassigned')}</option></SearchableSelect></Field>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={filter.data.unread === '1'} onChange={event => filter.setData('unread', event.target.checked ? '1' : '')} />{t('inbox.unread_only')}</label>
                    <Button disabled={filter.processing}>{t('inbox.apply_filters')}</Button>
                </form>
                {conversations.data.length === 0 && <p>{t('inbox.empty')}</p>}
                {conversations.data.map(item => <Link key={item.id} href={`/inbox/${item.id}${query ? `?${query}` : ''}`} className={`rounded-lg p-2 hover:bg-muted ${selected?.id === item.id ? 'bg-muted' : ''}`}>
                    <span className="block font-medium">{item.customer_name || item.customer_phone} {isUnread(item) && <span className="text-xs text-primary">{t('inbox.unread')}</span>}</span><span className="text-xs text-muted-foreground">{item.customer_phone} · {t(`inbox.${item.status}`)}</span>
                </Link>)}
                <Navigation page={conversations} />
            </Panel>
            {selected && messages && notes ? <div className="flex min-w-0 flex-col gap-4"><Detail key={selected.id} conversation={selected} messages={messages} notes={notes} users={users} windowOpen={windowOpen} quickReplies={quickReplies} />
                {canViewContacts && <Panel title={t('inbox.matching_contacts')}>
                    <p className="text-sm text-muted-foreground">{t('inbox.matching_contacts_help')}</p>
                    {contactMatches.length === 0 && <p>{t('inbox.no_matching_contacts')}</p>}
                    {contactMatches.map(contact => <div key={contact.id} className="rounded-lg bg-muted p-3 text-sm">
                        <Link className="font-medium underline" href={`/contacts/${contact.id}/profile`}>{contact.name}</Link>
                        {contact.company && <p>{contact.company}</p>}{contact.email && <p>{contact.email}</p>}
                        <p>{contact.tags.map(tag => tag.name).join(', ')}</p>
                    </div>)}
                </Panel>}
            </div> : <p>{t('inbox.select')}</p>}
        </div>
    </AppLayout>;
}
