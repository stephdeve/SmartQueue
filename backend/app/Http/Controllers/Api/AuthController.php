<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use App\Services\AppleSignInService;
use App\Services\FirebaseAuthService;
use App\Support\IdTokenException;
use App\Support\IdTokenVerifier;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    /**
     * Inscription d'un utilisateur (rôle par défaut: user, ou admin si establishment fourni)
     */
    public function register(RegisterRequest $request)
    {
        $data = $request->validated();

        // Déterminer le rôle: admin si establishment_name est fourni, sinon user
        $role = !empty($data['establishment_name']) ? 'admin' : 'user';

        // Création sécurisée de l'utilisateur
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'phone' => $data['phone'] ?? null,
            'role' => $role,
        ]);

        // Créer l'établissement si les champs sont fournis
        $establishment = null;
        if (!empty($data['establishment_name'])) {
            $establishment = \App\Models\Establishment::create([
                'name' => $data['establishment_name'],
                'address' => $data['establishment_address'] ?? null,
                'lat' => $data['establishment_lat'] ?? null,
                'lng' => $data['establishment_lng'] ?? null,
                'open_at' => $data['establishment_open_at'] ?? null,
                'close_at' => $data['establishment_close_at'] ?? null,
                'is_active' => true,
            ]);

            // Lier l'admin à l'établissement
            $user->establishment_id = $establishment->id;
            $user->save();
        }

        // Émission d'un token d'accès personnel (Sanctum)
        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'establishment_id' => $user->establishment_id,
            ],
            'establishment' => $establishment ? [
                'id' => $establishment->id,
                'name' => $establishment->name,
                'lat' => $establishment->lat,
                'lng' => $establishment->lng,
            ] : null,
            'token' => $token,
        ], Response::HTTP_CREATED);
    }

    /**
     * Connexion par email/mot de passe et émission d'un token Sanctum
     */
    public function login(LoginRequest $request)
    {
        $user = User::where('email', $request->validated('email'))->first();

        if (!$user || !Hash::check($request->validated('password'), (string) $user->password)) {
            return response()->json(['message' => 'E-mail ou mot de passe incorrect.'], Response::HTTP_UNAUTHORIZED);
        }

        // Agent désactivé par son administrateur
        if ($user->isInactive()) {
            return response()->json(['message' => 'Compte désactivé. Contactez votre administrateur.'], Response::HTTP_FORBIDDEN);
        }

        return $this->issueSession($user);
    }

    /**
     * Émet un token Sanctum et la réponse de session commune aux connexions
     * (e-mail / Google). establishment_id évite au web un passage par l'écran de
     * création d'établissement juste après la connexion d'un admin.
     */
    private function issueSession(User $user, int $status = Response::HTTP_OK)
    {
        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->createToken('api')->plainTextToken;

        $userResponse = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'avatar' => $user->avatar,
            'establishment_id' => $user->establishment_id,
        ];

        // Services assignés (agents / admins)
        if ($user->role === 'agent' || $user->role === 'admin') {
            $userResponse['services'] = $user->services()
                ->get(['services.id', 'services.name', 'services.status', 'services.avg_service_time_minutes'])
                ->map(fn ($service) => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'status' => $service->status ?? 'closed',
                    'avg_service_time_minutes' => $service->avg_service_time_minutes,
                ])->values()->toArray();
        }

        return response()->json([
            'user' => $userResponse,
            'token' => $token,
        ], $status);
    }

    /**
     * Déconnexion: révocation du token courant
     */
    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();
        return response()->json(['message' => 'Logged out']);
    }

    /**
     * Vérifie un ID token Google et retourne ses claims, ou une réponse d'erreur.
     *
     * Vérification locale (IdTokenVerifier) : signature avec les clés publiques de
     * Google, expiration, émetteur et audience. L'audience (aud) DOIT être un client
     * OAuth de l'application (GOOGLE_CLIENT_IDS) : sans ce contrôle, un ID token émis
     * pour n'importe quelle autre application Google permettrait de se connecter au
     * compte SmartQ de cet email. Sans GOOGLE_CLIENT_IDS, la connexion est refusée.
     */
    private function verifyGoogleIdToken(string $idToken): array|\Illuminate\Http\JsonResponse
    {
        try {
            $googleUser = app(IdTokenVerifier::class)->verify(
                $idToken,
                'https://www.googleapis.com/oauth2/v3/certs',
                ['accounts.google.com', 'https://accounts.google.com'],
                explode(',', (string) config('services.google.client_ids', '')),
            );
        } catch (IdTokenException $e) {
            \Log::warning('[Google] ID token refusé : '.$e->getMessage());
            if ($e->serverSide) {
                return response()->json(['message' => 'Connexion Google indisponible pour le moment.'], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            return response()->json([
                'message' => str_contains($e->getMessage(), 'audience')
                    ? 'Connexion Google refusée pour cette application.'
                    : 'Connexion Google invalide. Réessayez.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // Vérifier que l'email est vérifié par Google
        if (empty($googleUser['email']) || !isset($googleUser['email_verified']) || !filter_var($googleUser['email_verified'], FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['message' => "L'adresse e-mail de ce compte Google n'est pas vérifiée."], Response::HTTP_UNAUTHORIZED);
        }

        return $googleUser;
    }

    /**
     * Compte lié à ce compte Google : d'abord par google_id (identifiant stable),
     * puis par l'e-mail vérifié par Google (casse ignorée).
     */
    private function findUserForGoogle(array $googleUser): ?User
    {
        return User::where('google_id', (string) $googleUser['sub'])->first()
            ?? User::whereRaw('lower(email) = ?', [mb_strtolower((string) $googleUser['email'])])->first();
    }

    /**
     * Connexion avec Google
     */
    public function googleLogin(Request $request)
    {
        $request->validate([
            'id_token' => 'required|string',
        ]);

        $googleUser = $this->verifyGoogleIdToken((string) $request->id_token);
        if ($googleUser instanceof \Illuminate\Http\JsonResponse) {
            return $googleUser;
        }

        // Chercher ou créer l'utilisateur (rôle user : jamais celui envoyé par le client)
        $user = $this->findUserForGoogle($googleUser);

        if (!$user) {
            // Créer un nouvel utilisateur automatiquement
            $user = User::create([
                'name' => $googleUser['name'] ?? explode('@', $googleUser['email'])[0],
                'email' => $googleUser['email'],
                'password' => Hash::make(\Illuminate\Support\Str::random(32)), // Mot de passe aléatoire
                'phone' => null,
                'role' => 'user',
                'google_id' => $googleUser['sub'] ?? null,
                'avatar' => $googleUser['picture'] ?? null,
            ]);
        } else {
            if ($user->isInactive()) {
                return response()->json(['message' => 'Compte désactivé. Contactez votre administrateur.'], Response::HTTP_FORBIDDEN);
            }
            // Mettre à jour les infos Google si nécessaire
            if (empty($user->google_id)) {
                $user->update([
                    'google_id' => $googleUser['sub'] ?? null,
                    'avatar' => $googleUser['picture'] ?? null,
                ]);
            }
        }

        return $this->issueSession($user);
    }

    /**
     * Inscription avec Google (avec phone optionnel)
     */
    public function googleRegister(Request $request)
    {
        $request->validate([
            'id_token' => 'required|string',
            'phone' => 'nullable|string|max:20',
        ]);

        $googleUser = $this->verifyGoogleIdToken((string) $request->id_token);
        if ($googleUser instanceof \Illuminate\Http\JsonResponse) {
            return $googleUser;
        }

        // Vérifier si l'utilisateur existe déjà
        $existingUser = $this->findUserForGoogle($googleUser);

        if ($existingUser) {
            if ($existingUser->isInactive()) {
                return response()->json(['message' => 'Compte désactivé. Contactez votre administrateur.'], Response::HTTP_FORBIDDEN);
            }
            if (empty($existingUser->google_id)) {
                $existingUser->update(['google_id' => (string) $googleUser['sub']]);
            }
            // Mettre à jour le phone si fourni
            if ($request->phone && !$existingUser->phone) {
                $existingUser->update(['phone' => $request->phone]);
            }

            return $this->issueSession($existingUser);
        }

        // Créer un nouvel utilisateur
        $user = User::create([
            'name' => $googleUser['name'] ?? explode('@', $googleUser['email'])[0],
            'email' => $googleUser['email'],
            'password' => Hash::make(\Illuminate\Support\Str::random(32)),
            'phone' => $request->phone,
            'role' => 'user',
            'google_id' => $googleUser['sub'] ?? null,
            'avatar' => $googleUser['picture'] ?? null,
        ]);

        return $this->issueSession($user, Response::HTTP_CREATED);
    }

    /**
     * Connexion avec Apple (bouton iOS).
     *
     * identity_token : vérifié sur le serveur (signature Apple, expiration,
     * audience = APPLE_CLIENT_IDS). Le compte est retrouvé par apple_id, puis par
     * l'e-mail fourni par Apple (adresse relais @privaterelay.appleid.com possible) ;
     * sinon il est créé avec le rôle user. Le nom n'est transmis par Apple qu'à la
     * première autorisation : il ne sert qu'à la création du compte.
     * authorization_code : échangé contre un jeton conservé chiffré, pour révoquer
     * l'accès à la suppression du compte.
     */
    public function appleLogin(Request $request, AppleSignInService $apple)
    {
        $data = $request->validate([
            'identity_token' => 'required|string',
            'authorization_code' => 'nullable|string|max:1024',
            'given_name' => 'nullable|string|max:100',
            'family_name' => 'nullable|string|max:100',
        ]);

        try {
            $claims = $apple->verifyIdentityToken($data['identity_token']);
        } catch (IdTokenException $e) {
            \Log::warning('[Apple] identity token refusé : '.$e->getMessage());
            if ($e->serverSide) {
                return response()->json(['message' => 'Connexion avec Apple indisponible pour le moment.'], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            return response()->json(['message' => 'Connexion avec Apple invalide. Réessayez.'], Response::HTTP_UNAUTHORIZED);
        }

        $appleId = (string) $claims['sub'];
        $email = isset($claims['email']) && filter_var($claims['email_verified'] ?? true, FILTER_VALIDATE_BOOLEAN)
            ? mb_strtolower((string) $claims['email'])
            : null;

        $user = User::where('apple_id', $appleId)->first()
            ?? ($email ? User::whereRaw('lower(email) = ?', [$email])->first() : null);
        $status = Response::HTTP_OK;

        if ($user) {
            if ($user->isInactive()) {
                return response()->json(['message' => 'Compte désactivé. Contactez votre administrateur.'], Response::HTTP_FORBIDDEN);
            }
            if (empty($user->apple_id)) {
                $user->forceFill(['apple_id' => $appleId])->save();
            }
        } else {
            if (!$email) {
                return response()->json([
                    'message' => "Apple n'a pas transmis d'adresse e-mail. Dans Réglages > Identifiant Apple > Connexion avec Apple, retirez SmartQ puis réessayez.",
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $name = trim(($data['given_name'] ?? '').' '.($data['family_name'] ?? ''));
            $user = User::create([
                'name' => $name !== '' ? $name : explode('@', $email)[0],
                'email' => $email,
                'password' => Hash::make(\Illuminate\Support\Str::random(32)),
                'role' => 'user',
                'apple_id' => $appleId,
            ]);
            $status = Response::HTTP_CREATED;
        }

        if (!empty($data['authorization_code'])) {
            $clientId = (string) (is_array($claims['aud']) ? $claims['aud'][0] : $claims['aud']);
            $refreshToken = $apple->exchangeAuthorizationCode($data['authorization_code'], $clientId);
            if ($refreshToken) {
                $user->forceFill(['apple_token' => ['client_id' => $clientId, 'refresh_token' => $refreshToken]])->save();
            }
        }

        return $this->issueSession($user, $status);
    }

    /**
     * Connexion Google par Firebase Authentication.
     *
     * L'app connecte l'usager à Firebase avec son compte Google, puis envoie l'ID
     * token Firebase. Il est vérifié sur le serveur (signature, expiration,
     * émetteur et audience = projet Firebase) ; seuls les comptes Google à l'e-mail
     * vérifié sont admis (d'autres fournisseurs activés dans Firebase, comme
     * e-mail/mot de passe, donneraient un e-mail non vérifié). Le compte est
     * retrouvé par firebase_uid, puis par google_id, puis par e-mail ; sinon il est
     * créé avec le rôle user (jamais celui du client). phone : facultatif, à
     * l'inscription.
     */
    public function firebaseLogin(Request $request, FirebaseAuthService $firebase)
    {
        $data = $request->validate([
            'id_token' => 'required|string',
            'phone' => 'nullable|string|max:20',
        ]);

        try {
            $claims = $firebase->verifyIdToken($data['id_token']);
        } catch (IdTokenException $e) {
            \Log::warning('[Firebase] ID token refusé : '.$e->getMessage());
            if ($e->serverSide) {
                return response()->json(['message' => 'Connexion Google indisponible pour le moment.'], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            return response()->json(['message' => 'Connexion Google invalide. Réessayez.'], Response::HTTP_UNAUTHORIZED);
        }

        if (($claims['firebase']['sign_in_provider'] ?? null) !== 'google.com') {
            return response()->json(['message' => 'Seule la connexion avec Google est acceptée.'], Response::HTTP_UNAUTHORIZED);
        }
        if (empty($claims['email']) || !filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['message' => "L'adresse e-mail de ce compte Google n'est pas vérifiée."], Response::HTTP_UNAUTHORIZED);
        }

        $firebaseUid = (string) $claims['sub'];
        $googleId = $claims['firebase']['identities']['google.com'][0] ?? null;
        $googleId = is_scalar($googleId) && (string) $googleId !== '' ? (string) $googleId : null;
        $email = mb_strtolower((string) $claims['email']);

        $user = User::where('firebase_uid', $firebaseUid)->first()
            ?? ($googleId ? User::where('google_id', $googleId)->first() : null)
            ?? User::whereRaw('lower(email) = ?', [$email])->first();
        $status = Response::HTTP_OK;

        if ($user) {
            if ($user->isInactive()) {
                return response()->json(['message' => 'Compte désactivé. Contactez votre administrateur.'], Response::HTTP_FORBIDDEN);
            }
            $user->forceFill(array_filter([
                'firebase_uid' => $user->firebase_uid ? null : $firebaseUid,
                'google_id' => $user->google_id ? null : $googleId,
                'avatar' => $user->avatar ? null : ($claims['picture'] ?? null),
                'phone' => $user->phone ? null : ($data['phone'] ?? null),
            ]))->save();
        } else {
            $user = User::create([
                'name' => $claims['name'] ?? explode('@', $email)[0],
                'email' => $email,
                'password' => Hash::make(\Illuminate\Support\Str::random(32)),
                'phone' => $data['phone'] ?? null,
                'role' => 'user',
                'google_id' => $googleId,
                'firebase_uid' => $firebaseUid,
                'avatar' => $claims['picture'] ?? null,
            ]);
            $status = Response::HTTP_CREATED;
        }

        return $this->issueSession($user, $status);
    }
}
