<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\HttpKernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use ReflectionNamedType;
use stdClass;

final class RequestHelperTest extends TestCase
{
    public function testPublicSignaturesUseOnlyPsrInterfaces(): void
    {
        $reflection = new ReflectionClass(RequestHelper::class);

        $extractFormDataParam = $reflection->getMethod('extractFormData')->getParameters()[0];
        self::assertInstanceOf(ReflectionNamedType::class, $extractFormDataParam->getType());
        self::assertSame(ServerRequestInterface::class, $extractFormDataParam->getType()->getName());

        $routeParamRequest = $reflection->getMethod('routeParam')->getParameters()[0];
        self::assertInstanceOf(ReflectionNamedType::class, $routeParamRequest->getType());
        self::assertSame(ServerRequestInterface::class, $routeParamRequest->getType()->getName());
    }

    public function testExtractFormDataPrefersNonEmptyParsedBody(): void
    {
        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($psr17->createStream('reason=from-raw'))
            ->withParsedBody(['reason' => 'from-parsed']);

        self::assertSame(['reason' => 'from-parsed'], RequestHelper::extractFormData($request));
    }

    public function testExtractFormDataFallsBackToUrlEncodedBodyWhenParsedBodyIsNullOrEmpty(): void
    {
        $psr17 = new Psr17Factory();

        $nullParsedBody = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withHeader('Content-Type', 'APPLICATION/X-WWW-FORM-URLENCODED; charset=utf-8')
            ->withBody($psr17->createStream('reason=Nightly+run&dry_run=1'));

        self::assertSame(
            ['reason' => 'Nightly run', 'dry_run' => '1'],
            RequestHelper::extractFormData($nullParsedBody),
        );

        $emptyParsedBody = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($psr17->createStream('name=Alice'))
            ->withParsedBody([]);

        self::assertSame(
            ['name' => 'Alice'],
            RequestHelper::extractFormData($emptyParsedBody),
        );
    }

    public function testExtractFormDataReturnsEmptyArrayWhenBodyIsMissingUnsupportedOrObject(): void
    {
        $psr17 = new Psr17Factory();

        $emptyUrlEncoded = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        self::assertSame([], RequestHelper::extractFormData($emptyUrlEncoded));

        $jsonRequest = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($psr17->createStream('{"a":1}'));
        self::assertSame([], RequestHelper::extractFormData($jsonRequest));

        $objectParsedBody = $psr17->createServerRequest('POST', 'http://localhost/contact')
            ->withParsedBody(new stdClass());
        self::assertSame([], RequestHelper::extractFormData($objectParsedBody));
    }

    public function testStringParamTrimsStringsAndReturnsEmptyForNonStrings(): void
    {
        $params = [
            'name' => '  Alice  ',
            'count' => 42,
            'flag' => true,
            'list' => ['a'],
            'null' => null,
        ];

        self::assertSame('Alice', RequestHelper::stringParam($params, 'name'));
        self::assertSame('', RequestHelper::stringParam($params, 'count'));
        self::assertSame('', RequestHelper::stringParam($params, 'flag'));
        self::assertSame('', RequestHelper::stringParam($params, 'list'));
        self::assertSame('', RequestHelper::stringParam($params, 'null'));
        self::assertSame('', RequestHelper::stringParam($params, 'missing'));
    }

    public function testIsTruthyFlagRecognizesStandardTruthyAndFalsyValues(): void
    {
        self::assertTrue(RequestHelper::isTruthyFlag(true));
        self::assertTrue(RequestHelper::isTruthyFlag(1));
        self::assertTrue(RequestHelper::isTruthyFlag('1'));
        self::assertTrue(RequestHelper::isTruthyFlag(' true '));
        self::assertTrue(RequestHelper::isTruthyFlag('ON'));
        self::assertTrue(RequestHelper::isTruthyFlag('Yes'));

        self::assertFalse(RequestHelper::isTruthyFlag(false));
        self::assertFalse(RequestHelper::isTruthyFlag(0));
        self::assertFalse(RequestHelper::isTruthyFlag(2));
        self::assertFalse(RequestHelper::isTruthyFlag(1.0));
        self::assertFalse(RequestHelper::isTruthyFlag('0'));
        self::assertFalse(RequestHelper::isTruthyFlag('false'));
        self::assertFalse(RequestHelper::isTruthyFlag('off'));
        self::assertFalse(RequestHelper::isTruthyFlag('no'));
        self::assertFalse(RequestHelper::isTruthyFlag(''));
        self::assertFalse(RequestHelper::isTruthyFlag(null));
        self::assertFalse(RequestHelper::isTruthyFlag(['1']));
    }

    public function testExtractValidationMessagesFormatsPathAndRootErrorsAndFallback(): void
    {
        $withErrors = ValidationException::fromResult(
            new ValidationResult([
                new ValidationError('/title', 'Must not be empty.', 'required'),
                new ValidationError('', 'Payload invalid.', 'type'),
            ]),
            'Validation failed.',
        );

        self::assertSame(
            [
                '/title: Must not be empty.',
                'Payload invalid.',
            ],
            RequestHelper::extractValidationMessages($withErrors),
        );

        $withoutErrors = new ValidationException('Fallback validation message.');
        self::assertSame(
            ['Fallback validation message.'],
            RequestHelper::extractValidationMessages($withoutErrors),
        );
    }

    public function testRouteParamHandlesMissingNonArrayNonStringAndValidValues(): void
    {
        $psr17 = new Psr17Factory();

        $missingAttribute = $psr17->createServerRequest('GET', '/posts/hello');
        self::assertSame('', RequestHelper::routeParam($missingAttribute, 'slug'));

        $nonArrayAttribute = $psr17->createServerRequest('GET', '/posts/hello')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, 'invalid');
        self::assertSame('', RequestHelper::routeParam($nonArrayAttribute, 'slug'));

        $populated = $psr17->createServerRequest('GET', '/posts/hello')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                'slug' => 'hello-world',
                'raw' => ' keep-spaces ',
                'id' => 42,
                'tags' => ['news'],
                'empty' => null,
            ]);

        self::assertSame('hello-world', RequestHelper::routeParam($populated, 'slug'));
        self::assertSame(' keep-spaces ', RequestHelper::routeParam($populated, 'raw'));
        self::assertSame('', RequestHelper::routeParam($populated, 'id'));
        self::assertSame('', RequestHelper::routeParam($populated, 'tags'));
        self::assertSame('', RequestHelper::routeParam($populated, 'empty'));
        self::assertSame('', RequestHelper::routeParam($populated, 'missing'));
    }
}
