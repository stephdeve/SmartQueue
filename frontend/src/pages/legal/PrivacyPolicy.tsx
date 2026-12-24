/**
 * Politique de confidentialité publique (/confidentialite), déclarée sur le
 * Play Store et l'App Store. Le contenu décrit ce que l'API enregistre
 * réellement : à mettre à jour à chaque nouvelle donnée collectée.
 */
import { Link } from "react-router-dom";
import LegalLayout, { ContactLine, LEGAL_PUBLISHER, LegalSection } from "./LegalLayout";

export default function PrivacyPolicy() {
  return (
    <LegalLayout title="Politique de confidentialité" updated="23 décembre 2026">
      <LegalSection title="Qui sommes-nous">
        <p>
          SmartQ est un service de file d'attente virtuelle : vous prenez un ticket depuis l'application
          mobile ou le site web auprès d'un établissement (mairie, banque, centre de santé…), qui gère sa
          file avec SmartQ. Vous êtes prévenu quand votre tour approche.
        </p>
        <p>
          Éditeur : {LEGAL_PUBLISHER || "l'éditeur de l'application SmartQ"}.
        </p>
        <ContactLine />
      </LegalSection>

      <LegalSection title="Données que nous enregistrons">
        <ul className="list-disc pl-6 space-y-2">
          <li>
            <strong>Votre compte</strong> : nom, adresse e-mail, mot de passe (enregistré sous forme hachée,
            jamais en clair), numéro de téléphone et photo de profil si vous les renseignez. Si vous vous
            connectez avec Google ou Apple, nous recevons l'identifiant de votre compte chez eux et votre
            adresse e-mail (avec Apple, il peut s'agir d'une adresse relais qui masque la vraie) ; Apple ne
            transmet votre nom qu'à la première connexion. La connexion Google passe par Google Firebase
            Authentication, qui conserve votre nom, votre adresse e-mail et votre photo Google tant que votre
            compte SmartQ existe.
          </li>
          <li>
            <strong>Vos tickets</strong> : établissement et service, numéro, statut et horaires (prise, appel,
            arrivée, clôture), position dans la file, temps d'attente estimé, vos réponses à un appel
            (« je suis en route », report), et l'avis que vous laissez après votre passage si vous en laissez un.
            Également vos établissements favoris et vos préférences d'alerte.
          </li>
          <li>
            <strong>Votre position</strong>, seulement si vous l'autorisez et seulement quand l'application est
            ouverte (jamais en arrière-plan). Elle sert à afficher les établissements proches et à estimer votre
            temps de trajet. Elle est envoyée au serveur lors de la recherche d'établissements proches et,
            quand vous indiquez être en route après un appel, enregistrée avec ce ticket.
          </li>
          <li>
            <strong>Votre appareil</strong> : l'identifiant de notification de votre téléphone, sa plateforme
            (Android ou iOS) et la version de l'application, pour vous envoyer les notifications ; et les
            notifications reçues dans l'application.
          </li>
          <li>
            <strong>La caméra</strong> sert uniquement à lire le QR code d'un service : aucune image n'est
            enregistrée ni envoyée.
          </li>
          <li>
            <strong>Données techniques</strong> : adresse IP et date des requêtes, utilisées pour la sécurité
            (limitation des abus) et présentes dans les journaux techniques de l'hébergeur.
          </li>
          <li>
            <strong>Tickets pris au guichet</strong> pour une personne sans application : le nom et le numéro de
            téléphone que l'agent saisit éventuellement, et le cas échéant un motif de passage prioritaire
            (personne âgée, en situation de handicap ou enceinte).
          </li>
        </ul>
      </LegalSection>

      <LegalSection title="À quoi elles servent">
        <p>
          À gérer votre ticket et la file d'attente, à vous prévenir (notifications sur le téléphone et dans
          l'application, e-mail pour réinitialiser votre mot de passe), à estimer les temps d'attente et de
          trajet, et à fournir aux établissements des statistiques sur leur activité (nombre de tickets, temps
          d'attente, absences).
        </p>
        <p>
          SmartQ n'affiche pas de publicité, ne vend pas vos données et ne les utilise pas pour du profilage
          publicitaire. Aucun SMS n'est envoyé pendant la bêta.
        </p>
      </LegalSection>

      <LegalSection title="Qui y a accès">
        <ul className="list-disc pl-6 space-y-2">
          <li>
            <strong>L'établissement</strong> auprès duquel vous prenez un ticket : ses agents voient votre nom,
            votre numéro de téléphone s'il est renseigné, votre ticket et l'historique de vos passages dans cet
            établissement.
          </li>
          <li>
            <strong>Nos prestataires techniques</strong>, qui traitent les données pour notre compte : Render
            (hébergement du serveur, Francfort, Allemagne), Supabase (base de données et stockage de fichiers),
            Vercel (hébergement du site web, qui mesure aussi la fréquentation des pages de manière anonyme),
            Google Firebase Cloud Messaging et Apple Push Notification service (acheminement des notifications),
            Expo (acheminement des notifications pour certaines versions de l'application), Google Gmail (envoi
            des e-mails), Google Firebase Authentication et Apple si vous choisissez de vous connecter avec Google
            ou Apple, et OpenFreeMap (fonds de carte issus d'OpenStreetMap : votre téléphone télécharge auprès de
            ce service les images de la zone affichée, ce qui lui transmet son adresse IP, jamais votre compte).
          </li>
        </ul>
        <p>Vos données ne sont communiquées à aucun autre tiers, sauf obligation légale.</p>
      </LegalSection>

      <LegalSection title="Combien de temps nous les gardons">
        <p>
          Tant que votre compte existe. Quand vous le supprimez, nous effaçons immédiatement votre compte, vos
          sessions, vos appareils, vos notifications, vos favoris et vos préférences, et nous révoquons l'accès
          « Se connecter avec Apple » le cas échéant. Vos tickets en cours sont annulés ; vos tickets passés et
          vos avis sont conservés sans lien avec vous, pour les statistiques des établissements.
        </p>
        <p>
          Des sauvegardes chiffrées de la base sont faites chaque jour et conservées 30 jours : une donnée
          supprimée en disparaît au plus tard 30 jours après.
        </p>
      </LegalSection>

      <LegalSection title="Sécurité">
        <p>
          Les échanges sont chiffrés (HTTPS), les mots de passe sont hachés, les jetons Apple sont chiffrés en
          base et les sauvegardes sont chiffrées (AES-256).
        </p>
      </LegalSection>

      <LegalSection title="Vos droits">
        <p>
          Vous pouvez consulter et corriger vos informations depuis votre profil, et supprimer votre compte à tout
          moment depuis l'application ou le site (<Link className="text-primary underline" to="/suppression-compte">voir comment</Link>).
          Vous pouvez retirer l'accès à la position, à la caméra ou aux notifications dans les réglages de votre
          téléphone. Pour toute autre demande (accès, opposition, question), écrivez-nous.
        </p>
        <ContactLine />
        <p>
          Vous pouvez aussi saisir l'autorité de protection des données de votre pays (au Bénin, l'Autorité de
          Protection des Données à caractère Personnel, APDP).
        </p>
      </LegalSection>

      <LegalSection title="Modifications">
        <p>
          Cette politique peut évoluer avec l'application ; la date de mise à jour figure en haut de la page.
        </p>
      </LegalSection>
    </LegalLayout>
  );
}
