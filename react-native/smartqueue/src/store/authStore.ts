import { useEffect, useState } from "react";
import { create } from "zustand";
import { persist, createJSONStorage } from "zustand/middleware";
import AsyncStorage from "@react-native-async-storage/async-storage";
import { authApi, LoginCredentials, RegisterData, User } from "../api/authApi";
import { useTicketStore } from "./ticketStore";
import { signOutOfFirebase } from "../utils/firebaseAuth";

// Types pour le store d'authentification
export interface AuthState {
  // État
  user: User | null;
  token: string | null;
  isAuthenticated: boolean;
  isLoading: boolean;
  error: string | null;

  // Actions
  login: (credentials: LoginCredentials) => Promise<User>;
  register: (data: RegisterData) => Promise<void>;
  logout: () => Promise<void>;
  clearError: () => void;
  setLoading: (loading: boolean) => void;
  updateUser: (user: Partial<User>) => void;
  checkAuth: () => Promise<void>;
  setGoogleAuthData: (user: User, token: string) => void;
}

// Store d'authentification avec Zustand
export const useAuthStore = create<AuthState>()(
  persist(
    (set, get) => ({
      // État initial
      user: null,
      token: null,
      isAuthenticated: false,
      isLoading: false,
      error: null,

      // Action de connexion
      login: async (credentials: LoginCredentials) => {
        set({ isLoading: true, error: null });

        try {
          const response = await authApi.login(credentials);

          console.log(
            "[authStore] login response user:",
            JSON.stringify(response.user, null, 2),
          );
          console.log(
            "[authStore] login response user services:",
            JSON.stringify((response.user as any)?.services),
          );

          set({
            user: response.user,
            token: response.token,
            isAuthenticated: true,
            isLoading: false,
            error: null,
          });
          return response.user;
        } catch (error: any) {
          const errorMessage =
            error.response?.data?.message || "Erreur de connexion";
          set({
            user: null,
            token: null,
            isAuthenticated: false,
            isLoading: false,
            error: errorMessage,
          });
          throw error;
        }
      },

      // Action d'inscription
      register: async (data: RegisterData) => {
        set({ isLoading: true, error: null });

        try {
          const response = await authApi.register(data);

          set({
            user: response.user,
            token: response.token,
            isAuthenticated: true,
            isLoading: false,
            error: null,
          });
        } catch (error: any) {
          const errorMessage =
            error.response?.data?.message || "Erreur d'inscription";
          set({
            user: null,
            token: null,
            isAuthenticated: false,
            isLoading: false,
            error: errorMessage,
          });
          throw error;
        }
      },

      // Action de déconnexion
      logout: async () => {
        try {
          const pushToken = await AsyncStorage.getItem("push_token");

          if (pushToken) {
            try {
              await authApi.unregisterCurrentDevice(pushToken);
            } catch (unregisterError) {
              console.warn("Unregister device API error:", unregisterError);
            }
          }

          await authApi.logout();
        } catch (error) {
          // Ignorer les erreurs de déconnexion côté serveur
          console.warn("Logout API error:", error);
        } finally {
          // Supprimer le token push mis en cache pour qu'il soit re-enregistré
          // au prochain login avec le bon user_id (évite les notifications
          // envoyées au mauvais utilisateur sur un device partagé).
          try {
            await AsyncStorage.removeItem("push_token");
          } catch (e) {
            console.warn("Failed to clear push token on logout:", e);
          }

          // Clear ticket store to prevent stale data from previous user
          useTicketStore.getState().clearActiveTicket();

          // Session Firebase (connexion Google) fermée avec celle de SmartQ
          await signOutOfFirebase();

          set({
            user: null,
            token: null,
            isAuthenticated: false,
            isLoading: false,
            error: null,
          });
        }
      },

      // Effacer les erreurs
      clearError: () => {
        set({ error: null });
      },

      // Définir l'état de chargement
      setLoading: (loading: boolean) => {
        set({ isLoading: loading });
      },

      // Mettre à jour les informations utilisateur
      updateUser: (userData: Partial<User>) => {
        const { user } = get();
        if (user) {
          set({
            user: { ...user, ...userData },
          });
        }
      },

      // Mettre à jour le store après une authentification Google (sans appel API)
      setGoogleAuthData: (user: User, token: string) => {
        set({
          user,
          token,
          isAuthenticated: true,
          isLoading: false,
          error: null,
        });
      },

      // Vérifier l'authentification au démarrage
      checkAuth: async () => {
        const { token } = get();

        if (!token) {
          set({ isAuthenticated: false });
          return;
        }

        set({ isLoading: true });

        try {
          const user = await authApi.me();
          set({
            user,
            isAuthenticated: true,
            isLoading: false,
            error: null,
          });
        } catch {
          // Token invalide, déconnecter
          set({
            user: null,
            token: null,
            isAuthenticated: false,
            isLoading: false,
            error: null,
          });
        }
      },
    }),
    {
      name: "auth-storage",
      storage: createJSONStorage(() => AsyncStorage),
      partialize: (state) => ({
        user: state.user,
        token: state.token,
        isAuthenticated: state.isAuthenticated,
      }),
    },
  ),
);

// Hooks personnalisés pour le store d'authentification
export const useAuth = () => {
  const authStore = useAuthStore();

  return {
    // État
    user: authStore.user,
    token: authStore.token,
    isAuthenticated: authStore.isAuthenticated,
    isLoading: authStore.isLoading,
    error: authStore.error,

    // Actions
    login: authStore.login,
    register: authStore.register,
    logout: authStore.logout,
    clearError: authStore.clearError,
    setLoading: authStore.setLoading,
    updateUser: authStore.updateUser,
    checkAuth: authStore.checkAuth,
    setGoogleAuthData: authStore.setGoogleAuthData,

    // Computed properties
    isLoggedIn: authStore.isAuthenticated && authStore.token !== null,
    userName: authStore.user?.name || "",
    userEmail: authStore.user?.email || "",
    userPhone: authStore.user?.phone || "",
    memberSince: authStore.user?.created_at || "",
  };
};

// La session est relue depuis AsyncStorage de façon asynchrone : au premier
// rendu, isAuthenticated vaut toujours false. Les écrans qui choisissent une
// route au démarrage doivent attendre la fin de cette relecture.
export const useAuthHydrated = (): boolean => {
  const [hydrated, setHydrated] = useState(() =>
    useAuthStore.persist.hasHydrated(),
  );

  useEffect(() => {
    if (useAuthStore.persist.hasHydrated()) {
      setHydrated(true);
      return;
    }
    return useAuthStore.persist.onFinishHydration(() => setHydrated(true));
  }, []);

  return hydrated;
};

export default useAuthStore;
