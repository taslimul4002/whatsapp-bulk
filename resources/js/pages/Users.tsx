import { router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Field, Input } from '@/components/form';
import { Button } from '@/components/ui/button';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared, User } from '@/types';

type ManagedUser = User & {
    is_active: boolean;
    is_super_admin: boolean;
    permissions: { permission: string }[];
};

type UserForm = {
    name: string;
    email: string;
    password: string;
    password_confirmation: string;
    type: 'admin' | 'user';
    is_active: boolean;
    permissions: string[];
};

const permissionLabels: Record<string, string> = {
    'dashboard.view': 'nav.dashboard',
    'inbox.manage': 'inbox.title',
    'broadcasts.activity.view': 'activity.title',
    'contacts.view': 'nav.contacts',
    'broadcasts.manage': 'broadcasts.title',
    'templates.manage': 'templates.title',
    'translations.manage': 'nav.translations',
    'settings.view': 'nav.settings',
};

function UserDialog({ user, availablePermissions, onClose }: {
    user: ManagedUser | null;
    availablePermissions: string[];
    onClose: () => void;
}) {
    const t = useTranslation();
    const dialog = useRef<HTMLDialogElement>(null);
    const form = useForm<UserForm>({
        name: user?.name ?? '',
        email: user?.email ?? '',
        password: '',
        password_confirmation: '',
        type: user?.type ?? 'user',
        is_active: user?.is_active ?? true,
        permissions: user?.permissions.map(item => item.permission) ?? [],
    });

    useEffect(() => { dialog.current?.showModal(); }, []);

    function submit(event: FormEvent) {
        event.preventDefault();
        if (user) {
            form.put(`/users/${user.id}`, { onSuccess: onClose });
        } else {
            form.post('/users', { onSuccess: onClose });
        }
    }

    function togglePermission(permission: string) {
        form.setData('permissions', form.data.permissions.includes(permission)
            ? form.data.permissions.filter(item => item !== permission)
            : [...form.data.permissions, permission]);
    }

    return <dialog ref={dialog} aria-labelledby="user-dialog-title"
        onCancel={event => { event.preventDefault(); onClose(); }}
        onClick={event => { if (event.target === event.currentTarget) onClose(); }}
        className="m-auto max-h-[calc(100%-2rem)] w-[min(100%-2rem,48rem)] overflow-y-auto rounded-2xl border border-border bg-card p-0 text-foreground shadow-2xl backdrop:bg-black/40">
        <div className="flex items-center justify-between gap-4 border-b border-border px-5 py-4 sm:px-6">
            <h2 id="user-dialog-title" className="text-lg font-semibold">{user ? t('users.edit', { name: user.name }) : t('users.create')}</h2>
            <Button type="button" variant="ghost" size="icon" aria-label={t('contacts.close_dialog')} onClick={onClose}><X size={18} /></Button>
        </div>
        <form onSubmit={submit} className="flex flex-col gap-4 p-5 sm:p-6">
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label={t('profile.name')} error={form.errors.name}>
                    <Input value={form.data.name} onChange={event => form.setData('name', event.target.value)} required autoFocus />
                </Field>
                <Field label={t('profile.email')} error={form.errors.email}>
                    <Input type="email" value={form.data.email} onChange={event => form.setData('email', event.target.value)} required />
                </Field>
            </div>
            <Field label={t('users.account_type')} error={form.errors.type}>
                <SearchableSelect className="h-10 rounded-lg border border-border bg-card px-3" value={form.data.type}
                    onChange={event => form.setData('type', event.target.value === 'admin' ? 'admin' : 'user')}>
                    <option value="user">{t('users.user')}</option>
                    <option value="admin">{t('users.administrator')}</option>
                </SearchableSelect>
            </Field>
            {user && <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.data.is_active} onChange={event => form.setData('is_active', event.target.checked)} />
                {t('users.active')}
            </label>}
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label={t(user ? 'users.optional_password' : 'users.password')} error={form.errors.password}>
                    <Input type="password" autoComplete="new-password" value={form.data.password} onChange={event => form.setData('password', event.target.value)} required={!user} />
                </Field>
                <Field label={t('users.confirm_password')} error={form.errors.password_confirmation}>
                    <Input type="password" autoComplete="new-password" value={form.data.password_confirmation} onChange={event => form.setData('password_confirmation', event.target.value)} required={!user} />
                </Field>
            </div>
            <fieldset className="flex flex-col gap-2">
                <legend className="mb-2 text-sm font-medium">{t('users.permissions')}</legend>
                <p className="text-xs text-muted-foreground">{t('users.permissions_help')}</p>
                {availablePermissions.filter(permission => permissionLabels[permission]).map(permission => <label key={permission} className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.data.permissions.includes(permission)} onChange={() => togglePermission(permission)} />
                    {t(permissionLabels[permission])}
                </label>)}
                <p className="text-xs text-muted-foreground">{t('users.notifications_help')}</p>
                {form.errors.permissions && <span role="alert" className="text-sm text-red-600">{form.errors.permissions}</span>}
            </fieldset>
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={onClose} disabled={form.processing}>{t('contacts.cancel')}</Button>
                <Button type="submit" disabled={form.processing}>{t(user ? 'users.save' : 'users.create')}</Button>
            </div>
        </form>
    </dialog>;
}

