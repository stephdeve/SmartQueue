/**
 * Bouton officiel « Se connecter avec Apple », affiché seulement sur iOS quand
 * le service est disponible (sinon rien n'est rendu). Apple impose son propre
 * bouton : couleurs et arrondis passent par buttonStyle et cornerRadius.
 */
import React from "react";
import { ActivityIndicator, StyleSheet, View } from "react-native";
import * as AppleAuthentication from "expo-apple-authentication";
import { useAppleAuth } from "../hooks/useAppleAuth";

interface Props {
  /** SIGN_IN sur l'écran de connexion, SIGN_UP sur l'inscription. */
  type?: AppleAuthentication.AppleAuthenticationButtonType;
  isDark?: boolean;
  disabled?: boolean;
  onSuccess: () => void;
  onError: (message: string) => void;
}

export const AppleSignInButton: React.FC<Props> = ({
  type = AppleAuthentication.AppleAuthenticationButtonType.SIGN_IN,
  isDark = false,
  disabled = false,
  onSuccess,
  onError,
}) => {
  const { isAvailable, isLoading, handleAppleLogin } = useAppleAuth();

  if (!isAvailable) return null;

  const onPress = async () => {
    if (disabled || isLoading) return;
    const result = await handleAppleLogin();
    if (result.success) onSuccess();
    else if (!result.cancelled && result.error) onError(result.error);
  };

  return (
    <View style={styles.container} pointerEvents={disabled || isLoading ? "none" : "auto"}>
      <AppleAuthentication.AppleAuthenticationButton
        buttonType={type}
        buttonStyle={
          isDark
            ? AppleAuthentication.AppleAuthenticationButtonStyle.WHITE
            : AppleAuthentication.AppleAuthenticationButtonStyle.BLACK
        }
        cornerRadius={14}
        style={[styles.button, (disabled || isLoading) && styles.dimmed]}
        onPress={onPress}
      />
      {isLoading && <ActivityIndicator style={StyleSheet.absoluteFill} color={isDark ? "#000" : "#fff"} />}
    </View>
  );
};

const styles = StyleSheet.create({
  container: { marginBottom: 12 },
  button: { width: "100%", height: 45 },
  dimmed: { opacity: 0.6 },
});
