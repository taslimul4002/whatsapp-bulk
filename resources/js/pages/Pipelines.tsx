import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Field, Input, Panel } from '@/components/form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';
import type { Shared, Workspace } from '@/types';

type Pipeline = { id: number; name: string };
type Stage = { id: number; name: string; position: number; outcome: 'open' | 'won' | 'lost' };
type Contact = { id: number; name: string; phone: string };
type Deal = { id: number; title: string; stage_id: number; value: string; currency: string; description: string | null; contact_id?: number | null; contact: Contact | null; conversations: { id: number }[] };
type Props = {
    workspaces: Workspace[]; workspace: Workspace | null; pipelines: Pipeline[]; pipeline: Pipeline | null;
    stages: Stage[]; deals: Deal[]; contacts: Contact[]; canViewContacts: boolean;
    analytics: { outcome: Stage['outcome']; currency: string; deal_count: number; total_value: string }[];
};
const selectClass = 'h-10 rounded-lg border border-border bg-card px-3 text-sm';

function PipelineForm({ base, pipeline }: { base: string; pipeline?: Pipeline }) {
    const t = useTranslation();
    const form = useForm({ name: pipeline?.name ?? '' });
    const url = `${base}${pipeline ? `/${pipeline.id}` : ''}`;
    function submit(event: FormEvent) {
        event.preventDefault();
        if (pipeline) form.put(url, { preserveScroll: true });
        else form.post(url, { onSuccess: () => form.reset() });
    }
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
        <Field label={t('pipelines.pipeline')} error={form.errors.name}><Input value={form.data.name} maxLength={100} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Button disabled={form.processing}>{t(pipeline ? 'common.save' : 'pipelines.create_pipeline')}</Button>
        {pipeline && <Button type="button" variant="outline" onClick={() => { if (confirm(t('pipelines.confirm_pipeline_delete'))) router.delete(url); }}>{t('pipelines.delete_pipeline')}</Button>}
    </form>;
}

function StageForm({ base, stage, position }: { base: string; stage?: Stage; position: number }) {
    const t = useTranslation();
    const form = useForm({ name: stage?.name ?? '', position: stage?.position ?? position, outcome: stage?.outcome ?? 'open' as Stage['outcome'] });
    const url = `${base}/stages${stage ? `/${stage.id}` : ''}`;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { if (!stage) form.reset(); } };
        if (stage) form.put(url, options); else form.post(url, options);
    }
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
        <Field label={t('pipelines.stage_name')} error={form.errors.name}><Input value={form.data.name} maxLength={100} onChange={event => form.setData('name', event.target.value)} required /></Field>
        <Field label={t('pipelines.position')} error={form.errors.position}><Input type="number" min={0} max={100000} value={form.data.position} onChange={event => form.setData('position', Number(event.target.value))} required /></Field>
        <Field label={t('pipelines.outcome')} error={form.errors.outcome}><select className={selectClass} value={form.data.outcome} onChange={event => form.setData('outcome', event.target.value as Stage['outcome'])}>
            {(['open', 'won', 'lost'] as const).map(outcome => <option key={outcome} value={outcome}>{t(`pipelines.${outcome}`)}</option>)}
        </select></Field>
        <Button disabled={form.processing} variant="outline">{t(stage ? 'common.save' : 'pipelines.add_stage')}</Button>
        {stage && <Button type="button" variant="outline" onClick={() => { if (confirm(t('pipelines.confirm_stage_delete'))) router.delete(url, { preserveScroll: true }); }}>{t('contacts.delete')}</Button>}
    </form>;
}

