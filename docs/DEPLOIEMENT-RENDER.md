# Déploiement de l'API SmartQ sur Render

Fonctionnement du déploiement, mise en route et exploitation de l'API Laravel sur
Render. Les variables sont détaillées dans
[VARIABLES-ENVIRONNEMENT-RENDER.md](VARIABLES-ENVIRONNEMENT-RENDER.md) ; les autres
consoles (Supabase, Firebase, Apple, stores) dans
[MISE-EN-PRODUCTION.md](MISE-EN-PRODUCTION.md). Le rapport d'audit est dans
[AUDIT-RENDER.md](AUDIT-RENDER.md).

## 1. Architecture

Un seul service web gratuit (`smartq-api-bj-6x1k`, Docker, Francfort) :

```
Clients (web, app)
   │  HTTPS / WSS (TLS assuré par Render)
   ▼
Render ──► conteneur, port $PORT (10000)
            │
            ├─ Apache (mod_php) ── Laravel : /api/…, /up
            │     └─ /app/… ──► Reverb, 127.0.0.1:8081 (WebSocket, non exposé)
            ├─ queue:work      (file en base : push, e-mails, jobs de la file)
            ├─ schedule:work   (tâches planifiées, chaque minute)
            └─ supervisord     (lance, surveille et arrête les quatre)

Services externes : Supabase PostgreSQL (pooler en mode session) · Supabase
Storage (API S3) · API Gmail · Firebase (FCM, Authentication) · Apple
```

Rien n'est gardé sur le disque du conteneur : il est effacé à chaque redémarrage,
redéploiement ou mise en veille. Base, file d'attente, cache et fichiers sont chez
Supabase.

Fichiers :

| Fichier | Rôle |
|---|---|
| `render.yaml` | Blueprint : service, région, plan, contrôle de santé, variables |
| `backend/Dockerfile` | Image : PHP 8.4, extensions, Apache, supervisord ; exécution sous `www-data` |
| `backend/docker/start.sh` | Démarrage : caches, migrations, puis supervisord |
| `backend/docker/supervisord.conf` | Les quatre programmes, leurs relances et leur arrêt |
| `backend/docker/with-prefix` | Préfixe des journaux (`[web]`, `[queue]`, `[scheduler]`, `[reverb]`) |
| `backend/docker/supervisor-fatal` | Arrête le conteneur si un programme ne peut plus démarrer |
| `backend/docker/apache/smartq.conf` | Hôte virtuel, relais WebSocket `/app/` |
| `backend/docker/apache/mpm.conf` | Nombre de processus Apache (mémoire de 512 Mo) |
| `backend/docker/php/smartq.ini` | Réglages PHP de production, OPcache |

## 2. Cycle de vie du conteneur

**Démarrage** (`start.sh`, sous `www-data`) :

1. Vérification des variables `RUN_*` (`true` ou `false`) et de `REVERB_SERVER_PORT`
   (différent de `PORT`). Une valeur invalide arrête le conteneur avec un message.
2. `php artisan optimize` : caches de configuration, routes, vues et événements,
   construits avec les vraies variables.
3. `php artisan smartq:migrate` : `migrate --force` sous verrou PostgreSQL. Une
   seule instance migre à la fois ; les autres attendent (5 min au plus).
4. supervisord lance Apache, le worker, le planificateur et Reverb.

Si une étape 1 à 3 échoue, le conteneur s'arrête **avant d'ouvrir le port** : le
contrôle de santé (`/up`) ne répond jamais, Render annule le déploiement au bout de
15 minutes et l'ancienne instance continue de servir.

**Surveillance** : un programme qui s'arrête est relancé. S'il s'arrête moins de
15 s après son lancement (3 s pour Apache) six fois de suite (configuration
invalide, port pris), il passe en échec définitif : le conteneur s'arrête en erreur
(`[supervisor] … en échec (FATAL)` dans les journaux) et Render le relance. Apache ne
continue jamais seul sans le worker, le planificateur ou Reverb. Mesuré en local
avec les limites du plan gratuit : Reverb qui ne peut pas ouvrir son port arrête le
conteneur en 1 min 45 environ (code 1) ; une base injoignable, en 33 s, avant
l'ouverture du port.

