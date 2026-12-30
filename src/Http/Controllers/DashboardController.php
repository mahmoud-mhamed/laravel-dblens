<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Support\Access;

class DashboardController extends Controller
{
    /** The default connection, or the first one this user may view when that isn't it. */
    private function firstViewable(ConnectionManager $cm): string
    {
        $default = $cm->default();
        foreach ([$default, ...$cm->available()] as $connection) {
            if (Access::on($connection)->allows('view')) return $connection;
        }

        return $default;
    }

    public function index(ConnectionManager $cm)
    {
        return redirect()->route('dblens.database.show', ['connection' => $this->firstViewable($cm)]);
    }
}
