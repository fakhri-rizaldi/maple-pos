<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Signs QZ Tray requests so it can remember "Allow". Without keys both answers are empty and QZ Tray asks every time. */
class QzController extends Controller
{
    public function certificate(): Response
    {
        return $this->text(base64_decode((string) config('maple.qz_certificate')));
    }

    public function sign(Request $request): Response
    {
        $hash = $request->validate(['request' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']])['request']; // QZ sends a SHA-256 of the call
        $key = base64_decode((string) config('maple.qz_private_key'));
        if ($key === '') {
            return $this->text('');
        }
        abort_unless(openssl_sign($hash, $signature, $key, OPENSSL_ALGO_SHA512), 500);

        return $this->text(base64_encode($signature));
    }

    private function text(string $body): Response
    {
        return response($body)->header('Content-Type', 'text/plain');
    }
}
