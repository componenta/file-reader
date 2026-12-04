<?php

declare(strict_types=1);

// Load test-only namespaced function overrides before any FileReader call.
// PHP caches the resolved function of an unqualified call at the call site.
// Parallel test workers must see the overrides before the first invocation.
require_once __DIR__ . '/Support/IdentityFault.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';
