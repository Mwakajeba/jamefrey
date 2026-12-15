<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;

class CmcsManagementController extends Controller
{
    public function index()
    {
        return view('cmcs.management.index');
    }
}