Un programme qui tombe **après** avoir tourné plus de 15 s est relancé sans limite :
c'est voulu (une coupure passagère ne doit pas arrêter l'API), et chaque arrêt est
écrit dans les journaux (`exited: … not expected`).

**Arrêt** (redéploiement, mise en veille, redémarrage) : Render envoie SIGTERM.
supervisord transmet à chaque programme son signal d'arrêt propre, en même temps :

- Apache termine les requêtes en cours (10 s au plus) ;
- le worker finit son job en cours (25 s au plus) ;
- le planificateur et Reverb s'arrêtent.

Render envoie SIGKILL 30 s après SIGTERM. Ce délai est fixe sur le plan gratuit :
le validateur de Blueprint de Render y refuse `maxShutdownDelaySeconds`. supervisord
termine donc tout en 25 s au plus. Aucun processus n'est laissé orphelin. Mesuré en local : arrêt complet en 6 s, code 0,
chaque programme terminé proprement (`exit status 0`).

**Journaux** : une ligne par événement, préfixée par le programme (`[start]`,
`[web]`, `[queue]`, `[scheduler]`, `[reverb]`, `[supervisor]`). Le journal d'accès
d'Apache omet `/up` (contrôles de santé et UptimeRobot) et les connexions internes
d'Apache.

## 3. Première mise en ligne

1. **Supabase** (MISE-EN-PRODUCTION.md, section 1) : projet en Irlande (`eu-west-1`), URL du
   *Session pooler*, bucket public `smartq-public`, clé S3.
2. **Render** → **New** → **Blueprint** → choisir le dépôt. Render lit `render.yaml`
   et demande chaque valeur `sync: false` (voir le document des variables). Le
   service suit la branche `main` : fusionner `release/beta` dans `main` pour déployer.
3. Premier déploiement : construction de l'image (environ 10 minutes, extensions
   PHP compilées), puis démarrage. Suivre l'onglet **Logs**.
4. Vérifications : section 12.
5. Premier compte super admin : MISE-EN-PRODUCTION.md, section 3 (le shell n'existe
   pas sur le plan gratuit ; le seeder se lance depuis un poste).

## 4. Déploiements suivants

- Chaque commit sur `main` qui touche `backend/` (hors `backend/tests/` et
  fichiers `.md`) déclenche une construction (`autoDeployTrigger: commit`,
  `buildFilter`). Un commit qui ne touche que le web ou l'app ne reconstruit rien.
- **Variables et réglages** : les changer dans le tableau de bord (service →
  **Environment**, puis **Save, rebuild, and deploy**) et reporter le réglage dans
  `render.yaml`, qui sert de référence. Une variable modifiée ne s'applique qu'au
  déploiement suivant ; sans commit dans `backend/`, **Manual Deploy** →
  **Deploy latest commit**.
- **Blueprint en pause** (`autoSync` désactivé). Son plan propose de créer un second
  service, `smartq-api-bj-6x1k-6x1k` : le CLI de Render ajoute un suffixe à chaque
  service qu'il crée, et le Blueprint ne rattache pas le service existant. Ne jamais
  approuver une synchronisation qui contient `CreateService`, ni réactiver la
  synchronisation automatique.
- **Sans coupure** : la nouvelle instance démarre pendant que l'ancienne sert
  toujours. Render bascule le trafic quand `/up` répond, puis arrête l'ancienne
  environ une minute plus tard. Pendant ce chevauchement :
  - les deux planificateurs tournent, mais chaque tâche ne s'exécute que sur une
    instance (`onOneServer()`, verrou dans le cache en base) ;
  - les deux workers prennent les jobs de la même file, sans doublon (verrouillage
    de ligne de PostgreSQL) ;
  - les WebSocket restent sur l'ancienne instance jusqu'à son arrêt, puis se
    reconnectent ; un événement diffusé pendant ce temps par la nouvelle instance
    ne leur parvient pas. Les clients rafraîchissent leurs données à la
    reconnexion (application mobile : toutes les 15 s tant que la socket est
    coupée).
