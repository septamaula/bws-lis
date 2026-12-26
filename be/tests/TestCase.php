<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits(): array
    {
        $uses = array_flip(class_uses_recursive(static::class));

        if (
            isset($uses[DatabaseTransactions::class])
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && ! Schema::hasTable('users')
        ) {
            Artisan::call('migrate', ['--seed' => true, '--no-interaction' => true]);
        }

        return parent::setUpTraits();
    }
}
