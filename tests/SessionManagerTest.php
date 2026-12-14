<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/session_manager.php';

final class SessionManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        parent::tearDown();
    }

    public function testEnsureAppSessionKeepsAnActiveId(): void
    {
        activateSessionId('kept-session');

        ensureAppSession();

        $this->assertSame('kept-session', session_id());
        $this->assertSame('0', ini_get('session.use_strict_mode'));
    }

    public function testActivateSessionIdStopsTheCurrentSessionAndUsesTheRequestedId(): void
    {
        activateSessionId('first-session');
        $_SESSION['marker'] = 'first';

        $activeId = activateSessionId('second-session');

        $this->assertSame('second-session', $activeId);
        $this->assertSame('second-session', session_id());
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertArrayNotHasKey('marker', $_SESSION);
        $this->assertSame('0', ini_get('session.use_strict_mode'));
    }
}