export default function Users({ users, availablePermissions }: { users: ManagedUser[]; availablePermissions: string[] }) {
    const t = useTranslation();
    const { auth } = usePage<Shared>().props;
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<ManagedUser | null>(null);

    function remove(user: ManagedUser) {
        if (window.confirm(t('users.confirm_delete', { name: user.name }))) {
            router.delete(`/users/${user.id}`, { preserveScroll: true });
        }
    }

    return <AppLayout title={t('users.title')}>
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 className="text-xl font-semibold tracking-tight">{t('users.title')}</h1>
                <p className="mt-1 text-sm text-muted-foreground">{t('users.description')}</p>
            </div>
            <Button type="button" onClick={() => { setEditing(null); setDialogOpen(true); }}><Plus size={17} />{t('users.new')}</Button>
        </div>
        <section aria-label={t('users.accounts')} className="overflow-x-auto rounded-2xl border border-border/80 bg-card shadow-sm">
            <table className="w-full min-w-[700px] border-collapse text-sm">
                <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                    <tr>{['profile.name', 'profile.email', 'users.account_type', 'users.status', 'contacts.actions'].map(key =>
                        <th key={key} scope="col" className="px-4 py-3 text-start font-medium">{t(key)}</th>)}</tr>
                </thead>
                <tbody className="divide-y divide-border">
                    {users.map(user => <tr key={user.id} className="hover:bg-muted/20">
                        <td className="px-4 py-3 font-medium">{user.name}</td>
                        <td className="px-4 py-3">{user.email}</td>
                        <td className="px-4 py-3">{t(user.is_super_admin ? 'users.super_administrator' : user.type === 'admin' ? 'users.administrator' : 'users.user')}</td>
                        <td className="px-4 py-3">{t(user.is_active ? 'users.active' : 'users.inactive')}</td>
                        <td className="px-4 py-3">
                            {user.id !== auth.user?.id && !user.is_super_admin && <div className="flex gap-2">
                                <Button type="button" variant="outline" size="icon" aria-label={t('users.edit', { name: user.name })}
                                    title={t('users.edit', { name: user.name })} onClick={() => { setEditing(user); setDialogOpen(true); }}><Pencil size={16} aria-hidden="true" /></Button>
                                <Button type="button" variant="outline" size="icon" aria-label={`${t('contacts.delete')}: ${user.name}`}
                                    title={t('contacts.delete')} onClick={() => remove(user)}><Trash2 size={16} aria-hidden="true" /></Button>
                            </div>}
                        </td>
                    </tr>)}
                </tbody>
            </table>
        </section>
        {dialogOpen && <UserDialog user={editing} availablePermissions={availablePermissions} onClose={() => setDialogOpen(false)} />}
    </AppLayout>;
}
