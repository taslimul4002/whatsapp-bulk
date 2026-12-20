import { SearchableSelect } from '@/components/ui/searchable-select';
import { router, usePage } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Props = {
    broadcastCount: number;
    statuses: { status: string; total: number }[];
    days: number;
    inboxStats: { newConversations: number; openConversations: number; unassignedConversations: number; incomingMessages: number } | null;
};

export default function Dashboard({ broadcastCount, statuses, days, inboxStats }: Props) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;

    return (
        <AppLayout title={t('dashboard.title')}>
            <div>
                <h1 className="text-2xl font-semibold">{t('dashboard.title')}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('dashboard.description')}</p>
            </div>
            {inboxStats && <Panel title={t('dashboard.inbox_overview')}>
                <label className="flex items-center gap-2 text-sm">{t('dashboard.period')}
                    <SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={days}
                        onChange={event => router.get('/dashboard', { days: event.target.value }, { preserveState: true, preserveScroll: true })}>
                        {[7, 30, 90].map(value => <option key={value} value={value}>{t('dashboard.days', { count: value })}</option>)}
                    </SearchableSelect>
                </label>
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    {([
                        ['dashboard.new_conversations', inboxStats.newConversations],
                        ['dashboard.open_conversations', inboxStats.openConversations],
                        ['dashboard.unassigned_conversations', inboxStats.unassignedConversations],
                        ['dashboard.incoming_messages', inboxStats.incomingMessages],
                    ] as const).map(([label, value]) => <div key={label} className="rounded-xl border border-border bg-background p-4">
                        <p className="text-sm text-muted-foreground">{t(label)}</p>
                        <p className="mt-2 text-2xl font-semibold">{value}</p>
                    </div>)}
                </div>
                <p className="text-xs text-muted-foreground">{t('dashboard.inbox_scope')}</p>
            </Panel>}
            {auth.user?.type === 'admin' ? <Panel title={t('dashboard.broadcast_summary')}>
                <a className="text-primary underline" href="/dashboard/recipients.csv">{t('dashboard.export_csv')}</a>
                <p>{t('broadcasts.title')}: {broadcastCount}</p>
                <p>{t('dashboard.recipient_statuses')}</p>
                <div className="flex flex-wrap gap-3">
                    {statuses.map(status => <span key={status.status}>{t(`broadcasts.status_${status.status}`)}: {status.total}</span>)}
                </div>
            </Panel> : <Panel title={t('dashboard.getting_started')}>
                <p className="text-sm text-muted-foreground">{t('dashboard.foundation_ready')}</p>
            </Panel>}
        </AppLayout>
    );
}
