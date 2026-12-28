/**
 * NotificationsProvider — point de montage unique du système de notifications push.
 *
 * Ce composant DOIT être monté à la racine de l'app (app/_layout.tsx). Sans lui,
 * le hook useNotifications n'est jamais exécuté : aucune permission demandée,
 * aucun token FCM/Expo obtenu, et le token n'est jamais envoyé au backend — ce
 * qui explique l'absence totale de notifications après le build.
 *
 * Responsabilités :
 *  - Charger le handler foreground + créer le canal Android (via useNotifications).
 *  - Demander la permission de notification une fois l'utilisateur connecté.
 *  - Enregistrer le token push auprès du backend (POST /auth/devices/register).
 *  - Enregistrer les catégories de notifications pour les actions rapides.
 *  - Gérer le tap sur une notification (app en arrière-plan, fermée) :
 *      - Tap simple → navigation vers LiveTicket
 *      - Action "J'arrive" → POST /tickets/{id}/en-route
 *      - Action "Je reporte" → POST /tickets/{id}/defer
 *      - Action "Je suis là" → POST /tickets/{id}/present
 *
 * L'overlay temps réel (OverlayCalledTicket via useTicketSocket) continue de
 * fonctionner indépendamment ; les deux systèmes coexistent.
 */
import { useCallback, useEffect, useRef, useState } from "react";
import { Platform } from "react-native";
import AsyncStorage from "@react-native-async-storage/async-storage";
import * as Notifications from "expo-notifications";
import { useRouter, useSegments } from "expo-router";
import {
  ANDROID_CALLS_CHANNEL_ID,
  ANDROID_DEFAULT_CHANNEL_ID,
  useNotifications,
} from "../hooks/useNotifications";
import {
  onFirebaseForegroundMessage,
  onFirebaseTokenRefresh,
} from "../utils/firebaseMessaging";
import { useAuth, useAuthHydrated } from "../store/authStore";
import axiosClient from "../api/axiosClient";
import { announcementRoute } from "../api/announcementsApi";

const TICKET_CALLED_CATEGORY = "ticket_called";

// Taps déjà traités. Android garde la dernière réponse en mémoire et
// rejoue l'intent d'origine quand l'app est rouverte depuis les applis
// récentes : sans ce repère, chaque démarrage ouvrait de nouveau la page
// visée par une ancienne notification (souvent « Notifications »).
const HANDLED_RESPONSES_KEY = "notifications:handled-responses";
const HANDLED_RESPONSES_MAX = 20;
const handledThisSession = new Set<string>();

const responseKey = (response: Notifications.NotificationResponse) =>
  `${response.notification.request.identifier}|${response.notification.date}|${response.actionIdentifier}`;

/** Vrai la première fois qu'on voit ce tap ; le marque comme traité. */
async function claimResponse(
  response: Notifications.NotificationResponse,
): Promise<boolean> {
  const key = responseKey(response);
  if (handledThisSession.has(key)) return false;
  handledThisSession.add(key);

  try {
    Notifications.clearLastNotificationResponse();
  } catch {
    // module natif trop ancien : le repère enregistré suffit
  }

  try {
    const raw = await AsyncStorage.getItem(HANDLED_RESPONSES_KEY);
    const handled: string[] = raw ? JSON.parse(raw) : [];
    if (handled.includes(key)) return false;
    await AsyncStorage.setItem(
      HANDLED_RESPONSES_KEY,
      JSON.stringify([key, ...handled].slice(0, HANDLED_RESPONSES_MAX)),
    );
  } catch {
    // stockage indisponible : on traite le tap une fois pour cette session
  }
  return true;
}

async function registerNotificationCategories() {
  try {
    await Notifications.setNotificationCategoryAsync(TICKET_CALLED_CATEGORY, [
      {
        identifier: "en-route",
        buttonTitle: "Je suis en route",
        options: {
          opensAppToForeground: false,
          isAuthenticationRequired: false,
          isDestructive: false,
        },
      },
      {
        identifier: "present",
        buttonTitle: "Je suis présent",
        options: {
          opensAppToForeground: true,
          isAuthenticationRequired: false,
          isDestructive: false,
        },
      },
    ]);
  } catch (err) {
    console.warn("[Notifications] échec enregistrement catégories:", err);
  }
}

async function handleNotificationAction(
  response: Notifications.NotificationResponse,
) {
  const { actionIdentifier, notification } = response;
  if (actionIdentifier === Notifications.DEFAULT_ACTION_IDENTIFIER) return;

  const data = notification.request.content.data as Record<string, any>;
  const ticketId = data?.ticket_id ?? data?.ticketId;
  if (!ticketId) return;

  try {
    switch (actionIdentifier) {
      case "en-route":
        await axiosClient.post(`/tickets/${ticketId}/en-route`);
        break;
      case "present":
        await axiosClient.post(`/tickets/${ticketId}/present`);
        break;
    }
  } catch (err) {
    console.warn(
      `[Notifications] action ${actionIdentifier} échouée:`,
      err,
    );
  }
}

