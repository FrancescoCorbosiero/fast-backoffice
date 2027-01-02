<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Leads (docs/leads-webhook.md)
|--------------------------------------------------------------------------
|
| The contact forms of the studio's sites send each request to
| POST /webhooks/leads, signed with this secret. Empty: nothing gets in.
|
*/

return [

    'webhook_secret' => env('LEADS_WEBHOOK_SECRET'),

];
