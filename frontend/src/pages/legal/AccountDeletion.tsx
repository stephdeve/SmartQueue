/**
 * Page publique « Supprimer mon compte » (/suppression-compte) : le Play Store
 * exige une adresse web qui explique comment demander la suppression d'un
 * compte sans réinstaller l'application.
 */
import { Link } from "react-router-dom";
import LegalLayout, { CONTACT_EMAIL, LegalSection } from "./LegalLayout";

export default function AccountDeletion() {
  return (
    <LegalLayout title="Supprimer votre compte SmartQ" updated="23 décembre 2026">
      <LegalSection title="Depuis l'application">
        <ol className="list-decimal pl-6 space-y-1">
          <li>Ouvrez SmartQ et allez dans l'onglet <strong>Profil</strong>.</li>
          <li>Touchez <strong>Informations personnelles</strong>.</li>
          <li>Touchez <strong>Supprimer mon compte</strong>, saisissez votre mot de passe (laissez vide si vous vous connectez avec Google ou Apple) puis confirmez.</li>
        </ol>
      </LegalSection>

      <LegalSection title="Depuis le site web">
        <ol className="list-decimal pl-6 space-y-1">
          <li>
            <Link className="text-primary underline" to="/login">Connectez-vous</Link> avec votre adresse e-mail et
            votre mot de passe (ou <Link className="text-primary underline" to="/forgot-password">réinitialisez-le</Link>).
          </li>
          <li>Ouvrez <strong>Mon profil</strong> depuis le menu de votre compte.</li>
          <li>Dans <strong>Supprimer mon compte</strong>, saisissez votre mot de passe puis confirmez.</li>
        </ol>
      </LegalSection>

      {CONTACT_EMAIL && (
        <LegalSection title="Sans accès à votre compte">
          <p>
            Écrivez à{" "}
            <a className="text-primary underline" href={`mailto:${CONTACT_EMAIL}?subject=${encodeURIComponent("Suppression de mon compte SmartQ")}`}>
              {CONTACT_EMAIL}
            </a>{" "}
            depuis l'adresse e-mail de votre compte, en demandant sa suppression. Nous la traitons sous 30 jours.
          </p>
        </LegalSection>
      )}

      <LegalSection title="Ce qui est supprimé">
        <p>
          La suppression est immédiate et définitive : votre compte (nom, e-mail, téléphone, mot de passe, photo),
          vos sessions, vos appareils enregistrés pour les notifications, vos notifications, vos favoris et vos
          préférences. L'accès « Se connecter avec Apple » est révoqué le cas échéant. Si vous vous connectiez
          avec Google, la fiche créée chez Google Firebase Authentication est effacée (votre compte Google, lui,
          n'est pas touché). Vos tickets en cours sont annulés.
        </p>
      </LegalSection>

      <LegalSection title="Ce qui est conservé">
        <p>
          Vos tickets passés et vos avis restent dans les statistiques des établissements, sans lien avec vous.
          Les sauvegardes chiffrées de la base sont conservées 30 jours : vos données en disparaissent au plus
          tard 30 jours après la suppression.
        </p>
        <p>
          Les comptes d'agent et d'administrateur sont gérés par l'établissement : demandez leur suppression à
          votre administrateur.
        </p>
        <p>
          Voir aussi la <Link className="text-primary underline" to="/confidentialite">politique de confidentialité</Link>.
        </p>
      </LegalSection>
    </LegalLayout>
  );
}
