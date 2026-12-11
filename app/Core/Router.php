<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;
use LogicException;

final class Router
{
    private const TYPES = [
        'int'  => '[0-9]{1,18}',
        'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'any'  => '[^/]+',
    ];

    /** @var array<string, list<array{regex: string, types: array<string, string>, handler: callable|array, middleware: list<string>}>> */
    private array $routes = [];
    private string $prefix = '';
    /** @var list<string> */
    private array $groupMiddleware = [];

    public function get(string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    public function put(string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->add('PUT', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->add('PATCH', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->add('DELETE', $pattern, $handler, $middleware);
    }

    /** Groupe de routes partageant un préfixe d'URL et des middlewares. */
    public function group(string $prefix, array $middleware, callable $define): void
    {
        $previousPrefix     = $this->prefix;
        $previousMiddleware = $this->groupMiddleware;
        $this->prefix .= $prefix;
        $this->groupMiddleware = [...$previousMiddleware, ...$middleware];
        try {
            $define($this);
        } finally {
            $this->prefix          = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }
    }

    private function add(string $method, string $pattern, callable|array $handler, array $middleware): void
    {
        $full = '/' . trim($this->prefix . $pattern, '/');
        [$regex, $types] = $this->compile($full);
        $this->routes[$method][] = [
            'regex'      => $regex,
            'types'      => $types,
            'handler'    => $handler,
            'middleware' => [...$this->groupMiddleware, ...$middleware],
        ];
    }

    /** "/app/buses/{id:int}" => regex avec groupe nommé. Types : int, slug, any (défaut). */
    private function compile(string $path): array
    {
        $regex  = '';
        $types  = [];
        $offset = 0;
        preg_match_all('#\{(\w+)(?::(int|slug|any))?\}#', $path, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $regex .= preg_quote(substr($path, $offset, $match[0][1] - $offset), '#');
            $name   = $match[1][0];
            $type   = $match[2][0] ?? 'any';
            $regex .= '(?P<' . $name . '>' . self::TYPES[$type] . ')';
            $types[$name] = $type;
            $offset = $match[0][1] + strlen($match[0][0]);
        }
        $regex .= preg_quote(substr($path, $offset), '#');

        return ['#^' . $regex . '$#D', $types];
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method();
        $isHead = $method === 'HEAD';
        if ($isHead) {
            $method = 'GET';
        }
        $path = $request->path();

        foreach ($this->routes[$method] ?? [] as $route) {
            if (preg_match($route['regex'], $path, $found) === 1) {
                $params = [];
                foreach ($route['types'] as $name => $type) {
                    $params[] = $type === 'int' ? (int) $found[$name] : $found[$name];
                }
                $response = $this->runPipeline($request, $route, $params);
                return $isHead ? $response->discardBody() : $response;
            }
        }

        // Le chemin existe-t-il pour une autre méthode ? (405 plutôt que 404)
        $allowed = [];
        foreach ($this->routes as $otherMethod => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route['regex'], $path) === 1) {
                    $allowed[] = $otherMethod;
                    break;
                }
            }
        }
        if ($allowed !== []) {
            if (in_array('GET', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
            throw new MethodNotAllowedException($allowed);
        }
        throw new NotFoundException();
    }

    private function runPipeline(Request $request, array $route, array $params): Response
    {
        $core = fn (Request $req): Response => $this->toResponse($this->invoke($route['handler'], $req, $params));

        // Le premier middleware déclaré est le plus externe.
        $stack = array_reduce(
            array_reverse($route['middleware']),
            fn (callable $next, string $spec): callable =>
                fn (Request $req): Response => $this->makeMiddleware($spec)->handle($req, $next),
            $core
        );

        return $stack($request);
    }

    private function invoke(callable|array $handler, Request $request, array $params): mixed
    {
        if (is_array($handler)) {
            [$class, $method] = $handler;
            if (!is_string($class) || !str_starts_with($class, 'App\\Controllers\\')
                || !class_exists($class) || !method_exists($class, $method)) {
                throw new LogicException('Contrôleur de route invalide.');
            }
            return (new $class())->$method($request, ...$params);
        }
        return $handler($request, ...$params);
    }

    /** "Classe" ou "Classe:arg1,arg2" (arguments passés au constructeur). */
    private function makeMiddleware(string $spec): MiddlewareInterface
    {
        [$class, $args] = array_pad(explode(':', $spec, 2), 2, '');
        if (!str_starts_with($class, 'App\\Middleware\\') || !class_exists($class)
            || !is_subclass_of($class, MiddlewareInterface::class)) {
            throw new LogicException('Middleware de route invalide : ' . $class);
        }
        return new $class(...($args === '' ? [] : explode(',', $args)));
    }

    private function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            is_string($result)          => Response::html($result),
            is_array($result)           => Response::json($result),
            default                     => throw new LogicException('Un contrôleur doit retourner une Response, un texte ou un tableau.'),
        };
    }
}
