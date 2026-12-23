/**
 * Accès à Firebase Cloud Messaging (@react-native-firebase/messaging).
 *
 * Le module natif n'existe que dans un build construit avec google-services.json
 * (Android) ou GoogleService-Info.plist (iOS) : voir app.config.js. Ailleurs
 * (Expo Go, build sans fichier Firebase), chaque fonction renvoie null ou un
 * désabonnement vide, et l'app retombe sur le token Expo.
 *
 * Le token FCM est envoyé à l'API (devices.fcm_token), qui l'utilise directement
 * avec FCM HTTP v1. Sur iOS, FCM relaie vers APNs (clé APNs déposée dans Firebase).
 */
import type { FirebaseMessagingTypes } from "@react-native-firebase/messaging";

type MessagingModule = typeof import("@react-native-firebase/messaging");

let loaded: { mod: MessagingModule; messaging: FirebaseMessagingTypes.Module } | null | undefined;

function load() {
  if (loaded !== undefined) return loaded;
  try {
    // require paresseux : l'import échoue quand le module natif est absent
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    const mod: MessagingModule = require("@react-native-firebase/messaging");
    // getMessaging() lève une erreur si l'app Firebase par défaut n'est pas configurée
    loaded = { mod, messaging: mod.getMessaging() };
  } catch (err: any) {
    console.log("[FCM] Firebase indisponible dans ce build :", err?.message ?? err);
    loaded = null;
  }
  return loaded;
}

/** Token FCM de l'appareil, ou null si Firebase n'est pas dans ce build. */
export async function getFirebaseToken(): Promise<string | null> {
  const fcm = load();
  if (!fcm) return null;
  try {
    const token = await fcm.mod.getToken(fcm.messaging);
    return token || null;
  } catch (err: any) {
    // iOS : APNs pas encore prêt, permission refusée, clé APNs absente dans Firebase…
    console.warn("[FCM] getToken échoué :", err?.message ?? err);
    return null;
  }
}

/** Nouveau token émis par FCM (réinstallation, restauration, rotation). */
export function onFirebaseTokenRefresh(listener: (token: string) => void): () => void {
  const fcm = load();
  if (!fcm) return () => {};
  return fcm.mod.onTokenRefresh(fcm.messaging, listener);
}

/** Message reçu pendant que l'app est au premier plan. */
export function onFirebaseForegroundMessage(
  listener: (message: FirebaseMessagingTypes.RemoteMessage) => void,
): () => void {
  const fcm = load();
  if (!fcm) return () => {};
  return fcm.mod.onMessage(fcm.messaging, listener);
}
