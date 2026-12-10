<?php

declare(strict_types=1);

/**
 * Shared session startup.
 *
 * PHP 8.6 rejects a browser session id that is not already stored on the
 * server. Drafts are filed under that id, so a rejected id would hide them.
 * Strict mode stays off so session_start() keeps the id the browser sent.
 */

/**
 * Starts the application session when none is active.
 */
function ensureAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Lets session_start() adopt an id that has no session file yet.
    ini_set('session.use_strict_mode', '0');
    session_start();
}

/**
 * Stops the active session, if any, and starts one under $sessionId.
 *
 * Used when the browser sends a session id the server does not currently
 * have stored. The id is kept instead of being replaced.
 */
function activateSessionId(string $sessionId): string
{
    if ($sessionId === '') {
        ensureAppSession();
        return (string) session_id();
    }

    if (session_status() === PHP_SESSION_ACTIVE && session_id() === $sessionId) {
        return $sessionId;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    // Lets session_start() adopt an id that has no session file yet.
    ini_set('session.use_strict_mode', '0');
    if (session_id($sessionId) === false) {
        ensureAppSession();
        return (string) session_id();
    }

    session_start();

    return (string) session_id();
}