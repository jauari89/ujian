<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function examLocation(array $overrides = []): array
    {
        return ['location' => array_replace([
            'status' => 'granted',
            'latitude' => -7.2756,
            'longitude' => 112.794,
            'accuracy_m' => 12,
        ], $overrides)];
    }
}
