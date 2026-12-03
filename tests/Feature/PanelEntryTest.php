<?php

namespace Tests\Feature;

use Tests\TestCase;

class PanelEntryTest extends TestCase
{
    public function test_the_root_of_the_panel_redirects_to_its_login(): void
    {
        $this->get('/')->assertStatus(302)->assertRedirect('/spad-login/login');
    }
}
