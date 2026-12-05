<?php

namespace Tests\Feature\WhatsApp;

use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\MockGraph;
use App\Services\WhatsApp\TemplateMessageBuilder;
use Tests\TestCase;

class TemplateBuilderTest extends TestCase
{
    private function template(string $name, array $overrides = []): WhatsAppTemplate
    {
        $t = collect(MockGraph::templates())->firstWhere('name', $name);

        return new WhatsAppTemplate(array_merge([
            'name' => $t['name'], 'language' => $t['language'], 'status' => $t['status'], 'category' => $t['category'],
            'parameter_format' => $t['parameter_format'], 'components_json' => $t['components'],
        ], $overrides));
    }

    public function test_reads_requirements(): void
    {
        $req = (new TemplateMessageBuilder)->requirements($this->template('spring_offer'));

        $this->assertSame('IMAGE', $req['header']);
        $this->assertSame(['1', '2'], $req['body_variables']);
        $this->assertSame([['index' => 0, 'type' => 'url', 'text' => 'Shop now']], $req['buttons']);
    }

    public function test_builds_positional_components_with_media_and_url_button(): void
    {
        $out = (new TemplateMessageBuilder)->build($this->template('spring_offer'), [
            'header_media' => ['link' => 'https://cdn.example.com/spring.jpg'],
            'body' => ['Sara', 'SPRING15'],
            'buttons' => [0 => 'spring'],
        ]);

        $this->assertSame([], $out['errors']);
        $this->assertSame([
            ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => 'https://cdn.example.com/spring.jpg']]]],
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Sara'], ['type' => 'text', 'text' => 'SPRING15']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'spring']]],
        ], $out['components']);
    }

    public function test_builds_named_parameters(): void
    {
        $out = (new TemplateMessageBuilder)->build($this->template('order_update'), ['body' => ['customer_name' => 'Sara', 'order_id' => 'A-1']]);

        $this->assertSame([], $out['errors']);
        $this->assertSame(['type' => 'text', 'text' => 'Sara', 'parameter_name' => 'customer_name'], $out['components'][0]['parameters'][0]);
    }

    public function test_reports_every_problem_before_sending(): void
    {
        $out = (new TemplateMessageBuilder)->build($this->template('spring_offer'), [
            'header_media' => ['link' => 'http://insecure.example.com/a.jpg'],
            'body' => ['Sara', "two\nlines"],
        ]);

        $this->assertCount(3, $out['errors']);
        $this->assertStringContainsString('image header', $out['errors'][0]);
        $this->assertStringContainsString('line break', $out['errors'][1]);
        $this->assertStringContainsString('Shop now', $out['errors'][2]);
    }

    public function test_refuses_unapproved_templates(): void
    {
        $out = (new TemplateMessageBuilder)->build($this->template('winter_sale'), []);
        $this->assertStringContainsString('REJECTED', $out['errors'][0]);
    }

    public function test_renders_a_preview(): void
    {
        $preview = (new TemplateMessageBuilder)->render($this->template('spring_offer'), ['body' => ['Sara']]);
        $this->assertSame('Hi Sara, our spring collection is here. Use code {{2}} for 15% off until Sunday.', $preview['body']);
    }
}
