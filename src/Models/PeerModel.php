<?php

declare(strict_types=1);

namespace Mercurius\Peer\Models;

/**
 * One model a neighbour gives: its name, kind, what it reads, its window and price. `paid` says whether the first giver
 * pays per token (`key`) or not at all (`none` — a subscription, a free or local model).
 *
 * spec: brief/network.md#методы-моделей-в-протоколе
 */
final class PeerModel {
    public const KINDS = ['chat', 'image', 'voice', 'film', 'speech', 'vision', 'video'];
    public const INPUTS = ['text', 'image', 'audio', 'video', 'file'];
    public const PRICE_UNITS = ['mtok_in', 'mtok_out', 'call', 'second'];
    public const PAID = ['key', 'none'];

    /**
     * @param list<string> $input
     * @param list<string> $efforts
     * @param list<string> $voices
     * @param array<string, float> $price unit => usd; units: mtok_in, mtok_out, call, second
     */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $title,
        public readonly array $input,
        public readonly ?int $context,
        public readonly ?int $maxOutput,
        public readonly bool $tools,
        public readonly array $efforts,
        public readonly array $voices,
        public readonly array $price,
        public readonly string $paid,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'title' => $this->title, 'input' => $this->input,
            'context' => $this->context, 'maxOutput' => $this->maxOutput, 'tools' => $this->tools,
            'efforts' => $this->efforts, 'voices' => $this->voices, 'price' => $this->price, 'paid' => $this->paid,
        ];
    }
}
