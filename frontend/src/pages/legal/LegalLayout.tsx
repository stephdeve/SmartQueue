/**
 * Mise en page commune des pages publiques d'information (confidentialité,
 * suppression de compte), dont les adresses sont déclarées sur le Play Store et
 * l'App Store. Éditeur et e-mail de contact : VITE_LEGAL_PUBLISHER et
 * VITE_CONTACT_EMAIL (Vercel) ; sans eux, le bloc de contact n'est pas affiché.
 */
import type { ReactNode } from "react";
import { Link } from "react-router-dom";

export const LEGAL_PUBLISHER = (import.meta.env.VITE_LEGAL_PUBLISHER as string | undefined)?.trim() || "";
export const CONTACT_EMAIL = (import.meta.env.VITE_CONTACT_EMAIL as string | undefined)?.trim() || "";

export function LegalSection({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-3">
      <h2 className="text-xl font-semibold text-foreground">{title}</h2>
      <div className="space-y-3 text-muted-foreground leading-relaxed">{children}</div>
    </section>
  );
}

export function ContactLine() {
  if (!CONTACT_EMAIL) return null;
  return (
    <p>
      Contact : <a className="text-primary underline" href={`mailto:${CONTACT_EMAIL}`}>{CONTACT_EMAIL}</a>
    </p>
  );
}

export default function LegalLayout({ title, updated, children }: { title: string; updated: string; children: ReactNode }) {
  return (
    <div className="min-h-screen bg-background text-foreground">
      <header className="border-b border-border">
        <div className="max-w-3xl mx-auto px-6 py-4 flex items-center justify-between">
          <Link to="/" className="font-black text-lg">SmartQ</Link>
          <nav className="flex gap-6 text-sm">
            <Link to="/confidentialite" className="hover:text-primary">Confidentialité</Link>
            <Link to="/suppression-compte" className="hover:text-primary">Supprimer mon compte</Link>
          </nav>
        </div>
      </header>
      <main className="max-w-3xl mx-auto px-6 py-10 space-y-8">
        <div>
          <h1 className="text-3xl font-bold mb-2">{title}</h1>
          <p className="text-sm text-muted-foreground">Dernière mise à jour : {updated}</p>
        </div>
        {children}
      </main>
    </div>
  );
}
