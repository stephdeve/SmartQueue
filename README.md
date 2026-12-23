<div align="center">

<img src="https://img.shields.io/badge/SmartQ-Système%20de%20File%20d'Attente%20Intelligent-0D2B55?style=for-the-badge&logoColor=white" alt="SmartQ"/>

# SmartQ
### Système Intelligent de Gestion de Files d'Attente en Temps Réel

**Temps Réel · SaaS · Multi-plateforme · Multi-rôles**

[![React Native](https://img.shields.io/badge/React%20Native-0.81-61DAFB?style=flat-square&logo=react)](https://reactnative.dev)
[![Expo](https://img.shields.io/badge/Expo-54.0-000020?style=flat-square&logo=expo)](https://expo.dev)
[![React](https://img.shields.io/badge/React-18.2-61DAFB?style=flat-square&logo=react)](https://reactjs.org)
[![Laravel](https://img.shields.io/badge/Laravel-13.x-FF2D20?style=flat-square&logo=laravel)](https://laravel.com)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-Supabase-4169E1?style=flat-square&logo=postgresql)](https://supabase.com)
[![Reverb](https://img.shields.io/badge/Laravel%20Reverb-WebSocket-FF2D20?style=flat-square&logo=laravel)](https://reverb.laravel.com)
[![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?style=flat-square&logo=docker)](https://docker.com)

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=flat-square)](LICENSE)
[![Version](https://img.shields.io/badge/Version-1.0.0-blue?style=flat-square)]()
[![Status](https://img.shields.io/badge/Status-Bêta%20publique-orange?style=flat-square)]()

---

> **SmartQ** (anciennement SmartQueue / VQS) digitalise complètement l'expérience d'attente. Les usagers prennent leur ticket à distance,  
> suivent leur position en temps réel, et sont notifiés automatiquement — fini les heures perdues dans les salles d'attente.

---

</div>

## 📋 Table des matières

- [Vue d'ensemble](#-vue-densemble)
- [Architecture](#-architecture)
- [Stack technique](#-stack-technique)
- [Fonctionnalités](#-fonctionnalités-détaillées)
- [Structure du projet](#-structure-du-projet)
- [Démarrage rapide](#-démarrage-rapide)
- [Configuration](#-configuration)
- [API Reference](#-api-reference)
- [WebSocket / Temps Réel](#-websocket--temps-réel)
- [Modèle de données](#-modèle-de-données)
- [Sécurité](#-sécurité)
- [Déploiement](#-déploiement)
- [Tests](#-tests)
- [Roadmap](#-roadmap)
- [Contribution](#-contribution)
- [Licence](#-licence)

---

## 🎯 Vue d'ensemble

SmartQ est une plateforme SaaS complète de gestion de files d'attente virtuelles, conçue pour les établissements recevant du public (hôpitaux, mairies, banques, commerces, etc.).

### Trois acteurs principaux

| Rôle | Description | Interfaces |
|------|-------------|------------|
| **Usager** | Prend un ticket à distance, suit sa position, reçoit des notifications | App mobile (React Native), Web |
| **Agent** | Gère la file en temps réel, appelle les tickets, gère les absences | Dashboard Web React |
| **Administrateur** | Configure les services, consulte les statistiques, gère les agents | Dashboard Web React |
| **Super Admin** | Gère les établissements clients, abonnements, monitoring SaaS | Dashboard Web React |

---

## 🏗 Architecture

SmartQ est architecturé comme un **monorepo** moderne avec trois composantes principales :

```
┌─────────────────────────────────────────────────────────────────┐
│                          SMARTQ PLATFORM                        │
├─────────────────────────────────────────────────────────────────┤
│                                                                 │
│  ┌─────────────┐    ┌─────────────┐    ┌─────────────────────┐  │
│  │   MOBILE    │    │    WEB      │    │      API REST       │  │
│  │ React Native│    │   React 18  │◄──►│    Laravel 13       │  │
│  │   (Expo)    │    │   + Vite    │    │   + Sanctum Auth    │  │
│  │             │    │             │    │                     │  │
│  │ • Expo SDK  │    │ • Redux     │    │ • PostgreSQL        │  │
│  │ • Push Notif│    │ • Tailwind  │    │ • Redis             │  │
│  │ • QR Scanner│    │ • Recharts  │    │ • Laravel Reverb    │  │
│  │ • Maps      │    │ • shadcn/ui │    │ • Queues            │  │
│  └──────┬──────┘    └──────┬──────┘    └──────────┬──────────┘  │
│         │                  │                      │             │
│         └──────────────────┴──────────────────────┘             │
│                            │                                    │
│                    ┌───────▼─────── ─┐                          │
│                    │ WebSocket       │                          │
│                    │ Laravel Reverb  │                          │
│                    │  Port 6001      │                          │
│                    └─────────────────┘                          │
│                                                                 │
└─────────────────────────────────────────────────────────────────┘
```

### Communication temps réel (WebSocket)

Laravel Reverb fournit les canaux de diffusion temps réel :
- **Canal privé ticket.{id}** : mises à jour individuelles d'un ticket
- **Canal présence service.{id}** : état de la file pour agents et usagers

Les événements diffusés incluent : `TicketCalled`, `TicketUpdated`, `ServiceTicketEnqueued`, `ServiceStatsUpdated`, `UserEnRoute`.

---

## 🛠 Stack technique

| Couche | Technologie | Version | Rôle |
|--------|-------------|---------|------|
| **Mobile** | React Native + Expo | 0.81 / SDK 54 | Application cross-platform (iOS/Android) |
| **Web Front** | React + Vite | 18.2 / 5.x | Dashboards agent/admin/super_admin |
| **UI Library** | shadcn/ui + Radix | latest | Composants UI accessibles |
| **State** | Redux Toolkit + Zustand | 2.x / 5.x | Gestion d'état global |
| **API** | Laravel + Sanctum | 13.x (PHP ≥ 8.3) | Authentification, API REST sécurisée |
| **WebSocket** | Laravel Reverb | 1.15 | Serveur WebSocket temps réel (repli : rafraîchissement périodique) |
| **Base de données** | PostgreSQL (Supabase) | 17 | Production ; MySQL 8 dans le `docker-compose.yml` local |
| **Fichiers** | Supabase Storage (API S3) | - | Sons d'alerte, exports |
| **Cache/Queue** | Base de données (production), Redis (local) | - | Cache, files de jobs |
| **Notifications** | Firebase Cloud Messaging (HTTP v1) + expo-notifications | - | Push Android et iOS (APNs via Firebase) ; SMS désactivés (`SMS_ENABLED=false`) |
| **Connexion** | Google Sign-In, Sign in with Apple | - | ID tokens vérifiés par l'API |
| **Hébergement** | Render (API), Vercel (web), EAS Build (mobile) | - | Voir `docs/MISE-EN-PRODUCTION.md` |
| **QR Codes** | simple-qrcode | 4.2 | Génération de QR codes dynamiques |
| **PDF** | laravel-dompdf | 3.1 | Génération de rapports PDF |
| **Docker** | Docker Compose | 3.8 | Orchestration conteneurs |

---

## ✨ Fonctionnalités détaillées

### 👤 Espace Usager (Mobile + Web)

| Fonctionnalité | Description |
|----------------|-------------|
| **Prise de ticket** | Réservation depuis l'app ou scan QR code en borne |
| **Géolocalisation** | Carte des établissements proches, distance et temps estimé |
| **Suivi temps réel** | Position dans la file, nombre d'attente, temps estimé |
| **Notifications** | Push (FCM) + SMS quand le tour approche |
| **Différé de position** | Échanger sa place avec le suivant (24h de grâce) |
| **Historique** | Consultation des tickets passés |
| **Préférences alertes** | Configuration des seuils de notification |
| **Statut d'affluence** | Indicateur visuel vert/orange/rouge |
| **Recommandations** | Suggestions d'horaires moins chargés |
| **En route** | Signalement "en route" avec calcul ETA |

### 🎧 Espace Agent (Dashboard Web)

| Fonctionnalité | Description |
|----------------|-------------|
| **Appel suivant** | Bouton pour appeler le prochain ticket (priorité > ancienneté) |
| **Gestion file** | Vue complète : waiting, called, absent, deferred |
| **Marquer absent** | Défère automatiquement pendant 24h si possible |
| **Rappel ticket** | Rappeler un ticket absent ou différé |
| **Fermeture file** | Pause ou fermeture d'urgence d'un service |
| **Guichets** | Ouverture/fermeture de guichet individuel |
| **Dashboard temps réel** | Stats du jour, performance personnelle |

### 🏢 Espace Admin Établissement (Dashboard Web)

| Fonctionnalité | Description |
|----------------|-------------|
| **Gestion services** | CRUD services, capacité, horaires, durée moyenne |
| **Gestion agents** | Affectation des agents aux services |
| **Gestion guichets** | Configuration des comptoirs physiques |
| **QR Codes** | Génération, affichage, téléchargement QR par service |
| **Statistiques** | Temps moyen, taux d'absence, performance |
| **Export rapports** | CSV et PDF des activités |
| **Broadcast push** | Envoi de notifications à tous les usagers |
| **Logs notifications** | Traçabilité des notifications envoyées |

### 🌐 Espace Super Admin SaaS (Dashboard Web)

| Fonctionnalité | Description |
|----------------|-------------|
| **Établissements** | Gestion multi-établissements clients |
| **Abonnements** | Plans Basic/Pro/Enterprise, facturation |
| **Monitoring** | Vue d'ensemble santé de la plateforme |
| **Analytics globaux** | Stats agrégées cross-établissements |

---

## 📁 Structure du projet

```
SmartQueue/
│
├── backend/                          # API Laravel 13
│   ├── app/
│   │   ├── Events/                   # Événements WebSocket
│   │   ├── Http/Controllers/Api/     # Contrôleurs API
│   │   │   ├── Admin/               # Endpoints admin
│   │   │   ├── Agent/               # Endpoints agent
│   │   │   └── Saas/                # Endpoints super admin
│   │   ├── Jobs/                    # Jobs async (notifications)
│   │   ├── Models/                  # Modèles Eloquent
│   │   ├── Notifications/           # Notifications personnalisées
│   │   ├── Policies/                # Autorisations
│   │   ├── Services/                # Logique métier (TicketService)
│   │   └── OpenApi/                 # Documentation OpenAPI/Swagger
│   ├── config/
│   ├── database/
│   │   ├── migrations/               # 30+ migrations
│   │   └── seeders/                  # Seeders avec données de test
│   ├── routes/
│   │   └── api.php                   # Routes API REST complètes
│   └── Dockerfile
│
├── frontend/                         # Dashboard React 18 + Vite
│   ├── src/
│   │   ├── api/                      # Clients API
│   │   ├── components/               # Composants réutilisables
│   │   │   ├── layout/               # Layouts (AppLayout, AuthLayout)
│   │   │   └── ui/                   # Composants shadcn/ui
│   │   ├── hooks/                    # Custom hooks
│   │   ├── pages/                    # Pages par rôle
│   │   │   ├── admin/                # Agents, Services, Stats
│   │   │   ├── agent/                # AgentDashboard
│   │   │   ├── dashboard/            # Dashboards utilisateur
│   │   │   ├── saas/                 # Super admin
│   │   │   └── auth/                 # Login, Register
│   │   ├── router/                   # Configuration React Router
│   │   └── store/                    # Redux store
│   ├── package.json
│   └── Dockerfile
│
├── react-native/                     # App Mobile React Native + Expo
│   └── smartqueue/
│       ├── app/                      # Routes Expo Router
│       │   ├── (tabs)/               # Navigation principale
│       │   └── agent/                # Interface agent mobile
│       ├── src/
│       │   ├── api/                  # API client
│       │   ├── components/           # Composants RN
│       │   ├── hooks/                # Hooks personnalisés
│       │   ├── screens/              # Écrans par feature
│       │   │   ├── auth/             # Login, Register
│       │   │   ├── explore/          # Carte, établissements
│       │   │   ├── tickets/          # Gestion tickets
│       │   │   └── profile/          # Profil, préférences
│       │   ├── navigation/           # Configuration navigation
│       │   └── store/                # Zustand store
│       └── package.json
│
├── docker-compose.yml                # Backend + Reverb + MySQL + Redis
└── README.md                         # Ce fichier
```

---

## 🚀 Démarrage rapide

### Prérequis

- [Docker](https://docs.docker.com/get-docker/) ≥ 24.x
- [Docker Compose](https://docs.docker.com/compose/) ≥ 2.x
- [Git](https://git-scm.com/)
- [Node.js](https://nodejs.org/) ≥ 20.x (pour le développement frontend)
- [Expo CLI](https://docs.expo.dev/get-started/installation/) (pour le mobile)

### Installation complète

**1. Cloner le repository**

```bash
git clone https://github.com/votre-org/smartqueue.git
cd SmartQueue
```

**2. Configurer les variables d'environnement**

```bash
cp backend/.env.example backend/.env
cp frontend/.env.example frontend/.env
cp react-native/smartqueue/.env.example react-native/smartqueue/.env
```

**3. Lancer l'infrastructure (Backend + DB + Reverb)**

```bash
docker compose up --build -d
```

Services démarrés :
| Service | Port | Description |
|---------|------|-------------|
| Backend API | `8080` | API Laravel |
| Reverb WS | `6001` | Serveur WebSocket |
| MySQL | `3306` | Base de données |
| Redis | `6379` | Cache & queues |

**4. Initialiser la base de données**

```bash
docker compose exec backend php artisan migrate --seed
```

**5. Lancer le frontend (dans un nouveau terminal)**

```bash
cd frontend
npm install
npm run dev
```

→ Dashboard accessible sur http://localhost:5173

**6. Lancer l'app mobile (dans un nouveau terminal)**

```bash
cd react-native/smartqueue
npm install
eas build -p android --profile development   # une fois : client de développement (APK)
npx expo start --dev-client
```

→ L'app utilise des modules natifs (Firebase, Google Sign-In, Apple) : Expo Go ne
suffit pas, il faut le client de développement (ou `npx expo run:android`).

---
## ⚙ Configuration

### Variables d'environnement backend (`backend/.env`)

Valeurs du `docker-compose.yml` local. En production : `DB_CONNECTION=pgsql` et `DB_URL` Supabase, liste complète dans `render.yaml` et `backend/.env.example`.

| Variable | Description | Exemple |
|----------|-------------|---------|
| `APP_URL` | URL de l'application | `http://localhost:8000` |
| `DB_CONNECTION` | Driver DB | `mysql` |
| `DB_HOST` | Hôte MySQL | `db` (Docker) |
| `DB_DATABASE` | Nom de la base | `smartqueue` |
| `DB_USERNAME` | Utilisateur MySQL | `user` |
| `DB_PASSWORD` | Mot de passe MySQL | `secret` |
| `REDIS_HOST` | Hôte Redis | `redis` |
| `REVERB_APP_KEY` | Clé app Reverb | `smartqueue_key` |
| `REVERB_APP_SECRET` | Secret Reverb | `smartqueue_secret` |
| `REVERB_HOST` | Hôte Reverb | `localhost` |
| `REVERB_PORT` | Port Reverb | `6001` |
| `SUPER_ADMIN_EMAIL` | Email super admin | `superadmin@example.com` |
| `SUPER_ADMIN_PASSWORD` | Mot de passe | `password` |

### Variables frontend (`frontend/.env`)

| Variable | Description | Exemple |
|----------|-------------|---------|
| `VITE_API_BASE_URL` | URL de l'API | `http://localhost:8080` |
| `VITE_REVERB_APP_KEY` | Clé Reverb | `smartqueue_key` |
| `VITE_REVERB_HOST` | Hôte Reverb | `localhost` |
| `VITE_REVERB_PORT` | Port Reverb | `6001` |

---

## 📡 API Reference

Documentation complète OpenAPI/Swagger disponible sur `/api/documentation` une fois le backend lancé.

### 🔐 Authentification

| Méthode | Endpoint | Description | Auth |
|---------|----------|-------------|------|
| `POST` | `/api/auth/register` | Inscription usager | Non |
| `POST` | `/api/auth/login` | Connexion (Sanctum token) | Non |
| `POST` | `/api/auth/logout` | Déconnexion | Oui |
| `POST` | `/api/auth/google` | Login OAuth Google | Non |
| `POST` | `/api/auth/google/register` | Inscription OAuth Google | Non |
| `POST` | `/api/auth/apple` | Connexion / inscription Sign in with Apple | Non |
| `DELETE` | `/api/me` | Suppression du compte usager | Oui |
| `GET` | `/api/config` | Fonctions disponibles (`sms_available`) | Non |
| `POST` | `/api/auth/devices/register` | Enregistrer device FCM | Oui |

### 🏢 Établissements & Services

| Méthode | Endpoint | Description | Auth |
|---------|----------|-------------|------|
| `GET` | `/api/establishments` | Liste avec géolocalisation | Non |
| `GET` | `/api/establishments/nearby` | Établissements proches | Non |
| `GET` | `/api/establishments/search?q={query}` | Recherche | Non |
| `GET` | `/api/establishments/{id}` | Détail établissement | Non |
| `GET` | `/api/establishments/{id}/services` | Services de l'établissement | Non |
| `GET` | `/api/services/{id}` | Détail service | Non |
| `GET` | `/api/services/{id}/affluence` | Statut d'affluence | Non |
| `GET` | `/api/services/{id}/recommendations` | Suggestions horaires | Non |

### 🎫 Tickets (Usager)

| Méthode | Endpoint | Description | Auth |
|---------|----------|-------------|------|
| `POST` | `/api/tickets` | Créer un ticket | Oui |
| `GET` | `/api/tickets/me` | Mes tickets actifs | Oui |
| `GET` | `/api/tickets/active` | Tickets actifs (alias) | Oui |
| `GET` | `/api/tickets/history` | Historique | Oui |
| `GET` | `/api/tickets/{ticket}` | Détail ticket | Oui |
| `PATCH` | `/api/tickets/{ticket}` | Annuler ticket | Oui |

### 🎧 Agent - Gestion des files

| Méthode | Endpoint | Description | Rôle |
|---------|----------|-------------|------|
| `POST` | `/api/services/{service}/call-next` | Appeler prochain ticket | agent, admin |
| `POST` | `/api/services/{service}/open` | Ouvrir service | agent, admin |
| `POST` | `/api/services/{service}/close` | Fermer service | agent, admin |
| `GET` | `/api/services/{service}/queue` | Vue complète file | agent, admin |
| `POST` | `/api/tickets/{ticket}/mark-absent` | Marquer absent | agent, admin |
| `POST` | `/api/tickets/{ticket}/recall` | Rappeler ticket | agent, admin |
| `POST` | `/api/tickets/{ticket}/close` | Clôturer ticket | agent, admin |
| `POST` | `/api/tickets/{ticket}/cancel` | Annuler (agent) | agent, admin |
| `POST` | `/api/tickets/{ticket}/priority` | Changer priorité | agent, admin |
| `POST` | `/api/tickets/{ticket}/defer` | Défer ticket | agent, admin |
| `POST` | `/api/counters/{counter}/open` | Ouvrir guichet | agent, admin |
| `POST` | `/api/counters/{counter}/close` | Fermer guichet | agent, admin |

### 🏢 Admin - Gestion établissement

| Méthode | Endpoint | Description |
|---------|----------|-------------|
| `GET/POST` | `/api/admin/establishments` | CRUD établissements |
| `GET/POST` | `/api/admin/services` | CRUD services |
| `GET/POST` | `/api/admin/agents` | Gestion agents |
| `GET/POST` | `/api/admin/counters` | Gestion guichets |
| `GET` | `/api/admin/stats/overview` | Vue d'ensemble stats |
| `GET` | `/api/admin/stats/services/{id}` | Stats par service |
| `GET` | `/api/admin/tickets` | Liste tickets |
| `GET` | `/api/admin/tickets/stats` | Stats tickets |
| `POST` | `/api/admin/services/{id}/qr-code` | Générer QR code |
| `GET` | `/api/admin/services/{id}/qr-code/download` | Télécharger QR |
| `POST` | `/api/admin/push/broadcast` | Broadcast notification |
| `GET` | `/api/admin/notification-logs` | Logs notifications |

### 🌐 Super Admin SaaS

| Méthode | Endpoint | Description |
|---------|----------|-------------|
| `GET/POST` | `/api/saas/establishments` | Gestion multi-établissements |
| `GET` | `/api/saas/subscriptions` | Liste abonnements |
| `PUT` | `/api/saas/establishments/{id}/subscription` | Modifier abonnement |
| `GET` | `/api/saas/monitoring/overview` | Monitoring plateforme |

### 🔔 Notifications & Préférences

| Méthode | Endpoint | Description |
|---------|----------|-------------|
| `GET` | `/api/notifications` | Mes notifications |
| `GET` | `/api/notifications/unread-count` | Compteur non lues |
| `POST` | `/api/notifications/mark-all-read` | Tout marquer lu |
| `POST` | `/api/notifications/{id}/read` | Marquer lu |
| `GET/PUT` | `/api/notification-preferences` | Préférences notifs |
| `GET/PUT` | `/api/user/alert-preferences` | Préférences alertes |

---

## 🔌 WebSocket / Temps Réel

### Configuration Laravel Echo (Frontend)

```typescript
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

const echo = new Echo({
  broadcaster: 'reverb',
  key: import.meta.env.VITE_REVERB_APP_KEY,
  wsHost: import.meta.env.VITE_REVERB_HOST,
  wsPort: import.meta.env.VITE_REVERB_PORT,
  wssPort: import.meta.env.VITE_REVERB_PORT,
  forceTLS: false,
  enabledTransports: ['ws', 'wss'],
  authEndpoint: `${import.meta.env.VITE_API_BASE_URL}/api/broadcasting/auth`,
  auth: {
    headers: {
      Authorization: `Bearer ${token}`,
    },
  },
});
```

### Canaux et Événements

| Canal | Type | Événements | Description |
|-------|------|------------|-------------|
| `ticket.{id}` | Privé | `TicketCalled`, `TicketUpdated` | Mise à jour individuelle ticket |
| `service.{id}` | Présence | `ServiceTicketCalled`, `ServiceTicketEnqueued`, `ServiceTicketAbsent`, `ServiceStatsUpdated` | État global de la file |

### Exemple d'abonnement

```typescript
// Abonnement aux updates d'un ticket
const channel = echo.private(`ticket.${ticketId}`);
channel.listen('TicketCalled', (e) => {
  console.log('Ticket appelé:', e.ticket);
});

// Abonnement au canal de service (agents)
const presenceChannel = echo.join(`service.${serviceId}`);
presenceChannel.listen('ServiceStatsUpdated', (e) => {
  console.log('Stats mises à jour:', e);
});
```

---

## ⏱️ Algorithme de Calcul ETA (Estimated Time of Arrival)

SmartQueue utilise un algorithme sophistiqué pour estimer le temps d'attente des usagers dans la file. Cette estimation est cruciale pour les notifications intelligentes et l'optimisation de l'expérience utilisateur.

### 🧮 Logique de Calcul de l'ETA

L'algorithme utilise deux stratégies combinées pour fournir une estimation précise et adaptable :

#### Stratégie A : Temps Moyen de Service Configuré (Static)

Chaque service possède un `avg_service_time_minutes` configuré par l'administrateur. C'est la valeur par défaut utilisée lorsqu'il n'y a pas assez d'historique.

```php
// backend/app/Services/TicketService.php
public function estimateWaitTime(Service $service, Ticket $ticket): int
{
    // Position - 1 = nombre de personnes devant
    $waitingAhead = max(0, ($ticket->position ?? 1) - 1);
    
    // Temps moyen configuré (fallback à 5 minutes)
    $avgTime = $service->avg_service_time_minutes ?? 5;
    
    return (int) ($waitingAhead * $avgTime);
}
```

**Formule :**
```
ETA = (position - 1) × avg_service_time_minutes
```

**Exemple :**
- Position : 5
- Temps moyen : 10 minutes
- ETA = (5 - 1) × 10 = **40 minutes**

#### Stratégie B : Moyenne Dynamique basée sur l'Historique (Dynamic)

Pour une estimation plus précise, le système calcule la moyenne réelle des temps de service sur les dernières 24 heures.

```php
// backend/app/Console/Commands/TicketsNotifyApproaching.php
private function estimateAvgServiceTimeMinutes(int $serviceId, int $fallback): int
{
    // Récupère les tickets servis dans les dernières 24h
    $rows = DB::table('tickets')
        ->where('service_id', $serviceId)
        ->whereNotNull('closed_at')
        ->whereNotNull('called_at')
        ->where('closed_at', '>=', now()->subDay())
        ->select(['called_at', 'closed_at'])
        ->limit(300)
        ->get();

    $sum = 0;
    $n = 0;
    foreach ($rows as $r) {
        $called = Carbon::parse($r->called_at);
        $closed = Carbon::parse($r->closed_at);
        if ($closed->greaterThan($called)) {
            $sum += $closed->diffInMinutes($called);
            $n++;
        }
    }

    // Utilise la moyenne dynamique si au moins 10 échantillons
    if ($n >= 10) {
        return (int) max(1, (int) round($sum / $n));
    }

    // Sinon, utilise la valeur configurée
    return (int) max(1, $fallback);
}
```

**Formule :**
```
service_time_avg = Σ(closed_at - called_at) / n
ETA = (position - 1) × service_time_avg
```

**Exemple concret :**
| Ticket | Called At | Closed At | Durée |
|--------|-----------|-----------|-------|
| #001 | 09:00 | 09:08 | 8 min |
| #002 | 09:10 | 09:19 | 9 min |
| #003 | 09:20 | 09:28 | 8 min |
| #004 | 09:30 | 09:41 | 11 min |

Moyenne = (8 + 9 + 8 + 11) / 4 = **9 minutes**

Si vous êtes à la position 5 :
ETA = (5 - 1) × 9 = **36 minutes**

### 📊 Composantes du Calcul

#### 1. Position dans la File

La position est recalculée dynamiquement à chaque appel de ticket :

```php
// Recalcul des positions après appel d'un ticket
public function recomputePositions(Service $service): void
{
    $waiting = Ticket::query()
        ->where('service_id', $service->id)
        ->where('status', 'waiting')
        ->orderBy('created_at')
        ->get();

    $pos = 1;
    foreach ($waiting as $t) {
        if ((int) $t->position !== $pos) {
            Ticket::query()->where('id', $t->id)->update(['position' => $pos]);
            
            // Diffusion temps réel de la nouvelle position
            $this->broadcastSafely(fn() => event(new TicketUpdated($t->id, [
                'position' => $pos,
                'eta_minutes' => $this->estimateWaitTime($service, $t)
            ])));
        }
        $pos++;
    }
}
```

#### 2. Gestion des Priorités

Les tickets VIP et haute priorité affectent le calcul de l'ETA pour les tickets normaux :

```php
// Ordre de priorité : VIP > High > Normal
$ticket = Ticket::query()
    ->where('service_id', $service->id)
    ->where('status', 'waiting')
    ->orderByRaw("CASE priority WHEN 'vip' THEN 3 WHEN 'high' THEN 2 ELSE 1 END DESC")
    ->orderBy('created_at')
    ->first();
```

**Impact sur l'ETA :**
- Un ticket VIP peut "passer devant" et augmenter l'ETA des tickets normaux
- Le système recalcule l'ETA de tous les tickets après chaque insertion prioritaire

### 🔄 Mise à Jour Temps Réel

#### Flux WebSocket pour les Mises à Jour d'ETA

```typescript
// react-native/smartqueue/src/hooks/useTicketSocket.ts
.listen('.ticket.position_updated', (data: PositionUpdateEvent) => {
  console.log('Position update received:', data);
  if (data.ticket_id === Number(ticketId)) {
    updatePosition(data.position, data.eta_min);
    setLastUpdate(new Date());
  }
})
```

**Événement diffusé :**
```json
{
  "ticket_id": 123,
  "position": 3,
  "eta_min": 25,
  "queue_length": 8
}
```

### 🔔 Système d'Alertes Intelligent basé sur l'ETA

#### Logique de Déclenchement

Le système compare l'ETA d'attente avec le temps de trajet de l'usager + marge de sécurité :

```php
// backend/app/Services/AlertService.php
public function shouldTriggerAlert(Ticket $ticket, float $userLat, float $userLng): bool
{
    // Récupère les préférences utilisateur
    $prefs = UserAlertPreference::getForUser($ticket->user->id);
    
    // Temps d'attente estimé
    $waitTimeMinutes = $ticket->eta_minutes ?? 0;
    
    // Temps de trajet basé sur le mode de transport préféré
    $travelTimeMinutes = $this->calculateTravelTime(
        $userLat,
        $userLng,
        $ticket->service->establishment->lat,
        $ticket->service->establishment->lng,
        $prefs->preferred_transport_mode // 'walking', 'driving', 'transit'
    );
    
    // Marge configurée par l'utilisateur (ex: 5 minutes)
    $marginMinutes = $prefs->margin_minutes;
    
    // Condition d'alerte : temps d'attente <= temps de trajet + marge
    $shouldAlert = $waitTimeMinutes <= ($travelTimeMinutes + $marginMinutes);
    
    Log::info('Alert check', [
        'ticket_id' => $ticket->id,
        'wait_time' => $waitTimeMinutes,
        'travel_time' => $travelTimeMinutes,
        'margin' => $marginMinutes,
        'should_alert' => $shouldAlert,
    ]);
    
    return $shouldAlert;
}
```

#### Exemple de Scénario

**Situation :**
- Position dans la file : 3
- ETA : 20 minutes
- Distance : 2 km
- Mode de transport : Marche (10 min/km)
- Marge configurée : 5 minutes

**Calcul :**
```
temps_trajet = 2 km × 10 min/km = 20 minutes
total_nécessaire = 20 + 5 = 25 minutes
ETA (20 min) <= 25 minutes ? OUI → Déclencher l'alerte
```

### 📱 Notification Approche par ETA

La commande console `tickets:notify-approaching` vérifie régulièrement les tickets et envoie des notifications :

```php
// backend/app/Console/Commands/TicketsNotifyApproaching.php
public function handle(): int
{
    $tickets = Ticket::query()
        ->where('status', 'waiting')
        ->where('created_at', '>=', now()->subHours(24))
        ->get();

    foreach ($tickets as $ticket) {
        $prefs = NotificationPreference::getForUser($ticket->user->id);
        
        $etaMinutes = $this->estimateEtaMinutesForTicket($ticket);
        
        // Vérifie si l'ETA est sous le seuil configuré
        $shouldByEta = $etaMinutes !== null && 
                       $etaMinutes <= (int) $prefs->notify_before_minutes;
        
        if ($shouldByEta) {
            dispatch(new SendPushNotification(
                $ticket->user->id,
                'Bientôt votre tour',
                "Votre tour approche (≈ {$etaMinutes} min). Préparez-vous !"
            ));
        }
    }
}
```

### 🎯 Optimisations et Cas Particuliers

#### 1. Cache des Calculs

Pour éviter les calculs répétés, l'ETA est stockée dans le modèle Ticket :

```php
// Migration
Schema::table('tickets', function (Blueprint $table) {
    $table->integer('eta_minutes')->nullable()->after('position');
});
```

#### 2. Récupération d'Absence (Defer)

Quand un ticket est marqué absent puis rappelé, son ETA est priorisé :

```php
// Priorité aux tickets "déferred" lors du rappel
$ticket = Ticket::query()
    ->where('status', 'absent')
    ->where('deferred_at', '>=', now()->subDay())
    ->orderBy('deferred_at') // Premier arrivé, premier servi
    ->first();
```

#### 3. Fermeture de Service

Si un service ferme bientôt, l'algorithme ajuste les notifications :

```php
if ($service->closing_time && now()->diffInMinutes($service->closing_time) < $etaMinutes) {
    // Avertir que le service va fermer avant le tour
    $notificationBody = "Attention : le service ferme bientôt. Votre tour pourrait être reporté.";
}
```

### 📈 Modèle de Prédiction (Roadmap v2.0)

Pour la version 2.0, l'algorithme intégrera le Machine Learning :

```python
# Concept de modèle ML pour prédiction ETA
import pandas as pd
from sklearn.ensemble import RandomForestRegressor

# Features
features = [
    'hour_of_day',           # Heure (pic vs creux)
    'day_of_week',           # Jour de la semaine
    'current_queue_length',  # Longueur actuelle
    'avg_service_time_24h',  # Moyenne dernières 24h
    'avg_service_time_7d',   # Moyenne 7 derniers jours
    'agent_count',           # Nombre d'agents actifs
    'service_type',          # Type de service
    'priority_ratio'         # Ratio VIP/Normal
]

# Prédiction
model = RandomForestRegressor()
eta_predicted = model.predict([features])
```

### 📊 Tableau Récapitulatif

| Stratégie | Précision | Utilisation | Avantage |
|-----------|-----------|-------------|----------|
| **Statique** (configurée) | Basse | Service nouveau | Immédiate, pas besoin d'historique |
| **Dynamique** (historique) | Haute | Service actif | S'adapte aux variations réelles |
| **ML** (prédiction) | Très haute | Roadmap v2.0 | Anticipe les pics d'affluence |

---

## 🗄 Modèle de données

### Schéma relationnel

```sql
-- Utilisateurs (usagers, agents, admins, super_admin)
users (
  id BIGINT PK AUTO_INCREMENT,
  name VARCHAR(255),
  email VARCHAR(255) UNIQUE,
  phone VARCHAR(20),
  password VARCHAR(255),
  role ENUM('user','agent','admin','super_admin') DEFAULT 'user',
  establishment_id BIGINT NULL FK,
  google_id VARCHAR(255) NULL,
  avatar VARCHAR(255) NULL,
  status ENUM('active','inactive') DEFAULT 'active',
  pending_subscription JSON NULL,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Établissements clients
establishments (
  id BIGINT PK AUTO_INCREMENT,
  name VARCHAR(255),
  address TEXT,
  category VARCHAR(50) NULL,
  lat DECIMAL(10,8) NULL,
  lng DECIMAL(11,8) NULL,
  open_at TIME NULL,
  close_at TIME NULL,
  is_active BOOLEAN DEFAULT TRUE,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Services (files d'attente)
services (
  id BIGINT PK AUTO_INCREMENT,
  establishment_id BIGINT FK,
  name VARCHAR(255),
  avg_service_time_minutes INT DEFAULT 5,
  capacity INT NULL,
  status ENUM('open','closed','paused') DEFAULT 'closed',
  priority_support BOOLEAN DEFAULT FALSE,
  qr_code_token VARCHAR(255) NULL,
  qr_code_url TEXT NULL,
  qr_generated_at TIMESTAMP NULL,
  opening_time TIME NULL,
  closing_time TIME NULL,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Guichets physiques
counters (
  id BIGINT PK AUTO_INCREMENT,
  establishment_id BIGINT FK,
  name VARCHAR(255),
  status ENUM('open','closed') DEFAULT 'closed',
  agent_id BIGINT NULL FK,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Tickets
tickets (
  id BIGINT PK AUTO_INCREMENT,
  user_id BIGINT FK,
  service_id BIGINT FK,
  counter_id BIGINT NULL FK,
  number VARCHAR(50),
  status ENUM('waiting','called','absent','closed','canceled','expired') DEFAULT 'waiting',
  priority ENUM('normal','high','vip') DEFAULT 'normal',
  position INT,
  source ENUM('app','qr_scan') DEFAULT 'app',
  valid_date DATE,
  called_at TIMESTAMP NULL,
  closed_at TIMESTAMP NULL,
  absent_at TIMESTAMP NULL,
  deferred_at TIMESTAMP NULL,
  deferral_count INT DEFAULT 0,
  is_swapped BOOLEAN DEFAULT FALSE,
  swapped_with_ticket_id BIGINT NULL,
  original_called_at TIMESTAMP NULL,
  grace_period_expires_at TIMESTAMP NULL,
  has_recalled BOOLEAN DEFAULT FALSE,
  en_route_at TIMESTAMP NULL,
  estimated_travel_minutes INT NULL,
  last_distance_m INT NULL,
  last_seen_at TIMESTAMP NULL,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Abonnements SaaS
subscriptions (
  id BIGINT PK AUTO_INCREMENT,
  establishment_id BIGINT FK,
  plan ENUM('basic','pro','enterprise') DEFAULT 'basic',
  starts_at TIMESTAMP,
  ends_at TIMESTAMP,
  is_active BOOLEAN DEFAULT TRUE,
  payment_method VARCHAR(50) NULL,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Logs notifications envoyées
notification_logs (
  id BIGINT PK AUTO_INCREMENT,
  user_id BIGINT FK,
  ticket_id BIGINT NULL FK,
  channel ENUM('push','sms','email'),
  status ENUM('pending','sent','failed'),
  content TEXT,
  sent_at TIMESTAMP NULL,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Préférences notifications
notification_preferences (
  id BIGINT PK AUTO_INCREMENT,
  user_id BIGINT FK,
  push_enabled BOOLEAN DEFAULT TRUE,
  sms_enabled BOOLEAN DEFAULT FALSE,
  email_enabled BOOLEAN DEFAULT TRUE,
  notify_when_called BOOLEAN DEFAULT TRUE,
  notify_when_absent BOOLEAN DEFAULT TRUE,
  created_at TIMESTAMP,
  updated_at TIMESTAMP
);

-- Analytics events
analytics_events (
  id BIGINT PK AUTO_INCREMENT,
  type VARCHAR(50),
  service_id BIGINT FK,
  ticket_id BIGINT NULL FK,
  user_id BIGINT NULL FK,
  metadata JSON NULL,
  created_at TIMESTAMP
);
```

### Cycle de vie d'un ticket

```
┌─────────┐    ┌─────────┐    ┌─────────┐    ┌─────────┐
│ WAITING │───►│ CALLED  │───►│ ABSENT  │───►│ CLOSED  │
│ (file)  │    │(appelé) │    │(absent) │    │(terminé)│
└────┬────┘    └────┬────┘    └────┬────┘    └─────────┘
     │              │              │
     │ cancel       │ defer        │ recall
     ▼              │ (24h)        │
┌─────────┐         │              ▼
│ CANCELED│         │         ┌─────────┐
│(annulé) │◄────────┴─────────│ CALLED  │
└─────────┘                   │(rappelé)│
                              └─────────┘
```

---

## 🔒 Sécurité

### Authentification

- **Laravel Sanctum** : Tokens API stateless
- **Google et Apple** : ID tokens vérifiés côté serveur (signature, expiration, audience)
- **Limites de débit** : connexion, prise de ticket, envois de fichiers, et limite générale de l'API
- **Middleware rôles** : `role:agent,admin`, `role:super_admin`
- **Policies** : Vérification des permissions par ressource

### Autorisation

| Rôle | Permissions |
|------|-------------|
| `user` | CRUD ses propres tickets, notifications |
| `agent` | Gérer les files assignées, appeler tickets |
| `admin` | CRUD établissement, services, agents, stats |
| `super_admin` | Gestion SaaS, tous les établissements |

### Broadcast sécurisé

- Canal `ticket.{id}` : vérification propriétaire du ticket
- Canal `service.{id}` : agents/admins ou usagers avec ticket actif

---

## 🚢 Déploiement

Production (bêta publique) : API sur **Render** (un service Docker gratuit à
Francfort, qui fait aussi tourner le worker, le planificateur et Reverb), base
**PostgreSQL Supabase**, fichiers sur **Supabase Storage**, web sur **Vercel**,
application construite avec **EAS Build** (APK, AAB, iOS).

- Configuration du service : `render.yaml`, `backend/Dockerfile`, `backend/docker/start.sh`
  (migrations au démarrage, jamais de `migrate:fresh`, `db:wipe` ou de seeders de démonstration).
- Toutes les étapes manuelles (Supabase, Render, Gmail, Firebase, Google Cloud, Apple,
  Vercel, EAS, Play Console, App Store Connect, UptimeRobot, sauvegardes) :
  **[docs/MISE-EN-PRODUCTION.md](docs/MISE-EN-PRODUCTION.md)**.
- Sauvegardes chiffrées chaque nuit (GitHub Actions, conservées 30 jours) :
  `scripts/db-backup.sh`, `scripts/db-restore.sh`.

---

## 🧪 Tests

### Backend (Laravel)

```bash
# Lancer tous les tests
docker compose exec backend php artisan test

# Avec couverture
docker compose exec backend php artisan test --coverage

# Tests spécifiques
docker compose exec backend php artisan test --filter=TicketTest
```

### Frontend (React)

```bash
cd frontend
npm run build        # Vérifier le build
npm run lint         # ESLint
```

### Mobile (React Native)

```bash
cd react-native/smartqueue
npm run lint         # ESLint
npx tsc --noEmit     # Type checking
```

---

## 📈 Roadmap

| Statut | Fonctionnalité | Version |
|--------|----------------|---------|
| ✅ | Authentification complète (Sanctum, OAuth) | v1.0 |
| ✅ | Gestion des tickets temps réel | v1.0 |
| ✅ | Dashboard Agent & Admin | v1.0 |
| ✅ | Notifications Push & SMS | v1.0 |
| ✅ | QR Code scanning | v1.0 |
| ✅ | Déféré de position | v1.0 |
| ✅ | Analytics & exports | v1.0 |
| 🔄 | Borne physique (kiosk mode) | v1.1 |
| 📋 | ML prédiction d'affluence | v2.0 |
| 📋 | Intégrations calendriers | v2.0 |
| 📋 | App iOS/Android native build | v2.0 |

---

## 🤝 Contribution

Les contributions sont les bienvenues !

```bash
# 1. Fork et clone
git clone https://github.com/votre-username/smartqueue.git

# 2. Branche feature
git checkout -b feature/nouvelle-fonctionnalite

# 3. Commits conventionnels
git commit -m "feat(tickets): ajout du système de priorité dynamique"
git commit -m "fix(ws): correction reconnexion WebSocket"
git commit -m "docs(api): mise à jour endpoints notifications"

# 4. Push et PR
git push origin feature/nouvelle-fonctionnalite
```

Conventions : [Conventional Commits](https://www.conventionalcommits.org/)
- `feat:` nouvelle fonctionnalité
- `fix:` correction bug
- `docs:` documentation
- `refactor:` refactoring
- `test:` tests

---

## 📄 Licence

Distribué sous licence **MIT**. Voir [LICENSE](LICENSE).

**Modèle Open-Core** : Le noyau (gestion de file, tickets, interface usager) reste open source. Les modules avancés (analytics ML, intégrations tierces) peuvent faire l'objet d'une offre commerciale.

---

<div align="center">

**SmartQueue — Parce que le temps de chacun a de la valeur.**

Built with ❤️ using Laravel, React, and React Native
Authors : [Stephane TOSSOUGBE - Stephdeve](https://github.com/stephdeve/) &  [Josue AOGA - Bestbeedev](https://github.com/Bestbeedev/)

</div>
