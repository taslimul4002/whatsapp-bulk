import { router, useHttp } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import SettingsLayout from '@/layouts/settings-layout';

type Token = { id: number; name: string; created_at: string; last_used_at: string | null };

export default function ApiTokens({ tokens }: { tokens: Token[] }) {
    const t = useTranslation();
    const [token, setToken] = useState('');
    const [failure, setFailure] = useState('');
    const form = useHttp<{ name: string }, { token: string }>({ name: '' });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        setToken('');
        setFailure('');
        void form.post('/settings/api-tokens', {
            onSuccess: response => {
                setToken(response.token);
                form.reset();
                router.reload({ only: ['tokens'] });
            },
            onHttpException: () => { setFailure(t('api_tokens.failed')); return false; },
            onNetworkError: () => { setFailure(t('api_tokens.failed')); return false; },
        }).catch(() => setFailure(t('api_tokens.failed')));
    };

    return <SettingsLayout section="api-tokens">
        <Panel title={t('api_tokens.title')}>
            <p className="text-sm text-muted-foreground">{t('api_tokens.help')}</p>
            <form onSubmit={submit} className="flex flex-col gap-3">
                <Field label={t('api_tokens.name')} error={form.errors.name}>
                    <Input value={form.data.name} onChange={event => form.setData('name', event.target.value)} maxLength={100} required />
                </Field>
                <div><Button disabled={form.processing}>{t('api_tokens.create')}</Button></div>
            </form>
            {failure && <p role="alert" className="text-sm text-red-600">{failure}</p>}
            {token && <div role="status" className="break-all rounded-lg border border-border p-3">
                <p>{t('api_tokens.copy_once')}</p><code dir="ltr">{token}</code>
            </div>}
            <ul className="divide-y divide-border">
                {tokens.map(item => <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div><p>{item.name}</p><p className="text-sm text-muted-foreground">{t('api_tokens.last_used')}: {item.last_used_at ?? t('api_tokens.never')}</p></div>
                    <Button variant="outline" onClick={() => {
                        if (confirm(t('api_tokens.revoke_confirm'))) {
                            router.delete(`/settings/api-tokens/${item.id}`, { onError: () => setFailure(t('api_tokens.failed')) });
                        }
                    }}>{t('api_tokens.revoke')}</Button>
                </li>)}
            </ul>
        </Panel>
    </SettingsLayout>;
}
