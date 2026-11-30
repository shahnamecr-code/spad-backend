<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_panel_root_redirects_to_login(): void
    {
        $this->get('/')->assertRedirect('/spad-login/login');
    }
}
