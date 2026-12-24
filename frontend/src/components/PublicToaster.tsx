/**
 * Notifications (sonner) des pages publiques : connexion, inscription, mot de passe
 * oublié, réinitialisation, abonnement. Ces pages ne passent pas par AppLayout, qui
 * porte le Toaster de l'espace connecté : sans celui-ci, leurs toast.error() (mot de
 * passe incorrect, par exemple) ne s'affichaient pas. Mêmes réglages qu'AppLayout.
 */
import { Toaster } from 'sonner'

export default function PublicToaster() {
  return (
    <Toaster
      position="bottom-right"
      toastOptions={{
        duration: 5000,
        closeButton: true,
        style: {
          borderRadius: '1rem',
        },
      }}
      expand={true}
      richColors
    />
  )
}
