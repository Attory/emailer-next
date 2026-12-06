<?php

declare(strict_types=1);

namespace App\Tests\Module\Templates;

use App\Module\Templates\Application\TemplateContentPolicy;
use App\Shared\RecipientGreeting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateContentPolicyTest extends TestCase
{
    public function testSanitizerUsesAnExplicitAllowlistAndProducesPlainText(): void
    {
        $policy = new TemplateContentPolicy();
        $prepared = $policy->prepare(
            'Hello {{ contact.first_name }}',
            'Safe preheader',
            '<p onclick="steal()">Hello <strong>{{ contact.display_name }}</strong><script>alert(1)</script><iframe src="https://evil.test"></iframe></p>',
            '',
        );

        self::assertStringNotContainsString('onclick', $prepared['html']);
        self::assertStringNotContainsString('script', $prepared['html']);
        self::assertStringNotContainsString('iframe', $prepared['html']);
        self::assertStringContainsString('{{ contact.display_name }}', $prepared['html']);
        self::assertSame('Hello {{ contact.display_name }}', $prepared['text']);
        self::assertEqualsCanonicalizing(['contact.first_name', 'contact.display_name'], $prepared['fields']);
    }

    public function testAllowedLinksAndUrlMergeFieldsAreRecorded(): void
    {
        $policy = new TemplateContentPolicy();
        $prepared = $policy->prepare('Subject', '', '<p><a href="https://example.test/path">One</a><a href="{{ unsubscribe_url }}">Two</a></p>', 'Text');

        self::assertContains('https://example.test/path', $prepared['links']);
        self::assertContains('{{ unsubscribe_url }}', $prepared['links']);
        self::assertStringContainsString('noopener noreferrer', $prepared['html']);
    }

    public function testSyntheticRenderingEscapesContactValues(): void
    {
        $rendered = (new TemplateContentPolicy())->renderHtml('<p>{{ contact.display_name }}</p>', ['contact.display_name' => '<img src=x onerror=alert(1)>']);

        self::assertSame('<p>&lt;img src=x onerror=alert(1)&gt;</p>', $rendered);
    }

    public function testPublishedLightRecipientFieldsRemainValidAndEscapedWithoutContentRewriting(): void
    {
        $policy = new TemplateContentPolicy();
        $html = '<p>{{ recipient.first_name }} / {{ recipient.display_name }}</p>';
        $prepared = $policy->prepare('Hello {{ recipient.first_name }}', '', $html, 'Text');
        self::assertSame($html, $prepared['html']);
        self::assertEqualsCanonicalizing(['recipient.first_name', 'recipient.display_name'], $prepared['fields']);
        self::assertSame('<p>Synthetic / &lt;unsafe&gt;</p>', $policy->renderHtml($html, ['recipient.first_name' => 'Synthetic', 'recipient.display_name' => '<unsafe>']));
    }

    public function testPresentationAndGreetingSurviveTwoSaves(): void
    {
        $policy = new TemplateContentPolicy();
        $input = '<table role="presentation" width="100%" cellpadding="0"><tr><td bgcolor="#0b5bc4" style="color:#ffffff; padding:15px 28px; position:fixed"><a href="https://example.test/join" style="display:inline-block; text-decoration:none">{{ recipient.greeting }}</a></td></tr></table><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>';
        $once = $policy->prepare('Welcome', '', $input, 'Invitation');
        $twice = $policy->prepare('Welcome', '', $once['html'], 'Invitation');
        self::assertSame($once['html'], $twice['html']);
        self::assertSame($once['fields'], $twice['fields']);
        self::assertSame($once['links'], $twice['links']);
        self::assertSame($once['text'], $twice['text']);
        self::assertSame([], $twice['formatting']);
        self::assertStringContainsString('bgcolor="#0b5bc4"', $once['html']);
        self::assertStringContainsString('padding:15px 28px', $once['html']);
        self::assertStringNotContainsString('position:', $once['html']);
        self::assertStringContainsString('role="presentation"', $once['html']);
        foreach (['Alex' => 'Hello, Alex!', '' => 'Hello!', '$1{{ recipient.display_name }}' => 'Hello, $1{{ recipient.display_name }}!'] as $name => $expected) {
            $html = $policy->renderHtml($once['html'], ['recipient.greeting' => RecipientGreeting::english($name), 'unsubscribe_url' => 'https://example.test/unsubscribe']);
            self::assertStringContainsString($expected, $html);
            self::assertSame(1, substr_count($html, 'https://example.test/unsubscribe'));
        }
    }

    public function testBoundedFormattingPreservesCascadeAndReportsChanges(): void
    {
        $input = '<style>@media (max-width:500px) { .cta { display:block } }</style>'
            .'<table style="width:auto;margin:0 auto;border-collapse:collapse"><tr style="background:rgb(18 86 183)">'
            .'<td bgcolor="white"><div style="margin-bottom:1rem;line-height:1.4"><a class="cta" href="https://example.test/join"'
            .' style="display:inline-block;COLOR:white;padding-left:4px;padding:10px;padding-left:20px;padding-right:14px;'
            .'background-color:rgb(18, 86, 183);position:fixed;background-image:url(https://example.test/track)">Join</a></div></td></tr></table>';
        $prepared = (new TemplateContentPolicy())->prepare('Subject', '', $input, '');
        $html = $prepared['html'];

        self::assertStringContainsString('width:auto; margin:0 auto; border-collapse:collapse;', $html);
        self::assertStringContainsString('background-color:#1256b7;', $html);
        self::assertStringContainsString('bgcolor="#ffffff"', $html);
        self::assertStringContainsString('margin-bottom:1rem; line-height:1.4;', $html);
        self::assertStringContainsString('color:#ffffff; padding-left:4px; padding:10px; padding-left:20px; padding-right:14px;', $html);
        foreach (['<style', 'class=', 'position:', 'url('] as $removed) {
            self::assertStringNotContainsString($removed, $html);
        }
        self::assertContains('normalized', array_column($prepared['formatting'], 'kind'));
        $messages = implode(' ', array_column($prepared['formatting'], 'message'));
        self::assertStringContainsString('Removed a <style> block', $messages);
        self::assertStringContainsString('Removed position', $messages);
        self::assertStringContainsString('Removed background-image', $messages);
    }

    public function testWhitespaceOnlyFormattingDoesNotProduceANotice(): void
    {
        $result = (new TemplateContentPolicy())->prepare('Subject', '', '<p style="padding: 1px   2px ; color: #fff">Hi</p>', '');
        self::assertSame([], $result['formatting']);
    }

    public function testZeroSizeUnsubscribeLosesItsInvisibleStyling(): void
    {
        $prepared = (new TemplateContentPolicy())->prepare('Subject', '', '<p><a href="{{ unsubscribe_url }}" style="font-size:0; line-height:0">Unsubscribe</a></p>', 'Text');
        self::assertStringNotContainsString('style=', $prepared['html']);
    }

    #[DataProvider('unsafeTemplates')]
    public function testUnsafeTemplateConstructsAreRejected(string $subject, string $html): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new TemplateContentPolicy())->prepare($subject, '', $html, 'Text');
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsafeTemplates(): iterable
    {
        yield 'default link blue on dark surface' => ['Subject', '<table><tr><td bgcolor="#000" style="color:#fff"><a href="{{ unsubscribe_url }}">Unsubscribe</a></td></tr></table>'];
        yield 'concealed nested label' => ['Subject', '<p><a href="{{ unsubscribe_url }}"><span style="color:#ffffff">Unsubscribe</span></a></p>'];
        yield 'invisible unsubscribe' => ['Subject', '<table><tr><td bgcolor="#fff"><a href="{{ unsubscribe_url }}" style="color:#ffffff">Unsubscribe</a></td></tr></table>'];
        yield 'last named colour hides unsubscribe' => ['Subject', '<p style="background:white"><a href="{{ unsubscribe_url }}" style="color:black;COLOR:rgb(100% 100% 100%)">Unsubscribe</a></p>'];
        yield 'header injection' => ["Subject\r\nBcc: attacker@example.test", '<p>Text</p>'];
        yield 'unknown merge field' => ['Subject', '<p>{{ contact.email }}</p>'];
        yield 'twig expression' => ['Subject', '<p>{% if true %}Text{% endif %}</p>'];
        yield 'attribute interpolation' => ['Subject', '<p title="{{ contact.first_name }}">Text</p>'];
        yield 'javascript link' => ['Subject', '<a href="javascript:alert(1)">Text</a>'];
        yield 'credential link' => ['Subject', '<a href="https://user:pass@example.test/">Text</a>'];
        yield 'relative link' => ['Subject', '<a href="/recipient/path">Text</a>'];
        yield 'remote image' => ['Subject', '<img src="//tracking.example.test/pixel.png" alt="pixel">'];
        yield 'unregistered local image' => ['Subject', '<img src="/uploads/pixel.png" alt="pixel">'];
        yield 'url merge in text' => ['Subject', '<p>{{ unsubscribe_url }}</p>'];
    }
}
