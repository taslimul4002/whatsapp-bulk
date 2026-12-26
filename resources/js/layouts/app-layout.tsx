import { Link, usePage } from '@inertiajs/react';
import { Bell, ContactRound, Languages, LayoutDashboard, LogOut, Megaphone, Menu, MessageCircle, Moon, Settings, Sun, UserRound, Users, X, type LucideIcon } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { BrandingHead, BrandingLogo } from '@/components/branding';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Shared } from '@/types';
import { dispatchToast } from '@/components/toaster';

export default function AppLayout({ title, children, fullHeight = false }: { title: string; children: ReactNode; fullHeight?: boolean }) {
    const page = usePage<Shared>();
    const { auth, flash, locale, errors } = page.props;
    const t = useTranslation();
    const [open, setOpen] = useState(false);
    const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'));

    useEffect(() => {
        const notifications = [
            ['success', flash.success],
            ['error', flash.error],
            ['warning', flash.warning],
            ['info', flash.info],
        ] as const;
        notifications.forEach(([kind, message]) => {
            if (message) {
                dispatchToast(kind, t(message));
            }
        });

        if (errors) {
            Object.values(errors ?? {}).forEach(message => dispatchToast('error', t(message)));
        }
    }, [page.props]);
    function toggleTheme() {
        const next = !dark;
        setDark(next);
        localStorage.setItem('theme', next ? 'dark' : 'light');
        document.documentElement.classList.toggle('dark', next);
    }
    const can = (permission: string) => auth.user?.type === 'admin' || auth.permissions.includes(permission);
    const targetLocale = locale === 'en' ? 'ar' : 'en';
    const mainLinks = [
        { label: t('nav.dashboard'), href: '/dashboard', icon: LayoutDashboard, visible: can('dashboard.view') },
        { label: t('inbox.title'), href: '/inbox', icon: MessageCircle, visible: can('inbox.manage') },
        { label: t('activity.title'), href: can('inbox.manage') ? '/notifications' : '/activity', icon: Bell, visible: can('inbox.manage') || can('broadcasts.activity.view') },
        { label: t('nav.contacts'), href: '/contacts', icon: ContactRound, visible: can('contacts.view') },
        { label: t('broadcasts.title'), href: '/broadcasts', icon: Megaphone, visible: can('broadcasts.manage') },
    ];
    const managementLinks = [
        { label: t('nav.users'), href: '/users', icon: Users, visible: auth.user?.type === 'admin' },
        { label: t('templates.title'), href: '/templates', icon: MessageCircle, visible: auth.user?.type === 'admin' },
        { label: t('nav.translations'), href: '/translations', icon: Languages, visible: auth.user?.type === 'admin' },
    ];
    const accountLinks = [
        { label: t('nav.profile'), href: '/profile', icon: UserRound, visible: true },
        { label: t('nav.settings'), href: '/settings', icon: Settings, visible: can('settings.view') },
    ];
    const currentUrl = usePage().url.split('?')[0];
    function isActive(href: string) {
        return currentUrl === href
            || ((href === '/notifications' || href === '/activity') && (currentUrl === '/notifications' || currentUrl === '/activity'))
            || (href === '/settings' && currentUrl.startsWith('/settings/'))
            || (href === '/contacts' && currentUrl.includes('/contacts'))
            || (href === '/broadcasts' && currentUrl.includes('/broadcasts'))
            || (href === '/inbox' && currentUrl.startsWith('/inbox'));
    }

    function renderLinks(items: { label: string; href: string; icon: LucideIcon; visible: boolean }[]) {
        return items.filter(item => item.visible).map(({ label, href, icon: Icon }) => {
            const active = isActive(href);
            return (
                <Link
                    key={href}
                    href={href}
                    aria-current={active ? 'page' : undefined}
                    onClick={() => setOpen(false)}
                    className={cn(
                        'group flex min-h-11 items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors md:min-h-8 md:py-1',
                        active
                            ? 'bg-primary/10 text-primary shadow-sm'
                            : 'text-muted-foreground hover:bg-muted/80 hover:text-foreground',
                    )}
                >
                    <Icon size={18} className={cn('shrink-0 transition-colors', active ? 'text-primary' : 'text-muted-foreground group-hover:text-foreground')} />
                    <span className="truncate">{label}</span>
                    {active && <span className="ms-auto h-1.5 w-1.5 rounded-full bg-primary" aria-hidden="true" />}
                </Link>
            );
        });
    }

    return (
        <div className="min-h-screen bg-background md:flex">
            <BrandingHead title={title} />
            {
                open && <button aria-label={t('common.close_navigation')} className="fixed inset-0 z-30 bg-black/50 backdrop-blur-sm md:hidden" onClick={() => setOpen(false)} />
            }
            <aside className={cn('fixed inset-y-0 start-0 z-40 flex w-64 flex-col border-e border-border/70 bg-card/95 p-4 shadow-xl shadow-foreground/5 backdrop-blur-xl transition-transform md:sticky md:top-0 md:h-screen md:shadow-none', open ? 'translate-x-0' : 'max-md:-translate-x-full max-md:rtl:translate-x-full')}>
                <div className="flex items-center justify-between gap-3 px-2 pb-7 pt-1">
                    <BrandingLogo location="system" />
                    <Button aria-label={t('common.close_menu')} variant="ghost" size="icon" className="md:hidden"
                        onClick={() => setOpen(false)}><X size={20} />
                    </Button>
                </div>
                <nav aria-label={t('nav.main_navigation')} className="flex min-h-0 flex-1 flex-col overflow-y-auto">
                    <div>
                        <p className="px-3 pb-3 text-[11px] font-semibold uppercase tracking-[0.14em] text-muted-foreground md:pb-1">{t('nav.main_navigation')}</p>
                        <div className="flex flex-col gap-1.5 md:gap-0.5">{renderLinks(mainLinks)}</div>
                    </div>
                    {managementLinks.some(link => link.visible) && (
                        <div className="mt-5 border-t border-border/70 pt-4 md:mt-3 md:pt-1.5">
                            <div className="flex flex-col gap-1.5 md:gap-0.5">{renderLinks(managementLinks)}</div>
                        </div>
                    )}
                    <div className="mt-auto flex flex-col gap-1.5 border-t border-border/70 pt-4 md:mt-3 md:gap-0.5 md:pt-1.5">
                        {renderLinks(accountLinks)}
                    </div>
                </nav>
                <div className="mt-4 flex min-w-0 items-center gap-3 rounded-xl bg-muted/60 p-3">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">
                        {auth.user?.name?.trim().charAt(0).toLocaleUpperCase()}
                    </span>
                    <div className="min-w-0">
                        <p className="truncate text-sm font-semibold">{auth.user?.name}</p>
                        <p className="truncate text-xs text-muted-foreground">{auth.user?.email}</p>
                    </div>
                </div>
            </aside>
            <div className={cn('min-w-0 flex-1', fullHeight && 'flex h-screen flex-col overflow-hidden')}>
                <header className="sticky top-0 z-20 flex min-h-16 flex-wrap items-center justify-between gap-2 border-b border-border/70 bg-card/85 px-4 py-2 backdrop-blur-xl md:px-8">
                    <div className="flex min-w-0 items-center gap-2">
                        <Button aria-label={t('common.open_menu')} aria-expanded={open} variant="ghost" size="icon" className="md:hidden" onClick={() => setOpen(true)}>
                            <Menu size={20} />
                        </Button>

                        <span className="truncate text-base font-semibold tracking-tight">{title}</span>
                    </div>
                    <div className="flex items-center gap-1 sm:gap-3">
                        <span className="hidden text-sm text-muted-foreground sm:block">{auth.user?.name}</span>
                        <Button type="button" className="cursor-pointer" variant="outline" size="icon" aria-label={t(dark ? 'settings.switch_to_light' : 'settings.switch_to_dark')}
                            title={t(dark ? 'settings.switch_to_light' : 'settings.switch_to_dark')} onClick={toggleTheme}>
                            {dark ? <Sun size={18} /> : <Moon size={18} />}
                        </Button>
                        <Button asChild variant="outline" className="cursor-pointer">
                            <Link href={`/locale/${targetLocale}`} method="post" as="button" aria-label={t('common.switch_language')}>
                                {targetLocale === 'ar' ? 'العربية' : 'English'}
                            </Link>
                        </Button>
                        <Button asChild variant="outline" className="cursor-pointer">
                            <Link href="/logout" method="post" as="button" aria-label={t('nav.sign_out')}>
                                <LogOut size={16} />
                                <span className="hidden sm:inline">{t('nav.sign_out')}</span>
                            </Link>
                        </Button>
                    </div>
                </header>
                <main className={cn('flex w-full min-w-0 flex-col', fullHeight ? 'min-h-0 flex-1 overflow-hidden' : 'min-h-[calc(100vh-4rem)] gap-4 p-4 pt-3 sm:px-5 sm:pb-5')}>
                    {children}
                </main>
            </div>
        </div>
    );
}
