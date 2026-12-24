/**
 * Adresses du backend, fixées au build par les variables EXPO_PUBLIC_*.
 *
 * Chaque profil d'eas.json définit EXPO_PUBLIC_API_URL. Sans valeur, l'app vise
 * l'API de production, jamais localhost (injoignable depuis un téléphone). En
 * développement, le fichier .env donne l'adresse IP du poste sur le réseau local.
 */
const PRODUCTION_API_URL = "https://smartq-api-bj-6x1k.onrender.com/api";

const trimSlashes = (url: string) => url.trim().replace(/\/+$/, "");

export const API_BASE_URL = trimSlashes(
  process.env.EXPO_PUBLIC_API_URL || PRODUCTION_API_URL,
);

/**
 * En production, Reverb tourne dans le conteneur de l'API (Apache relaie /app/
 * vers lui) : le WebSocket vise le même hôte que l'API, en wss si l'API est en
 * https. EXPO_PUBLIC_WS_URL sert à viser un autre serveur, par exemple le Reverb
 * local lancé à part sur le port 8080.
 */
export const WS_URL = trimSlashes(
  process.env.EXPO_PUBLIC_WS_URL ||
    API_BASE_URL.replace(/^http/, "ws").replace(/\/api$/, ""),
);
