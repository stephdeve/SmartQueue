/**
 * Fonctions disponibles sur le serveur (GET /api/config), chargées une fois par
 * lancement. Tant que la réponse n'est pas arrivée, ou si elle échoue, l'option
 * SMS reste masquée : c'est le cas de la bêta (SMS_ENABLED=false côté serveur).
 */
import { useEffect, useState } from "react";
import axiosClient from "../api/axiosClient";

export interface ServerConfig {
  sms_available: boolean;
}

const DEFAULT_CONFIG: ServerConfig = { sms_available: false };

let cached: ServerConfig | null = null;
let pending: Promise<ServerConfig> | null = null;

export function loadServerConfig(): Promise<ServerConfig> {
  if (cached) return Promise.resolve(cached);
  if (!pending) {
    pending = axiosClient
      .get("/config")
      .then(({ data }) => {
        cached = { sms_available: data?.sms_available === true };
        return cached;
      })
      // Échec : valeurs par défaut, nouvel essai au prochain écran
      .catch(() => DEFAULT_CONFIG)
      .finally(() => {
        pending = null;
      });
  }
  return pending;
}

export function useServerConfig(): ServerConfig {
  const [config, setConfig] = useState<ServerConfig>(cached ?? DEFAULT_CONFIG);

  useEffect(() => {
    let alive = true;
    loadServerConfig().then((value) => {
      if (alive) setConfig(value);
    });
    return () => {
      alive = false;
    };
  }, []);

  return config;
}
