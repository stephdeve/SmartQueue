/**
 * Scan en attente de connexion : un usager non connecté scanne un QR code de
 * service (dans l'app ou avec l'appareil photo du téléphone) ; le contenu est
 * gardé ici, et le ticket est pris juste après la connexion ou l'inscription.
 */
import AsyncStorage from "@react-native-async-storage/async-storage";
import type { Href } from "expo-router";

const KEY = "pending_qr_scan";

/** Au-delà, le scan n'est plus repris (l'usager a pu changer d'avis ou de lieu). */
const MAX_AGE_MS = 30 * 60 * 1000;

const SERVICE_QR = /^(?:smartq|vqs):\/\/service\/([0-9a-f-]{36})$/i;

/** Token du service encodé dans un QR code SmartQ (ou vqs://), sinon null. */
export function serviceTokenFromQr(content: string): string | null {
  return SERVICE_QR.exec(content.trim())?.[1] ?? null;
}

export async function savePendingScan(content: string): Promise<void> {
  if (!serviceTokenFromQr(content)) return;
  await AsyncStorage.setItem(
    KEY,
    JSON.stringify({ content: content.trim(), savedAt: Date.now() }),
  );
}

/** Lit et efface le scan en attente ; null s'il n'y en a pas ou s'il a expiré. */
export async function takePendingScan(): Promise<string | null> {
  const raw = await AsyncStorage.getItem(KEY);
  if (!raw) return null;
  await AsyncStorage.removeItem(KEY);
  try {
    const { content, savedAt } = JSON.parse(raw);
    if (typeof content !== "string" || Date.now() - Number(savedAt) > MAX_AGE_MS) {
      return null;
    }
    return serviceTokenFromQr(content) ? content : null;
  } catch {
    return null;
  }
}

/**
 * Écran où aller après une connexion ou une inscription réussie : l'espace
 * agent, la reprise du scan en attente, ou l'accueil.
 */
export async function routeAfterAuth(role?: string | null): Promise<Href> {
  const pending = await takePendingScan();
  if (role === "agent" || role === "admin") return "/agent";
  const token = pending ? serviceTokenFromQr(pending) : null;
  return token ? `/service/${token}` : "/(tabs)";
}
