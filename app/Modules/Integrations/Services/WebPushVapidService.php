<?php

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\WebPushSubscription;
use App\Modules\Platform\Models\PlatformSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenSSLAsymmetricKey;

class WebPushVapidService
{
    private const P256_SPKI_HEADER_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * Return existing VAPID public/private keypair, or generate and persist one once.
     *
     * @return array{public_key: string, private_pem: string}
     */
    public function getOrGenerateKeypair(): array
    {
        $envPub = config('services.vapid.public_key') ?: env('VAPID_PUBLIC_KEY');
        $envPrivPem = config('services.vapid.private_pem') ?: env('VAPID_PRIVATE_PEM');
        if (! empty($envPub) && ! empty($envPrivPem)) {
            return ['public_key' => (string) $envPub, 'private_pem' => (string) $envPrivPem];
        }

        $storedPub = PlatformSetting::query()->where('key', 'vapid_public_key')->value('value');
        $storedPriv = PlatformSetting::query()->where('key', 'vapid_private_pem')->value('value');
        if (! empty($storedPub) && ! empty($storedPriv)) {
            return ['public_key' => (string) $storedPub, 'private_pem' => (string) $storedPriv];
        }

        $key = $this->createEcKey();
        $details = openssl_pkey_get_details($key);
        if (! is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) {
            throw new \RuntimeException('Failed to extract EC P-256 coordinates for VAPID keypair.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $publicKey = $this->base64UrlEncode("\x04".$x.$y);

        openssl_pkey_export($key, $privatePem, null, $this->opensslConfigArgs());

        PlatformSetting::query()->updateOrCreate(
            ['key' => 'vapid_public_key'],
            [
                'group' => 'push',
                'value' => $publicKey,
                'value_type' => 'string',
                'description' => 'VAPID public key (base64url uncompressed P-256)',
            ]
        );
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'vapid_private_pem'],
            [
                'group' => 'push',
                'value' => $privatePem,
                'value_type' => 'string',
                'description' => 'VAPID private EC P-256 PEM',
            ]
        );

        return ['public_key' => $publicKey, 'private_pem' => $privatePem];
    }

