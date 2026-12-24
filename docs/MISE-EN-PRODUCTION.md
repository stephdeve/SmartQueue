# Mise en production de SmartQ (bêta publique)

Ce guide liste, dans l'ordre, les actions à faire à la main dans chaque console :
le code ne peut pas les faire à votre place. Aucun secret ne va dans Git : chaque
valeur sensible se saisit dans la console concernée (Render, EAS, Vercel, GitHub).

| Élément | Où | Fichier de référence |
|---|---|---|
| API Laravel 13, worker, planificateur, WebSocket (Reverb) | Render, un seul service web gratuit, Docker, Francfort | `render.yaml`, `backend/Dockerfile`, `backend/docker/start.sh`, `backend/docker/supervisord.conf` |
| Base PostgreSQL | Supabase (Session pooler) | `backend/.env.example` |
| Fichiers (sons d'alerte, exports) | Supabase Storage, API S3 | `render.yaml` |
| Site web (dashboards, pages légales) | Vercel | `frontend/.env.example`, `frontend/vercel.json` |
| Application mobile | EAS Build (APK / AAB / iOS) | `react-native/smartqueue/eas.json`, `app.json`, `app.config.js` |
| Connexion Google | Firebase Authentication, projet `smartqueue-919a1` (plan Spark gratuit) | `backend/app/Services/FirebaseAuthService.php`, `src/hooks/useGoogleAuth.ts` |
| Notifications push | Firebase Cloud Messaging (HTTP v1), APNs via Firebase | `backend/app/Jobs/SendPushNotification.php` |
| Carte de l'app | MapLibre et les tuiles OpenFreeMap (OpenStreetMap) : sans clé ni facturation | `src/components/map/SmartMap.tsx` |
| E-mails (mot de passe oublié) | Votre adresse Gmail, par l'API Gmail en HTTPS (le SMTP est bloqué sur Render gratuit) | `render.yaml`, `backend/app/Mail/Transport/GmailApiTransport.php` |
| Surveillance et anti-veille | UptimeRobot sur `/up` | |
| Sauvegardes | GitHub Actions, `pg_dump` chiffré, chaque nuit | `.github/workflows/db-backup.yml`, `scripts/db-*.sh` |

Ordre conseillé : 1 → 4 (serveur), 5 → 7 (Firebase, Apple), 8 (web),
9 (builds), puis 10 et 11 (stores). Les sections 12 et 13 se font dès que l'API tourne.

> **Identifiant de l'app** : `com.stephdeve.smartq`, pour Android et iOS (validé le
> 23 décembre 2026). Il ne pourra plus changer une fois l'app publiée. Firebase, les
> clients OAuth, l'App ID Apple et `APPLE_CLIENT_IDS` utilisent tous cet identifiant,
> et non plus l'ancien `com.bestbeedev.smartqueue`.
>
> **Comptes** : Firebase et la connexion Google passent par votre projet Firebase
> `smartqueue-919a1`. Les anciens projets (Google Cloud `549011846244`, Firebase
> `gen-lang-client-0782997699`) ne servent plus. Le projet EAS `98fefa8b-…` date
> d'avant cette version et a pu être créé avec un autre compte que le vôtre : la
> section 9 dit quoi faire dans ce cas.
>
> **Départ à neuf** : l'ancienne production (Railway) est abandonnée, rien n'en est
> repris. La base Supabase part vide, et les QR codes imprimés avant la bêta ne
> fonctionnent plus : chaque établissement réimprime les siens depuis son dashboard.

---

## 1. Supabase (base de données et stockage)

1. Projet existant, région **West EU (Ireland)**, `eu-west-1`. Render n'a pas de
   région en Irlande : l'API est à Francfort, la plus proche (environ 20 à 30 ms par
   aller-retour avec la base). Noter le mot de passe de la base.
2. **Connect → Session pooler** : copier l'URL
   `postgresql://postgres.<ref>:<mot de passe>@aws-0-<région>.pooler.supabase.com:5432/postgres`
   (encoder les caractères spéciaux du mot de passe, par exemple `@` → `%40`).
   C'est `DB_URL` sur Render. Ne pas prendre la connexion directe : elle est en IPv6, que Render ne joint pas.
