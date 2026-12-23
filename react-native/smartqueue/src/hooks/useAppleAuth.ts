/**
 * « Se connecter avec Apple » (iOS uniquement, expo-apple-authentication).
 *
 * Apple renvoie un identity token (JWT) que l'API vérifie (signature, expiration,
 * audience) sur POST /api/auth/apple, plus un code d'autorisation à usage unique
 * que l'API échange pour pouvoir révoquer l'accès quand l'usager supprime son
 * compte. Le nom n'est fourni qu'à la toute première autorisation : on le
 * transmet tel quel, l'API ne l'utilise qu'à la création du compte.
 *
 * Nécessite un build natif iOS avec la capacité « Sign in with Apple »
 * (ios.usesAppleSignIn dans app.json).
 */
import { useEffect, useState } from "react";
import { Platform } from "react-native";
import * as AppleAuthentication from "expo-apple-authentication";
import { authApi } from "../api/authApi";
import { useAuth } from "../store/authStore";

export interface AppleAuthResult {
  success: boolean;
  /** true quand l'usager a fermé la feuille Apple : rien à afficher. */
  cancelled?: boolean;
  error?: string;
}

export const useAppleAuth = () => {
  const { setGoogleAuthData } = useAuth();
  const [isAvailable, setIsAvailable] = useState(false);
  const [isLoading, setIsLoading] = useState(false);

  useEffect(() => {
    if (Platform.OS !== "ios") return;
    let active = true;
    AppleAuthentication.isAvailableAsync()
      .then((available) => active && setIsAvailable(available))
      .catch(() => active && setIsAvailable(false));
    return () => {
      active = false;
    };
  }, []);

  const handleAppleLogin = async (): Promise<AppleAuthResult> => {
    setIsLoading(true);
    try {
      const credential = await AppleAuthentication.signInAsync({
        requestedScopes: [
          AppleAuthentication.AppleAuthenticationScope.FULL_NAME,
          AppleAuthentication.AppleAuthenticationScope.EMAIL,
        ],
      });
      if (!credential.identityToken) {
        return { success: false, error: "Apple n'a pas renvoyé de jeton d'identité" };
      }

      const authResponse = await authApi.appleLogin({
        identity_token: credential.identityToken,
        authorization_code: credential.authorizationCode,
        given_name: credential.fullName?.givenName ?? null,
        family_name: credential.fullName?.familyName ?? null,
      });
      // Même mise à jour du store que pour Google : la session est déjà ouverte côté API
      setGoogleAuthData(authResponse.user, authResponse.token);
      return { success: true };
    } catch (error: any) {
      if (error?.code === "ERR_REQUEST_CANCELED") {
        return { success: false, cancelled: true };
      }
      console.warn("[Apple] connexion:", error?.code ?? error?.message);
      return {
        success: false,
        error: error?.response?.data?.message || error?.message || "Échec de la connexion avec Apple",
      };
    } finally {
      setIsLoading(false);
    }
  };

  return { isAvailable, isLoading, handleAppleLogin };
};