function DealForm({ base, stages, contacts, canViewContacts, deal, onCancel }: { base: string; stages: Stage[]; contacts: Contact[]; canViewContacts: boolean; deal: Deal | null; onCancel: () => void }) {
    const t = useTranslation();
    const { currency } = usePage<Shared>().props;
    const form = useForm({
        title: deal?.title ?? '', stage_id: String(deal?.stage_id ?? stages[0]?.id ?? ''),
        value: String(deal?.value ?? '0'), currency: deal?.currency ?? currency.selected,
        description: deal?.description ?? '', contact_id: String(deal?.contact_id ?? ''),
    });
    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform(data => {
            if (canViewContacts) return data;
            const { contact_id: _contact, ...rest } = data;
            return rest;
        });
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); onCancel(); } };
        if (deal) form.put(`${base}/deals/${deal.id}`, options); else form.post(`${base}/deals`, options);
    }
    return <form onSubmit={submit} className="flex flex-col gap-4">
        <div className="grid gap-4 sm:grid-cols-2">
            <Field label={t('pipelines.deal_title')} error={form.errors.title}><Input value={form.data.title} maxLength={255} onChange={event => form.setData('title', event.target.value)} required /></Field>
            <Field label={t('pipelines.stage')} error={form.errors.stage_id}><select className={selectClass} value={form.data.stage_id} onChange={event => form.setData('stage_id', event.target.value)} required>{stages.map(stage => <option key={stage.id} value={stage.id}>{stage.name}</option>)}</select></Field>
            <Field label={t('pipelines.value')} error={form.errors.value}><Input type="number" min="0" max="9999999999999.99" step="0.01" value={form.data.value} onChange={event => form.setData('value', event.target.value)} required /></Field>
            <Field label={t('pipelines.currency')} error={form.errors.currency}><select className={selectClass} value={form.data.currency} onChange={event => form.setData('currency', event.target.value)} required>
                {deal && !currency.available.includes(deal.currency) && <option value={deal.currency}>{deal.currency}</option>}
                {currency.available.map(code => <option key={code} value={code}>{code}</option>)}
            </select></Field>
            {canViewContacts && <Field label={t('pipelines.contact')} error={form.errors.contact_id}><select className={selectClass} value={form.data.contact_id} onChange={event => form.setData('contact_id', event.target.value)}>
                <option value="">{t('pipelines.no_contact')}</option>{contacts.map(contact => <option key={contact.id} value={contact.id}>{contact.name} ({contact.phone})</option>)}
            </select></Field>}
        </div>
        <Field label={t('pipelines.description')} error={form.errors.description}><textarea className="min-h-24 rounded-xl border border-border bg-background p-3" maxLength={4000} value={form.data.description} onChange={event => form.setData('description', event.target.value)} /></Field>
        <div className="flex gap-2"><Button disabled={form.processing}>{t('common.save')}</Button>{deal && <Button type="button" variant="outline" onClick={onCancel}>{t('contacts.cancel')}</Button>}</div>
    </form>;
}

