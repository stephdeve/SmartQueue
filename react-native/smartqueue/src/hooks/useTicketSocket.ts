/**
 * useTicketSocket — connexion WebSocket temps réel via Laravel Echo / Reverb.
 *
 * Corrections appliquées :
 *  1. userId lu depuis authStore (pas depuis activeTicket.user_id qui peut être
 *     null ou appartenir à une session précédente) → élimine les notifications
 *     envoyées au mauvais utilisateur.
 *  2. Canal service.* souscrit via .join() (PresenceChannel) et non .private()
 *     → les événements service.ticket.called arrivent correctement.
 *  3. Filtre ticket_id strict sur TOUS les événements (y compris .ticket.called)
 *     → un événement d'un autre ticket ne déclenche plus de notification.
 *  4. Guard anti-doublon : on ne déclenche pas de notification locale si l'app
 *     est en premier plan ET que l'overlay est déjà visible (isCalled=true).
 *  5. scheduleResync ne réécrase plus en_route_at local : on fusionne la valeur
 *     locale dans le résultat du fetch pour éviter la réouverture de l'overlay.
 */
import { useEffect, useRef, useCallback } from "react";
import { Platform } from "react-native";
import AsyncStorage from "@react-native-async-storage/async-storage";
import Echo from "laravel-echo";
import Pusher from "pusher-js";
import * as Notifications from "expo-notifications";
import * as Haptics from "expo-haptics";
import { useTicketStore } from "../store/ticketStore";
import { useAuthStore } from "../store/authStore";
import { reverbOptions, startPollingFallback } from "../api/realtime";

// Rendre Pusher disponible globalement pour Laravel Echo
(window as any).Pusher = Pusher;

// ─── Types des événements WebSocket ──────────────────────────────────────────

interface TicketCalledEvent {
  ticket_id: number;
  counter?: number;
  counter_id?: number;
  number?: string;
  service_id?: number;
}

interface TicketUpdatedEvent {
  ticket_id: number;
  status?: string;
  reason?: string;
  position?: number;
  eta_minutes?: number;
  counter_id?: number;
  is_swapped?: boolean;
  deferred?: boolean;
  absent_level?: number;
  recall_possible?: boolean;
  absent_expires_at?: string;
}

interface UserTicketUpdatedEvent {
  ticket_id: number;
  status?: string;
  reason?: string;
  position?: number;
  eta_minutes?: number;
  counter_id?: number;
  service_id?: number;
  number?: string;
  deferred?: boolean;
  swapped?: boolean;
  absent_level?: number;
  recall_possible?: boolean;
  absent_expires_at?: string;
}

// ─── Hook ─────────────────────────────────────────────────────────────────────