function navigateFromNotification(
  router: ReturnType<typeof useRouter>,
  data: Record<string, any> | undefined,
) {
  if (!data) return;
  const ticketId = data.ticket_id ?? data.ticketId;
  const announcement = announcementRoute(data);
  try {
    if (announcement) {
      router.push(announcement);
    } else if (ticketId) {
      router.push({
        pathname: "/(tabs)/live-ticket",
        params: { ticketId: String(ticketId) },
      });
    } else {
      router.push("/notifications");
    }
  } catch (err) {
    console.warn("[Notifications] navigation depuis notif échouée:", err);
  }
}

export default function NotificationsProvider() {
  const router = useRouter();
  const segments = useSegments();
  const { isAuthenticated } = useAuth();
  const authHydrated = useAuthHydrated();
  const {
    checkPermission,
    requestPermission,
    registerFCMToken,
    initializeNotifications,
  } = useNotifications();

  const registeredRef = useRef(false);
  const categoriesRegisteredRef = useRef(false);

  // Permission + enregistrement du token dès que l'utilisateur est connecté.
  useEffect(() => {
    if (!isAuthenticated) {
      registeredRef.current = false;
      return;
    }
    if (registeredRef.current) return;

    let cancelled = false;
    (async () => {
      try {
        await initializeNotifications();
        let perm = await checkPermission();
        if (!perm.granted && perm.canAskAgain) {
          perm = await requestPermission();
        }
        if (perm.granted && !cancelled) {
          await registerFCMToken();
          registeredRef.current = true;
        }
      } catch (err) {
        console.error("[Notifications] provider init:", err);
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [
    isAuthenticated,
    initializeNotifications,
    checkPermission,
    requestPermission,
    registerFCMToken,
  ]);

  // Nouveau token FCM (rotation, restauration) : l'envoyer à l'API tant que
  // l'usager est connecté ; l'ancien est désenregistré par registerFCMToken.
  useEffect(() => {
    if (!isAuthenticated) return;
    return onFirebaseTokenRefresh((token) => {
      registerFCMToken(undefined, token);
    });
  }, [isAuthenticated, registerFCMToken]);

  // Android, app au premier plan : le service Firebase passe avant celui
  // d'expo-notifications et n'affiche rien. On affiche la notification comme
  // expo-notifications le faisait. (En arrière-plan, Android l'affiche seul ;
  // sur iOS, la bannière est réglée par firebase.json.)
  useEffect(() => {
    if (Platform.OS !== "android") return;
    return onFirebaseForegroundMessage((message) => {
      const data = (message.data ?? {}) as Record<string, any>;
      const title = message.notification?.title ?? data.title;
      const body = message.notification?.body ?? data.body;
      if (!title && !body) return;
      Notifications.scheduleNotificationAsync({
        content: { title, body, data, sound: "default" },
        trigger: {
          channelId:
            data.type === "ticket_called"
              ? ANDROID_CALLS_CHANNEL_ID
              : ANDROID_DEFAULT_CHANNEL_ID,
        } as Notifications.NotificationTriggerInput,
      }).catch((err) =>
        console.warn("[Notifications] affichage au premier plan:", err),
      );
    });
  }, []);

  // Enregistrer les catégories d'actions une fois (Android/iOS).
  useEffect(() => {
    if (categoriesRegisteredRef.current) return;
    categoriesRegisteredRef.current = true;
    registerNotificationCategories();
  }, []);

  // Destination en attente : on ne navigue qu'une fois la session relue et la
  // redirection de démarrage (app/index.tsx) faite, sinon cette redirection
  // et la nôtre se chevauchent.
  const [pendingData, setPendingData] = useState<Record<string, any> | null>(
    null,
  );
  const startupRedirectDone = segments.length > 0;

  const handleResponse = useCallback(
    async (response: Notifications.NotificationResponse) => {
      if (!(await claimResponse(response))) return;

      if (
        response.actionIdentifier !== Notifications.DEFAULT_ACTION_IDENTIFIER
      ) {
        await handleNotificationAction(response);
        return;
      }

      const data = response.notification.request.content.data as
        | Record<string, any>
        | undefined;
      if (data) setPendingData(data);
    },
    [],
  );

  useEffect(() => {
    if (!pendingData || !authHydrated || !startupRedirectDone) return;
    // Déconnecté : la page visée exige une session, on reste sur la connexion.
    if (isAuthenticated) navigateFromNotification(router, pendingData);
    setPendingData(null);
  }, [pendingData, authHydrated, startupRedirectDone, isAuthenticated, router]);

  // Tap sur une notification quand l'app est en arrière-plan.
  useEffect(() => {
    const sub = Notifications.addNotificationResponseReceivedListener(
      (response) => {
        handleResponse(response);
      },
    );
    return () => sub.remove();
  }, [handleResponse]);

  // Tap sur une notification quand l'app était fermée.
  useEffect(() => {
    let last: Notifications.NotificationResponse | null = null;
    try {
      last = Notifications.getLastNotificationResponse();
    } catch (err) {
      console.warn("[Notifications] lecture du dernier tap:", err);
    }
    if (last) handleResponse(last);
  }, [handleResponse]);

  return null;
}
