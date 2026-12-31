<?php

namespace Kirschbaum\Commentions;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use DateTime;
use Filament\Facades\Filament;
use Filament\Models\Contracts\HasAvatar;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Kirschbaum\Commentions\Actions\HtmlToMarkdown;
use Kirschbaum\Commentions\Actions\ParseComment;
use Kirschbaum\Commentions\Actions\SanitizeCommentHtml;
use Kirschbaum\Commentions\Actions\ToggleCommentReaction;
use Kirschbaum\Commentions\Contracts\Commentable;
use Kirschbaum\Commentions\Contracts\Commenter;
use Kirschbaum\Commentions\Contracts\RenderableComment;
use Kirschbaum\Commentions\Database\Factories\CommentFactory;

/**
 * @property int $id
 * @property string $body
 * @property int|null $rating
 * @property string $body_markdown
 * @property string $body_parsed
 * @property int $author_id
 * @property Model|Commenter|null $author
 * @property int|string $commentable_id
 * @property Commentable $commentable
 * @property-read DateTime|Carbon $created_at
 * @property-read DateTime|Carbon $updated_at
 */
class Comment extends Model implements RenderableComment
{
    use HasFactory;

    protected $fillable = [
        'body',
        'rating',
        'author_type',
        'author_id',
    ];

    protected $casts = [
        'rating' => 'integer',
    ];

    public function getTable()
    {
        return Config::getCommentTable();
    }

    public function author(): MorphTo
    {
        return $this->morphTo();
    }

    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function body(): Attribute
    {
        // Sanitize on read as well, since rows can be written without going through this model.
        return Attribute::make(
            get: fn (?string $value): ?string => $value === null ? null : SanitizeCommentHtml::run($value),
            set: fn (string $value): string => SanitizeCommentHtml::run($value),
        );
    }

    public function bodyParsed(): Attribute
    {
        return Attribute::make(
            get: fn () => ParseComment::run($this->body),
        );
    }

    public function bodyMarkdown(): Attribute
    {
        return Attribute::make(
            get: fn () => HtmlToMarkdown::run($this->body),
        );
    }

    public function getBodyMarkdown(?Closure $mentionedCallback = null): string
    {
        return HtmlToMarkdown::run(
            html: $this->body,
            mentionedCallback: $mentionedCallback,
        );
    }

    public function isAuthor(Commenter $author)
    {
        return $this->author_id === $author->getKey();
    }

    /**
     * Get the IDs of users mentioned in the comment body.
     *
     * @return Collection<Commenter>
     */
    public function getMentioned(): Collection
    {
        $commenterModel = Config::getCommenterModel();

        preg_match_all(
            '/<span[^>]*data-type="mention"[^>]*data-id="(\d+)"[^>]*>/',
            $this->body,
            $matches
        );

        return collect($matches[1] ?? [])
            ->map(fn ($userId) => $commenterModel::find($userId))
            ->filter(fn ($mentioned) => $mentioned !== null);
    }

    public function isComment(): bool
    {
        return true;
    }

    public function getId(): string|int|null
    {
        return $this->id;
    }

    public function getAuthorName(): string
    {
        if ($this->author === null) {
            return __('commentions::comments.deleted_user');
        }

        $name = Manager::getName($this->author);

        return filled($name) ? (string) $name : __('commentions::comments.deleted_user');
    }

    public function getAuthorAvatar(): string
    {
        if ($this->author instanceof HasAvatar) {
            $avatar = $this->author->getFilamentAvatarUrl();

            if (! is_null($avatar)) {
                return $avatar;
            }
        }

        if ($this->author !== null) {
            $providerAvatar = $this->resolveAvatarFromProvider();

            if (! is_null($providerAvatar)) {
                return $providerAvatar;
            }
        }

        $name = str($this->getAuthorName())
            ->trim()
            ->explode(' ')
            ->map(fn (string $segment): string => filled($segment) ? mb_substr($segment, 0, 1) : '')
            ->join(' ');

        return 'https://ui-avatars.com/api/?name=' . urlencode($name) . '&color=FFFFFF&background=71717b';
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getParsedBody(): string
    {
        return $this->body_parsed;
    }

    public function getCreatedAt(): DateTime|CarbonInterface
    {
        return $this->created_at;
    }

    public function getUpdatedAt(): DateTime|CarbonInterface
    {
        return $this->updated_at;
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(CommentReaction::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CommentAttachment::class);
    }

    /**
     * Get the directory, relative to the attachments disk, where this comment's attachments are stored.
     */
    public function getAttachmentsDirectory(): string
    {
        return (string) config('commentions.attachments.directory', 'commentions-attachments');
    }

    public function toggleReaction(string $reaction): void
    {
        ToggleCommentReaction::run($this, $reaction, Config::resolveAuthenticatedUser());
    }

    public function getLabel(): ?string
    {
        return null;
    }

    /**
     * @deprecated No longer used internally for Livewire keys; will be removed in the next major version.
     */
    public function getContentHash(): string
    {
        return md5(json_encode([
            'body' => $this->body,
            'rating' => $this->rating,
            'reactions' => $this->reactions->pluck('id'),
        ]));
    }

    protected function resolveAvatarFromProvider(): ?string
    {
        $providerClass = Config::getAvatarProvider();

        if ($providerClass === null) {
            try {
                if (Filament::getCurrentPanel() !== null) {
                    $providerClass = Filament::getDefaultAvatarProvider();
                }
            } catch (\Throwable) {
                return null;
            }
        }

        if ($providerClass === null) {
            return null;
        }

        try {
            return app($providerClass)->get($this->author);
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function booted(): void
    {
        static::deleting(function (Comment $comment): void {
            $comment->attachments()->get()->each->delete();
        });
    }

    protected static function newFactory()
    {
        return CommentFactory::new();
    }
}
