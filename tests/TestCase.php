<?php

namespace Tests;

use App\Http\Controllers\CareCloudMsaController;
use App\Http\Controllers\OrderFormController;
use App\Models\Order;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A request a test forgot to fake fails at once instead of reaching a real service from .env.
        Http::preventStrayRequests();

        // Checkout requires the CareCloud MSA to have been opened before the Terms & Conditions
        // are accepted. Most tests are about something else, so start as if it was; the tests for
        // that rule (PortalTest) clear this first.
        session()->put(CareCloudMsaController::SESSION_KEY, now()->toIso8601String());
    }

    /** The client has opened the Order Form of every order that exists now (certifying needs it). */
    protected function viewOrderForms(): void
    {
        foreach (Order::pluck('id') as $id) {
            session()->put(OrderFormController::VIEWED_KEY.$id, now()->toIso8601String());
        }
    }
}
