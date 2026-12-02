<?php

declare(strict_types=1);

namespace Mercurius\Peer\Models;

use Mercurius\Peer\A2a;

/**
 * The answer to ListModels: the models a neighbour gives us and the limit it set for us. The answer is untrusted data —
 * a model with a bad name or kind is dropped, numbers out of range become unknown, at most A2a::MODELS_MAX models.
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerModelList {
    private const CONTEXT_MAX = 10_000_000;
    private const PRICE_MAX = 1000.0;
    private const PERIODS = ['day', 'week', 'month'];

    /**
     * @param list<PeerModel> $models
     * @param array{usd: ?float, tokens: ?int, period: string, usedUsd: float, usedTokens: int, resetsAt: ?int}|null $limit
     */
    public function __construct(public readonly array $models, public readonly ?array $limit) {}

    public static function parse(mixed $result): self {
        if (!is_array($result)) {
            return new self([], null);
        }
        $models = [];
        $seen = [];
        /** @var mixed $item */
        foreach (is_array($result['models'] ?? null) ? $result['models'] : [] as $item) {
            if (count($models) >= A2a::MODELS_MAX) {
                break;
            }
            $model = is_array($item) ? self::model($item) : null;
            if ($model !== null && !isset($seen[$model->kind . ' ' . $model->id])) {
                $seen[$model->kind . ' ' . $model->id] = true;
                $models[] = $model;
            }
        }
        /** @var mixed $limit */
        $limit = $result['limit'] ?? null;
        return new self($models, is_array($limit) ? self::limit($limit) : null);
    }

    /** @param array<array-key, mixed> $item */
    private static function model(array $item): ?PeerModel {
        $id = $item['id'] ?? null;
        $kind = $item['kind'] ?? null;
        if (!is_string($id) || !ModelId::valid($id) || !is_string($kind) || !in_array($kind, PeerModel::KINDS, true)) {
            return null;
        }
        $title = ModelId::clean(self::text($item, 'title'), 200);
        $price = [];
        /**
         * @var array-key $unit
         * @var mixed $usd
         */
        foreach (is_array($item['price'] ?? null) ? $item['price'] : [] as $unit => $usd) {
            if (is_string($unit) && in_array($unit, PeerModel::PRICE_UNITS, true) && (is_int($usd) || is_float($usd)) && $usd >= 0 && $usd <= self::PRICE_MAX) {
                $price[$unit] = (float) $usd;
            }
        }
        $paid = self::text($item, 'paid');
        return new PeerModel(
            $id,
            $kind,
            $title === '' ? $id : $title,
            self::words($item['input'] ?? null, PeerModel::INPUTS),
            self::count($item['context'] ?? null, self::CONTEXT_MAX),
            self::count($item['maxOutput'] ?? null, self::CONTEXT_MAX),
            ($item['tools'] ?? false) === true,
            self::words($item['efforts'] ?? null, null),
            self::words($item['voices'] ?? null, null),
            $price,
            in_array($paid, PeerModel::PAID, true) ? $paid : 'key',
        );
    }

    /**
     * @param array<array-key, mixed> $limit
     * @return array{usd: ?float, tokens: ?int, period: string, usedUsd: float, usedTokens: int, resetsAt: ?int}
     */
    private static function limit(array $limit): array {
        $period = self::text($limit, 'period');
        return [
            'usd' => self::money($limit['usd'] ?? null),
            'tokens' => self::count($limit['tokens'] ?? null, PHP_INT_MAX),
            'period' => in_array($period, self::PERIODS, true) ? $period : 'day',
            'usedUsd' => self::money($limit['usedUsd'] ?? null) ?? 0.0,
            'usedTokens' => self::count($limit['usedTokens'] ?? null, PHP_INT_MAX) ?? 0,
            'resetsAt' => self::count($limit['resetsAt'] ?? null, PHP_INT_MAX),
        ];
    }

    /** @param array<array-key, mixed> $from */
    private static function text(array $from, string $key): string {
        return isset($from[$key]) && is_string($from[$key]) ? $from[$key] : '';
    }

    private static function money(mixed $value): ?float {
        return (is_int($value) || is_float($value)) && $value >= 0 ? (float) $value : null;
    }

    private static function count(mixed $value, int $max): ?int {
        return is_int($value) && $value >= 0 && $value <= $max ? $value : null;
    }

    /**
     * Short plain words: from $allowed when given, else names of efforts and voices.
     *
     * @param list<string>|null $allowed
     * @return list<string>
     */
    private static function words(mixed $value, ?array $allowed): array {
        $words = [];
        /** @var mixed $word */
        foreach (is_array($value) ? $value : [] as $word) {
            if (count($words) >= 64 || !is_string($word)) {
                continue;
            }
            $ok = $allowed !== null ? in_array($word, $allowed, true) : preg_match('~^[A-Za-z0-9._-]{1,64}$~D', $word) === 1;
            if ($ok && !in_array($word, $words, true)) {
                $words[] = $word;
            }
        }
        return $words;
    }
}
