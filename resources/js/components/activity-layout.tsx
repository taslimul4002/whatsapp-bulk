import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import type { Shared } from '@/types';

export type ActivityPage<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export function ActivityLayout({ active, children }: { active: 'notifications' | 'activity'; children: ReactNode }) {
    const { auth } = usePage<Shared>().props;
    const t = useTranslation();
    const can = (permission: string) => auth.user?.type === 'admin' || auth.permissions.includes(permission);
    const tabs = [
        { key: 'notifications', href: '/notifications', label: t('notifications.title'), visible: can('inbox.manage') },
        { key: 'activity', href: '/activity', label: t('activity.log'), visible: can('broadcasts.activity.view') },
    ];

    return <AppLayout title={t('activity.title')}>
        <h1 className="text-2xl font-semibold tracking-tight">{t('activity.title')}</h1>
        <nav aria-label={t('activity.title')} className="flex gap-1 overflow-x-auto border-b border-border">
            {tabs.filter(tab => tab.visible).map(tab => <Link key={tab.key} href={tab.href}
                aria-current={active === tab.key ? 'page' : undefined}
                className={cn('shrink-0 border-b-2 px-4 py-3 text-sm font-medium transition-colors',
                    active === tab.key ? 'border-primary text-primary' : 'border-transparent text-muted-foreground hover:text-foreground')}>
                {tab.label}
            </Link>)}
        </nav>
        {children}
    </AppLayout>;
}

export function ActivityPagination<T>({ page }: { page: ActivityPage<T> }) {
    const t = useTranslation();

    return <nav aria-label={t('contacts.pagination')} className="flex flex-wrap items-center justify-between gap-3 border-t border-border px-4 py-3 text-sm">
        <span className="text-muted-foreground">{t('contacts.page_count', { current: page.current_page, last: page.last_page })}</span>
        <div className="flex items-center gap-4">
            {page.prev_page_url && <Link className="font-medium text-primary hover:underline" href={page.prev_page_url} preserveScroll>{t('billing.previous')}</Link>}
            {page.next_page_url && <Link className="font-medium text-primary hover:underline" href={page.next_page_url} preserveScroll>{t('billing.next')}</Link>}
        </div>
    </nav>;
}

export function ReadStatus({ read }: { read: boolean }) {
    const t = useTranslation();

    return <span className={cn('inline-flex rounded-full border px-2.5 py-1 text-xs font-medium',
        read ? 'border-border bg-muted text-muted-foreground' : 'border-primary/20 bg-primary/10 text-primary')}>
        {t(read ? 'broadcasts.status_read' : 'inbox.unread')}
    </span>;
}

export function ActivityDate({ value }: { value: string }) {
    const { locale } = usePage<Shared>().props;
    const date = new Date(value.replace(' ', 'T'));

    return <time dateTime={value} className="whitespace-nowrap text-muted-foreground">
        {Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(date)}
    </time>;
}
