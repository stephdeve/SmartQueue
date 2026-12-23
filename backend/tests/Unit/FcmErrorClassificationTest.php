<?php

namespace Tests\Unit;

use App\Jobs\SendPushNotification;
use PHPUnit\Framework\TestCase;

/**
 * Seules les erreurs FCM v1 qui visent le token suppriment l'appareil : une
 * erreur de message (INVALID_ARGUMENT sur un autre champ) ne doit pas vider la
 * table devices.
 */
class FcmErrorClassificationTest extends TestCase
{
    private static function fcmError(string $code, string $message, array $extraDetails = []): array
    {
        return ['error' => [
            'code' => $code === 'UNREGISTERED' ? 404 : 400,
            'message' => $message,
            'status' => $code === 'UNREGISTERED' ? 'NOT_FOUND' : 'INVALID_ARGUMENT',
            'details' => array_merge([
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $code],
            ], $extraDetails),
        ]];
    }

    public function test_un_token_desinscrit_est_supprime(): void
    {
        $response = self::fcmError('UNREGISTERED', 'Requested entity was not found.');

        $this->assertSame('UNREGISTERED', SendPushNotification::fcmErrorCode($response));
        $this->assertTrue(SendPushNotification::isDeadTokenError($response));
    }

    public function test_un_token_mal_forme_est_supprime(): void
    {
        $response = self::fcmError('INVALID_ARGUMENT', 'The registration token is not a valid FCM registration token', [
            ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [
                ['field' => 'message.token', 'description' => 'The registration token is not a valid FCM registration token'],
            ]],
        ]);

        $this->assertTrue(SendPushNotification::isDeadTokenError($response));
    }

    public function test_un_message_mal_forme_ne_supprime_pas_le_token(): void
    {
        $response = self::fcmError('INVALID_ARGUMENT', 'Invalid value at \'message.data[0].value\'', [
            ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [
                ['field' => 'message.data[0].value', 'description' => 'Invalid value'],
            ]],
        ]);

        $this->assertSame('INVALID_ARGUMENT', SendPushNotification::fcmErrorCode($response));
        $this->assertFalse(SendPushNotification::isDeadTokenError($response));
    }

    public function test_les_autres_erreurs_ne_suppriment_rien(): void
    {
        $this->assertFalse(SendPushNotification::isDeadTokenError(self::fcmError('SENDER_ID_MISMATCH', 'SenderId mismatch')));
        $this->assertFalse(SendPushNotification::isDeadTokenError(self::fcmError('QUOTA_EXCEEDED', 'Quota exceeded')));
        $this->assertFalse(SendPushNotification::isDeadTokenError(null));
        $this->assertFalse(SendPushNotification::isDeadTokenError(['unexpected' => 'body']));
    }
}