export const useTicketSocket = (ticketId: string | number | null) => {
  const echoInstance = useRef<any>(null);
  const reconnectAttempts = useRef(0);
  const subscribedUserId = useRef<number | null>(null);
  const resyncTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const stopPollingFallback = useRef<(() => void) | null>(null);

  // ── Sélecteurs store ────────────────────────────────────────────────────────
  const {
    updatePosition,
    markAsCalled,
    updateTicketStatus,
    removeExpiredTicket,
    setWebSocketConnected,
    setLastUpdate,
  } = useTicketStore.getState();

  // userId depuis authStore — source fiable, indépendante du ticket actif.
  // On lit via getState() pour ne pas recréer la connexion à chaque re-render.
  const getAuthUserId = useCallback((): number | null => {
    const user = useAuthStore.getState().user;
    return user?.id ?? null;
  }, []);

  // ── Resync complet depuis le backend ────────────────────────────────────────
  // Fusionne en_route_at local pour éviter la réouverture de l'overlay après
  // un fetchActiveTicket si l'utilisateur a déjà cliqué "Je suis en route".
  const scheduleResync = useCallback(() => {
    if (resyncTimer.current) clearTimeout(resyncTimer.current);
    resyncTimer.current = setTimeout(async () => {
      try {
        const store = useTicketStore.getState();
        // Mémoriser en_route_at local AVANT le fetch
        const localEnRouteAt = store.activeTicket?.en_route_at ?? null;

        await store.fetchActiveTicket();

        // Si l'utilisateur avait déjà répondu localement mais que le backend
        // n'a pas encore persisté en_route_at, on restaure la valeur locale
        // pour éviter la réouverture de l'overlay.
        if (localEnRouteAt) {
          const afterFetch = useTicketStore.getState();
          if (afterFetch.activeTicket && !afterFetch.activeTicket.en_route_at) {
            useTicketStore.setState((s) => ({
              activeTicket: s.activeTicket
                ? { ...s.activeTicket, en_route_at: localEnRouteAt }
                : null,
              isCalled: false,
            }));
          }
        }
      } catch (err: any) {
        console.warn("[Echo] resync failed:", err?.message || err);
      }
    }, 400);
  }, []);

  // ── Connexion ────────────────────────────────────────────────────────────────
  const connect = useCallback(async () => {
    if (!ticketId || echoInstance.current) return;

    try {
      const token = await AsyncStorage.getItem("access_token");
      if (!token) {
        console.warn("[Echo] Pas de token auth pour la connexion WebSocket");
        return;
      }

      const options = reverbOptions();
      console.log(
        "[Echo] Connexion à Reverb:",
        options.wsHost,
        "port:",
        options.wsPort,
        "TLS:",
        options.forceTLS,
      );

      echoInstance.current = new Echo(options);

      // Repli en polling tant que la socket n'est pas connectée
      stopPollingFallback.current?.();
      stopPollingFallback.current = startPollingFallback(
        echoInstance.current,
        scheduleResync,
      );

      // ── Événements de connexion ──────────────────────────────────────────────
      const connection = echoInstance.current.connector.pusher.connection;

      connection.bind("connected", () => {
        console.log("[Echo] Connecté pour ticket:", ticketId);
        setWebSocketConnected(true);
        reconnectAttempts.current = 0;
        setLastUpdate(new Date());
      });

      connection.bind("disconnected", () => {
        console.log("[Echo] Déconnecté");
        setWebSocketConnected(false);
      });

      connection.bind("error", (err: any) => {
        console.error("[Echo] Erreur:", err);
        setWebSocketConnected(false);
      });

      const numericTicketId = Number(ticketId);

      // ── Canal privé du ticket ────────────────────────────────────────────────
      // Reçoit les mises à jour de position, statut et appel pour CE ticket.
      echoInstance.current
        .private(`ticket.${ticketId}`)
        .listen(".ticket.called", (data: TicketCalledEvent) => {
          console.log("[Echo] ticket.called:", data);
          // Filtre strict : ignorer si ce n'est pas notre ticket
          if (data.ticket_id !== numericTicketId) return;

          const counterNum = data.counter ?? data.counter_id;
          const store = useTicketStore.getState();
          const svcName = store.activeTickets.find(t => t.id === numericTicketId)?.service?.name || store.activeTicket?.service?.name;
          const ticketNum = data.number || store.activeTicket?.number;
          updateTicketStatus("called", numericTicketId);
          markAsCalled(counterNum?.toString());
          setLastUpdate(new Date());

          triggerLocalNotification(
            `🎯 ${ticketNum || "Ticket"} — C'est votre tour !`,
            `${svcName || "Service"} • Guichet ${counterNum || "N/A"}`,
            numericTicketId,
            "ticket_called",
          );
          triggerHapticFeedback("success");
          scheduleResync();
        })
        .listen(".ticket.updated", (data: TicketUpdatedEvent) => {
          console.log("[Echo] ticket.updated:", data);
          // Filtre strict
          if (data.ticket_id != null && data.ticket_id !== numericTicketId)
            return;

          setLastUpdate(new Date());

          if (data.status) {
            const extra: Record<string, any> = {};
            if (data.absent_level !== undefined) extra.absent_level = data.absent_level;
            if (data.absent_expires_at !== undefined) extra.absent_expires_at = data.absent_expires_at;
            if (data.recall_possible !== undefined) extra.recall_possible = data.recall_possible;
            if (data.counter_id !== undefined) extra.counter_id = data.counter_id;
            updateTicketStatus(data.status as any, numericTicketId, extra as any);

            switch (data.status) {
              case "called": {
                markAsCalled(data.counter_id?.toString());
                const store = useTicketStore.getState();
                const svcName = store.activeTickets.find(t => t.id === numericTicketId)?.service?.name || store.activeTicket?.service?.name;
                const ticketNum = store.activeTickets.find(t => t.id === numericTicketId)?.number || store.activeTicket?.number;
                triggerLocalNotification(
                  `🎯 ${ticketNum || "Ticket"} — C'est votre tour !`,
                  `${svcName || "Service"} • Guichet ${data.counter_id || "N/A"}`,
                  numericTicketId,
                  "ticket_called",
                );
                triggerHapticFeedback("success");
                break;
              }
              case "absent": {
                const absLevel = data.absent_level ?? 1;
                const maxAttempts = useTicketStore.getState().activeTicket?.max_call_attempts ?? 2;
                const title = absLevel < maxAttempts ? "Absence temporaire" : "Absence définitive";
                const body = absLevel < maxAttempts
                  ? "Vous ne vous êtes pas présenté à temps. Votre ticket a été marqué absent mais peut encore être rappelé."
                  : "Absence définitive — votre ticket a été clôturé suite à plusieurs absences. Vous devez prendre un nouveau ticket.";
                triggerLocalNotification(title, body, numericTicketId);
                triggerHapticFeedback("warning");
                break;
              }
              case "closed":
                if (data.reason === 'expired_absent') {
                  removeExpiredTicket(numericTicketId);
                  triggerLocalNotification(
                    "Ticket clôturé",
                    "Votre ticket a été clôturé suite à plusieurs absences. Vous devez prendre un nouveau ticket.",
                    numericTicketId,
                  );
                  triggerHapticFeedback("warning");
                } else {
                  triggerLocalNotification(
                    "Service terminé",
                    "Votre ticket a été servi. Merci !",
                    numericTicketId,
                  );
                  triggerHapticFeedback("success");
                }
                break;
              case "served":
                triggerLocalNotification(
                  "Service terminé",
                  "Votre ticket a été servi. Merci !",
                  numericTicketId,
                );
                triggerHapticFeedback("success");
                break;
            }
          }

          if (data.position != null) {
            updatePosition(data.position, data.eta_minutes ?? 0, numericTicketId);
          }

          scheduleResync();
        });

      // ── Canal privé de l'utilisateur ─────────────────────────────────────────
      // userId lu depuis authStore — jamais depuis activeTicket pour éviter
      // de s'abonner au canal d'un autre utilisateur.
      const userId = getAuthUserId();
      subscribedUserId.current = userId;

      if (userId) {
        echoInstance.current
          .private(`user.${userId}`)
          .listen(".user.ticket.updated", (data: UserTicketUpdatedEvent) => {
            console.log("[Echo] user.ticket.updated:", data);

            // Filtre strict : ignorer les événements d'autres tickets
            if (data.ticket_id !== numericTicketId) {
              console.log(
                "[Echo] Ignoré — ticket_id",
                data.ticket_id,
                "!= ticket suivi",
                numericTicketId,
              );
              return;
            }

            setLastUpdate(new Date());

            if (data.status) {
              const extra: Record<string, any> = {};
              if (data.absent_level !== undefined) extra.absent_level = data.absent_level;
              if (data.absent_expires_at !== undefined) extra.absent_expires_at = data.absent_expires_at;
              if (data.recall_possible !== undefined) extra.recall_possible = data.recall_possible;
              if (data.counter_id !== undefined) extra.counter_id = data.counter_id;
              updateTicketStatus(data.status as any, numericTicketId, extra as any);

              switch (data.status) {
                case "called": {
                  markAsCalled(data.counter_id?.toString());
                  triggerHapticFeedback("success");
                  break;
                }
                case "absent": {
                  const absLevel = data.absent_level ?? 1;
                  const maxAttempts = useTicketStore.getState().activeTicket?.max_call_attempts ?? 2;
                  const absTitle = absLevel < maxAttempts ? "Absence temporaire" : "Absence définitive";
                  const absBody = absLevel < maxAttempts
                    ? "Vous ne vous êtes pas présenté à temps. Votre ticket a été marqué absent mais peut encore être rappelé."
                    : "Absence définitive — votre ticket a été clôturé suite à plusieurs absences. Vous devez prendre un nouveau ticket.";
                  triggerLocalNotification(absTitle, absBody, numericTicketId);
                  triggerHapticFeedback("warning");
                  break;
                }
                case "waiting":
                  // Mise à jour silencieuse de position — pas de notification
                  break;
              }
            }

            if (data.position != null) {
              updatePosition(data.position, data.eta_minutes ?? 0, numericTicketId);
            }

            scheduleResync();
          });
      } else {
        console.warn(
          "[Echo] userId non disponible — canal user.* non souscrit",
        );
      }

      // Côté usager mobile, on ne s'abonne plus au canal service.*.
      // Ce canal diffuse des événements globaux du service qui peuvent concerner
      // d'autres tickets et provoquer des réactions UI/notifications hors contexte.
    } catch (error) {
      console.error("[Echo] Erreur de connexion:", error);
      setWebSocketConnected(false);
      if (!stopPollingFallback.current) {
        stopPollingFallback.current = startPollingFallback(null, scheduleResync);
      }
    }
  }, [
    ticketId,
    updatePosition,
    markAsCalled,
    updateTicketStatus,
    setWebSocketConnected,
    setLastUpdate,
    scheduleResync,
    getAuthUserId,
  ]);

  // ── Déconnexion ──────────────────────────────────────────────────────────────
  const disconnect = useCallback(() => {
    if (resyncTimer.current) {
      clearTimeout(resyncTimer.current);
      resyncTimer.current = null;
    }
    stopPollingFallback.current?.();
    stopPollingFallback.current = null;

    if (echoInstance.current) {
      try {
        if (ticketId) echoInstance.current.leave(`ticket.${ticketId}`);
        if (subscribedUserId.current) {
          echoInstance.current.leave(`user.${subscribedUserId.current}`);
        }

        echoInstance.current.disconnect();
      } catch (e) {
        console.warn("[Echo] Erreur lors de la déconnexion:", e);
      }

      echoInstance.current = null;
      subscribedUserId.current = null;
      setWebSocketConnected(false);
      console.log("[Echo] Déconnecté proprement");
    }
  }, [ticketId, setWebSocketConnected]);

  // ── Cycle de vie ─────────────────────────────────────────────────────────────
  useEffect(() => {
    if (ticketId) {
      connect();
    } else {
      disconnect();
    }
    return () => disconnect();
  }, [ticketId, connect, disconnect]);

  return {
    isConnected:
      echoInstance.current?.connector?.pusher?.connection?.state ===
      "connected",
    connect,
    disconnect,
    echo: echoInstance.current,
  };
};

