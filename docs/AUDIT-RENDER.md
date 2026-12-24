# Audit de l'infrastructure Render de SmartQ

Audit du 24 décembre 2026, branche `release/beta`. Périmètre : `render.yaml`,
image Docker, démarrage et supervision des processus, file d'attente,
planificateur, Reverb, Supabase (base et Storage), e-mails Gmail, variables
d'authentification, migrations, limites du plan gratuit, sécurité.

Documents liés : [DEPLOIEMENT-RENDER.md](DEPLOIEMENT-RENDER.md) (fonctionnement et
exploitation), [VARIABLES-ENVIRONNEMENT-RENDER.md](VARIABLES-ENVIRONNEMENT-RENDER.md)
(chaque variable).

## 1. Verdict

L'infrastructure est **prête pour une bêta** sur le plan gratuit, sous réserve des
vérifications du paragraphe 6, qui ne pouvaient être faites qu'avec les vrais comptes
(Render, Supabase, Gmail). Elle **n'est pas prête pour une production** dont des
établissements dépendraient chaque jour : le plan gratuit (0,1 CPU, mise en veille,
redémarrages imposés) limite la capacité et la disponibilité (paragraphe 5).

## 2. Méthode

Tout a été reproduit en local, avec les limites du plan gratuit :

- image construite depuis `backend/Dockerfile`, lancée avec `--memory=512m --cpus=0.1`
  et les variables de production (`APP_ENV=production`, `MAIL_MAILER=gmail`,
  `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `DB_ENABLE_RLS=true`) ;
- base : image `supabase/postgres` 17.6, avec les rôles et les droits par défaut
  d'un projet Supabase hébergé (`postgres` non superutilisateur, `anon`,
  `authenticated`) ;
- API REST de Supabase : PostgREST v14, avec la clé `anon` ;
- Storage : `supabase/storage-api` v1.60, par son API S3 ;
- `render.yaml` : validé contre le schéma officiel
  (`https://render.com/schema/render.yaml.json`) et la documentation Render ;
- Gmail : vrai point d'accès OAuth de Google, avec des identifiants factices ;
- tests automatisés sur PostgreSQL 17 et SQLite ;
- `hadolint` (Dockerfile) et `shellcheck` (scripts).

Aucun service réel (Render, Supabase, Google) n'a été modifié.

## 3. Constats et corrections

Gravité : **critique** (perte de données ou panne certaine), **élevée** (double
traitement, perte de données possible), **moyenne** (panne ou fuite possible
dans un cas précis), **faible** (hygiène, défense en profondeur).

| # | Domaine | Constat | Gravité | Statut |
|---|---|---|---|---|
| 1 | Démarrage | `start.sh` lançait `optimize:clear`, qui comprend `cache:clear` : à chaque démarrage, réveil ou redéploiement, le cache **partagé** dans PostgreSQL était vidé (verrous du planificateur, limites de tentatives de connexion, signaux de vie), y compris sous l'instance encore en service | élevée | corrigé : `optimize` seul |
| 2 | Arrêt | Apache était le processus principal ; le worker, le planificateur et Reverb tournaient dans des boucles shell qui ne recevaient pas SIGTERM et étaient tués par SIGKILL : un job pouvait être coupé au milieu (e-mail ou notification envoyé deux fois, ou pas du tout), et Apache s'arrêtait sans attendre les requêtes en cours | élevée | corrigé : supervisord, signal propre à chaque programme, arrêt complet en 25 s au plus (Render envoie SIGKILL au bout de 30 s sur le plan gratuit) |
| 3 | Planificateur | Pendant chaque déploiement, l'ancienne et la nouvelle instance tournent ensemble (au moins une minute) : chaque tâche planifiée s'exécutait deux fois (expirations de tickets, alertes « bientôt votre tour » en double) | élevée | corrigé : `onOneServer()` sur toutes les tâches |
| 4 | Migrations | Aucune protection contre `migrate:fresh`, `db:wipe`, `migrate:reset`, `migrate:rollback` en production | élevée | corrigé : `DB::prohibitDestructiveCommands()` en production |
| 5 | Migrations | Aucun verrou : deux instances qui démarrent ensemble (déploiements rapprochés, redémarrage pendant une migration) pouvaient migrer en même temps | moyenne | corrigé : `smartq:migrate`, verrou consultatif PostgreSQL, attente 5 min au plus, échec bloquant |
| 6 | File | `--timeout=90` égal à `retry_after=90` : un job encore en cours pouvait être repris par un second worker | moyenne | corrigé : `--timeout=60` |
| 7 | Supervision | Un programme en panne était relancé sans fin et en silence ; `/up` répondait 200 même si Reverb ou le worker ne démarraient jamais | moyenne | corrigé : échec définitif (FATAL) → arrêt du conteneur → relance et alerte Render |
| 8 | E-mails | L'e-mail de réinitialisation partait pendant la requête HTTP, sans délai maximal sur les appels Gmail (60 s par défaut) : requête bloquée, et temps de réponse différent selon que l'adresse existe ou non | moyenne | corrigé : envoi par la file (3 essais, 1 puis 5 min), délais de 15 s par appel et 30 s au total |
| 9 | Temps réel | Avec mod_php, chaque WebSocket occupe un processus Apache (80 au plus) : un afflux de sockets pouvait bloquer l'API | moyenne | corrigé : `REVERB_APP_MAX_CONNECTIONS=40` |
| 10 | Sécurité | Le conteneur démarrait en root | moyenne | corrigé : tout tourne sous `www-data` (`USER 33:33`), le code est en lecture seule |
| 11 | Base | Supabase donne par défaut à `anon` et `authenticated` tous les droits sur chaque nouvelle table, y compris `TRUNCATE`, que RLS ne couvre pas. Ces rôles ne se connectent pas directement : c'est de la défense en profondeur | faible | corrigé : droits retirés après chaque migration |
| 12 | Base | `DB_SSLMODE=require` chiffre la connexion sans vérifier le certificat du serveur | faible | documenté ; `DB_SSLROOTCERT` ajouté pour passer en `verify-full` (opération manuelle) |
| 13 | Base | Pooler gratuit : 15 connexions par défaut (*Pool Size*) | faible | documenté (à augmenter si les journaux montrent des attentes) |
| 14 | Stockage | `AWS_PRIVATE_BUCKET` déclaré dans `render.yaml`, alors qu'aucun code n'utilise le disque privé | faible | corrigé : retiré du Blueprint, documenté |
| 15 | Stockage | SDK AWS ≥ 3.337 : sommes CRC32 ajoutées par défaut, refusées par certains services compatibles S3 | faible | précaution : `when_required`. Le Storage testé (v1.60) accepte les deux réglages : précaution, pas correction prouvée |
| 16 | Image | Images de base non figées (`php:8.4-apache`, installateur `:latest`), Composer dans l'image finale, modules Apache `status` et `autoindex` actifs | faible | corrigé : Debian trixie et installateur `:2`, construction en deux étapes, modules retirés |
| 17 | Journaux | Bruit : connexion interne d'Apache chaque seconde et contrôles de santé dans le journal d'accès | faible | corrigé |
| 18 | E-mails | `invalid_client` (identifiant OAuth erroné) donnait le conseil de `invalid_grant` (régénérer le jeton) | faible | corrigé : le message nomme la variable à vérifier |
| 19 | `render.yaml` | Déjà conforme au schéma officiel avant l'audit. Ajouts : `autoDeployTrigger`, `buildFilter.ignoredPaths`, `REVERB_APP_MAX_CONNECTIONS`, commentaires | — | amélioré |
| 20 | Redis | Non utilisé (file, cache et verrous dans PostgreSQL). Render *Key Value* gratuit : 25 Mo, sans persistance, donc inadapté à la file | — | documenté, pas de changement |
| 21 | `render.yaml` | `maxShutdownDelaySeconds: 90`, accepté par le schéma JSON officiel, est refusé par le validateur de Render sur le plan gratuit (`render blueprints validate`) : le Blueprint n'aurait pas été créé | élevée | corrigé : ligne retirée, arrêts ramenés sous les 30 s fixes du plan gratuit |

Trois défauts ont été introduits par la première version de ces corrections, puis
trouvés par les tests et corrigés avant tout commit :

- les lignes de supervisord apparaissaient en double ;
- un programme PHP qui échoue au démarrage pouvait, à 0,1 CPU, mettre plus de 5 s à
  tomber et être compté comme démarré (`startsecs` porté à 15 s) ;
- les deux scripts de supervision étaient dans `backend/docker/bin/`, ignoré par la
  règle `bin/` du `.gitignore` (dossiers Android). L'image construite en local les
  contenait, mais Render construit depuis Git : le conteneur n'aurait pas démarré.
  Ils sont maintenant dans `backend/docker/`, et l'image a été reconstruite depuis
  une extraction propre du dépôt.

Points vérifiés **sans défaut** :

- Toutes les diffusions sont immédiates (`ShouldBroadcastNow`) et protégées : une
  panne de Reverb ne fait pas échouer l'API.
- Tous les canaux sont privés ou de présence, autorisés par
  `/api/broadcasting/auth` (Sanctum).
- Le proxy `/app/` transmet `Upgrade`/`Connection` ; l'API serveur `/apps/` n'est
  pas exposée.
- Les notifications push, la révocation Apple et la suppression Firebase passent
  par la file, avec des délais de 10 à 15 s.
- `GOOGLE_CLIENT_IDS`, `APPLE_*` et `FIREBASE_SERVICE_ACCOUNT_JSON` sont réellement
  lus par le code.
- Les traces d'erreur PHP n'incluent pas les arguments (`zend.exception_ignore_args`).
- Aucun secret n'est dans le dépôt ni dans l'image : `.dockerignore` exclut `.env*`
  sauf `.env.example`.

## 4. Tests

### Réussis

| Domaine | Test | Résultat |
|---|---|---|
| Code | Suite complète sur PostgreSQL 17 | 101 tests, 473 assertions |
| Code | Suite complète sur SQLite | 101 tests, 450 assertions (4 tests propres à PostgreSQL ignorés) |
| `render.yaml` | YAML, schéma officiel et validateur de Render (`render blueprints validate`) | 0 erreur, pas de variable en double |
| Image | `hadolint`, `shellcheck` | aucune remarque |
| Image | Construction | réussie : PHP 8.4.29, Apache 2.4.72, 1,08 Go |
| Image | Extensions | `pdo_pgsql`, `gd`, `intl`, `zip`, `bcmath`, `pcntl`, OPcache (actif sous Apache, 98 % de succès) |
| Image | Contenu | ni Composer, ni dépendance de développement, ni `.env`, `tests/` ou `.git` |
| Image | Utilisateur | tous les processus sous `www-data` ; code non modifiable |
| Application | Routes | 151 routes, dont 145 sous `/api` |
| Démarrage | Premier démarrage (60 migrations) | `/up` 200 en 87 s |
| Démarrage | Démarrages suivants | `/up` 200 en 68 à 74 s |
| Mémoire | Au repos | 195 à 270 Mo sur 512 |
| Mémoire | 40 WebSocket et 60 requêtes HTTP (10 en parallèle) | 296 Mo au plus, aucun arrêt |
| Base | RLS | 26 tables sur 26 |
| Base | API REST de Supabase (clé `anon`) | lecture et écriture refusées (`permission denied`) |
| Base | Droits de `anon` et `authenticated` | aucun, `TRUNCATE` compris |
| Migrations | Deux conteneurs démarrés ensemble sur une base vide | une seule instance migre (60 migrations, une fois chacune) ; l'autre attend puis « Nothing to migrate » |
| Migrations | Base injoignable | arrêt en 33 s, code 1, port jamais ouvert, aucun mot de passe dans le journal |
| File | Worker | jobs traités (`DONE`) ; signal de vie mis à jour |
| File | E-mail de réinitialisation | mis en file ; réponse identique (200, 1,5 s) pour une adresse connue ou inconnue |
| File | Gmail sans identifiants | échec clair, nouvel essai programmé |
| Gmail | Identifiants factices sur le vrai serveur OAuth de Google | `invalid_client`, réponse en 1,1 s, aucun secret dans le message ni dans la trace |
| Planificateur | Tâches chaque minute | exécutées, signal de vie mis à jour |
| Planificateur | Deux instances ensemble | chaque tâche une seule fois par minute ; l'autre instance : « Skipping … already ran on another server » |
| Reverb | Via Apache, comme le client Echo | connexion, autorisation 200, abonnement à `private-user.<id>`, événement reçu |
| Reverb | Jeton invalide ; canal d'un autre usager ; mauvaise clé d'app | 401 ; 403 ; refus |
| Reverb | 45 connexions avec un plafond de 40 | 40 acceptées, 5 refusées (code 4004) |
| Storage | Envoi public et privé | réussis |
| Storage | URL publique | 200 |
| Storage | Lien temporaire signé | 200 ; lien altéré : 403 |
| Storage | Fichier privé par l'URL publique | refusé |
| Arrêt | `docker stop` (SIGTERM) | 6 s, code 0, chaque programme arrêté proprement, aucun orphelin |
| Supervision | Reverb ne peut pas ouvrir son port | FATAL après 6 échecs, arrêt du conteneur en 1 min 45, code 1 |
| Supervision | `RUN_REVERB=maybe` | arrêt immédiat avec un message |
| Journaux | Après correction | une ligne par événement, préfixée ; ni `/up` ni connexion interne |

### Échoués

Aucun test n'échoue après les corrections. Échecs rencontrés pendant l'audit,
tous corrigés puis vérifiés à nouveau :

- lignes de supervisord en double et journal d'accès bruité ;
- Reverb en échec ne passait en FATAL qu'après 208 s, car des démarrages ratés
  étaient comptés comme réussis ; corrigé, 103 s ;
- un test existant attendait l'ancienne notification synchrone de réinitialisation.

### Impossibles ici

| Test | Raison | Comment le faire |
|---|---|---|
| Déploiement réel sur Render (construction, contrôle de santé, chevauchement, SIGTERM) | aucun service Render créé | DEPLOIEMENT-RENDER.md, section 12 |
| `wss://` à travers le TLS et le proxy de Render | idem | outils du navigateur sur le tableau de bord agent |
| Base Supabase hébergée (pooler, TLS, IPv4, *Pool Size*) | aucun projet Supabase utilisé | premier déploiement ; diagnostic de production (super admin) |
| Storage Supabase hébergé (point d'accès, région, clés S3) | idem | envoi d'un son d'alerte depuis le dashboard admin |
| Envoi réel par Gmail (quota, délivrabilité) | aucun identifiant Gmail | « mot de passe oublié » depuis le web |
| Notifications push FCM, connexion Google et Apple de bout en bout | comptes et appareils réels nécessaires | MISE-EN-PRODUCTION.md |
| Mise en veille, réveil et efficacité d'UptimeRobot | propre à Render | observer les journaux Render pendant quelques jours |

## 5. Risques qui demeurent

- **CPU** (mesuré à 0,1 CPU) : 0,6 s par requête isolée et environ une requête par
  seconde au plus. Avec 10 requêtes simultanées : 6,7 s en médiane, 22 s au pire.
  C'est suffisant pour une bêta, pas pour un usage soutenu.
- **Disponibilité** :
  - mise en veille après 15 min sans trafic entrant (UptimeRobot la réduit, sans la
    garantir) ;
  - redémarrages imposés par Render ;
  - 750 h par mois pour tout l'espace de travail ;
  - suspension si la bande passante ou les minutes de build sont dépassées.
- **Migrations pendant un déploiement** : l'ancienne instance sert encore quand la
  nouvelle migre. Une migration doit rester compatible avec le code précédent
  (ajouter d'abord, supprimer dans un déploiement suivant). Voir
  DEPLOIEMENT-RENDER.md, section 4.
- **Clés S3** : accès complet aux buckets. Elles doivent rester sur Render.
- **Gmail** : quelques centaines de destinataires par jour au plus. Le jeton expire
  au bout de 7 jours si l'écran de consentement reste en « Test ».
- **Supabase gratuit** : pause d'un projet inactif, pas de sauvegarde gérée.

## 6. Opérations manuelles

**Supabase**

1. Projet en Irlande (`eu-west-1`) ; noter l'URL du *Session pooler* (port 5432) pour `DB_URL`.
2. Storage :
   - créer le bucket **`smartq-public`** en « Public » ;
   - ne pas créer de bucket privé tant qu'aucun code ne l'utilise ;
   - générer une clé S3 (**Storage** → **Settings** → **S3 Connection**).
3. Facultatif :
   - couper l'API REST et GraphQL (**Project Settings** → **Data API**), que SmartQ
     n'utilise pas ;
   - augmenter **Pool Size** si les journaux montrent des attentes.

**Render**

1. **New** → **Blueprint** sur le dépôt, branche `main`.
2. Saisir chaque valeur `sync: false` (VARIABLES-ENVIRONNEMENT-RENDER.md). Une
   variable ajoutée plus tard au Blueprint se saisit à la main.
3. Facultatif : vérification du certificat de la base.
   - Déposer le certificat de Supabase en *Secret File* (`supabase-ca.crt`).
   - Définir `DB_SSLMODE=verify-full` et
     `DB_SSLROOTCERT=/etc/secrets/supabase-ca.crt`.
4. Après le premier déploiement, faire les vérifications de DEPLOIEMENT-RENDER.md,
   section 12.

**UptimeRobot**

1. Sonde HTTP sur `https://smartq-api-bj-6x1k.onrender.com/up`, toutes les 5 minutes.
2. Alerte par e-mail.

**Google Cloud (Gmail)**

1. Écran de consentement OAuth publié (pas en « Test »).
2. Jeton d'actualisation limité à `gmail.send` (MISE-EN-PRODUCTION.md, section 4).
