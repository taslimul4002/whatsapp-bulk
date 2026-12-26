import { Link, router, usePage, usePoll } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';
import { dispatchToast } from '@/components/toaster';

type Recipient = { id: number; phone: string; contact_name: string | null; status: string; attempts: number; error: string | null; message_id: string | null };
type Props = { broadcast: { id: number; name: string; template_name: string; template_language: string; scheduled_at: string }; counts: { status: string; total: number }[]; statusFilter: string; recipients: { data: Recipient[]; prev_page_url: string | null; next_page_url: string | null } };

export default function BroadcastReport({ broadcast, counts, recipients, statusFilter }: Props) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;
    usePoll(10000);
    const base = `/broadcasts/${broadcast.id}`;
    const statuses = ['pending', 'sending', 'sent', 'delivered', 'read', 'failed', 'review'];
    const count = (status: string) => counts.find(item => item.status === status)?.total ?? 0;
    const total = counts.reduce((sum, item) => sum + item.total, 0);
    const processed = count('sent') + count('delivered') + count('read') + count('failed');
    const completed = total > 0 && processed === total;
    const summary = [
        { label: t('broadcasts.recipients'), value: total },
        { label: t('broadcasts.status_sent'), value: count('sent') + count('delivered') + count('read') },
        { label: t('broadcasts.status_delivered'), value: count('delivered') + count('read') },
        { label: t('broadcasts.status_read'), value: count('read') },
        { label: t('broadcasts.status_failed'), value: count('failed') },
        { label: t('broadcasts.status_review'), value: count('review') },
    ];
    return <AppLayout title={broadcast.name}>
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="flex flex-col gap-1">
                <h1 className="text-xl font-semibold tracking-tight">{broadcast.name}</h1>
                <p className="text-sm text-muted-foreground">{broadcast.template_name} · {broadcast.template_language} · {t('broadcasts.scheduled_for')}: {broadcast.scheduled_at}</p>
            </div>
            <Link href="/broadcasts" className="text-primary underline">{t('broadcasts.title')}</Link>
        </div>
        {count('failed') > 0 && <p role="status" className="rounded-lg border border-red-300 p-4 text-red-600">{t('broadcasts.result_failures')}</p>}
        {completed && count('failed') === 0 && <p role="status" className="rounded-lg border border-green-300 p-4 text-green-700">{t('broadcasts.result_complete')}</p>}
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">{summary.map(item => <div key={item.label} className="rounded-lg border border-border p-4"><p className="text-sm text-muted-foreground">{item.label}</p><p className="mt-1 text-2xl font-semibold">{item.value}</p></div>)}</div>
        <Panel title={t('broadcasts.report')}>
            <label htmlFor="broadcast-progress" className="text-sm">{t('broadcasts.processed')}: {processed} / {total}</label>
            <progress id="broadcast-progress" className="w-full accent-primary" max={total || 1} value={processed} />
            <p className="text-sm text-muted-foreground">{t('broadcasts.review_help')}</p>
            <select aria-label={t('broadcasts.all_statuses')} className="max-w-full rounded-lg border border-border bg-card p-2" value={statusFilter} onChange={event => router.get(base, event.target.value ? { status: event.target.value } : {}, { preserveState: true, preserveScroll: true })}>
                <option value="">{t('broadcasts.all_statuses')}</option>{statuses.map(status => <option key={status} value={status}>{t(`broadcasts.status_${status}`)} ({count(status)})</option>)}
            </select>
            <ul className="divide-y divide-border">{recipients.data.map(item => <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                <div className="min-w-0"><p className="font-medium">{item.contact_name ?? item.phone}</p><p dir="ltr" className="text-sm text-muted-foreground">{item.phone}</p><p>{t(`broadcasts.status_${item.status}`)} · {t('broadcasts.attempts')}: {item.attempts}</p>{item.error && <p className="break-words text-sm text-red-600">{item.error}</p>}{item.message_id && <p className="break-all text-xs">{item.message_id}</p>}</div>
                {item.status === 'failed' && <Button variant="outline" onClick={() => router.post(`${base}/recipients/${item.id}/retry`, {}, { preserveScroll: true, onError: errors => dispatchToast('error', Object.values(errors).join('\n')) })}>{t('broadcasts.retry')}</Button>}
                {item.status === 'review' && auth.user?.type === 'admin' && <div className="flex flex-wrap gap-2">
                    <Button variant="outline" onClick={() => { const messageId = prompt(t('broadcasts.enter_message_id')); if (messageId) router.post(`${base}/recipients/${item.id}/resolve`, { outcome: 'sent', message_id: messageId }, { preserveScroll: true, onError: errors => dispatchToast('error', Object.values(errors).join('\n')) }); }}>{t('broadcasts.confirm_sent')}</Button>
                    <Button variant="outline" onClick={() => { if (confirm(t('broadcasts.confirm_failure_warning'))) router.post(`${base}/recipients/${item.id}/resolve`, { outcome: 'failed' }, { preserveScroll: true, onError: errors => dispatchToast('error', Object.values(errors).join('\n')) }); }}>{t('broadcasts.confirm_failed')}</Button>
                </div>}
            </li>)}</ul>
            <div className="flex gap-2">{recipients.prev_page_url && <Link href={recipients.prev_page_url}>{t('billing.previous')}</Link>}{recipients.next_page_url && <Link href={recipients.next_page_url}>{t('billing.next')}</Link>}</div>
        </Panel>
    </AppLayout>;
}
