import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { CheckCircle2, Clock, CreditCard, Loader2, Phone, XCircle } from 'lucide-react'
import { api } from '@/api/axios'
import { Button } from '@/components/ui/button'
import { SUBSCRIPTION_UPDATED_EVENT } from '@/components/layout/SubscriptionBanner'
import { formatFcfa, SUBSCRIPTION_STATUS_LABELS } from '@/lib/plans'

/**
 * Facturation : règlement de l'abonnement par FedaPay (Mobile Money, carte).
 * Le montant est calculé par le serveur ; au retour de la page de paiement
 * (?id=<transaction>&status=…), le statut est relu par le serveur auprès de FedaPay.
 */

type Cycle = 'month' | 'year'

interface BillingOption {
  plan: string
  name: string
  billing_cycle: Cycle
  months: number
  amount: number
  /** null : tickets illimités */
  tickets_per_day: number | null
}

interface PaymentRow {
  id: number
  reference: string
  plan: string
  plan_name: string
  billing_cycle: Cycle
  months: number
  amount: number
  status: 'pending' | 'approved' | 'declined' | 'canceled' | 'expired' | 'refunded' | 'failed'
  paid_at: string | null
  period_end: string | null
  created_at: string | null
}

interface SubscriptionInfo {
  plan: string
  plan_details: { name: string } | null
  status: 'trial' | 'active' | 'past_due' | 'canceled'
  billing_cycle: Cycle
  current_period_end: string | null
}

interface BillingData {
  online_payment: boolean
  sandbox: boolean
  subscription: SubscriptionInfo | null
  options: BillingOption[]
  payments: PaymentRow[]
}

const PAYMENT_LABELS: Record<PaymentRow['status'], string> = {
  pending: 'En attente',
  approved: 'Payé',
  declined: 'Refusé',
  canceled: 'Annulé',
  expired: 'Expiré',
  refunded: 'Remboursé',
  failed: 'Échec',
}

const PAYMENT_COLORS: Record<PaymentRow['status'], string> = {
  pending: 'text-amber-700 dark:text-amber-300',
  approved: 'text-green-700 dark:text-green-400',
  declined: 'text-red-700 dark:text-red-400',
  canceled: 'text-muted-foreground',
  expired: 'text-muted-foreground',
  refunded: 'text-muted-foreground',
  failed: 'text-red-700 dark:text-red-400',
}

const CONTACT_PHONE = '+2290152525160'
const CONTACT_PHONE_LABEL = '+229 01 52 52 51 60'

const formatDate = (iso: string | null) =>
  iso ? new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }) : '—'

type ReturnState =
  | { kind: 'checking' }
  | { kind: 'approved'; payment: PaymentRow }
  | { kind: 'pending' }
  | { kind: 'failed'; status: PaymentRow['status'] }
  | { kind: 'error'; message: string }