3. **Storage** : créer le bucket `smartq-public`, en **Public** (sons d'alerte des
   services). Aucun bucket privé n'est nécessaire : aucun fichier privé n'est stocké.
4. **Storage → Settings → S3 Connection** : créer une clé d'accès.
   Valeurs pour Render : `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`,
   `AWS_ENDPOINT` = `https://<ref>.storage.supabase.co/storage/v1/s3`,
   `AWS_URL` = `https://<ref>.supabase.co/storage/v1/object/public/smartq-public`.
5. Rien à créer à la main dans la base : les migrations tournent au démarrage de
   l'API et activent la sécurité au niveau des lignes (RLS) sur chaque table, ce qui
   ferme l'API REST publique de Supabase. Ne jamais lancer `migrate:fresh`,
   `db:wipe` ni `db:seed` sur cette base.

## 2. Render (API)

Fonctionnement détaillé (démarrage, arrêt, worker, planificateur, temps réel, limites
du plan gratuit) : [DEPLOIEMENT-RENDER.md](DEPLOIEMENT-RENDER.md). Chaque variable :
[VARIABLES-ENVIRONNEMENT-RENDER.md](VARIABLES-ENVIRONNEMENT-RENDER.md).

1. **New → Blueprint**, choisir le dépôt : Render lit `render.yaml`. Le service suit
   la branche `main` : fusionner `release/beta` dans `main` pour déployer.
2. Render demande les valeurs marquées `sync: false` :

| Variable | Valeur |
|---|---|
| `APP_KEY` | sortie de `php artisan key:generate --show` (en local, dans `backend/`) |
| `APP_URL` | `https://smartq-api-bj-6x1k.onrender.com` (voir l'étape 5) |
| `FRONTEND_URL` | URL du site web (liens des e-mails) |
| `CORS_ALLOWED_ORIGINS` | URL du site web, sans `/` final ; plusieurs séparées par des virgules. Vide en production : seul `FRONTEND_URL` est admis, jamais `*` |
| `DB_URL` | section 1, étape 2 |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | trois chaînes aléatoires, par exemple `openssl rand -hex 16`. La **clé** (pas le secret) se reporte sur le web et le mobile |
| `AWS_*` | section 1, étape 4 |
| `GMAIL_CLIENT_ID`, `GMAIL_CLIENT_SECRET`, `GMAIL_REFRESH_TOKEN`, `MAIL_FROM_ADDRESS` | section 4 |
| `FIREBASE_SERVICE_ACCOUNT_JSON` | section 5, étape 6 |
| `GOOGLE_CLIENT_IDS` | laisser vide (section 5, étape 6) |
| `APPLE_CLIENT_IDS`, `APPLE_TEAM_ID`, `APPLE_KEY_ID`, `APPLE_PRIVATE_KEY` | section 7 |

3. Les autres valeurs sont déjà fixées dans `render.yaml` : `APP_DEBUG=false`,
   `QUEUE_CONNECTION=database`, `SMS_ENABLED=false`. Au démarrage, `start.sh`
   construit les caches et lance les migrations, puis supervisord lance et surveille
   Apache, le worker, le planificateur et Reverb.
4. Vérifier après le déploiement : `https://<api>/up` répond 200 et
   `https://<api>/api/config` renvoie `"sms_available": false`.
5. **Adresse de l'API** : `https://smartq-api-bj-6x1k.onrender.com`, inscrite dans l'app
   (`eas.json`, `src/config/server.ts`) et dans l'exemple du site. Le service s'appelle
   `smartq-api-bj-6x1k` : le CLI de Render a ajouté le suffixe à la création. La
   synchronisation du Blueprint est en pause : son plan propose de créer un second
   service (`smartq-api-bj-6x1k-6x1k`), même avec le nom exact dans `render.yaml`.
   Ne jamais approuver un plan qui contient `CreateService` (voir DEPLOIEMENT-RENDER.md,
   section 4). Si
   l'adresse change un jour, la reporter dans `APP_URL`, dans `EXPO_PUBLIC_API_URL`
   (`eas.json`), dans `src/config/server.ts` et dans `VITE_API_BASE_URL` /
   `VITE_REVERB_HOST` (Vercel).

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

## 4. E-mails (Gmail)

L'API envoie les e-mails (lien « mot de passe oublié ») depuis votre adresse Gmail,
par l'API Gmail en HTTPS. Il n'y a pas de domaine à acheter, et le message part des
serveurs de Google, ce qui le fait arriver en boîte de réception. Brevo, lui,
remplacerait un expéditeur `@gmail.com` par une adresse à lui.

1. **Google Cloud** : créer un projet dédié, par exemple « SmartQ Mail », distinct de
   celui de la connexion Google : l'écran de consentement de la connexion garde ainsi
   ses seuls champs de base. **API et services → Bibliothèque** : activer **Gmail API**.
2. **Écran de consentement OAuth** (Google Auth Platform) : type **Externe**, votre
   adresse Gmail comme contact, puis **Audience → Publier l'application** (statut
   « En production »). En mode « Test », le jeton expire au bout de 7 jours. Inutile
   de faire valider l'app par Google : vous êtes le seul à l'autoriser. À l'étape 4,
   l'écran « Google n'a pas validé cette application » se passe par **Paramètres
   avancés → Continuer**.
