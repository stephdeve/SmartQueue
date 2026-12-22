/**
 * Temps réel : options communes de Laravel Echo (Reverb) et repli en polling.
 *
 * Sur l'offre gratuite de Render, Reverb partage le conteneur de l'API. Si la
 * socket tombe (réseau mobile, redéploiement, réveil du service), les écrans
 * rechargent leurs données à intervalle régulier jusqu'au retour de la connexion.
 */
import { AppState } from "react-native";
import axiosClient from "./axiosClient";
import { WS_URL } from "../config/server";

/** Intervalle du polling de secours, quand la socket n'est pas connectée. */
export const REALTIME_FALLBACK_INTERVAL_MS = 15000;

/** Options d'Echo (hôte, port, TLS, authentification des canaux). */
export function reverbOptions() {
  const isWss = WS_URL.startsWith("wss://");
  const [host, portStr] = WS_URL.replace(/^wss?:\/\//, "")
    .split("/")[0]
    .split(":");
  const port = portStr ? parseInt(portStr, 10) : isWss ? 443 : 80;

  return {
    broadcaster: "reverb" as const,
    key: process.env.EXPO_PUBLIC_REVERB_APP_KEY || "smartqueue_key",
    wsHost: host,
    wsPort: port,
    wssPort: port,
    forceTLS: isWss,
    enabledTransports: ["ws", "wss"] as ("ws" | "wss")[],
    disableStats: true,
    authorizer: (channel: any) => ({
      authorize: (socketId: string, callback: Function) => {
        axiosClient
          .post("/broadcasting/auth", {
            socket_id: socketId,
            channel_name: channel.name,
          })
          .then((response) => callback(false, response.data))
          .catch((error) => {
            console.warn(
              "[Echo] Auth canal refusée:",
              channel.name,
              error?.response?.status ?? error?.message,
            );
            callback(true, error);
          });
      },
    }),
  };
}

interface PusherConnection {
  state: string;
  bind: (event: string, callback: (change: any) => void) => void;
  unbind: (event: string, callback: (change: any) => void) => void;
}

/** Connexion pusher-js d'une instance Echo, ou null. */
export function pusherConnectionOf(echo: any): PusherConnection | null {
  return echo?.connector?.pusher?.connection ?? null;
}

/**
 * Appelle `poll` toutes les `intervalMs` tant que la socket n'est pas connectée
 * et que l'app est au premier plan, puis une fois au retour de la connexion
 * pour rattraper les événements manqués. À lancer après la création d'Echo
 * (ou à la place, si elle a échoué). Renvoie la fonction d'arrêt.
 */
export function startPollingFallback(
  echo: any,
  poll: () => void,
  intervalMs: number = REALTIME_FALLBACK_INTERVAL_MS,
): () => void {
  const connection = pusherConnectionOf(echo);

  const timer = setInterval(() => {
    if (AppState.currentState !== "active") return;
    if (connection?.state === "connected") return;
    poll();
  }, intervalMs);

  let lostSinceConnected = false;
  const onStateChange = ({
    previous,
    current,
  }: {
    previous: string;
    current: string;
  }) => {
    if (current === "connected") {
      if (lostSinceConnected) poll();
      lostSinceConnected = false;
    } else if (previous === "connected") {
      lostSinceConnected = true;
    }
  };
  connection?.bind("state_change", onStateChange);

  return () => {
    clearInterval(timer);
    connection?.unbind("state_change", onStateChange);
  };
}
