/**
 * Connexion Google : SDK Google du téléphone (@react-native-google-signin),
 * puis Firebase Authentication.
 *
 * Le SDK Google fournit un ID token dont l'audience est le client Web du projet
 * Firebase. L'app connecte l'usager à Firebase avec ce jeton, puis envoie l'ID
 * token Firebase à l'API, qui le vérifie (signature, expiration, projet) avant
 * d'ouvrir la session. Dans un build sans Firebase, l'ID token Google part
 * directement à l'API (POST /auth/google).
 *
 * Les identifiants OAuth sont publics (pas des secrets) et viennent des fichiers
 * Firebase (app.config.js) ; le client Android est reconnu par Google au package
 * et au SHA-1 de la clé de signature déclarés dans Firebase.
 *
 * Nécessite un build natif (client de développement ou APK/AAB), pas Expo Go.
 */
import { useState } from "react";
import { Platform } from "react-native";
import Constants from "expo-constants";
import {
  GoogleSignin,
  isErrorWithCode,
  isSuccessResponse,
  statusCodes,
} from "@react-native-google-signin/google-signin";
import { authApi } from "../api/authApi";
import { useAuth } from "../store/authStore";
import { firebaseAuthAvailable, firebaseIdTokenFromGoogle } from "../utils/firebaseAuth";

const extra = (Constants.expoConfig?.extra ?? {}) as {
  googleWebClientId?: string;
  googleIosClientId?: string;
};

const WEB_CLIENT_ID =
  extra.googleWebClientId ||
  process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ||
  "549011846244-7csqkt0jb8ltrsn82aicmur9t16gcgjg.apps.googleusercontent.com";
const IOS_CLIENT_ID =
  extra.googleIosClientId ||
  process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ||
  "549011846244-nim8slhg25jfd2qk1fb9mfobdio4o2h8.apps.googleusercontent.com";

/** Messages des refus de Firebase Authentication (codes auth/…). */
const FIREBASE_ERRORS: Record<string, string> = {
  "auth/network-request-failed": "Pas de connexion internet. Réessayez.",
  "auth/user-disabled": "Ce compte a été désactivé.",
  "auth/operation-not-allowed": "La connexion Google n'est pas activée dans Firebase.",
  "auth/invalid-credential": "Connexion Google refusée par Firebase. Réessayez.",
  "auth/too-many-requests": "Trop de tentatives. Réessayez dans quelques minutes.",
};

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
  if (typeof error?.code === "string" && FIREBASE_ERRORS[error.code]) {
    return { success: false, error: FIREBASE_ERRORS[error.code] };
  }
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

  // Firebase présent : ID token Firebase à l'API ; sinon, ID token Google direct
  const send = async (googleIdToken: string, register: boolean, phone?: string) => {
    if (firebaseAuthAvailable()) {
      return authApi.firebaseLogin(await firebaseIdTokenFromGoogle(googleIdToken), phone);
    }
    return register
      ? authApi.googleRegister({ id_token: googleIdToken }, phone)
      : authApi.googleLogin({ id_token: googleIdToken });
  };

  const handleGoogleLogin = () => run((idToken) => send(idToken, false));

  const handleGoogleRegister = (phone?: string) => run((idToken) => send(idToken, true, phone));

  return { isLoading, handleGoogleLogin, handleGoogleRegister };
};
