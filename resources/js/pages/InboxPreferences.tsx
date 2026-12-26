import { SearchableSelect } from '@/components/ui/searchable-select';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import SettingsLayout from '@/layouts/settings-layout';

type InboxPreferences = {
    default_status: 'all' | 'open' | 'pending' | 'closed';
    default_assignee: 'all' | 'mine' | 'unassigned';
    unread_only: boolean;
};

export default function InboxPreferences({ preferences }: { preferences: InboxPreferences }) {
    const t = useTranslation();
    const form = useForm(preferences);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put('/settings/inbox', { preserveScroll: true });
    }

    return <SettingsLayout section="inbox-preferences">
        <div>
            <h2 className="text-xl font-semibold tracking-tight">{t('inbox_preferences.title')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{t('inbox_preferences.description')}</p>
        </div>
        <Panel title={t('inbox_preferences.title')}>
            <form className="flex flex-col items-start gap-4" onSubmit={submit}>
                <Field label={t('inbox_preferences.default_status')} error={form.errors.default_status}>
                    <SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={form.data.default_status} onChange={event => form.setData('default_status', event.target.value as InboxPreferences['default_status'])}>
                        <option value="all">{t('inbox.all_statuses')}</option>
                        <option value="open">{t('inbox.open')}</option>
                        <option value="pending">{t('inbox.pending')}</option>
                        <option value="closed">{t('inbox.closed')}</option>
                    </SearchableSelect>
                </Field>
                <Field label={t('inbox_preferences.default_assignee')} error={form.errors.default_assignee}>
                    <SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={form.data.default_assignee} onChange={event => form.setData('default_assignee', event.target.value as InboxPreferences['default_assignee'])}>
                        <option value="all">{t('inbox.all_assignees')}</option>
                        <option value="mine">{t('inbox.assigned_to_me')}</option>
                        <option value="unassigned">{t('inbox.unassigned')}</option>
                    </SearchableSelect>
                </Field>
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.data.unread_only} onChange={event => form.setData('unread_only', event.target.checked)} />
                    {t('inbox_preferences.unread_only')}
                </label>
                <Button disabled={form.processing}>{t('common.save')}</Button>
            </form>
        </Panel>
    </SettingsLayout>;
}
