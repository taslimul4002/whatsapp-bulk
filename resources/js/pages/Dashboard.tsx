import { router, usePage } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Props = {
    workspaces: { id: number; name: string; broadcasts: number }[];
    statuses: { workspace_id: number; status: string; total: number }[];
    days: number;
    inboxStats: { newConversations: number; openConversations: number; unassignedConversations: number; incomingMessages: number } | null;
};

export default function Dashboard({ workspaces, statuses, days, inboxStats }: Props) {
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
                    <select className="h-10 rounded-lg border border-border bg-card px-3" value={days}
                        onChange={event => router.get('/dashboard', { days: event.target.value }, { preserveState: true, preserveScroll: true })}>
                        {[7, 30, 90].map(value => <option key={value} value={value}>{t('dashboard.days', { count: value })}</option>)}
                    </select>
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
                {workspaces.length === 0 && <p className="text-sm text-muted-foreground">{t('dashboard.no_workspaces')}</p>}
                <ul className="divide-y divide-border">
                    {workspaces.map(workspace => <li key={workspace.id} className="flex flex-col gap-2 py-3">
                        <p className="font-medium">{workspace.name}</p>
                        <p>{t('broadcasts.title')}: {workspace.broadcasts}</p>
                        <p>{t('dashboard.recipient_statuses')}</p>
                        <div className="flex flex-wrap gap-3">
                            {statuses.filter(status => status.workspace_id === workspace.id).map(status =>
                                <span key={status.status}>{t(`broadcasts.status_${status.status}`)}: {status.total}</span>)}
                        </div>
                    </li>)}
                </ul>
            </Panel> : <Panel title={t('dashboard.getting_started')}>
                <p className="text-sm text-muted-foreground">{t('dashboard.foundation_ready')}</p>
            </Panel>}
        </AppLayout>
    );
}
