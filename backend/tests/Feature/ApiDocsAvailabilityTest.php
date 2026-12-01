<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiDocsAvailabilityTest extends TestCase
{
    public function test_api_docs_are_hidden_when_disabled(): void
    {
        config(['docs.enabled' => false]);

        foreach ([
            '/docs',
            '/docs/partner',
            '/docs/hq',
            '/docs/openapi.json',
            '/docs/openapi.partner.json',
            '/docs/openapi.hq.json',
        ] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_api_docs_remain_available_when_enabled(): void
    {
        config(['docs.enabled' => true]);

        $this->get('/docs')->assertOk();
    }
}