3. **Clients → Créer un client** : type **Application Web**, URI de redirection
   autorisé `https://developers.google.com/oauthplayground`. L'ID va dans
   `GMAIL_CLIENT_ID` et le secret dans `GMAIL_CLIENT_SECRET` (Render).
4. **Jeton d'actualisation**, avec [OAuth 2.0 Playground](https://developers.google.com/oauthplayground) :
   - roue dentée : cocher **Use your own OAuth credentials** et coller l'ID et le
     secret de l'étape 3 (avec les identifiants du Playground, le jeton serait
     révoqué au bout de 24 heures) ;
   - étape 1 : saisir le champ d'application `https://www.googleapis.com/auth/gmail.send`,
     **Authorize APIs**, se connecter avec l'adresse Gmail d'envoi et autoriser ;
   - étape 2 : **Exchange authorization code for tokens**, puis copier le
     **Refresh token** dans `GMAIL_REFRESH_TOKEN` (Render).
5. Sur Render, `MAIL_MAILER=gmail` est déjà dans `render.yaml`. `MAIL_FROM_ADDRESS`
   doit être la même adresse Gmail, sinon Gmail la remplace.
6. Tester « Mot de passe oublié » une fois l'API en ligne. En cas d'échec, la page
   Paramètres du super admin et les journaux Render donnent la cause ; `invalid_grant`
   signifie qu'il faut refaire l'étape 4.

Le jeton est révoqué si vous changez le mot de passe de ce compte Google ou si vous
retirez l'accès (Compte Google → Sécurité → Applications tierces) : refaire alors
l'étape 4. Gmail limite le nombre d'envois par jour, une marge large pour des
réinitialisations de mot de passe. Avec un domaine à vous, l'autre choix est
`MAIL_MAILER=brevo` et `BREVO_API_KEY`.

## 5. Firebase : apps et connexion Google

Projet : **`smartqueue-919a1`** (console Firebase, plan Spark gratuit). L'app ouvre
la fenêtre Google, Firebase Authentication crée ou retrouve le compte (visible dans
**Authentication → Utilisateurs**), puis l'API vérifie le jeton Firebase et ouvre la
session SmartQ. Aucune clé ni aucun secret n'est dans l'app.

1. **Authentication → Méthode de connexion** : Google est activé (déjà fait). Ne pas
   activer le téléphone (payant) et ne pas passer à Identity Platform : inutile ici.
2. **Paramètres du projet → Général → Ajouter une application → Android** : nom de
   package `com.stephdeve.smartq`, puis une empreinte **SHA-1** par clé de signature
   (**Ajouter une empreinte**) :
   - la clé EAS (APK de test et AAB envoyé au Play Store) : `eas credentials -p android`,
     profil `production`, ligne « SHA1 Fingerprint » ;
   - la clé de signature d'applications de Google Play (ce que les utilisateurs
     installent depuis le store) : Play Console → **Tester et publier → Configuration →
     Signature de l'application** → « Certificat de la clé de signature d'application » ;
   - en option, la clé des builds locaux, commune à tous les projets React Native
     (`android/app/debug.keystore`) : `5E:8F:16:06:2E:A3:CD:2C:4A:0D:54:78:76:BA:A6:F3:8C:AB:F6:25`.

   Firebase crée pour chaque empreinte le client OAuth Android correspondant. Sans la
   bonne empreinte, la connexion Google échoue sur Android (`DEVELOPER_ERROR`). Une
   empreinte ajoutée plus tard sert tout de suite, sans nouveau build.
