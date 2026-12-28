import { Ionicons } from "@expo/vector-icons";
import { useFocusEffect } from "@react-navigation/native";
import { router, useLocalSearchParams } from "expo-router";
import { useCallback, useEffect, useState } from "react";
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Switch,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";
import {
  announcementsApi,
  AnnouncementType,
  PushAudience,
  StaffAnnouncement,
  StaffService,
} from "../../src/api/announcementsApi";
import AnnouncementBanner, {
  ANNOUNCEMENT_ICONS,
  ANNOUNCEMENT_LABELS,
  useAnnouncementColor,
} from "../../src/components/AnnouncementBanner";
import { useCustomAlert } from "../../src/hooks/useCustomAlert";
import { useThemeColors } from "../../src/hooks/useThemeColors";
import { useAuth } from "../../src/store/authStore";
import { getApiErrorMessage } from "../../src/utils/errors";

/**
 * Annonces aux clients, depuis l'espace agent.
 *
 * Même règles que la page du tableau de bord (le serveur les applique) : un agent
 * publie pour ses services, l'admin aussi pour tout l'établissement ; seule une
 * perturbation ou une fermeture peut suspendre la prise de ticket. Ici l'annonce
 * commence tout de suite ; la programmer se fait depuis le site.
 */

const TYPES: { type: AnnouncementType; hint: string }[] = [
  { type: "info", hint: "Horaires, nouveauté…" },
  { type: "disruption", hint: "Panne réseau, retard…" },
  { type: "closure", hint: "Service ou agence fermés" },
  { type: "request", hint: "Pièce à apporter…" },
];

type Duration = "endOfDay" | "1h" | "2h" | "4h" | "tomorrow";

const DURATIONS: { value: Duration; label: string }[] = [
  { value: "endOfDay", label: "Fin de journée" },
  { value: "1h", label: "1 heure" },
  { value: "2h", label: "2 heures" },
  { value: "4h", label: "4 heures" },
  { value: "tomorrow", label: "Demain soir" },
];

/** Fin de l'annonce ; undefined = fin de journée, calculée par le serveur. */
const endsAtFor = (d: Duration): string | undefined => {
  const hours = { "1h": 1, "2h": 2, "4h": 4 } as Record<string, number>;
  if (hours[d]) return new Date(Date.now() + hours[d] * 3600_000).toISOString();
  if (d === "tomorrow") {
    const t = new Date();
    t.setDate(t.getDate() + 1);
    t.setHours(23, 59, 0, 0);
    return t.toISOString();
  }
  return undefined;
};

const ALL = "all" as const;
type Target = number | typeof ALL;

type ChipProps = {
  active: boolean;
  label: string;
  onPress: () => void;
  colors: ReturnType<typeof useThemeColors>;
};

const Chip = ({ active, label, onPress, colors }: ChipProps) => (
  <TouchableOpacity
    onPress={onPress}
    style={[
      styles.chip,
      { borderColor: active ? colors.primary : colors.border, backgroundColor: active ? colors.primary + "15" : colors.surface },
    ]}
    accessibilityRole="radio"
    accessibilityState={{ selected: active }}
  >
    <Text style={[styles.chipText, { color: active ? colors.primary : colors.textPrimary }]}>{label}</Text>
  </TouchableOpacity>
);

