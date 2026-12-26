import { Head, usePage } from '@inertiajs/react';
import { MessageCircle } from 'lucide-react';
import type { Shared } from '@/types';

export function BrandingHead({ title }: { title: string }) {
    const { branding } = usePage<Shared>().props;

    return <Head>
        <title>{`${title} - ${branding.name}`}</title>
        <link head-key="favicon" rel="icon" href={branding.favicon ?? '/favicon.ico'} />
    </Head>;
}

export function BrandingLogo({ location }: { location: 'login' | 'system' }) {
    const { branding } = usePage<Shared>().props;
    const light = branding[`${location}_logo_light`] ?? branding[`${location}_logo_dark`];
    const dark = branding[`${location}_logo_dark`] ?? branding[`${location}_logo_light`];

    return <div className="flex min-w-0 items-center gap-3">
        {light && dark ? <>
            <img src={light} alt="" className="h-10 max-w-36 object-contain dark:hidden" />
            <img src={dark} alt="" className="hidden h-10 max-w-36 object-contain dark:block" />
        </> : <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary text-primary-foreground shadow-sm">
            <MessageCircle size={20} />
        </span>}
        <span className="truncate font-bold tracking-tight">{branding.name}</span>
    </div>;
}
