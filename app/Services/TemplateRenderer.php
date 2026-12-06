<?php

namespace App\Services;

use App\Exceptions\TemplateRenderException;

class TemplateRenderer
{
    /**
     * Render template with variables
     */
    public function render(string $template, array $variables): string
    {
        $message = $template;

        foreach ($variables as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $value = json_encode($value);
            }
            $message = str_replace("{{" . $key . "}}", (string) $value, $message);
        }

        return $message;
    }

    /**
     * Render template strictly - throws exception if variables remain unresolved
     *
     * @param string $template The template string with {{variable}} placeholders
     * @param object $target Object with getTemplateVariables() method (Contact, Customer, etc.)
     * @return string Rendered message
     * @throws TemplateRenderException If any variables are unresolved
     */
    public function renderStrict(string $template, object $target): string
    {
        $variables = $target->getTemplateVariables();
        $message = $this->render($template, $variables);

        // Check for unresolved variables
        preg_match_all('/\{\{(\w+)\}\}/', $message, $matches);
        if (!empty($matches[1])) {
            throw new TemplateRenderException(
                'Unresolved variables: ' . implode(', ', $matches[1]),
                $matches[1]
            );
        }

        return $message;
    }

    /**
     * Extract variables from template
     */
    public function extractVariables(string $template): array
    {
        preg_match_all('/\{\{(\w+)\}\}/', $template, $matches);
        return array_unique($matches[1] ?? []);
    }

    /**
     * Calculate SMS segments
     */
    public function isSingleSegmentSMS(string $message): bool
    {
        if (!preg_match('/^[\x20-\x7E\r\n]*$/D', $message) || str_contains($message, '`')) return false;
        $septets = strlen($message) + preg_match_all('/[\^{}\\\\\[\]~|]/', $message);
        return $septets > 0 && $septets <= 160;
    }

    public function calculateSMSSegments(string $message): int
    {
        $length = mb_strlen($message);
        if ($length <= 160) return 1;
        return (int) ceil($length / 153);
    }

    /**
     * Sanitize for SMS (GSM-7)
     */
    public function sanitizeForSMS(string $message): string
    {
        // Replace Azerbaijani chars
        $replacements = [
            'ə' => 'e', 'Ə' => 'E', 'ç' => 'c', 'Ç' => 'C',
            'ş' => 's', 'Ş' => 'S', 'ğ' => 'g', 'Ğ' => 'G',
            'ü' => 'u', 'Ü' => 'U', 'ö' => 'o', 'Ö' => 'O',
            'ı' => 'i', 'İ' => 'I',
        ];
        $message = str_replace(array_keys($replacements), array_values($replacements), $message);

        // Keep only GSM-7 chars
        return preg_replace('/[^\x20-\x7E\n]/', '', $message);
    }

    /**
     * Estimate cost
     */
    public function estimateCost(string $template, int $count, float $pricePerSms = 0.05): array
    {
        $segments = $this->calculateSMSSegments($template);
        return [
            'segments' => $segments,
            'total_sms' => $count * $segments,
            'cost' => round($count * $segments * $pricePerSms, 2),
        ];
    }
}
