<?php
declare(strict_types=1);

namespace Avaaitor\Game;

/**
 * Provably-fair crash point generation.
 *
 * Algorithm (Bustabit-compatible):
 *   1. hash  = HMAC_SHA256(key = serverSeed, message = "clientSeed:nonce")
 *   2. int   = first 52 bits of hash as integer
 *   3. raw   = floor((100 * 2^52 - int) / (2^52 - int)) / 100
 *   4. crash = raw * (1 - houseEdge), clamped to [1.00, maxMultiplier]
 *
 * Verification: publish serverSeedHash before the round, reveal serverSeed after.
 */
final class ProvablyFair
{
    private const E52 = 4503599627370496; // 2^52

    public static function generateServerSeed(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashSeed(string $serverSeed): string
    {
        return hash('sha256', $serverSeed);
    }

    /**
     * Deterministic crash point for a given seed triple.
     */
    public static function crashPoint(
        string $serverSeed,
        string $clientSeed,
        int $nonce,
        float $houseEdge = 0.03,
        float $maxMultiplier = 1000.0
    ): float {
        $hash = hash_hmac('sha256', $clientSeed . ':' . $nonce, $serverSeed);
        $hex  = substr($hash, 0, 13); // 52 bits
        $int  = (int)hexdec($hex);

        if ($int === 0) {
            return $maxMultiplier;
        }

        $raw = (int)floor((100 * self::E52 - $int) / (self::E52 - $int)) / 100;

        // Apply house edge (instant-crash probability)
        $crash = $raw * (1.0 - $houseEdge);

        $crash = max(1.00, min($maxMultiplier, $crash));

        return round($crash, 2);
    }

    /**
     * Multiplier at a given elapsed time (seconds) since round start.
     */
    public static function multiplierAt(float $elapsedSeconds, float $growthRate = 0.06): float
    {
        if ($elapsedSeconds <= 0) {
            return 1.00;
        }
        return round(pow(1.0 + $growthRate, $elapsedSeconds), 2);
    }

    /**
     * Seconds needed to reach a multiplier.
     */
    public static function timeToReach(float $multiplier, float $growthRate = 0.06): float
    {
        if ($multiplier <= 1.0) {
            return 0.0;
        }
        return log($multiplier) / log(1.0 + $growthRate);
    }

    /**
     * Verify a revealed round.
     */
    public static function verify(
        string $serverSeed,
        string $clientSeed,
        int $nonce,
        float $expectedCrash,
        float $houseEdge = 0.03,
        float $maxMultiplier = 1000.0
    ): bool {
        $hash = self::hashSeed($serverSeed);
        $calc = self::crashPoint($serverSeed, $clientSeed, $nonce, $houseEdge, $maxMultiplier);
        return abs($calc - $expectedCrash) < 0.005;
    }

    /**
     * Build a verification payload for the public API.
     */
    public static function proof(array $round): array
    {
        return [
            'round_no'         => (int)$round['round_no'],
            'server_seed_hash' => $round['server_seed_hash'],
            'server_seed'      => $round['server_seed'],
            'client_seed'      => $round['client_seed'],
            'nonce'            => (int)$round['nonce'],
            'crash_point'      => (float)$round['crash_point'],
            'algorithm'        => 'HMAC-SHA256(serverSeed, clientSeed:nonce) -> 52-bit -> 1/(1-x)',
            'house_edge'       => (float)\Avaaitor\Core\Config::get('game.house_edge', 0.03),
        ];
    }
}
