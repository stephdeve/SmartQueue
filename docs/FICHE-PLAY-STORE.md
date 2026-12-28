# Fiche Play Store de SmartQ

Textes à coller dans la Play Console : **Accroître le nombre d'utilisateurs → Présence
sur le Play Store → Fiche principale**. Ils ne décrivent que des fonctions présentes
dans l'app. Les limites de Google sont indiquées entre parenthèses.

## Nom de l'application (30 caractères)

```
SmartQ
```

## Description courte (80 caractères)

```
Prenez votre ticket depuis votre téléphone et suivez la file en temps réel.
```

## Description complète (4 000 caractères)

```
SmartQ remplace la file d'attente physique par un ticket sur votre téléphone. Vous rejoignez la file d'un guichet, vous suivez votre position en direct, et vous êtes prévenu quand il est temps de vous présenter.

PRENDRE UN TICKET
• Scannez le QR code affiché par l'établissement, ou choisissez un établissement et l'un de ses services dans l'app.
• Votre ticket numérique s'affiche aussitôt, avec votre position dans la file et l'attente estimée.

SUIVRE LA FILE EN TEMPS RÉEL
• Votre position se met à jour en direct, sans recharger l'écran.
• Une notification vous prévient quand votre tour arrive.
• Arrivé au guichet avant d'être appelé ? Indiquez « Je suis déjà là ».
• Vous avez manqué votre appel ? Demandez une seconde chance.

ÊTRE PRÉVENU DES IMPRÉVUS
• Fermeture exceptionnelle, panne, pièce à apporter : l'établissement publie une annonce, visible sur sa fiche et sur votre ticket, et vous recevez une notification.
• Si la prise de ticket est suspendue, votre ticket déjà pris reste valable.

TROUVER LE BON ÉTABLISSEMENT ET LE BON MOMENT
• La carte affiche les établissements proches de vous.
• L'affluence du service indique les heures les plus chargées, d'après les 30 derniers jours.
• Ajoutez vos établissements en favoris et consultez les avis des usagers.
• Retrouvez vos tickets passés dans l'historique.

POUR LES ÉTABLISSEMENTS
Les agents appellent le ticket suivant depuis l'app, gèrent les absents et les passages prioritaires, publient des annonces pour leurs clients et suivent les statistiques de leur service.

VOTRE COMPTE
• Inscription par e-mail, ou connexion avec votre compte Google.
• Votre position n'est utilisée que lorsque l'app est ouverte, pour afficher les établissements proches.
• Vous pouvez supprimer votre compte à tout moment depuis l'app (Profil → Informations personnelles) ou depuis le site.

SmartQ est en version bêta : vos retours nous aident à l'améliorer.
```

## Notes de version (500 caractères)

```
Première version de SmartQ : ticket par QR code, suivi de la file en temps réel, notifications, annonces des établissements (fermeture, panne, pièce à apporter), carte des établissements, connexion Google, suppression du compte dans l'app.
```

## Coordonnées et liens

| Champ | Valeur |
|---|---|
| Catégorie | Productivité |
| Adresse e-mail de contact | votre adresse de contact (la même que `VITE_CONTACT_EMAIL` sur Vercel) |
| Site web | `https://smartq.cunafrik.com` |
| Règles de confidentialité | `https://smartq.cunafrik.com/confidentialite` |
| Suppression du compte (Contenu de l'application → Suppression des données) | `https://smartq.cunafrik.com/suppression-compte` |

## Éléments graphiques

| Élément | Format exigé | Fichier prêt |
|---|---|---|
| Icône | 512 × 512 px, PNG 32 bits, 1 Mo au plus | `docs/play-store/icone-512.png` |
| Image de présentation | 1 024 × 500 px, JPEG ou PNG 24 bits (sans transparence) | `docs/play-store/image-presentation-1024x500.png` |
| Captures d'écran de téléphone | au moins 2, au plus 8 ; JPEG ou PNG 24 bits ; côté court de 320 px au moins, côté long de 3 840 px au plus, rapport 16:9 ou 9:16 | `docs/play-store/captures/` (7 captures, 1 080 × 1 920 px) |

Les captures sont numérotées dans l'ordre où les déposer : le ticket en direct,
la fiche d'un établissement avec son annonce, l'affluence d'un service, le choix
du service, l'onglet « File d'attente », puis côté agent la gestion de la file et
la rédaction d'une annonce. Elles viennent d'une compilation de production de
l'app (même code que la version 6), branchée sur une base de démonstration locale :
les établissements portent « Démo » dans leur nom et aucune donnée réelle d'usager
n'y figure. À refaire avec un vrai établissement quand un pilote
accepte d'apparaître dans la fiche.

## Accès à l'application (Contenu de l'application)

Google demande comment ses testeurs entrent dans l'app. Choisir « Tout ou partie
des fonctionnalités sont soumises à des restrictions », puis fournir :

- un compte usager de démonstration (e-mail et mot de passe), créé par l'inscription
  normale de l'app sur la production ;
- le parcours : « Se connecter avec ce compte → onglet Accueil → choisir
  l'établissement <nom> → service <nom> → Prendre un ticket. Le QR code du service
  est aussi joint en image. »

Ne jamais donner de compte agent ou administrateur.

## Autres déclarations

Voir docs/MISE-EN-PRODUCTION.md, section 10 : sécurité des données (tableau prêt),
annonces (non), questionnaire de classification IARC, public cible.
