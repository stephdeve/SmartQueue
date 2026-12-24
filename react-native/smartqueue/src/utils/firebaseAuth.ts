/**
 * Connexion Google par Firebase Authentication (@react-native-firebase/auth).
 *
 * L'app obtient d'abord un ID token Google (SDK Google du téléphone), connecte
 * l'usager à Firebase avec ce jeton, puis envoie à l'API l'ID token Firebase,
 * vérifié sur le serveur (POST /auth/firebase). L'usager apparaît ainsi dans
 * l'onglet « Utilisateurs » de Firebase Authentication.
 *
 * Le module natif n'existe que dans un build construit avec les fichiers
 * Firebase (app.config.js). Ailleurs, firebaseAuthAvailable() renvoie false et
 * l'app garde la connexion Google directe (POST /auth/google).
 */
type AuthModule = typeof import("@react-native-firebase/auth");

let loaded: { mod: AuthModule; auth: ReturnType<AuthModule["getAuth"]> } | null | undefined;

function load() {
  if (loaded !== undefined) return loaded;
  try {
    // require paresseux : l'import échoue quand le module natif est absent
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    const mod: AuthModule = require("@react-native-firebase/auth");
    // getAuth() lève une erreur si l'app Firebase par défaut n'est pas configurée
    loaded = { mod, auth: mod.getAuth() };
  } catch (err: any) {
    console.log("[Firebase Auth] indisponible dans ce build :", err?.message ?? err);
    loaded = null;
  }
  return loaded;
}

/** Firebase Authentication est-il présent dans ce build ? */
export function firebaseAuthAvailable(): boolean {
  return load() !== null;
}

/**
 * Connecte l'usager à Firebase avec son ID token Google et renvoie son ID token
 * Firebase. Lève l'erreur de Firebase (code auth/…) en cas de refus.
 */
export async function firebaseIdTokenFromGoogle(googleIdToken: string): Promise<string> {
  const firebase = load();
  if (!firebase) throw new Error("Firebase Authentication est absent de ce build");

  const credential = firebase.mod.GoogleAuthProvider.credential(googleIdToken);
  const { user } = await firebase.mod.signInWithCredential(firebase.auth, credential);
  return firebase.mod.getIdToken(user);
}

/** Ferme la session Firebase (déconnexion ou suppression du compte SmartQ). */
export async function signOutOfFirebase(): Promise<void> {
  const firebase = load();
  if (!firebase?.auth.currentUser) return;
  try {
    await firebase.mod.signOut(firebase.auth);
  } catch (err: any) {
    console.warn("[Firebase Auth] déconnexion échouée :", err?.message ?? err);
  }
}
