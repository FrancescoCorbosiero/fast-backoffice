<?php

declare(strict_types=1);

return [

    /*
    | The connector Claude uses to work in the back office (docs/assistant.md).
    | Off, neither the MCP endpoint nor the OAuth routes exist.
    */
    'enabled' => (bool) env('ASSISTANT_ENABLED', false),

];
