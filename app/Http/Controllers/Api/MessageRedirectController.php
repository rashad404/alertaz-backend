<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

class MessageRedirectController extends Controller
{
    public function __invoke(string $code)
    {
        $link = DB::table('message_links')->where('code', $code)->first();
        abort_unless($link, 404);
        // HEAD requests and link previews must not change delivery status.
        if (request()->isMethod('GET')) Message::whereKey($link->message_id)->whereNull('clicked_at')->update(['clicked_at' => now()]);
        return redirect()->away($link->destination)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
