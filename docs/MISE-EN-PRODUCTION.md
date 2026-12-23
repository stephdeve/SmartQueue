# Mise en production de SmartQ (bêta publique)

Ce guide liste, dans l'ordre, les actions à faire à la main dans chaque console :
le code ne peut pas les faire à votre place. Aucun secret ne va dans Git : chaque
valeur sensible se saisit dans la console concernée (Render, EAS, Vercel, GitHub).

| Élément | Où | Fichier de référence |
|---|---|---|
| API Laravel 13, worker, planificateur, WebSocket (Reverb) | Render, un seul service web gratuit, Docker, Francfort | `render.yaml`, `backend/Dockerfile`, `backend/docker/start.sh` |
| Base PostgreSQL | Supabase (Session pooler) | `backend/.env.example` |
| Fichiers (sons d'alerte, exports) | Supabase Storage, API S3 | `render.yaml` |
| Site web (dashboards, pages légales) | Vercel | `frontend/.env.example`, `frontend/vercel.json` |
| Application mobile | EAS Build (APK / AAB / iOS) | `react-native/smartqueue/eas.json`, `app.json`, `app.config.js` |
| Notifications push | Firebase Cloud Messaging (HTTP v1), APNs via Firebase | `backend/app/Jobs/SendPushNotification.php` |
| E-mails (mot de passe oublié) | Brevo, API HTTPS (le SMTP est bloqué sur Render gratuit) | `render.yaml` |
| Surveillance et anti-veille | UptimeRobot sur `/up` | |
| Sauvegardes | GitHub Actions, `pg_dump` chiffré, chaque nuit | `.github/workflows/db-backup.yml`, `scripts/db-*.sh` |

Ordre conseillé : 1 → 4 (serveur), 5 → 7 (comptes Google, Firebase, Apple), 8 (web),
9 (builds), puis 10 et 11 (stores). Les sections 12 à 14 se font dès que l'API tourne.

> **Avant le premier build** : l'identifiant de l'app (`com.bestbeedev.smartqueue`
> pour Android et iOS) n'est pas encore validé. Il ne pourra plus changer une fois
> l'app publiée. S'il change, refaire avec le nouveau : applications Firebase
> (fichiers de configuration), clients OAuth Android et iOS, App ID Apple, et la
> variable `APPLE_CLIENT_IDS`.

---

## 1. Supabase (base de données et stockage)

1. Créer le projet, région **Central EU (Frankfurt)**, au plus près de Render.
   Noter le mot de passe de la base.
2. **Connect → Session pooler** : copier l'URL
   `postgresql://postgres.<ref>:<mot de passe>@aws-0-<région>.pooler.supabase.com:5432/postgres`
   (encoder les caractères spéciaux du mot de passe, par exemple `@` → `%40`).
   C'est `DB_URL` sur Render. Ne pas prendre la connexion directe : elle est en IPv6, que Render ne joint pas.
3. **Storage** : créer deux buckets, `smartq-public` (public) et `smartq-private` (privé).
4. **Storage → Settings → S3 Connection** : créer une clé d'accès.
   Valeurs pour Render : `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`,
   `AWS_ENDPOINT` = `https://<ref>.storage.supabase.co/storage/v1/s3`,
   `AWS_URL` = `https://<ref>.supabase.co/storage/v1/object/public/smartq-public`.
5. Rien à créer à la main dans la base : les migrations tournent au démarrage de
   l'API et activent la sécurité au niveau des lignes (RLS) sur chaque table, ce qui
   ferme l'API REST publique de Supabase. Ne jamais lancer `migrate:fresh`,
   `db:wipe` ni `db:seed` sur cette base.

## 2. Render (API)

1. **New → Blueprint**, choisir le dépôt : Render lit `render.yaml`. Le service suit
   la branche `main` : fusionner `release/beta` dans `main` pour déployer.
2. Render demande les valeurs marquées `sync: false` :

| Variable | Valeur |
|---|---|
| `APP_KEY` | sortie de `php artisan key:generate --show` (en local, dans `backend/`) |
| `APP_URL` | URL du service, par exemple `https://smartq-api.onrender.com` |
| `FRONTEND_URL` | URL du site web (liens des e-mails) |
| `CORS_ALLOWED_ORIGINS` | URL du site web, sans `/` final ; plusieurs séparées par des virgules. Vide en production : seul `FRONTEND_URL` est admis, jamais `*` |
| `DB_URL` | section 1, étape 2 |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | trois chaînes aléatoires, par exemple `openssl rand -hex 16`. La **clé** (pas le secret) se reporte sur le web et le mobile |
| `AWS_*` | section 1, étape 4 |
| `BREVO_API_KEY`, `MAIL_FROM_ADDRESS` | section 4 |
| `GOOGLE_CLIENT_IDS` | section 5 |
| `FIREBASE_SERVICE_ACCOUNT_JSON` | section 6 |
| `APPLE_CLIENT_IDS`, `APPLE_TEAM_ID`, `APPLE_KEY_ID`, `APPLE_PRIVATE_KEY` | section 7 |

3. Les autres valeurs sont déjà fixées dans `render.yaml` : `APP_DEBUG=false`,
   `QUEUE_CONNECTION=database`, `SMS_ENABLED=false`, migrations, worker,
   planificateur et Reverb lancés par `start.sh`.
4. Vérifier après le déploiement : `https://<api>/up` répond 200 et
   `https://<api>/api/config` renvoie `"sms_available": false`.

Limites du plan gratuit : le service s'endort après 15 minutes sans requête et met
environ une minute à se réveiller ; UptimeRobot l'en empêche (section 12). Le disque
est effacé à chaque déploiement, d'où les fichiers sur Supabase Storage.

## 3. Premier compte super admin

Le shell n'est pas disponible sur le plan gratuit de Render : lancer le seeder dédié
depuis votre machine, contre la base Supabase. Il ne crée que ce compte (aucune
donnée de démonstration) :

```bash
cd backend
DB_CONNECTION=pgsql DB_URL='<DB_URL Supabase>' DB_SSLMODE=require APP_ENV=production \
SUPER_ADMIN_EMAIL='vous@domaine' SUPER_ADMIN_PASSWORD='<mot de passe fort>' SUPER_ADMIN_NAME='…' \
php artisan db:seed --class=SuperAdminSeeder --force
```

Relancé avec le même e-mail, il remplace le mot de passe. Ne jamais lancer
`db:seed` sans `--class` sur la production.

## 4. E-mails (Brevo)

1. Créer un compte Brevo (gratuit : 300 e-mails par jour).
2. **Senders, Domains & Dedicated IPs** : authentifier le domaine d'envoi (DKIM et
   DMARC à ajouter dans la zone DNS), ou au minimum valider l'adresse d'expédition.
