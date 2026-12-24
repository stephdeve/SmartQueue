# Variables d'environnement de l'API sur Render

Référence de chaque variable lue par l'API en production (service `smartq-api-bj-6x1k`,
`render.yaml`). Le déploiement lui-même est décrit dans
[DEPLOIEMENT-RENDER.md](DEPLOIEMENT-RENDER.md).

## Saisie dans Render

- **Valeurs fixées dans `render.yaml`** (`value:`) : non sensibles, versionnées.
  Render les applique à chaque synchronisation du Blueprint. Les modifier dans le
  fichier, pas dans le tableau de bord (la synchronisation suivante les écraserait).
- **Secrets** (`sync: false`) : jamais dans Git. Render les demande **une seule
  fois**, à la création du Blueprint. Ensuite, ou pour une variable ajoutée plus tard :
  tableau de bord → service `smartq-api-bj-6x1k` → **Environment** → **Edit** → saisir la
  valeur → **Save, rebuild, and deploy** (ou **Save and deploy**). Les valeurs sur
  plusieurs lignes (JSON du compte de service, clé `.p8`) se collent telles quelles.
- **Fournies par Render**, à ne pas définir : `PORT` (10000), `RENDER`,
  `RENDER_EXTERNAL_URL`, `RENDER_GIT_COMMIT`, etc.
- Une variable modifiée ne s'applique qu'au redémarrage du conteneur : les caches de
  configuration sont reconstruits au démarrage (`docker/start.sh`).

Colonnes : **Oblig.** = obligatoire en production · **Sensible** = secret, à ne
jamais publier ni coller dans un ticket.

