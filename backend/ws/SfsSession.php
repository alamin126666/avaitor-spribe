<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * One connected SFS2X client.
 */
final class SfsSession
{
    public const STATE_NEW       = 0;
    public const STATE_HANDSHAKE = 1;
    public const STATE_LOGGED_IN = 2;

    public int $id;
    /** @var resource */
    public $socket;
    public string $buffer = '';
    public int $state = self::STATE_NEW;

    /** @var array<string,mixed>|null Authenticated user row. */
    public ?array $user = null;
    public ?int $userId = null;
    public string $username = '';
    public string $operator = '';
    public string $currency = 'BDT';
    public string $zone = 'aviator';

    public float $lastPing = 0.0;
    public float $connectedAt = 0.0;

    /** Last round id this session was told about (changeState dedupe). */
    public ?int $lastRoundId = null;
    public string $lastPhase = '';

    /** @param resource $socket */
    public function __construct(int $id, $socket)
    {
        $this->id = $id;
        $this->socket = $socket;
        $this->connectedAt = microtime(true);
        $this->lastPing = microtime(true);
    }

    public function isLoggedIn(): bool
    {
        return $this->state === self::STATE_LOGGED_IN && $this->userId !== null;
    }
}
