import { Link, router, usePoll } from '@inertiajs/react';
import { ActivityDate, ActivityLayout, ActivityPagination, ReadStatus, type ActivityPage } from '@/components/activity-layout';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

type Notice = { id: string; data: { broadcast_id: number; event: string; recipient_id: number | null }; read_at: string | null; created_at: string };
type Activity = { id: number; broadcast_id: number; broadcast_name: string; recipient_id: number | null; actor_name: string | null; event: string; from_status: string | null; to_status: string | null; created_at: string };

export default function BroadcastActivity({ notifications, activities, canViewBroadcasts }: { notifications: ActivityPage<Notice>; activities: ActivityPage<Activity>; canViewBroadcasts: boolean }) {
    const t = useTranslation();
    usePoll(15000);
    const headers = (labels: string[]) => <thead className="border-y border-border bg-muted/40 text-muted-foreground"><tr>
        {labels.map(label => <th scope="col" key={label} className="px-5 py-3 text-start font-medium">{label}</th>)}
    </tr></thead>;

    return <ActivityLayout active="activity">
        <section className="min-w-0 overflow-hidden rounded-2xl border border-border bg-card shadow-sm">
            <h2 className="p-5 text-base font-semibold">{t('activity.broadcast_notifications')}</h2>
            <div className="overflow-x-auto">
                <table className="w-full min-w-[800px] text-sm">
                    {headers([t('pipelines.description'), t('activity.recipient'), t('broadcasts.column_status'), t('broadcasts.column_date'), t('contacts.actions')])}
                    <tbody className="divide-y divide-border">
                        {notifications.data.map(item => <tr key={item.id} className="transition-colors hover:bg-muted/30">
                            <td className="px-5 py-4 font-medium">
                                {canViewBroadcasts ? <Link className="hover:text-primary hover:underline" href={`/broadcasts/${item.data.broadcast_id}`}>{t(`activity.notification_${item.data.event}`)} #{item.data.broadcast_id}</Link>
                                    : <span>{t(`activity.notification_${item.data.event}`)} #{item.data.broadcast_id}</span>}
                            </td>
                            <td className="px-5 py-4 text-muted-foreground">{item.data.recipient_id ? `#${item.data.recipient_id}` : '—'}</td>
                            <td className="px-5 py-4"><ReadStatus read={!!item.read_at} /></td>
                            <td className="px-5 py-4"><ActivityDate value={item.created_at} /></td>
                            <td className="px-5 py-4">{!item.read_at && <Button type="button" variant="outline" onClick={() => router.post(`/activity/notifications/${item.id}/read`)}>{t('activity.mark_read')}</Button>}</td>
                        </tr>)}
                        {notifications.data.length === 0 && <tr><td colSpan={5} className="px-5 py-10 text-center text-muted-foreground">{t('activity.none')}</td></tr>}
                    </tbody>
                </table>
            </div>
            <ActivityPagination page={notifications} />
        </section>
        <section className="min-w-0 overflow-hidden rounded-2xl border border-border bg-card shadow-sm">
            <h2 className="p-5 text-base font-semibold">{t('activity.log')}</h2>
            <div className="overflow-x-auto">
                <table className="w-full min-w-[800px] text-sm">
                    {headers([t('broadcasts.title'), t('pipelines.description'), t('broadcasts.column_status'), t('users.user'), t('broadcasts.column_date')])}
                    <tbody className="divide-y divide-border">
                        {activities.data.map(item => <tr key={item.id} className="transition-colors hover:bg-muted/30">
                            <td className="px-5 py-4 font-medium">{canViewBroadcasts ? <Link className="hover:text-primary hover:underline" href={`/broadcasts/${item.broadcast_id}`}>{item.broadcast_name}</Link> : item.broadcast_name}</td>
                            <td className="px-5 py-4">{item.event === 'created' ? t('activity.created') : `${t('activity.recipient')} #${item.recipient_id}: ${t(`broadcasts.status_${item.from_status}`)} → ${t(`broadcasts.status_${item.to_status}`)}`}</td>
                            <td className="px-5 py-4">{item.to_status ? <span className="inline-flex rounded-full border border-border bg-muted px-2.5 py-1 text-xs font-medium">{t(`broadcasts.status_${item.to_status}`)}</span> : '—'}</td>
                            <td className="px-5 py-4 text-muted-foreground">{item.actor_name || '—'}</td>
                            <td className="px-5 py-4"><ActivityDate value={item.created_at} /></td>
                        </tr>)}
                        {activities.data.length === 0 && <tr><td colSpan={5} className="px-5 py-10 text-center text-muted-foreground">{t('activity.none')}</td></tr>}
                    </tbody>
                </table>
            </div>
            <ActivityPagination page={activities} />
        </section>
    </ActivityLayout>;
}