3. **Ajouter une application → iOS** : bundle `com.stephdeve.smartq`.
4. Télécharger `google-services.json` et `GoogleService-Info.plist` dans
   `react-native/smartqueue/`. Git ignore ces deux fichiers. L'app y lit au build
   l'ID du client Web (dans `google-services.json`) et celui du client iOS
   (`CLIENT_ID` du `.plist`, qui donne aussi le schéma d'URL iOS) : aucune variable
   `EXPO_PUBLIC_GOOGLE_*` à créer. Prendre un `.plist` téléchargé après l'activation
   de Google (étape 1), sinon il n'a pas de `CLIENT_ID`. Le `google-services.json`
   présent sur votre machine vient de l'ancien projet et de l'ancien package : un build
   qui l'utilise échoue (« No matching client found for package name »).
5. **Google Cloud** (`console.cloud.google.com`, projet `smartqueue-919a1`) →
   **Google Auth Platform** (ou **API et services → Écran de consentement OAuth**) :
   nom « SmartQ », adresse d'assistance, lien `https://smartq.cunafrik.com/confidentialite`, type
   externe, puis statut de publication **En production**. En mode « Test », seuls les
   comptes de test déclarés peuvent se connecter. Les champs d'application demandés
   (`openid`, `email`, `profile`) ne demandent pas de validation par Google.
6. **Paramètres du projet → Comptes de service → Générer une nouvelle clé privée** :
   le fichier JSON entier va dans `FIREBASE_SERVICE_ACCOUNT_JSON` sur Render. L'API
   s'en sert pour trois choses : envoyer les notifications, reconnaître les jetons de
   connexion de ce projet (elle y lit son identifiant) et supprimer le compte Firebase
   d'un usager qui supprime son compte SmartQ.
   - `FIREBASE_PROJECT_ID` reste facultatif : il ne sert que sans ce fichier.
   - `GOOGLE_CLIENT_IDS` reste vide. Il ne sert qu'aux builds sans Firebase
     (ancienne connexion Google, vérifiée sans Firebase), et aucun n'est publié.

## 6. Firebase : notifications push

Même projet `smartqueue-919a1`.

1. **Cloud Messaging** : vérifier que l'API Firebase Cloud Messaging (V1) est activée.
2. **Cloud Messaging → Configuration de l'app Apple → Clé d'authentification APNs** :
   déposer la clé `.p8` APNs (section 7, étape 3) avec son Key ID et le Team ID.
   Sans elle, aucune notification n'arrive sur iPhone.
3. Fournir les deux fichiers de la section 5, étape 4, aux builds sous forme de
   variables EAS de type fichier (section 9, étape 2). Le build n'active Firebase que
   si le fichier de la plateforme est présent ; sinon l'app reçoit un jeton Expo et la
   connexion Google passe par l'ancienne vérification (`GOOGLE_CLIENT_IDS`).
4. **Google Cloud du projet → API et services → Identifiants → Clés API** : restreindre
   les clés créées par Firebase.
   - Clé « Android key » : **Restrictions relatives aux applications → Applications
     Android**, avec `com.stephdeve.smartq` et les SHA-1 de la section 5, étape 2.
   - Clé « iOS key » : **Applications iOS**, avec le bundle `com.stephdeve.smartq`.
   - **Restrictions relatives aux API** : n'en ajouter aucune. Si une liste est déjà
     cochée, elle doit garder Identity Toolkit API et Token Service API (connexion
     Google), Firebase Installations API et FCM Registration API (jeton de
     notification).

   Ces clés figurent forcément dans les fichiers de configuration et dans l'app :
   elles sont publiques par nature, et la restriction limite leur usage à votre
   app. Vérifier ensuite qu'une notification arrive (section 14).

## 7. Apple Developer

1. **Identifiers → App ID** `com.stephdeve.smartq` : cocher **Sign in with Apple**
   et **Push Notifications**. EAS crée l'App ID au premier build s'il n'existe pas ;
   vérifier ensuite que les deux cases sont cochées.
2. **Keys → +** « Sign in with Apple » (App ID principal : celui ci-dessus) :
   télécharger le `.p8` (une seule fois possible). Sur Render :
   `APPLE_KEY_ID` (identifiant de la clé), `APPLE_TEAM_ID` (Membership),
   `APPLE_PRIVATE_KEY` (contenu du `.p8`, sur une ligne avec des `\n` si besoin),
   `APPLE_CLIENT_IDS=com.stephdeve.smartq`. Ces valeurs servent à vérifier
   les connexions et à révoquer l'accès Apple quand un usager supprime son compte.
3. **Keys → +** « Apple Push Notifications service (APNs) » : le `.p8` va dans
   Firebase (section 6, étape 2). Une même clé peut cumuler les deux services.
4. **Services → Sign in with Apple for Email Communication → Email Sources** :
   déclarer l'adresse Gmail d'envoi (`MAIL_FROM_ADDRESS`) sous « Email Addresses ».
   Les e-mails partent des serveurs de Google, ce qui passe le contrôle SPF d'Apple.
   Sans cette déclaration, les e-mails envoyés aux adresses relais
   `@privaterelay.appleid.com` (usagers qui masquent leur e-mail) sont refusés.

## 8. Site web (Vercel)

Site : **https://smartq.cunafrik.com**. C'est le projet Vercel `smartq` de votre compte
(également `smartq-xi.vercel.app`), avec le dossier racine `frontend`, l'installation
`npm ci` et la sortie `dist`. Le domaine passe par un enregistrement `CNAME smartq` dans
la zone DNS de `cunafrik.com` chez Hostinger, vers la cible indiquée par Vercel
(projet → **Domains**).

Le projet n'est pas encore relié à GitHub. Pour qu'un push sur `main` redéploie le
site, installer l'application Vercel sur GitHub (github.com/apps/vercel, accès au
dépôt `SmartQueue`), puis projet → **Settings** → **Git** → **Connect**. En attendant,
déployer depuis un poste avec `npx vercel deploy --prod`.

