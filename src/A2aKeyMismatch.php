<?php

declare(strict_types=1);

namespace Mercurius\Peer;

use RuntimeException;

/**
 * Who answers at the address of the peer signed with another key than the pinned one. An answer with no signature is
 * not one: a proxy on the way answers so for a peer that is down.
 *
 * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование
 */
final class A2aKeyMismatch extends RuntimeException {}
