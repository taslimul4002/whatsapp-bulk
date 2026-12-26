import { SearchableSelect } from '@/components/ui/searchable-select';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { User } from '@/types';

type NodeType = 'message' | 'choice' | 'handoff' | 'end';
type FlowOption = { label: string; next: string };
type FlowNode = {
    id: string;
    type: NodeType;
    message: string;
    next: string | null;
    options: FlowOption[];
    assigned_to: number | null;
};
type Flow = {
    id: number;
    name: string;
    trigger_type: 'inbound' | 'keyword';
    trigger_keyword: string | null;
    nodes: FlowNode[];
    active: boolean;
    stats: Partial<Record<'running' | 'waiting' | 'handed_off' | 'completed' | 'failed' | 'review' | 'suppressed', number>>;
};
type FlowForm = {
    name: string;
    trigger_type: Flow['trigger_type'];
    trigger_keyword: string;
    active: boolean;
    nodes: FlowNode[];
};
type Props = { flows: Flow[]; flow: Flow | null; assignees: User[]; hasAccount: boolean };

const selectClass = 'h-10 rounded-xl border border-border/80 bg-background px-3 text-sm text-foreground shadow-sm';

function starterNodes(): FlowNode[] {
    return [
        { id: 'welcome', type: 'message', message: 'Hi! How can we help you today?', next: 'menu', options: [], assigned_to: null },
        { id: 'menu', type: 'choice', message: 'Choose an option by replying with its number or text:', next: null, options: [
            { label: 'Sales', next: 'sales' },
            { label: 'Support', next: 'support' },
        ], assigned_to: null },
        { id: 'sales', type: 'message', message: 'Thanks. We will connect you with our sales team.', next: 'sales_handoff', options: [], assigned_to: null },
        { id: 'support', type: 'message', message: 'Thanks. We will connect you with our support team.', next: 'support_handoff', options: [], assigned_to: null },
        { id: 'sales_handoff', type: 'handoff', message: '', next: null, options: [], assigned_to: null },
        { id: 'support_handoff', type: 'handoff', message: '', next: null, options: [], assigned_to: null },
    ];
}

