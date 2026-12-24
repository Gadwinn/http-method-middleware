<?php

declare(strict_types=1);

namespace G\HttpMethodMiddleware;

use InvalidArgumentException;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/**
 * Fills the parsed body of the requests PHP does not parse by itself:
 * URL-encoded bodies of PUT, PATCH and DELETE requests, and JSON bodies of any method.
 *
 * The body is read from the PSR-7 stream. A request that already has a parsed body,
 * or whose body is empty, invalid, too large or of another content type, is passed on unchanged.
 */
final class BodyParserMiddleware implements MiddlewareInterface
{
    private const string TYPE_FORM = 'application/x-www-form-urlencoded';
    private const string TYPE_JSON = 'application/json';
    private const string SUFFIX_JSON = '+json';
    private const int DEFAULT_MAX_BYTES = 1_048_576;
    private const int CHUNK_BYTES = 65_536;

    /**
     * @param int $maxBytes Largest body that is parsed: PHP applies post_max_size to POST forms only,
     *                      so nothing else limits what a client can make the application load in memory
     *
     * @throws InvalidArgumentException If the limit is not positive
     */
    public function __construct(private readonly int $maxBytes = self::DEFAULT_MAX_BYTES)
    {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('The maximum body size must be greater than 0.');
        }
    }
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $parsedBody = $request->getParsedBody();

        if ($parsedBody === null || $parsedBody === []) {
            $data = $this->parse($request);

            if ($data !== null) {
                $request = $request->withParsedBody($data);
            }
        }

        return $handler->handle($request);
    }

    /**
     * @return array<mixed>|null Null when the body cannot be parsed
     */
    private function parse(ServerRequestInterface $request): ?array
    {
        $contentType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        $isJson = $contentType === self::TYPE_JSON || str_ends_with($contentType, self::SUFFIX_JSON);

        if (!$isJson && $contentType !== self::TYPE_FORM) {
            return null;
        }

        $content = $this->readBody($request);

        if ($content === '') {
            return null;
        }

        if ($isJson) {
            $data = json_decode($content, true);

            return is_array($data) ? $data : null;
        }

        // Beyond max_input_vars, parse_str() warns and truncates: a partial form is worse than none
        if (substr_count($content, '&') >= ini_parse_quantity((string) ini_get('max_input_vars'))) {
            return null;
        }

        // A raw NUL byte is never valid in a form (it is sent as %00): parse_str() throws since PHP 8.6
        if (str_contains($content, "\0")) {
            return null;
        }
        parse_str($content, $data);

        return $data;
    }

    /**
     * Reads the whole body, or returns an empty string when it exceeds the limit.
     *
     * A seekable stream is rewound for the next reader; another one is consumed.
     */
    private function readBody(ServerRequestInterface $request): string
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $content = '';

        // An empty read ends the body too: some streams never report their end
        while (!$body->eof() && strlen($content) <= $this->maxBytes) {
            $chunk = $body->read(self::CHUNK_BYTES);
            if ($chunk === '') {
                break;
            }
            $content .= $chunk;
        }
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return strlen($content) > $this->maxBytes ? '' : $content;
    }
}
