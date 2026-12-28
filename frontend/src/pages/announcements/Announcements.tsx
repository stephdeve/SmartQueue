/**
 * Annonces aux clients (admin et agents).
 *
 * Une annonce s'affiche en bandeau dans l'application tant qu'elle est active et
 * peut notifier les clients concernés à sa publication. L'admin publie pour tout
 * l'établissement ou un service ; un agent pour les services qui lui sont affectés
 * (droits vérifiés par l'API : /api/announcements).
 */
import { useCallback, useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'
import { format } from 'date-fns'
import { fr } from 'date-fns/locale'
import {
  AlertTriangle,
  BellOff,
  BellRing,
  Ban,
  ClipboardList,
  Info,
  Loader2,
  Megaphone,
  Pencil,
  Plus,
  Square,
  Users,
} from 'lucide-react'
import { api } from '@/api/axios'
import { useAppSelector } from '@/store'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Switch } from '@/components/ui/switch'
import { Badge } from '@/components/ui/badge'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { cn, parseApiDate } from '@/lib/utils'

type AnnouncementType = 'info' | 'disruption' | 'closure' | 'request'
type PushAudience = 'none' | 'today' | 'all'
type State = 'active' | 'scheduled' | 'ended'

type Announcement = {
  id: number
  service_id: number | null
  service_name: string | null
  type: AnnouncementType
  title: string
  message: string
  blocks_tickets: boolean
  starts_at: string
  ends_at: string
  state: State
  ended_at: string | null
  push_audience: PushAudience
  push_sent_at: string | null
  push_recipients: number
  created_at: string
  author: { id: number; name: string } | null
  can_manage: boolean
}

type ServiceOption = { id: number; name: string }

const TITLE_MAX = 120
const MESSAGE_MAX = 500
const WHOLE_ESTABLISHMENT = 'all'

const TYPES: Record<
  AnnouncementType,
  { label: string; hint: string; icon: typeof Info; tone: string; banner: string }
> = {
  info: {
    label: 'Information',
    hint: 'Horaires, nouveauté, rappel…',
    icon: Info,
    tone: 'text-blue-700 bg-blue-50 border-blue-200 dark:text-blue-300 dark:bg-blue-950/40 dark:border-blue-900',
    banner: 'bg-blue-50 border-blue-300 text-blue-900 dark:bg-blue-950/50 dark:border-blue-800 dark:text-blue-100',
  },
  disruption: {
    label: 'Perturbation',
    hint: 'Panne de réseau, attente allongée…',
    icon: AlertTriangle,
    tone: 'text-amber-700 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-950/40 dark:border-amber-900',
    banner: 'bg-amber-50 border-amber-300 text-amber-900 dark:bg-amber-950/50 dark:border-amber-800 dark:text-amber-100',
  },
  closure: {
    label: 'Fermeture',
    hint: 'Service ou agence fermé',
    icon: Ban,
    tone: 'text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/40 dark:border-red-900',
    banner: 'bg-red-50 border-red-300 text-red-900 dark:bg-red-950/50 dark:border-red-800 dark:text-red-100',
  },
  request: {
    label: 'Demande aux clients',
    hint: 'Pièce à apporter, consigne…',
    icon: ClipboardList,
    tone: 'text-violet-700 bg-violet-50 border-violet-200 dark:text-violet-300 dark:bg-violet-950/40 dark:border-violet-900',
    banner: 'bg-violet-50 border-violet-300 text-violet-900 dark:bg-violet-950/50 dark:border-violet-800 dark:text-violet-100',
  },
}

const BLOCKING_TYPES: AnnouncementType[] = ['disruption', 'closure']

const STATE_BADGE: Record<State, { label: string; variant: 'success' | 'info' | 'secondary' }> = {
  active: { label: 'En cours', variant: 'success' },
  scheduled: { label: 'Programmée', variant: 'info' },
  ended: { label: 'Terminée', variant: 'secondary' },
}

const AUDIENCES: { value: PushAudience; label: string; hint: string }[] = [
  { value: 'none', label: 'Ne pas notifier', hint: 'Le bandeau reste visible dans l’application.' },
  { value: 'today', label: 'Clients avec un ticket aujourd’hui', hint: 'Ceux qui sont en file ou vont venir.' },
  {
    value: 'all',
    label: 'Tous les clients concernés',
    hint: 'Tickets du jour, favoris et clients des 30 derniers jours.',
  },
]