export default function AgentAnnouncements() {
  const colors = useThemeColors();
  const colorFor = useAnnouncementColor();
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";
  const params = useLocalSearchParams<{ serviceId?: string }>();
  const { AlertComponent, showError, showSuccess, showWarning } = useCustomAlert();

  const [services, setServices] = useState<StaffService[]>([]);
  const [current, setCurrent] = useState<StaffAnnouncement[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [formOpen, setFormOpen] = useState(false);

  const [type, setType] = useState<AnnouncementType>("disruption");
  const [target, setTarget] = useState<Target | null>(null);
  const [title, setTitle] = useState("");
  const [message, setMessage] = useState("");
  const [duration, setDuration] = useState<Duration>("endOfDay");
  const [blocks, setBlocks] = useState(false);
  const [push, setPush] = useState<PushAudience>("today");
  const [counts, setCounts] = useState<{ today: number | null; all: number | null }>({ today: null, all: null });
  const [publishing, setPublishing] = useState(false);

  const canBlock = type === "disruption" || type === "closure";

  const load = useCallback(async () => {
    try {
      const [svc, list] = await Promise.all([announcementsApi.services(), announcementsApi.listCurrent()]);
      setServices(svc);
      setCurrent(list);
      setTarget(prev => {
        if (prev !== null) return prev;
        const fromParam = Number(params.serviceId);
        if (fromParam && svc.some(s => s.id === fromParam)) return fromParam;
        if (isAdmin) return ALL;
        return svc[0]?.id ?? null;
      });
    } catch (error) {
      showError("Erreur", getApiErrorMessage(error, "Impossible de charger les annonces."));
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [isAdmin, params.serviceId, showError]);

  useFocusEffect(
    useCallback(() => {
      load();
    }, [load]),
  );

  useEffect(() => {
    if (!canBlock) setBlocks(false);
  }, [canBlock]);

  // Nombre de clients qui recevraient la notification, pour la cible choisie
  useEffect(() => {
    if (target === null || !formOpen) return;
    let cancelled = false;
    const serviceId = target === ALL ? null : target;
    Promise.all([
      announcementsApi.audienceCount(serviceId, "today").catch(() => null),
      announcementsApi.audienceCount(serviceId, "all").catch(() => null),
    ]).then(([today, all]) => {
      if (!cancelled) setCounts({ today, all });
    });
    return () => {
      cancelled = true;
    };
  }, [target, formOpen]);

  const resetForm = () => {
    setType("disruption");
    setTitle("");
    setMessage("");
    setDuration("endOfDay");
    setBlocks(false);
    setPush("today");
  };

  const publish = async () => {
    if (target === null) {
      showError("Service requis", "Choisissez le service concerné.");
      return;
    }
    if (!title.trim() || !message.trim()) {
      showError("Annonce incomplète", "Donnez un titre et un message à votre annonce.");
      return;
    }
    setPublishing(true);
    try {
      await announcementsApi.create({
        type,
        title: title.trim(),
        message: message.trim(),
        service_id: target === ALL ? null : target,
        ends_at: endsAtFor(duration),
        blocks_tickets: canBlock && blocks,
        push_audience: push,
      });
      resetForm();
      setFormOpen(false);
      await load();
      showSuccess(
        "Annonce publiée",
        push === "none"
          ? "Elle est visible dans l'application dès maintenant."
          : "Elle est visible dans l'application et les clients concernés vont recevoir une notification.",
      );
    } catch (error) {
      showError("Publication impossible", getApiErrorMessage(error, "L'annonce n'a pas pu être publiée."));
    } finally {
      setPublishing(false);
    }
  };

  const confirmEnd = (a: StaffAnnouncement) => {
    showWarning(
      "Terminer l'annonce ?",
      a.blocks_tickets
        ? `« ${a.title} » disparaîtra de l'application et la prise de ticket reprendra.`
        : `« ${a.title} » disparaîtra de l'application.`,
      "Terminer",
      async () => {
        try {
          await announcementsApi.end(a.id);
          setCurrent(prev => prev.filter(x => x.id !== a.id));
        } catch (error) {
          showError("Erreur", getApiErrorMessage(error, "Impossible de terminer l'annonce."));
        }
      },
      "Annuler",
    );
  };

  const targetName =
    target === ALL ? "tout l'établissement" : services.find(s => s.id === target)?.name ?? "ce service";

  const renderCurrent = (a: StaffAnnouncement) => (
    <View key={a.id} style={styles.currentItem}>
      <AnnouncementBanner announcement={a} />
      <View style={styles.currentFooter}>
        <View
          style={[
            styles.stateBadge,
            { backgroundColor: (a.state === "active" ? colors.success : colors.primary) + "18" },
          ]}
        >
          <Text style={[styles.stateText, { color: a.state === "active" ? colors.success : colors.primary }]}>
            {a.state === "active" ? "En cours" : "Programmée"}
          </Text>
        </View>
        <Text style={[styles.footerText, { color: colors.textSecondary }]} numberOfLines={1}>
          {a.push_audience === "none"
            ? "Sans notification"
            : a.push_sent_at
              ? `Notifiée à ${a.push_recipients} client${a.push_recipients > 1 ? "s" : ""}`
              : "Notification à venir"}
          {a.author ? ` · ${a.author.name}` : ""}
        </Text>
        {a.can_manage && (
          <TouchableOpacity
            onPress={() => confirmEnd(a)}
            style={[styles.endButton, { borderColor: colors.danger + "60" }]}
            accessibilityRole="button"
            accessibilityLabel={`Terminer l'annonce ${a.title}`}
          >
            <Text style={[styles.endText, { color: colors.danger }]}>Terminer</Text>
          </TouchableOpacity>
        )}
      </View>
    </View>
  );

  const pushOption = (value: PushAudience, label: string, count: number | null) => {
    const active = push === value;
    return (
      <TouchableOpacity
        key={value}
        onPress={() => setPush(value)}
        style={[styles.radioRow, { borderColor: active ? colors.primary : colors.border }]}
        accessibilityRole="radio"
        accessibilityState={{ selected: active }}
      >
        <Ionicons name={active ? "radio-button-on" : "radio-button-off"} size={20} color={active ? colors.primary : colors.textTertiary} />
        <Text style={[styles.radioLabel, { color: colors.textPrimary }]}>{label}</Text>
        {count !== null && (
          <Text style={[styles.radioCount, { color: colors.textSecondary }]}>
            {count} client{count > 1 ? "s" : ""}
          </Text>
        )}
      </TouchableOpacity>
    );
  };

  return (
    <View style={[styles.container, { backgroundColor: colors.background }]}>
      <View style={[styles.header, { borderBottomColor: colors.border }]}>
        <TouchableOpacity onPress={() => router.back()} style={styles.backButton} accessibilityLabel="Retour">
          <Ionicons name="arrow-back" size={24} color={colors.textPrimary} />
        </TouchableOpacity>
        <View style={styles.headerContent}>
          <Ionicons name="chatbox-ellipses" size={22} color={colors.warning} />
          <Text style={[styles.headerTitle, { color: colors.textPrimary }]}>Annonces aux clients</Text>
        </View>
      </View>

      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === "ios" ? "padding" : undefined}>
        <ScrollView
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); load(); }} tintColor={colors.primary} />}
        >
          {loading ? (
            <ActivityIndicator style={{ marginTop: 40 }} color={colors.primary} />
          ) : (
            <>
              {!formOpen ? (
                <TouchableOpacity
                  style={[styles.newButton, { backgroundColor: colors.primary }]}
                  onPress={() => setFormOpen(true)}
                  disabled={services.length === 0 && !isAdmin}
                >
                  <Ionicons name="add-circle-outline" size={22} color="#FFF" />
                  <Text style={styles.newButtonText}>Nouvelle annonce</Text>
                </TouchableOpacity>
              ) : (
                <View style={[styles.form, { backgroundColor: colors.surface, borderColor: colors.border }]}>
                  <Text style={[styles.label, { color: colors.textPrimary }]}>Type</Text>
                  <View style={styles.typeGrid}>
                    {TYPES.map(({ type: t, hint }) => {
                      const active = t === type;
                      const tint = colorFor(t);
                      return (
                        <TouchableOpacity
                          key={t}
                          onPress={() => setType(t)}
                          style={[
                            styles.typeCard,
                            { borderColor: active ? tint : colors.border, backgroundColor: active ? tint + "14" : colors.surface },
                          ]}
                          accessibilityRole="radio"
                          accessibilityState={{ selected: active }}
                        >
                          <Ionicons name={ANNOUNCEMENT_ICONS[t]} size={20} color={tint} />
                          <Text style={[styles.typeLabel, { color: colors.textPrimary }]}>{ANNOUNCEMENT_LABELS[t]}</Text>
                          <Text style={[styles.typeHint, { color: colors.textSecondary }]} numberOfLines={1}>{hint}</Text>
                        </TouchableOpacity>
                      );
                    })}
                  </View>

                  <Text style={[styles.label, { color: colors.textPrimary }]}>Concerne</Text>
                  <View style={styles.chipRow}>
                    {isAdmin && <Chip colors={colors} active={target === ALL} label="Tout l'établissement" onPress={() => setTarget(ALL)} />}
                    {services.map(s => (
                      <Chip key={s.id} colors={colors} active={target === s.id} label={s.name} onPress={() => setTarget(s.id)} />
                    ))}
                  </View>

                  <Text style={[styles.label, { color: colors.textPrimary }]}>Titre</Text>
                  <TextInput
                    value={title}
                    onChangeText={setTitle}
                    maxLength={120}
                    placeholder="Ex. : Réseau en panne"
                    placeholderTextColor={colors.textTertiary}
                    style={[styles.input, { color: colors.textPrimary, borderColor: colors.border, backgroundColor: colors.background }]}
                  />
                  <Text style={[styles.counter, { color: colors.textTertiary }]}>{title.length}/120</Text>

                  <Text style={[styles.label, { color: colors.textPrimary }]}>Message</Text>
                  <TextInput
                    value={message}
                    onChangeText={setMessage}
                    maxLength={500}
                    multiline
                    placeholder="Ce qui se passe, et ce que les clients doivent faire."
                    placeholderTextColor={colors.textTertiary}
                    style={[styles.input, styles.textarea, { color: colors.textPrimary, borderColor: colors.border, backgroundColor: colors.background }]}
                  />
                  <Text style={[styles.counter, { color: colors.textTertiary }]}>{message.length}/500</Text>

                  <Text style={[styles.label, { color: colors.textPrimary }]}>Jusqu'à</Text>
                  <View style={styles.chipRow}>
                    {DURATIONS.map(d => (
                      <Chip key={d.value} colors={colors} active={duration === d.value} label={d.label} onPress={() => setDuration(d.value)} />
                    ))}
                  </View>

                  <View style={[styles.switchRow, { opacity: canBlock ? 1 : 0.5 }]}>
                    <View style={{ flex: 1 }}>
                      <Text style={[styles.switchLabel, { color: colors.textPrimary }]}>Suspendre la prise de ticket</Text>
                      <Text style={[styles.switchHint, { color: colors.textSecondary }]}>
                        {canBlock
                          ? `Plus aucun ticket pour ${targetName} tant que l'annonce est en cours.`
                          : "Réservé aux perturbations et fermetures."}
                      </Text>
                    </View>
                    <Switch
                      value={blocks}
                      onValueChange={setBlocks}
                      disabled={!canBlock}
                      trackColor={{ true: colors.danger, false: colors.border }}
                      accessibilityLabel="Suspendre la prise de ticket"
                    />
                  </View>

                  <Text style={[styles.label, { color: colors.textPrimary }]}>Notification</Text>
                  {pushOption("none", "Aucune", null)}
                  {pushOption("today", "Clients qui ont un ticket aujourd'hui", counts.today)}
                  {pushOption("all", "Clients habituels (30 jours, favoris)", counts.all)}

                  <View style={styles.formActions}>
                    <TouchableOpacity
                      onPress={() => { resetForm(); setFormOpen(false); }}
                      style={[styles.cancelButton, { borderColor: colors.border }]}
                      disabled={publishing}
                    >
                      <Text style={[styles.cancelText, { color: colors.textPrimary }]}>Annuler</Text>
                    </TouchableOpacity>
                    <TouchableOpacity
                      onPress={publish}
                      style={[styles.publishButton, { backgroundColor: colors.primary, opacity: publishing ? 0.6 : 1 }]}
                      disabled={publishing}
                    >
                      {publishing ? <ActivityIndicator color="#FFF" /> : <Text style={styles.publishText}>Publier</Text>}
                    </TouchableOpacity>
                  </View>
                </View>
              )}

              <Text style={[styles.sectionTitle, { color: colors.textPrimary }]}>En cours et programmées</Text>
              {current.length === 0 ? (
                <View style={[styles.empty, { backgroundColor: colors.surface, borderColor: colors.border }]}>
                  <Ionicons name="checkmark-circle-outline" size={28} color={colors.textTertiary} />
                  <Text style={[styles.emptyText, { color: colors.textSecondary }]}>Aucune annonce en cours.</Text>
                </View>
              ) : (
                current.map(renderCurrent)
              )}
            </>
          )}
        </ScrollView>
      </KeyboardAvoidingView>
      {AlertComponent}
    </View>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  header: { flexDirection: "row", alignItems: "center", padding: 16, paddingTop: 60, borderBottomWidth: 1 },
  backButton: { padding: 8 },
  headerContent: { flex: 1, flexDirection: "row", alignItems: "center", marginLeft: 8, gap: 8 },
  headerTitle: { fontSize: 18, fontWeight: "600" },
  content: { padding: 16, paddingBottom: 120 },

  newButton: { flexDirection: "row", alignItems: "center", justifyContent: "center", gap: 8, paddingVertical: 14, borderRadius: 14 },
  newButtonText: { color: "#FFF", fontSize: 15, fontWeight: "700" },

  form: { borderWidth: 1, borderRadius: 16, padding: 14 },
  label: { fontSize: 13, fontWeight: "700", marginTop: 14, marginBottom: 8 },
  typeGrid: { flexDirection: "row", flexWrap: "wrap", gap: 8 },
  typeCard: { width: "48%", flexGrow: 1, borderWidth: 1.5, borderRadius: 12, padding: 10, gap: 2 },
  typeLabel: { fontSize: 14, fontWeight: "700", marginTop: 4 },
  typeHint: { fontSize: 11 },
  chipRow: { flexDirection: "row", flexWrap: "wrap", gap: 8 },
  chip: { borderWidth: 1.5, borderRadius: 18, paddingHorizontal: 12, paddingVertical: 7 },
  chipText: { fontSize: 13, fontWeight: "600" },
  input: { borderWidth: 1, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 10, fontSize: 15 },
  textarea: { minHeight: 90, textAlignVertical: "top" },
  counter: { fontSize: 11, textAlign: "right", marginTop: 4 },
  switchRow: { flexDirection: "row", alignItems: "center", gap: 12, marginTop: 16 },
  switchLabel: { fontSize: 14, fontWeight: "700" },
  switchHint: { fontSize: 12, marginTop: 2, lineHeight: 16 },
  radioRow: { flexDirection: "row", alignItems: "center", gap: 10, borderWidth: 1, borderRadius: 10, padding: 11, marginBottom: 8 },
  radioLabel: { flex: 1, fontSize: 14 },
  radioCount: { fontSize: 12, fontWeight: "600" },
  formActions: { flexDirection: "row", gap: 10, marginTop: 12 },
  cancelButton: { flex: 1, borderWidth: 1, borderRadius: 12, paddingVertical: 13, alignItems: "center" },
  cancelText: { fontSize: 15, fontWeight: "600" },
  publishButton: { flex: 2, borderRadius: 12, paddingVertical: 13, alignItems: "center", justifyContent: "center" },
  publishText: { color: "#FFF", fontSize: 15, fontWeight: "700" },

  sectionTitle: { fontSize: 16, fontWeight: "700", marginTop: 24, marginBottom: 12 },
  currentItem: { marginBottom: 14 },
  currentFooter: { flexDirection: "row", alignItems: "center", gap: 8, marginTop: -4 },
  stateBadge: { paddingHorizontal: 8, paddingVertical: 3, borderRadius: 8 },
  stateText: { fontSize: 11, fontWeight: "700" },
  footerText: { flex: 1, fontSize: 12 },
  endButton: { borderWidth: 1, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 6 },
  endText: { fontSize: 13, fontWeight: "700" },
  empty: { alignItems: "center", padding: 20, borderRadius: 14, borderWidth: 1, gap: 8 },
  emptyText: { fontSize: 14 },
});
