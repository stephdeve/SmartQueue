import axiosClient from "./axiosClient";

/**
 * Annonces des établissements (panne, fermeture, demande aux clients…).
 *
 * Côté client, elles arrivent avec la fiche d'un établissement, d'un service et le
 * ticket en cours (champ `announcements`). Côté personnel (agent, admin), elles se
 * gèrent par /announcements.
 */
export type AnnouncementType = "info" | "disruption" | "closure" | "request";
export type PushAudience = "none" | "today" | "all";

export interface Announcement {
  id: number;
  establishment_id: number;
  service_id: number | null;
  service_name: string | null;
  type: AnnouncementType;
  title: string;
  message: string;
  blocks_tickets: boolean;
  starts_at: string;
  ends_at: string;
}

export interface StaffAnnouncement extends Announcement {
  state: "active" | "scheduled" | "ended";
  ended_at: string | null;
  push_audience: PushAudience;
  push_sent_at: string | null;
  push_recipients: number;
  author: { id: number; name: string } | null;
  can_manage: boolean;
}

export interface NewAnnouncement {
  type: AnnouncementType;
  title: string;
  message: string;
  /** null : tout l'établissement (réservé à l'admin). */
  service_id: number | null;
  ends_at?: string;
  blocks_tickets: boolean;
  push_audience: PushAudience;
}

/** De la plus grave à la moins grave : c'est la première qu'on met en avant. */
const SEVERITY: AnnouncementType[] = ["closure", "disruption", "request", "info"];

/** Copie triée de la plus grave à la moins grave (fermeture d'abord). */
export const bySeverity = <T extends Announcement>(list?: T[] | null): T[] =>
  [...(list ?? [])].sort((a, b) => SEVERITY.indexOf(a.type) - SEVERITY.indexOf(b.type));

export const mostSevere = (list?: Announcement[] | null): Announcement | null => bySeverity(list)[0] ?? null;

/** Annonce active qui suspend la prise de ticket pour ce service, s'il y en a une. */
export const suspensionFor = (
  list: Announcement[] | null | undefined,
  serviceId: number | null | undefined,
): Announcement | null =>
  (list ?? []).find((a) => a.blocks_tickets && (a.service_id === null || a.service_id === serviceId)) ?? null;

/**
 * Fiche à ouvrir quand on touche la notification d'une annonce (push ou liste des
 * notifications) ; null si ce n'est pas une annonce.
 */
export const announcementRoute = (data: Record<string, any> | null | undefined) => {
  if (!data || data.category !== "announcement" || !data.establishment_id) return null;
  return {
    pathname: "/service-details" as const,
    params: {
      establishmentId: String(data.establishment_id),
      serviceId: data.service_id ? String(data.service_id) : "",
      fromQr: "false",
    },
  };
};

export interface StaffService {
  id: number;
  name: string;
  status: string;
}

export const announcementsApi = {
  /** Services que la personne connectée peut cibler (ses services, ou tous pour l'admin). */
  services: async (): Promise<StaffService[]> => {
    const response = await axiosClient.get("/agent/services");
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  listCurrent: async (): Promise<StaffAnnouncement[]> => {
    const response = await axiosClient.get("/announcements", { params: { state: "current", per_page: 50 } });
    return Array.isArray(response.data?.data) ? response.data.data : [];
  },

  audienceCount: async (serviceId: number | null, pushAudience: PushAudience): Promise<number | null> => {
    const params: Record<string, string | number> = { push_audience: pushAudience };
    if (serviceId !== null) params.service_id = serviceId;
    const response = await axiosClient.get("/announcements/audience", { params });
    return typeof response.data?.count === "number" ? response.data.count : null;
  },

  create: async (data: NewAnnouncement): Promise<StaffAnnouncement> => {
    const response = await axiosClient.post("/announcements", data);
    return response.data?.data;
  },

  end: async (id: number): Promise<void> => {
    await axiosClient.post(`/announcements/${id}/end`);
  },
};

export default announcementsApi;
