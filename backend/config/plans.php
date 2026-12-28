<?php

/*
|--------------------------------------------------------------------------
| Offres d'abonnement
|--------------------------------------------------------------------------
| Source unique des offres affichées par le web (page d'accueil, abonnement,
| paramètres) et utilisées par le back-office SaaS (revenu mensuel estimé).
| Les prix sont mensuels, en FCFA, par établissement (une agence = un
| établissement). Une limite à null signifie « illimité ».
|
| Toutes les offres ont les mêmes fonctions : elles se distinguent par le
| nombre d'agents et de services, et par l'accompagnement. Les limites sont
| appliquées à la création d'un agent ou d'un service, jamais aux tickets (un
| plafond refuserait des clients en pleine journée).
*/

return [
    'currency' => 'FCFA',

    // Remise appliquée au paiement annuel (prix mensuel × 12 × (1 - remise))
    'annual_discount_percent' => 20,

    // Durée de la période d'essai ouverte à la souscription en ligne : l'abonnement
    // passe en « actif » quand l'équipe SmartQ valide le règlement.
    'trial_days' => (int) env('SUBSCRIPTION_TRIAL_DAYS', 30),

    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'monthly_price' => 40000,
            'price_from' => false,
            'description' => 'Pour une agence avec quelques guichets',
            'popular' => false,
            'limits' => ['agents' => 3, 'services' => 5],
            'features' => [
                "Jusqu'à 3 agents",
                "Jusqu'à 5 services",
                'File d\'attente virtuelle et ticket par QR code',
                'Notifications push et annonces aux clients',
                'Statistiques et export CSV',
                'Support e-mail 5j/7',
            ],
        ],
        'professional' => [
            'name' => 'Professional',
            'monthly_price' => 60000,
            'price_from' => false,
            'description' => 'Pour une agence très fréquentée',
            'popular' => true,
            'limits' => ['agents' => 10, 'services' => null],
            'features' => [
                "Jusqu'à 10 agents",
                'Services illimités',
                'File d\'attente virtuelle et ticket par QR code',
                'Notifications push et annonces aux clients',
                'Statistiques et export CSV',
                'Support prioritaire 7j/7',
            ],
        ],
        'enterprise' => [
            'name' => 'Enterprise',
            'monthly_price' => 90000,
            // Affiché « à partir de » : tarif sur devis pour plusieurs agences
            'price_from' => true,
            'description' => 'Pour les réseaux de plusieurs agences, sur devis',
            'popular' => false,
            'limits' => ['agents' => null, 'services' => null],
            'features' => [
                'Agents illimités',
                'Services illimités',
                'Toutes les fonctions de Professional',
                'Formation de vos équipes incluse',
                'Interlocuteur dédié',
                'Tarif sur devis pour plusieurs agences',
            ],
        ],
    ],

    // Anciens identifiants encore présents en base (souscriptions antérieures)
    'aliases' => [
        'basic' => 'starter',
        'pro' => 'professional',
        'free' => 'starter',
    ],
];