- **Migrations** : elles s'exécutent pendant que l'ancienne version du code sert
  encore. Elles doivent donc rester compatibles avec elle : ajouter une colonne
  (facultative) ou une table, oui ; supprimer ou renommer une colonne encore lue,
  non, ou en deux déploiements (le code d'abord, la colonne ensuite).
  `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` et
  `db:wipe` sont refusés en production (`DB::prohibitDestructiveCommands`).
- **Migration en échec** : le déploiement est annulé, l'ancienne version continue.
  Chaque migration PostgreSQL s'exécute dans une transaction : un échec n'en laisse
  pas la moitié appliquée. Corriger, puis pousser un nouveau commit. Ne jamais
  « réparer » la base à la main sans sauvegarde (section 13 de MISE-EN-PRODUCTION.md).
- **Revenir en arrière** : Render → **Events** → un déploiement précédent →
  **Rollback**. Le code revient, pas la base : une migration déjà passée reste.

## 5. File d'attente (worker)

- `QUEUE_CONNECTION=database` : table `jobs`, dans Supabase, donc rien n'est perdu au
  redémarrage du conteneur. Les jobs en échec définitif vont dans `failed_jobs`,
  gardés 30 jours (tâche `queue:prune-failed` chaque nuit).
- Worker : `queue:work database --sleep=3 --tries=3 --timeout=60 --max-time=3600 --memory=96`.
  Il interroge la table toutes les 3 s quand elle est vide, relance un job qui
  dépasse 60 s, et redémarre de lui-même chaque heure ou au-delà de 96 Mo (mémoire
  rendue).
- Un job réservé par un worker n'est repris par un autre qu'après `retry_after`
  (90 s) : toujours supérieur au `--timeout` (60 s), sinon un job encore en cours
  serait exécuté deux fois. Un test (`DeploymentSafetyTest`) vérifie cette règle.
- Arrêt du conteneur : le worker a 25 s pour finir son job en cours (les jobs de
  SmartQ durent quelques secondes). Au-delà, ou s'il est tué (panne), le job est
  repris après 90 s : une notification peut alors partir deux fois. C'est le
  comportement normal d'une file « au moins une fois ».
- Le worker est un processus séparé : un job lent ne ralentit pas les requêtes
  HTTP, sinon par le partage du CPU (0,1 CPU sur le plan gratuit).
- Ce qui passe par la file : notifications push et in-app, e-mail « mot de passe
  oublié » (3 essais, à 1 puis 5 minutes), jobs de la file intelligente, révocation
  Apple et suppression Firebase à la suppression d'un compte.

## 6. Planificateur

- `schedule:work` : mécanisme officiel de Laravel ; il lance `schedule:run` chaque
  minute. Un seul par conteneur.
- Tâches (`backend/routes/console.php`) : appels expirés, tickets « en route » et
  reportés, surcharge, clôture de journée, rappels, signaux de vie, nettoyage des jobs
  en échec. Toutes sont idempotentes : un passage manqué est rattrapé au suivant.
- Deux conteneurs en même temps (déploiement) : `onOneServer()` réserve chaque
  passage à l'un des deux. Un redémarrage dans la même minute ne relance pas une
  tâche déjà passée.
- **Limite du plan gratuit** : quand le service est en veille, rien ne tourne,
  planificateur compris. Les tâches reprennent au réveil et rattrapent l'état
  (tickets expirés, journées à clôturer), mais avec du retard.

## 7. Temps réel (Reverb)

- Reverb écoute sur `127.0.0.1:8081`, jamais exposé. Apache relaie
  `/app/` (`mod_proxy_wstunnel`, en-têtes `Upgrade` et `Connection` transmis) ;
  l'API serveur de Reverb (`/apps/…`) n'est pas relayée.
- Render termine le TLS : les clients se connectent à
  `wss://smartq-api-bj-6x1k.onrender.com/app/<REVERB_APP_KEY>`. Laravel joint Reverb en local
  (`REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http`).
- Canaux : tous privés ou de présence, autorisés par `/api/broadcasting/auth`
  (jeton Sanctum) ; aucun canal public.
- Clients :
  - web (`frontend/src/api/echo.ts`) : `VITE_REVERB_HOST=smartq-api-bj-6x1k.onrender.com`,
    `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https`, `VITE_REVERB_APP_KEY` ;
  - mobile (`src/api/realtime.ts`) : même hôte que l'API, en `wss`.
- **Capacité** : avec mod_php, chaque WebSocket ouverte occupe un processus Apache,
  sur 80 au plus. `REVERB_APP_MAX_CONNECTIONS=40` en garde au moins 40 pour l'API :
  au-delà de 40 sockets, Reverb refuse les nouvelles (code 4004). Le client ne
  réessaie pas : l'app mobile passe au rafraîchissement de secours
  (`startPollingFallback`) jusqu'à la prochaine ouverture d'un ticket, le web
  rafraîchit déjà ses listes toutes les 10 à 30 s. Mesuré en local (512 Mo,
  0,1 CPU) : 40 sockets acceptées, 5 refusées, 296 Mo de mémoire au plus avec
  60 requêtes HTTP en parallèle, aucune coupure. Au-delà de cette taille, passer le
  temps réel sur un service dédié (Reverb sur une autre instance, ou Pusher
  Channels) : seulement des variables à changer.
- Sans Reverb (panne, redémarrage), l'API continue de répondre : chaque diffusion est
  protégée et journalisée (`Broadcast failed`).

## 8. Base de données (Supabase)

- **Connexion** : `DB_URL` du *Session pooler* (IPv4, port 5432). Le mode session
  garde une connexion PostgreSQL par client, ce qu'il faut pour les requêtes
  préparées, les transactions et le verrou des migrations. Ni la connexion directe
  (IPv6 seulement, que Render ne joint pas), ni le mode transaction (port 6543 : pas
  de requêtes préparées).
- **Chiffrement** : `DB_SSLMODE=require` chiffre la connexion sans vérifier le
  serveur. Pour le vérifier aussi : `verify-full` et `DB_SSLROOTCERT` (certificat de
  Supabase déposé comme *Secret File* sur Render).
- **Connexions** : chaque requête HTTP en cours, le worker et le planificateur en
  ouvrent une. Le pooler gratuit en accepte 15 par défaut (*Pool Size*) ; au-delà, les
  suivantes attendent jusqu'à une minute. Si les journaux montrent des attentes ou
  des refus, augmenter **Pool Size** dans Supabase (**Database Settings** →
  **Connection pooling**), en restant sous le maximum de la base (60 sur la plus
  petite instance).
- **Reconnexion** : Laravel rouvre la connexion si le pooler l'a coupée (hors
  transaction). Délai d'établissement : 30 s au plus (défaut de PDO PostgreSQL).
