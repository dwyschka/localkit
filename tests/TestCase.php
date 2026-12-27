<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests open the panel over plain http; PanelHttpsRedirectTest turns
        // the redirect back on.
        config(['localkit.https.redirect' => false]);
    }
}
