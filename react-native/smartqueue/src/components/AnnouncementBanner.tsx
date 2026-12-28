import { Ionicons } from "@expo/vector-icons";
import React from "react";
import { StyleSheet, Text, View } from "react-native";
import type { Announcement, AnnouncementType } from "../api/announcementsApi";
import { useThemeColors } from "../hooks/useThemeColors";

type IconName = React.ComponentProps<typeof Ionicons>["name"];

export const ANNOUNCEMENT_LABELS: Record<AnnouncementType, string> = {
  info: "Information",
  disruption: "Perturbation",
  closure: "Fermeture",
  request: "Demande",
};

export const ANNOUNCEMENT_ICONS: Record<AnnouncementType, IconName> = {
  info: "information-circle",
  disruption: "warning",
  closure: "close-circle",
  request: "clipboard",
};

export const useAnnouncementColor = () => {
  const colors = useThemeColors();
  return (type: AnnouncementType): string =>
    ({
      info: colors.primary,
      disruption: colors.warning,
      closure: colors.danger,
      request: colors.secondary,
    })[type] ?? colors.primary;
};

const formatEnd = (iso: string): string | null => {
  const end = new Date(iso);
  if (Number.isNaN(end.getTime())) return null;
  const now = new Date();
  const time = `${String(end.getHours()).padStart(2, "0")}:${String(end.getMinutes()).padStart(2, "0")}`;
  const sameDay = end.toDateString() === now.toDateString();
  if (sameDay) {
    // Fin de journée : inutile de l'écrire, c'est la durée par défaut
    return end.getHours() === 23 && end.getMinutes() === 59 ? null : `jusqu'à ${time}`;
  }
  const tomorrow = new Date(now);
  tomorrow.setDate(now.getDate() + 1);
  if (end.toDateString() === tomorrow.toDateString()) return `jusqu'à demain ${time}`;
  return `jusqu'au ${end.toLocaleDateString("fr-FR", { day: "numeric", month: "long" })}`;
};

interface Props {
  announcement: Announcement;
  /** Affiche le nom du service quand l'annonce ne concerne qu'un service. */
  showService?: boolean;
  /** Écran d'un ticket déjà pris : rassurer, ce ticket reste valable. */
  forTicketHolder?: boolean;
}

/** Bandeau d'annonce d'un établissement (fiche, ticket en cours). */
export default function AnnouncementBanner({ announcement, showService = true, forTicketHolder = false }: Props) {
  const colors = useThemeColors();
  const colorFor = useAnnouncementColor();
  const tint = colorFor(announcement.type);
  const until = formatEnd(announcement.ends_at);
  const meta = [
    ANNOUNCEMENT_LABELS[announcement.type],
    showService && announcement.service_name ? announcement.service_name : null,
    until,
  ]
    .filter(Boolean)
    .join(" · ");

  return (
    <View
      style={[styles.banner, { backgroundColor: tint + "14", borderColor: tint + "55" }]}
      accessible
      accessibilityRole="alert"
      accessibilityLabel={`${ANNOUNCEMENT_LABELS[announcement.type]} : ${announcement.title}. ${announcement.message}`}
    >
      <View style={[styles.iconWrap, { backgroundColor: tint + "22" }]}>
        <Ionicons name={ANNOUNCEMENT_ICONS[announcement.type]} size={20} color={tint} />
      </View>
      <View style={styles.body}>
        <Text style={[styles.meta, { color: tint }]} numberOfLines={1}>
          {meta}
        </Text>
        <Text style={[styles.title, { color: colors.textPrimary }]}>{announcement.title}</Text>
        <Text style={[styles.message, { color: colors.textSecondary }]}>{announcement.message}</Text>
        {announcement.blocks_tickets && (
          <View style={[styles.chip, { backgroundColor: colors.danger + "18" }]}>
            <Ionicons name="ban" size={12} color={colors.danger} />
            <Text style={[styles.chipText, { color: colors.danger }]}>
              {forTicketHolder ? "Nouveaux tickets suspendus · votre ticket reste valable" : "Prise de ticket suspendue"}
            </Text>
          </View>
        )}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  banner: {
    flexDirection: "row",
    gap: 12,
    padding: 14,
    borderRadius: 14,
    borderWidth: 1,
    marginBottom: 12,
  },
  iconWrap: {
    width: 36,
    height: 36,
    borderRadius: 18,
    alignItems: "center",
    justifyContent: "center",
  },
  body: { flex: 1 },
  meta: { fontSize: 11, fontWeight: "700", textTransform: "uppercase", letterSpacing: 0.4 },
  title: { fontSize: 15, fontWeight: "700", marginTop: 3 },
  message: { fontSize: 13, lineHeight: 19, marginTop: 3 },
  chip: {
    flexDirection: "row",
    alignItems: "center",
    alignSelf: "flex-start",
    maxWidth: "100%",
    gap: 5,
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 8,
    marginTop: 8,
  },
  chipText: { fontSize: 12, fontWeight: "600", flexShrink: 1 },
});
