<?php

use Illuminate\Support\Facades\DB;

test('the application returns a successful response and connects to bookboost_test', function () {
    expect(DB::connection()->getDatabaseName())->toBe('bookboost_test');

    $response = $this->get('/');

    $response->assertStatus(200);
});
