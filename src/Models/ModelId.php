<?php

declare(strict_types=1);

namespace Mercurius\Peer\Models;

/**
 * The names of the models a neighbour gives: the name it gave and the alias its owner chose. A name never holds a comma,
 * a space or an invisible character — lists of models are kept as strings joined by commas.
 *
 * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
 */
final class ModelId {
    private const NAME = '~^[A-Za-z0-9][A-Za-z0-9._:/@-]{0,199}$~D';
    private const ALIAS = '~^[a-z0-9][a-z0-9._-]{0,63}$~D';

    public static function valid(string $id): bool {
        return preg_match(self::NAME, $id) === 1;
    }

    /** An alias has no colon: it names one model, not a provider and a model. */
    public static function alias(string $alias): bool {
        return preg_match(self::ALIAS, $alias) === 1;
    }

    /** A text another agent gave, without control and invisible characters, trimmed to $max characters. */
    public static function clean(string $text, int $max): string {
        $clean = preg_replace('~[\p{Cc}\p{Cf}\x{2028}\x{2029}]+~u', '', $text) ?? '';
        return trim(mb_substr($clean, 0, $max));
    }
}
