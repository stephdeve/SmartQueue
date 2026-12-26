import { Redirect } from 'expo-router';
import { ActivityIndicator, View } from 'react-native';
import { useAuth, useAuthHydrated } from '../src/store/authStore';
import { Theme } from '../src/theme';

export default function Index() {
  const { isAuthenticated } = useAuth();
  const hydrated = useAuthHydrated();

  // Tant que la session n'est pas relue, on ne sait pas si l'usager est
  // connecté : rediriger maintenant l'enverrait à tort vers la connexion.
  if (!hydrated) {
    return (
      <View
        style={{
          flex: 1,
          alignItems: 'center',
          justifyContent: 'center',
          backgroundColor: Theme.colors.background,
        }}
      >
        <ActivityIndicator size="large" color={Theme.colors.primary} />
      </View>
    );
  }

  return <Redirect href={isAuthenticated ? '/(tabs)' : '/login'} />;
}