function FlowEditor({ flow, assignees, hasAccount }: { flow: Flow | null; assignees: User[]; hasAccount: boolean }) {
    const t = useTranslation();
    const form = useForm<FlowForm>({
        name: flow?.name ?? '',
        trigger_type: flow?.trigger_type ?? 'inbound',
        trigger_keyword: flow?.trigger_keyword ?? '',
        active: flow?.active ?? false,
        nodes: flow?.nodes ?? starterNodes(),
    });

    function updateNode(id: string, updates: Partial<FlowNode>) {
        form.setData('nodes', form.data.nodes.map(node => node.id === id ? { ...node, ...updates } : node));
    }

    function changeNodeType(node: FlowNode, type: NodeType) {
        updateNode(node.id, {
            type,
            message: type === 'message' ? node.message : type === 'handoff' ? node.message : '',
            next: null,
            options: type === 'choice' ? [{ label: 'Option 1', next: '' }, { label: 'Option 2', next: '' }] : [],
            assigned_to: null,
        });
    }

    function addNode(type: NodeType) {
        const id = `node_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
        const node: FlowNode = {
            id,
            type,
            message: '',
            next: null,
            options: type === 'choice' ? [{ label: 'Option 1', next: '' }, { label: 'Option 2', next: '' }] : [],
            assigned_to: null,
        };
        form.setData('nodes', [...form.data.nodes, node]);
    }

    function removeNode(id: string) {
        form.setData('nodes', form.data.nodes.filter(node => node.id !== id).map(node => ({
            ...node,
            next: node.next === id ? null : node.next,
            options: node.options.map(option => option.next === id ? { ...option, next: '' } : option),
        })));
    }

    function updateOption(node: FlowNode, index: number, updates: Partial<FlowOption>) {
        updateNode(node.id, {
            options: node.options.map((option, optionIndex) => optionIndex === index ? { ...option, ...updates } : option),
        });
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        if (flow) {
            form.put(`/flows/${flow.id}`, { preserveScroll: true });
        } else {
            form.post('/flows');
        }
    }

    const stepLabel = (node: FlowNode) => {
        const index = form.data.nodes.findIndex(item => item.id === node.id);
        return `${index + 1}. ${node.type === 'message' ? t('flows.message_type') : node.type === 'choice' ? t('flows.choice_type') : node.type === 'handoff' ? t('flows.handoff_type') : t('flows.end_type')}`;
    };

    return (
        <Panel title={t(flow ? 'flows.edit' : 'flows.create')}>
            <form onSubmit={submit} className="flex flex-col gap-5">
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t('flows.name')} error={form.errors.name}>
                        <Input maxLength={120} value={form.data.name} onChange={event => form.setData('name', event.target.value)} required />
                    </Field>
                    <Field label={t('flows.trigger')} error={form.errors.trigger_type}>
                        <SearchableSelect className={selectClass} value={form.data.trigger_type}
                            onChange={event => form.setData('trigger_type', event.target.value as Flow['trigger_type'])}>
                            <option value="inbound">{t('flows.trigger_inbound')}</option>
                            <option value="keyword">{t('flows.trigger_keyword')}</option>
                        </SearchableSelect>
                    </Field>
                    {form.data.trigger_type === 'keyword' && <Field label={t('flows.keyword')} error={form.errors.trigger_keyword}>
                        <Input maxLength={64} value={form.data.trigger_keyword} onChange={event => form.setData('trigger_keyword', event.target.value)} required />
                    </Field>}
                </div>

                <label className="flex items-center gap-2 text-sm font-medium">
                    <input type="checkbox" checked={form.data.active} onChange={event => form.setData('active', event.target.checked)} />
                    {t('flows.active')}
                </label>
                {!hasAccount && <p className="text-sm text-amber-700 dark:text-amber-300">{t('flows.no_account')}</p>}

                <section className="flex flex-col gap-4 rounded-xl border border-border/80 bg-muted/30 p-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h3 className="font-semibold">{t('flows.nodes')}</h3>
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" variant="outline" onClick={() => addNode('message')}>{t('flows.add_message')}</Button>
                            <Button type="button" variant="outline" onClick={() => addNode('choice')}>{t('flows.add_choice')}</Button>
                            <Button type="button" variant="outline" onClick={() => addNode('handoff')}>{t('flows.add_handoff')}</Button>
                            <Button type="button" variant="outline" onClick={() => addNode('end')}>{t('flows.add_end')}</Button>
                        </div>
                    </div>
                    {form.errors.nodes && <p role="alert" className="text-sm text-red-600">{t(form.errors.nodes)}</p>}
                    <div className="flex flex-col gap-3">
                        {form.data.nodes.map((node, index) => (
                            <article key={node.id} className="flex flex-col gap-4 rounded-xl border border-border bg-card p-4 shadow-sm">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <h4 className="font-semibold">{stepLabel(node)}</h4>
                                    <div className="flex items-center gap-2">
                                        <Field label={t('flows.node_type')}>
                                            <SearchableSelect className={selectClass} value={node.type}
                                                onChange={event => changeNodeType(node, event.target.value as NodeType)}>
                                                <option value="message">{t('flows.message_type')}</option>
                                                <option value="choice">{t('flows.choice_type')}</option>
                                                <option value="handoff">{t('flows.handoff_type')}</option>
                                                <option value="end">{t('flows.end_type')}</option>
                                            </SearchableSelect>
                                        </Field>
                                        <Button type="button" variant="outline" disabled={form.data.nodes.length <= 1}
                                            onClick={() => removeNode(node.id)}>{t('flows.remove')}</Button>
                                    </div>
                                </div>

                                {(node.type === 'message' || node.type === 'choice' || node.type === 'handoff') && (
                                    <Field label={node.type === 'handoff' ? t('flows.optional_handoff_message') : t('flows.content')}
                                        error={form.errors[`nodes.${index}.message`]}>
                                        <textarea className="min-h-24 rounded-xl border border-border/80 bg-background p-3 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/10"
                                            maxLength={4096} value={node.message} onChange={event => updateNode(node.id, { message: event.target.value })} />
                                    </Field>
                                )}

                                {node.type === 'message' && (
                                    <Field label={t('flows.next')} error={form.errors[`nodes.${index}.next`]}>
                                        <SearchableSelect className={selectClass} value={node.next ?? ''}
                                            onChange={event => updateNode(node.id, { next: event.target.value || null })}>
                                            <option value="">{t('flows.complete')}</option>
                                            {form.data.nodes.filter(target => target.id !== node.id).map(target => (
                                                <option key={target.id} value={target.id}>{stepLabel(target)}</option>
                                            ))}
                                        </SearchableSelect>
                                    </Field>
                                )}

                                {node.type === 'choice' && (
                                    <div className="flex flex-col gap-3">
                                        <p className="text-xs text-muted-foreground">{t('flows.choice_help')}</p>
                                        {form.errors[`nodes.${index}.options`] && <p role="alert" className="text-sm text-red-600">{t(form.errors[`nodes.${index}.options`])}</p>}
                                        {node.options.map((option, optionIndex) => (
                                            <div key={`${node.id}-${optionIndex}`} className="grid gap-3 sm:grid-cols-[minmax(8rem,1fr)_minmax(10rem,1fr)_auto]">
                                                <Field label={t('flows.option_label')} error={form.errors[`nodes.${index}.options.${optionIndex}.label`]}>
                                                    <Input maxLength={80} value={option.label} onChange={event => updateOption(node, optionIndex, { label: event.target.value })} />
                                                </Field>
                                                <Field label={t('flows.route_to')} error={form.errors[`nodes.${index}.options.${optionIndex}.next`]}>
                                                    <SearchableSelect className={selectClass} value={option.next} onChange={event => updateOption(node, optionIndex, { next: event.target.value })}>
                                                        <option value="">{t('flows.no_target')}</option>
                                                        {form.data.nodes.filter(target => target.id !== node.id).map(target => (
                                                            <option key={target.id} value={target.id}>{stepLabel(target)}</option>
                                                        ))}
                                                    </SearchableSelect>
                                                </Field>
                                                <Button type="button" variant="outline" disabled={node.options.length <= 2}
                                                    onClick={() => updateNode(node.id, { options: node.options.filter((_, current) => current !== optionIndex) })}>
                                                    {t('flows.remove')}
                                                </Button>
                                            </div>
                                        ))}
                                        <Button type="button" className="self-start" variant="outline" disabled={node.options.length >= 5}
                                            onClick={() => updateNode(node.id, { options: [...node.options, { label: '', next: '' }] })}>
                                            {t('flows.add_option')}
                                        </Button>
                                    </div>
                                )}

                                {node.type === 'handoff' && (
                                    <Field label={t('flows.assign_to')} error={form.errors[`nodes.${index}.assigned_to`]}>
                                        <SearchableSelect className={selectClass} value={node.assigned_to ?? ''}
                                            onChange={event => updateNode(node.id, { assigned_to: event.target.value ? Number(event.target.value) : null })}>
                                            <option value="">{t('flows.no_assignment')}</option>
                                            {assignees.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}
                                        </SearchableSelect>
                                    </Field>
                                )}
                            </article>
                        ))}
                    </div>
                    <p className="text-xs text-muted-foreground">{t('flows.builder_help')}</p>
                </section>

                {Object.entries(form.errors).filter(([key]) => key !== 'nodes').map(([key, error]) => (
                    <p key={key} role="alert" className="text-sm text-red-600">{t(error)}</p>
                ))}
                <div className="flex flex-wrap gap-2">
                    <Button disabled={form.processing}>{t('flows.save')}</Button>
                    {flow && <Button type="button" variant="outline" onClick={() => {
                        if (confirm(t('flows.confirm_delete'))) {
                            router.delete(`/flows/${flow.id}`);
                        }
                    }}>{t('flows.delete')}</Button>}
                </div>
            </form>
        </Panel>
    );
}

export default function Flows({ flows, flow, assignees, hasAccount }: Props) {
    const t = useTranslation();
    const [busyFlow, setBusyFlow] = useState<number | null>(null);
    const { errors } = usePage<{ errors: Record<string, string> }>().props;

    function toggle(flowToToggle: Flow) {
        router.patch(`/flows/${flowToToggle.id}`, { active: !flowToToggle.active }, {
            preserveScroll: true,
            onStart: () => setBusyFlow(flowToToggle.id),
            onFinish: () => setBusyFlow(null),
        });
    }

    return (
        <AppLayout title={t('flows.title')}>
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 className="text-xl font-semibold tracking-tight">{t('flows.title')}</h1>
                    <p className="mt-1 max-w-3xl text-sm text-muted-foreground">{t('flows.description')}</p>
                </div>
                <Button asChild variant="outline"><Link href="/flows">{t('flows.new')}</Link></Button>
            </div>

            <p className="rounded-xl border border-border bg-muted/40 p-4 text-sm text-muted-foreground">{t('flows.messaging_rules')}</p>
            {errors.active && <p role="alert" className="text-sm text-red-600">{t(errors.active)}</p>}

            <div className="grid items-start gap-6 xl:grid-cols-[minmax(16rem,1fr)_minmax(0,2fr)]">
                <Panel title={t('flows.title')}>
                    {flows.length === 0 ? <p className="text-sm text-muted-foreground">{t('flows.empty')}</p> : (
                        <ul className="flex flex-col gap-2">
                            {flows.map(item => (
                                <li key={item.id} className={`flex flex-col gap-3 rounded-xl border p-3 ${flow?.id === item.id ? 'border-primary/50 bg-primary/5' : 'border-border'}`}>
                                    <div className="flex items-start justify-between gap-3">
                                        <Link href={`/flows/${item.id}`} className="min-w-0 flex-1 text-start">
                                            <span className="block truncate font-medium">{item.name}</span>
                                            <span className="block text-xs text-muted-foreground">
                                                {t(item.trigger_type === 'inbound' ? 'flows.trigger_inbound' : 'flows.trigger_keyword')}
                                                {item.trigger_keyword ? ` · ${item.trigger_keyword}` : ''}
                                            </span>
                                        </Link>
                                        <span className={`shrink-0 rounded-full px-2 py-1 text-xs ${item.active ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'}`}>
                                            {t(item.active ? 'flows.active_status' : 'flows.inactive_status')}
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted-foreground">
                                        <span>{t('flows.runs')}: {Object.values(item.stats).reduce((total, count) => total + count, 0)}</span>
                                        <span>{t('flows.waiting')}: {item.stats.waiting ?? 0}</span>
                                        <span>{t('flows.handed_off')}: {item.stats.handed_off ?? 0}</span>
                                        <span>{t('flows.failed')}: {(item.stats.failed ?? 0) + (item.stats.review ?? 0)}</span>
                                    </div>
                                    <Button type="button" variant="outline" disabled={busyFlow === item.id || (!item.active && !hasAccount)}
                                        onClick={() => toggle(item)}>
                                        {t(item.active ? 'flows.deactivate' : 'flows.activate')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>

                <div className="flex flex-col gap-4">
                    <FlowEditor key={flow?.id ?? 'new'} flow={flow} assignees={assignees} hasAccount={hasAccount} />
                    {flow && (
                        <Panel title={t('flows.runs')}>
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {(['running', 'waiting', 'handed_off', 'completed', 'failed', 'review', 'suppressed'] as const).map(status => (
                                    <div key={status} className="rounded-xl border border-border bg-muted/30 p-3">
                                        <p className="text-xs text-muted-foreground">{t(`flows.${status}`)}</p>
                                        <p className="text-xl font-semibold">{flow.stats[status] ?? 0}</p>
                                    </div>
                                ))}
                            </div>
                        </Panel>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
