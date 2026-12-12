<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1;

use Closure;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use LogicException;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the selected action's field rules on its declared input source.
 */
final class ValidateInput
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $source): Response
    {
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
            default      => throw new LogicException('Unknown validation input source.')
        };
        $rules = $declaration->newInstance()->rules();
        if (array_diff_key($input, array_column($rules, 'rules', 'field')) !== []) {
            throw new InvalidInput();
        }
        /** @var array<string, string> $input Only declared field names remain. */
        try {
            $data = new ValidationService()->validate($input, $rules);
        } catch (ValidationException) {
            throw new InvalidInput();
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

    /** @return array<array-key, string> */
    private function jsonField(Request $request): array
    {
        $raw = $request->getContent();
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        // Check for exactly one string member before decoding could collapse duplicate names.
        $string = '"(?:[^"\\\\]++|\\\\.)*"';
        if (
            $type !== 'application/json' || strlen($raw) > 8192
            || preg_match('~\A[ \t\r\n]*\{[ \t\r\n]*'.$string.'[ \t\r\n]*:[ \t\r\n]*'.$string.'[ \t\r\n]*\}[ \t\r\n]*\z~s', $raw) !== 1
            || $request->server->get('QUERY_STRING', '') !== ''
        ) {
            throw new InvalidInput();
        }
        /** @var array<array-key, string>|null $input The wire shape above permits only a string key and value. */
        $input = json_decode($raw, true);

        return $input ?? throw new InvalidInput();
    }
}
