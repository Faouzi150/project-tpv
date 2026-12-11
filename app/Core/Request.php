<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;
use JsonException;

final class Request
{
    /** Clés jamais acceptées depuis l'extérieur : isolation entre entreprises et suppression logique. */
    private const FORBIDDEN_KEYS = ['company_id', 'deleted_at', 'deleted_by'];
    private const METHOD_OVERRIDES = ['PUT', 'PATCH', 'DELETE'];
    private const MAX_JSON_BYTES = 1_048_576;

    /** @var list<string> */
    private array $suspicious = [];

    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $post
     * @param array<string, string> $headers  noms en minuscules
     * @param array<string, mixed>  $server
     * @param array<string, mixed>|null $json
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query = [],
        private array $post = [],
        private array $headers = [],
        private array $server = [],
        private ?array $json = null,
    ) {
        $this->query = $this->clean($this->query, 'query');
        $this->post  = $this->clean($this->post, 'post');
        if ($this->json !== null) {
            $this->json = $this->clean($this->json, 'json');
        }

        $this->method = strtoupper($this->method);
        // Les formulaires HTML ne savent faire que GET/POST : champ caché _method (POST uniquement)
        if ($this->method === 'POST' && isset($this->post['_method']) && is_string($this->post['_method'])) {
            $override = strtoupper($this->post['_method']);
            if (in_array($override, self::METHOD_OVERRIDES, true)) {
                $this->method = $override;
            }
        }
    }

    public static function fromGlobals(): self
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = rawurldecode(is_string($path) ? $path : '/');
        if (!mb_check_encoding($path, 'UTF-8') || str_contains($path, "\0")) {
            throw new HttpException(400, 'Requête invalide.');
        }
        $path = '/' . trim((string) preg_replace('#/+#', '/', $path), '/');

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $json   = null;
        if (str_starts_with($headers['content-type'] ?? '', 'application/json')
            && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_JSON_BYTES + 1);
            if (strlen($raw) > self::MAX_JSON_BYTES) {
                throw new HttpException(413, 'Requête trop volumineuse.');
            }
            try {
                $decoded = $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new HttpException(400, 'JSON invalide.');
            }
            if (!is_array($decoded)) {
                throw new HttpException(400, 'JSON invalide.');
            }
            $json = $decoded;
        }

        return new self($method, $path, $_GET, $_POST, $headers, $_SERVER, $json);
    }

    /** Retire récursivement les clés interdites et garde la trace de leur présence. */
    private function clean(array $data, string $source): array
    {
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_KEYS, true)) {
                $this->suspicious[] = $source . '.' . $key;
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->clean($value, $source);
            }
        }
        return $data;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** Valeur envoyée dans le corps (formulaire ou JSON), jamais dans l'URL. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->json[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->json !== null ? $this->json + $this->post : $this->post;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isSecure(): bool
    {
        $https = (string) ($this->server['HTTPS'] ?? '');
        return $https !== '' && strtolower($https) !== 'off';
    }

    public function wantsJson(): bool
    {
        return $this->json !== null
            || str_contains($this->header('accept') ?? '', 'application/json')
            || strtolower($this->header('x-requested-with') ?? '') === 'xmlhttprequest';
    }

    /** @return list<string> */
    public function suspicious(): array
    {
        return $this->suspicious;
    }
}