- **Sécurité au niveau des lignes** (`DB_ENABLE_RLS=true`) : la variable n'écrit
  aucune règle. Après chaque migration, Laravel :
  1. active RLS, **sans règle**, sur chaque table du schéma `public` ;
  2. retire aux rôles `anon` et `authenticated` les droits que Supabase leur donne
     par défaut sur les tables et séquences.

  L'API REST et GraphQL publiques de Supabase, joignables avec la clé `anon`, ne
  peuvent donc ni lire ni modifier les données de SmartQ. Laravel se connecte avec le
  rôle `postgres`, propriétaire des tables et exempté de RLS (`BYPASSRLS`) : les
  contrôles d'accès de SmartQ sont ceux de Laravel (rôles, politiques, portée par
  établissement), pas ceux de PostgreSQL. Ces opérations ne modifient aucune donnée.
- **À faire dans Supabase** : SmartQ n'utilise pas l'API REST de Supabase. On peut
  la couper (**Project Settings** → **Data API**) : double protection. Ne jamais
  utiliser la clé `service_role` ailleurs que dans la console Supabase.
- **Projet gratuit en pause** : Supabase met en pause un projet gratuit resté
  inactif (voir sa page de tarification). Le planificateur interroge la base chaque
  minute tant que l'API est éveillée.

## 9. Fichiers (Supabase Storage)

- Disque `s3` (`FILESYSTEM_DISK=s3`), point d'accès
  `https://<ref>.storage.supabase.co/storage/v1/s3`, adressage par chemin
  (`AWS_USE_PATH_STYLE_ENDPOINT=true`), région du projet.
- **Fichiers publics** : sons d'alerte des services, dans `smartq-public` (bucket
  créé « Public »), lus par les clients à l'URL
  `https://<ref>.supabase.co/storage/v1/object/public/smartq-public/<chemin>`
  (`AWS_URL`). L'envoi est réservé aux administrateurs (API), 2 Mo au plus.
