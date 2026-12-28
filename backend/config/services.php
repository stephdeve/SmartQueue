<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Firebase Cloud Messaging (FCM HTTP v1). Doit être lu ici afin que la valeur
    // soit disponible après `php artisan config:cache` (les appels env() directs
    // hors fichiers de config retournent null une fois la config mise en cache).
    // Firebase : compte de service (envoi FCM, suppression des comptes Firebase
    // Authentication) et projet dont l'API accepte les ID tokens (connexion Google).
    // project_id vide : celui du compte de service.
    'firebase' => [
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],

    // Interrupteur des SMS (payants) : coupés tant que SMS_ENABLED n'est pas à true.
    // Coupés, une préférence SMS bascule sur push + notification in-app, et
    // GET /api/config renvoie sms_available=false pour que les clients masquent l'option.
    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', false),
    ],

    // Twilio (SMS). Lu via config() : env() renvoie null après `config:cache`.
    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],

    // Connexion avec Apple. client_ids : bundle iOS de l'app (et Services ID pour le
    // web), séparés par des virgules, acceptés comme audience des identity tokens.
    // team_id, key_id, private_key (contenu du fichier .p8 « Sign in with Apple ») :
    // échange du code d'autorisation et révocation du jeton à la suppression du compte.
    'apple' => [
        'client_ids' => env('APPLE_CLIENT_IDS', ''),
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'),
    ],

    // Google Sign-In : identifiants OAuth (web, android, ios) acceptés comme audience
    // des ID tokens, séparés par des virgules.
    'google' => [
        'client_ids' => env('GOOGLE_CLIENT_IDS', ''),
    ],

    // FedaPay (paiement des abonnements : Mobile Money, carte). La clé secrète reste
    // ici, côté serveur : le site ne reçoit que l'adresse de la page de paiement.
    // environment : sandbox (clés sk_sandbox_…) ou live (clés sk_live_…).
    // webhook_secret : clé du webhook (Workbench → Webhooks), propre à chaque
    // environnement ; le statut d'un paiement est de toute façon relu auprès de
    // l'API FedaPay avant d'activer quoi que ce soit.
    'fedapay' => [
        'secret_key' => env('FEDAPAY_SECRET_KEY'),
        'environment' => env('FEDAPAY_ENVIRONMENT', 'sandbox'),
        'webhook_secret' => env('FEDAPAY_WEBHOOK_SECRET'),
        'timeout' => (int) env('FEDAPAY_TIMEOUT', 20),
    ],

];