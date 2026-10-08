<?php

return [

    /*
    | The CloudOps agent: the only privileged component. The panel reaches it through its Unix
    | socket and never runs privileged commands itself.
    */
    'agent' => [
        'socket' => env('CLOUDOPS_AGENT_SOCKET', '/run/cloudops/agent.sock'),
        'connect_timeout' => (float) env('CLOUDOPS_AGENT_CONNECT_TIMEOUT', 5),
        // Long enough for deploy.run (30 min in the catalogue) plus a margin.
        'timeout' => (int) env('CLOUDOPS_AGENT_TIMEOUT', 1830),
    ],

    'server' => [
        'name' => env('CLOUDOPS_SERVER_NAME', 'local'),
    ],

    /*
    | Signed push webhooks (GitHub, GitLab): POST /hooks/{github|gitlab}/{slug}.
    */
    'webhooks' => [
        'per_minute' => (int) env('CLOUDOPS_WEBHOOKS_PER_MINUTE', 30),
    ],

];
