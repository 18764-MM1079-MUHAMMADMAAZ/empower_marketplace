<?php

return [

    /*
    | Behind a proxy or load balancer every visitor would otherwise appear to come from the proxy's
    | address, which is what the attempt limits and the activity log record. Set TRUSTED_PROXIES to
    | the proxy's address(es), comma separated, or to * when this server can only be reached
    | through the proxy. Leave it empty when visitors connect to this server directly.
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
