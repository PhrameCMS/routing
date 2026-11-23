<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Composer\Autoload\ClassLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class BootstrapSmokeTest extends TestCase
{
    public function testPsr4AutoloadingIsConfigured(): void
    {
        self::assertTrue(class_exists(self::class));

        $vendorDir = realpath(dirname(__DIR__) . '/vendor');
        self::assertNotFalse($vendorDir);

        $loaders = ClassLoader::getRegisteredLoaders();
        self::assertArrayHasKey($vendorDir, $loaders);

        $prefixes = $loaders[$vendorDir]->getPrefixesPsr4();
        self::assertArrayHasKey('PhrameCms\\Routing\\', $prefixes);
        self::assertArrayHasKey('PhrameCms\\Routing\\Tests\\', $prefixes);

        $expectedSrc = realpath(dirname(__DIR__) . '/src');
        $expectedTests = realpath(dirname(__DIR__) . '/tests');
        self::assertNotFalse($expectedSrc);
        self::assertNotFalse($expectedTests);

        $srcPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['PhrameCms\\Routing\\'],
        );
        $testsPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['PhrameCms\\Routing\\Tests\\'],
        );

        self::assertContains($expectedSrc, $srcPaths);
        self::assertContains($expectedTests, $testsPaths);
    }

    public function testCoreAndHttpDependenciesAreAutoloadable(): void
    {
        self::assertTrue(class_exists(Kernel::class));
        self::assertTrue(class_exists(Psr17Factory::class));

        self::assertTrue(interface_exists(ServerRequestInterface::class));
        self::assertTrue(interface_exists(ResponseInterface::class));
        self::assertTrue(interface_exists(RequestHandlerInterface::class));
        self::assertTrue(interface_exists(MiddlewareInterface::class));
        self::assertTrue(interface_exists(ResponseFactoryInterface::class));
        self::assertTrue(interface_exists(ServerRequestFactoryInterface::class));
        self::assertTrue(interface_exists(StreamFactoryInterface::class));
    }
}
