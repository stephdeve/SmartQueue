/**
 * useNotifications — gestion complète des notifications push avec expo-notifications.
 *
 * Choix du token envoyé à l'API (devices.fcm_token) :
 *  - Build natif avec Firebase → token FCM (@react-native-firebase/messaging)
 *                                 L'API appelle directement FCM HTTP v1 (Android et iOS)
 *  - Expo Go / build sans Firebase → getExpoPushTokenAsync → ExponentPushToken[...]
 *                                 L'API passe par le service Expo Push
 *
 * Dans les deux cas : gratuit. L'affichage, les canaux Android et les taps
 * restent gérés par expo-notifications.
 */
import { useState, useCallback } from "react";
import { Platform } from "react-native";
import * as Notifications from "expo-notifications";
import Constants from "expo-constants";
import AsyncStorage from "@react-native-async-storage/async-storage";
import axiosClient from "../api/axiosClient";
import { authApi } from "../api/authApi";
import { getFirebaseToken } from "../utils/firebaseMessaging";
import { useCustomAlert } from "./useCustomAlert";

// ─── Types ────────────────────────────────────────────────────────────────────

export interface NotificationPermission {
  granted: boolean;
  canAskAgain: boolean;
  status: "granted" | "denied" | "disabled" | "restricted" | "undetermined";
}

export interface NotificationData {
  title: string;
  body: string;
  data?: Record<string, any>;
  sound?: string;
}

export interface ScheduledNotification {
  id: string;
  title: string;
  body: string;
  scheduledTime: Date;
  data?: Record<string, any>;
}

// ─── Canal Android par défaut ─────────────────────────────────────────────────
//    Doit correspondre au channel_id envoyé par le backend (FCM v1) afin que les
//    notifications push système s'affichent en heads-up (importance MAX).
export const ANDROID_DEFAULT_CHANNEL_ID = "smartqueue-default";

// ─── Canal Android haute priorité pour appels de tickets ─────────────────────
//    Déclenche un heads-up immédiat + vibration forte même en mode Ne pas déranger.
//    Correspond à 'smartqueue-calls' dans FCM v1 (SendPushNotification.php).
export const ANDROID_CALLS_CHANNEL_ID = "smartqueue-calls";

// ─── Foreground handler : affiche la notif même quand l'app est ouverte ───────
//    SDK 54 : utiliser shouldShowBanner / shouldShowList (shouldShowAlert est
//    déprécié). On conserve shouldShowAlert pour compat ascendante.
Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowBanner: true,
    shouldShowList: true,
    shouldShowAlert: true,
    shouldPlaySound: true,
    shouldSetBadge: true,
  }),
});