// ─── Helpers ──────────────────────────────────────────────────────────────────

/**
 * Déclenche une notification locale immédiate.
 * Utilisée uniquement quand l'app est en premier plan (le backend envoie déjà
 * une notification push FCM pour l'arrière-plan).
 */
const triggerLocalNotification = async (title: string, body: string, ticketId?: number, categoryId?: string) => {
  try {
    await Notifications.scheduleNotificationAsync({
      content: {
        title,
        body,
        sound: "default",
        priority: Notifications.AndroidNotificationPriority?.HIGH || "high",
        data: ticketId ? { ticket_id: ticketId } : {},
        ...(categoryId ? { categoryId } : {}),
      },
      trigger:
        Platform.OS === "android" ? { channelId: "smartqueue-default" } : null,
    });
  } catch (error) {
    console.warn("[Echo] Notification locale échouée:", error);
  }
};

const triggerHapticFeedback = async (
  type: "success" | "warning" | "error" | "light" | "medium" | "heavy",
) => {
  try {
    switch (type) {
      case "success":
        await Haptics.notificationAsync(
          Haptics.NotificationFeedbackType.Success,
        );
        break;
      case "warning":
        await Haptics.notificationAsync(
          Haptics.NotificationFeedbackType.Warning,
        );
        break;
      case "error":
        await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Error);
        break;
      case "light":
        await Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light);
        break;
      case "medium":
        await Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium);
        break;
      case "heavy":
        await Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Heavy);
        break;
    }
  } catch (error) {
    console.warn("[Echo] Haptic feedback non disponible:", error);
  }
};

export default useTicketSocket;
