/**
 * Bandeaux d'abonnement, pour l'admin d'un établissement :
 * - essai gratuit : jours restants (orange à partir de J-7) ;
 * - période payée : rappel à partir de J-7 ;
 * - « Paiement en retard » (posé par subscriptions:check) ou abonnement annulé : rouge ;
 * - plafond de tickets pris par les usagers (app et QR) dans la journée : orange
 *   à 80 %, rouge une fois atteint (plus de prise en ligne jusqu'au lendemain ;
 *   les tickets du guichet ne comptent pas).
 * Chaque bandeau mène à la page Facturation.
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

interface Usage {
  tickets_today: number
  tickets_per_day: number | null
}

type Tone = 'info' | 'warning' | 'danger'

interface Notice {
  key: string
  tone: Tone
  message: string
  link: string
}

const DAY = 86_400_000
const REFRESH_MS = 5 * 60_000
const WARNING_PERCENT = 80

export const SUBSCRIPTION_UPDATED_EVENT = 'smartq:subscription-updated'

const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()

const formatDate = (iso: string) =>
  new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' })

const formatCount = (n: number) => new Intl.NumberFormat('fr-FR').format(n)

const inDays = (days: number) => (days <= 0 ? "aujourd'hui" : days === 1 ? 'demain' : `dans ${days} jours`)

function subscriptionNotice(sub: SubscriptionInfo): Notice | null {
  const end = sub.current_period_end
  const days = end ? Math.round((startOfDay(new Date(end)) - startOfDay(new Date())) / DAY) : null
  const plan = sub.plan_details?.name ? ` ${sub.plan_details.name}` : ''

  if (sub.status === 'past_due') {
    return {
      key: 'sub',
      tone: 'danger',
      message: `Paiement en attente : votre abonnement${plan} s'est terminé${end ? ` le ${formatDate(end)}` : ''}. Réglez-le pour continuer à utiliser SmartQ.`,
      link: 'Régler maintenant',
    }
  }
  if (sub.status === 'canceled') {
    return { key: 'sub', tone: 'danger', message: "Votre abonnement est annulé. Contactez l'équipe SmartQ pour le réactiver.", link: 'Facturation' }
  }
  if (sub.status === 'trial' && end && days !== null) {
    return days <= 7
      ? {
          key: 'sub',
          tone: 'warning',
          message: `Votre essai gratuit se termine ${inDays(days)} (${formatDate(end)}). Réglez votre abonnement pour continuer.`,
          link: 'Régler maintenant',
        }
      : { key: 'sub', tone: 'info', message: `Essai gratuit${plan} : ${days} jours restants, jusqu'au ${formatDate(end)}.`, link: 'Offres et règlement' }
  }
  if (sub.status === 'active' && end && days !== null && days <= 7) {
    return {
      key: 'sub',
      tone: 'warning',
      message: `Votre abonnement${plan} arrive à échéance ${inDays(days)} (${formatDate(end)}).`,
      link: 'Renouveler',
    }
  }
  return null
}

function usageNotice(usage: Usage | null, planName: string): Notice | null {
  const limit = usage?.tickets_per_day
  if (!usage || !limit) return null
  const used = usage.tickets_today
  const offer = planName ? ` de l'offre ${planName}` : ''
  if (used >= limit) {
    return {
      key: 'usage',
      tone: 'danger',
      message: `Limite de ${formatCount(limit)} tickets par jour${offer} atteinte : vos clients ne peuvent plus prendre de ticket dans l'app ni par QR code jusqu'à demain. Vos agents peuvent toujours en créer au guichet.`,
      link: "Passer à l'offre supérieure",
    }
  }
  if (used >= Math.ceil((limit * WARNING_PERCENT) / 100)) {
    return {
      key: 'usage',
      tone: 'warning',
      message: `${formatCount(used)} tickets pris par vos clients aujourd'hui, sur ${formatCount(limit)} par jour${offer}. À la limite, ils ne pourront plus en prendre dans l'app ni par QR code jusqu'à demain.`,
      link: "Passer à l'offre supérieure",
    }
  }
  return null
}

const STYLES: Record<Tone, string> = {
  info: 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100',
  warning: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100',
  danger: 'border-red-300 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-100',
}

export default function SubscriptionBanner() {
  const { user } = useAppSelector((s) => s.auth)
  const [sub, setSub] = useState<SubscriptionInfo | null>(null)
  const [usage, setUsage] = useState<Usage | null>(null)

  useEffect(() => {
    if (user?.role !== 'admin') return
    let alive = true
    const load = () =>
      api
        .get('/api/admin/subscription')
        .then((r) => {
          if (!alive) return
          setSub((r.data?.subscription as SubscriptionInfo) ?? null)
          setUsage((r.data?.usage as Usage) ?? null)
        })
        .catch(() => {
          if (!alive) return
          setSub(null)
          setUsage(null)
        })
    load()
    // Tickets pris au fil de la journée, et règlement confirmé par la page Facturation
    const timer = window.setInterval(load, REFRESH_MS)
    window.addEventListener(SUBSCRIPTION_UPDATED_EVENT, load)
    return () => {
      alive = false
      window.clearInterval(timer)
      window.removeEventListener(SUBSCRIPTION_UPDATED_EVENT, load)
    }
  }, [user?.role])

  if (user?.role !== 'admin') return null

  const notices = [sub ? subscriptionNotice(sub) : null, usageNotice(usage, sub?.plan_details?.name ?? '')].filter(
    (n): n is Notice => n !== null
  )
  if (notices.length === 0) return null

  return (
    <div className="mb-6 space-y-3">
      {notices.map((n) => {
        const Icon = n.tone === 'danger' ? XCircle : n.tone === 'warning' ? AlertTriangle : Clock
        return (
          <div
            key={n.key}
            role={n.tone === 'info' ? 'status' : 'alert'}
            className={`flex flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm ${STYLES[n.tone]}`}
          >
            <Icon className="h-5 w-5 shrink-0" aria-hidden="true" />
            <p className="flex-1 min-w-[12rem]">{n.message}</p>
            <Link to="/dashboard/billing" className="font-semibold underline underline-offset-2 whitespace-nowrap">
              {n.link}
            </Link>
          </div>
        )
      })}
    </div>
  )
}
