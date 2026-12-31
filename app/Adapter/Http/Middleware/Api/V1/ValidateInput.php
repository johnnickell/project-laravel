<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Responder\Api\V1\Validations\AccountFormResponder;
use Closure;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use LogicException;
use ReflectionMethod;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the selected action's field rules on its declared input source.
 */
final class ValidateInput
{
    /** @param Closure(Request): Response $next */
    public function handle(
        #[SensitiveParameter] Request $request,
        Closure $next,
        string $source,
        ?string $operation = null,
        string $limit = '0'
    ): Response {
        $route = $request->route();
        $declaration = null;
        if ($route instanceof Route && ($class = $route->getControllerClass()) !== null) {
            $declaration = new ReflectionMethod($class, $route->getActionMethod())->getAttributes(Validation::class)[0] ?? null;
        }
        if ($declaration === null) {
            return $next($request);
        }

        $input = match ($source) {
            'query'      => $this->query($request),
            'json-field' => $this->jsonField($request),
            'account'    => $this->account($request, $operation, (int) $limit),
            default      => throw new LogicException('Unknown validation input source.')
        };
        $validation = $declaration->newInstance();
        try {
            $data = new ValidationService()->validateDeclared($input, $validation);
        } catch (ValidationException $failure) {
            $form = $validation->formName();
            throw $form === null ? new InvalidInput() : app(AccountFormResponder::class)->failure($form, $failure);
        }

        $request->attributes->set(ApplicationData::class, $data);
        try {
            return $next($request);
        } finally {
            $request->attributes->remove(ApplicationData::class);
        }
    }

    /** @return array<array-key, string> */
    private function query(Request $request): array
    {
        // PHP's parsed query bag collapses repeated keys, including encoded aliases.
        $raw = (string) $request->server->get('QUERY_STRING', '');
        $values = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            if (isset($values[$key])) {
                throw new InvalidInput();
            }
            $values[$key] = urldecode($value);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function jsonField(#[SensitiveParameter] Request $request): array
    {
        $raw = stream_get_contents($request->getContent(true), 8193);
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        if (
            $type !== 'application/json' || $raw === false || strlen($raw) > 8192
            || $request->server->get('QUERY_STRING', '') !== ''
        ) {
            throw new InvalidInput();
        }

        // Revoke's closed declaration requires its one string field.
        return JsonObjectDecoder::decode($raw);
    }

    /**
     * Decodes an admitted account request and applies its attempt budget when configured.
     *
     * @return array<string, mixed>
     */
    private function account(#[SensitiveParameter] Request $request, ?string $operation, int $limit): array
    {
        // Resolve the HTTPS-bound transport only for browser account routes.
        $input = app(AccountTransport::class)->object($request);
        if ($operation !== null) {
            app(AccountAttempts::class)->check($request, $operation, $limit);
        }

        return $input;
    }
}
