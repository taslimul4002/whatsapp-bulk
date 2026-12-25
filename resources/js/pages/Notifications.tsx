import { Link, router, usePoll } from '@inertiajs/react';
import { ActivityDate, ActivityLayout, ActivityPagination, ReadStatus, type ActivityPage } from '@/components/activity-layout';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

type Notice = {
    id: string;
    data: { conversation_id: number; event: 'assigned' | 'message' };
    read_at: string | null;
    created_at: string;
};

export default function Notifications({ notifications }: { notifications: ActivityPage<Notice> }) {
    const t = useTranslation();
    usePoll(15000);

    return <ActivityLayout active="notifications">
        <section className="min-w-0 overflow-hidden rounded-2xl border border-border bg-card shadow-sm">
            <div className="flex flex-wrap items-center justify-between gap-3 p-5">
                <h2 className="text-base font-semibold">{t('notifications.title')}</h2>
                <Button type="button" variant="outline" onClick={() => router.post('/notifications/read-all')}>{t('notifications.mark_all')}</Button>
            </div>
            <div className="overflow-x-auto">
                <table className="w-full min-w-[700px] text-sm">
                    <thead className="border-y border-border bg-muted/40 text-muted-foreground"><tr>
                        {[t('pipelines.description'), t('pipelines.conversation'), t('broadcasts.column_status'), t('broadcasts.column_date'), t('contacts.actions')].map(label =>
                            <th scope="col" key={label} className="px-5 py-3 text-start font-medium">{label}</th>)}
                    </tr></thead>
                    <tbody className="divide-y divide-border">
                        {notifications.data.map(item => <tr key={item.id} className="transition-colors hover:bg-muted/30">
                            <td className="px-5 py-4 font-medium"><Link className="hover:text-primary hover:underline" href={`/inbox/${item.data.conversation_id}`}>{t(`notifications.${item.data.event}`)}</Link></td>
                            <td className="px-5 py-4 text-muted-foreground">#{item.data.conversation_id}</td>
                            <td className="px-5 py-4"><ReadStatus read={!!item.read_at} /></td>
                            <td className="px-5 py-4"><ActivityDate value={item.created_at} /></td>
                            <td className="px-5 py-4">{!item.read_at && <Button type="button" variant="outline" onClick={() => router.post(`/notifications/${item.id}/read`)}>{t('activity.mark_read')}</Button>}</td>
                        </tr>)}
                        {notifications.data.length === 0 && <tr><td colSpan={5} className="px-5 py-10 text-center text-muted-foreground">{t('activity.none')}</td></tr>}
                    </tbody>
                </table>
            </div>
            <ActivityPagination page={notifications} />
        </section>
    </ActivityLayout>;
}
