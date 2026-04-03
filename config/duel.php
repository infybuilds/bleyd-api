<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Invite Cache Store
    |--------------------------------------------------------------------------
    |
    | Duel invite tokens must survive across separate HTTP requests. Allow the
    | invite flow to pin itself to a persistent cache store when needed, such
    | as E2E runs that use a lightweight local stack.
    |
    */
    'invite_cache_store' => env(
        'DUEL_INVITE_CACHE_STORE',
        env('APP_ENV') === 'e2e' ? 'database' : env('CACHE_STORE', 'database'),
    ),

    /*
    |--------------------------------------------------------------------------
    | Pending Challenge TTL
    |--------------------------------------------------------------------------
    |
    | Pending duel challenges older than this number of seconds are treated as
    | stale and auto-expired. This prevents abandoned invites from blocking
    | new challenge attempts for the same users.
    |
    */
    'pending_challenge_ttl_seconds' => (int) env('DUEL_PENDING_CHALLENGE_TTL_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Ready Duel TTL
    |--------------------------------------------------------------------------
    |
    | Accepted duels in `ready` state older than this number of seconds are
    | auto-expired. This prevents stale accepted lobbies from blocking users
    | from creating a new duel.
    |
    */
    'ready_duel_ttl_seconds' => (int) env('DUEL_READY_DUEL_TTL_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Unresolved Finalizing TTL
    |--------------------------------------------------------------------------
    |
    | Finalizing duels that have no submitted winner/loser decision and remain
    | untouched longer than this number of seconds are considered stale and
    | auto-expired. This avoids permanent duel lockouts after abandoned flows.
    |
    */
    'unresolved_finalizing_ttl_seconds' => (int) env('DUEL_UNRESOLVED_FINALIZING_TTL_SECONDS', 1800),

    /*
    |--------------------------------------------------------------------------
    | Current Duel Snapshot Rate Limit
    |--------------------------------------------------------------------------
    |
    | Upper bound for calls to GET /api/v1/duels/current per actor. This is a
    | protection rail in case any client starts looping requests again.
    |
    */
    'current_per_minute' => (int) env('DUEL_CURRENT_PER_MINUTE', 30),
];
