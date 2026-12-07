<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LiveKit Server
    |--------------------------------------------------------------------------
    |
    | Self-hosted on EC2 with an Elastic IP (plan §8), never LiveKit Cloud, so
    | the URL is the WebSocket endpoint the browser dials directly — it does not
    | go through the ALB. `url` is the address this service dials and
    | `public_url` the one the browser dials; they differ only when the backend
    | runs somewhere that cannot share a hostname with the browser.
    |
    | `api_key` / `api_secret` sign every access token *and* every webhook, which
    | is why the two directions need no separate shared secret: LiveKit sends the
    | same key pair back in the webhook's `Authorization` header.
    |
    */

    'livekit' => [
        /*
        | The address *this backend* dials for the Twirp server API, so a
        | containerised deployment names the service (`ws://livekit:7880`).
        */
        'url' => env('LIVEKIT_URL', 'ws://localhost:7880'),

        /*
        | The address the *browser* dials. Same server, and on a single-host
        | setup the same string — which is why this is nullable and
        | `VoiceSessionConnection@url` falls back to `url`.
        |
        | The two stop being the same as soon as the API runs in a container:
        | a learner's browser cannot resolve `livekit`, so a deployment that
        | points LIVEKIT_URL at a service name must also set LIVEKIT_PUBLIC_URL
        | to an address the browser can reach, or every session hands the
        | learner a hostname that does not exist.
        */
        'public_url' => env('LIVEKIT_PUBLIC_URL'),

        'api_key' => env('LIVEKIT_API_KEY'),
        'api_secret' => env('LIVEKIT_API_SECRET'),

        /*
        | Plan §5 asks for a short TTL rather than the SDK default of six hours:
        | the participant token only has to outlive the handshake (15 minutes),
        | and a leaked one should not stay usable for an afternoon.
        */
        'token_ttl_minutes' => (int) env('LIVEKIT_TOKEN_TTL_MINUTES', 15),

        /*
        | The server token's TTL is much shorter: it is an admin bearer that
        | never leaves the backend, minted per request for short Twirp POSTs.
        | A leaked one in a log or dump must expire almost immediately (default 60s).
        */
        'server_token_ttl_seconds' => (int) env('LIVEKIT_SERVER_TOKEN_TTL_SECONDS', 60),

        /*
        | Every server API call is a short Twirp POST; a hung LiveKit node must
        | not hold a GraphQL request open.
        */
        'api_timeout_seconds' => (int) env('LIVEKIT_API_TIMEOUT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Room Policy
    |--------------------------------------------------------------------------
    |
    | A room is created explicitly before the agent is dispatched, so these
    | limits are the server's rather than defaults.
    |
    */

    'room' => [
        /*
        | How long an empty room survives without the agent. Also the backstop
        | for a learner who closes the tab: room_finished then arrives with
        | ROOM_END_IDLE_TIMEOUT, which is what marks the session `abandoned`.
        */
        'empty_timeout_seconds' => (int) env('VOICE_ROOM_EMPTY_TIMEOUT', 300),

        /*
        | The learner plus the agent. Nobody else can join — the room name is
        | derived from a primary key, so it is guessable by design and the cap
        | is what makes guessing harmless. The access token is the real check.
        */
        'max_participants' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Dispatch
    |--------------------------------------------------------------------------
    |
    | Explicit dispatch with job metadata (plan §2), not automatic dispatch: the
    | worker is told which session, grammar point and practice prompt the job is
    | about, so it never has to ask the API what it is supposed to do.
    |
    */

    'agent' => [
        'name' => env('VOICE_AGENT_NAME', 'ai-language-coach'),

        /*
        | How long requestVoiceToken waits for the dispatched agent to join the
        | room before giving up with VOICE_FLEET_BUSY (plan §5 step 4). The
        | learner is holding a spinner for exactly this long.
        */
        'join_timeout_seconds' => (float) env('VOICE_AGENT_JOIN_TIMEOUT', 5),

        /*
        | Poll interval while waiting for that join. LiveKit has no
        | "wait for participant" call, so this is the resolution of the check.
        */
        'poll_interval_ms' => (int) env('VOICE_AGENT_POLL_INTERVAL_MS', 250),
    ],

    /*
    |--------------------------------------------------------------------------
    | Session Limits
    |--------------------------------------------------------------------------
    |
    | Plan §7 checklist: "Rate-limit sessions/day per user".
    | A cost guard against unbounded LiveKit agent dispatches and downstream
    | STT/TTS/LLM usage. Default is 10 sessions per calendar day; the real cap
    | will be calibrated during the January load tests (§6).
    |
    */

    'daily_session_limit' => (int) env('VOICE_DAILY_SESSION_LIMIT', 10),

    /*
    |--------------------------------------------------------------------------
    | Daily Mutation Quotas (Assessments & Custom Scenario Drafting)
    |--------------------------------------------------------------------------
    |
    | Per-user daily ceilings for costly mutations that trigger S3 presigning,
    | Deepgram transcription, or DeepSeek structured LLM generation.
    |
    */

    'daily_assessment_submit_limit' => (int) env('ASSESSMENT_DAILY_SUBMIT_LIMIT', 10),
    'daily_assessment_upload_url_limit' => (int) env('ASSESSMENT_DAILY_UPLOAD_URL_LIMIT', 20),
    'daily_scenario_draft_limit' => (int) env('SCENARIO_DAILY_DRAFT_LIMIT', 20),

    /*
    |--------------------------------------------------------------------------
    | Session Duration
    |--------------------------------------------------------------------------
    |
    | Mirrors the voice agent's own `VOICE_MAX_SESSION_SECONDS` (15 minutes).
    | The billing allowance uses it as the ceiling for a session that has not
    | reported its final duration yet: a room that is still open can cost at
    | most this much, so that is what the in-flight estimate charges.
    |
    */

    'max_session_seconds' => (int) env('VOICE_MAX_SESSION_SECONDS', 900),

    /*
    |--------------------------------------------------------------------------
    | Mistake Analysis Delay
    |--------------------------------------------------------------------------
    |
    | Delay in seconds before running mistake analysis after session finishes,
    | ensuring late turn reports arriving right after room_finished are included.
    |
    */

    'mistake_analysis_delay_seconds' => (int) env('VOICE_MISTAKE_ANALYSIS_DELAY', 10),

    /*
    |--------------------------------------------------------------------------
    | Internal Agent Endpoints
    |--------------------------------------------------------------------------
    |
    | The Python worker reports its own failures here before disconnecting
    | (plan §5 — `POST /internal/sessions/{id}/fail`). LiveKit never sees these:
    | a crashed STT stream is not a room event.
    |
    */

    'internal_secret' => env('VOICE_INTERNAL_SECRET'),

];
