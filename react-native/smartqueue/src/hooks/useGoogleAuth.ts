/**
 * Connexion Google native (@react-native-google-signin/google-signin).
 *
 * Le SDK Google du téléphone fournit un ID token dont l'audience est le client
 * Web ; l'API le vérifie (signature, expiration, audience) avant d'ouvrir la
 * session. Les identifiants OAuth ci-dessous sont publics (pas des secrets) ;
 * le client Android est reconnu par Google au package et au SHA-1 de la clé de
 * signature déclarés dans Google Cloud.
 *
 * Nécessite un build natif (client de développement ou APK/AAB), pas Expo Go.
 */
import { useState } from "react";
import { Platform } from "react-native";
import {
  GoogleSignin,
  isErrorWithCode,
  isSuccessResponse,
  statusCodes,
} from "@react-native-google-signin/google-signin";
import { authApi } from "../api/authApi";
import { useAuth } from "../store/authStore";

const WEB_CLIENT_ID =
  process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ||
  "549011846244-7csqkt0jb8ltrsn82aicmur9t16gcgjg.apps.googleusercontent.com";
const IOS_CLIENT_ID =
  process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ||
  "549011846244-nim8slhg25jfd2qk1fb9mfobdio4o2h8.apps.googleusercontent.com";

export interface GoogleAuthResult {
  success: boolean;
  error?: string;
}

const CANCELLED = "Connexion Google annulée";

let configured = false;

/** ID token Google, ou null si l'usager a fermé la fenêtre de choix du compte. */
async function requestGoogleIdToken(): Promise<string | null> {
  if (!configured) {
    GoogleSignin.configure({ webClientId: WEB_CLIENT_ID, iosClientId: IOS_CLIENT_ID });
    configured = true;
  }
  if (Platform.OS === "android") {
    await GoogleSignin.hasPlayServices({ showPlayServicesUpdateDialog: true });
  }
  // Toujours proposer le choix du compte (plusieurs comptes Google sur le téléphone)
  await GoogleSignin.signOut().catch(() => null);

  const response = await GoogleSignin.signIn();
  if (!isSuccessResponse(response)) return null;

  const idToken = response.data.idToken ?? (await GoogleSignin.getTokens()).idToken;
  if (!idToken) throw new Error("Google n'a pas renvoyé de jeton d'identité");
  return idToken;
}

function toResult(error: any): GoogleAuthResult {
  if (isErrorWithCode(error)) {
    switch (error.code) {
      case statusCodes.SIGN_IN_CANCELLED:
        return { success: false, error: CANCELLED };
      case statusCodes.IN_PROGRESS:
        return { success: false, error: "Connexion Google déjà en cours" };
      case statusCodes.PLAY_SERVICES_NOT_AVAILABLE:
        return { success: false, error: "Google Play Services indisponible ou à mettre à jour" };
    }
  }
  return {
    success: false,
    error: error?.response?.data?.message || error?.message || "Échec de la connexion Google",
  };
}

export const useGoogleAuth = () => {
  const { setGoogleAuthData } = useAuth();
  const [isLoading, setIsLoading] = useState(false);

  const run = async (
    send: (idToken: string) => ReturnType<typeof authApi.googleLogin>,
  ): Promise<GoogleAuthResult> => {
    setIsLoading(true);
    try {
      const idToken = await requestGoogleIdToken();
      if (!idToken) return { success: false, error: CANCELLED };
      const authResponse = await send(idToken);
      // Met à jour le store sans relancer d'appel de connexion
      setGoogleAuthData(authResponse.user, authResponse.token);
      return { success: true };
    } catch (error: any) {
      console.warn("[Google] connexion:", error?.code ?? error?.message);
      return toResult(error);
    } finally {
      setIsLoading(false);
    }
  };

  const handleGoogleLogin = () => run((idToken) => authApi.googleLogin({ id_token: idToken }));

  const handleGoogleRegister = (phone?: string) =>
    run((idToken) => authApi.googleRegister({ id_token: idToken }, phone));

  return { isLoading, handleGoogleLogin, handleGoogleRegister };
};
