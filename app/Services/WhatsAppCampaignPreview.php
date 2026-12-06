<?php

namespace App\Services;

use App\Models\{Campaign, Cooldown, Customer, Service, WhatsAppTemplate};

class WhatsAppCampaignPreview
{
    public function planned(Campaign $campaign, int $page = 1, int $perPage = 10): array
    {
        $type = $campaign->targetsServices() ? 'service' : 'customer';
        $query = $type === 'service' ? Service::forClient($campaign->client_id)->where('service_type_id', $campaign->service_type_id)->with('customer')->has('customer') : Customer::forClient($campaign->client_id);
        $query->applyFilter($campaign->filter)->whereNotIn('id', Cooldown::where('campaign_id', $campaign->id)->where('target_type', $type)->active($campaign->cooldown_days ?? 0)->select('target_id'));
        $targets = $query->orderBy('id')->paginate(max(1, min(100, $perPage)), ['*'], 'page', max(1, $page));
        $template = WhatsAppTemplate::where('client_id', $campaign->client_id)->find($campaign->whatsapp_template_id);
        $contacts = collect($targets->items())->map(function ($target) use ($type, $template) {
            $customer = $type === 'service' ? $target->customer : $target;
            $variables = $target->getTemplateVariables();
            $body = $template?->body ?? '';
            foreach ($template?->variables ?? [] as $i => $key) $body = str_replace('{{'.($i + 1).'}}', (string) ($variables[$key] ?? '{{'.$key.'}}'), $body);
            return ['id' => $target->id, 'phone' => $customer->phone, 'email' => $customer->email, 'name' => $target->name, 'rendered_message' => $body, 'message' => $body, 'attributes' => $variables];
        })->all();
        return ['contacts' => $contacts, 'pagination' => ['current_page' => $targets->currentPage(), 'last_page' => $targets->lastPage(), 'per_page' => $targets->perPage(), 'total' => $targets->total()], 'next_run_at' => $campaign->next_run_at?->toIso8601String()];
    }
}