/** Valeur pour <input type="datetime-local"> (heure du navigateur). */
function toLocalInput(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

function endOfToday(): Date {
  const d = new Date()
  d.setHours(23, 59, 0, 0)
  return d
}

function fmt(date: Date): string {
  return format(date, "EEE d MMM 'à' HH:mm", { locale: fr })
}

function periodLabel(a: Announcement): string {
  const start = parseApiDate(a.starts_at)
  const end = parseApiDate(a.ended_at ?? a.ends_at)
  if (!start || !end) return ''
  if (a.state === 'ended') return `Du ${fmt(start)} au ${fmt(end)}`
  if (a.state === 'scheduled') return `Du ${fmt(start)} au ${fmt(end)}`
  return `Jusqu’au ${fmt(end)}`
}

function pushLabel(a: Announcement): { text: string; icon: typeof BellRing } {
  if (a.push_audience === 'none') return { text: 'Sans notification', icon: BellOff }
  if (a.push_sent_at) {
    return {
      text: `Notifiée à ${a.push_recipients} client${a.push_recipients > 1 ? 's' : ''}`,
      icon: BellRing,
    }
  }
  return {
    text: a.state === 'scheduled' ? 'Notification au début de l’annonce' : 'Notification en cours d’envoi',
    icon: BellRing,
  }
}

function errorMessage(e: any, fallback: string): string {
  return e?.response?.data?.message || e?.message || fallback
}

/** Le bandeau tel que le client le verra dans l'application. */
function BannerPreview({ type, title, message }: { type: AnnouncementType; title: string; message: string }) {
  const meta = TYPES[type]
  const Icon = meta.icon
  return (
    <div className={cn('rounded-xl border px-4 py-3 flex gap-3', meta.banner)}>
      <Icon className="h-5 w-5 mt-0.5 shrink-0" aria-hidden />
      <div className="min-w-0">
        <p className="font-semibold leading-snug break-words">{title || 'Titre de l’annonce'}</p>
        <p className="text-sm opacity-90 mt-0.5 whitespace-pre-line break-words">
          {message || 'Votre message aux clients.'}
        </p>
      </div>
    </div>
  )
}

type FormState = {
  type: AnnouncementType
  target: string
  title: string
  message: string
  startNow: boolean
  startsAt: string
  endsAt: string
  blocksTickets: boolean
  pushAudience: PushAudience
}

function emptyForm(defaultTarget: string): FormState {
  const now = new Date()
  return {
    type: 'disruption',
    target: defaultTarget,
    title: '',
    message: '',
    startNow: true,
    startsAt: toLocalInput(now),
    endsAt: toLocalInput(endOfToday()),
    blocksTickets: false,
    pushAudience: 'today',
  }
}

function AnnouncementForm({
  open,
  onClose,
  onSaved,
  editing,
  services,
  isAdmin,
}: {
  open: boolean
  onClose: () => void
  onSaved: () => void
  editing: Announcement | null
  services: ServiceOption[]
  isAdmin: boolean
}) {
  const defaultTarget = isAdmin ? WHOLE_ESTABLISHMENT : services[0] ? String(services[0].id) : ''
  const [form, setForm] = useState<FormState>(() => emptyForm(defaultTarget))
  const [saving, setSaving] = useState(false)
  const [audienceCount, setAudienceCount] = useState<number | null>(null)
  const [countLoading, setCountLoading] = useState(false)

  useEffect(() => {
    if (!open) return
    if (editing) {
      const end = parseApiDate(editing.ends_at)
      setForm({
        type: editing.type,
        target: editing.service_id ? String(editing.service_id) : WHOLE_ESTABLISHMENT,
        title: editing.title,
        message: editing.message,
        startNow: true,
        startsAt: toLocalInput(parseApiDate(editing.starts_at) ?? new Date()),
        endsAt: toLocalInput(end ?? endOfToday()),
        blocksTickets: editing.blocks_tickets,
        pushAudience: editing.push_audience,
      })
    } else {
      setForm(emptyForm(defaultTarget))
    }
    // Réinitialisé à l'ouverture seulement : l'arrivée de la liste des services ne
    // doit pas effacer une saisie en cours.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, editing])

  const set = <K extends keyof FormState>(key: K, value: FormState[K]) =>
    setForm((f) => ({ ...f, [key]: value }))

  const canBlock = BLOCKING_TYPES.includes(form.type)
  const serviceId = form.target === WHOLE_ESTABLISHMENT ? null : Number(form.target)

  // Nombre de destinataires de la notification, recalculé quand la cible change
  useEffect(() => {
    if (!open || editing || form.pushAudience === 'none' || !form.target) {
      setAudienceCount(null)
      return
    }
    let cancelled = false
    setCountLoading(true)
    const t = setTimeout(async () => {
      try {
        const { data } = await api.get('/api/announcements/audience', {
          params: { push_audience: form.pushAudience, ...(serviceId ? { service_id: serviceId } : {}) },
        })
        if (!cancelled) setAudienceCount(typeof data?.count === 'number' ? data.count : null)
      } catch {
        if (!cancelled) setAudienceCount(null)
      } finally {
        if (!cancelled) setCountLoading(false)
      }
    }, 250)
    return () => {
      cancelled = true
      clearTimeout(t)
    }
  }, [open, editing, form.pushAudience, form.target, serviceId])

  const startDate = form.startNow ? new Date() : new Date(form.startsAt)
  const endDate = new Date(form.endsAt)
  const periodError =
    Number.isNaN(endDate.getTime()) || Number.isNaN(startDate.getTime())
      ? 'Indiquez une date valide.'
      : endDate <= startDate
        ? 'La fin doit être après le début.'
        : null

  const canSubmit =
    form.title.trim().length > 0 &&
    form.message.trim().length > 0 &&
    !!form.target &&
    !periodError &&
    !saving

  const submit = async () => {
    if (!canSubmit) return
    setSaving(true)
    try {
      if (editing) {
        await api.patch(`/api/announcements/${editing.id}`, {
          type: form.type,
          title: form.title.trim(),
          message: form.message.trim(),
          ends_at: endDate.toISOString(),
          blocks_tickets: canBlock && form.blocksTickets,
        })
        toast.success('Annonce modifiée')
      } else {
        await api.post('/api/announcements', {
          type: form.type,
          title: form.title.trim(),
          message: form.message.trim(),
          service_id: serviceId,
          ...(form.startNow ? {} : { starts_at: startDate.toISOString() }),
          ends_at: endDate.toISOString(),
          blocks_tickets: canBlock && form.blocksTickets,
          push_audience: form.pushAudience,
        })
        toast.success(form.startNow ? 'Annonce publiée' : 'Annonce programmée', {
          description:
            form.pushAudience === 'none'
              ? 'Elle est visible dans l’application.'
              : form.startNow
                ? 'Elle est visible dans l’application et la notification part maintenant.'
                : 'Les clients seront notifiés à l’heure de début.',
        })
      }
      onSaved()
      onClose()
    } catch (e: any) {
      toast.error(errorMessage(e, 'Impossible d’enregistrer l’annonce'))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-2xl max-h-[92vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{editing ? 'Modifier l’annonce' : 'Nouvelle annonce'}</DialogTitle>
          <DialogDescription>
            Le bandeau s’affiche dans l’application sur la fiche de l’établissement et sur le ticket des
            clients concernés, jusqu’à la fin de l’annonce.
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-5">
          {/* Type */}
          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">Type d’annonce</legend>
            <div className="grid grid-cols-2 gap-2">
              {(Object.keys(TYPES) as AnnouncementType[]).map((t) => {
                const meta = TYPES[t]
                const Icon = meta.icon
                const selected = form.type === t
                return (
                  <button
                    key={t}
                    type="button"
                    aria-pressed={selected}
                    onClick={() => {
                      set('type', t)
                      if (!BLOCKING_TYPES.includes(t)) set('blocksTickets', false)
                    }}
                    className={cn(
                      'flex items-start gap-2 rounded-lg border p-3 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                      selected ? meta.tone + ' ring-1 ring-current' : 'border-border hover:bg-muted/60',
                    )}
                  >
                    <Icon className="h-4 w-4 mt-0.5 shrink-0" aria-hidden />
                    <span>
                      <span className="block text-sm font-medium">{meta.label}</span>
                      <span className="block text-xs text-muted-foreground">{meta.hint}</span>
                    </span>
                  </button>
                )
              })}
            </div>
          </fieldset>

          {/* Cible */}
          <div className="space-y-2">
            <Label>Concerne</Label>
            <Select value={form.target} onValueChange={(v) => set('target', v)} disabled={!!editing}>
              <SelectTrigger>
                <SelectValue placeholder="Choisir un service" />
              </SelectTrigger>
              <SelectContent>
                {isAdmin && <SelectItem value={WHOLE_ESTABLISHMENT}>Tout l’établissement</SelectItem>}
                {services.map((s) => (
                  <SelectItem key={s.id} value={String(s.id)}>
                    {s.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {!isAdmin && services.length === 0 && (
              <p className="text-xs text-destructive">Aucun service ne vous est affecté.</p>
            )}
          </div>

          {/* Texte */}
          <div className="space-y-2">
            <div className="flex items-baseline justify-between">
              <Label htmlFor="announcement-title">Titre</Label>
              <span className="text-xs text-muted-foreground">
                {form.title.length}/{TITLE_MAX}
              </span>
            </div>
            <Input
              id="announcement-title"
              value={form.title}
              maxLength={TITLE_MAX}
              placeholder="Ex. : Réseau en panne"
              onChange={(e) => set('title', e.target.value)}
            />
          </div>
          <div className="space-y-2">
            <div className="flex items-baseline justify-between">
              <Label htmlFor="announcement-message">Message aux clients</Label>
              <span className="text-xs text-muted-foreground">
                {form.message.length}/{MESSAGE_MAX}
              </span>
            </div>
            <Textarea
              id="announcement-message"
              value={form.message}
              maxLength={MESSAGE_MAX}
              rows={3}
              placeholder="Ex. : Nos systèmes sont indisponibles ce matin. Inutile de vous déplacer avant 14 h."
              onChange={(e) => set('message', e.target.value)}
            />
          </div>

          {/* Période */}
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label htmlFor="announcement-start">Début</Label>
              {editing ? (
                <p className="text-sm text-muted-foreground py-2">
                  {fmt(parseApiDate(editing.starts_at) ?? new Date())}
                </p>
              ) : (
                <>
                  <div className="flex items-center gap-2">
                    <Switch
                      id="announcement-start-now"
                      checked={form.startNow}
                      onCheckedChange={(v) => set('startNow', v)}
                    />
                    <Label htmlFor="announcement-start-now" className="font-normal">
                      Maintenant
                    </Label>
                  </div>
                  {!form.startNow && (
                    <Input
                      id="announcement-start"
                      type="datetime-local"
                      value={form.startsAt}
                      onChange={(e) => set('startsAt', e.target.value)}
                    />
                  )}
                </>
              )}
            </div>
            <div className="space-y-2">
              <Label htmlFor="announcement-end">Fin</Label>
              <Input
                id="announcement-end"
                type="datetime-local"
                value={form.endsAt}
                onChange={(e) => set('endsAt', e.target.value)}
              />
              {periodError && <p className="text-xs text-destructive">{periodError}</p>}
            </div>
          </div>

          {/* Suspension des tickets */}
          <div
            className={cn(
              'flex items-start justify-between gap-4 rounded-lg border p-3',
              !canBlock && 'opacity-60',
            )}
          >
            <div>
              <Label htmlFor="announcement-blocks" className="font-medium">
                Suspendre les nouveaux tickets pendant l’annonce
              </Label>
              <p className="text-xs text-muted-foreground mt-0.5">
                {canBlock
                  ? 'Les clients ne peuvent plus prendre de ticket (application et QR code) ; le message de l’annonce leur explique pourquoi. Les tickets créés au guichet restent possibles.'
                  : 'Réservé aux annonces de perturbation ou de fermeture.'}
              </p>
            </div>
            <Switch
              id="announcement-blocks"
              checked={canBlock && form.blocksTickets}
              disabled={!canBlock}
              onCheckedChange={(v) => set('blocksTickets', v)}
            />
          </div>

          {/* Notification */}
          {!editing && (
            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">Notification</legend>
              <div className="space-y-2">
                {AUDIENCES.map((a) => (
                  <label
                    key={a.value}
                    className={cn(
                      'flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition-colors',
                      form.pushAudience === a.value ? 'border-primary bg-primary/5' : 'hover:bg-muted/60',
                    )}
                  >
                    <input
                      type="radio"
                      name="push-audience"
                      className="mt-1 accent-[hsl(var(--primary))]"
                      checked={form.pushAudience === a.value}
                      onChange={() => set('pushAudience', a.value)}
                    />
                    <span className="flex-1">
                      <span className="block text-sm font-medium">{a.label}</span>
                      <span className="block text-xs text-muted-foreground">{a.hint}</span>
                    </span>
                    {form.pushAudience === a.value && a.value !== 'none' && (
                      <span className="flex items-center gap-1 text-xs font-medium text-foreground whitespace-nowrap">
                        <Users className="h-3.5 w-3.5" aria-hidden />
                        {countLoading ? (
                          <Loader2 className="h-3.5 w-3.5 animate-spin" aria-label="Calcul" />
                        ) : audienceCount !== null ? (
                          `${audienceCount} client${audienceCount > 1 ? 's' : ''}`
                        ) : (
                          '—'
                        )}
                      </span>
                    )}
                  </label>
                ))}
              </div>
              <p className="text-xs text-muted-foreground">
                5 annonces avec notification au plus par jour et par établissement.
              </p>
            </fieldset>
          )}

          {/* Aperçu */}
          <div className="space-y-2">
            <p className="text-sm font-medium">Aperçu dans l’application</p>
            <BannerPreview type={form.type} title={form.title.trim()} message={form.message.trim()} />
          </div>
        </div>

        <DialogFooter className="gap-2 sm:gap-0">
          <Button variant="outline" onClick={onClose} disabled={saving}>
            Annuler
          </Button>
          <Button onClick={submit} disabled={!canSubmit}>
            {saving && <Loader2 className="h-4 w-4 mr-2 animate-spin" aria-hidden />}
            {editing ? 'Enregistrer' : form.startNow ? 'Publier' : 'Programmer'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function AnnouncementCard({
  a,
  onEdit,
  onEnd,
}: {
  a: Announcement
  onEdit: (a: Announcement) => void
  onEnd: (a: Announcement) => void
}) {
  const meta = TYPES[a.type]
  const Icon = meta.icon
  const push = pushLabel(a)
  const PushIcon = push.icon
  const state = STATE_BADGE[a.state]
  const editable = a.can_manage && a.state !== 'ended'

  return (
    <article className="bg-card rounded-xl border border-border p-4 sm:p-5 shadow-sm">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="flex gap-3 min-w-0">
          <div className={cn('h-10 w-10 shrink-0 rounded-lg border flex items-center justify-center', meta.tone)}>
            <Icon className="h-5 w-5" aria-hidden />
          </div>
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-2">
              <h3 className="font-semibold text-foreground break-words">{a.title}</h3>
              <Badge variant={state.variant}>{state.label}</Badge>
              {a.blocks_tickets && a.state !== 'ended' && (
                <Badge variant="destructive">Tickets suspendus</Badge>
              )}
            </div>
            <p className="text-sm text-muted-foreground mt-1 whitespace-pre-line break-words">{a.message}</p>
            <div className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
              <span>{meta.label}</span>
              <span>{a.service_name ?? 'Tout l’établissement'}</span>
              <span>{periodLabel(a)}</span>
              <span className="inline-flex items-center gap-1">
                <PushIcon className="h-3.5 w-3.5" aria-hidden />
                {push.text}
              </span>
              {a.author && <span>Par {a.author.name}</span>}
            </div>
          </div>
        </div>
        {editable && (
          <div className="flex gap-2 sm:shrink-0">
            <Button variant="outline" size="sm" onClick={() => onEdit(a)}>
              <Pencil className="h-4 w-4 mr-1.5" aria-hidden />
              Modifier
            </Button>
            <Button variant="outline" size="sm" onClick={() => onEnd(a)}>
              <Square className="h-4 w-4 mr-1.5" aria-hidden />
              Terminer
            </Button>
          </div>
        )}
      </div>
    </article>
  )
}

export default function Announcements() {
  const { user } = useAppSelector((s) => s.auth)
  const isAdmin = user?.role === 'admin'

  const [tab, setTab] = useState<'current' | 'ended'>('current')
  const [items, setItems] = useState<Announcement[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [services, setServices] = useState<ServiceOption[]>([])
  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<Announcement | null>(null)
  const [ending, setEnding] = useState<Announcement | null>(null)
  const [endingBusy, setEndingBusy] = useState(false)

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const { data } = await api.get('/api/announcements', { params: { state: tab, per_page: 50 } })
      setItems(Array.isArray(data?.data) ? data.data : [])
    } catch (e: any) {
      setItems([])
      setError(errorMessage(e, 'Impossible de charger les annonces'))
    } finally {
      setLoading(false)
    }
  }, [tab])

  useEffect(() => {
    load()
  }, [load])

  useEffect(() => {
    api
      .get('/api/agent/services')
      .then(({ data }) => setServices(Array.isArray(data?.data) ? data.data : []))
      .catch(() => setServices([]))
  }, [])

  const confirmEnd = async () => {
    if (!ending) return
    setEndingBusy(true)
    try {
      await api.post(`/api/announcements/${ending.id}/end`)
      toast.success('Annonce terminée', { description: 'Elle n’apparaît plus dans l’application.' })
      setEnding(null)
      load()
    } catch (e: any) {
      toast.error(errorMessage(e, 'Impossible de terminer l’annonce'))
    } finally {
      setEndingBusy(false)
    }
  }

  const activeCount = useMemo(() => items.filter((a) => a.state === 'active').length, [items])

  return (
    <div className="space-y-4">
      <div className="bg-card rounded-xl shadow-sm border border-border p-5 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex items-center gap-3">
          <div className="h-10 w-10 rounded-lg bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center text-blue-600 dark:text-blue-400">
            <Megaphone className="h-5 w-5" aria-hidden />
          </div>
          <div>
            <h1 className="text-lg font-semibold text-foreground">Annonces</h1>
            <p className="text-sm text-muted-foreground">
              Prévenez vos clients dans l’application : panne, fermeture, pièce à apporter… pour leur éviter
              un déplacement inutile.
            </p>
          </div>
        </div>
        <Button
          onClick={() => {
            setEditing(null)
            setFormOpen(true)
          }}
          disabled={!isAdmin && services.length === 0}
          className="sm:shrink-0"
        >
          <Plus className="h-4 w-4 mr-1.5" aria-hidden />
          Nouvelle annonce
        </Button>
      </div>

      <div className="flex items-center justify-between gap-3">
        <div className="inline-flex rounded-lg border border-border p-1 bg-muted/40" role="tablist">
          {(
            [
              ['current', 'En cours et programmées'],
              ['ended', 'Terminées'],
            ] as const
          ).map(([value, label]) => (
            <button
              key={value}
              type="button"
              role="tab"
              aria-selected={tab === value}
              onClick={() => setTab(value)}
              className={cn(
                'px-3 py-1.5 text-sm rounded-md transition-colors',
                tab === value ? 'bg-background shadow-sm font-medium text-foreground' : 'text-muted-foreground',
              )}
            >
              {label}
            </button>
          ))}
        </div>
        {tab === 'current' && !loading && (
          <p className="text-sm text-muted-foreground">
            {activeCount} en cours
          </p>
        )}
      </div>

      {loading ? (
        <div className="flex items-center justify-center py-16 text-muted-foreground">
          <Loader2 className="h-5 w-5 animate-spin mr-2" aria-hidden />
          Chargement…
        </div>
      ) : error ? (
        <div className="rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-sm text-destructive">
          {error}
        </div>
      ) : items.length === 0 ? (
        <div className="rounded-xl border border-dashed border-border p-10 text-center">
          <Megaphone className="h-8 w-8 mx-auto text-muted-foreground" aria-hidden />
          <p className="mt-3 font-medium text-foreground">
            {tab === 'current' ? 'Aucune annonce en cours' : 'Aucune annonce terminée'}
          </p>
          {tab === 'current' && (
            <p className="text-sm text-muted-foreground mt-1">
              Une panne, une fermeture, un document à apporter ? Publiez une annonce : vos clients la verront
              avant de se déplacer.
            </p>
          )}
        </div>
      ) : (
        <div className="space-y-3">
          {items.map((a) => (
            <AnnouncementCard
              key={a.id}
              a={a}
              onEdit={(x) => {
                setEditing(x)
                setFormOpen(true)
              }}
              onEnd={setEnding}
            />
          ))}
        </div>
      )}

      <AnnouncementForm
        open={formOpen}
        onClose={() => setFormOpen(false)}
        onSaved={load}
        editing={editing}
        services={services}
        isAdmin={isAdmin}
      />

      <Dialog open={!!ending} onOpenChange={(o) => !o && setEnding(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Terminer cette annonce ?</DialogTitle>
            <DialogDescription>
              « {ending?.title} » disparaîtra de l’application tout de suite
              {ending?.blocks_tickets ? ' et les clients pourront de nouveau prendre un ticket' : ''}.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2 sm:gap-0">
            <Button variant="outline" onClick={() => setEnding(null)} disabled={endingBusy}>
              Annuler
            </Button>
            <Button onClick={confirmEnd} disabled={endingBusy}>
              {endingBusy && <Loader2 className="h-4 w-4 mr-2 animate-spin" aria-hidden />}
              Terminer l’annonce
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
