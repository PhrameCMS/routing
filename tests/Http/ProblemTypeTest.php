<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Http;

use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProblemTypeTest extends TestCase
{
    public function testClassIsFinalReadonlyAndNonInstantiable(): void
    {
        $reflection = new ReflectionClass(ProblemType::class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertFalse($reflection->isInstantiable());

        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPrivate());
    }

    public function testCanonicalProblemTypeConstantsUsePhrameCmsOrgDomain(): void
    {
        $expected = [
            'BASE_URI' => 'https://phramecms.org/problems/',
            'ABOUT_BLANK' => 'about:blank',
            'BAD_REQUEST' => 'https://phramecms.org/problems/bad-request',
            'UNAUTHORIZED' => 'https://phramecms.org/problems/unauthorized',
            'FORBIDDEN' => 'https://phramecms.org/problems/forbidden',
            'NOT_FOUND' => 'https://phramecms.org/problems/not-found',
            'METHOD_NOT_ALLOWED' => 'https://phramecms.org/problems/method-not-allowed',
            'CONTENT_TOO_LARGE' => 'https://phramecms.org/problems/content-too-large',
            'UNSUPPORTED_MEDIA_TYPE' => 'https://phramecms.org/problems/unsupported-media-type',
            'VALIDATION_ERROR' => 'https://phramecms.org/problems/validation-error',
            'INTERNAL_SERVER_ERROR' => 'https://phramecms.org/problems/internal-server-error',
        ];

        self::assertSame('https://phramecms.org/problems/', ProblemType::BASE_URI);
        self::assertSame('about:blank', ProblemType::ABOUT_BLANK);
        self::assertSame('https://phramecms.org/problems/bad-request', ProblemType::BAD_REQUEST);
        self::assertSame('https://phramecms.org/problems/unauthorized', ProblemType::UNAUTHORIZED);
        self::assertSame('https://phramecms.org/problems/forbidden', ProblemType::FORBIDDEN);
        self::assertSame('https://phramecms.org/problems/not-found', ProblemType::NOT_FOUND);
        self::assertSame('https://phramecms.org/problems/method-not-allowed', ProblemType::METHOD_NOT_ALLOWED);
        self::assertSame('https://phramecms.org/problems/content-too-large', ProblemType::CONTENT_TOO_LARGE);
        self::assertSame('https://phramecms.org/problems/unsupported-media-type', ProblemType::UNSUPPORTED_MEDIA_TYPE);
        self::assertSame('https://phramecms.org/problems/validation-error', ProblemType::VALIDATION_ERROR);
        self::assertSame('https://phramecms.org/problems/internal-server-error', ProblemType::INTERNAL_SERVER_ERROR);

        $reflection = new ReflectionClass(ProblemType::class);
        $actual = $reflection->getConstants();

        self::assertSame($expected, $actual);
        self::assertCount(count($actual), array_unique($actual));

        foreach ($actual as $name => $uri) {
            if ($name === 'BASE_URI' || $name === 'ABOUT_BLANK') {
                continue;
            }

            self::assertStringStartsWith(ProblemType::BASE_URI, $uri);
            self::assertMatchesRegularExpression('/\Ahttps:\/\/phramecms\.org\/problems\/[a-z]+(?:-[a-z]+)*\z/', $uri);
        }
    }

    public function testCsrfMiddlewareForbiddenTypeReferencesCanonicalConstant(): void
    {
        self::assertSame(ProblemType::FORBIDDEN, CsrfMiddleware::FORBIDDEN_TYPE);
        self::assertSame('https://phramecms.org/problems/forbidden', CsrfMiddleware::FORBIDDEN_TYPE);
    }
}
