import type { ComponentProps, ReactNode } from 'react';
import { cn } from '@/lib/utils';

export function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return <label className="flex flex-col gap-2 text-sm font-medium text-foreground">{label}{children}{error && <span role="alert" className="text-sm font-normal text-red-600">{error}</span>}</label>;
}

export function Input({ className, ...props }: ComponentProps<'input'>) {
    return <input className={cn('h-10 w-full rounded-xl border border-border/80 bg-background px-3 text-sm text-foreground shadow-sm transition-colors placeholder:text-muted-foreground focus-visible:border-primary focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10 disabled:cursor-not-allowed disabled:opacity-60', className)} {...props} />;
}

export function Panel({ title, children }: { title: string; children: ReactNode }) {
    return <section className="flex flex-col gap-5 rounded-2xl border border-border/80 bg-card p-5 shadow-sm sm:p-6"><h2 className="text-base font-semibold tracking-tight text-foreground">{title}</h2>{children}</section>;
}
