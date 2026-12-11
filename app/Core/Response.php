<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

final class Response
{
    /** @var array<string, array{0: string, 1: string}> */
    private array $headers = [];

    /** @param array<string, string> $headers */
    public function __construct(private string $body = '', private int $status = 200, array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return new self($body, $status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /** Redirection interne uniquement (chemin commençant par un seul "/") : pas de redirection ouverte. */
    public static function redirect(string $to, int $status = 302): self
    {
        if (preg_match('#^/(?![/\\\\])[^\r\n]*$#D', $to) !== 1) {
            throw new InvalidArgumentException('Redirection externe ou invalide refusée.');
        }
        return new self('', $status, ['Location' => $to, 'Cache-Control' => 'no-store']);
    }

    public function header(string $name, string $value): self
    {
        if (preg_match('/[\r\n\0]/', $name . $value) === 1 || preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1) {
            throw new InvalidArgumentException('En-tête HTTP invalide.');
        }
        $this->headers[strtolower($name)] = [$name, $value];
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

    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)][1] ?? null;
    }

    /** Réponse à HEAD : mêmes en-têtes, pas de corps. */
    public function discardBody(): self
    {
        $this->headers['content-length'] = ['Content-Length', (string) strlen($this->body)];
        $this->body = '';
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header_remove('X-Powered-By');
            foreach ($this->headers as [$name, $value]) {
                header($name . ': ' . $value, true);
            }
        }
        echo $this->body;
    }
}