## Application

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `APP_NAME` | Nom affiché (e-mails) | oui | non | `SmartQ` | `render.yaml` |
| `APP_ENV` | `production` : erreurs masquées, CORS restreint, commandes destructrices de la base refusées | oui | non | `production` | `render.yaml` |
| `APP_DEBUG` | Détail des erreurs. **Toujours `false`** en production | oui | non | `false` | `render.yaml` |
| `APP_KEY` | Clé de chiffrement de Laravel. La changer rend illisibles les données chiffrées : pour la remplacer, mettre l'ancienne dans `APP_PREVIOUS_KEYS` | oui | **oui** | En local, dans `backend/` : `php artisan key:generate --show` | secret |
| `APP_URL` | Adresse publique de l'API (liens générés) | oui | non | `https://smartq-api-bj-6x1k.onrender.com` (adresse donnée par Render) | secret (`sync: false`) |
| `FRONTEND_URL` | Site web : lien des e-mails « mot de passe oublié », origine CORS par défaut | oui | non | `https://smartq.cunafrik.com` | secret (`sync: false`) |
| `CORS_ALLOWED_ORIGINS` | Origines web autorisées, séparées par des virgules, sans `/` final. Vide : `FRONTEND_URL` seul. Jamais `*` | non | non | `https://smartq.cunafrik.com,https://smartq-xi.vercel.app` | secret (`sync: false`) |
| `APP_TIMEZONE` | Fuseau des horaires d'ouverture | oui | non | `Africa/Porto-Novo` | `render.yaml` |
| `APP_LOCALE` | Langue des messages | oui | non | `fr` | `render.yaml` |
| `LOG_CHANNEL` | Journaux sur la sortie d'erreur (onglet **Logs** de Render) | oui | non | `stderr` | `render.yaml` |
| `LOG_LEVEL` | Niveau minimal journalisé | oui | non | `info` (`debug` le temps d'un diagnostic) | `render.yaml` |

## Base de données (Supabase)

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `DB_CONNECTION` | Pilote | oui | non | `pgsql` | `render.yaml` |
| `DB_URL` | Connexion complète, mot de passe compris | oui | **oui** | Supabase → **Connect** → **Session pooler** : `postgresql://postgres.<ref>:<mot de passe>@aws-…pooler.supabase.com:5432/postgres`. Encoder les caractères spéciaux du mot de passe (`@` → `%40`, `#` → `%23`, `/` → `%2F`). Ni la connexion directe (IPv6 seulement), ni le mode transaction (port 6543) | secret |
| `DB_SSLMODE` | Chiffrement de la connexion | oui | non | `require` (chiffre sans vérifier le serveur). `verify-full` avec `DB_SSLROOTCERT` | `render.yaml` |
| `DB_SSLROOTCERT` | Certificat racine de Supabase, pour `verify-full` | non | non | Supabase → **Database Settings** → **SSL Configuration** → télécharger le certificat ; le déposer dans Render (**Environment** → **Secret Files**), puis indiquer son chemin (`/etc/secrets/<nom du fichier>`) | tableau de bord |
| `DB_ENABLE_RLS` | Après chaque migration : RLS sur toutes les tables, droits retirés aux rôles `anon` et `authenticated` (ferme l'API REST publique de Supabase) | oui | non | `true` | `render.yaml` |

## File d'attente, cache, processus

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `QUEUE_CONNECTION` | File en base (table `jobs`). Jamais `sync` : les envois se feraient pendant les requêtes et les délais ne seraient pas respectés | oui | non | `database` | `render.yaml` |
| `CACHE_STORE` | Cache en base (table `cache`), partagé entre instances : verrous du planificateur, limites de débit | oui | non | `database` | `render.yaml` |
| `SESSION_DRIVER` | L'API utilise des jetons, pas de session serveur | oui | non | `cookie` | `render.yaml` |
| `RUN_MIGRATIONS` | `migrate --force` sous verrou au démarrage | oui | non | `true` | `render.yaml` |
| `RUN_QUEUE_WORKER` | Worker de file dans le conteneur | oui | non | `true` | `render.yaml` |
| `RUN_SCHEDULER` | Planificateur dans le conteneur | oui | non | `true` | `render.yaml` |
| `RUN_REVERB` | Serveur WebSocket dans le conteneur | oui | non | `true` | `render.yaml` |
| `DB_QUEUE_RETRY_AFTER` | Délai avant qu'un job réservé soit repris (90 s par défaut). Doit rester supérieur au `--timeout` du worker (60 s) | non | non | ne pas définir | — |

Les quatre `RUN_*` n'acceptent que `true` ou `false` : toute autre valeur arrête le
conteneur au démarrage, avec un message explicite.

## Temps réel (Reverb)

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `BROADCAST_CONNECTION` | Diffusion vers Reverb | oui | non | `reverb` | `render.yaml` |
| `REVERB_APP_ID` | Identifiant de l'application Reverb | oui | non | `openssl rand -hex 8` | secret (`sync: false`) |
| `REVERB_APP_KEY` | Clé **publique** des clients : même valeur dans `VITE_REVERB_APP_KEY` (Vercel) et `EXPO_PUBLIC_REVERB_APP_KEY` (EAS) | oui | non | `openssl rand -hex 16` | secret (`sync: false`) |
| `REVERB_APP_SECRET` | Signe les autorisations des canaux privés et les appels de Laravel à Reverb | oui | **oui** | `openssl rand -hex 32` | secret |
| `REVERB_HOST` | Laravel → Reverb, dans le conteneur | oui | non | `127.0.0.1` | `render.yaml` |
| `REVERB_PORT` | Idem | oui | non | `8081` | `render.yaml` |
| `REVERB_SCHEME` | Idem (pas de TLS en local ; Render le fait devant Apache) | oui | non | `http` | `render.yaml` |
| `REVERB_SERVER_PORT` | Port d'écoute de Reverb, joint par Apache sur `/app/`. Différent de `PORT` | oui | non | `8081` | `render.yaml` |
| `REVERB_APP_MAX_CONNECTIONS` | Plafond de WebSocket simultanées. Au-delà, Reverb refuse la connexion et les clients passent au rafraîchissement périodique : les processus Apache restent disponibles pour l'API | oui | non | `40` (voir DEPLOIEMENT-RENDER.md, « Temps réel ») | `render.yaml` |

## Fichiers (Supabase Storage, API S3)

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `FILESYSTEM_DISK` | Disque par défaut | oui | non | `s3` | `render.yaml` |
| `AWS_ACCESS_KEY_ID` | Clé d'accès S3 | oui | **oui** | Supabase → **Storage** → **Settings** → **S3 Connection** → **New access key** | secret |
| `AWS_SECRET_ACCESS_KEY` | Secret de la clé S3. Accès complet à tous les buckets, RLS ignorée : serveur seulement | oui | **oui** | idem (affiché une seule fois) | secret |
| `AWS_DEFAULT_REGION` | Région de signature : celle indiquée sur la page S3 Connection | oui | non | `eu-west-1` (projet à Francfort) | `render.yaml` |
| `AWS_BUCKET` | Bucket **public** des sons d'alerte | oui | non | `smartq-public`, créé « Public » dans Supabase | `render.yaml` |
| `AWS_ENDPOINT` | Point d'accès S3 | oui | non | `https://<ref>.storage.supabase.co/storage/v1/s3` (page S3 Connection) | secret (`sync: false`) |
| `AWS_URL` | Base des URL publiques des fichiers | oui | non | `https://<ref>.supabase.co/storage/v1/object/public/smartq-public` | secret (`sync: false`) |
| `AWS_USE_PATH_STYLE_ENDPOINT` | URL en `…/s3/<bucket>/<fichier>` (requis par Supabase) | oui | non | `true` | `render.yaml` |
| `AWS_PRIVATE_BUCKET` | Disque `s3_private` (liens temporaires signés). Prêt mais **inutilisé** : aucun fichier privé n'est stocké aujourd'hui | non | non | bucket privé Supabase, s'il sert un jour | tableau de bord |
| `MEDIA_DISK` | Disque des sons envoyés. Par défaut `s3` si `FILESYSTEM_DISK=s3` | non | non | ne pas définir | — |
| `AWS_REQUEST_CHECKSUM_CALCULATION`, `AWS_RESPONSE_CHECKSUM_VALIDATION` | Sommes de contrôle du SDK AWS. Par défaut `when_required` (compatibilité Supabase) | non | non | ne pas définir | — |

## E-mails

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `MAIL_MAILER` | Transport : API HTTPS de Gmail (le SMTP est bloqué sur Render gratuit) | oui | non | `gmail` (autre choix : `brevo`) | `render.yaml` |
| `GMAIL_CLIENT_ID` | Client OAuth « Web » du projet Google Cloud d'envoi | oui (gmail) | non | Google Cloud → **API et services** → **Identifiants** (MISE-EN-PRODUCTION.md, section 4) | secret (`sync: false`) |
| `GMAIL_CLIENT_SECRET` | Secret de ce client | oui (gmail) | **oui** | idem | secret |
| `GMAIL_REFRESH_TOKEN` | Autorisation d'envoi (`gmail.send`) donnée par le compte expéditeur | oui (gmail) | **oui** | OAuth Playground, avec vos identifiants (section 4) | secret |
| `MAIL_FROM_ADDRESS` | Expéditeur : l'adresse Gmail qui a donné le jeton | oui | non (adresse personnelle : hors de Git) | votre adresse Gmail | secret (`sync: false`) |
| `MAIL_FROM_NAME` | Nom de l'expéditeur | oui | non | `SmartQ` | `render.yaml` |
| `BREVO_API_KEY` | Seulement avec `MAIL_MAILER=brevo` (domaine à soi requis) | non | **oui** | Brevo → **SMTP & API** → **API Keys** | tableau de bord |

## Connexions Google et Apple, notifications

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `FIREBASE_SERVICE_ACCOUNT_JSON` | Fichier JSON entier du compte de service : notifications push (FCM HTTP v1), vérification des jetons de connexion Google (Firebase Authentication), suppression du compte Firebase d'un usager | oui | **oui** (clé privée) | Firebase → **Paramètres du projet** → **Comptes de service** → **Générer une nouvelle clé privée** | secret |
| `FIREBASE_PROJECT_ID` | Projet dont les jetons sont acceptés, si différent de celui du JSON | non | non | ne pas définir (`smartqueue-919a1` est lu dans le JSON) | — |
| `GOOGLE_CLIENT_IDS` | Ancienne connexion Google, sans Firebase : audiences acceptées | non | non | laisser vide | secret (`sync: false`) |
| `APPLE_CLIENT_IDS` | Audience des jetons Apple : bundle iOS | oui (iOS) | non | `com.stephdeve.smartq` | secret (`sync: false`) |
| `APPLE_TEAM_ID` | Équipe Apple Developer | oui (iOS) | non | Apple Developer → **Membership** | secret (`sync: false`) |
| `APPLE_KEY_ID` | Identifiant de la clé « Sign in with Apple » | oui (iOS) | non | Apple Developer → **Keys** | secret (`sync: false`) |
| `APPLE_PRIVATE_KEY` | Contenu de la clé `.p8` (révocation de l'accès Apple à la suppression d'un compte) | oui (iOS) | **oui** | fichier `.p8`, téléchargeable une seule fois | secret |

## SMS

| Variable | Rôle | Oblig. | Sensible | Où trouver la valeur | Dans Render |
|---|---|---|---|---|---|
| `SMS_ENABLED` | SMS coupés (pas de budget Twilio) : les préférences SMS passent sur push et notification in-app | oui | non | `false` | `render.yaml` |

`TWILIO_*` ne sont pas définies : sans `SMS_ENABLED=true`, elles ne servent pas.

## À ne jamais définir sur Render

- `APP_DEBUG=true`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=log` (aucun e-mail ne partirait).
- `SUPER_ADMIN_*`, `ADMIN_*`, `USER_*` : réservées aux seeders lancés à la main
  depuis un poste (MISE-EN-PRODUCTION.md, section 3), jamais au démarrage du conteneur.
- `REDIS_*` : Redis n'est pas utilisé (DEPLOIEMENT-RENDER.md, « Redis »).
