import { CircleCheck, CircleX, Info, TriangleAlert, X, type LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { cn } from '@/lib/utils';

export type ToastKind = 'success' | 'error' | 'warning' | 'info';

type Toast = {
    id: number;
    kind: ToastKind;
    message: string;
};

export function dispatchToast(kind: ToastKind, message: string) {
    window.dispatchEvent(new CustomEvent<Toast>('namaa-toast', { detail: { id: Date.now(), kind, message } }));
}

const toastStyles: Record<ToastKind, { icon: LucideIcon; iconClass: string; borderClass: string }> = {
    success: { icon: CircleCheck, iconClass: 'text-emerald-600 dark:text-emerald-400', borderClass: 'border-emerald-500/50' },
    error: { icon: CircleX, iconClass: 'text-red-600 dark:text-red-400', borderClass: 'border-red-500/50' },
    warning: { icon: TriangleAlert, iconClass: 'text-amber-600 dark:text-amber-400', borderClass: 'border-amber-500/50' },
    info: { icon: Info, iconClass: 'text-sky-600 dark:text-sky-400', borderClass: 'border-sky-500/50' },
};

export function Toaster() {
    const [toasts, setToasts] = useState<Toast[]>([]);

    useEffect(() => {
        const listener = (event: Event) => {
            const toast = (event as CustomEvent<Toast>).detail;
            setToasts(current => [...current, toast].slice(-5));
            window.setTimeout(() => {
                setToasts(current => current.filter(item => item.id !== toast.id));
            }, toast.kind === 'error' ? 7000 : 5000);
        };

        window.addEventListener('namaa-toast', listener);
        return () => window.removeEventListener('namaa-toast', listener);
    }, []);

    return (
        <div aria-live="polite" aria-atomic="false" className="pointer-events-none fixed end-4 top-20 z-[100] flex w-[calc(100%-2rem)] max-w-sm flex-col gap-3">
            {toasts.map(toast => {
                const style = toastStyles[toast.kind];
                const Icon = style.icon;

                return (
                    <div
                        key={toast.id}
                        role={toast.kind === 'error' ? 'alert' : 'status'}
                        className={cn(
                            'pointer-events-auto flex items-start gap-3 rounded-xl border bg-card p-4 text-sm text-foreground shadow-xl shadow-black/10',
                            style.borderClass,
                        )}
                    >
                        <Icon aria-hidden="true" size={20} className={cn('mt-0.5 shrink-0', style.iconClass)} />
                        <p className="min-w-0 flex-1 break-words leading-5">{toast.message}</p>
                        <button
                            type="button"
                            aria-label="Close"
                            className="shrink-0 rounded-md p-0.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            onClick={() => setToasts(current => current.filter(item => item.id !== toast.id))}
                        >
                            <X aria-hidden="true" size={16} />
                        </button>
                    </div>
                );
            })}
        </div>
    );
}
