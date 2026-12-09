<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_with_debugging_off_a_crash_shows_a_plain_page_without_internals(): void
    {
        config(['app.debug' => false]);
        Route::get('/__crash', fn () => throw new RuntimeException('SQLSTATE secret-table password=hunter2'))->middleware('web');

        $this->get('/__crash')->assertStatus(500)
            ->assertDontSee('secret-table')
            ->assertDontSee('hunter2')
            ->assertDontSee('RuntimeException')
            ->assertDontSee('vendor/laravel');

        $this->getJson('/__crash')->assertStatus(500)
            ->assertExactJson(['message' => 'Server Error']);
    }
}