Variables du projet Vercel (voir `frontend/.env.example`), puis redéployer :

| Variable | Valeur |
|---|---|
| `VITE_API_BASE_URL` | URL de l'API, sans `/api` |
| `VITE_REVERB_APP_KEY` | même valeur que `REVERB_APP_KEY` sur Render |
| `VITE_REVERB_HOST` | hôte de l'API, par exemple `smartq-api-bj-6x1k.onrender.com` |
| `VITE_REVERB_PORT` / `VITE_REVERB_SCHEME` | `443` / `https` |
| `VITE_LEGAL_PUBLISHER` | votre nom (éditeur de SmartQ), affiché dans la politique de confidentialité |
| `VITE_CONTACT_EMAIL` | votre adresse Gmail de contact ; sans elle, les pages légales n'affichent aucun contact |

Ces deux valeurs restent hors de Git : le dépôt est public, et des robots y
ramassent les adresses e-mail. Elles n'apparaissent que sur les pages du site.

Pages publiques à déclarer dans les stores : `https://smartq.cunafrik.com/confidentialite`
et `https://smartq.cunafrik.com/suppression-compte`. Sur Render, `FRONTEND_URL` vaut
`https://smartq.cunafrik.com`, et `CORS_ALLOWED_ORIGINS` admet ce domaine et
`https://smartq-xi.vercel.app`. Si l'adresse du site change, la reporter dans ces deux
variables.

## 9. Builds de l'application (EAS)

Profils de `eas.json` : `development` (APK client de développement), `preview`
(APK installable), `production` (AAB Play Store, build iOS App Store). L'URL de
l'API (`EXPO_PUBLIC_API_URL`) est fixée dans `eas.json` ; jamais `localhost`.

1. `npx eas-cli login` avec votre compte Expo (`stephdev17`). Le projet EAS est
   `@stephdev17/smartqueue` (`extra.eas.projectId` et `owner` dans `app.json`). Il
   remplace l'ancien projet `98fefa8b…`, créé avec un autre compte et inaccessible
   au vôtre. Pour le recréer un jour : retirer `projectId` d'`app.json`, lancer
   `eas init`, puis committer le nouvel identifiant.
2. Variables par environnement (expo.dev → projet → **Environment variables**, ou CLI),
   pour `development`, `preview` et `production` :

