import { Link, router, usePage } from '@inertiajs/react';
import { ArrowDownLeft, ArrowUpRight, ArrowUpRight as ExternalArrow, Clock3, ContactRound, Download, Inbox, Megaphone, MessageCircle, MessagesSquare, UserRoundCheck, UsersRound } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Activity = { date: string; incoming: number; outgoing: number };
type Props = {
    broadcastCount: number;
    statuses: { status: string; total: number }[];
    days: number;
    inboxStats: { newConversations: number; openConversations: number; unassignedConversations: number; incomingMessages: number; outgoingMessages: number; activity: Activity[]; waitingCount: number; closingCount: number; waitingConversations: { id: number; name: string | null; phone: string; lastCustomerAt: string | null }[] } | null;
    contactStats: { total: number; optedIn: number } | null;
    recentBroadcasts: { id: number; name: string; total: number; delivered: number; read: number; failed: number }[] | null;
};

const card = 'rounded-2xl border border-border/80 bg-card shadow-sm';

function Section({ title, description, action, children }: { title: string; description: string; action?: ReactNode; children: ReactNode }) {
    return <section className={`${card} min-w-0 p-5`}>
        <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div><h2 className="font-semibold tracking-tight">{title}</h2><p className="mt-1 text-sm text-muted-foreground">{description}</p></div>
            {action}
        </div>
        {children}
    </section>;
}

function Metric({ label, value, detail, icon: Icon }: { label: string; value: string; detail: string; icon: ComponentType<{ size?: number; className?: string }> }) {
    return <div className={`${card} min-w-0 p-4 sm:p-5`}>
        <div className="flex items-start justify-between gap-3">
            <p className="text-sm font-medium text-muted-foreground">{label}</p>
            <span className="rounded-xl bg-primary/10 p-2 text-primary"><Icon size={18} /></span>
        </div>
        <p className="mt-3 text-3xl font-semibold tracking-tight">{value}</p>
        <p className="mt-2 text-xs text-muted-foreground">{detail}</p>
    </div>;
}

function ProgressRing({ segments, total, value, label }: { segments: { key: string; count: number; color: string }[]; total: number; value: string; label: string }) {
    return <div className="relative mx-auto my-5 flex size-36 items-center justify-center">
        <svg viewBox="0 0 100 100" className="size-full -rotate-90" aria-hidden="true">
            <circle cx="50" cy="50" r="42" fill="none" strokeWidth="10" className="stroke-muted" />
            {total > 0 && segments.map((segment, index) => {
                const start = segments.slice(0, index).reduce((sum, item) => sum + item.count, 0) / total * 360;
                const share = segment.count / total * 100;
                return <circle key={segment.key} cx="50" cy="50" r="42" fill="none" strokeWidth="10" pathLength="100"
                    className={segment.color} strokeDasharray={`${share} ${100 - share}`} transform={`rotate(${start} 50 50)`} />;
            })}
        </svg>
        <div className="absolute inset-0 flex flex-col items-center justify-center text-center">
            <span className="text-2xl font-semibold tracking-tight">{value}</span>
            <span className="max-w-24 text-xs text-muted-foreground">{label}</span>
        </div>
    </div>;
}

