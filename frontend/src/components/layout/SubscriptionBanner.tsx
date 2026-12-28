/**
 * Bandeau d'échéance de l'abonnement, pour l'admin d'un établissement :
 * - essai gratuit : jours restants (orange à partir de J-7) ;
 * - période payée : rappel à partir de J-7 ;
 * - « Paiement en retard » (posé par subscriptions:check) ou abonnement annulé : rouge.
 * Rien n'est bloqué ; le bandeau mène à la page Facturation.
 */
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, Clock, XCircle } from 'lucide-react'
import { api } from '@/api/axios'
import { useAppSelector } from '@/store'

interface SubscriptionInfo {
  status: 'trial' | 'active' | 'past_due' | 'canceled'
  current_period_end: string | null
  plan_details: { name: string } | null
}

const DAY = 86_400_000

export const SUBSCRIPTION_UPDATED_EVENT = 'smartq:subscription-updated'

const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()

const formatDate = (iso: string) =>
  new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' })

const inDays = (days: number) => (days <= 0 ? "aujourd'hui" : days === 1 ? 'demain' : `dans ${days} jours`)

export default function SubscriptionBanner() {
  const { user } = useAppSelector((s) => s.auth)
  const [sub, setSub] = useState<SubscriptionInfo | null>(null)

  useEffect(() => {
    if (user?.role !== 'admin') return
    let alive = true
    const load = () =>
      api
        .get('/api/admin/subscription')
        .then((r) => alive && setSub((r.data?.subscription as SubscriptionInfo) ?? null))
        .catch(() => alive && setSub(null))
    load()
    // Émis par la page Facturation quand un règlement vient d'être confirmé
    window.addEventListener(SUBSCRIPTION_UPDATED_EVENT, load)
    return () => {
      alive = false
      window.removeEventListener(SUBSCRIPTION_UPDATED_EVENT, load)
    }
  }, [user?.role])

  if (user?.role !== 'admin' || !sub) return null

  const end = sub.current_period_end
  const days = end ? Math.round((startOfDay(new Date(end)) - startOfDay(new Date())) / DAY) : null
  const plan = sub.plan_details?.name ? ` ${sub.plan_details.name}` : ''

  let tone: 'info' | 'warning' | 'danger'
  let message: string
  if (sub.status === 'past_due') {
    tone = 'danger'
    message = `Paiement en attente : votre abonnement${plan} s'est terminé${end ? ` le ${formatDate(end)}` : ''}. Réglez-le pour continuer à utiliser SmartQ.`
  } else if (sub.status === 'canceled') {
    tone = 'danger'
    message = "Votre abonnement est annulé. Contactez l'équipe SmartQ pour le réactiver."
  } else if (sub.status === 'trial' && end && days !== null) {
    tone = days <= 7 ? 'warning' : 'info'
    message =
      days <= 7
        ? `Votre essai gratuit se termine ${inDays(days)} (${formatDate(end)}). Réglez votre abonnement pour continuer.`
        : `Essai gratuit${plan} : ${days} jours restants, jusqu'au ${formatDate(end)}.`
  } else if (sub.status === 'active' && end && days !== null && days <= 7) {
    tone = 'warning'
    message = `Votre abonnement${plan} arrive à échéance ${inDays(days)} (${formatDate(end)}).`
  } else {
    return null
  }

  const styles = {
    info: 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100',
    warning: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100',
    danger: 'border-red-300 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-100',
  }[tone]
  const Icon = tone === 'danger' ? XCircle : tone === 'warning' ? AlertTriangle : Clock

  return (
    <div role={tone === 'info' ? 'status' : 'alert'} className={`mb-6 flex flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm ${styles}`}>
      <Icon className="h-5 w-5 shrink-0" aria-hidden="true" />
      <p className="flex-1 min-w-[12rem]">{message}</p>
      <Link to="/dashboard/billing" className="font-semibold underline underline-offset-2 whitespace-nowrap">
        {tone === 'info' ? 'Offres et règlement' : 'Comment régler'}
      </Link>
    </div>
  )
}