3. **SMTP & API → API Keys** : créer une clé v3 → `BREVO_API_KEY`. L'adresse validée
   → `MAIL_FROM_ADDRESS`.
4. Tester « Mot de passe oublié » sur le web une fois l'API en ligne.

## 5. Google Sign-In (Google Cloud)

Les identifiants OAuth utilisés par l'app appartiennent au projet Google Cloud
**549011846244**, qui n'est pas le projet Firebase (930012463419). Tout ce qui suit
se fait dans **549011846244** : c'est le projet du client Web dont l'app demande
l'ID token.

1. **API et services → Écran de consentement OAuth** : type externe, champs
   d'application `openid`, `email` et `profile` seulement, puis **Publier
   l'application**. En mode « Test », seuls les comptes de test déclarés peuvent se
   connecter. Ces champs d'application de base ne demandent pas de validation par Google.
2. **Identifiants** : les clients **Web**
   (`549011846244-7csqkt0jb8ltrsn82aicmur9t16gcgjg…`) et **iOS**
   (`549011846244-nim8slhg25jfd2qk1fb9mfobdio4o2h8…`, bundle `com.bestbeedev.smartqueue`)
   existent déjà.
3. Créer un client **Android** par clé de signature, chacun avec le nom de package
   `com.bestbeedev.smartqueue` et une empreinte SHA-1 :
   - la clé EAS (APK de test et AAB envoyé au Play Store) : `eas credentials -p android`,
     profil `production`, ligne « SHA1 Fingerprint » ;
   - la clé de signature d'applications de Google Play (ce que les utilisateurs
     installent depuis le store) : Play Console → **Tester et publier → Configuration →
     Signature de l'application** → « Certificat de la clé de signature d'application » ;
   - en option, la clé des builds locaux, commune à tous les projets React Native
     (`android/app/debug.keystore`) : `5E:8F:16:06:2E:A3:CD:2C:4A:0D:54:78:76:BA:A6:F3:8C:AB:F6:25`.
   Sans la bonne empreinte, la connexion Google échoue sur Android (`DEVELOPER_ERROR`).
