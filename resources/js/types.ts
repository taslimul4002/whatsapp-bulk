export type User = { id: number; name: string; email: string; type: 'admin' | 'user' };
export type Shared = {
    branding: { name: string; login_logo_light: string | null; login_logo_dark: string | null; system_logo_light: string | null; system_logo_dark: string | null; favicon: string | null };
    auth: { user: User | null; permissions: string[] };
    flash: { success: string | null; error: string | null; warning: string | null; info: string | null };
    errors?: Record<string, string>;
    locale: 'en' | 'ar';
    currency: { selected: string; available: string[] };
    translations: Record<string, string>;
    [key: string]: unknown;
};
