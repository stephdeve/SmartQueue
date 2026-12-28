import { Slot } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import '../global.css';
import NotificationsProvider from '../src/components/NotificationsProvider';
import ErrorBoundary from '../src/components/ErrorBoundary';
import { useSettingsStore } from '../src/store/settingsStore';

/**
 * Icônes de la barre d'état (heure, batterie) lisibles : sombres sur le thème
 * clair, claires sur le thème sombre. Sans cela, Android les laisse blanches,
 * donc invisibles sur les écrans à fond clair.
 */
function AppStatusBar() {
  const isDarkMode = useSettingsStore((s) => s.isDarkMode);
  return <StatusBar style={isDarkMode ? 'light' : 'dark'} />;
}

export default function RootLayout() {
  return (
    <ErrorBoundary>
      <AppStatusBar />
      <NotificationsProvider />
      <Slot />
    </ErrorBoundary>
  );
}
