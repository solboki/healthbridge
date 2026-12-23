<?php

declare(strict_types=1);

// Stand-ins for the few private pieces of Nextcloud that its public
// interfaces lean on. The real ones exist on a server, not in the tests.

namespace OC\Hooks;

if (!interface_exists(Emitter::class)) {
	interface Emitter {
	}
}