    /**
     * Send an RFC 8292 + RFC 8291 encrypted Web Push notification to all active user subscriptions.
     *
     * @param  array<string, mixed>  $payload
     */
    public function sendToUser(int $userId, array $payload): int
    {
        $subs = WebPushSubscription::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->get();

        $sent = 0;
        foreach ($subs as $sub) {
            if ($this->sendToSubscription($sub, $payload)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendToSubscription(WebPushSubscription $subscription, array $payload): bool
    {
        try {
            $keys = $this->getOrGenerateKeypair();
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $encrypted = $this->encryptPayload(
                $jsonPayload,
                $subscription->public_key,
                $subscription->auth_token
            );

            $parsedUrl = parse_url($subscription->endpoint);
            $audience = ($parsedUrl['scheme'] ?? 'https').'://'.($parsedUrl['host'] ?? '');
            if (! empty($parsedUrl['port'])) {
                $audience .= ':'.$parsedUrl['port'];
            }

            $jwt = $this->buildVapidJwt($audience, $keys['private_pem']);

            $response = Http::timeout(8)
                ->withHeaders([
                    'Authorization' => "vapid t={$jwt}, k={$keys['public_key']}",
                    'Content-Encoding' => 'aes128gcm',
                    'TTL' => '2419200',
                    'Urgency' => 'high',
                ])
                ->withBody($encrypted, 'application/octet-stream')
                ->post($subscription->endpoint);

            if (in_array($response->status(), [404, 410], true)) {
                $subscription->update(['is_active' => false]);

                return false;
            }

            if ($response->successful()) {
                $subscription->update(['last_pushed_at' => now()]);

                return true;
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('VAPID WebPush dispatch failed', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Build RFC 8291 aes128gcm encrypted Web Push payload body.
     */
    public function encryptPayload(string $plaintext, string $userPublicKeyB64u, string $authTokenB64u): string
    {
        $uaPubRaw = $this->base64UrlDecode($userPublicKeyB64u);
        $authSecret = $this->base64UrlDecode($authTokenB64u);

        if (strlen($uaPubRaw) !== 65 || ord($uaPubRaw[0]) !== 0x04) {
            throw new \InvalidArgumentException('Invalid P-256 subscription public key.');
        }

        $spki = hex2bin(self::P256_SPKI_HEADER_HEX).$uaPubRaw;
        $peerPem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
        $peerKey = openssl_pkey_get_public($peerPem);
        if ($peerKey === false) {
            throw new \RuntimeException('Unable to load subscriber P-256 public key.');
        }

        $localKey = $this->createEcKey();
        $localDetails = openssl_pkey_get_details($localKey);
        $asPubRaw = "\x04"
            .str_pad($localDetails['ec']['x'], 32, "\0", STR_PAD_LEFT)
            .str_pad($localDetails['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $sharedSecret = openssl_pkey_derive($peerKey, $localKey, 32);
        if (! is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            throw new \RuntimeException('ECDH shared secret derivation failed.');
        }

        $salt = random_bytes(16);
        $ikm = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\x00".$uaPubRaw.$asPubRaw, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = '';
        $ciphertext = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new \RuntimeException('AES-128-GCM WebPush encryption failed.');
        }

        return $salt.pack('N', 4096).chr(65).$asPubRaw.$ciphertext.$tag;
    }

    public function buildVapidJwt(string $audience, string $privatePem): string
    {
        $header = $this->base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $subject = config('app.url') ? 'mailto:alerts@jagate.in' : 'mailto:alerts@jagate.in';
        $claims = $this->base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => $subject,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header.'.'.$claims;
        $privKey = openssl_pkey_get_private($privatePem);
        if ($privKey === false) {
            throw new \RuntimeException('Invalid VAPID private PEM.');
        }

        $derSig = '';
        if (! openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Failed to sign VAPID JWT.');
        }

        $rawSig = $this->derToRawEcdsa($derSig);

        return $signingInput.'.'.$this->base64UrlEncode($rawSig);
    }

    private function createEcKey(): OpenSSLAsymmetricKey
    {
        $args = array_merge([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ], $this->opensslConfigArgs());

        $key = @openssl_pkey_new($args);
        if ($key instanceof OpenSSLAsymmetricKey) {
            return $key;
        }

        throw new \RuntimeException('Unable to generate EC P-256 keypair via OpenSSL.');
    }

    /**
     * @return array<string, string>
     */
    private function opensslConfigArgs(): array
    {
        $envConf = getenv('OPENSSL_CONF');
        if (is_string($envConf) && $envConf !== '' && file_exists($envConf)) {
            return ['config' => $envConf];
        }

        foreach ([
            '/etc/ssl/openssl.cnf',
            'C:/xampp/php/extras/ssl/openssl.cnf',
            'C:/xampp/apache/conf/openssl.cnf',
        ] as $candidate) {
            if (file_exists($candidate)) {
                return ['config' => $candidate];
            }
        }

        return [];
    }

    private function derToRawEcdsa(string $der): string
    {
        $offset = 2; // Skip 0x30 + totalLen
        if (ord($der[1]) & 0x80) {
            $offset += (ord($der[1]) & 0x7F);
        }

        if (ord($der[$offset]) !== 0x02) {
            throw new \RuntimeException('Invalid ECDSA DER R marker.');
        }
        $rLen = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLen);
        $offset += 2 + $rLen;

        if (ord($der[$offset]) !== 0x02) {
            throw new \RuntimeException('Invalid ECDSA DER S marker.');
        }
        $sLen = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return substr($r, -32).substr($s, -32);
    }

    public function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function base64UrlDecode(string $data): string
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        return (string) base64_decode($padded, true);
    }
}
