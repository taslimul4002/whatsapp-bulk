import { usePage } from '@inertiajs/react';
import { Check, ChevronDown } from 'lucide-react';
import { Children, isValidElement, useEffect, useId, useLayoutEffect, useRef, useState, type ComponentProps, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Shared } from '@/types';

type OptionProps = { value?: string | number; disabled?: boolean; children?: ReactNode };
type Option = { value: string; label: string; disabled: boolean };

function optionText(children: ReactNode): string {
    return Children.toArray(children).map(child => {
        if (typeof child === 'string' || typeof child === 'number') return String(child);
        return isValidElement<{ children?: ReactNode }>(child) ? optionText(child.props.children) : '';
    }).join('');
}

export function SearchableSelect({ children, className, value, defaultValue, disabled, required, onChange, ...props }: ComponentProps<'select'>) {
    const t = useTranslation();
    const { locale, translations } = usePage<Shared>().props;
    const input = useRef<HTMLInputElement>(null);
    const select = useRef<HTMLSelectElement>(null);
    const popup = useRef<HTMLDivElement>(null);
    const listId = useId();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [position, setPosition] = useState({ left: 0, top: 0, width: 0, maxHeight: 240, above: false });
    const [uncontrolledValue, setUncontrolledValue] = useState(defaultValue === undefined ? null : String(defaultValue));
    const options: Option[] = Children.toArray(children).flatMap(child => {
        if (!isValidElement<OptionProps>(child) || child.type !== 'option') return [];
        const label = optionText(child.props.children);
        return [{ value: String(child.props.value ?? label), label, disabled: Boolean(child.props.disabled) }];
    });
    const selectedValue = String(value ?? uncontrolledValue ?? options[0]?.value ?? '');
    const selected = options.find(option => option.value === selectedValue);
    const filtered = options.filter(option => option.label.toLocaleLowerCase().includes(query.trim().toLocaleLowerCase()));
    const enabled = filtered.filter(option => !option.disabled);
    const activeOption = enabled[Math.min(active, enabled.length - 1)];

    useLayoutEffect(() => {
        if (!open || !input.current) return;
        const updatePosition = () => {
            if (!input.current) return;
            const rect = input.current.getBoundingClientRect();
            const below = window.innerHeight - rect.bottom;
            const above = rect.top;
            const opensAbove = below < 180 && above > below;
            const maxHeight = Math.max(60, Math.min(240, (opensAbove ? above : below) - 8));
            setPosition({ left: rect.left, top: opensAbove ? rect.top - 4 : rect.bottom + 4, width: rect.width, maxHeight, above: opensAbove });
        };
        updatePosition();
        window.addEventListener('resize', updatePosition);
        window.addEventListener('scroll', updatePosition, true);
        return () => {
            window.removeEventListener('resize', updatePosition);
            window.removeEventListener('scroll', updatePosition, true);
        };
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const closeOutside = (event: PointerEvent) => {
            if (event.target instanceof Node && !input.current?.contains(event.target) && !popup.current?.contains(event.target)) {
                setOpen(false);
                setQuery('');
            }
        };
        document.addEventListener('pointerdown', closeOutside);
        return () => document.removeEventListener('pointerdown', closeOutside);
    }, [open]);

    useLayoutEffect(() => {
        if (input.current && select.current) {
            input.current.setCustomValidity(required && !selectedValue ? select.current.validationMessage : '');
        }
    }, [required, selectedValue, children]);

    useEffect(() => {
        if (open && activeOption) {
            document.getElementById(`${listId}-${options.indexOf(activeOption)}`)?.scrollIntoView({ block: 'nearest' });
        }
    }, [active, open, query]);

    function choose(option: Option) {
        if (!select.current || option.disabled) return;
        if (option.value !== selectedValue) {
            if (value === undefined) setUncontrolledValue(option.value);
            select.current.value = option.value;
            select.current.dispatchEvent(new Event('change', { bubbles: true }));
        }
        input.current?.focus();
        setOpen(false);
        setQuery('');
    }

    function showOptions() {
        if (disabled) return;
        setQuery('');
        setActive(0);
        setOpen(true);
    }

    return <span className="relative inline-block min-w-0">
        <input
            ref={input}
            id={props.id}
            aria-label={props['aria-label']}
            aria-labelledby={props['aria-labelledby']}
            aria-describedby={props['aria-describedby']}
            aria-invalid={props['aria-invalid']}
            aria-required={required || undefined}
            role="combobox"
            aria-autocomplete="list"
            aria-expanded={open}
            aria-controls={open ? listId : undefined}
            aria-activedescendant={open && activeOption ? `${listId}-${options.indexOf(activeOption)}` : undefined}
            autoComplete="off"
            disabled={disabled}
            value={open ? query : selected?.label ?? ''}
            placeholder={open ? t('contacts.search') : undefined}
            className={cn(className, 'w-full min-w-32 cursor-text pe-9 text-foreground focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10 disabled:cursor-not-allowed disabled:opacity-60')}
            onFocus={showOptions}
            onClick={() => { if (!open) showOptions(); }}
            onChange={event => { setQuery(event.target.value); setActive(0); setOpen(true); }}
            onKeyDown={event => {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    if (!open) showOptions();
                    else setActive(current => Math.max(0, Math.min(enabled.length - 1, current + (event.key === 'ArrowDown' ? 1 : -1))));
                } else if (event.key === 'Enter' && open) {
                    event.preventDefault();
                    if (activeOption) choose(activeOption);
                } else if (event.key === 'Escape' && open) {
                    event.preventDefault();
                    setOpen(false);
                    setQuery('');
                } else if (event.key === 'Tab') {
                    setOpen(false);
                    setQuery('');
                }
            }}
        />
        <ChevronDown size={16} aria-hidden="true" className="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
        <select {...props} id={undefined} ref={select} tabIndex={-1} aria-hidden="true" className="pointer-events-none absolute h-px w-px opacity-0" value={value} defaultValue={defaultValue} disabled={disabled} required={required} onChange={onChange} onInvalid={event => { event.preventDefault(); input.current?.focus(); input.current?.reportValidity(); }}>
            {children}
        </select>
        {open && createPortal(<div ref={popup} style={{ position: 'fixed', left: position.left, top: position.top, width: position.width, maxHeight: position.maxHeight, transform: position.above ? 'translateY(-100%)' : undefined }} className="z-[100] overflow-y-auto rounded-xl border border-border bg-card p-1 text-sm text-foreground shadow-xl">
            <div id={listId} role="listbox">
                {filtered.map(option => <div
                    key={option.value}
                    id={`${listId}-${options.indexOf(option)}`}
                    role="option"
                    aria-selected={option.value === selectedValue}
                    aria-disabled={option.disabled || undefined}
                    onMouseDown={event => event.preventDefault()}
                    onMouseMove={() => { if (!option.disabled) setActive(enabled.indexOf(option)); }}
                    onClick={() => choose(option)}
                    className={cn('flex cursor-pointer items-center gap-2 rounded-lg px-3 py-2', option === activeOption && 'bg-muted', option.disabled && 'cursor-not-allowed opacity-50')}
                >
                    <span className="min-w-0 flex-1 break-words">{option.label}</span>
                    {option.value === selectedValue && <Check size={16} className="shrink-0 text-primary" />}
                </div>)}
                {filtered.length === 0 && <p role="status" className="px-3 py-2 text-muted-foreground">{translations['common.no_matching_options'] ?? (locale === 'ar' ? 'لا توجد خيارات مطابقة.' : 'No matching options.')}</p>}
            </div>
        </div>, input.current?.closest('dialog[open]') ?? document.body)}
    </span>;
}
