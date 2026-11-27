import { Link, router, usePoll } from '@inertiajs/react';
import { Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Notice = {
    id: string;
    data: { conversation_id: number; event: 'assigned' | 'message' };
    read_at: string | null;
    created_at: string;
};

type Page = { data: Notice[]; prev_page_url: string | null; next_page_url: string | null };

export default function Notifications({ notifications }: { notifications: Page }) {
    const t = useTranslation();
    usePoll(15000);

    return <AppLayout title={t('notifications.title')}>
        <Panel title={t('notifications.title')}>
            <Button type="button" variant="outline" className="self-start" onClick={() => router.post('/notifications/read-all')}>
                {t('notifications.mark_all')}
            </Button>
            {notifications.data.length === 0 && <p>{t('activity.none')}</p>}
            <ul className="divide-y divide-border">{notifications.data.map(item => <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div>
                    <Link className="text-primary underline" href={`/inbox/${item.data.conversation_id}`}>{t(`notifications.${item.data.event}`)}</Link>
                    <p className="text-sm text-muted-foreground">{item.created_at}</p>
                </div>
                {!item.read_at && <Button variant="outline" onClick={() => router.post(`/notifications/${item.id}/read`)}>{t('activity.mark_read')}</Button>}
            </li>)}</ul>
            <div className="flex gap-3 text-sm">
                {notifications.prev_page_url && <Link href={notifications.prev_page_url}>{t('billing.previous')}</Link>}
                {notifications.next_page_url && <Link href={notifications.next_page_url}>{t('billing.next')}</Link>}
            </div>
        </Panel>
    </AppLayout>;
}