```bash
cd react-native/smartqueue
for env in development preview production; do
  eas env:create --environment $env --name GOOGLE_SERVICES_JSON --type file --value ./google-services.json --visibility secret
  eas env:create --environment $env --name GOOGLE_SERVICES_INFO_PLIST --type file --value ./GoogleService-Info.plist --visibility secret
  eas env:create --environment $env --name EXPO_PUBLIC_REVERB_APP_KEY --value '<REVERB_APP_KEY>' --visibility plaintext
  eas env:create --environment $env --name EXPO_PUBLIC_PRIVACY_URL --value 'https://smartq.cunafrik.com/confidentialite' --visibility plaintext
  eas env:create --environment $env --name EXPO_PUBLIC_SUPPORT_EMAIL --value '<votre adresse Gmail de contact>' --visibility plaintext
done
```

   Les deux fichiers Firebase sont ceux du projet `smartqueue-919a1` (section 5,
   étape 4) ; les ID des clients Google en sont lus au build. La carte (MapLibre,
   tuiles OpenFreeMap) ne demande aucune clé.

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
   `cd android && ./gradlew assembleRelease`. Pour un build sans Firebase, faire
   précéder les deux commandes de `GOOGLE_SERVICES_JSON=/aucun GOOGLE_SERVICES_INFO_PLIST=/aucun`. L'APK est signé avec la clé de debug :
   réservé aux tests, jamais au store. Le dossier `android/` est généré et ignoré par Git.
6. Textes des permissions (caméra, position au premier plan seulement, notifications) :
   déjà dans `app.json`. Les permissions Android non utilisées (surimpression,
   stockage, micro) sont retirées du manifeste.

## 10. Google Play Console

1. **Compte d'organisation**, créé vers octobre 2026 : la règle du test fermé
   (12 testeurs pendant 14 jours) ne s'applique qu'aux comptes **personnels** créés
   après le 13 novembre 2023. L'app peut donc passer en production dès que Google a
   validé la version.
