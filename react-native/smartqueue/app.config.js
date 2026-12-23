/* global __dirname */
const fs = require('fs');
const path = require('path');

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

// Connexion Google native : identifiants OAuth publics (pas des secrets).
// L'ID token demandé a pour audience le client Web, à déclarer dans
// GOOGLE_CLIENT_IDS côté API. Le schéma d'URL iOS est le client iOS inversé.
const googleIosClientId =
  process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ||
  '549011846244-nim8slhg25jfd2qk1fb9mfobdio4o2h8.apps.googleusercontent.com';
const googleIosUrlScheme = `com.googleusercontent.apps.${googleIosClientId.replace('.apps.googleusercontent.com', '')}`;

// `config` contient la section "expo" d'app.json.
module.exports = ({ config }) => ({
  ...config,
  ios: {
    ...config.ios,
    ...(hasIosFirebase ? { googleServicesFile: iosGoogleServices } : {}),
  },
  android: {
    ...config.android,
    // N'ajoute la clé que si le fichier existe, pour ne pas casser les builds
    // (prebuild / EAS) quand google-services.json n'est pas encore fourni.
    ...(hasAndroidFirebase ? { googleServicesFile: androidGoogleServices } : {}),
    config: {
      googleMaps: {
        apiKey: process.env.EXPO_PUBLIC_GOOGLE_MAPS_KEY || '',
      },
    },
  },
  plugins: [
    ...(config.plugins || []),
    ['@react-native-google-signin/google-signin', { iosUrlScheme: googleIosUrlScheme }],
    ...(firebaseEnabled
      ? [
          '@react-native-firebase/app',
          '@react-native-firebase/messaging',
          // RN Firebase 23 (CocoaPods) sur iOS : frameworks statiques, et ses pods
          // liés statiquement (erreurs « non-modular header » sinon). React Native
          // est alors compilé depuis les sources (build iOS plus long).
          // Passer à RN Firebase 27 (SPM, frameworks dynamiques) avec le SDK 55+.
          [
            'expo-build-properties',
            { ios: { useFrameworks: 'static', forceStaticLinking: ['RNFBApp', 'RNFBMessaging'] } },
          ],
        ]
      : []),
  ],
});
