<?php

namespace Tests;

use App\Support\Currency;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Валюта подключённой базы запоминается на несколько секунд; тест,
        // поменявший настройку, не должен оставить её следующему.
        Currency::forget();
    }
}
