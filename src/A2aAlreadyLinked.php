<?php

declare(strict_types=1);

namespace Mercurius\Peer;

use RuntimeException;

/**
 * The neighbour refused the handshake: a connection between the two agents already exists. One connection serves a
 * pair both ways; the one that came first stays.
 *
 * spec: brief/network.md#одно-соединение-и-агент-без-адреса
 */
final class A2aAlreadyLinked extends RuntimeException {}