export default function Dashboard({ broadcastCount, statuses, days, inboxStats, contactStats, recentBroadcasts }: Props) {
    const t = useTranslation();
    const { auth, locale } = usePage<Shared>().props;
    const number = new Intl.NumberFormat(locale);
    const isAdmin = auth.user?.type === 'admin';
    const statusTotal = statuses.reduce((sum, item) => sum + Number(item.total), 0);
    const statusColors: Record<string, { dot: string; stroke: string }> = {
        pending: { dot: 'bg-amber-400', stroke: 'stroke-amber-400' }, sending: { dot: 'bg-blue-400', stroke: 'stroke-blue-400' },
        sent: { dot: 'bg-sky-500', stroke: 'stroke-sky-500' }, delivered: { dot: 'bg-emerald-500', stroke: 'stroke-emerald-500' },
        read: { dot: 'bg-violet-500', stroke: 'stroke-violet-500' }, failed: { dot: 'bg-red-500', stroke: 'stroke-red-500' },
        review: { dot: 'bg-orange-500', stroke: 'stroke-orange-500' },
    };
    const maxActivity = Math.max(1, ...(inboxStats?.activity.flatMap(day => [day.incoming, day.outgoing]) ?? []));
    const chartPoints = (key: 'incoming' | 'outgoing') => inboxStats?.activity.map((day, index, list) =>
        `${(index / Math.max(1, list.length - 1)) * 100},${94 - (day[key] / maxActivity) * 84}`).join(' ') ?? '';
    const dateLabel = (date: string) => new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));
    const actionLink = (href: string, label: string) => <Link href={href} className="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">{label}<ExternalArrow size={14} className="rtl:-scale-x-100" /></Link>;

    return <AppLayout title={t('dashboard.title')}>
        <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 className="text-xl font-semibold tracking-tight">{t('dashboard.welcome', { name: auth.user?.name ?? '' })}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('dashboard.overview_description')}</p>
            </div>
            {inboxStats && <div role="group" aria-label={t('dashboard.period')} className="flex rounded-xl border border-border bg-card p-1">
                {[7, 30, 90].map(value => <button key={value} type="button" aria-pressed={days === value}
                    onClick={() => router.get('/dashboard', { days: value }, { preserveState: true, preserveScroll: true })}
                    className={`rounded-lg px-3 py-2 text-xs font-medium transition-colors ${days === value ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'}`}>
                    {t('dashboard.days_short', { count: number.format(value) })}
                </button>)}
            </div>}
        </div>

        {inboxStats && <div className="grid gap-3 sm:grid-cols-2">
            {([
                { label: t('dashboard.waiting_reply'), detail: t('dashboard.waiting_reply_help'), count: inboxStats.waitingCount, view: 'waiting', icon: MessageCircle },
                { label: t('dashboard.closing_windows'), detail: t('dashboard.closing_windows_help'), count: inboxStats.closingCount, view: 'closing', icon: Clock3 },
            ] as const).map(({ label, detail, count, view, icon: Icon }) => <Link key={view}
                href={`/inbox?status=open&view=${view}&assignee=&unread=&search=`}
                className={`${card} flex items-center gap-3 p-4 transition-colors hover:border-primary/50`}>
                <span className="rounded-xl bg-primary/10 p-2.5 text-primary"><Icon size={18} /></span>
                <span className="min-w-0 flex-1"><span className="block text-sm font-medium">{number.format(count)} · {label}</span><span className="mt-0.5 block text-xs text-muted-foreground">{detail}</span></span>
                <ExternalArrow size={16} className="shrink-0 text-muted-foreground rtl:-scale-x-100" />
            </Link>)}
        </div>}

        {(inboxStats || contactStats) && <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {inboxStats && <>
                <Metric label={t('dashboard.open_conversations')} value={number.format(inboxStats.openConversations)} detail={t('dashboard.current_snapshot')} icon={Inbox} />
                <Metric label={t('dashboard.unassigned_conversations')} value={number.format(inboxStats.unassignedConversations)} detail={t('dashboard.current_snapshot')} icon={UsersRound} />
                <Metric label={t('dashboard.new_conversations')} value={number.format(inboxStats.newConversations)} detail={t('dashboard.days', { count: number.format(days) })} icon={MessagesSquare} />
            </>}
            {contactStats && <Metric label={t('dashboard.total_contacts')} value={number.format(contactStats.total)} detail={t('dashboard.current_snapshot')} icon={ContactRound} />}
        </div>}

        <div className={`grid min-w-0 gap-4 ${isAdmin ? 'xl:grid-cols-3' : inboxStats && contactStats ? 'xl:grid-cols-2' : ''}`}>
            {inboxStats && <div className="min-w-0">
                <Section title={t('dashboard.message_activity')} description={t('dashboard.message_activity_description')} action={actionLink('/inbox', t('dashboard.open_inbox'))}>
                    <div className="flex flex-wrap gap-5">
                        <div><p className="flex items-center gap-1 text-xs text-muted-foreground"><ArrowDownLeft size={14} className="text-primary" />{t('dashboard.incoming')}</p><p className="mt-1 text-2xl font-semibold">{number.format(inboxStats.incomingMessages)}</p></div>
                        <div><p className="flex items-center gap-1 text-xs text-muted-foreground"><ArrowUpRight size={14} className="text-violet-500" />{t('dashboard.outgoing')}</p><p className="mt-1 text-2xl font-semibold">{number.format(inboxStats.outgoingMessages)}</p></div>
                    </div>
                    {inboxStats.incomingMessages + inboxStats.outgoingMessages === 0
                        ? <div className="mt-5 flex min-h-44 flex-col items-center justify-center rounded-xl border border-dashed border-border bg-muted/20 p-5 text-center"><MessageCircle size={24} className="text-muted-foreground" /><p className="mt-3 text-sm font-medium">{t('dashboard.no_activity')}</p><p className="mt-1 text-xs text-muted-foreground">{t('dashboard.no_activity_help')}</p></div>
                        : <div className="mt-5" dir="ltr">
                            <svg viewBox="0 0 100 100" preserveAspectRatio="none" role="img" aria-label={t('dashboard.message_activity_description')} className="h-44 w-full overflow-visible">
                                {[10, 52, 94].map(y => <line key={y} x1="0" x2="100" y1={y} y2={y} stroke="currentColor" className="text-border" strokeWidth="0.4" />)}
                                <polyline points={chartPoints('incoming')} fill="none" stroke="var(--primary)" strokeWidth="1.2" vectorEffect="non-scaling-stroke" />
                                <polyline points={chartPoints('outgoing')} fill="none" stroke="#8b5cf6" strokeWidth="1.2" vectorEffect="non-scaling-stroke" />
                            </svg>
                            <div className="mt-2 flex justify-between text-xs text-muted-foreground" dir="ltr"><span>{dateLabel(inboxStats.activity[0].date)}</span><span>{dateLabel(inboxStats.activity[inboxStats.activity.length - 1].date)}</span></div>
                            <details className="mt-4 text-sm" dir={locale === 'ar' ? 'rtl' : 'ltr'}>
                                <summary className="cursor-pointer font-medium text-primary">{t('dashboard.view_daily_activity')}</summary>
                                <div className="mt-3 max-h-56 overflow-auto">
                                    <table className="w-full text-start text-xs">
                                        <thead><tr className="border-b border-border text-muted-foreground"><th scope="col" className="p-2 text-start">{t('dashboard.activity_date')}</th><th scope="col" className="p-2 text-end">{t('dashboard.incoming')}</th><th scope="col" className="p-2 text-end">{t('dashboard.outgoing')}</th></tr></thead>
                                        <tbody>{inboxStats.activity.map(day => <tr key={day.date} className="border-b border-border/50"><th scope="row" className="p-2 text-start font-normal">{dateLabel(day.date)}</th><td className="p-2 text-end">{number.format(day.incoming)}</td><td className="p-2 text-end">{number.format(day.outgoing)}</td></tr>)}</tbody>
                                    </table>
                                </div>
                            </details>
                        </div>}
                </Section>
            </div>}
            {isAdmin && <Section title={t('dashboard.broadcast_summary')} description={t('dashboard.recipient_statuses')} action={actionLink('/broadcasts', t('broadcasts.title'))}>
                <div className="flex items-center gap-3"><span className="rounded-xl bg-primary/10 p-3 text-primary"><Megaphone size={20} /></span><div><p className="text-2xl font-semibold">{number.format(broadcastCount)}</p><p className="text-sm text-muted-foreground">{t('dashboard.all_broadcasts')}</p></div></div>
                <ProgressRing total={statusTotal} value={number.format(statusTotal)} label={t('broadcasts.recipients')}
                    segments={statuses.map(item => ({ key: item.status, count: Number(item.total), color: statusColors[item.status]?.stroke ?? 'stroke-slate-400' }))} />
                {statusTotal > 0 ? <>
                    <div className="grid grid-cols-2 gap-3">{statuses.map(item => <div key={item.status} className="flex items-center gap-2 text-xs"><span className={`size-2 shrink-0 rounded-full ${statusColors[item.status]?.dot ?? 'bg-slate-400'}`} /><span className="text-muted-foreground">{t(`broadcasts.status_${item.status}`)}</span><span className="ms-auto font-semibold">{number.format(item.total)}</span></div>)}</div>
                </> : <p className="text-center text-sm text-muted-foreground">{t('dashboard.no_recipients')}</p>}
                <a href="/dashboard/recipients.csv" className="mt-5 inline-flex items-center gap-2 text-xs font-medium text-primary hover:underline"><Download size={14} />{t('dashboard.export_csv')}</a>
            </Section>}
            {contactStats && <Section title={t('dashboard.audience')} description={t('dashboard.audience_description')} action={actionLink('/contacts', t('dashboard.view_contacts'))}>
                <div className="flex items-center gap-4 rounded-xl bg-primary/5 p-4">
                    <span className="rounded-xl bg-primary/10 p-3 text-primary"><UserRoundCheck size={22} /></span>
                    <div><p className="text-2xl font-semibold">{number.format(contactStats.optedIn)}</p><p className="text-sm text-muted-foreground">{t('dashboard.opted_in_contacts')}</p></div>
                </div>
                <ProgressRing total={contactStats.total}
                    value={contactStats.total ? new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 0 }).format(contactStats.optedIn / contactStats.total) : '—'}
                    label={t('dashboard.opted_in_share')}
                    segments={[{ key: 'opted-in', count: contactStats.optedIn, color: 'stroke-primary' }]} />
                <div className="flex justify-between gap-2 text-sm"><span className="text-muted-foreground">{t('dashboard.total_contacts')}</span><span className="font-semibold">{number.format(contactStats.total)}</span></div>
                <p className="mt-3 text-xs text-muted-foreground">{t('dashboard.audience_help')}</p>
            </Section>}
        </div>
        {(inboxStats || recentBroadcasts) && <div className="grid min-w-0 gap-4 lg:grid-cols-2">
            {inboxStats && <Section title={t('dashboard.reply_queue')} description={t('dashboard.reply_queue_description')} action={actionLink('/inbox?status=open&view=waiting&assignee=&unread=&search=', t('dashboard.open_inbox'))}>
                {inboxStats.waitingConversations.length === 0
                    ? <div className="rounded-xl border border-dashed border-border p-8 text-center"><MessageCircle size={22} className="mx-auto text-muted-foreground" /><p className="mt-3 text-sm font-medium">{t('dashboard.reply_queue_empty')}</p><p className="mt-1 text-xs text-muted-foreground">{t('dashboard.reply_queue_empty_help')}</p></div>
                    : <ul className="divide-y divide-border">{inboxStats.waitingConversations.map(conversation => <li key={conversation.id}>
                        <Link href={`/inbox/${conversation.id}?status=&view=&assignee=&unread=&search=`} className="flex items-center justify-between gap-3 rounded-lg py-3 hover:text-primary">
                            <span className="min-w-0"><span className="block truncate text-sm font-medium" dir="auto">{conversation.name || conversation.phone}</span><span className="mt-1 block text-xs text-muted-foreground" dir="auto">{conversation.phone}</span></span>
                            {conversation.lastCustomerAt && <span className="shrink-0 text-xs text-muted-foreground">{new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(conversation.lastCustomerAt))}</span>}
                        </Link>
                    </li>)}</ul>}
            </Section>}
            {recentBroadcasts && <Section title={t('dashboard.recent_broadcasts')} description={t('dashboard.recent_broadcasts_description')} action={actionLink('/broadcasts', t('broadcasts.title'))}>
                {recentBroadcasts.length === 0
                    ? <div className="rounded-xl border border-dashed border-border p-8 text-center"><Megaphone size={22} className="mx-auto text-muted-foreground" /><p className="mt-3 text-sm font-medium">{t('dashboard.no_broadcasts')}</p></div>
                    : <ul className="divide-y divide-border">{recentBroadcasts.map(broadcast => <li key={broadcast.id} className="py-3 first:pt-0 last:pb-0">
                        <Link href={`/broadcasts/${broadcast.id}`} className="block truncate text-sm font-medium hover:text-primary" dir="auto">{broadcast.name}</Link>
                        <div className="mt-2 grid grid-cols-2 gap-2 text-xs text-muted-foreground sm:grid-cols-4">
                            <span>{t('broadcasts.recipients')}: <strong className="text-foreground">{number.format(broadcast.total)}</strong></span>
                            <span>{t('broadcasts.status_delivered')}: <strong className="text-foreground">{number.format(broadcast.delivered)}</strong></span>
                            <span>{t('broadcasts.status_read')}: <strong className="text-foreground">{number.format(broadcast.read)}</strong></span>
                            <span>{t('broadcasts.status_failed')}: <strong className="text-foreground">{number.format(broadcast.failed)}</strong></span>
                        </div>
                    </li>)}</ul>}
            </Section>}
        </div>}
        {!inboxStats && !contactStats && !isAdmin && !recentBroadcasts && <div className={`${card} p-6 text-sm text-muted-foreground`}>{t('dashboard.no_accessible_overview')}</div>}
    </AppLayout>;
}
