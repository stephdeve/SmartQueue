/* global __dirname */
const fs = require('fs');
const path = require('path');
const { withAndroidManifest } = require('expo/config-plugins');

// Chemin du fichier Firebase Android (google-services.json).
// Requis pour que FCM s'initialise dans le build natif : sans lui,
// getExpoPushTokenAsync / getDevicePushTokenAsync échoue avec
// "Default FirebaseApp is not initialized".
// Surchageable via la variable d'env GOOGLE_SERVICES_JSON (utile sur EAS).
const androidGoogleServices =
  process.env.GOOGLE_SERVICES_JSON || './google-services.json';
const iosGoogleServices =
  process.env.GOOGLE_SERVICES_INFO_PLIST || './GoogleService-Info.plist';

const hasAndroidFirebase = fs.existsSync(
  path.resolve(__dirname, androidGoogleServices),
);
const hasIosFirebase = fs.existsSync(
  path.resolve(__dirname, iosGoogleServices),
);

// Firebase (@react-native-firebase) n'est branché que si le fichier de la
// plateforme construite est fourni : son plugin arrête le prebuild sinon. Sans
// lui, l'app retombe sur le jeton push Expo (src/hooks/useNotifications.ts).
// EAS_BUILD_PLATFORM est défini par EAS Build ; en local, un fichier suffit.
const buildPlatform = process.env.EAS_BUILD_PLATFORM;
const firebaseEnabled =
  buildPlatform === 'ios'
    ? hasIosFirebase
    : buildPlatform === 'android'
      ? hasAndroidFirebase
      : hasAndroidFirebase || hasIosFirebase;

// Connexion Google : identifiants OAuth publics (pas des secrets), créés par
// Firebase quand le fournisseur Google est activé dans Authentication. Le client
// Web est dans google-services.json (client_type 3), le client iOS dans
// GoogleService-Info.plist (CLIENT_ID). L'ID token Google doit avoir pour
// audience le client Web du projet Firebase, sinon Firebase le refuse.
// Une variable EXPO_PUBLIC_GOOGLE_* garde la priorité ; les dernières valeurs
// sont celles de l'ancien projet, pour un build sans fichier Firebase.
function readFirebaseFile(file) {
  try {
    return fs.readFileSync(path.resolve(__dirname, file), 'utf8');
  } catch {
    return null;
  }
}

function webClientIdFromGoogleServices() {
  const raw = hasAndroidFirebase ? readFirebaseFile(androidGoogleServices) : null;
  if (!raw) return null;
  try {
    for (const client of JSON.parse(raw).client || []) {
      const candidates = [
        ...(client.oauth_client || []),
        ...(client.services?.appinvite_service?.other_platform_oauth_client || []),
      ];
      const web = candidates.find((c) => c.client_type === 3 && c.client_id);
      if (web) return web.client_id;
    }
  } catch {
    // fichier illisible : valeurs par défaut
  }
  return null;
}

function iosClientIdFromGoogleServiceInfo() {
  const raw = hasIosFirebase ? readFirebaseFile(iosGoogleServices) : null;
  const match = raw && raw.match(/<key>CLIENT_ID<\/key>\s*<string>([^<]+)<\/string>/);
  return match ? match[1].trim() : null;
}

const googleWebClientId =
  process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ||
  webClientIdFromGoogleServices() ||
  '549011846244-7csqkt0jb8ltrsn82aicmur9t16gcgjg.apps.googleusercontent.com';
const googleIosClientId =
  process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ||
  iosClientIdFromGoogleServiceInfo() ||
  '549011846244-nim8slhg25jfd2qk1fb9mfobdio4o2h8.apps.googleusercontent.com';
// Schéma d'URL iOS de la connexion Google : le client iOS inversé
const googleIosUrlScheme = `com.googleusercontent.apps.${googleIosClientId.replace('.apps.googleusercontent.com', '')}`;

// `config` contient la section "expo" d'app.json.
// expo-notifications déclare la couleur des notifications FCM, que le module natif
// @react-native-firebase/messaging déclare aussi (@color/white) : sans
// tools:replace, la fusion du manifeste Android échoue. Le plugin de RN Firebase
// ne pose pas toujours cet attribut (build sans google-services.json notamment).
// Placé en tête des plugins pour passer après expo-notifications (les modifications
// du manifeste s'appliquent dans l'ordre inverse des plugins).
const withNotificationColorOverride = (config) =>
  withAndroidManifest(config, (cfg) => {
    const manifest = cfg.modResults.manifest;
    manifest.$['xmlns:tools'] = manifest.$['xmlns:tools'] || 'http://schemas.android.com/tools';
    for (const item of manifest.application?.[0]?.['meta-data'] ?? []) {
      if (item.$['android:name'] === 'com.google.firebase.messaging.default_notification_color') {
        item.$['tools:replace'] = 'android:resource';
      }
    }
    return cfg;
  });

module.exports = ({ config }) => ({
  ...config,
  extra: {
    ...config.extra,
    // Lus par src/hooks/useGoogleAuth.ts (expo-constants)
    googleWebClientId,
    googleIosClientId,
  },
  ios: {
    ...config.ios,
    ...(hasIosFirebase ? { googleServicesFile: iosGoogleServices } : {}),
  },
  android: {
    ...config.android,
    // N'ajoute la clé que si le fichier existe, pour ne pas casser les builds
    // (prebuild / EAS) quand google-services.json n'est pas encore fourni.
    ...(hasAndroidFirebase ? { googleServicesFile: androidGoogleServices } : {}),
    // Pas de clé Google Maps : la carte passe par MapLibre et OpenFreeMap
    // (src/components/map/SmartMap.tsx), sans compte de facturation.
  },
  plugins: [
    withNotificationColorOverride,
    ...(config.plugins || []),
    ['@react-native-google-signin/google-signin', { iosUrlScheme: googleIosUrlScheme }],
    ...(firebaseEnabled
      ? [
          '@react-native-firebase/app',
          '@react-native-firebase/messaging',
          // @react-native-firebase/auth n'a pas besoin de son plugin : il ne sert
          // qu'à la connexion par téléphone (reCAPTCHA iOS), non utilisée.
          // RN Firebase 23 (CocoaPods) sur iOS : frameworks statiques, et ses pods
          // liés statiquement (erreurs « non-modular header » sinon). React Native
          // est alors compilé depuis les sources (build iOS plus long).
          // Passer à RN Firebase 27 (SPM, frameworks dynamiques) avec le SDK 55+.
          [
            'expo-build-properties',
            { ios: { useFrameworks: 'static', forceStaticLinking: ['RNFBApp', 'RNFBMessaging', 'RNFBAuth'] } },
          ],
        ]
      : []),
  ],
});
