<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Development stand-in for graph.facebook.com (WHATSAPP_HTTP_FAKE=true). It answers the calls this
 * application makes with fixed sample data. Messages "sent" here never reach WhatsApp, are stored
 * with transport=mock and are excluded from reports. The dashboard shows a mock-mode banner.
 */
class MockGraph
{
    public const PHONE = ['id' => 'MOCK_PHONE_ID', 'display_phone_number' => '+1 555-010-0100', 'verified_name' => 'Mock Business'];

    public function respond(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
        $segments = array_values(array_filter(explode('/', $path)));
        array_shift($segments); // version
        $method = $request->method();
        $token = Str::after((string) ($request->header('Authorization')[0] ?? ''), 'Bearer ');

        if ($token === 'invalid') {
            return Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'type' => 'OAuthException', 'code' => 190, 'fbtrace_id' => 'MOCK']], 401);
        }

        return match (true) {
            $method === 'POST' && ($segments[1] ?? null) === 'messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => $request['to'], 'wa_id' => ltrim((string) $request['to'], '+')]],
                'messages' => [['id' => 'wamid.MOCK'.Str::upper(Str::random(24)), 'message_status' => 'accepted']],
            ]),
            ($segments[1] ?? null) === 'subscribed_apps' => Http::response($method === 'GET' ? ['data' => [['whatsapp_business_api_data' => ['name' => 'Mock app']]]] : ['success' => true]),
            ($segments[1] ?? null) === 'message_templates' => Http::response(['data' => self::templates(), 'paging' => ['cursors' => ['before' => 'a', 'after' => 'b']]]),
            ($segments[1] ?? null) === 'phone_numbers' => Http::response(['data' => [['id' => $request['phone_number_id'] ?? self::PHONE['id']] + self::PHONE]]),
            ($segments[0] ?? null) === 'debug_token' => Http::response(['data' => ['is_valid' => true, 'expires_at' => 0, 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management']]]),
            count($segments) === 1 && str_contains((string) ($request->data()['fields'] ?? $this->query($request, 'fields')), 'display_phone_number') => Http::response([
                'id' => $segments[0],
                'display_phone_number' => self::PHONE['display_phone_number'],
                'verified_name' => self::PHONE['verified_name'],
                'quality_rating' => 'GREEN',
                'status' => 'CONNECTED',
                'name_status' => 'APPROVED',
                'platform_type' => 'CLOUD_API',
                'throughput' => ['level' => 'STANDARD'],
                'whatsapp_business_manager_messaging_limit' => 'TIER_2K',
                'health_status' => ['can_send_message' => 'AVAILABLE', 'entities' => []],
            ]),
            count($segments) === 1 => Http::response(['id' => $segments[0], 'name' => 'Mock WhatsApp Business Account', 'account_review_status' => 'APPROVED']),
            default => Http::response(['error' => ['message' => "Mock Graph has no answer for {$method} {$path}", 'code' => 100]], 400),
        };
    }

    private function query(Request $request, string $key): ?string
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

        return $q[$key] ?? null;
    }

    public static function templates(): array
    {
        return [
            ['id' => '900000000000001', 'name' => 'hello_world', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hello World'],
                    ['type' => 'BODY', 'text' => 'Welcome and congratulations!! This message demonstrates your ability to send a WhatsApp message notification from the Cloud API.'],
                    ['type' => 'FOOTER', 'text' => 'WhatsApp Business Platform sample message'],
                ], 'quality_score' => ['score' => 'GREEN']],
            ['id' => '900000000000002', 'name' => 'spring_offer', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['https://example.com/sample.jpg']]],
                    ['type' => 'BODY', 'text' => 'Hi {{1}}, our spring collection is here. Use code {{2}} for 15% off until Sunday.', 'example' => ['body_text' => [['Sara', 'SPRING15']]]],
                    ['type' => 'FOOTER', 'text' => 'Reply STOP to unsubscribe'],
                    ['type' => 'BUTTONS', 'buttons' => [
                        ['type' => 'URL', 'text' => 'Shop now', 'url' => 'https://example.com/shop/{{1}}', 'example' => ['https://example.com/shop/spring']],
                        ['type' => 'QUICK_REPLY', 'text' => 'Stop promotions'],
                    ]],
                ], 'quality_score' => ['score' => 'UNKNOWN']],
            ['id' => '900000000000003', 'name' => 'order_update', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'NAMED',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hi {{customer_name}}, your order {{order_id}} has shipped.', 'example' => ['body_text_named_params' => [['param_name' => 'customer_name', 'example' => 'Sara'], ['param_name' => 'order_id', 'example' => 'A-1001']]]],
                ], 'quality_score' => ['score' => 'GREEN']],
            ['id' => '900000000000004', 'name' => 'winter_sale', 'language' => 'en', 'status' => 'REJECTED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL', 'rejected_reason' => 'INVALID_FORMAT',
                'components' => [['type' => 'BODY', 'text' => 'Big winter sale!!!']]],
        ];
    }
}
