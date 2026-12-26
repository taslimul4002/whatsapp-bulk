import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ImageIcon } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { useTranslation } from '@/hooks/use-translation';
import SettingsLayout from '@/layouts/settings-layout';
import { formatMoney } from '@/lib/money';
import type { Shared } from '@/types';

function ImagePreview({ current, file, dark, light }: { current: string | null; file: File | null; dark: boolean; light: boolean }) {
    const [selectedUrl, setSelectedUrl] = useState<string | null>(null);

    useEffect(() => {
        if (!file) {
            setSelectedUrl(null);
            return;
        }
        const url = URL.createObjectURL(file);
        setSelectedUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);

    const image = file ? selectedUrl : current;
    return <span className={`flex h-24 items-center justify-center rounded-xl border border-border/80 ${dark ? 'bg-[#151f1b]' : light ? 'bg-white' : 'bg-background'}`}>
        {image ? <img src={image} alt="" className="max-h-20 max-w-full object-contain p-2" /> : <ImageIcon size={24} className={dark ? 'text-white/50' : 'text-muted-foreground'} aria-hidden="true" />}
    </span>;
}

export default function CurrencySettings() {
    const { auth, branding, currency, locale } = usePage<Shared>().props;
    const t = useTranslation();
    const form = useForm({ code: '' });
    const brandingFormElement = useRef<HTMLFormElement>(null);
    const brandingForm = useForm({
        name: branding.name,
        login_logo_light: null as File | null, login_logo_dark: null as File | null,
        system_logo_light: null as File | null, system_logo_dark: null as File | null, favicon: null as File | null,
        remove_login_logo_light: false, remove_login_logo_dark: false,
        remove_system_logo_light: false, remove_system_logo_dark: false, remove_favicon: false,
    });
    const imageFields = ['login_logo_light', 'login_logo_dark', 'system_logo_light', 'system_logo_dark', 'favicon'] as const;
    const [currencyPending, setCurrencyPending] = useState(false);
    const [currencyError, setCurrencyError] = useState('');
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/settings/currency', { preserveScroll: true, onSuccess: () => form.reset() });
    };
    function changeCurrency(code: string) {
        setCurrencyError('');
        router.patch('/settings/currency/preference', { currency: code }, {
            preserveScroll: true,
            onStart: () => setCurrencyPending(true),
            onError: errors => setCurrencyError(errors.currency || t('currency.update_failed')),
            onFinish: () => setCurrencyPending(false),
        });
    }

    return (
        <SettingsLayout section="system">
            <div>
                <h2 className="text-xl font-semibold tracking-tight">{t('system.title')}</h2>
                <p className="mt-1 text-sm text-muted-foreground">{t('system.description')}</p>
            </div>
            {auth.user?.type === 'admin' && <Panel title={t('system.branding')}>
                <form ref={brandingFormElement} onSubmit={event => {
                    event.preventDefault();
                    brandingForm.post('/settings/system', { forceFormData: true, preserveScroll: true, onSuccess: () => {
                        brandingForm.reset('login_logo_light', 'login_logo_dark', 'system_logo_light', 'system_logo_dark', 'favicon', 'remove_login_logo_light', 'remove_login_logo_dark', 'remove_system_logo_light', 'remove_system_logo_dark', 'remove_favicon');
                        brandingFormElement.current?.querySelectorAll('input[type="file"]').forEach(input => { (input as HTMLInputElement).value = ''; });
                    } });
                }} className="flex flex-col gap-5">
                    <Field label={t('system.name')} error={brandingForm.errors.name}>
                        <Input value={brandingForm.data.name} onChange={event => brandingForm.setData('name', event.target.value)} maxLength={120} required />
                    </Field>
                    <p className="text-sm text-muted-foreground">{t('system.image_help')}</p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {imageFields.map(field => <div key={field} className="flex min-w-0 flex-col gap-4 rounded-2xl border border-border/80 bg-muted/20 p-4">
                            <Field label={t(`system.${field}`)} error={brandingForm.errors[field]}>
                                <ImagePreview current={branding[field]} file={brandingForm.data[field]} dark={field.endsWith('_dark')} light={field.endsWith('_light')} />
                                <input type="file" accept="image/png,image/jpeg,image/gif,image/webp"
                                    className="block w-full min-w-0 cursor-pointer rounded-xl border border-border/80 bg-background text-sm font-normal text-muted-foreground shadow-sm focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10 file:me-3 file:cursor-pointer file:border-0 file:border-e file:border-border/80 file:bg-muted file:px-3 file:py-2.5 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/70"
                                    onChange={event => brandingForm.setData(field, event.target.files?.[0] ?? null)} />
                            </Field>
                            {branding[field] && <>
                                <label className="flex cursor-pointer items-center gap-2 text-sm text-muted-foreground">
                                    <input type="checkbox" className="size-4" checked={brandingForm.data[`remove_${field}`]} onChange={event => brandingForm.setData(`remove_${field}`, event.target.checked)} />
                                    {t('system.remove_image')}
                                </label>
                            </>}
                        </div>)}
                    </div>
                    <Button className="self-start" disabled={brandingForm.processing}>{t('system.save')}</Button>
                </form>
            </Panel>}
            <div>
                <h2 className="text-xl font-semibold tracking-tight">{t('currency.title')}</h2>
                <p className="mt-1 text-sm text-muted-foreground">{t('currency.description')}</p>
            </div>
            <Panel title={t('currency.preference')}>
                {auth.user?.type === 'admin' && (
                    <div className="flex flex-col gap-2">
                        <SearchableSelect aria-label={t('currency.select')} value={currency.selected} disabled={currencyPending}
                            onChange={event => changeCurrency(event.target.value)}
                            className="h-10 w-full max-w-52 cursor-pointer rounded-xl border border-border/80 bg-background px-3 text-sm shadow-sm transition-colors hover:bg-muted/70 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10 disabled:opacity-60">
                            {currency.available.map(code => <option key={code} value={code}>{code}</option>)}
                        </SearchableSelect>
                        {currencyError && <p role="alert" className="text-sm text-red-600">{currencyError}</p>}
                    </div>
                )}
                <p className="text-sm">{t('currency.example')}: <span dir="auto">{formatMoney(1234.56, currency.selected, locale)}</span></p>
                <p className="text-sm text-muted-foreground">{t('currency.no_conversion')}</p>
            </Panel>
            {auth.user?.type === 'admin' && (
                <Panel title={t('currency.manage')}>
                    <p className="text-sm text-muted-foreground">{t('currency.manage_help')}</p>
                    <form onSubmit={submit} className="flex flex-col items-start gap-4 sm:flex-row sm:items-end">
                        <Field label={t('currency.code')} error={form.errors.code}>
                            <Input value={form.data.code} onChange={event => form.setData('code', event.target.value.toUpperCase())} maxLength={3} pattern="[A-Z]{3}" required />
                        </Field>
                        <Button className="cursor-pointer" disabled={form.processing}>{t('currency.add')}</Button>
                    </form>
                    <ul className="flex flex-col gap-2">
                        {currency.available.map(code => (
                            <li key={code} className="flex items-center justify-between gap-3 rounded-lg border border-border p-3 text-sm">
                                <span>{code}{code === 'SAR' && ` (${t('currency.default')})`}</span>
                                {code !== 'SAR' && (
                                    <Button className="cursor-pointer" asChild variant="outline">
                                        <Link href={`/settings/currency/${code}`} method="delete" as="button"
                                            aria-label={t('currency.remove_named', { code })}
                                            onClick={event => { if (!window.confirm(t('currency.confirm_remove', { code }))) event.preventDefault(); }}>
                                            {t('currency.remove')}
                                        </Link>
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}
        </SettingsLayout>
    );
}
