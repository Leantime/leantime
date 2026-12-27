<?php

namespace Unit\app\Domain\Projects\Services;

use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * Installing from the command line creates the first project with nobody signed in. Opening it for
 * "the current user" crashed there, so a finished install reported a failure.
 */
final class OpenProjectSignedOutTest extends TestCase
{
    public function test_opening_a_project_with_nobody_signed_in_does_nothing(): void
    {
        session()->forget(['userdata', 'currentProject']);

        $projects = (new \ReflectionClass(Projects::class))->newInstanceWithoutConstructor();

        $this->assertFalse($projects->changeCurrentSessionProject(1));
        $this->assertNull(session('currentProject'));
    }
}
