import { usePage } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared } from '@/types';

type Props = {
    workspaces: { id: number; name: string; broadcasts: number }[];
    statuses: { workspace_id: number; status: string; total: number }[];
};

export default function Dashboard({ workspaces, statuses }: Props) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;

    return (
        <AppLayout title={t('dashboard.title')}>
            <div>
                <h1 className="text-2xl font-semibold">{t('dashboard.title')}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('dashboard.description')}</p>
            </div>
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
