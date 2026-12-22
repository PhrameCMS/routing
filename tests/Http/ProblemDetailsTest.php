<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Http\ProblemDetails;
use PhrameCms\Routing\Http\ProblemType;

final class ProblemDetailsTest extends TestCase
{
    public function testToArrayEmitsMinimalRfc9457PayloadWithoutOptionalFields(): void
    {
        $problem = new ProblemDetails(
            type: ProblemType::ABOUT_BLANK,
            title: 'Not Found',
            status: 404,
        );

        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Not Found',
            'status' => 404,
        ], $problem->toArray());

        $json = json_encode($problem->toArray(), JSON_THROW_ON_ERROR);
        self::assertSame('{"type":"about:blank","title":"Not Found","status":404}', $json);
    }

    public function testToArrayIncludesDetailInstanceAndCustomExtensions(): void
    {
        $problem = new ProblemDetails(
            type: ProblemType::VALIDATION_ERROR,
            title: 'Unprocessable Content',
            status: 422,
            detail: 'Request payload failed schema validation.',
            instance: '/api/v1/content/node/article',
            extensions: [
                'errors' => [
                    ['path' => 'title', 'message' => 'Must not be empty.'],
                ],
                'correlationId' => 'req-123',
            ],
        );

        self::assertSame([
            'type' => 'https://phramecms.org/problems/validation-error',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'Request payload failed schema validation.',
            'instance' => '/api/v1/content/node/article',
            'errors' => [
                ['path' => 'title', 'message' => 'Must not be empty.'],
            ],
            'correlationId' => 'req-123',
        ], $problem->toArray());
    }

    public function testExtensionsCannotOverwriteReservedRfc9457Members(): void
    {
        $problem = new ProblemDetails(
            type: ProblemType::FORBIDDEN,
            title: 'Forbidden',
            status: 403,
            detail: 'Missing permission.',
            instance: '/api/v1/admin',
            extensions: [
                'type' => 'https://evil.example/override',
                'title' => 'Overwritten',
                'status' => 200,
                'detail' => 'Overwritten detail',
                'instance' => '/overwritten',
                'requiredPermission' => 'admin.access',
            ],
        );

        self::assertSame([
            'type' => 'https://phramecms.org/problems/forbidden',
            'title' => 'Forbidden',
            'status' => 403,
            'detail' => 'Missing permission.',
            'instance' => '/api/v1/admin',
            'requiredPermission' => 'admin.access',
        ], $problem->toArray());
    }
}
