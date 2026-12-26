<?php

use Illuminate\Support\Facades\DB;
use Kirschbaum\Commentions\Actions\SanitizeCommentHtml;
use Kirschbaum\Commentions\Livewire\Comment as CommentComponent;
use Kirschbaum\Commentions\Notifications\UserMentionedInComment;
use Tests\Models\Post;
use Tests\Models\User;

use function Pest\Livewire\livewire;

test('it strips script tags', function () {
    expect(SanitizeCommentHtml::run('<p>hello</p><script>alert(1)</script>'))
        ->toBe('<p>hello</p>');
});

test('it strips event handler attributes', function () {
    expect(SanitizeCommentHtml::run('<p onclick="evil()">hello</p>'))
        ->toBe('<p>hello</p>');
});

test('it strips img and iframe elements', function () {
    expect(SanitizeCommentHtml::run('<img src=x onerror="alert(1)">'))->toBe('');
    expect(SanitizeCommentHtml::run('<iframe src="https://evil.test"></iframe>'))->toBe('');
});

test('it removes javascript link schemes but keeps the link text', function () {
    $clean = SanitizeCommentHtml::run('<a href="javascript:alert(1)">click</a>');

    expect($clean)
        ->toContain('click')
        ->not->toContain('javascript:');
});

test('it strips mailto links containing suspicious content', function () {
    $payloads = [
        '<a href="mailto:test@example.com?body=<script>alert(1)</script>">Email</a>',
        '<a href="mailto:test@example.com?body=%3Cscript%3Ealert(1)%3C/script%3E">Email</a>',
        '<a href="mailto:test@example.com?body=<img src=x onerror=alert(1)>">Email</a>',
        '<a href="mailto:test@example.com?body=%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E">Email</a>',
        '<a href="mailto:test@example.com?body=javascript:alert(1)">Email</a>',
        '<a href="mailto:test@example.com?onclick=alert(1)">Email</a>',
        '<a href="mailto:test@example.com?body=<anytag>">Email</a>',
        '<a href="mailto:test@example.com?body=file:///etc/passwd">Email</a>',
    ];

    foreach ($payloads as $payload) {
        $clean = SanitizeCommentHtml::run($payload);
        expect($clean)
            ->toBe('Email')
            ->not->toContain('<a')
            ->not->toContain('href=');
    }
});

test('it keeps safe http links', function () {
    expect(SanitizeCommentHtml::run('<a href="https://example.test">link</a>'))
        ->toContain('href="https://example.test"');
});

test('it forces rel="noopener noreferrer" on links to prevent reverse tabnabbing', function () {
    expect(SanitizeCommentHtml::run('<a href="https://example.test" target="_blank">link</a>'))
        ->toContain('rel="noopener noreferrer"');
});

test('it keeps the formatting marks the editor can produce', function () {
    $html = '<p><strong>b</strong> <em>i</em> <u>u</u> <s>s</s> <code>c</code></p>'
        . '<ul><li>one</li></ul><blockquote>quote</blockquote><h2>heading</h2>';

    expect(SanitizeCommentHtml::run($html))->toBe($html);
});

test('it keeps the headings and list numbering earlier editor releases could produce', function () {
    $html = '<h4>four</h4><h5>five</h5><h6>six</h6><ol start="5"><li>fifth</li></ol>';

    expect(SanitizeCommentHtml::run($html))->toBe($html);
});

test('it preserves mention spans and their data attributes', function () {
    $mention = '<span class="mention" data-type="mention" data-id="42" data-label="Jane">@Jane</span>';

    $clean = SanitizeCommentHtml::run($mention);

    expect($clean)
        ->toContain('data-type="mention"')
        ->toContain('data-id="42"')
        ->toContain('data-label="Jane"')
        ->toContain('class="mention"');
});

test('saving a comment sanitizes a malicious body', function () {
    $user = User::factory()->create();
    $post = Post::factory()->create();

    $comment = $post->comment('<p>hi</p><img src=x onerror="alert(1)"><script>alert(2)</script>', $user);

    expect($comment->body)
        ->toBe('<p>hi</p>')
        ->not->toContain('onerror')
        ->not->toContain('<script');
});

test('saving a comment keeps a mention intact and resolvable', function () {
    $user = User::factory()->create();
    $mentioned = User::factory()->create();
    $post = Post::factory()->create();

    $comment = $post->comment(
        sprintf(
            'Hey <span class="mention" data-type="mention" data-id="%s" data-label="%s">@%s</span>',
            $mentioned->id,
            $mentioned->name,
            $mentioned->name,
        ),
        $user,
    );

    expect($comment->body)
        ->toContain('data-type="mention"')
        ->toContain(sprintf('data-id="%s"', $mentioned->id));

    expect($comment->getMentioned())
        ->toHaveCount(1)
        ->toContain($mentioned);
});

test('a body written directly to the database is sanitized wherever it is output', function () {
    $user = User::factory()->create();
    $post = Post::factory()->create();
    $comment = $post->comment('placeholder', $user);

    DB::table('comments')->where('id', $comment->id)->update([
        'body' => '<h4>Title</h4><p>Hey <span class="mention" data-type="mention" data-id="' . $user->id . '" data-label="Jane" onmouseover="evil()">@Jane</span></p><img src=x onerror="evil()">',
    ]);

    $comment->refresh();

    livewire(CommentComponent::class, ['comment' => $comment])
        ->assertSeeHtml('<h4>Title</h4>')
        ->assertSeeHtml('comm:bg-blue-100')
        ->assertSeeHtml('Jane</span>')
        ->assertDontSeeHtml('evil()');

    expect($comment->getBodyMarkdown())->toContain('Title')->not->toContain('evil()')
        ->and((new UserMentionedInComment($comment, ['database']))->toArray($user)['comment_body'])
        ->toContain('Title')->not->toContain('evil()')
        ->and($comment->getMentioned())->toHaveCount(1);
});
