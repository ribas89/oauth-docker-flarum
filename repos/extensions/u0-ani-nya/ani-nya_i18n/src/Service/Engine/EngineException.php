<?php

namespace aniNya\I18n\Service\Engine;

use GuzzleHttp\Exception\RequestException;
use RuntimeException;
use Throwable;

class EngineException extends RuntimeException
{
    protected ?int $statusCode;

    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        ?int $statusCode = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->statusCode = $statusCode;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public static function wrap(string $engine, Throwable $exception): self
    {
        if ($exception instanceof self) {
            return $exception;
        }

        $details = $exception->getMessage();
        $statusCode = null;

        if ($exception instanceof RequestException && $exception->hasResponse()) {
            $response = $exception->getResponse();
            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();
            $decoded = json_decode($body, true);

            if (is_array($decoded)) {
                $apiError = $decoded['error'] ?? null;
                $details = (is_array($apiError) ? ($apiError['message'] ?? null) : $apiError)
                    ?? $decoded['message']
                    ?? $decoded['detail']
                    ?? $details;
            } elseif (trim($body) !== '') {
                $details = trim($body);
            }

            $details = 'HTTP ' . $statusCode . ': ' . $details;
        }

        $details = trim(preg_replace('/\s+/', ' ', (string) $details) ?? (string) $details);
        if (strlen($details) > 500) {
            $details = substr($details, 0, 497) . '...';
        }

        return new self(
            $engine . ' translation failed: ' . $details,
            0,
            $exception,
            $statusCode
        );
    }
}
