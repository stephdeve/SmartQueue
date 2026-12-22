/**
 * Lien d'un QR code de service : smartq://service/{token}.
 *
 * Ouvert par l'appareil photo du téléphone (le schéma smartq est déclaré dans
 * app.json) ou après une connexion qui reprend un scan en attente. Prend le
 * ticket du jour (ou retrouve celui déjà pris) puis ouvre le suivi en direct.
 * Non connecté : le scan est gardé et repris juste après la connexion.
 */
import { useEffect, useState } from "react";
import { ActivityIndicator, StyleSheet, Text, TouchableOpacity, View } from "react-native";
import { Redirect, router, useLocalSearchParams } from "expo-router";
import { Ionicons } from "@expo/vector-icons";
import axiosClient from "../../src/api/axiosClient";
import { useAuthStore } from "../../src/store/authStore";
import { useTicketStore } from "../../src/store/ticketStore";
import { useThemeColors } from "../../src/hooks/useThemeColors";
import { savePendingScan, serviceTokenFromQr } from "../../src/utils/pendingScan";

type Failure = { title: string; message: string };

export default function ServiceQrLink() {
  const colors = useThemeColors();
  const { token } = useLocalSearchParams<{ token: string }>();
  const content = `smartq://service/${token ?? ""}`;
  const validToken = serviceTokenFromQr(content) !== null;

  // La session est relue depuis le stockage au lancement : attendre la fin
  // avant de décider (sinon un lien ouvert à froid renverrait vers la connexion).
  const [hydrated, setHydrated] = useState(useAuthStore.persist.hasHydrated());
  useEffect(() => {
    const unsubscribe = useAuthStore.persist.onFinishHydration(() => setHydrated(true));
    setHydrated(useAuthStore.persist.hasHydrated());
    return unsubscribe;
  }, []);

  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const role = useAuthStore((s) => s.user?.role);
  const [failure, setFailure] = useState<Failure | null>(null);
  const [needsLogin, setNeedsLogin] = useState(false);

  useEffect(() => {
    if (!hydrated || !validToken) return;
    if (!isAuthenticated) {
      savePendingScan(content).finally(() => setNeedsLogin(true));
      return;
    }
    if (role === "agent" || role === "admin") return;

    let cancelled = false;
    (async () => {
      try {
        const { data } = await axiosClient.post("/qr-scan", { qr_content: content });
        if (cancelled) return;
        await useTicketStore.getState().fetchActiveTicket().catch(() => undefined);
        const ticketId = data?.ticket?.id;
        router.replace(ticketId ? `/live-ticket?ticketId=${ticketId}` : "/(tabs)/tickets");
      } catch (error: any) {
        if (cancelled) return;
        const status = error?.response?.status;
        const body = error?.response?.data ?? {};
        if (status === 401) {
          await savePendingScan(content);
          setNeedsLogin(true);
        } else if (body.service_status === "closed") {
          setFailure({ title: "File fermée", message: body.message || "La file d'attente est actuellement fermée." });
        } else if (status === 404) {
          setFailure({ title: "Service introuvable", message: "Ce QR code ne correspond plus à aucun service." });
        } else {
          setFailure({ title: "Ticket non créé", message: body.message || "Vérifiez votre connexion puis scannez à nouveau le QR code." });
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [hydrated, validToken, isAuthenticated, role, content]);

  if (!validToken) {
    return <Redirect href="/(tabs)/scan" />;
  }
  if (needsLogin) {
    return <Redirect href="/login" />;
  }
  if (hydrated && isAuthenticated && (role === "agent" || role === "admin")) {
    return <Redirect href="/agent" />;
  }

  return (
    <View style={[styles.container, { backgroundColor: colors.background }]}>
      {failure ? (
        <>
          <Ionicons name="alert-circle-outline" size={56} color={colors.danger} />
          <Text style={[styles.title, { color: colors.textPrimary }]}>{failure.title}</Text>
          <Text style={[styles.message, { color: colors.textSecondary }]}>{failure.message}</Text>
          <TouchableOpacity
            style={[styles.button, { backgroundColor: colors.primary }]}
            onPress={() => router.replace("/(tabs)")}
            accessibilityRole="button"
          >
            <Text style={styles.buttonText}>Retour à l&apos;accueil</Text>
          </TouchableOpacity>
        </>
      ) : (
        <>
          <ActivityIndicator size="large" color={colors.primary} />
          <Text style={[styles.message, { color: colors.textSecondary }]}>Prise de votre ticket…</Text>
        </>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, alignItems: "center", justifyContent: "center", padding: 32, gap: 12 },
  title: { fontSize: 20, fontWeight: "700", textAlign: "center" },
  message: { fontSize: 15, textAlign: "center", lineHeight: 21 },
  button: { marginTop: 12, paddingHorizontal: 24, paddingVertical: 12, borderRadius: 12 },
  buttonText: { color: "#FFFFFF", fontSize: 16, fontWeight: "600" },
});
