<?php

namespace App\Models\Concerns;

use App\Support\RgDb;

/** Rg* models live on the Resort Guru database (see App\Support\RgDb). */
trait OnRgConnection
{
    public function getConnectionName()
    {
        return RgDb::name();
    }
}