- **Fichiers privés** : le disque `s3_private` (bucket `AWS_PRIVATE_BUCKET`, liens
  temporaires signés) est configuré, mais **aucun code ne l'utilise** : les exports
  CSV sont envoyés directement, sans fichier. Il n'est pas déclaré dans
  `render.yaml`. S'il sert un jour : bucket **privé** dans Supabase, accès seulement
  par `Storage::disk('s3_private')->temporaryUrl(…)`, jamais par une URL publique.
- **Clés S3** : accès complet à tous les buckets, RLS de Storage ignorée. Elles
  restent sur Render, jamais dans le web ni l'app.
- **Sommes de contrôle** : depuis la version 3.337, le SDK AWS ajoute des sommes CRC32
  à chaque envoi ; les deux disques ne les envoient que si l'opération l'exige
  (`when_required`), pour rester compatibles avec Supabase.

## 10. E-mails (API Gmail)

- `MAIL_MAILER=gmail` : transport maison (`app/Mail/Transport/GmailApiTransport.php`),
  par l'API HTTPS de Gmail. Le plan gratuit de Render bloque les ports SMTP 25, 465 et
  587 : l'API HTTPS est la seule voie.
- OAuth 2.0 : jeton d'actualisation (`GMAIL_REFRESH_TOKEN`, autorisation `gmail.send`
  seulement) échangé contre un jeton d'accès d'une heure, gardé en mémoire et
  renouvelé avant expiration. Délais bornés (15 s par appel, 30 s au total).
- Erreurs : jeton refusé (`invalid_grant`) ou client OAuth erroné (`invalid_client`)
  → message clair qui nomme la variable à corriger, sans aucun secret ; refus de
  Gmail (limite d'envoi, panne) → nouvel essai par la file (1 puis 5 minutes). Les
  secrets n'apparaissent jamais dans les journaux.
- Limites : celles du compte Gmail (quelques centaines de destinataires par jour pour
  un compte personnel). Largement assez pour les réinitialisations de mot de passe ;
  pas pour des envois de masse.
- Jeton révoqué (mot de passe Google changé, accès retiré, écran de consentement resté
  en « Test » : expiration après 7 jours) : en générer un nouveau
  (MISE-EN-PRODUCTION.md, section 4) et mettre à jour `GMAIL_REFRESH_TOKEN`.
- **Alternative Brevo** : `MAIL_MAILER=brevo` et `BREVO_API_KEY` (API HTTPS, 300
  e-mails par jour gratuits). Brevo exige un expéditeur sur un domaine vérifié : il
  remplace une adresse `@gmail.com`. Utile seulement avec un nom de domaine à soi.

## 11. Plan gratuit : limites réelles et risques

| Limite (documentation Render) | Effet sur SmartQ |
|---|---|
| 0,1 CPU, 512 Mo de mémoire | Mesuré en local avec ces limites : 0,6 s par requête isolée, environ 1 requête par seconde au plus ; avec 10 requêtes simultanées, 6,7 s en médiane et 22 s au pire. Mémoire : 195 Mo au repos, 296 Mo sous charge. Le worker, le planificateur et Reverb prennent environ un huitième du CPU au repos |
| 750 h d'instance par mois **pour tout l'espace de travail** | Couvre un seul service allumé en continu. Un second service gratuit dans le même espace épuise le quota : tous les services gratuits sont alors suspendus jusqu'au mois suivant |
| Mise en veille après 15 min sans trafic entrant (requêtes HTTP ou messages WebSocket) | Réveil en une minute environ ; planificateur arrêté pendant la veille ; première requête lente |
| Redémarrage possible à tout moment | WebSocket coupées (reconnexion automatique), job en cours repris |
| Disque éphémère, pas de disque persistant | Tout est chez Supabase |
| Pas de shell, pas de tâche ponctuelle, pas de commande de pré-déploiement | Migrations au démarrage (`start.sh`) ; seeders depuis un poste |
| Une seule instance | Pas de répartition de charge |
| Ports SMTP bloqués | E-mails par l'API Gmail |
| Bande passante sortante et minutes de build limitées par mois | Builds filtrés (`buildFilter`) ; sans moyen de paiement enregistré, dépassement = services suspendus |

**UptimeRobot** (sonde HTTP sur `/up` toutes les 5 minutes) : la sonde compte comme
trafic entrant et réduit les mises en veille, mais **ne garantit rien** : une sonde
manquée, un redémarrage imposé par Render ou une suspension restent possibles, et
Render peut changer ses règles. Elle sert surtout d'**alerte** (e-mail quand `/up`
ne répond plus).

