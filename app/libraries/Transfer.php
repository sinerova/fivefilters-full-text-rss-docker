<?php
declare(strict_types=1);

/** A response while it is received. */
final class Transfer
{
    public string $headers = '';
    public string $body = '';
    /** The body is not wanted: the transfer was ended after the headers. */
    public bool $headersOnly = false;

    /**
     * @param list<string> $withoutBody MIME types, or their first parts, of which only the headers are wanted
     * @param int $maxBytes of the body, decompressed; a longer one fails the transfer
     */
    public function __construct(private readonly array $withoutBody, private readonly int $maxBytes)
    {
    }

    /** CURLOPT_HEADERFUNCTION */
    public function header(CurlHandle $handle, string $line): int
    {
        // Each response starts again: a proxy's answer to CONNECT and 1xx responses come before the one we want.
        $this->headers = str_starts_with($line, 'HTTP/') ? $line : $this->headers . $line;
        if (trim($line) === '') {
            $mime = (string)Response::mimeOf($this->headers);
            $this->headersOnly = array_intersect([$mime, explode('/', $mime)[0]], $this->withoutBody) !== [];
        }
        return $this->headersOnly ? 0 : strlen($line);
    }

    /** CURLOPT_WRITEFUNCTION */
    public function write(CurlHandle $handle, string $data): int
    {
        $this->body .= $data;
        return strlen($this->body) > $this->maxBytes ? 0 : strlen($data);
    }
}
