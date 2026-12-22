<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Http;

/**
 * Canonical RFC 9457 Problem Details `type` URI constants for PhrameCMS.
 */
final readonly class ProblemType
{
    public const string BASE_URI = 'https://phramecms.org/problems/';
    public const string ABOUT_BLANK = 'about:blank';

    public const string BAD_REQUEST = self::BASE_URI . 'bad-request';
    public const string UNAUTHORIZED = self::BASE_URI . 'unauthorized';
    public const string FORBIDDEN = self::BASE_URI . 'forbidden';
    public const string NOT_FOUND = self::BASE_URI . 'not-found';
    public const string METHOD_NOT_ALLOWED = self::BASE_URI . 'method-not-allowed';
    public const string CONTENT_TOO_LARGE = self::BASE_URI . 'content-too-large';
    public const string UNSUPPORTED_MEDIA_TYPE = self::BASE_URI . 'unsupported-media-type';
    public const string VALIDATION_ERROR = self::BASE_URI . 'validation-error';
    public const string INTERNAL_SERVER_ERROR = self::BASE_URI . 'internal-server-error';

    private function __construct() {}
}
