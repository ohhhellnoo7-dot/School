<?php

namespace App\Http\Controllers;

use App\Services\TuitionPaymentNotices;
use Illuminate\Http\Request;

class TuitionPaymentNoticeController extends Controller
{
    public function __invoke(Request $request, TuitionPaymentNotices $notices)
    {
        return response()->view('school.partials.tuition-payment-notices', [
            'tuitionNotices' => $notices->forUser($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }
}
