import { Link } from '@inertiajs/react';
import { Coins, CreditCard, KeyRound, MessageCircle, SlidersHorizontal } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { usePage } from '@inertiajs/react';
import type { Shared } from '@/types';

type SettingsSection = 'currency' | 'whatsapp' | 'billing' | 'api-tokens' | 'inbox-preferences' | 'quick-replies';

export default function SettingsLayout({ section, children }: { section: SettingsSection; children: ReactNode }) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;
    const sections = [
        ...(auth.user?.type === 'admin' || auth.permissions.includes('settings.view') ? [
            { id: 'currency', label: t('currency.title'), href: '/settings/currency', icon: Coins },
        ] : []),
        ...(auth.user?.type === 'admin' || auth.permissions.includes('inbox.manage') ? [
            { id: 'inbox-preferences', label: t('inbox_preferences.title'), href: '/settings/inbox', icon: SlidersHorizontal },
            { id: 'quick-replies', label: t('quick_replies.title'), href: '/settings/quick-replies', icon: MessageCircle },
        ] : []),
        ...(auth.user?.type === 'admin' ? [{ id: 'billing', label: t('billing.title'), href: '/settings/billing', icon: CreditCard }] : []),
        ...(auth.user?.type === 'admin' ? [{ id: 'whatsapp', label: t('whatsapp.title'), href: '/settings/whatsapp', icon: MessageCircle }] : []),
        ...(auth.user?.type === 'admin' ? [{ id: 'api-tokens', label: t('api_tokens.title'), href: '/settings/api-tokens', icon: KeyRound }] : []),
    ] as const;

    return (
        <AppLayout title={t('settings.title')}>
            <div>
                <h1 className="text-2xl font-semibold tracking-tight">{t('settings.title')}</h1>
            </div>
            <div className="grid items-start gap-5 md:grid-cols-[13rem_minmax(0,1fr)] lg:gap-6">
                <nav aria-label={t('settings.title')} className="flex flex-col gap-1 rounded-2xl border border-border/80 bg-card p-2 shadow-sm md:sticky md:top-24">
                    {sections.map(({ id, label, href, icon: Icon }) => (
                        <Link key={id} href={href} aria-current={section === id ? 'page' : undefined}
                            className={cn('flex min-h-10 items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-muted-foreground transition-colors hover:bg-muted/80 hover:text-foreground', section === id && 'bg-primary/10 text-primary')}>
                            <Icon size={18} aria-hidden="true" />
                            {label}
                        </Link>
                    ))}
                </nav>
                <div className="flex min-w-0 flex-col gap-6">{children}</div>
            </div>
        </AppLayout>
    );
}
