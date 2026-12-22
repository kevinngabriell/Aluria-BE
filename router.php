<?php
// Dev router for `php -S`. Deliberately never returns `false` (= serve the
// file from disk): the repo contains .env, scripts/, storage/, docs/,
// migrations/, helpers/ and other non-public files that must not be reachable
// over HTTP. The API has no static assets, so every request goes through the
// front controller. Production equivalent: see deploy/nginx/venken-api-hardening.conf.
require __DIR__ . '/v2/index.php';
