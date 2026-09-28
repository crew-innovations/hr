<?php

declare(strict_types=1);

namespace App\Core;

class Response
{
    /** @var array<string,string> */
    protected array $headers = [];

    /** @var null|callable():void */
    protected $streamer = null;

    public function __construct(protected string $body = '', protected int $status = 200, array $headers = [])
    {
        $this->headers = $headers;
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public static function redirect(string $url, int $status = 302): self
    {
        if (!preg_match('#^https?://#', $url)) {
            $url = url($url);
        }
        return new self('', $status, ['Location' => $url]);
    }

    /**
     * Streams a private file. The caller must have authorised access already.
     */
    public static function download(string $path, string $downloadName, string $contentType = 'application/octet-stream', bool $inline = false): self
    {
        $response = new self('', 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes($downloadName, '"\\') . '"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->streamer = static function () use ($path): void {
            readfile($path);
        };
        return $response;
    }

    /** Streams a stored upload that may be gzip-compressed at rest (stored_gzip = 1), decompressed. */
    public static function storedFile(string $path, bool $gzip, string $downloadName, string $contentType, bool $inline = true): self
    {
        $response = self::download($path, $downloadName, $contentType, $inline);
        if ($gzip) {
            $size = \App\Services\FileCompressor::gzipOriginalSize($path);
            if ($size !== null) {
                $response->headers['Content-Length'] = (string) $size;
            } else {
                unset($response->headers['Content-Length']);
            }
            $response->streamer = static function () use ($path): void {
                readgzfile($path);
            };
        }
        return $response;
    }

    public static function file(string $content, string $downloadName, string $contentType): self
    {
        return new self($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . addcslashes($downloadName, '"\\') . '"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function withHeader(string $name, string $value): static
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        if ($this->streamer !== null) {
            ($this->streamer)();
            return;
        }
        echo $this->body;
    }
}