2. Créer l'application (gratuite, application et non jeu), langue par défaut français.
3. **Premier AAB à la main** : Tester et publier → **Test interne** → créer une version
   → déposer l'AAB du profil `production`. Ensuite `eas submit -p android --latest`
   publie un brouillon sur le test interne (`eas.json`), avec une clé de compte de
   service Google Play (Configuration → Accès à l'API) fournie à EAS.
   Pour la **bêta publique**, promouvoir ensuite la version vers **Test ouvert** :
   n'importe qui la rejoint depuis la fiche Play, sans liste de testeurs. La version
   passe en **Production** quand la bêta est concluante.
4. Accepter la **signature d'application par Google Play**, puis ajouter sa SHA-1
   à l'app Android de Firebase (section 5, étape 2).
5. **Contenu de l'application** :
   - Règles de confidentialité : `https://smartq.cunafrik.com/confidentialite`.
   - Suppression des données : `https://smartq.cunafrik.com/suppression-compte` ; la suppression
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

1. **Apps → +** : nom SmartQ, bundle `com.stephdeve.smartq`, SKU au choix.
2. **Confidentialité de l'app** (« étiquettes » de confidentialité) : URL
   `https://smartq.cunafrik.com/confidentialite` ; données **liées à l'utilisateur**, utilisées
   pour le fonctionnement de l'app, **aucun suivi publicitaire** :
   coordonnées (nom, e-mail, téléphone), localisation précise et approximative,
   identifiants (identifiant d'utilisateur, identifiant de l'appareil pour les
   notifications), contenu utilisateur (avis, photo de profil), santé (motif de
   passage prioritaire, voir section 10). Aucun SDK d'analyse ou de rapport de plantage n'est intégré à l'app.
3. **Informations pour la vérification** : compte de démonstration (comme pour Google),
   coordonnées de contact et une note expliquant le scan d'un QR code. Sign in with
   Apple est présent puisque la connexion Google est proposée (règle 4.8).
4. **Captures d'écran** : iPhone 6,9 pouces seulement. L'app est réservée à l'iPhone
   (`supportsTablet: false` dans `app.json`) : sur iPad, elle s'ouvre en mode iPhone
   agrandi, et Apple ne demande ni captures iPad ni test sur iPad.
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

## 14. Vérifications après la mise en ligne

- [ ] `/up` répond 200 ; `/api/config` renvoie `sms_available: false`.
- [ ] Le web se connecte (pas d'erreur CORS) et le temps réel fonctionne (sinon rafraîchissement automatique toutes les 10 à 15 s).
- [ ] Inscription, connexion par e-mail, mot de passe oublié (e-mail reçu en boîte de réception, envoyé par votre adresse Gmail).
- [ ] Connexion Google sur Android (APK `preview`) et sur iPhone (TestFlight) ; connexion Apple sur iPhone.
- [ ] Scan d'un QR code `smartq://service/…`, ticket créé, pas de doublon le même jour.
- [ ] Appel du ticket depuis le dashboard : notification reçue app fermée, app en arrière-plan et app ouverte.
- [ ] Ticket créé par un agent pour une personne sans smartphone, appelé puis clôturé.
- [ ] Suppression d'un compte de test depuis l'app et depuis le web.
- [ ] Sauvegarde nocturne présente le lendemain.

## Décisions (23 décembre 2026)

1. **Identifiant de l'app** : `com.stephdeve.smartq` (Android et iOS).
2. **Compte Play** : organisation, donc pas de test fermé obligatoire ; bêta publique
   en test ouvert (section 10).
3. **Railway** : abandonné, sans reprise de données. La production repart de zéro
   sur Render et Supabase ; `Procfile`, `nixpacks.toml` et `railpack-plan.json` sont retirés.
4. **`google-services.json` dans l'historique Git** : pas de réécriture de
   l'historique. Le dépôt est public, et le fichier a pu être cloné,
   forké ou mis en cache : réécrire l'historique (et forcer la mise à jour de tous les
   clones) ne le retirerait pas de ces copies. Ce fichier ne contient pas de secret au
   sens de Google : l'identifiant du projet et une clé d'API destinée à figurer dans
   l'app. Il vient de l'ancien projet `gen-lang-client-0782997699`, qui ne sert plus :
   si vous y avez accès, supprimer sa clé « Android key » (ou le projet) suffit. Les
   fichiers du projet `smartqueue-919a1` n'entrent pas dans Git, et leurs clés sont
   restreintes (section 6, étape 4).
5. **E-mails** : expédiés depuis votre adresse Gmail par l'API Gmail (section 4).
6. **URL de l'API** : `https://smartq-api-bj-6x1k.onrender.com`.
7. **Éditeur et contact des pages légales** : votre nom et votre adresse Gmail, dans
   les variables Vercel (section 8).

### 24 décembre 2026

8. **Connexion Google** : par Firebase Authentication, dans votre projet
   `smartqueue-919a1` (section 5). Les comptes apparaissent dans la console Firebase ;
   l'API vérifie le jeton Firebase, retrouve l'usager (identifiant Firebase, puis
   identifiant Google, puis e-mail) et ne lit jamais de rôle envoyé par l'app.
9. **Carte** : MapLibre avec les tuiles gratuites d'OpenFreeMap (données
   OpenStreetMap) au lieu de Google Maps. Google Maps demande une clé liée à un compte
   de facturation, et l'app plantait sur Android sans elle. Le bouton « i » de la
   carte affiche l'attribution OpenStreetMap, exigée par la licence.
10. **Adresse de l'API** : `smartq-api.onrender.com` appartient à un autre compte
    Render ; l'app l'aurait appelé avec les mots de passe des usagers. Le service
    s'appelle `smartq-api-bj-6x1k` (`https://smartq-api-bj-6x1k.onrender.com`).
11. **Render** : un espace de travail réservé à SmartQ, pour que ses 750 heures
    gratuites par mois ne soient pas partagées avec d'autres services. L'ancien
    service « SmartQueue » (Oregon, jamais démarré, sans données) est supprimé.
12. **Régions** : base Supabase en Irlande (`eu-west-1`), API à Francfort, la région
    Render la plus proche.
13. **Site web** : `smartqueue-app.vercel.app` n'est pas dans votre compte Vercel et
    appelait encore l'ancienne API Railway. Le site est déployé dans un nouveau projet
    Vercel de votre compte (`smartq`), sous `https://smartq.cunafrik.com`.
14. **iPhone seulement** : `supportsTablet: false`. Une version iPad demanderait des
    captures iPad 13 pouces et une revue sur iPad, pour des écrans pensés pour le
    téléphone.
