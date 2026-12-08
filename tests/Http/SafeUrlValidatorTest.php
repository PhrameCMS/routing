<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Http;

use PhrameCms\Routing\Http\SafeUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafeUrlValidatorTest extends TestCase
{
    #[DataProvider('validRelativePathsProvider')]
    public function testAcceptsValidRelativePaths(string $path): void
    {
        self::assertTrue(SafeUrlValidator::isSafeRelativePath($path));
        self::assertTrue(SafeUrlValidator::isSafeUrl($path));
        self::assertSame($path, SafeUrlValidator::sanitizeUrl($path));
        self::assertSame($path, SafeUrlValidator::sanitizeUrl('  ' . $path . '  '));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validRelativePathsProvider(): iterable
    {
        yield 'root' => ['/'];
        yield 'nested path' => ['/admin/content/node/article'];
        yield 'query and fragment' => ['/posts/hello?preview=1#top'];
        yield 'path with spaces' => ['/files/my report.pdf'];
    }

    #[DataProvider('validExternalUrlsProvider')]
    public function testAcceptsValidHttpAndHttpsUrls(string $url): void
    {
        self::assertFalse(SafeUrlValidator::isSafeRelativePath($url));
        self::assertTrue(SafeUrlValidator::isSafeUrl($url));
        self::assertSame($url, SafeUrlValidator::sanitizeUrl($url));
        self::assertSame($url, SafeUrlValidator::sanitizeUrl(' ' . $url . ' '));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validExternalUrlsProvider(): iterable
    {
        yield 'https' => ['https://example.test/posts/hello'];
        yield 'http without trailing slash' => ['http://example.test'];
        yield 'http with port' => ['http://localhost:8080/blog/1'];
        yield 'uppercase scheme' => ['HTTPS://EXAMPLE.TEST/article'];
    }

    #[DataProvider('unsafeUrlsProvider')]
    public function testRejectsUnsafeUrlsAndSchemes(string $url): void
    {
        self::assertFalse(SafeUrlValidator::isSafeRelativePath($url));
        self::assertFalse(SafeUrlValidator::isSafeUrl($url));
        self::assertNull(SafeUrlValidator::sanitizeUrl($url));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsafeUrlsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'relative without leading slash' => ['posts/hello'];
        yield 'protocol-relative' => ['//evil.example/phish'];
        yield 'backslash protocol-relative' => ['/\\evil.example/phish'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'uppercase javascript' => ['JAVASCRIPT:alert(1)'];
        yield 'data scheme' => ['data:text/html,<script>alert(1)</script>'];
        yield 'vbscript scheme' => ['vbscript:msgbox(1)'];
        yield 'ftp scheme' => ['ftp://files.example.test/a.txt'];
        yield 'https without host' => ['https:///no-host'];
        yield 'https with empty host and port' => ['https://:80/no-host'];
        yield 'https with space' => ['https://example.test/a b'];
        yield 'crlf injection' => ["/admin\r\nX-Injected: 1"];
        yield 'trailing newline' => ["/admin/content\n"];
        yield 'leading tab before path' => ["\t/admin"];
        yield 'trailing tab after path' => ["/admin\t"];
        yield 'leading newline before url' => ["\nhttps://example.test/page"];
        yield 'null byte' => ["/admin\x00"];
        yield 'del control character in path' => ["/admin\x7F"];
        yield 'del control character in url' => ["https://example.test/page\x7F"];
    }

    public function testSurroundingSpacesAreRejectedByValidatorsButTrimmedBySanitizeUrl(): void
    {
        self::assertFalse(SafeUrlValidator::isSafeRelativePath(' /admin'));
        self::assertFalse(SafeUrlValidator::isSafeUrl(' /admin'));
        self::assertFalse(SafeUrlValidator::isSafeUrl('https://example.test '));
        self::assertSame('/admin', SafeUrlValidator::sanitizeUrl(' /admin '));
        self::assertSame('https://example.test', SafeUrlValidator::sanitizeUrl(' https://example.test '));
    }

    public function testSanitizeUrlHandlesNull(): void
    {
        self::assertNull(SafeUrlValidator::sanitizeUrl(null));
    }
}