**Usage raisonnable** : bêta, démonstration, test avec quelques établissements.
**Avant une vraie production** (établissements qui dépendent de SmartQ chaque
jour) :

- passer le service sur un plan payant : pas de mise en veille, plus de CPU et de
  mémoire, commande de pré-déploiement pour les migrations ;
- sortir le worker (*Background Worker*) et, au besoin, Reverb dans des services
  séparés, pour qu'un pic sur l'un ne pèse pas sur l'API ;
- passer Supabase sur un plan payant (sauvegardes gérées, pas de mise en pause).

## 12. Vérifications après un déploiement

```bash
API=https://smartq-api-bj-6x1k.onrender.com

curl -i $API/up                    # 200
curl -s $API/api/config            # {"sms_available":false, …}
```

- Journaux Render : `[start] Lancement d'Apache…`, puis `success: … entered
  RUNNING state` pour web, queue, scheduler et reverb, sans `FATAL` ; `[queue]`
  traite des jobs (`DONE`) ; `[scheduler]` lance ses tâches chaque minute.
- Super admin → **Paramètres** → diagnostic de production : base, file
  (signal de vie toutes les 5 minutes), planificateur (chaque minute), e-mails,
  stockage, Firebase, Apple.
- Temps réel : ouvrir le tableau de bord agent sur le web ; dans les outils du
  navigateur (**Réseau** → **WS**), la connexion `wss://…/app/<clé>` reste ouverte et
  reçoit `pusher:connection_established`.
- E-mails : « mot de passe oublié » depuis le web ; l'e-mail arrive en une minute
  environ (envoyé par le worker).
- Fichiers : envoyer un son d'alerte depuis le dashboard admin, puis l'écouter.

## 13. Dépannage

| Symptôme | Cause probable | Action |
|---|---|---|
| Déploiement annulé, journaux arrêtés après `Migrations…` | Migration en échec ou base injoignable | Lire l'erreur ; vérifier `DB_URL` (pooler, mot de passe encodé) |
| `[supervisor] reverb en échec (FATAL)` | Reverb ne démarre pas (variables `REVERB_*`) | Vérifier `REVERB_APP_ID/KEY/SECRET` et `REVERB_SERVER_PORT` |
| Le web n'a pas de temps réel | `VITE_REVERB_*` absentes ou clé différente de `REVERB_APP_KEY` | Corriger sur Vercel, redéployer le site |
| `403` sur `/api/broadcasting/auth` | Canal non autorisé pour cet usager | Normal pour un canal d'un autre usager |
| E-mails absents, `[queue]` : `jeton d'actualisation refusé (invalid_grant)` | `GMAIL_REFRESH_TOKEN` révoqué ou expiré | Nouveau jeton (MISE-EN-PRODUCTION.md, section 4) |
| E-mails absents, `[queue]` : `jeton d'actualisation refusé (invalid_client)` | `GMAIL_CLIENT_ID` ou `GMAIL_CLIENT_SECRET` erroné | Recopier les valeurs du client OAuth |
| Conteneur relancé en boucle, `exited: … not expected` répété | Un programme tombe après son démarrage | Lire l'erreur juste avant, dans le préfixe du programme |
| Envoi de son en erreur 503 | Clés ou point d'accès S3 | Vérifier `AWS_*` |
| Erreurs « max clients » / attentes de connexion à la base | *Pool Size* du pooler atteint | Augmenter **Pool Size** (section 8) |
| Service suspendu | Quota de 750 h ou de bande passante épuisé | Voir l'onglet **Billing** de Render |

## 14. Redis

Redis n'est **pas utilisé** : file, cache et verrous sont dans PostgreSQL (Supabase),
persistants et partagés entre instances. Render propose une instance *Key Value*
gratuite (compatible Redis), mais de 25 Mo, **sans persistance** et redémarrable à
tout moment (données perdues) : une file d'attente y perdrait ses jobs au premier
redémarrage. Elle n'apporterait qu'un cache plus rapide, sans besoin aujourd'hui.

À envisager avec une instance payante (persistance) si la base devient le goulot :
`CACHE_STORE=redis` d'abord, puis `QUEUE_CONNECTION=redis` ; le client `predis` est
déjà installé.
