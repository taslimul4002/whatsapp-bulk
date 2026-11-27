import { Head, Link, router, usePage } from '@inertiajs/react';
import { Activity, Bell, Building2, Columns3, ContactRound, GitBranch, Languages, LayoutDashboard, LogOut, Megaphone, Menu, MessageCircle, Moon, Settings, Sun, UserRound, Users, X, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Shared } from '@/types';

export default function AppLayout({ title, children }: { title: string; children: ReactNode }) {
    const { auth, flash, locale, currency } = usePage<Shared>().props;
    const t = useTranslation();
    const [open, setOpen] = useState(false);
    const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'));
    const [currencyPending, setCurrencyPending] = useState(false);
    const [currencyError, setCurrencyError] = useState('');
    function toggleTheme() {
        const next = !dark;
        setDark(next);
        localStorage.setItem('theme', next ? 'dark' : 'light');
        document.documentElement.classList.toggle('dark', next);
    }
    function changeCurrency(code: string) {
        setCurrencyError('');
        router.patch('/settings/currency/preference', { currency: code }, {
            preserveScroll: true,
            onStart: () => setCurrencyPending(true),
            onError: errors => setCurrencyError(errors.currency || t('currency.update_failed')),
            onFinish: () => setCurrencyPending(false),
        });
    }
    const can = (permission: string) => auth.user?.type === 'admin' || auth.permissions.includes(permission);
    const targetLocale = locale === 'en' ? 'ar' : 'en';
    const workspaceLinks = [
        { label: t('nav.dashboard'), href: '/dashboard', icon: LayoutDashboard, visible: can('dashboard.view') },
        { label: t('inbox.title'), href: '/inbox', icon: MessageCircle, visible: can('inbox.manage') },
        { label: t('notifications.title'), href: '/notifications', icon: Bell, visible: can('inbox.manage') },
        { label: t('nav.contacts'), href: '/contacts', icon: ContactRound, visible: can('contacts.view') },
        { label: t('pipelines.title'), href: '/pipelines', icon: Columns3, visible: can('pipelines.manage') },
        { label: t('broadcasts.title'), href: '/broadcasts', icon: Megaphone, visible: can('broadcasts.manage') },
        { label: t('flows.title'), href: '/flows', icon: GitBranch, visible: can('flows.manage') },
    ];
    const managementLinks = [
        { label: t('nav.users'), href: '/users', icon: Users, visible: auth.user?.type === 'admin' },
        { label: t('nav.workspaces'), href: '/workspaces', icon: Building2, visible: can('workspaces.view') },
        { label: t('activity.log'), href: '/activity', icon: Activity, visible: can('broadcasts.activity.view') },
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
            || (href === '/settings' && currentUrl.startsWith('/settings/'))
            || (href === '/contacts' && currentUrl.includes('/contacts'))
            || (href === '/pipelines' && currentUrl.includes('/pipelines'))
            || (href === '/broadcasts' && currentUrl.includes('/broadcasts'))
            || (href === '/flows' && currentUrl.startsWith('/flows'))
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
                        'group flex min-h-11 items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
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
            <Head title={title} />
            {
                open && <button aria-label={t('common.close_navigation')} className="fixed inset-0 z-30 bg-black/50 backdrop-blur-sm md:hidden" onClick={() => setOpen(false)} />
            }
            <aside className={cn('fixed inset-y-0 start-0 z-40 flex w-64 flex-col border-e border-border/70 bg-card/95 p-4 shadow-xl shadow-foreground/5 backdrop-blur-xl transition-transform md:sticky md:top-0 md:h-screen md:shadow-none', open ? 'translate-x-0' : 'max-md:-translate-x-full max-md:rtl:translate-x-full')}>
                <div className="flex items-center justify-between gap-3 px-2 pb-7 pt-1">
                    <div className="flex min-w-0 items-center gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary text-primary-foreground shadow-sm">
                            <MessageCircle size={20} />
                        </span>
                        <span className="truncate font-bold tracking-tight">Namaa</span>
                    </div>
                    <Button aria-label={t('common.close_menu')} variant="ghost" size="icon" className="md:hidden"
                        onClick={() => setOpen(false)}><X size={20} />
                    </Button>
                </div>
                <nav aria-label={t('nav.main_navigation')} className="flex min-h-0 flex-1 flex-col overflow-y-auto">
                    <div>
                        <p className="px-3 pb-3 text-[11px] font-semibold uppercase tracking-[0.14em] text-muted-foreground">{t('nav.workspace')}</p>
                        <div className="flex flex-col gap-1">{renderLinks(workspaceLinks)}</div>
                    </div>
                    {managementLinks.some(link => link.visible) && (
                        <div className="mt-5 border-t border-border/70 pt-4">
                            <div className="flex flex-col gap-1">{renderLinks(managementLinks)}</div>
                        </div>
                    )}
                    <div className="mt-auto flex flex-col gap-1 border-t border-border/70 pt-4">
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
            <div className="min-w-0 flex-1">
                <header className="sticky top-0 z-20 flex min-h-16 flex-wrap items-center justify-between gap-2 border-b border-border/70 bg-card/85 px-4 py-2 backdrop-blur-xl md:px-8">
                    <div className="flex min-w-0 items-center gap-2">
                        <Button aria-label={t('common.open_menu')} aria-expanded={open} variant="ghost" size="icon" className="md:hidden" onClick={() => setOpen(true)}>
                            <Menu size={20} />
                        </Button>

                        <span className="truncate text-base font-semibold tracking-tight">{title}</span>
                    </div>
                    <div className="flex items-center gap-1 sm:gap-3">
                        <span className="hidden text-sm text-muted-foreground sm:block">{auth.user?.name}</span>
                        {auth.user?.type === 'admin' && (
                            <div className="relative">
                                <select aria-label={t('currency.select')} value={currency.selected} disabled={currencyPending}
                                    onChange={event => changeCurrency(event.target.value)}
                                    className="h-10 cursor-pointer rounded-xl border border-border/80 bg-background px-3 text-sm shadow-sm transition-colors hover:bg-muted/70 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10 disabled:opacity-60">
                                    {currency.available.map(code => <option key={code} value={code}>{code}</option>)}
                                </select>
                                {currencyError && <p role="alert" className="absolute end-0 top-full z-30 mt-2 w-64 rounded-xl border border-border bg-card p-3 text-sm text-red-600 shadow-lg">{currencyError}</p>}
                            </div>
                        )}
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
                <main className="mx-auto flex min-h-[calc(100vh-4rem)] w-full max-w-screen-2xl flex-col gap-6 p-4 sm:p-6 lg:p-8">
                    {
                        flash.success && <div role="status" className="rounded-lg border border-primary bg-card p-3 text-sm">{t(flash.success)}</div>
                    }
                    {children}
                </main>
            </div>
        </div>
    );
}
