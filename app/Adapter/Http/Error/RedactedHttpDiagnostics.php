<?php

declare(strict_types=1);

namespace App\Adapter\Http\Error;

use App\Adapter\Http\Middleware\Api\V1\ApiTransport;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Logs nothing from the supplied exception, request payload or credentials
 */
final readonly class RedactedHttpDiagnostics implements SafeHttpDiagnostics
{
    public function __construct(private Container $container, private LoggerInterface $logger)
    {
    }

    public function report(Throwable $failure): void
    {
        $request = $this->container->make('request');
        $id = $request instanceof Request ? $request->attributes->get(ApiTransport::CORRELATION) : null;
        $this->logger->notice('Request processing failed.', [
            'correlation_id' => is_string($id) && (Str::isUuid($id) || preg_match('/\A[a-f0-9]{32}\z/', $id) === 1) ? $id : null
        ]);
    }
}
