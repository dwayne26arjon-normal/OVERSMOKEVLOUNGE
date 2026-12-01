<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use Illuminate\View\View;

class AdminActivityLogController extends Controller
{
    public function index(): View
    {
        return view('admin.activity-logs.index', [
            'activities' => AdminActivityLog::query()
                ->with('user')
                ->latest()
                ->paginate(25),
        ]);
    }
}
