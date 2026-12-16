<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\URL;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // APP_URL incluye el prefijo /backapi (subcarpeta de despliegue).
        // Sin esto, las peticiones de test salen como /backapi/api/... y
        // ninguna ruta matchea (404). En tests la app vive en la raíz.
        URL::forceRootUrl('http://localhost');
    }
}