export default function Billing() {
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()
  const [data, setData] = useState<BillingData | null>(null)
  const [loadError, setLoadError] = useState(false)
  const [plan, setPlan] = useState<string>('')
  const [cycle, setCycle] = useState<Cycle>('month')
  const [redirecting, setRedirecting] = useState(false)
  const [returnState, setReturnState] = useState<ReturnState | null>(null)
  const returnHandled = useRef(false)
  const mounted = useRef(true)

  useEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])

  const load = useCallback(async () => {
    try {
      const { data } = await api.get('/api/admin/billing')
      const billing = data as BillingData
      setData(billing)
      setLoadError(false)
      setPlan((current) => {
        if (current) return current
        const own = billing.subscription?.plan
        return billing.options.some((o) => o.plan === own) ? (own as string) : billing.options[0]?.plan ?? ''
      })
      if (billing.subscription?.billing_cycle) setCycle(billing.subscription.billing_cycle)
    } catch {
      setLoadError(true)
    }
  }, [])

  useEffect(() => {
    load()
  }, [load])

  // Retour de la page FedaPay : le serveur relit le statut (quelques essais si
  // le paiement Mobile Money n'est pas encore confirmé). L'adresse est vidée
  // aussitôt : la vérification ne dépend pas de ce nouveau rendu.
  useEffect(() => {
    const transactionId = searchParams.get('id')
    if (!transactionId || returnHandled.current) return
    returnHandled.current = true
    setSearchParams({}, { replace: true })
    setReturnState({ kind: 'checking' })

    const check = async (attempt: number) => {
      try {
        const { data } = await api.post('/api/admin/billing/verify', { transaction_id: transactionId })
        if (!mounted.current) return
        const payment = data.payment as PaymentRow
        if (payment.status === 'approved') {
          setReturnState({ kind: 'approved', payment })
          load()
          window.dispatchEvent(new Event(SUBSCRIPTION_UPDATED_EVENT))
        } else if (payment.status === 'pending') {
          if (attempt < 6) {
            setReturnState({ kind: 'pending' })
            setTimeout(() => mounted.current && check(attempt + 1), 5000)
          } else {
            setReturnState({ kind: 'pending' })
            load()
          }
        } else {
          setReturnState({ kind: 'failed', status: payment.status })
          load()
        }
      } catch (e: any) {
        if (!mounted.current) return
        setReturnState({
          kind: 'error',
          message: e?.response?.data?.message || 'Impossible de vérifier le paiement pour le moment.',
        })
      }
    }
    check(0)
  }, [searchParams, setSearchParams, load])

  const plans = useMemo(() => {
    const seen = new Map<string, string>()
    data?.options.forEach((o) => seen.set(o.plan, o.name))
    return Array.from(seen, ([id, name]) => ({ id, name }))
  }, [data])

  const selected = data?.options.find((o) => o.plan === plan && o.billing_cycle === cycle) ?? null
  const monthlyOfSelected = data?.options.find((o) => o.plan === plan && o.billing_cycle === 'month') ?? null
  const yearlySaving = selected && monthlyOfSelected && cycle === 'year' ? monthlyOfSelected.amount * 12 - selected.amount : 0

  const sub = data?.subscription ?? null
  const running =
    !!sub && (sub.status === 'trial' || sub.status === 'active') && !!sub.current_period_end && new Date(sub.current_period_end) > new Date()

  const pay = async () => {
    if (!selected) return
    setRedirecting(true)
    try {
      const { data } = await api.post('/api/admin/billing/checkout', { plan: selected.plan, billing_cycle: selected.billing_cycle })
      window.location.assign(data.url as string)
    } catch (e: any) {
      setRedirecting(false)
      toast.error(e?.response?.data?.message || 'Impossible de lancer le paiement.')
    }
  }

  if (loadError) {
    return (
      <div className="container mx-auto px-4 py-8">
        <div className="bg-card rounded-xl border border-border p-6 max-w-3xl mx-auto space-y-4">
          <h1 className="text-2xl font-bold text-foreground">Facturation</h1>
          <p className="text-muted-foreground">Les informations de facturation n'ont pas pu être chargées.</p>
          <Button onClick={load}>Réessayer</Button>
        </div>
      </div>
    )
  }

  if (!data) {
    return (
      <div className="flex items-center justify-center py-24 text-muted-foreground">
        <Loader2 className="h-6 w-6 animate-spin" aria-label="Chargement" />
      </div>
    )
  }

  return (
    <div className="container mx-auto px-4 py-8">
      <div className="max-w-3xl mx-auto space-y-6">
        <h1 className="text-2xl font-bold text-foreground">Facturation</h1>

        {returnState && <ReturnBanner state={returnState} onRetry={() => setReturnState(null)} />}

        {/* Abonnement en cours */}
        <section className="bg-card rounded-xl border border-border p-6">
          <h2 className="text-lg font-semibold text-foreground mb-3">Votre abonnement</h2>
          {sub ? (
            <dl className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
              <div>
                <dt className="text-muted-foreground">Offre</dt>
                <dd className="font-medium text-foreground">{sub.plan_details?.name ?? sub.plan}</dd>
              </div>
              <div>
                <dt className="text-muted-foreground">Statut</dt>
                <dd className="font-medium text-foreground">{SUBSCRIPTION_STATUS_LABELS[sub.status] ?? sub.status}</dd>
              </div>
              <div>
                <dt className="text-muted-foreground">{sub.status === 'trial' ? "Fin de l'essai" : 'Fin de la période'}</dt>
                <dd className="font-medium text-foreground">{formatDate(sub.current_period_end)}</dd>
              </div>
            </dl>
          ) : (
            <p className="text-sm text-muted-foreground">Aucun abonnement n'est encore associé à votre établissement.</p>
          )}
        </section>

        {/* Règlement */}
        <section className="bg-card rounded-xl border border-border p-6 space-y-5">
          <div>
            <h2 className="text-lg font-semibold text-foreground">Régler mon abonnement</h2>
            <p className="text-sm text-muted-foreground mt-1">
              Paiement sécurisé par FedaPay : MTN MoMo, Moov Money, Celtiis Cash ou carte bancaire.
            </p>
          </div>

          {!data.online_payment || plans.length === 0 ? (
            <ContactBlock text="Le paiement en ligne ouvre très bientôt. En attendant, contactez l'équipe SmartQ pour régler votre abonnement : il est activé dès réception." />
          ) : (
            <>
              {data.sandbox && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100">
                  Mode test FedaPay : aucun montant n'est réellement débité.
                </p>
              )}

              <fieldset>
                <legend className="text-sm font-medium text-foreground mb-2">Offre</legend>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  {plans.map((p) => {
                    const monthly = data.options.find((o) => o.plan === p.id && o.billing_cycle === 'month')
                    const active = plan === p.id
                    return (
                      <button
                        key={p.id}
                        type="button"
                        onClick={() => setPlan(p.id)}
                        aria-pressed={active}
                        className={`rounded-lg border p-4 text-left transition-colors ${
                          active ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-border hover:border-primary/50'
                        }`}
                      >
                        <span className="block font-semibold text-foreground">{p.name}</span>
                        {monthly && <span className="block text-sm text-muted-foreground">{formatFcfa(monthly.amount)} / mois</span>}
                        {monthly && (
                          <span className="block text-sm text-muted-foreground">
                            {monthly.tickets_per_day == null
                              ? 'Tickets illimités'
                              : `${new Intl.NumberFormat('fr-FR').format(monthly.tickets_per_day)} tickets par jour`}
                          </span>
                        )}
                        {sub?.plan === p.id && <span className="mt-1 block text-xs text-primary">Votre offre actuelle</span>}
                      </button>
                    )
                  })}
                </div>
              </fieldset>

              <fieldset>
                <legend className="text-sm font-medium text-foreground mb-2">Durée</legend>
                <div className="inline-flex rounded-lg border border-border p-1">
                  {(['month', 'year'] as Cycle[]).map((c) => (
                    <button
                      key={c}
                      type="button"
                      onClick={() => setCycle(c)}
                      aria-pressed={cycle === c}
                      className={`rounded-md px-4 py-1.5 text-sm font-medium ${
                        cycle === c ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'
                      }`}
                    >
                      {c === 'month' ? '1 mois' : '1 an'}
                    </button>
                  ))}
                </div>
              </fieldset>

              {selected && (
                <div className="rounded-lg bg-muted/50 p-4 space-y-1">
                  <p className="text-2xl font-bold text-foreground">{formatFcfa(selected.amount)}</p>
                  <p className="text-sm text-muted-foreground">
                    Offre {selected.name}, {selected.months === 12 ? '1 an' : '1 mois'}
                    {yearlySaving > 0 ? ` · ${formatFcfa(yearlySaving)} d'économie sur l'année` : ''}
                  </p>
                  <p className="text-sm text-muted-foreground">
                    {running
                      ? `La période réglée commence le ${formatDate(sub?.current_period_end ?? null)}, à la fin de votre période en cours : vous ne perdez aucun jour.`
                      : "La période réglée commence aujourd'hui."}
                  </p>
                </div>
              )}

              <Button onClick={pay} disabled={!selected || redirecting} className="w-full sm:w-auto">
                {redirecting ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <CreditCard className="mr-2 h-4 w-4" />}
                {redirecting ? 'Ouverture de la page de paiement…' : `Payer ${selected ? formatFcfa(selected.amount) : ''}`}
              </Button>
              <p className="text-xs text-muted-foreground">
                Vous êtes redirigé vers la page de paiement FedaPay, puis ramené ici. Le reçu vous est envoyé par e-mail.
              </p>
            </>
          )}

          <div className="flex flex-wrap gap-3 pt-1">
            <Button variant="outline" onClick={() => navigate('/dashboard/subscription')}>
              Comparer les offres
            </Button>
          </div>
        </section>

        {/* Historique */}
        {data.payments.length > 0 && (
          <section className="bg-card rounded-xl border border-border p-6">
            <h2 className="text-lg font-semibold text-foreground mb-3">Historique des règlements</h2>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted-foreground border-b border-border">
                    <th className="py-2 pr-4 font-medium">Date</th>
                    <th className="py-2 pr-4 font-medium">Offre</th>
                    <th className="py-2 pr-4 font-medium">Montant</th>
                    <th className="py-2 pr-4 font-medium">Statut</th>
                    <th className="py-2 font-medium">Référence</th>
                  </tr>
                </thead>
                <tbody>
                  {data.payments.map((p) => (
                    <tr key={p.id} className="border-b border-border last:border-0">
                      <td className="py-2 pr-4 whitespace-nowrap">{formatDate(p.paid_at ?? p.created_at)}</td>
                      <td className="py-2 pr-4 whitespace-nowrap">
                        {p.plan_name}, {p.months === 12 ? '1 an' : '1 mois'}
                      </td>
                      <td className="py-2 pr-4 whitespace-nowrap">{formatFcfa(p.amount)}</td>
                      <td className={`py-2 pr-4 whitespace-nowrap font-medium ${PAYMENT_COLORS[p.status]}`}>{PAYMENT_LABELS[p.status]}</td>
                      <td className="py-2 font-mono text-xs text-muted-foreground">{p.reference}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>
        )}
      </div>
    </div>
  )
}

function ContactBlock({ text }: { text: string }) {
  return (
    <div className="rounded-lg border border-border p-4 space-y-3">
      <p className="text-sm text-muted-foreground">{text}</p>
      <a href={`tel:${CONTACT_PHONE}`} className="inline-flex items-center gap-2 text-sm font-semibold text-primary">
        <Phone className="h-4 w-4" aria-hidden="true" />
        {CONTACT_PHONE_LABEL}
      </a>
    </div>
  )
}

function ReturnBanner({ state, onRetry }: { state: ReturnState; onRetry: () => void }) {
  const base = 'flex items-start gap-3 rounded-xl border px-4 py-3 text-sm'
  if (state.kind === 'checking') {
    return (
      <div role="status" className={`${base} border-border bg-card text-foreground`}>
        <Loader2 className="h-5 w-5 shrink-0 animate-spin" aria-hidden="true" />
        <p>Vérification du paiement auprès de FedaPay…</p>
      </div>
    )
  }
  if (state.kind === 'approved') {
    return (
      <div role="status" className={`${base} border-green-300 bg-green-50 text-green-900 dark:border-green-900 dark:bg-green-950/40 dark:text-green-100`}>
        <CheckCircle2 className="h-5 w-5 shrink-0" aria-hidden="true" />
        <p>
          Paiement reçu : {formatFcfa(state.payment.amount)}. Votre abonnement est actif jusqu'au {formatDate(state.payment.period_end)}. Un
          e-mail de confirmation vous a été envoyé.
        </p>
      </div>
    )
  }
  if (state.kind === 'pending') {
    return (
      <div role="status" className={`${base} border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100`}>
        <Clock className="h-5 w-5 shrink-0" aria-hidden="true" />
        <p>
          Paiement en cours de confirmation. Validez-le sur votre téléphone si ce n'est pas encore fait : votre abonnement sera activé
          automatiquement dès sa confirmation, et vous recevrez un e-mail.
        </p>
      </div>
    )
  }
  const message =
    state.kind === 'error'
      ? state.message
      : `${state.status === 'expired' ? 'Le délai de paiement est dépassé.' : 'Le paiement n’a pas abouti.'} Vous pouvez relancer le paiement. Si votre compte a quand même été débité, contactez l’équipe SmartQ au ${CONTACT_PHONE_LABEL}.`
  return (
    <div role="alert" className={`${base} border-red-300 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-100`}>
      <XCircle className="h-5 w-5 shrink-0" aria-hidden="true" />
      <p className="flex-1">{message}</p>
      <button type="button" onClick={onRetry} className="font-semibold underline underline-offset-2 whitespace-nowrap">
        Fermer
      </button>
    </div>
  )
}
