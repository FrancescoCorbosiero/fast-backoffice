<?php

declare(strict_types=1);

/*
| laravel/mcp (docs/assistant.md). Only Claude's own callback may receive an
| authorization code: the package's default accepts any domain.
*/

return [

    'redirect_domains' => ['https://claude.ai'],

    'custom_schemes' => [],

    'authorization_server' => null,

    'clients' => [],

];
