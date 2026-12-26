import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import SettingsLayout from '@/layouts/settings-layout';

type QuickReply = { id: number; title: string; body: string };

function QuickReplyForm({ quickReply }: { quickReply?: QuickReply }) {
    const t = useTranslation();
    const form = useForm({ title: quickReply?.title ?? '', body: quickReply?.body ?? '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        if (quickReply) {
            form.put(`/settings/quick-replies/${quickReply.id}`, { preserveScroll: true });
        } else {
            form.post('/settings/quick-replies', { preserveScroll: true, onSuccess: () => form.reset() });
        }
    }

    return <form className="flex flex-col gap-4" onSubmit={submit}>
        <Field label={t('quick_replies.name')} error={form.errors.title}>
            <Input value={form.data.title} maxLength={100} onChange={event => form.setData('title', event.target.value)} required />
        </Field>
        <Field label={t('quick_replies.body')} error={form.errors.body}>
            <textarea className="min-h-24 rounded-xl border border-border/80 bg-background p-3 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10" value={form.data.body} maxLength={4096} onChange={event => form.setData('body', event.target.value)} required />
        </Field>
        <Button className="self-start" disabled={form.processing}>{t(quickReply ? 'common.save' : 'quick_replies.add')}</Button>
    </form>;
}

export default function QuickReplies({ quickReplies }: { quickReplies: QuickReply[] }) {
    const t = useTranslation();

    return <SettingsLayout section="quick-replies">
        <div>
            <h2 className="text-xl font-semibold tracking-tight">{t('quick_replies.title')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{t('quick_replies.description')}</p>
        </div>
        <Panel title={t('quick_replies.add')}>
            <QuickReplyForm />
        </Panel>
        <Panel title={t('quick_replies.title')}>
            {quickReplies.length === 0 && <p className="text-sm text-muted-foreground">{t('quick_replies.empty')}</p>}
            {quickReplies.map(quickReply => <div key={quickReply.id} className="flex flex-col gap-3 rounded-xl border border-border/80 p-4">
                <QuickReplyForm key={quickReply.id} quickReply={quickReply} />
                <Button type="button" className="self-start" variant="outline" onClick={() => {
                    if (confirm(t('quick_replies.confirm_delete', { name: quickReply.title }))) {
                        router.delete(`/settings/quick-replies/${quickReply.id}`, { preserveScroll: true });
                    }
                }}>{t('quick_replies.delete')}</Button>
            </div>)}
        </Panel>
    </SettingsLayout>;
}
