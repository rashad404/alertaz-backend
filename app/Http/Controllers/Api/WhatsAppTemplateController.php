<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Client, WhatsAppTemplate};
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WhatsAppTemplateController extends Controller
{
    private function authorizeProject(Request $request, int $id): void
    {
        Client::where('user_id', $request->user()->id)->findOrFail($id);
    }

    public function index(Request $request, int $id, WhatsAppService $service)
    {
        $this->authorizeProject($request, $id);
        return response()->json(['status' => 'success', 'data' => [
            'connected' => $service->connected(), 'templates' => WhatsAppTemplate::where('client_id', $id)->latest()->get(),
        ]]);
    }

    public function store(Request $request, int $id)
    {
        $this->authorizeProject($request, $id);
        $data = $request->validate([
            'name' => ['required', 'regex:/^[a-z][a-z0-9_]{0,127}$/', Rule::unique('whatsapp_templates')->where('language', $request->input('language', 'az'))],
            'language' => ['required', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'category' => 'required|in:utility,marketing', 'body' => 'required|string|max:1024',
            'variables' => 'present|array|max:20', 'variables.*' => ['required', 'string', 'regex:/^[a-zA-Z_][a-zA-Z0-9_]*$/'],
            'examples' => 'present|array|max:20', 'examples.*' => 'required|string|max:200',
            'button' => 'nullable|array:text,destination', 'button.text' => 'required_with:button|string|max:25',
            'button.destination' => 'required_with:button|string|max:2000',
        ]);
        preg_match_all('/\{\{(\d+)\}\}/', $data['body'], $matches);
        $positions = array_values(array_unique(array_map('intval', $matches[1]))); sort($positions);
        $count = count($data['variables']);
        if ($positions !== ($count ? range(1, $count) : []) || count($data['examples']) !== $count) {
            throw ValidationException::withMessages(['variables' => 'Provide one field and example for each consecutive body placeholder: {{1}}, {{2}}, ...']);
        }
        if (!empty($data['button'])) {
            $url = preg_replace('/\{\{[a-zA-Z_][a-zA-Z0-9_]*\}\}/', 'value', $data['button']['destination']);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'])) {
                throw ValidationException::withMessages(['button.destination' => 'Use an HTTP or HTTPS URL']);
            }
        }
        return response()->json(['status' => 'success', 'data' => WhatsAppTemplate::create($data + ['client_id' => $id])], 201);
    }

    public function submit(Request $request, int $id, int $templateId, WhatsAppService $service)
    {
        $this->authorizeProject($request, $id);
        $template = WhatsAppTemplate::where('client_id', $id)->findOrFail($templateId);
        abort_unless(in_array($template->meta_status, ['DRAFT', 'REJECTED']), 422, 'Template is already submitted');
        $service->submit($template);
        return response()->json(['status' => 'success', 'data' => $template->fresh()]);
    }

    public function sync(Request $request, int $id, WhatsAppService $service)
    {
        $this->authorizeProject($request, $id);
        $service->sync($id);
        return $this->index($request, $id, $service);
    }
}
