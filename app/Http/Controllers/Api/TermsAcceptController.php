<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcceptTermsRequest;
use App\Services\Terms\TermsAcceptance;
use Illuminate\Http\Response;

class TermsAcceptController extends Controller
{
    public function __invoke(AcceptTermsRequest $request, TermsAcceptance $terms): Response
    {
        $terms->accept();
        $request->session()->forget('url.intended');

        return response()->noContent();
    }
}