// ─── Hook ─────────────────────────────────────────────────────────────────────
export const useNotifications = () => {
  const { showWarning } = useCustomAlert();

  const [permission, setPermission] = useState<NotificationPermission>({
    granted: false,
    canAskAgain: true,
    status: "undetermined",
  });
  const [fcmToken, setFcmToken] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [scheduledNotifications, setScheduledNotifications] = useState<
    ScheduledNotification[]
  >([]);

  // ── Vérifier la permission ────────────────────────────────────────────────
  const checkPermission =
    useCallback(async (): Promise<NotificationPermission> => {
      try {
        const { status, canAskAgain } =
          await Notifications.getPermissionsAsync();
        const perm: NotificationPermission = {
          granted: status === "granted",
          canAskAgain: canAskAgain ?? true,
          status: status as NotificationPermission["status"],
        };
        setPermission(perm);
        return perm;
      } catch (err) {
        console.error("[Notifications] checkPermission:", err);
        return { granted: false, canAskAgain: true, status: "denied" };
      }
    }, []);

  // ── Demander la permission ────────────────────────────────────────────────
  const requestPermission =
    useCallback(async (): Promise<NotificationPermission> => {
      setIsLoading(true);
      try {
        const { status, canAskAgain } =
          await Notifications.requestPermissionsAsync({
            ios: { allowAlert: true, allowBadge: true, allowSound: true },
          });
        const perm: NotificationPermission = {
          granted: status === "granted",
          canAskAgain: canAskAgain ?? true,
          status: status as NotificationPermission["status"],
        };
        setPermission(perm);
        return perm;
      } catch (err) {
        console.error("[Notifications] requestPermission:", err);
        return { granted: false, canAskAgain: true, status: "denied" };
      } finally {
        setIsLoading(false);
      }
    }, []);

  // ── Obtenir le token push ─────────────────────────────────────────────────
  //    1er choix : token FCM via Firebase (build natif avec google-services)
  //    Sinon     : token déjà enregistré, puis Expo Push Token, puis token natif
  //    Le cache "push_token" désigne le token connu de l'API (lu à la déconnexion) :
  //    seul registerFCMToken le remplace, après un enregistrement réussi.
  const getFCMToken = useCallback(async (): Promise<string | null> => {
    setIsLoading(true);
    setError(null);
    try {
      const cached = await AsyncStorage.getItem("push_token");

      let token: string | null = await getFirebaseToken();
      if (token) {
        console.log("[Notifications] Token FCM (Firebase) obtenu ✓");
      } else if (cached) {
        setFcmToken(cached);
        return cached;
      }

      if (!token) {
        try {
          // projectId requis pour getExpoPushTokenAsync avec EAS
          const projectId =
            Constants.expoConfig?.extra?.eas?.projectId ??
            (Constants as any).easConfig?.projectId;

          const pushToken = await Notifications.getExpoPushTokenAsync(
            projectId ? { projectId } : {},
          );
          token = pushToken.data; // format : ExponentPushToken[xxxxx]
          console.log("[Notifications] Expo push token obtenu ✓");
        } catch (expoErr) {
          console.warn(
            "[Notifications] getExpoPushTokenAsync échoué, essai token natif:",
            expoErr,
          );
          try {
            const deviceToken = await Notifications.getDevicePushTokenAsync();
            token =
              typeof deviceToken.data === "string"
                ? deviceToken.data
                : JSON.stringify(deviceToken.data);
            console.log("[Notifications] Token FCM natif obtenu ✓");
          } catch (nativeErr) {
            console.error(
              "[Notifications] getDevicePushTokenAsync échoué:",
              nativeErr,
            );
            setError(
              "Impossible d'obtenir le token push. Vérifiez la configuration Firebase.",
            );
          }
        }
      }

      if (token) {
        setFcmToken(token);
        if (!cached) await AsyncStorage.setItem("push_token", token);
      }

      return token;
    } catch (err) {
      console.error("[Notifications] getFCMToken:", err);
      setError("Erreur lors de l'obtention du token de notification");
      return null;
    } finally {
      setIsLoading(false);
    }
  }, []);

  // ── Enregistrer le token auprès de l'API (devices.fcm_token) ─────────────
  //    token : fourni par onTokenRefresh ; sinon on le demande.
  const registerFCMToken = useCallback(
    async (deviceId?: string, refreshedToken?: string): Promise<void> => {
      try {
        const token = refreshedToken ?? (await getFCMToken());
        if (!token) {
          console.warn("[Notifications] Aucun token à enregistrer");
          return;
        }

        const id = deviceId ?? `${Platform.OS}-${Date.now()}`;

        await axiosClient.post("/auth/devices/register", {
          device_id: id,
          fcm_token: token,
          platform: Platform.OS as "ios" | "android",
          push_enabled: true,
          app_version: Constants.expoConfig?.version ?? "1.0.0",
        });

        console.log(
          "[Notifications] Token enregistré côté backend ✓",
          token.substring(0, 40) + "…",
        );

        // L'ancien token (token Expo d'une version précédente, token FCM renouvelé)
        // ne doit plus recevoir les notifications : sinon elles arrivent en double.
        const previous = await AsyncStorage.getItem("push_token");
        await AsyncStorage.setItem("push_token", token);
        setFcmToken(token);
        if (previous && previous !== token) {
          await authApi.unregisterCurrentDevice(previous).catch((e: any) =>
            console.warn("[Notifications] désenregistrement de l'ancien token:", e?.message ?? e),
          );
        }
      } catch (err: any) {
        // 401 = pas encore connecté, on ignore silencieusement
        if (err?.response?.status !== 401) {
          console.error(
            "[Notifications] registerFCMToken:",
            err?.response?.data ?? err,
          );
        }
      }
    },
    [getFCMToken],
  );

  // ── Notification locale immédiate ─────────────────────────────────────────
  const sendLocalNotification = useCallback(
    async (data: NotificationData): Promise<void> => {
      try {
        await Notifications.scheduleNotificationAsync({
          content: {
            title: data.title,
            body: data.body,
            data: data.data ?? {},
            sound: data.sound ?? "default",
          },
          trigger:
            Platform.OS === "android"
              ? ({
                  channelId: ANDROID_DEFAULT_CHANNEL_ID,
                } as Notifications.NotificationTriggerInput)
              : null, // null = immédiat
        });
      } catch (err) {
        console.error("[Notifications] sendLocalNotification:", err);
      }
    },
    [],
  );

  // ── Programmer une notification future ────────────────────────────────────
  const scheduleNotification = useCallback(
    async (
      title: string,
      body: string,
      scheduledTime: Date,
      data?: Record<string, any>,
    ): Promise<string | null> => {
      try {
        const secondsUntil = Math.max(
          1,
          Math.round((scheduledTime.getTime() - Date.now()) / 1000),
        );

        const id = await Notifications.scheduleNotificationAsync({
          content: { title, body, data: data ?? {}, sound: "default" },
          trigger: {
            type: Notifications.SchedulableTriggerInputTypes.TIME_INTERVAL,
            seconds: secondsUntil,
            repeats: false,
          },
        });

        setScheduledNotifications((prev) => [
          ...prev,
          { id, title, body, scheduledTime, data },
        ]);
        return id;
      } catch (err) {
        console.error("[Notifications] scheduleNotification:", err);
        return null;
      }
    },
    [],
  );

  // ── Annuler une notification programmée ──────────────────────────────────
  const cancelScheduledNotification = useCallback(
    async (notificationId: string): Promise<void> => {
      try {
        await Notifications.cancelScheduledNotificationAsync(notificationId);
        setScheduledNotifications((prev) =>
          prev.filter((n) => n.id !== notificationId),
        );
      } catch (err) {
        console.error("[Notifications] cancelScheduledNotification:", err);
      }
    },
    [],
  );

  // ── Tout annuler ─────────────────────────────────────────────────────────
  const clearAllScheduledNotifications =
    useCallback(async (): Promise<void> => {
      try {
        await Notifications.cancelAllScheduledNotificationsAsync();
        setScheduledNotifications([]);
      } catch (err) {
        console.error("[Notifications] clearAll:", err);
      }
    }, []);

  // ── Alerte de demande de permission ──────────────────────────────────────
  const showPermissionAlert = useCallback(() => {
    showWarning(
      "Notifications requises",
      "SmartQ a besoin de vous notifier quand c'est votre tour dans la file d'attente.",
      "Autoriser",
      () => requestPermission(),
      "Annuler",
    );
  }, [requestPermission, showWarning]);

  // ── Initialisation complète ───────────────────────────────────────────────
  const initializeNotifications = useCallback(async (): Promise<void> => {
    setIsLoading(true);
    try {
      // Canaux Android (obligatoire Android 8+)
      if (Platform.OS === "android") {
        await Notifications.setNotificationChannelAsync(
          ANDROID_DEFAULT_CHANNEL_ID,
          {
            name: "SmartQ",
            importance: Notifications.AndroidImportance.MAX,
            vibrationPattern: [0, 250, 250, 250],
            lightColor: "#3B82F6",
            sound: "default",
          },
        );

        // Canal dédié aux appels de tickets : importance maximale, vibration forte,
        // visible sur écran verrouillé (VISIBILITY_PUBLIC).
        await Notifications.setNotificationChannelAsync(
          ANDROID_CALLS_CHANNEL_ID,
          {
            name: "SmartQ — Appel de ticket",
            description:
              "Alerte haute priorité quand votre ticket est appelé au guichet",
            importance: Notifications.AndroidImportance.MAX,
            vibrationPattern: [0, 500, 300, 500, 300, 500],
            lightColor: "#F59E0B",
            sound: "default",
            lockscreenVisibility:
              Notifications.AndroidNotificationVisibility.PUBLIC,
            bypassDnd: false,
          },
        );
      }

      const perm = await checkPermission();

      if (perm.granted) {
        await getFCMToken();
      } else if (perm.canAskAgain) {
        // On ne spam pas l'utilisateur, on laisse l'UI décider quand demander
        console.log("[Notifications] Permission pas encore accordée");
      }
    } catch (err) {
      console.error("[Notifications] initializeNotifications:", err);
    } finally {
      setIsLoading(false);
    }
  }, [checkPermission, getFCMToken]);

  // Le provider racine pilote désormais seul l'initialisation, l'enregistrement
  // du token et la navigation après tap sur une notification. Ce hook reste
  // volontairement sans listeners globaux pour éviter les doublons.

  return {
    permission,
    fcmToken,
    isLoading,
    error,
    scheduledNotifications,
    checkPermission,
    requestPermission,
    getFCMToken,
    registerFCMToken,
    sendLocalNotification,
    scheduleNotification,
    cancelScheduledNotification,
    clearAllScheduledNotifications,
    showPermissionAlert,
    initializeNotifications,
    // Propriétés calculées
    hasPermission: permission.granted,
    canRequestPermission: permission.canAskAgain,
    isInitialized: fcmToken !== null,
  };
};

export default useNotifications;
