<?php

return [

    /*
     * Our relay on a hosting in Ukraine, see deploy/relay: some sites refuse addresses of other
     * countries. Empty: they are asked directly, that works from a computer in Ukraine.
     */
    'relay' => [
        'url' => env('SOURCES_RELAY_URL'),
        'key' => env('SOURCES_RELAY_KEY'),
    ],

];
