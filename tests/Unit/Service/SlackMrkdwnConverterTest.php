<?php

namespace Tests\Unit\Service;

use App\Service\SlackMrkdwnConverter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

class SlackMrkdwnConverterTest extends TestCase
{
    private SlackMrkdwnConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->converter = new SlackMrkdwnConverter;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function firstParagraph(string $text): array
    {
        return $this->converter->convert($text)['content'][0]['content'];
    }

    public function test_plain_text_becomes_single_paragraph(): void
    {
        $this->assertSame(
            ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hello world']]]]],
            $this->converter->convert('hello world'),
        );
    }

    public function test_inline_marks_are_converted(): void
    {
        $nodes = $this->firstParagraph('a *bold* b _it_ c ~gone~ d `code`');

        $this->assertSame([
            ['type' => 'text', 'text' => 'a '],
            ['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' b '],
            ['type' => 'text', 'text' => 'it', 'marks' => [['type' => 'italic']]],
            ['type' => 'text', 'text' => ' c '],
            ['type' => 'text', 'text' => 'gone', 'marks' => [['type' => 'strike']]],
            ['type' => 'text', 'text' => ' d '],
            ['type' => 'text', 'text' => 'code', 'marks' => [['type' => 'code']]],
        ], $nodes);
    }

    public function test_links_with_and_without_labels(): void
    {
        $nodes = $this->firstParagraph('<https://example.com|Example> and <https://plain.test>');

        $this->assertSame('Example', $nodes[0]['text']);
        $this->assertSame('https://example.com', $nodes[0]['marks'][0]['attrs']['href']);
        $this->assertSame('https://plain.test', $nodes[2]['text']);
        $this->assertSame('https://plain.test', $nodes[2]['marks'][0]['attrs']['href']);
    }

    public function test_non_http_links_are_left_as_text(): void
    {
        $nodes = $this->firstParagraph('<javascript:alert(1)|click>');

        $this->assertSame([['type' => 'text', 'text' => '<javascript:alert(1)|click>']], $nodes);
    }

    public function test_multiline_text_and_blank_lines(): void
    {
        $doc = $this->converter->convert("one\n\ntwo");

        $this->assertCount(3, $doc['content']);
        $this->assertSame(['type' => 'paragraph'], $doc['content'][1]);
    }

    /**
     * A closing ``` on its own line appends an empty line, leaving a trailing "\n" in the block.
     */
    #[Group('known-bug')]
    public function test_fenced_code_block(): void
    {
        $doc = $this->converter->convert("before\n```\nline 1\nline 2\n```\nafter");

        $this->assertSame('codeBlock', $doc['content'][1]['type']);
        $this->assertSame("line 1\nline 2", $doc['content'][1]['content'][0]['text']);
        $this->assertSame('after', $doc['content'][2]['content'][0]['text']);
    }

    public function test_unterminated_code_block_is_still_emitted(): void
    {
        $doc = $this->converter->convert("```\nno end");

        $this->assertSame('codeBlock', $doc['content'][0]['type']);
        $this->assertSame('no end', $doc['content'][0]['content'][0]['text']);
    }

    public function test_slack_emoji_shortcodes_are_transliterated(): void
    {
        $text = $this->firstParagraph('ship it :rocket:')[0]['text'];

        $this->assertStringContainsString('🚀', $text);
    }

    public function test_empty_payload_produces_empty_paragraph(): void
    {
        $this->assertSame(['type' => 'doc', 'content' => [['type' => 'paragraph']]], $this->converter->convertPayload([]));
    }

    public function test_payload_text_is_used_without_blocks(): void
    {
        $doc = $this->converter->convertPayload(['text' => '*Up*']);

        $this->assertSame([['type' => 'bold']], $doc['content'][0]['content'][0]['marks']);
    }

    public function test_block_kit_payload_is_converted(): void
    {
        $doc = $this->converter->convertPayload(['blocks' => [
            ['type' => 'header', 'text' => ['text' => 'Monitor down']],
            ['type' => 'section', 'fields' => [['text' => "*Service*\napi"]]],
            ['type' => 'divider'],
            ['type' => 'context', 'elements' => [['text' => 'at 10:00']]],
            ['type' => 'actions', 'elements' => [['type' => 'button', 'url' => 'https://status.test', 'text' => ['text' => 'Open']]]],
            ['type' => 'unknown'],
        ]]);

        $this->assertSame(['heading', 'paragraph', 'paragraph', 'horizontalRule', 'paragraph', 'paragraph'], array_column($doc['content'], 'type'));
        $this->assertSame(3, $doc['content'][0]['attrs']['level']);
        $this->assertSame('https://status.test', $doc['content'][5]['content'][0]['marks'][0]['attrs']['href']);
    }

    public function test_attachment_blocks_and_text_fallback(): void
    {
        $doc = $this->converter->convertPayload(['attachments' => [
            ['blocks' => [['type' => 'section', 'text' => ['text' => 'from blocks']]]],
            ['text' => 'from text'],
        ]]);

        $this->assertSame('from blocks', $doc['content'][0]['content'][0]['text']);
        $this->assertSame('from text', $doc['content'][1]['content'][0]['text']);
    }
}
