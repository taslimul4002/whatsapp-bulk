import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field, Input } from '@/components/form';
import { BrandingHead, BrandingLogo } from '@/components/branding';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

export default function Login() {
    const t = useTranslation();
    const form = useForm({ email: '', password: '', remember: false });
    const submit = (event: FormEvent) => { event.preventDefault(); form.post('/login', { onFinish: () => form.reset('password') }); };
    
    return (
        <main className="flex min-h-screen items-center justify-center p-4">
            <BrandingHead title={t('auth.sign_in')} />
            <div className="w-full max-w-md rounded-xl border border-border bg-card p-8 shadow-sm">
                <div className="text-xl">
                    <BrandingLogo location="login" />
                </div>
                <h1 className="mt-6 text-xl font-semibold tracking-tight">{t('auth.welcome_back')}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('auth.continue')}</p>
                <form onSubmit={submit} className="mt-4 flex flex-col gap-4">
                    <Field label={t('auth.email')} error={form.errors.email}>
                        <Input type="email" autoComplete="email" value={form.data.email} 
                        onChange={event => form.setData('email', event.target.value)} required />
                    </Field>
                    <Field label={t('auth.password')} error={form.errors.password}>
                        <Input type="password" autoComplete="current-password" value={form.data.password} 
                        onChange={event => form.setData('password', event.target.value)} required />
                    </Field>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.remember} 
                        onChange={event => form.setData('remember', event.target.checked)} />{t('auth.remember_me')}
                    </label>
                    <Button type="submit" className="cursor-pointer" disabled={form.processing}>{t('auth.sign_in')}</Button>
                </form>
            </div>
        </main>
    );
}
