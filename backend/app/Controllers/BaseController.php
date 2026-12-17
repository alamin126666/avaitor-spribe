<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Database;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;

/**
 * Shared controller helpers.
 */
abstract class BaseController
{
    protected Database $db;

    public function __construct()
    {
        $this->db = Database::get();
    }

    protected function requireUser(Request $req): array
    {
        if ($req->user === null) {
            Response::error('Unauthorized', 401, 'UNAUTHORIZED');
            exit;
        }
        return $req->user;
    }

    protected function fail(string $message, int $status = 400, string $code = 'BAD_REQUEST', array $details = []): void
    {
        Response::error($message, $status, $code, $details);
    }

    protected function handle(callable $fn): void
    {
        try {
            $fn();
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if ($status < 400 || $status > 599) {
                $status = 400;
            }
            Response::error($e->getMessage(), $status, $this->codeFor($status));
        } catch (\Throwable $e) {
            \Avaaitor\Core\Logger::error('controller exception', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            $debug = (bool)\Avaaitor\Core\Config::get('app.debug', false);
            Response::error(
                $debug ? $e->getMessage() : 'Internal server error',
                500,
                'INTERNAL_ERROR',
                $debug ? ['file' => $e->getFile(), 'line' => $e->getLine()] : []
            );
        }
    }

    private function codeFor(int $status): string
    {
        return match ($status) {
            400     => 'BAD_REQUEST',
            401     => 'UNAUTHORIZED',
            402     => 'INSUFFICIENT_FUNDS',
            403     => 'FORBIDDEN',
            404     => 'NOT_FOUND',
            409     => 'CONFLICT',
            422     => 'VALIDATION_ERROR',
            423     => 'LOCKED',
            429     => 'RATE_LIMITED',
            default => 'ERROR',
        };
    }
}
