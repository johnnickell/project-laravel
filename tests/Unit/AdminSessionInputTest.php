<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AdminSessionInputTest extends TestCase
{
    #[TestWith([[], 1, 25])]
    #[TestWith([['page' => '1000', 'per_page' => '100'], 1000, 100])]
    public function test_pagination_maps_validated_strings_and_supplies_defaults(array $fields, int $page, int $perPage): void
    {
        $pagination = AdminSessionInput::pagination(new ApplicationData($fields));

        self::assertSame($page, $pagination->page());
        self::assertSame($perPage, $pagination->perPage());
    }

    public function test_session_and_reason_map_to_the_package_input(): void
    {
        $id = '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a';

        self::assertSame($id, AdminSessionInput::session($id)->toString());
        self::assertSame('Retired device', AdminSessionInput::reason('  Retired device  ')->toString());
    }

    public function test_mistyped_route_user_becomes_invalid_input(): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::user('not-a-uuid');
    }

    public function test_mistyped_route_session_becomes_invalid_input(): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::session('not-a-uuid');
    }

    #[TestWith(['  '])]
    #[TestWith(['See https://example.test/documentation'])]
    public function test_reason_rejects_blank_or_private_audit_text(string $reason): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::reason($reason);
    }

    #[TestWith(['application/json', '{"reason":"Invalid \z"}'])]
    #[TestWith(['text/plain', '{"reason":"Retired device"}'])]
    public function test_invalid_content_is_rejected_before_the_validated_input_is_published(string $type, string $body): void
    {
        $request = Request::create('/unused', 'DELETE', server: ['CONTENT_TYPE' => $type], content: $body);
        $action = RevokeAdminSessionAction::class.'@handle';
        $route = new Route('DELETE', '/unused', ['uses' => $action, 'controller' => $action]);
        $request->setRouteResolver(static fn (): Route => $route);

        $this->expectException(InvalidInput::class);
        new ValidateInput()->handle($request, static fn () => self::fail('Invalid JSON must not reach the next step.'), 'json-field');
    }
}
