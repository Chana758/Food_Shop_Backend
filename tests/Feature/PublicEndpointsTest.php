<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Safe tests: they do not write to the database, so they can run against any DB.
 */
class PublicEndpointsTest extends TestCase
{
    public function test_ping_answers_for_the_keep_alive_pinger(): void
    {
        $this->getJson('/api/ping')
            ->assertOk()
            ->assertJson(['status' => 'ok', 'db' => 'ok'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_guests_can_search_without_logging_in(): void
    {
        $this->getJson('/api/search?q=a')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }
}