4. Sur Render : `GOOGLE_CLIENT_IDS=<client Web>,<client iOS>`, les deux ID complets
   séparés par une virgule. L'API refuse les jetons émis pour une autre application.
5. **Clé Maps** (`EXPO_PUBLIC_GOOGLE_MAPS_KEY`, cartes de l'app) : elle est forcément
   incluse dans l'app. La restreindre (**Identifiants → la clé → Restrictions**) aux
   applications Android `com.bestbeedev.smartqueue` avec les SHA-1 ci-dessus, et à
   l'API « Maps SDK for Android ».

## 6. Firebase (notifications push)

Projet existant : `gen-lang-client-0782997699`.

1. **Paramètres du projet → Général** : l'app Android `com.bestbeedev.smartqueue`
   existe ; ajouter une app **iOS** avec le même bundle, puis télécharger
   `GoogleService-Info.plist`. `google-services.json` est sur votre machine et
   n'est plus suivi par Git : il est encore dans l'historique du dépôt, voir les
   questions en fin de guide.
2. **Cloud Messaging** : vérifier que l'API Firebase Cloud Messaging (V1) est activée.
3. **Comptes de service → Générer une nouvelle clé privée** : le fichier JSON
   entier va dans `FIREBASE_SERVICE_ACCOUNT_JSON` sur Render.
4. **Cloud Messaging → Configuration de l'app Apple → Clé d'authentification APNs** :
   déposer la clé `.p8` APNs (section 7, étape 3) avec son Key ID et le Team ID.
   Sans elle, aucune notification n'arrive sur iPhone.
5. Fournir les deux fichiers aux builds sous forme de variables EAS de type fichier
   (section 9, étape 2). Le build n'active Firebase que si le fichier de la
   plateforme est présent ; sinon l'app reçoit un jeton Expo.
6. **Google Cloud du projet Firebase → Identifiants → clés API** : restreindre la
   clé « Android key » à l'app Android (package + SHA-1) et la clé « iOS key » au
   bundle iOS, aux API Firebase utilisées. Ces clés figurent dans les fichiers de
   configuration : elles sont publiques par nature, la restriction limite leur usage.

## 7. Apple Developer

1. **Identifiers → App ID** `com.bestbeedev.smartqueue` : cocher **Sign in with Apple**
   et **Push Notifications**. EAS crée l'App ID au premier build s'il n'existe pas ;
   vérifier ensuite que les deux cases sont cochées.
2. **Keys → +** « Sign in with Apple » (App ID principal : celui ci-dessus) :
   télécharger le `.p8` (une seule fois possible). Sur Render :
   `APPLE_KEY_ID` (identifiant de la clé), `APPLE_TEAM_ID` (Membership),
   `APPLE_PRIVATE_KEY` (contenu du `.p8`, sur une ligne avec des `\n` si besoin),
   `APPLE_CLIENT_IDS=com.bestbeedev.smartqueue`. Ces valeurs servent à vérifier
   les connexions et à révoquer l'accès Apple quand un usager supprime son compte.
3. **Keys → +** « Apple Push Notifications service (APNs) » : le `.p8` va dans
   Firebase (section 6, étape 4). Une même clé peut cumuler les deux services.
4. **Services → Sign in with Apple for Email Communication** : déclarer le domaine
   et l'adresse d'expédition Brevo (SPF exigé). Sans cela, les e-mails envoyés aux
   adresses relais `@privaterelay.appleid.com` (usagers qui masquent leur e-mail)
   sont refusés.

## 8. Site web (Vercel)

Variables du projet Vercel (voir `frontend/.env.example`), puis redéployer :

| Variable | Valeur |
|---|---|
| `VITE_API_BASE_URL` | URL de l'API, sans `/api` |
| `VITE_REVERB_APP_KEY` | même valeur que `REVERB_APP_KEY` sur Render |
| `VITE_REVERB_HOST` | hôte de l'API, par exemple `smartq-api.onrender.com` |
| `VITE_REVERB_PORT` / `VITE_REVERB_SCHEME` | `443` / `https` |
| `VITE_LEGAL_PUBLISHER` | nom de l'éditeur (vous ou votre société), affiché dans la politique de confidentialité |
| `VITE_CONTACT_EMAIL` | adresse de contact ; sans elle, les pages légales n'affichent aucun contact |

Pages publiques à déclarer dans les stores : `https://<site>/confidentialite` et
`https://<site>/suppression-compte`. Reporter ensuite l'URL du site dans
`FRONTEND_URL` et `CORS_ALLOWED_ORIGINS` sur Render.

## 9. Builds de l'application (EAS)

Profils de `eas.json` : `development` (APK client de développement), `preview`
(APK installable), `production` (AAB Play Store, build iOS App Store). L'URL de
l'API (`EXPO_PUBLIC_API_URL`) est fixée dans `eas.json` ; jamais `localhost`.

1. `npm i -g eas-cli`, puis `eas login`. Le projet est déjà lié (`extra.eas.projectId`).
2. Variables par environnement (expo.dev → projet → **Environment variables**, ou CLI),
   pour `development`, `preview` et `production` :

```bash
cd react-native/smartqueue
for env in development preview production; do
  eas env:create --environment $env --name GOOGLE_SERVICES_JSON --type file --value ./google-services.json --visibility secret
  eas env:create --environment $env --name GOOGLE_SERVICES_INFO_PLIST --type file --value ./GoogleService-Info.plist --visibility secret
  eas env:create --environment $env --name EXPO_PUBLIC_REVERB_APP_KEY --value '<REVERB_APP_KEY>' --visibility plaintext
  eas env:create --environment $env --name EXPO_PUBLIC_PRIVACY_URL --value 'https://<site>/confidentialite' --visibility plaintext
  eas env:create --environment $env --name EXPO_PUBLIC_SUPPORT_EMAIL --value '<contact>' --visibility plaintext
  eas env:create --environment $env --name EXPO_PUBLIC_GOOGLE_MAPS_KEY --value '<clé Maps restreinte>' --visibility sensitive
done
```

   Les variables `EXPO_PUBLIC_*` finissent dans l'app : n'y mettre que des valeurs
   publiques. Les secrets restent côté serveur.
3. Builds Android :
   - `eas build -p android --profile preview` : APK à installer pour les tests ;
   - `eas build -p android --profile production` : AAB pour le Play Store (numéro
     de version incrémenté par EAS) ;
   - `eas build -p android --profile development`, puis `npx expo start --dev-client`
     pour développer (Expo Go ne suffit plus : modules natifs Firebase, Google, Apple).
4. Builds iOS (sur les serveurs EAS, pas besoin de Mac) :
   `eas build -p ios --profile production`, puis `eas submit -p ios --latest`
   (TestFlight). EAS demande la connexion au compte Apple et gère certificats et
   profils. L'image EAS par défaut utilise Xcode 26 ; l'app vise iOS 15.1 au minimum
   (Expo SDK 54). Firebase iOS est en frameworks statiques (React Native Firebase 23,
   compatible SDK 54) : le premier build iOS n'a pas encore été testé, à surveiller.
   Au passage à Expo SDK 55 ou plus, prévoir React Native Firebase 27 (frameworks
   dynamiques, Swift Package Manager).
5. Build local (sans EAS) : `npx expo prebuild -p android`, puis
   `cd android && ./gradlew assembleRelease`. L'APK est signé avec la clé de debug :
   réservé aux tests, jamais au store. Le dossier `android/` est généré et ignoré par Git.
6. Textes des permissions (caméra, position au premier plan seulement, notifications) :
   déjà dans `app.json`. Les permissions Android non utilisées (surimpression,
   stockage, micro) sont retirées du manifeste.

## 10. Google Play Console

1. **Type et date de création du compte développeur** : un compte **personnel** créé
   après le 13 novembre 2023 doit faire tester l'app en **test fermé par au moins
   12 testeurs pendant 14 jours consécutifs** avant de pouvoir publier en production.
   Un compte d'organisation n'a pas cette obligation.
2. Créer l'application (gratuite, application et non jeu), langue par défaut français.
3. **Premier AAB à la main** : Tester et publier → **Test interne** → créer une version
   → déposer l'AAB du profil `production`. Ensuite `eas submit -p android --latest`
   publie un brouillon sur le test interne (`eas.json`), avec une clé de compte de
   service Google Play (Configuration → Accès à l'API) fournie à EAS.
4. Accepter la **signature d'application par Google Play**, puis reporter sa SHA-1
   dans Google Cloud (section 5, étape 3).
5. **Contenu de l'application** :
   - Règles de confidentialité : `https://<site>/confidentialite`.
   - Suppression des données : `https://<site>/suppression-compte` ; la suppression
     se fait aussi dans l'app (Profil → Informations personnelles).
   - Accès à l'application : fournir un compte usager de démonstration créé par
     l'inscription normale de l'app (e-mail + mot de passe), et décrire le parcours
     (scanner un QR code de service ou choisir un établissement).
   - Annonces : non. Classification du contenu : remplir le questionnaire IARC.
   - Public cible : adultes, à confirmer selon vos établissements.
6. **Sécurité des données**, selon `/confidentialite` :

| Type de données | Collectée | Partagée | Finalité | Facultative |
|---|---|---|---|---|
| Nom, adresse e-mail | oui | non (prestataires techniques exclus) | fonctionnement, gestion du compte | non |
| Numéro de téléphone | oui | non | fonctionnement | oui |
| Position précise et approximative | oui (au premier plan) | non | fonctionnement (établissements proches, temps de trajet) | oui |
| Identifiants utilisateur (identifiant de compte) | oui | non | gestion du compte | non |
| Identifiant de l'appareil (jeton de notification) | oui | non | fonctionnement (notifications) | oui |
| Interactions dans l'app (tickets, avis, favoris) | oui | non | fonctionnement, statistiques des établissements | non |
| Photos (photo de profil, adresse d'image) | oui | non | personnalisation | oui |
| Informations de santé | oui, recommandé (voir ci-dessous) | non | fonctionnement (passage prioritaire) | oui |

   Données chiffrées en transit : oui. Suppression possible : oui (in-app et web).
   L'écran agent permet de cocher « personne en situation de handicap » ou
   « enceinte » pour un passage prioritaire : c'est une information de santé au
   sens de Google. La déclarer est l'option la plus sûre.

7. Version cible : `targetSdkVersion 36` (Android 16), conforme à l'exigence actuelle de Google Play.

## 11. App Store Connect

1. **Apps → +** : nom SmartQ, bundle `com.bestbeedev.smartqueue`, SKU au choix.
2. **Confidentialité de l'app** (« étiquettes » de confidentialité) : URL
   `https://<site>/confidentialite` ; données **liées à l'utilisateur**, utilisées
   pour le fonctionnement de l'app, **aucun suivi publicitaire** :
   coordonnées (nom, e-mail, téléphone), localisation précise et approximative,
   identifiants (identifiant d'utilisateur, identifiant de l'appareil pour les
   notifications), contenu utilisateur (avis, photo de profil), santé (motif de
   passage prioritaire, voir section 10). Aucun SDK d'analyse ou de rapport de plantage n'est intégré à l'app.
3. **Informations pour la vérification** : compte de démonstration (comme pour Google),
   coordonnées de contact et une note expliquant le scan d'un QR code. Sign in with
   Apple est présent puisque la connexion Google est proposée (règle 4.8).
4. **Captures d'écran** : iPhone 6,9 pouces. `supportsTablet` vaut `true` dans
   `app.json` : des captures iPad 13 pouces sont donc aussi exigées (ou passer
   `supportsTablet` à `false` avant le premier envoi).
5. **TestFlight** : après `eas submit -p ios`, ajouter les testeurs internes, puis un
   groupe externe (vérification rapide d'Apple pour la bêta).
6. Chiffrement : `ITSAppUsesNonExemptEncryption=false` déjà déclaré (HTTPS seulement).

## 12. UptimeRobot (anti-veille et alerte)

1. Créer un moniteur **HTTP(s)** sur `https://<api>/up`, intervalle **5 minutes**
   (plan gratuit).
2. Ajouter une alerte e-mail. Le service reste ainsi éveillé : les 750 heures
   gratuites par mois de Render couvrent un service allumé en continu.

## 13. Sauvegardes

1. GitHub → dépôt → **Settings → Secrets and variables → Actions** :
   `SUPABASE_DB_URL` (URL Session pooler) et `BACKUP_PASSPHRASE` (au moins 32 caractères,
   conservée aussi hors de GitHub : sans elle, les sauvegardes sont illisibles).
2. Le workflow `db-backup.yml` tourne chaque nuit à 02:30 UTC (03:30 au Bénin) et
   garde chaque sauvegarde 30 jours (onglet Actions → l'exécution → Artifacts). Le
   lancer une fois à la main (**Run workflow**) pour vérifier.
3. Restauration, toujours dans une base **vide** (nouveau projet Supabase) :
   `TARGET_DB_URL='…' BACKUP_PASSPHRASE='…' scripts/db-restore.sh fichier.dump.gpg`,
   puis redéployer l'API. Faire un essai de restauration avant l'ouverture de la bêta.

## 14. Reprise des données de l'ancienne production (Railway)

Seulement si la base Railway existe encore : avant la première mise en service,
`DB_URL='<URL Railway>' BACKUP_PASSPHRASE='…' scripts/db-backup.sh`, puis restaurer
ce fichier dans la base Supabase **vide** (section 13, étape 3) et déployer l'API :
les migrations manquantes s'appliquent au démarrage. Les codes QR existants restent
valides (les anciens `vqs://` sont toujours lus ; ils sont redessinés en `smartq://`
sans changer leur jeton).

## 15. Vérifications après la mise en ligne

- [ ] `/up` répond 200 ; `/api/config` renvoie `sms_available: false`.
- [ ] Le web se connecte (pas d'erreur CORS) et le temps réel fonctionne (sinon rafraîchissement automatique toutes les 10 à 15 s).
- [ ] Inscription, connexion par e-mail, mot de passe oublié (e-mail reçu).
- [ ] Connexion Google sur Android (APK `preview`) et sur iPhone (TestFlight) ; connexion Apple sur iPhone.
- [ ] Scan d'un QR code `smartq://service/…`, ticket créé, pas de doublon le même jour.
- [ ] Appel du ticket depuis le dashboard : notification reçue app fermée, app en arrière-plan et app ouverte.
- [ ] Ticket créé par un agent pour une personne sans smartphone, appelé puis clôturé.
- [ ] Suppression d'un compte de test depuis l'app et depuis le web.
- [ ] Sauvegarde nocturne présente le lendemain.

## Questions encore ouvertes

1. **Identifiant de l'app** : garder `com.bestbeedev.smartqueue` ou en choisir un autre, avant le premier build.
2. **Compte Play** : type (personnel ou organisation) et date de création (règle des 12 testeurs).
3. **Base Railway** : existe-t-elle encore (section 14) ?
4. **`google-services.json`** : le fichier n'est plus suivi, mais il reste dans l'historique Git.
   Si le dépôt est ou devient public, réécrire l'historique ou, plus simplement,
   restreindre les clés (section 6, étape 6).
5. **Domaine d'envoi des e-mails** (Brevo et adresses relais Apple).
6. **URL définitive de l'API** : `smartq-api.onrender.com` est la valeur par défaut du mobile et du web.
7. **Éditeur et contact** affichés dans la politique de confidentialité.
