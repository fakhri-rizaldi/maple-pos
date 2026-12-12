<?php

use Illuminate\Support\Facades\Route;

it('is available in the testing environment', function () {
    $this->get('/dev/kit')->assertOk();
});

it('is not available outside local', function () {
    // Re-register routes under a production environment: the kit route must be gone.
    $this->app->detectEnvironment(fn () => 'production');
    Route::setRoutes(new Illuminate\Routing\RouteCollection);
    require base_path('routes/web.php');
    Route::getRoutes()->refreshNameLookups();

    $this->get('/dev/kit')->assertNotFound();

    // Restore: later tests in this process share the router and the environment.
    $this->app->detectEnvironment(fn () => 'testing');
    Route::setRoutes(new Illuminate\Routing\RouteCollection);
    require base_path('routes/web.php');
    Route::getRoutes()->refreshNameLookups();
});
