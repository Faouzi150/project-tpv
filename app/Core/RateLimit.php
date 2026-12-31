<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;

/** Single-host fixed windows, independent of cookies and user-supplied proxy headers. */
final class RateLimit
{
    public static function check(Request $r): void
    {
        $path = $r->path();
        $write = !in_array($r->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        [$group, $limit, $seconds] = match (true) {
            $write && $path === '/login' => ['login', 15, 900],
            $write && $path === '/inscription' => ['register', 5, 900],
            str_starts_with($path, '/api/') || str_starts_with($path, '/health') => ['api', 120, 60],
            $write => ['write', 60, 60],
            default => ['', 0, 0],
        };
        if (!$limit) {
            return;
        }
        $dir = Config::path('storage/cache/rate');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new HttpException(503);
        }
        $key = hash('sha256', $r->ip());
        // Bounded file count. Expired entries are reclaimed under the same lock.
        $f = fopen($dir . '/' . $group . '-' . substr($key, 0, 2), 'c+b');
        if (!$f) {
            throw new HttpException(503);
        }
        try {
            if (!flock($f, LOCK_EX)) {
                throw new HttpException(503);
            }
            $window = intdiv(time(), $seconds);
            $raw = stream_get_contents($f);
            $state = $raw === '' ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (($state['window'] ?? null) !== $window) {
                $state = ['window' => $window, 'counts' => []];
            }
            $count = $state['counts'][$key] ?? 0;
            if ($count > $limit) {
                throw new HttpException(429, 'Trop de requêtes.', ['Retry-After' => (string) max(1, ($window + 1) * $seconds - time())]);
            }
            $state['counts'][$key] = $count + 1;
            $data = json_encode($state, JSON_THROW_ON_ERROR);
            rewind($f);
            if (!ftruncate($f, 0) || fwrite($f, $data) !== strlen($data) || !fflush($f)) {
                throw new HttpException(503);
            }
            if ($count === $limit) {
                Logger::warning('request.rate_limited', ['group' => $group]);
                throw new HttpException(429, 'Trop de requêtes.', ['Retry-After' => (string) max(1, ($window + 1) * $seconds - time())]);
            }
        } finally {
            fclose($f);
        }
    }
}
