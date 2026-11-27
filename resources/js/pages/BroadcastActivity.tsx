import { Link, router, usePoll } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Page<T> = { data: T[]; prev_page_url: string | null; next_page_url: string | null };
type Notice = { id: string; data: { broadcast_id: number; workspace_id: number; event: string; recipient_id: number | null }; read_at: string | null; created_at: string };
type Activity = { id: number; broadcast_id: number; workspace_id: number; broadcast_name: string; recipient_id: number | null; actor_name: string | null; event: string; from_status: string | null; to_status: string | null; created_at: string };

export default function BroadcastActivity({ notifications, activities, canViewBroadcasts }: { notifications: Page<Notice>; activities: Page<Activity>; canViewBroadcasts: boolean }) {
    const t = useTranslation();
    usePoll(15000);
    const pages = <T,>(page: Page<T>) => <div className="flex gap-3">
        {page.prev_page_url && <Link href={page.prev_page_url}>{t('billing.previous')}</Link>}
        {page.next_page_url && <Link href={page.next_page_url}>{t('billing.next')}</Link>}
    </div>;
    return <AppLayout title={t('activity.log')}>
        <Panel title={t('activity.broadcast_notifications')}>
            {notifications.data.length === 0 && <p>{t('activity.none')}</p>}
            <ul className="divide-y divide-border">{notifications.data.map(item => <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div>{canViewBroadcasts ? <Link className="text-primary underline" href={`/workspaces/${item.data.workspace_id}/broadcasts/${item.data.broadcast_id}`}>
                    {t(`activity.notification_${item.data.event}`)} #{item.data.broadcast_id}
                </Link> : <span>{t(`activity.notification_${item.data.event}`)} #{item.data.broadcast_id}</span>}
                    {item.data.recipient_id && <p>{t('activity.recipient')} #{item.data.recipient_id}</p>}<p className="text-sm text-muted-foreground">{item.created_at}</p></div>
                {!item.read_at && <Button variant="outline" onClick={() => router.post(`/activity/notifications/${item.id}/read`)}>{t('activity.mark_read')}</Button>}
            </li>)}</ul>
            {pages(notifications)}
        </Panel>
        <Panel title={t('activity.log')}>
            {activities.data.length === 0 && <p>{t('activity.none')}</p>}
            <ul className="divide-y divide-border">{activities.data.map(item => <li key={item.id} className="flex flex-col gap-1 py-3">
                {canViewBroadcasts ? <Link className="text-primary underline" href={`/workspaces/${item.workspace_id}/broadcasts/${item.broadcast_id}`}>{item.broadcast_name}</Link>
                    : <span className="font-medium">{item.broadcast_name}</span>}
                <p>{item.event === 'created' ? t('activity.created') : `${t('activity.recipient')} #${item.recipient_id}: ${t(`broadcasts.status_${item.from_status}`)} → ${t(`broadcasts.status_${item.to_status}`)}`}</p>
                <p className="text-sm text-muted-foreground">{item.created_at}{item.actor_name ? ` · ${item.actor_name}` : ''}</p>
            </li>)}</ul>
            {pages(activities)}
        </Panel>
    </AppLayout>;
}
