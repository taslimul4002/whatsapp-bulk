import { Link, useForm, usePoll } from '@inertiajs/react';
import { useEffect, type FormEvent } from 'react';
import { Field, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Page<T> = { data: T[]; prev_page_url: string | null; next_page_url: string | null };
type Conversation = { id: number; customer_phone: string; customer_name: string | null; status: string; assigned_to: number | null; last_customer_at: string | null };
type Message = { id: number; direction: string; type: string; body: string | null; status: string; occurred_at: string };
type Note = { id: number; body: string; author: string | null; created_at: string };
type Props = { conversations: Page<Conversation>; selected: Conversation | null; messages: Page<Message> | null; notes: Page<Note> | null; users: { id: number; name: string }[]; windowOpen: boolean };

function Navigation<T>({ page }: { page: Page<T> }) {
    const t = useTranslation();
    return <div className="flex gap-4 text-sm">
        {page.prev_page_url && <Link href={page.prev_page_url}>{t('billing.previous')}</Link>}
        {page.next_page_url && <Link href={page.next_page_url}>{t('billing.next')}</Link>}
    </div>;
}

function Detail({ conversation, messages, notes, users, windowOpen }: { conversation: Conversation; messages: Page<Message>; notes: Page<Note>; users: Props['users']; windowOpen: boolean }) {
    const t = useTranslation();
    const settings = useForm({ status: conversation.status, assigned_to: conversation.assigned_to === null ? '' : String(conversation.assigned_to) });
    const reply = useForm({ body: '', request_id: crypto.randomUUID() });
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
        reply.post(`/inbox/${conversation.id}/messages`, { preserveScroll: true, onSuccess: () => reply.setData({ body: '', request_id: crypto.randomUUID() }) });
    }
    return <div className="flex min-w-0 flex-col gap-4">
        <Panel title={`${conversation.customer_name || conversation.customer_phone} (${conversation.customer_phone})`}>
            <form className="flex flex-wrap items-end gap-3" onSubmit={event => { event.preventDefault(); settings.patch(`/inbox/${conversation.id}`, { preserveScroll: true }); }}>
                <Field label={t('inbox.status')} error={settings.errors.status}><select className="h-10 rounded-lg border border-border bg-card px-3" value={settings.data.status} onChange={event => settings.setData('status', event.target.value)}>
                    <option value="open">{t('inbox.open')}</option><option value="closed">{t('inbox.closed')}</option>
                </select></Field>
                <Field label={t('inbox.assignee')} error={settings.errors.assigned_to && t(settings.errors.assigned_to)}><select className="h-10 rounded-lg border border-border bg-card px-3" value={settings.data.assigned_to} onChange={event => settings.setData('assigned_to', event.target.value)}>
                    <option value="">{t('inbox.unassigned')}</option>{users.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}
                </select></Field>
                <Button disabled={settings.processing}>{t('common.save')}</Button>
            </form>
            <p className="text-sm text-muted-foreground">{windowOpen ? t('inbox.window_open') : t('inbox.window_closed')}</p>
            <div className="flex flex-col gap-3">
                {[...messages.data].reverse().map(message => <div key={message.id} className={`rounded-lg p-3 ${message.direction === 'out' ? 'bg-primary/10' : 'bg-muted'}`}>
                    <p className="whitespace-pre-wrap break-words">{message.body ?? `${t('inbox.unsupported')} (${message.type})`}</p>
                    <p className="text-xs text-muted-foreground">{new Date(message.occurred_at).toLocaleString()} · {t(`inbox.message_${message.status}`)}</p>
                </div>)}
            </div>
            <Navigation page={messages} />
            <form className="flex flex-col gap-2" onSubmit={send}>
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

export default function Inbox({ conversations, selected, messages, notes, users, windowOpen }: Props) {
    const t = useTranslation();
    usePoll(10000, { only: ['conversations', 'selected', 'messages', 'notes', 'users', 'windowOpen'] });
    return <AppLayout title={t('inbox.title')}>
        <h1 className="text-2xl font-semibold">{t('inbox.title')}</h1>
        <p className="text-sm text-muted-foreground">{t('inbox.shared_help')}</p>
        <div className="grid items-start gap-4 lg:grid-cols-[minmax(14rem,1fr)_2fr]">
            <Panel title={t('inbox.conversations')}>
                {conversations.data.length === 0 && <p>{t('inbox.empty')}</p>}
                {conversations.data.map(item => <Link key={item.id} href={`/inbox/${item.id}`} className={`rounded-lg p-2 hover:bg-muted ${selected?.id === item.id ? 'bg-muted' : ''}`}>
                    <span className="block font-medium">{item.customer_name || item.customer_phone}</span><span className="text-xs text-muted-foreground">{item.customer_phone} · {t(`inbox.${item.status}`)}</span>
                </Link>)}
                <Navigation page={conversations} />
            </Panel>
            {selected && messages && notes ? <Detail key={selected.id} conversation={selected} messages={messages} notes={notes} users={users} windowOpen={windowOpen} /> : <p>{t('inbox.select')}</p>}
        </div>
    </AppLayout>;
}
