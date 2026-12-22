<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class View
{
    /**
     * Rend app/Views/<template>.php dans un gabarit (layout). Dans le gabarit, $content est le HTML
     * déjà produit (de confiance) ; toute autre donnée affichée doit passer par e().
     *
     * @param array<string, mixed> $data
     */
    public static function render(string $template, array $data = [], ?string $layout = null): string
    {
        // Les partials (commencent par 'partials/') n'ont jamais de layout
        if ($layout === null && str_starts_with($template, 'partials/')) {
            $layout = false;
        } elseif ($layout === null) {
            $layout = 'layouts/app';
        }
        $content = self::capture($template, $data);
        return $layout === false ? $content : self::capture($layout, array_merge($data, ['content' => $content]));
    }

    private static function capture(string $template, array $data): string
    {
        if (preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $template) !== 1) {
            throw new InvalidArgumentException('Nom de vue invalide.');
        }
        $file = Config::path('app/Views/' . $template . '.php');
        if (!is_file($file)) {
            throw new RuntimeException('Vue introuvable : ' . $template);
        }
        $render = static function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
                return (string) ob_get_clean();
            } catch (Throwable $e) {
                ob_end_clean();
                throw $e;
            }
        };
        return $render($file, $data);
    }
}