export default function Pipelines({ workspaces, workspace, pipelines, pipeline, stages, deals, contacts, canViewContacts, analytics }: Props) {
    const t = useTranslation();
    const errors = usePage().props.errors;
    const [editing, setEditing] = useState<Deal | null>(null);
    const [dragging, setDragging] = useState<number | null>(null);
    const base = workspace ? `/workspaces/${workspace.id}/pipelines` : '';
    const pipelineBase = pipeline ? `${base}/${pipeline.id}` : '';
    function move(deal: number, stage: number) {
        router.patch(`${pipelineBase}/deals/${deal}/stage`, { stage_id: stage }, { preserveScroll: true });
    }
    return <AppLayout title={t('pipelines.title')}>
        <h1 className="text-2xl font-semibold">{t('pipelines.title')}</h1>
        {Object.values(errors).map((error, index) => <p role="alert" key={index} className="text-sm text-red-600">{t(error)}</p>)}
        <Field label={t('contacts.workspace')}><select className={selectClass} value={workspace?.id ?? ''} onChange={event => { setEditing(null); router.visit(event.target.value ? `/workspaces/${event.target.value}/pipelines` : '/pipelines'); }}>
            <option value="">{t('contacts.select_workspace')}</option>{workspaces.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
        </select></Field>
        {workspace && <>
            <Panel title={t('pipelines.create_pipeline')}><PipelineForm key={workspace.id} base={base} /></Panel>
            {pipelines.length === 0 && <p className="text-sm text-muted-foreground">{t('pipelines.no_pipelines')}</p>}
            {pipelines.length > 0 && <Field label={t('pipelines.pipeline')}><select className={selectClass} value={pipeline?.id ?? ''} onChange={event => { setEditing(null); router.visit(`${base}?pipeline=${event.target.value}`); }}>
                {pipelines.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
            </select></Field>}
            {pipeline && <>
                <Panel title={t('pipelines.edit_pipeline')}><PipelineForm key={pipeline.id} base={base} pipeline={pipeline} /></Panel>
                <Panel title={t('pipelines.stages')}>
                    <StageForm key={`new-${pipeline.id}`} base={pipelineBase} position={stages.length * 10} />
                    {stages.map(stage => <StageForm key={stage.id} base={pipelineBase} stage={stage} position={0} />)}
                </Panel>
                {stages.length === 0 ? <p className="text-sm text-muted-foreground">{t('pipelines.no_stages')}</p> : <>
                    <Panel title={t(editing ? 'pipelines.edit_deal' : 'pipelines.create_deal')}>
                        <DealForm key={`${pipeline.id}-${editing?.id ?? 'new'}`} base={pipelineBase} stages={stages} contacts={contacts} canViewContacts={canViewContacts} deal={editing} onCancel={() => setEditing(null)} />
                    </Panel>
                    <Panel title={t('pipelines.board')}>
                        <p className="text-sm text-muted-foreground">{t('pipelines.board_help')}</p>
                        <div className="flex gap-4 overflow-x-auto pb-2">
                            {stages.map(stage => <section key={stage.id} className="flex w-72 shrink-0 flex-col gap-3 rounded-xl bg-muted/50 p-3" onDragOver={event => event.preventDefault()} onDrop={event => { event.preventDefault(); if (dragging !== null) move(dragging, stage.id); setDragging(null); }}>
                                <h3 className="font-semibold">{stage.name} <span className="text-xs font-normal text-muted-foreground">({t(`pipelines.${stage.outcome}`)})</span></h3>
                                {deals.filter(deal => deal.stage_id === stage.id).length === 0 && <p className="text-sm text-muted-foreground">{t('pipelines.no_deals')}</p>}
                                {deals.filter(deal => deal.stage_id === stage.id).map(deal => <article key={deal.id} draggable onDragStart={() => setDragging(deal.id)} onDragEnd={() => setDragging(null)} className="flex flex-col gap-3 rounded-xl border border-border bg-card p-3 shadow-sm">
                                    <div><h4 className="font-medium">{deal.title}</h4><p className="text-sm">{deal.value} {deal.currency}</p></div>
                                    {deal.description && <p className="whitespace-pre-wrap text-sm text-muted-foreground">{deal.description}</p>}
                                    {deal.contact && <Link className="text-sm underline" href={`/workspaces/${workspace.id}/contacts/${deal.contact.id}/profile`}>{deal.contact.name}</Link>}
                                    {deal.conversations.map(conversation => <Link key={conversation.id} className="text-sm underline" href={`/inbox/${conversation.id}`}>{t('pipelines.conversation')} #{conversation.id}</Link>)}
                                    <Field label={t('pipelines.stage')}><select className={selectClass} value={deal.stage_id} onChange={event => move(deal.id, Number(event.target.value))}>{stages.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}</select></Field>
                                    <div className="flex gap-2"><Button type="button" variant="outline" onClick={() => setEditing(deal)}>{t('contacts.edit')}</Button><Button type="button" variant="outline" onClick={() => { if (confirm(t('pipelines.confirm_deal_delete'))) router.delete(`${pipelineBase}/deals/${deal.id}`, { preserveScroll: true, onSuccess: () => setEditing(null) }); }}>{t('contacts.delete')}</Button></div>
                                </article>)}
                            </section>)}
                        </div>
                    </Panel>
                </>}
                <Panel title={t('pipelines.analytics')}>
                    <p className="text-sm text-muted-foreground">{t('pipelines.analytics_help')}</p>
                    {analytics.length === 0 ? <p className="text-sm">{t('pipelines.analytics_empty')}</p> : <ul className="flex flex-wrap gap-3">{analytics.map(item => <li key={`${item.outcome}-${item.currency}`} className="rounded-xl border border-border p-3 text-sm"><strong>{t(`pipelines.${item.outcome}`)}</strong><p>{t('pipelines.deal_count')}: {item.deal_count}</p><p>{item.total_value} {item.currency}</p></li>)}</ul>}
                </Panel>
            </>}
        </>}
    </AppLayout>;
}
